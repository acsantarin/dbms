<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// REPORTS & STATISTICS PAGE - DATABASE CONNECTED (READ-ONLY)
// ============================================================
//
// NOTE:
// This page only reads the residents, households, certificates,
// documents and non_residents tables. It never changes any record.
// The certificate, document and non-resident figures are shown only
// when their tables can be read, so the page keeps working either way.
// Age is calculated from birth_date as of today.
//   Senior Citizen = 60 years old and above
//   Minor          = below 18 years old
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

function reportEsc($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function reportPct(int $part, int $total): float
{
    return $total > 0 ? round($part * 100 / $total, 1) : 0.0;
}

// Stops spreadsheet programs from treating text as a formula.
function reportCsvSafe($value): string
{
    $value = (string) $value;
    return ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) ? "'" . $value : $value;
}

function reportRows(mysqli $conn, string $sql, array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

// Each item is [label, count, optional css class for the bar colour].
function reportBars(array $items, int $total): string
{
    if (!$items) {
        return '<p class="report-footnote">No records yet.</p>';
    }

    $html = '';
    foreach ($items as $item) {
        [$label, $count] = $item;
        $fillClass = $item[2] ?? '';
        $pct = reportPct((int) $count, $total);
        $html .= '<div class="report-bar-row">'
            . '<span class="report-bar-label">' . reportEsc($label) . '</span>'
            . '<div class="report-bar-track" role="img" aria-label="' . reportEsc($label . ': ' . $pct . ' percent') . '">'
            . '<div class="report-bar-fill ' . reportEsc($fillClass) . '" style="width:' . $pct . '%"></div></div>'
            . '<span class="report-bar-value">' . number_format((int) $count)
            . ' <small>(' . number_format($pct, 1) . '%)</small></span>'
            . '</div>';
    }
    return $html;
}

// ------------------------------------------------------------
// Certificates, documents and non-residents
// Each part is loaded on its own. A part that cannot be read is
// left out (null) and the rest of the report still works.
// ------------------------------------------------------------
function reportLoadExtras(mysqli $conn, DateTimeImmutable $today): array
{
    $extras = ['certificates' => null, 'documents' => null, 'nonResidents' => null];

    $todayText = $today->format('Y-m-d');
    $monthStart = $today->format('Y-m-01');
    $monthEnd = $today->format('Y-m-t');

    // ----- Certificates -----
    try {
        $row = reportRows(
            $conn,
            "SELECT COUNT(*) AS total,
                    SUM(status IN ('Pending', 'Processing', 'Ready for Release')) AS pending,
                    SUM(status = 'Released') AS issued,
                    SUM(status = 'Rejected') AS rejected,
                    COALESCE(SUM(CASE WHEN status = 'Released' THEN fee END), 0) AS fees,
                    SUM(status = 'Released' AND release_date BETWEEN ? AND ?) AS issued_month,
                    COALESCE(SUM(CASE WHEN status = 'Released' AND release_date BETWEEN ? AND ? THEN fee END), 0) AS fees_month
             FROM certificates",
            [$monthStart, $monthEnd, $monthStart, $monthEnd]
        )[0] ?? [];

        $byType = [];
        foreach (bms_certificate_types() as $type) {
            $byType[$type] = ['requested' => 0, 'issued' => 0];
        }
        foreach (reportRows(
            $conn,
            "SELECT certificate_type, COUNT(*) AS requested, SUM(status = 'Released') AS issued
             FROM certificates GROUP BY certificate_type"
        ) as $typeRow) {
            $byType[(string) $typeRow['certificate_type']] = [
                'requested' => (int) $typeRow['requested'],
                'issued'    => (int) $typeRow['issued'],
            ];
        }

        $extras['certificates'] = [
            'total'        => (int) ($row['total'] ?? 0),
            'pending'      => (int) ($row['pending'] ?? 0),
            'issued'       => (int) ($row['issued'] ?? 0),
            'rejected'     => (int) ($row['rejected'] ?? 0),
            'fees'         => (float) ($row['fees'] ?? 0),
            'issuedMonth'  => (int) ($row['issued_month'] ?? 0),
            'feesMonth'    => (float) ($row['fees_month'] ?? 0),
            'byType'       => $byType,
        ];
    } catch (Throwable $e) {
        error_log('Reports: certificates could not be read: ' . $e->getMessage());
    }

    // ----- Documents -----
    try {
        $row = reportRows(
            $conn,
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(file_size_bytes), 0) AS bytes,
                    SUM(uploaded_at BETWEEN ? AND ?) AS uploaded_month
             FROM documents",
            [$monthStart . ' 00:00:00', $monthEnd . ' 23:59:59']
        )[0] ?? [];

        $statusCounts = [];
        foreach (reportRows($conn, 'SELECT status, COUNT(*) AS c FROM documents GROUP BY status') as $statusRow) {
            $statusCounts[(string) $statusRow['status']] = (int) $statusRow['c'];
        }
        $statusItems = [];
        $statusStyle = ['Pending Review' => 'report-fill-orange', 'Verified' => 'report-fill-green', 'Archived' => ''];
        foreach ($statusStyle as $label => $style) {
            $statusItems[] = [$label, $statusCounts[$label] ?? 0, $style];
            unset($statusCounts[$label]);
        }
        ksort($statusCounts);
        foreach ($statusCounts as $label => $count) {
            $statusItems[] = [$label, $count, ''];
        }

        $categoryCounts = ['Official Credential' => 0, 'Certificate' => 0, 'Personal Document' => 0];
        foreach (reportRows($conn, 'SELECT document_type, COUNT(*) AS c FROM documents GROUP BY document_type') as $typeRow) {
            $category = bms_document_category((string) $typeRow['document_type']);
            $categoryCounts[$category] = ($categoryCounts[$category] ?? 0) + (int) $typeRow['c'];
        }
        $categoryStyle = ['Official Credential' => '', 'Certificate' => 'report-fill-green', 'Personal Document' => 'report-fill-purple'];
        $categoryItems = [];
        foreach ($categoryCounts as $label => $count) {
            $categoryItems[] = [$label, $count, $categoryStyle[$label] ?? ''];
        }

        $extras['documents'] = [
            'total'         => (int) ($row['total'] ?? 0),
            'bytes'         => (int) ($row['bytes'] ?? 0),
            'uploadedMonth' => (int) ($row['uploaded_month'] ?? 0),
            'statusItems'   => $statusItems,
            'categoryItems' => $categoryItems,
        ];
    } catch (Throwable $e) {
        error_log('Reports: documents could not be read: ' . $e->getMessage());
    }

    // ----- Non-residents -----
    try {
        $row = reportRows(
            $conn,
            "SELECT COUNT(*) AS total,
                    SUM(status = 'Currently Staying') AS staying,
                    SUM(status = 'Departed') AS departed,
                    SUM(TIMESTAMPDIFF(YEAR, birth_date, ?) >= 60) AS seniors,
                    SUM(TIMESTAMPDIFF(YEAR, birth_date, ?) < 18) AS minors,
                    SUM(arrival_date BETWEEN ? AND ?) AS recorded_month
             FROM non_residents",
            [$todayText, $todayText, $monthStart, $monthEnd]
        )[0] ?? [];

        // Purposes are typed in by staff, so show the five most common and group the rest.
        $purposeItems = [];
        $otherPurposes = 0;
        foreach (reportRows(
            $conn,
            'SELECT purpose, COUNT(*) AS c FROM non_residents GROUP BY purpose ORDER BY c DESC, purpose ASC'
        ) as $index => $purposeRow) {
            if ($index < 5) {
                $purposeItems[] = [(string) $purposeRow['purpose'], (int) $purposeRow['c'], ''];
            } else {
                $otherPurposes += (int) $purposeRow['c'];
            }
        }
        if ($otherPurposes > 0) {
            $purposeItems[] = ['Other purposes', $otherPurposes, 'report-fill-purple'];
        }

        $extras['nonResidents'] = [
            'total'         => (int) ($row['total'] ?? 0),
            'staying'       => (int) ($row['staying'] ?? 0),
            'departed'      => (int) ($row['departed'] ?? 0),
            'seniors'       => (int) ($row['seniors'] ?? 0),
            'minors'        => (int) ($row['minors'] ?? 0),
            'recordedMonth' => (int) ($row['recorded_month'] ?? 0),
            'purposeItems'  => $purposeItems,
        ];
    } catch (Throwable $e) {
        error_log('Reports: non-residents could not be read: ' . $e->getMessage());
    }

    return $extras;
}

// ------------------------------------------------------------
// Which resident records to include
// ------------------------------------------------------------
$statusOptions = [
    'all'      => 'All resident records',
    'Active'   => 'Active residents only',
    'Inactive' => 'Inactive residents only',
];
$statusKey = $_GET['status'] ?? 'all';
if (!is_string($statusKey) || !isset($statusOptions[$statusKey])) {
    $statusKey = 'all';
}
$whereResidents = $statusKey === 'all' ? '' : ' WHERE resident_status = ?';
$statusParams = $statusKey === 'all' ? [] : [$statusKey];

$ageSql = 'TIMESTAMPDIFF(YEAR, birth_date, CURDATE())';
$purokNames = ['Purok 1', 'Purok 2', 'Purok 3', 'Purok 4', 'Purok 5', 'Purok 6'];

$loaded = false;
$r = [];                      // resident totals
$purokStats = [];
$hh = ['total' => 0, 'active' => 0, 'inactive' => 0, 'members' => 0, 'largest' => 0, 'no_head' => 0];
$unassignedResidents = 0;
$activeResidents = 0;
$inactiveResidents = 0;

try {
    $r = reportRows(
        $conn,
        "SELECT COUNT(*) AS total,
                SUM(sex = 'Male') AS male,
                SUM(sex = 'Female') AS female,
                SUM(civil_status = 'Single') AS civil_single,
                SUM(civil_status = 'Married') AS civil_married,
                SUM(civil_status = 'Widowed') AS civil_widowed,
                SUM(civil_status = 'Separated') AS civil_separated,
                SUM($ageSql < 5) AS age_0,
                SUM($ageSql >= 5 AND $ageSql < 18) AS age_1,
                SUM($ageSql >= 18 AND $ageSql < 30) AS age_2,
                SUM($ageSql >= 30 AND $ageSql < 45) AS age_3,
                SUM($ageSql >= 45 AND $ageSql < 60) AS age_4,
                SUM($ageSql >= 60) AS age_5,
                SUM($ageSql < 18) AS minors
         FROM residents" . $whereResidents,
        $statusParams
    )[0] ?? [];

    foreach ($purokNames as $name) {
        $purokStats[$name] = ['residents' => 0, 'male' => 0, 'female' => 0, 'seniors' => 0, 'households' => 0];
    }
    $purokRows = reportRows(
        $conn,
        "SELECT purok,
                COUNT(*) AS residents,
                SUM(sex = 'Male') AS male,
                SUM(sex = 'Female') AS female,
                SUM($ageSql >= 60) AS seniors
         FROM residents" . $whereResidents . " GROUP BY purok",
        $statusParams
    );
    foreach ($purokRows as $row) {
        $name = (string) $row['purok'];
        $purokStats[$name] = ($purokStats[$name] ?? ['households' => 0]) + [
            'residents' => 0, 'male' => 0, 'female' => 0, 'seniors' => 0, 'households' => 0,
        ];
        $purokStats[$name]['residents'] = (int) $row['residents'];
        $purokStats[$name]['male'] = (int) $row['male'];
        $purokStats[$name]['female'] = (int) $row['female'];
        $purokStats[$name]['seniors'] = (int) $row['seniors'];
    }
    foreach (reportRows($conn, 'SELECT purok, COUNT(*) AS households FROM households GROUP BY purok') as $row) {
        $name = (string) $row['purok'];
        if (!isset($purokStats[$name])) {
            $purokStats[$name] = ['residents' => 0, 'male' => 0, 'female' => 0, 'seniors' => 0, 'households' => 0];
        }
        $purokStats[$name]['households'] = (int) $row['households'];
    }

    $row = reportRows(
        $conn,
        "SELECT COUNT(*) AS total,
                SUM(status = 'Active') AS active,
                SUM(status = 'Inactive') AS inactive
         FROM households"
    )[0] ?? [];
    $hh['total'] = (int) ($row['total'] ?? 0);
    $hh['active'] = (int) ($row['active'] ?? 0);
    $hh['inactive'] = (int) ($row['inactive'] ?? 0);

    // Same member counting as the Households page: every resident linked to a household.
    $row = reportRows(
        $conn,
        "SELECT COALESCE(SUM(c), 0) AS members, COALESCE(MAX(c), 0) AS largest
         FROM (
             SELECT COUNT(*) AS c
             FROM residents r
             INNER JOIN households h ON h.household_id = r.household_id
             GROUP BY r.household_id
         ) AS sizes"
    )[0] ?? [];
    $hh['members'] = (int) ($row['members'] ?? 0);
    $hh['largest'] = (int) ($row['largest'] ?? 0);

    $row = reportRows(
        $conn,
        "SELECT COUNT(*) AS c
         FROM households h
         WHERE NOT EXISTS (
             SELECT 1 FROM residents r
             WHERE r.household_id = h.household_id AND r.household_role = 'Household Head'
         )"
    )[0] ?? [];
    $hh['no_head'] = (int) ($row['c'] ?? 0);

    $row = reportRows(
        $conn,
        'SELECT COUNT(*) AS c FROM residents WHERE household_id IS NULL'
        . ($statusKey === 'all' ? '' : ' AND resident_status = ?'),
        $statusParams
    )[0] ?? [];
    $unassignedResidents = (int) ($row['c'] ?? 0);

    $row = reportRows(
        $conn,
        "SELECT SUM(resident_status = 'Active') AS active, SUM(resident_status = 'Inactive') AS inactive FROM residents"
    )[0] ?? [];
    $activeResidents = (int) ($row['active'] ?? 0);
    $inactiveResidents = (int) ($row['inactive'] ?? 0);

    $loaded = true;
} catch (Throwable $e) {
    error_log('Reports page could not be loaded: ' . $e->getMessage());
}

$total = (int) ($r['total'] ?? 0);
$male = (int) ($r['male'] ?? 0);
$female = (int) ($r['female'] ?? 0);
$seniors = (int) ($r['age_5'] ?? 0);
$minors = (int) ($r['minors'] ?? 0);
$avgHousehold = $hh['total'] > 0 ? round($hh['members'] / $hh['total'], 1) : 0;

$civilItems = [
    ['Single',    (int) ($r['civil_single'] ?? 0),    ''],
    ['Married',   (int) ($r['civil_married'] ?? 0),   'report-fill-green'],
    ['Widowed',   (int) ($r['civil_widowed'] ?? 0),   'report-fill-purple'],
    ['Separated', (int) ($r['civil_separated'] ?? 0), 'report-fill-orange'],
];
$ageItems = [
    ['Under 5 years',  (int) ($r['age_0'] ?? 0), ''],
    ['5 – 17 years',   (int) ($r['age_1'] ?? 0), ''],
    ['18 – 29 years',  (int) ($r['age_2'] ?? 0), ''],
    ['30 – 44 years',  (int) ($r['age_3'] ?? 0), ''],
    ['45 – 59 years',  (int) ($r['age_4'] ?? 0), ''],
    ['60 and above',   (int) ($r['age_5'] ?? 0), 'report-fill-purple'],
];
$sexItems = [
    ['Male',   $male,   ''],
    ['Female', $female, 'report-fill-pink'],
];

// Certificates, documents and non-residents (not affected by the resident filter).
$extras = reportLoadExtras($conn, bms_today());
$certData = $extras['certificates'];
$docData = $extras['documents'];
$nonResData = $extras['nonResidents'];

$certStatusItems = [];
$certTypeItems = [];
if ($certData) {
    $certStatusItems = [
        ['Pending',  $certData['pending'],  'report-fill-orange'],
        ['Issued',   $certData['issued'],   'report-fill-green'],
        ['Rejected', $certData['rejected'], 'report-fill-pink'],
    ];
    foreach ($certData['byType'] as $typeName => $typeCounts) {
        $certTypeItems[] = [$typeName, $typeCounts['requested'], ''];
    }
}

$nonResStatusItems = [];
if ($nonResData) {
    $nonResStatusItems = [
        ['Currently Staying', $nonResData['staying'],  'report-fill-green'],
        ['Departed',          $nonResData['departed'], ''],
    ];
}

$generatedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

// ------------------------------------------------------------
// CSV download (same figures as the page)
// ------------------------------------------------------------
if ($loaded && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="barangay-report-' . $generatedAt->format('Ymd') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 marker so Excel shows characters correctly
    fputcsv($out, ['Barangay Management System - Reports & Statistics']);
    fputcsv($out, ['Generated', $generatedAt->format('F j, Y g:i A')]);
    fputcsv($out, ['Resident records included', $statusOptions[$statusKey]]);
    fputcsv($out, []);

    fputcsv($out, ['SUMMARY', 'Count']);
    fputcsv($out, ['Total residents (selected records)', $total]);
    fputcsv($out, ['Senior citizens (60+)', $seniors]);
    fputcsv($out, ['Minors (below 18)', $minors]);
    fputcsv($out, ['Total households', $hh['total']]);
    fputcsv($out, ['Active households', $hh['active']]);
    fputcsv($out, ['Inactive households', $hh['inactive']]);
    fputcsv($out, ['Average household size', $avgHousehold]);
    fputcsv($out, ['Largest household (members)', $hh['largest']]);
    fputcsv($out, ['Households without a household head', $hh['no_head']]);
    fputcsv($out, ['Residents not assigned to a household', $unassignedResidents]);
    fputcsv($out, []);

    foreach ([['BY SEX', $sexItems], ['BY CIVIL STATUS', $civilItems], ['BY AGE GROUP', $ageItems]] as [$title, $items]) {
        fputcsv($out, [$title, 'Count', 'Percent']);
        foreach ($items as $item) {
            fputcsv($out, [reportCsvSafe($item[0]), $item[1], reportPct($item[1], $total) . '%']);
        }
        fputcsv($out, []);
    }

    fputcsv($out, ['BY PUROK / SITIO', 'Residents', 'Male', 'Female', 'Senior Citizens', 'Households']);
    foreach ($purokStats as $name => $stat) {
        fputcsv($out, [reportCsvSafe($name), $stat['residents'], $stat['male'], $stat['female'], $stat['seniors'], $stat['households']]);
    }

    if ($certData) {
        fputcsv($out, []);
        fputcsv($out, ['CERTIFICATES', 'Count']);
        fputcsv($out, ['Total certificate requests', $certData['total']]);
        fputcsv($out, ['Pending (including processing and ready for release)', $certData['pending']]);
        fputcsv($out, ['Issued', $certData['issued']]);
        fputcsv($out, ['Rejected', $certData['rejected']]);
        fputcsv($out, ['Issued this month', $certData['issuedMonth']]);
        fputcsv($out, ['Fees collected on issued certificates (PHP)', number_format($certData['fees'], 2, '.', '')]);
        fputcsv($out, ['Fees collected this month (PHP)', number_format($certData['feesMonth'], 2, '.', '')]);
        fputcsv($out, []);
        fputcsv($out, ['CERTIFICATES BY TYPE', 'Requested', 'Issued']);
        foreach ($certData['byType'] as $typeName => $typeCounts) {
            fputcsv($out, [reportCsvSafe($typeName), $typeCounts['requested'], $typeCounts['issued']]);
        }
    }

    if ($docData) {
        fputcsv($out, []);
        fputcsv($out, ['DOCUMENTS', 'Count']);
        fputcsv($out, ['Total documents', $docData['total']]);
        fputcsv($out, ['Uploaded this month', $docData['uploadedMonth']]);
        fputcsv($out, ['Storage used', bms_format_bytes($docData['bytes'])]);
        foreach ([['DOCUMENTS BY STATUS', $docData['statusItems']], ['DOCUMENTS BY CATEGORY', $docData['categoryItems']]] as [$title, $items]) {
            fputcsv($out, []);
            fputcsv($out, [$title, 'Count', 'Percent']);
            foreach ($items as $item) {
                fputcsv($out, [reportCsvSafe($item[0]), $item[1], reportPct($item[1], $docData['total']) . '%']);
            }
        }
    }

    if ($nonResData) {
        fputcsv($out, []);
        fputcsv($out, ['NON-RESIDENTS', 'Count']);
        fputcsv($out, ['Total non-resident records', $nonResData['total']]);
        fputcsv($out, ['Currently staying', $nonResData['staying']]);
        fputcsv($out, ['Departed', $nonResData['departed']]);
        fputcsv($out, ['Recorded this month', $nonResData['recordedMonth']]);
        fputcsv($out, ['Senior citizens (60+)', $nonResData['seniors']]);
        fputcsv($out, ['Minors (below 18)', $nonResData['minors']]);
        fputcsv($out, []);
        fputcsv($out, ['NON-RESIDENTS BY PURPOSE', 'Count', 'Percent']);
        foreach ($nonResData['purposeItems'] as $item) {
            fputcsv($out, [reportCsvSafe($item[0]), $item[1], reportPct($item[1], $nonResData['total']) . '%']);
        }
    }

    fclose($out);
    exit;
}

$exportQuery = http_build_query(['status' => $statusKey, 'export' => 'csv']);
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reports | Barangay Management System</title>

    <!-- Google Font -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="../css/dashboard.css">
    <link rel="stylesheet" href="../css/profile-menu.css">
    <link rel="stylesheet" href="../css/reports.css">

    <script src="../js/profile-menu.js" defer></script>
</head>

<body>

    <div class="dashboard-wrapper">

        <?php require __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="top-header">

                <button class="menu-button" id="menuButton" type="button">☰</button>

                <div class="welcome-area">
                    <span class="welcome-small">Welcome back,</span>
                    <h2><?= reportEsc($_SESSION['role'] ?? 'Barangay Staff') ?> 👋</h2>
                </div>

                <div class="header-right">
                    <?php require __DIR__ . '/../includes/profile_menu.php'; ?>
                </div>

            </header>

            <section class="content-area">

                <div class="page-heading">
                    <div>
                        <h1>Reports &amp; Statistics</h1>
                        <p>Population, household, certificate, document and non-resident figures from the registered barangay records.</p>
                    </div>

                    <div class="current-date">
                        <span>📅</span>
                        <span><?= reportEsc($generatedAt->format('F j, Y')) ?> | <?= reportEsc($generatedAt->format('l')) ?></span>
                    </div>
                </div>

                <?php if (!$loaded): ?>
                    <div class="report-alert" role="alert">
                        The report could not be loaded right now. Please check the database connection and refresh the page.
                    </div>
                <?php else: ?>

                <!-- ============================================ TOOLBAR -->
                <div class="report-toolbar">

                    <form method="get" class="report-filter">
                        <label for="statusFilter">Show</label>
                        <select id="statusFilter" name="status">
                            <?php foreach ($statusOptions as $key => $label): ?>
                                <option value="<?= reportEsc($key) ?>" <?= $statusKey === $key ? 'selected' : '' ?>><?= reportEsc($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="report-button">Apply</button>
                    </form>

                    <div class="report-actions">
                        <a class="report-button" href="reports.php?<?= reportEsc($exportQuery) ?>">Download CSV</a>
                        <button type="button" class="report-button report-button-primary" onclick="window.print()">Print Report</button>
                    </div>

                </div>

                <p class="report-scope">
                    Showing: <strong><?= reportEsc($statusOptions[$statusKey]) ?></strong>
                    · <?= number_format($activeResidents) ?> active and <?= number_format($inactiveResidents) ?> inactive resident record<?= ($activeResidents + $inactiveResidents) === 1 ? '' : 's' ?> in total
                </p>

                <!-- ============================================ SUMMARY CARDS -->
                <div class="summary-grid">

                    <div class="summary-card residents-card">
                        <div class="card-icon blue-icon">♟</div>
                        <div class="card-information">
                            <span class="card-number"><?= number_format($total) ?></span>
                            <span class="card-title">Total Residents</span>
                        </div>
                    </div>

                    <div class="summary-card households-card">
                        <div class="card-icon green-icon">⌂</div>
                        <div class="card-information">
                            <span class="card-number"><?= number_format($hh['total']) ?></span>
                            <span class="card-title">Total Households</span>
                        </div>
                    </div>

                    <div class="summary-card seniors-card">
                        <div class="card-icon purple-icon">♙</div>
                        <div class="card-information">
                            <span class="card-number"><?= number_format($seniors) ?></span>
                            <span class="card-title">Senior Citizens (60+)</span>
                        </div>
                    </div>

                    <div class="summary-card nonresident-card">
                        <div class="card-icon orange-icon">⌂</div>
                        <div class="card-information">
                            <span class="card-number"><?= number_format($avgHousehold, 1) ?></span>
                            <span class="card-title">Average Household Size</span>
                        </div>
                    </div>

                </div>

                <!-- ============================================ BREAKDOWNS -->
                <div class="report-grid">

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Population by Sex</h2></div>
                        <div class="report-panel-body"><?= reportBars($sexItems, $total) ?></div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Civil Status</h2></div>
                        <div class="report-panel-body"><?= reportBars($civilItems, $total) ?></div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Age Groups</h2></div>
                        <div class="report-panel-body"><?= reportBars($ageItems, $total) ?></div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Household Overview</h2></div>
                        <div class="report-panel-body">
                            <dl class="report-facts">
                                <div><dt>Active households</dt><dd><?= number_format($hh['active']) ?></dd></div>
                                <div><dt>Inactive households</dt><dd><?= number_format($hh['inactive']) ?></dd></div>
                                <div><dt>Largest household</dt><dd><?= number_format($hh['largest']) ?> <?= $hh['largest'] === 1 ? 'member' : 'members' ?></dd></div>
                                <div><dt>Households without a head</dt><dd><?= number_format($hh['no_head']) ?></dd></div>
                                <div><dt>Residents not in a household</dt><dd><?= number_format($unassignedResidents) ?></dd></div>
                                <div><dt>Minors (below 18)</dt><dd><?= number_format($minors) ?></dd></div>
                            </dl>
                        </div>
                    </section>

                </div>

                <!-- ============================================ PUROK TABLE -->
                <section class="dashboard-panel report-table-panel">
                    <div class="panel-header"><h2>Residents and Households by Purok / Sitio</h2></div>
                    <div class="report-table-wrap">
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th>Purok / Sitio</th>
                                    <th>Residents</th>
                                    <th>Male</th>
                                    <th>Female</th>
                                    <th>Senior Citizens</th>
                                    <th>Households</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $sumRes = $sumMale = $sumFemale = $sumSenior = $sumHh = 0;
                                foreach ($purokStats as $name => $stat):
                                    $sumRes += $stat['residents'];
                                    $sumMale += $stat['male'];
                                    $sumFemale += $stat['female'];
                                    $sumSenior += $stat['seniors'];
                                    $sumHh += $stat['households'];
                                ?>
                                    <tr>
                                        <td><?= reportEsc($name) ?></td>
                                        <td><?= number_format($stat['residents']) ?></td>
                                        <td><?= number_format($stat['male']) ?></td>
                                        <td><?= number_format($stat['female']) ?></td>
                                        <td><?= number_format($stat['seniors']) ?></td>
                                        <td><?= number_format($stat['households']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Total</th>
                                    <th><?= number_format($sumRes) ?></th>
                                    <th><?= number_format($sumMale) ?></th>
                                    <th><?= number_format($sumFemale) ?></th>
                                    <th><?= number_format($sumSenior) ?></th>
                                    <th><?= number_format($sumHh) ?></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>

                <!-- ============================================ CERTIFICATES / DOCUMENTS / NON-RESIDENTS -->
                <?php if ($certData || $docData || $nonResData): ?>
                <div class="report-grid">

                    <?php if ($certData): ?>
                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Certificate Requests</h2></div>
                        <div class="report-panel-body">
                            <?= reportBars($certStatusItems, $certData['total']) ?>
                            <dl class="report-facts">
                                <div><dt>Total requests</dt><dd><?= number_format($certData['total']) ?></dd></div>
                                <div><dt>Issued this month</dt><dd><?= number_format($certData['issuedMonth']) ?></dd></div>
                                <div><dt>Fees collected (all issued)</dt><dd><?= reportEsc(bms_money($certData['fees'])) ?></dd></div>
                                <div><dt>Fees collected this month</dt><dd><?= reportEsc(bms_money($certData['feesMonth'])) ?></dd></div>
                            </dl>
                        </div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Certificates by Type</h2></div>
                        <div class="report-panel-body wide-labels"><?= reportBars($certTypeItems, $certData['total']) ?></div>
                    </section>
                    <?php endif; ?>

                    <?php if ($docData): ?>
                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Documents</h2></div>
                        <div class="report-panel-body">
                            <?= reportBars($docData['statusItems'], $docData['total']) ?>
                            <dl class="report-facts">
                                <div><dt>Total documents</dt><dd><?= number_format($docData['total']) ?></dd></div>
                                <div><dt>Uploaded this month</dt><dd><?= number_format($docData['uploadedMonth']) ?></dd></div>
                                <div><dt>Storage used</dt><dd><?= reportEsc(bms_format_bytes($docData['bytes'])) ?></dd></div>
                            </dl>
                        </div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Documents by Category</h2></div>
                        <div class="report-panel-body wide-labels"><?= reportBars($docData['categoryItems'], $docData['total']) ?></div>
                    </section>
                    <?php endif; ?>

                    <?php if ($nonResData): ?>
                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Non-Residents</h2></div>
                        <div class="report-panel-body">
                            <?= reportBars($nonResStatusItems, $nonResData['total']) ?>
                            <dl class="report-facts">
                                <div><dt>Total records</dt><dd><?= number_format($nonResData['total']) ?></dd></div>
                                <div><dt>Recorded this month</dt><dd><?= number_format($nonResData['recordedMonth']) ?></dd></div>
                                <div><dt>Senior citizens (60+)</dt><dd><?= number_format($nonResData['seniors']) ?></dd></div>
                                <div><dt>Minors (below 18)</dt><dd><?= number_format($nonResData['minors']) ?></dd></div>
                            </dl>
                        </div>
                    </section>

                    <section class="dashboard-panel">
                        <div class="panel-header"><h2>Non-Resident Purposes</h2></div>
                        <div class="report-panel-body wide-labels"><?= reportBars($nonResData['purposeItems'], $nonResData['total']) ?></div>
                    </section>
                    <?php endif; ?>

                </div>
                <?php endif; ?>

                <p class="report-footnote">
                    Generated <?= reportEsc($generatedAt->format('F j, Y \a\t g:i A')) ?>
                    by <?= reportEsc($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'user') ?>.
                    Age is calculated from each resident's date of birth as of today.
                    Household counts include every household and every resident linked to it, whatever the resident filter above.
                    Certificate, document and non-resident figures always cover all of their records.
                </p>

                <?php endif; ?>

            </section>

            <footer class="main-footer">
                <span>
                    © 2026 Barangay Management System.
                    All rights reserved.
                </span>
            </footer>

        </main>

    </div>

    <script src="../js/dashboard.js"></script>

</body>

</html>
