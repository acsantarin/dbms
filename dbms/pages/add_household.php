<?php
// Create a household with a database-generated unique household code.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

function addHouseholdEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function addHouseholdPost(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

$errors = [];
$old = [
    'head_resident_id' => '',
    'house_number' => '',
    'street' => '',
    'purok' => '',
    'address' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $default) {
        $old[$key] = addHouseholdPost($key);
    }

    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        $errors[] = 'The security check failed. Refresh the page and try again.';
    }

    if ($old['head_resident_id'] === '' || !ctype_digit($old['head_resident_id']) || (int) $old['head_resident_id'] < 1) {
        $errors[] = 'Select an active resident who is not already assigned to a household as the household head.';
    }
    if ($old['house_number'] !== '' && strlen($old['house_number']) > 30) {
        $errors[] = 'House / block number must be 30 characters or fewer.';
    }
    if ($old['street'] !== '' && strlen($old['street']) > 100) {
        $errors[] = 'Street must be 100 characters or fewer.';
    }
    if (!in_array($old['purok'], ['Purok 1', 'Purok 2', 'Purok 3', 'Purok 4', 'Purok 5', 'Purok 6'], true)) {
        $errors[] = 'Select a valid Purok / Sitio.';
    }
    if ($old['address'] === '' || strlen($old['address']) > 255) {
        $errors[] = 'Complete address is required and must be 255 characters or fewer.';
    }

    if (!$errors) {
        $houseNumber = $old['house_number'] === '' ? null : $old['house_number'];
        $street = $old['street'] === '' ? null : $old['street'];
        $purok = $old['purok'];
        $address = $old['address'];
        // Newly created households are active by default. Status changes can be
        // handled later through household editing without creating inactive homes by mistake.
        $status = 'Active';
        $headResidentId = (int) $old['head_resident_id'];
        $transactionStarted = false;
        $headFullName = '';

        try {
            $conn->begin_transaction();
            $transactionStarted = true;

            // Lock and verify the selected resident so the same person cannot be
            // assigned as head of two households if two users submit simultaneously.
            $headStmt = $conn->prepare(
                "SELECT first_name, middle_name, last_name, suffix
                 FROM residents
                 WHERE resident_id = ? AND resident_status = 'Active' AND household_id IS NULL
                 LIMIT 1 FOR UPDATE"
            );
            $headStmt->bind_param('i', $headResidentId);
            $headStmt->execute();
            $headRow = $headStmt->get_result()->fetch_assoc();
            $headStmt->close();

            if (!$headRow) {
                throw new RuntimeException('HEAD_NOT_ELIGIBLE');
            }
            $headParts = array_filter(
                [$headRow['first_name'], $headRow['middle_name'], $headRow['last_name'], $headRow['suffix']],
                static fn($part) => $part !== null && trim((string) $part) !== ''
            );
            $headFullName = implode(' ', $headParts);

            // Insert with a private temporary unique value, then replace it with
            // a human-readable code based on the generated primary key.
            $temporaryCode = 'TMP-' . bin2hex(random_bytes(8)); // 20 chars; never visible until commit.
            $insert = $conn->prepare(
                'INSERT INTO households (household_code, house_number, street, purok, address, status)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param('ssssss', $temporaryCode, $houseNumber, $street, $purok, $address, $status);
            $insert->execute();
            $insert->close();

            $newHouseholdId = (int) $conn->insert_id;
            $codeNumber = $newHouseholdId;
            $codeSaved = false;

            // The unique index on household_code is the final safeguard against duplicates.
            // If an older manually assigned HH code collides, move to the next number.
            for ($attempt = 0; $attempt < 1000; $attempt++, $codeNumber++) {
                $candidateCode = 'HH-' . str_pad((string) $codeNumber, 4, '0', STR_PAD_LEFT);
                $update = $conn->prepare('UPDATE households SET household_code = ? WHERE household_id = ?');
                $update->bind_param('si', $candidateCode, $newHouseholdId);
                try {
                    $update->execute();
                    $update->close();
                    $codeSaved = true;
                    break;
                } catch (mysqli_sql_exception $e) {
                    $update->close();
                    if ((int) $e->getCode() === 1062) {
                        continue;
                    }
                    throw $e;
                }
            }

            if (!$codeSaved) {
                throw new RuntimeException('Could not generate an available household code.');
            }

            // Assign the newly created household to its selected head as part of
            // this same transaction. If this update fails, household creation rolls back.
            $assignHead = $conn->prepare(
                "UPDATE residents
                 SET household_id = ?, household_role = 'Household Head'
                 WHERE resident_id = ? AND household_id IS NULL AND resident_status = 'Active'"
            );
            $assignHead->bind_param('ii', $newHouseholdId, $headResidentId);
            $assignHead->execute();
            $assignedRows = $assignHead->affected_rows;
            $assignHead->close();
            if ($assignedRows !== 1) {
                throw new RuntimeException('HEAD_NOT_ELIGIBLE');
            }

            $conn->commit();
            $_SESSION['household_success_message'] = 'Household ' . $candidateCode . ' created successfully. ' . $headFullName . ' was assigned as the household head.';
            header('Location: households.php');
            exit;
        } catch (Throwable $e) {
            if ($transactionStarted) {
                try { $conn->rollback(); } catch (Throwable $rollbackError) { error_log('Household rollback failed: ' . $rollbackError->getMessage()); }
            }
            if ($e->getMessage() === 'HEAD_NOT_ELIGIBLE') {
                $errors[] = 'The selected resident is no longer available. They may already belong to a household. Refresh the page and select another active resident.';
            } else {
                error_log('Household creation failed: ' . $e->getMessage());
                $errors[] = 'The household could not be saved. Please check the details and try again.';
            }
        }
    }
}

// The head selector includes active residents who do not yet belong to a household.
$availableHeads = [];
$headLoadError = false;
try {
    $headsResult = $conn->query(
        "SELECT resident_id, resident_code, first_name, middle_name, last_name, suffix,
                house_number, street, purok, address
         FROM residents
         WHERE resident_status = 'Active' AND household_id IS NULL
         ORDER BY last_name ASC, first_name ASC"
    );
    while ($headRow = $headsResult->fetch_assoc()) {
        $headParts = array_filter(
            [$headRow['first_name'], $headRow['middle_name'], $headRow['last_name'], $headRow['suffix']],
            static fn($part) => $part !== null && trim((string) $part) !== ''
        );
        $headRow['full_name'] = implode(' ', $headParts);
        $availableHeads[] = $headRow;
    }
    $headsResult->free();
} catch (Throwable $e) {
    error_log('Unable to load household-head options: ' . $e->getMessage());
    $headLoadError = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Household | Barangay Management System</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/households.css">
    <link rel="stylesheet" href="../css/profile-menu.css">
    <script src="../js/profile-menu.js" defer></script>
    <style>
        body { font-family: Inter, Arial, sans-serif; }
        .household-form-content { padding: 28px 32px; }
        .form-heading { display:flex; justify-content:space-between; gap:18px; align-items:flex-start; flex-wrap:wrap; margin-bottom:22px; }
        .form-heading h1 { margin:10px 0 6px; color:#0f2748; }
        .form-heading p { margin:0; color:#64748b; }
        .back-link { color:#0757e9; text-decoration:none; font-weight:600; }
        .form-card { background:#fff; border:1px solid #dbe5f1; border-radius:14px; margin-bottom:18px; overflow:hidden; }
        .form-card h2 { margin:0; padding:18px 22px; border-bottom:1px solid #e2e8f0; font-size:18px; color:#15345a; }
        .form-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px; padding:22px; }
        .field { display:flex; flex-direction:column; gap:7px; min-width:0; }
        .field.full { grid-column:1/-1; }
        .field label { font-size:13px; font-weight:600; color:#243b5a; }
        .field input,.field select,.field textarea { width:100%; box-sizing:border-box; padding:12px; border:1px solid #cbd8e8; border-radius:8px; background:#fff; color:#0f172a; font:inherit; font-size:14px; }
        .field textarea { resize:vertical; min-height:86px; }
        .field small { color:#64748b; font-size:12px; }
        .code-note { border:1px solid #bfdbfe; background:#eff6ff; color:#1e40af; border-radius:9px; padding:14px 16px; line-height:1.5; }
        .resident-search { width:100%; box-sizing:border-box; padding:12px; border:1px solid #cbd8e8; border-radius:8px; background:#fff; color:#0f172a; font:inherit; font-size:14px; margin-bottom:8px; }
        .field .head-help { margin-top:3px; line-height:1.45; }
        .head-empty { padding:12px 14px; margin-top:10px; border:1px solid #fde68a; border-radius:8px; background:#fffbeb; color:#92400e; }
        .field select option[hidden] { display:none; }
        .notice { padding:13px 16px; border-radius:9px; margin-bottom:18px; }
        .error { background:#fff1f2; border:1px solid #fecdd3; color:#9f1239; }
        .actions { display:flex; gap:12px; justify-content:flex-end; flex-wrap:wrap; padding:8px 0 22px; }
        .actions button,.actions a { display:inline-flex; align-items:center; justify-content:center; border-radius:8px; padding:12px 18px; font:inherit; font-weight:600; text-decoration:none; cursor:pointer; }
        .save-button { background:#155eef; color:#fff; border:1px solid #155eef; }
        .save-button:disabled { opacity:.5; cursor:not-allowed; }
        .cancel-button { background:#fff; color:#1e3a5f; border:1px solid #cbd8e8; }
        @media(max-width:800px){ .form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.household-form-content{padding:22px 16px;} }
    </style>
</head>
<body>
<div class="dashboard-wrapper">
    <?php require __DIR__ . '/../includes/sidebar.php'; ?>
    <main class="main-content">
        <header class="top-header">
            <button class="menu-button" id="menuButton" type="button">☰</button>
            <div class="welcome-area"><span class="welcome-small">Welcome back,</span><h2><?= addHouseholdEscape($_SESSION['role'] ?? 'Barangay Staff') ?> 👋</h2></div>
            <div class="header-right">
                <button class="notification-button" type="button">🔔</button>
                <?php require __DIR__ . '/../includes/profile_menu.php'; ?>
            </div>
        </header>
        <section class="household-form-content">
            <div class="form-heading">
                <div>
                    <a class="back-link" href="households.php">← Back to Households</a>
                    <h1>Add Household</h1>
                    <p>Select a registered resident as the household head, then confirm the household's address.</p>
                </div>
            </div>

            <?php if ($errors): ?>
                <div class="notice error" role="alert"><strong>Please check the following:</strong><ul><?php foreach ($errors as $error): ?><li><?= addHouseholdEscape($error) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>

            <div class="code-note"><strong>Automatic household code:</strong> A unique code such as <strong>HH-0001</strong> will be generated when you save. The selected resident will be assigned as the household head automatically.</div>

            <form method="POST" action="add_household.php" style="margin-top:18px;">
                <input type="hidden" name="csrf_token" value="<?= addHouseholdEscape($_SESSION['csrf_token'] ?? '') ?>">
                <section class="form-card">
                    <h2>Select Household Head</h2>
                    <div class="form-grid">
                        <div class="field full">
                            <label for="headSearch">Search Registered Residents *</label>
                            <input class="resident-search" type="search" id="headSearch" placeholder="Search by name, resident code, Purok, or address..." autocomplete="off">
                            <select id="head_resident_id" name="head_resident_id" required <?= ($headLoadError || !$availableHeads) ? 'disabled' : '' ?>>
                                <option value="">Select an active, unassigned resident</option>
                                <?php foreach ($availableHeads as $headOption): ?>
                                    <?php
                                        $headOptionId = (string) $headOption['resident_id'];
                                        $headSearchText = strtolower($headOption['full_name'] . ' ' . $headOption['resident_code'] . ' ' . $headOption['purok'] . ' ' . $headOption['address']);
                                        $headDisplay = $headOption['full_name'] . ' — ' . $headOption['resident_code'] . ' — ' . $headOption['purok'];
                                    ?>
                                    <option
                                        value="<?= addHouseholdEscape($headOptionId) ?>"
                                        data-search="<?= addHouseholdEscape($headSearchText) ?>"
                                        data-house-number="<?= addHouseholdEscape($headOption['house_number'] ?? '') ?>"
                                        data-street="<?= addHouseholdEscape($headOption['street'] ?? '') ?>"
                                        data-purok="<?= addHouseholdEscape($headOption['purok'] ?? '') ?>"
                                        data-address="<?= addHouseholdEscape($headOption['address'] ?? '') ?>"
                                        <?= (($old['head_resident_id'] ?? '') === $headOptionId) ? 'selected' : '' ?>
                                    ><?= addHouseholdEscape($headDisplay) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="head-help">Only active residents who are not assigned to a household are shown. Selecting a resident fills the address fields below; you can still correct them if needed.</small>
                            <?php if ($headLoadError): ?>
                                <div class="head-empty">Resident choices could not be loaded. Refresh the page or check the database connection.</div>
                            <?php elseif (!$availableHeads): ?>
                                <div class="head-empty">No eligible residents are available. <a href="add_resident.php">Register an active resident</a> first, or edit an existing resident so they are active and not assigned to a household.</div>
                            <?php else: ?>
                                <div class="head-empty" id="noHeadResults" hidden>No residents match that search. Try another name or resident code.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>

                <section class="form-card">
                    <h2>Household Address Information</h2>
                    <div class="form-grid">
                        <div class="field"><label for="house_number">House / Block Number</label><input id="house_number" name="house_number" maxlength="30" value="<?= addHouseholdEscape($old['house_number']) ?>" placeholder="e.g. 12-A"></div>
                        <div class="field"><label for="street">Street</label><input id="street" name="street" maxlength="100" value="<?= addHouseholdEscape($old['street']) ?>" placeholder="Street name"></div>
                        <div class="field"><label for="purok">Purok / Sitio *</label><select id="purok" name="purok" required><option value="">Select Purok / Sitio</option><?php foreach (['Purok 1','Purok 2','Purok 3','Purok 4','Purok 5','Purok 6'] as $purokOption): ?><option value="<?= addHouseholdEscape($purokOption) ?>" <?= $old['purok'] === $purokOption ? 'selected' : '' ?>><?= addHouseholdEscape($purokOption) ?></option><?php endforeach; ?></select></div>
                        <div class="field full"><label for="address">Complete Address *</label><textarea id="address" name="address" maxlength="255" required placeholder="Enter the complete household address"><?= addHouseholdEscape($old['address']) ?></textarea><small>Include enough detail to identify the household's location.</small></div>
                    </div>
                </section>
                <div class="actions">
                    <a class="cancel-button" href="households.php">Cancel</a>
                    <button class="save-button" type="submit" <?= ($headLoadError || !$availableHeads) ? 'disabled title="An eligible household head must be available first."' : '' ?>>Save Household</button>
                </div>
            </form>
        </section>
        <footer class="main-footer"><span>© 2026 Barangay Management System. All rights reserved.</span><span><?= htmlspecialchars(bms_info()['footer'], ENT_QUOTES, 'UTF-8') ?></span></footer>
    </main>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const menuButton = document.getElementById('menuButton');
    const sidebar = document.getElementById('sidebar');
    if (menuButton && sidebar) menuButton.addEventListener('click', () => sidebar.classList.toggle('active'));

    const headSearch = document.getElementById('headSearch');
    const headSelect = document.getElementById('head_resident_id');
    const noResults = document.getElementById('noHeadResults');
    const houseNumber = document.getElementById('house_number');
    const street = document.getElementById('street');
    const purok = document.getElementById('purok');
    const address = document.getElementById('address');

    if (headSearch && headSelect) {
        const residentOptions = Array.from(headSelect.options).filter(option => option.value !== '');
        const filterResidents = function () {
            const query = headSearch.value.trim().toLowerCase();
            let matchCount = 0;
            residentOptions.forEach(option => {
                const matches = query === '' || (option.dataset.search || '').includes(query);
                const selected = option.value === headSelect.value;
                option.hidden = !matches && !selected;
                option.disabled = !matches && !selected;
                if (matches) matchCount++;
            });
            if (noResults) noResults.hidden = query === '' || matchCount > 0;
        };
        headSearch.addEventListener('input', filterResidents);
        headSelect.addEventListener('change', function () {
            const selectedOption = headSelect.options[headSelect.selectedIndex];
            if (!selectedOption || !selectedOption.value) return;
            if (houseNumber) houseNumber.value = selectedOption.dataset.houseNumber || '';
            if (street) street.value = selectedOption.dataset.street || '';
            if (purok) {
                const headPurok = selectedOption.dataset.purok || '';
                if (Array.from(purok.options).some(option => option.value === headPurok)) {
                    purok.value = headPurok;
                }
            }
            if (address) address.value = selectedOption.dataset.address || '';
            headSearch.value = '';
            filterResidents();
        });
        filterResidents();
    }
});
</script>
</body>
</html>
