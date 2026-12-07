<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// DASHBOARD PAGE
// ============================================================
//
// NOTE:
// Summary cards and the population summary are read from the
// residents / households tables (read-only).
// Recent Activities mixes the newest residents, certificates,
// documents and non-residents. A table that cannot be read is
// simply left out of that list.
// If the database cannot be read, the page still opens and shows "-".
// The Non-Residents card reads a table named non_residents only if
// that table exists; otherwise it shows "-".
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

function dashEsc($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function dashPct(int $part, int $total): string
{
    return $total > 0 ? number_format($part * 100 / $total, 1) . '%' : '0.0%';
}

/** "First Middle Last Suffix" from a database row (empty when the row has no name). */
function dashName(array $row): string
{
    $parts = array_filter(
        [$row['first_name'] ?? null, $row['middle_name'] ?? null, $row['last_name'] ?? null, $row['suffix'] ?? null],
        static fn($part) => $part !== null && trim((string) $part) !== ''
    );
    return implode(' ', $parts);
}

$dashLoaded = false;
$dashTotal = $dashMale = $dashFemale = $dashSeniors = $dashMinors = 0;
$dashHouseholds = 0;
$dashNonResidents = null;   // null = no non_residents table to read
$dashRecent = [];

try {
    $dashResult = $conn->query(
        "SELECT COUNT(*) AS total,
                SUM(sex = 'Male') AS male,
                SUM(sex = 'Female') AS female,
                SUM(TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) >= 60) AS seniors,
                SUM(TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) < 18) AS minors
         FROM residents"
    );
    $dashRow = $dashResult->fetch_assoc();
    $dashResult->free();
    $dashTotal   = (int) ($dashRow['total'] ?? 0);
    $dashMale    = (int) ($dashRow['male'] ?? 0);
    $dashFemale  = (int) ($dashRow['female'] ?? 0);
    $dashSeniors = (int) ($dashRow['seniors'] ?? 0);
    $dashMinors  = (int) ($dashRow['minors'] ?? 0);

    $dashResult = $conn->query('SELECT COUNT(*) AS total FROM households');
    $dashHouseholds = (int) ($dashResult->fetch_assoc()['total'] ?? 0);
    $dashResult->free();

    $dashResult = $conn->query(
        "SELECT first_name, middle_name, last_name, suffix, registration_date, created_at
         FROM residents
         ORDER BY created_at DESC, resident_id DESC
         LIMIT 5"
    );
    while ($dashRow = $dashResult->fetch_assoc()) {
        $dashRecent[] = [
            'when'  => (string) $dashRow['created_at'],
            'date'  => (string) ($dashRow['registration_date'] ?? ''),
            'icon'  => '+',
            'class' => 'green-activity',
            'html'  => 'New resident <strong>' . dashEsc(dashName($dashRow)) . '</strong> has been registered.',
        ];
    }
    $dashResult->free();
    $dashLoaded = true;
} catch (Throwable $e) {
    error_log('Dashboard summary could not be loaded: ' . $e->getMessage());
}

// Newest certificates, documents and non-residents for the same list.
// Each one is read on its own, so a table that is missing only hides its own lines.
try {
    $dashResult = $conn->query(
        "SELECT c.certificate_type, c.status, c.request_date, c.release_date, c.updated_at,
                r.first_name, r.middle_name, r.last_name, r.suffix
         FROM certificates c
         LEFT JOIN residents r ON r.resident_id = c.resident_id
         ORDER BY c.updated_at DESC, c.certificate_id DESC
         LIMIT 5"
    );
    while ($dashRow = $dashResult->fetch_assoc()) {
        $dashWho = dashName($dashRow);
        $dashType = '<strong>' . dashEsc($dashRow['certificate_type']) . '</strong>';

        if ($dashRow['status'] === 'Released') {
            $dashText = $dashType . ' was issued' . ($dashWho !== '' ? ' to ' . dashEsc($dashWho) : '') . '.';
            $dashDate = (string) ($dashRow['release_date'] ?? '');
        } elseif ($dashRow['status'] === 'Rejected') {
            $dashText = 'The ' . $dashType . ' request' . ($dashWho !== '' ? ' of ' . dashEsc($dashWho) : '') . ' was rejected.';
            $dashDate = substr((string) $dashRow['updated_at'], 0, 10);
        } else {
            $dashText = $dashType . ' was requested' . ($dashWho !== '' ? ' by ' . dashEsc($dashWho) : '') . '.';
            $dashDate = (string) ($dashRow['request_date'] ?? '');
        }

        $dashRecent[] = [
            'when'  => (string) $dashRow['updated_at'],
            'date'  => $dashDate,
            'icon'  => '▣',
            'class' => 'purple-activity',
            'html'  => $dashText,
        ];
    }
    $dashResult->free();
} catch (Throwable $e) {
    error_log('Dashboard certificates unavailable: ' . $e->getMessage());
}

try {
    $dashResult = $conn->query(
        "SELECT d.document_type, d.created_at,
                r.first_name, r.middle_name, r.last_name, r.suffix
         FROM documents d
         LEFT JOIN residents r ON r.resident_id = d.resident_id
         ORDER BY d.created_at DESC, d.document_id DESC
         LIMIT 5"
    );
    while ($dashRow = $dashResult->fetch_assoc()) {
        $dashWho = dashName($dashRow);
        $dashRecent[] = [
            'when'  => (string) $dashRow['created_at'],
            'date'  => substr((string) $dashRow['created_at'], 0, 10),
            'icon'  => '↑',
            'class' => 'orange-activity',
            'html'  => '<strong>' . dashEsc($dashRow['document_type']) . '</strong> was uploaded'
                . ($dashWho !== '' ? ' for ' . dashEsc($dashWho) : '') . '.',
        ];
    }
    $dashResult->free();
} catch (Throwable $e) {
    error_log('Dashboard documents unavailable: ' . $e->getMessage());
}

try {
    $dashResult = $conn->query(
        "SELECT first_name, middle_name, last_name, suffix, arrival_date, created_at
         FROM non_residents
         ORDER BY created_at DESC, non_resident_id DESC
         LIMIT 5"
    );
    while ($dashRow = $dashResult->fetch_assoc()) {
        $dashRecent[] = [
            'when'  => (string) $dashRow['created_at'],
            'date'  => (string) ($dashRow['arrival_date'] ?? ''),
            'icon'  => '+',
            'class' => 'blue-activity',
            'html'  => 'Non-resident <strong>' . dashEsc(dashName($dashRow)) . '</strong> has been recorded.',
        ];
    }
    $dashResult->free();
} catch (Throwable $e) {
    error_log('Dashboard non-residents unavailable: ' . $e->getMessage());
}

// Newest first, five lines in total.
usort($dashRecent, static fn(array $a, array $b): int => strcmp($b['when'], $a['when']));
$dashRecent = array_slice($dashRecent, 0, 5);

// Optional: only used when a non_residents table already exists.
try {
    $dashResult = $conn->query("SHOW TABLES LIKE 'non_residents'");
    $dashHasNonResidents = $dashResult->num_rows > 0;
    $dashResult->free();
    if ($dashHasNonResidents) {
        $dashResult = $conn->query('SELECT COUNT(*) AS total FROM non_residents');
        $dashNonResidents = (int) ($dashResult->fetch_assoc()['total'] ?? 0);
        $dashResult->free();
    }
} catch (Throwable $e) {
    error_log('Dashboard non-resident count unavailable: ' . $e->getMessage());
    $dashNonResidents = null;
}

$dashDash = '-';
$dashShow = static fn(?int $value): string => ($value === null || !$dashLoaded && $value === 0)
    ? $dashDash
    : number_format($value);

// Male / female donut drawn from the real split.
if ($dashTotal > 0) {
    $dashMaleDeg = round($dashMale * 100 / $dashTotal, 1);
    $dashDonut = 'conic-gradient(#3b82f6 0% ' . $dashMaleDeg . '%, #f472b6 ' . $dashMaleDeg . '% 100%)';
} else {
    $dashDonut = 'conic-gradient(#e2e8f0 0% 100%)';
}

$dashNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard | Barangay Management System</title>


    <!-- Google Font -->
    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">


    <!-- Dashboard CSS -->
    <link rel="stylesheet"
          href="../css/dashboard.css">
    <link rel="stylesheet" href="../css/profile-menu.css">

    <script src="../js/profile-menu.js" defer></script>
</head>


<body>


    <!-- ========================================================
         DASHBOARD WRAPPER
         ======================================================== -->

    <div class="dashboard-wrapper">


        <!-- ====================================================
             SIDEBAR
             ==================================================== -->

        <?php require __DIR__ . '/../includes/sidebar.php'; ?>



        <!-- ====================================================
             MAIN CONTENT
             ==================================================== -->

        <main class="main-content">


            <!-- =================================================
                 TOP HEADER
                 ================================================= -->

            <header class="top-header">


                <!-- Mobile Sidebar Button -->

                <button class="menu-button"
                        id="menuButton">

                    ☰

                </button>


                <!-- Welcome -->

                <div class="welcome-area">

                    <span class="welcome-small">
                        Welcome back,
                    </span>

                    <h2>
                        <?= htmlspecialchars((string) ($_SESSION['role'] ?? 'Barangay Staff'), ENT_QUOTES, 'UTF-8') ?> 👋
                    </h2>

                </div>


                <!-- Header Right -->

                <div class="header-right">


                    <!-- Notification -->

                    <button class="notification-button">

                        🔔

                    </button>


                    <!-- User Profile -->

                    <?php require __DIR__ . '/../includes/profile_menu.php'; ?>

                </div>


            </header>



            <!-- =================================================
                 PAGE CONTENT
                 ================================================= -->

            <section class="content-area">

                <?php if (!$dashLoaded): ?>
                    <div role="alert" style="margin: 0 0 18px; padding: 12px 14px; color: #991b1b; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; font-size: 14px;">
                        The dashboard figures could not be loaded right now. Please check the database connection and refresh the page.
                    </div>
                <?php endif; ?>



                <!-- Page Heading -->

                <div class="page-heading">


                    <div>

                        <h1>
                            Dashboard
                        </h1>

                        <p>
                            Overview of Barangay Records
                        </p>

                    </div>


                    <!-- Date -->

                    <div class="current-date">

                        <span>
                            📅
                        </span>

                        <span>
                            <?= dashEsc($dashNow->format('F j, Y')) ?> | <?= dashEsc($dashNow->format('l')) ?>
                        </span>

                    </div>


                </div>



                <!-- =================================================
                     SUMMARY CARDS
                     ================================================= -->

                <div class="summary-grid">


                    <!-- Total Residents -->

                    <div class="summary-card residents-card">

                        <div class="card-icon blue-icon">
                            ♟
                        </div>

                        <div class="card-information">

                            <span class="card-number">
                                <?= dashEsc($dashShow($dashTotal)) ?>
                            </span>

                            <span class="card-title">
                                Total Residents
                            </span>

                        </div>

                        <a href="residents.php"
                           class="card-link">

                            View all →

                        </a>

                    </div>


                    <!-- Total Households -->

                    <div class="summary-card households-card">

                        <div class="card-icon green-icon">
                            ⌂
                        </div>

                        <div class="card-information">

                            <span class="card-number">
                                <?= dashEsc($dashShow($dashHouseholds)) ?>
                            </span>

                            <span class="card-title">
                                Total Households
                            </span>

                        </div>

                        <a href="households.php"
                           class="card-link">

                            View all →

                        </a>

                    </div>


                    <!-- Senior Citizens -->

                    <div class="summary-card seniors-card">

                        <div class="card-icon purple-icon">
                            ♙
                        </div>

                        <div class="card-information">

                            <span class="card-number">
                                <?= dashEsc($dashShow($dashSeniors)) ?>
                            </span>

                            <span class="card-title">
                                Senior Citizens
                            </span>

                        </div>

                        <a href="residents.php"
                           class="card-link">

                            View all →

                        </a>

                    </div>


                    <!-- Non-Residents -->

                    <div class="summary-card nonresident-card">

                        <div class="card-icon orange-icon">
                            ♟
                        </div>

                        <div class="card-information">

                            <span class="card-number">
                                <?= dashEsc($dashShow($dashNonResidents)) ?>
                            </span>

                            <span class="card-title">
                                Non-Residents
                            </span>

                        </div>

                        <a href="non_residents.php"
                           class="card-link">

                            View all →

                        </a>

                    </div>


                </div>



                <!-- =================================================
                     TWO COLUMN SECTION
                     ================================================= -->

                <div class="dashboard-columns">


                    <!-- =============================================
                         RECENT ACTIVITIES
                         ============================================= -->

                    <section class="dashboard-panel recent-panel">


                        <div class="panel-header">

                            <h2>
                                Recent Activities
                            </h2>

                            <a href="residents.php">
                                View all
                            </a>

                        </div>


                        <div class="activity-list">

                            <?php if (!$dashRecent): ?>
                                <div class="activity-item">
                                    <div class="activity-details">
                                        <p>No recent activity yet.</p>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php foreach ($dashRecent as $dashActivity): ?>
                                <div class="activity-item">

                                    <div class="activity-icon <?= dashEsc($dashActivity['class']) ?>">
                                        <?= dashEsc($dashActivity['icon']) ?>
                                    </div>

                                    <div class="activity-details">

                                        <p>
                                            <?= $dashActivity['html'] /* already escaped when it was built */ ?>
                                        </p>

                                        <span>
                                            <?php
                                            $dashWhen = DateTimeImmutable::createFromFormat('!Y-m-d', $dashActivity['date']);
                                            echo dashEsc($dashWhen ? $dashWhen->format('F j, Y') : '');
                                            ?>
                                        </span>

                                    </div>

                                </div>
                            <?php endforeach; ?>

                        </div>

                    </section>



                    <!-- =============================================
                         POPULATION SUMMARY
                         ============================================= -->

                    <section class="dashboard-panel population-panel">


                        <div class="panel-header">

                            <h2>
                                Population Summary
                            </h2>

                        </div>


                        <div class="population-content">


                            <!-- CSS Donut Chart -->

                            <div class="donut-chart" style="background: <?= $dashDonut ?>;">

                                <div class="donut-center">

                                    <strong>
                                        <?= dashEsc($dashShow($dashTotal)) ?>
                                    </strong>

                                    <span>
                                        Total Population
                                    </span>

                                </div>

                            </div>


                            <!-- Population Details -->

                            <div class="population-details">


                                <div class="population-row">

                                    <span class="population-label">

                                        <span class="legend blue-legend"></span>

                                        Male

                                    </span>

                                    <strong>
                                        <?= number_format($dashMale) ?> (<?= dashPct($dashMale, $dashTotal) ?>)
                                    </strong>

                                </div>


                                <div class="population-row">

                                    <span class="population-label">

                                        <span class="legend pink-legend"></span>

                                        Female

                                    </span>

                                    <strong>
                                        <?= number_format($dashFemale) ?> (<?= dashPct($dashFemale, $dashTotal) ?>)
                                    </strong>

                                </div>


                                <div class="population-row">

                                    <span class="population-label">

                                        <span class="legend green-legend"></span>

                                        Senior Citizens

                                    </span>

                                    <strong>
                                        <?= number_format($dashSeniors) ?> (<?= dashPct($dashSeniors, $dashTotal) ?>)
                                    </strong>

                                </div>


                                <div class="population-row">

                                    <span class="population-label">

                                        <span class="legend purple-legend"></span>

                                        Minors (Below 18)

                                    </span>

                                    <strong>
                                        <?= number_format($dashMinors) ?> (<?= dashPct($dashMinors, $dashTotal) ?>)
                                    </strong>

                                </div>


                            </div>

                        </div>


                    </section>


                </div>



                <!-- =================================================
                     QUICK ACTIONS
                     ================================================= -->

                <section class="dashboard-panel quick-actions-panel">


                    <div class="panel-header">

                        <h2>
                            Quick Actions
                        </h2>

                    </div>


                    <div class="quick-actions-grid">


                        <!-- Add Resident -->

                        <a href="add_resident.php"
                           class="quick-action blue-action">

                            <div class="quick-action-icon">
                                +
                            </div>

                            <span>
                                Add Resident
                            </span>

                        </a>


                        <!-- Add Non-Resident -->

                        <a href="non_residents.php?new=1"
                           class="quick-action green-action">

                            <div class="quick-action-icon">
                                +
                            </div>

                            <span>
                                Add Non-Resident
                            </span>

                        </a>


                        <!-- Certificate -->

                        <a href="certificates.php?new=1"
                           class="quick-action purple-action">

                            <div class="quick-action-icon">
                                ▣
                            </div>

                            <span>
                                Issue Certificate
                            </span>

                        </a>


                        <!-- Upload -->

                        <a href="documents.php?new=1"
                           class="quick-action orange-action">

                            <div class="quick-action-icon">
                                ↑
                            </div>

                            <span>
                                Upload Document
                            </span>

                        </a>


                        <!-- Email -->

                        <a href="documents.php"
                           class="quick-action pink-action">

                            <div class="quick-action-icon">
                                ✉
                            </div>

                            <span>
                                Send Document<br>
                                via Email
                            </span>

                        </a>


                    </div>

                </section>


            </section>



            <!-- =================================================
                 FOOTER
                 ================================================= -->

            <footer class="main-footer">

                <span>
                    © 2026 Barangay Management System.
                    All rights reserved.
                </span>

                <span>
                    <?= dashEsc(bms_info()['footer']) ?>
                </span>

            </footer>


        </main>


    </div>


    <!-- JavaScript -->

    <script src="../js/dashboard.js"></script>

</body>

</html>