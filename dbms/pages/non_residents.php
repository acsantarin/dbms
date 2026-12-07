<?php

// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// NON-RESIDENT MANAGEMENT PAGE - DATABASE CONNECTED
// ============================================================
//
// Everything on this page is saved in the `non_residents` table.
//
//   Add Non-Resident -> saves a new record (code NRES-0001, NRES-0002 ...)
//   View             -> shows the full record
//   Edit             -> changes the record
//
// "Current Address" is the address where the person lives (origin_address).
// "Active Records" are the records whose status is "Currently Staying".
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$today = bms_today();
$todayText = $today->format('Y-m-d');

$pageError = '';
$formErrors = [];
$openForm = false;
$formMode = 'create';

$form = [
    'non_resident_id' => '',
    'first_name'      => '',
    'middle_name'     => '',
    'last_name'       => '',
    'suffix'          => '',
    'sex'             => '',
    'birth_date'      => '',
    'civil_status'    => '',
    'contact_number'  => '',
    'origin_address'  => '',
    'purpose'         => '',
    'status'          => 'Currently Staying',
    'notes'           => '',
];

$civilStatuses = ['Single', 'Married', 'Widowed', 'Separated'];


/**
 * Checks what was typed in the Add / Edit form.
 * Returns [list of problems, cleaned values].
 */
function bms_nonresident_validate(array $form, DateTimeImmutable $today, bool $isEdit, array $civilStatuses): array
{
    $errors = [];

    $firstName = trim($form['first_name']);
    $middleName = trim($form['middle_name']);
    $lastName = trim($form['last_name']);
    $suffix = trim($form['suffix']);
    $contact = trim($form['contact_number']);
    $address = trim($form['origin_address']);
    $purpose = trim($form['purpose']);
    $notes = trim($form['notes']);

    if ($firstName === '') {
        $errors[] = 'Enter the first name.';
    } elseif (bms_strlen($firstName) > 60) {
        $errors[] = 'The first name is too long (60 characters at most).';
    }

    if (bms_strlen($middleName) > 60) {
        $errors[] = 'The middle name is too long (60 characters at most).';
    }

    if ($lastName === '') {
        $errors[] = 'Enter the last name.';
    } elseif (bms_strlen($lastName) > 60) {
        $errors[] = 'The last name is too long (60 characters at most).';
    }

    if (bms_strlen($suffix) > 10) {
        $errors[] = 'The suffix is too long (10 characters at most).';
    }

    if (!in_array($form['sex'], ['Male', 'Female'], true)) {
        $errors[] = 'Choose the sex.';
    }

    $birthDate = bms_parse_date($form['birth_date']);
    if (!$birthDate) {
        $errors[] = 'Enter a valid birth date.';
    } elseif ($birthDate > $today) {
        $errors[] = 'The birth date cannot be in the future.';
    } elseif ((int) $birthDate->format('Y') < 1900) {
        $errors[] = 'The birth date is too far in the past. Please check the year.';
    }

    if (!in_array($form['civil_status'], $civilStatuses, true)) {
        $errors[] = 'Choose the civil status.';
    }

    if ($contact !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $contact)) {
        $errors[] = 'The contact number can only contain digits, spaces, + ( ) and - (7 to 20 characters).';
    }

    if ($address === '') {
        $errors[] = 'Enter the current address.';
    } elseif (bms_strlen($address) > 255) {
        $errors[] = 'The current address is too long (255 characters at most).';
    }

    if ($purpose === '') {
        $errors[] = 'Enter the purpose.';
    } elseif (bms_strlen($purpose) > 255) {
        $errors[] = 'The purpose is too long (255 characters at most).';
    }

    if (bms_strlen($notes) > 2000) {
        $errors[] = 'The notes are too long (2000 characters at most).';
    }

    $status = 'Currently Staying';
    if ($isEdit) {
        if (!in_array($form['status'], ['Currently Staying', 'Departed'], true)) {
            $errors[] = 'Choose the record status.';
        } else {
            $status = $form['status'];
        }
    }

    $clean = [
        'first_name'     => $firstName,
        'middle_name'    => $middleName === '' ? null : $middleName,
        'last_name'      => $lastName,
        'suffix'         => $suffix === '' ? null : $suffix,
        'birth_date'     => $birthDate ? $birthDate->format('Y-m-d') : null,
        'sex'            => $form['sex'],
        'civil_status'   => $form['civil_status'],
        'contact_number' => $contact === '' ? null : $contact,
        'origin_address' => $address,
        'purpose'        => $purpose,
        'status'         => $status,
        'notes'          => $notes === '' ? null : $notes,
    ];

    return [$errors, $clean];
}


// ============================================================
// FORM SUBMISSIONS
// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = bms_post('action');

    if (!bms_csrf_ok()) {

        $pageError = 'Security check failed. Refresh the page and try again.';

    } elseif ($action === 'create_non_resident' || $action === 'update_non_resident') {

        $isEdit = $action === 'update_non_resident';
        $formMode = $isEdit ? 'update' : 'create';
        $openForm = true;

        foreach (array_keys($form) as $field) {
            $form[$field] = bms_post($field);
        }

        [$formErrors, $clean] = bms_nonresident_validate($form, $today, $isEdit, $civilStatuses);

        $recordId = 0;
        if ($isEdit) {
            if (ctype_digit($form['non_resident_id']) && (int) $form['non_resident_id'] > 0) {
                $recordId = (int) $form['non_resident_id'];
            } else {
                $formErrors[] = 'The selected record is not valid.';
            }
        }

        if (!$formErrors && !$isEdit) {

            // ---------- Insert ----------

            $tempCode = bms_temp_code();

            try {
                $conn->begin_transaction();

                $stmt = $conn->prepare(
                    "INSERT INTO non_residents
                        (record_code, first_name, middle_name, last_name, suffix, birth_date, sex, civil_status,
                         contact_number, origin_address, purpose, arrival_date, status, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Currently Staying', ?)"
                );
                $stmt->bind_param(
                    'sssssssssssss',
                    $tempCode,
                    $clean['first_name'],
                    $clean['middle_name'],
                    $clean['last_name'],
                    $clean['suffix'],
                    $clean['birth_date'],
                    $clean['sex'],
                    $clean['civil_status'],
                    $clean['contact_number'],
                    $clean['origin_address'],
                    $clean['purpose'],
                    $todayText,
                    $clean['notes']
                );
                $stmt->execute();
                $newId = (int) $conn->insert_id;
                $stmt->close();

                $newCode = bms_assign_code($conn, 'non_residents', 'non_resident_id', 'record_code', $newId, 'NRES-');

                $conn->commit();

                bms_flash_set(
                    'non_residents',
                    'success',
                    'Non-resident ' . $newCode . ' (' . bms_full_name($clean) . ') was saved.'
                );
                header('Location: non_residents.php');
                exit;
            } catch (Throwable $e) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // nothing more to undo
                }
                error_log('Non-resident could not be saved: ' . $e->getMessage());
                $formErrors[] = 'The record could not be saved. Please try again.';
            }

        } elseif (!$formErrors && $isEdit) {

            // ---------- Update ----------

            try {
                $stmt = $conn->prepare('SELECT record_code FROM non_residents WHERE non_resident_id = ? LIMIT 1');
                $stmt->bind_param('i', $recordId);
                $stmt->execute();
                $existing = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();

                if (!$existing) {
                    $formErrors[] = 'This record could not be found. It may have been removed. Refresh the page.';
                } else {
                    // Leaving "Departed" clears the departure date; entering it records today (kept if already set).
                    $stmt = $conn->prepare(
                        "UPDATE non_residents
                         SET first_name = ?, middle_name = ?, last_name = ?, suffix = ?, birth_date = ?, sex = ?,
                             civil_status = ?, contact_number = ?, origin_address = ?, purpose = ?, notes = ?,
                             status = ?,
                             actual_departure_date = CASE WHEN ? = 'Departed' THEN COALESCE(actual_departure_date, ?) ELSE NULL END
                         WHERE non_resident_id = ?"
                    );
                    $stmt->bind_param(
                        'ssssssssssssssi',
                        $clean['first_name'],
                        $clean['middle_name'],
                        $clean['last_name'],
                        $clean['suffix'],
                        $clean['birth_date'],
                        $clean['sex'],
                        $clean['civil_status'],
                        $clean['contact_number'],
                        $clean['origin_address'],
                        $clean['purpose'],
                        $clean['notes'],
                        $clean['status'],
                        $clean['status'],
                        $todayText,
                        $recordId
                    );
                    $stmt->execute();
                    $stmt->close();

                    bms_flash_set(
                        'non_residents',
                        'success',
                        'Non-resident ' . $existing['record_code'] . ' (' . bms_full_name($clean) . ') was updated.'
                    );
                    header('Location: non_residents.php');
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Non-resident could not be updated: ' . $e->getMessage());
                $formErrors[] = 'The record could not be updated. Please try again.';
            }
        }

    } else {

        $pageError = 'That action is not recognised. Refresh the page and try again.';

    }
}

$flash = bms_flash_get('non_residents');


// ============================================================
// LOAD DATA
// ============================================================

$nonResidents = [];
$dbError = false;

try {
    $result = $conn->query(
        "SELECT non_resident_id, record_code, first_name, middle_name, last_name, suffix, birth_date, sex,
                civil_status, contact_number, origin_address, purpose, arrival_date, actual_departure_date,
                status, notes
         FROM non_residents
         ORDER BY created_at DESC, non_resident_id DESC"
    );
    while ($row = $result->fetch_assoc()) {
        $nonResidents[] = $row;
    }
    $result->free();
} catch (Throwable $e) {
    error_log('Non-residents page could not load: ' . $e->getMessage());
    $dbError = true;
}

$totalNonResidents = 0;
$activeCount = 0;
$seniorCount = 0;
$singleCount = 0;

foreach ($nonResidents as $index => $person) {
    $age = bms_age($person['birth_date'], $today);
    $nonResidents[$index]['_age'] = $age;

    $totalNonResidents++;
    if ($person['status'] === 'Currently Staying') {
        $activeCount++;
    }
    if ($age !== null && $age >= 60) {
        $seniorCount++;
    }
    if ($person['civil_status'] === 'Single') {
        $singleCount++;
    }
}

$barangay = bms_info();

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Non-Residents | Barangay Management System
    </title>


    <!-- Google Font -->

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >


    <!-- CSS -->

    <link
        rel="stylesheet"
        href="../css/non-residents.css"
    >
    <link rel="stylesheet" href="../css/profile-menu.css">
    <link rel="stylesheet" href="../css/records-modal.css">

    <script src="../js/profile-menu.js" defer></script>
</head>


<body>


<div class="dashboard-wrapper">


    <!-- ======================================================
         SIDEBAR
         ====================================================== -->

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>



    <!-- ======================================================
         MAIN CONTENT
         ====================================================== -->

    <main class="main-content">


        <!-- ==================================================
             HEADER
             ================================================== -->

        <header class="top-header">


            <button
                class="menu-button"
                id="menuButton"
            >
                ☰
            </button>


            <div class="welcome-area">

                <span class="welcome-small">
                    Welcome back,
                </span>

                <h2>
                    <?= bms_h($_SESSION['role'] ?? 'Barangay Staff') ?> 👋
                </h2>

            </div>


            <div class="header-right">


                <button
                    class="notification-button"
                >

                    🔔

                </button>


                <?php require __DIR__ . '/../includes/profile_menu.php'; ?>


            </div>

        </header>



        <!-- ==================================================
             CONTENT
             ================================================== -->

        <section class="content-area">


            <?php if (!empty($flash['message'])): ?>
                <div class="bms-alert <?= bms_h($flash['type'] ?? 'success') ?>" role="<?= ($flash['type'] ?? '') === 'error' ? 'alert' : 'status' ?>">
                    <span><?= bms_h($flash['message']) ?></span>
                    <button type="button" class="bms-alert-close" aria-label="Dismiss">×</button>
                </div>
            <?php endif; ?>

            <?php if ($pageError !== ''): ?>
                <div class="bms-alert error" role="alert">
                    <span><?= bms_h($pageError) ?></span>
                    <button type="button" class="bms-alert-close" aria-label="Dismiss">×</button>
                </div>
            <?php endif; ?>

            <?php if ($dbError): ?>
                <div class="bms-alert error" role="alert">
                    <span>The non-resident records could not be loaded from the database. Check that XAMPP MySQL is running and that the database update (SQL file) has been imported.</span>
                </div>
            <?php endif; ?>


            <!-- Page Heading -->

            <div class="page-heading">


                <div>

                    <h1>
                        Non-Residents
                    </h1>

                    <p>
                        Manage people who are not residents of the barangay.
                    </p>

                </div>


                <button
                    type="button"
                    class="add-nonresident-button"
                    id="addNonResidentButton"
                >

                    <span>
                        +
                    </span>

                    Add Non-Resident

                </button>


            </div>



            <!-- ==================================================
                 STATISTICS
                 ================================================== -->

            <div class="nonresident-statistics">


                <!-- Total -->

                <div class="nonresident-stat-card">

                    <div class="stat-icon blue-stat">
                        ♙
                    </div>

                    <div>

                        <span>
                            Total Non-Residents
                        </span>

                        <strong>
                            <?= (int) $totalNonResidents ?>
                        </strong>

                    </div>

                </div>


                <!-- Active -->

                <div class="nonresident-stat-card">

                    <div class="stat-icon green-stat">
                        ✓
                    </div>

                    <div>

                        <span>
                            Active Records
                        </span>

                        <strong>
                            <?= (int) $activeCount ?>
                        </strong>

                    </div>

                </div>


                <!-- Seniors -->

                <div class="nonresident-stat-card">

                    <div class="stat-icon purple-stat">
                        ♙
                    </div>

                    <div>

                        <span>
                            Senior Citizens
                        </span>

                        <strong>
                            <?= (int) $seniorCount ?>
                        </strong>

                    </div>

                </div>


                <!-- Single -->

                <div class="nonresident-stat-card">

                    <div class="stat-icon orange-stat">
                        ●
                    </div>

                    <div>

                        <span>
                            Single
                        </span>

                        <strong>
                            <?= (int) $singleCount ?>
                        </strong>

                    </div>

                </div>


            </div>



            <!-- ==================================================
                 TABLE PANEL
                 ================================================== -->

            <section class="nonresident-panel">


                <!-- Search / Filter -->

                <div class="search-section">


                    <div class="search-box">

                        <span>
                            🔍
                        </span>

                        <input
                            type="text"
                            id="nonResidentSearch"
                            placeholder="Search by name, Non-Resident ID, address, or contact number..."
                        >

                    </div>


                    <select
                        id="civilStatusFilter"
                        class="filter-select"
                    >

                        <option value="all">
                            All Civil Status
                        </option>

                        <?php foreach ($civilStatuses as $civilName): ?>
                            <option value="<?= bms_h($civilName) ?>">
                                <?= bms_h($civilName) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>


                    <select
                        id="ageFilter"
                        class="filter-select"
                    >

                        <option value="all">
                            All Ages
                        </option>

                        <option value="senior">
                            Senior Citizen
                        </option>

                        <option value="adult">
                            Adult
                        </option>

                        <option value="minor">
                            Minor
                        </option>

                    </select>


                </div>



                <!-- ==================================================
                     TABLE
                     ================================================== -->

                <div class="table-container">


                    <table class="nonresident-table">


                        <thead>

                            <tr>

                                <th>
                                    Non-Resident ID
                                </th>

                                <th>
                                    Name
                                </th>

                                <th>
                                    Sex
                                </th>

                                <th>
                                    Age
                                </th>

                                <th>
                                    Civil Status
                                </th>

                                <th>
                                    Current Address
                                </th>

                                <th>
                                    Purpose
                                </th>

                                <th>
                                    Contact
                                </th>

                                <th>
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody id="nonResidentTableBody">


                        <?php foreach ($nonResidents as $person): ?>
                            <?php
                            $fullName = bms_full_name($person);
                            $age = $person['_age'];
                            $civil = (string) ($person['civil_status'] ?? '');
                            $address = trim((string) ($person['origin_address'] ?? ''));
                            $purpose = trim((string) ($person['purpose'] ?? ''));
                            $contact = trim((string) ($person['contact_number'] ?? ''));
                            $statusText = (string) $person['status'];

                            $details = [
                                'id'          => (int) $person['non_resident_id'],
                                'code'        => (string) $person['record_code'],
                                'fullName'    => $fullName,
                                'firstName'   => (string) $person['first_name'],
                                'middleName'  => (string) ($person['middle_name'] ?? ''),
                                'lastName'    => (string) $person['last_name'],
                                'suffix'      => (string) ($person['suffix'] ?? ''),
                                'sex'         => (string) ($person['sex'] ?? ''),
                                'birthDate'   => $person['birth_date'] ? substr((string) $person['birth_date'], 0, 10) : '',
                                'birthLabel'  => bms_date_label($person['birth_date']),
                                'age'         => $age === null ? '' : (string) $age,
                                'civil'       => $civil,
                                'contact'     => $contact,
                                'address'     => $address,
                                'purpose'     => $purpose,
                                'status'      => $statusText,
                                'recorded'    => bms_date_label($person['arrival_date']),
                                'departed'    => bms_date_label($person['actual_departure_date']),
                                'notes'       => (string) ($person['notes'] ?? ''),
                            ];
                            ?>

                            <tr
                                data-id="<?= bms_h(bms_lower((string) $person['record_code'])) ?>"
                                data-name="<?= bms_h(bms_lower($fullName)) ?>"
                                data-address="<?= bms_h(bms_lower($address)) ?>"
                                data-contact="<?= bms_h(bms_lower($contact)) ?>"
                                data-civil="<?= bms_h($civil) ?>"
                                data-age="<?= $age === null ? '' : (int) $age ?>"
                                data-details="<?= bms_json_attr($details) ?>"
                            >


                                <!-- ID -->

                                <td>

                                    <span class="nonresident-id">
                                        <?= bms_h($person['record_code']) ?>
                                    </span>

                                </td>


                                <!-- Name -->

                                <td>

                                    <div class="person-name">


                                        <div class="person-avatar">
                                            <?= bms_h(bms_initial($fullName)) ?>
                                        </div>


                                        <strong>
                                            <?= bms_h($fullName) ?>
                                        </strong>


                                    </div>

                                </td>


                                <!-- Sex -->

                                <td>
                                    <?= bms_h($person['sex'] ?? '—') ?>
                                </td>


                                <!-- Age -->

                                <td>
                                    <?= $age === null ? '—' : (int) $age ?>
                                </td>


                                <!-- Civil Status -->

                                <td>

                                    <?php if ($civil !== ''): ?>
                                        <span class="civil-status <?= bms_h(bms_lower($civil)) ?>">
                                            <?= bms_h($civil) ?>
                                        </span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>

                                </td>


                                <!-- Address -->

                                <td>
                                    <?= $address !== '' ? bms_h($address) : '—' ?>
                                </td>


                                <!-- Purpose -->

                                <td>

                                    <?php if ($purpose !== ''): ?>
                                        <span class="purpose-badge">
                                            <?= bms_h($purpose) ?>
                                        </span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>

                                </td>


                                <!-- Contact -->

                                <td>
                                    <?= $contact !== '' ? bms_h($contact) : '—' ?>
                                </td>


                                <!-- Action -->

                                <td>

                                    <div class="action-buttons">


                                        <button
                                            type="button"
                                            class="action-button view-button"
                                        >

                                            View

                                        </button>


                                        <button
                                            type="button"
                                            class="action-button edit-button"
                                        >

                                            Edit

                                        </button>


                                    </div>

                                </td>


                            </tr>


                        <?php endforeach; ?>


                        </tbody>


                    </table>


                    <!-- No results -->

                    <div
                        class="no-results"
                        id="noResults"
                    >

                        <div>
                            🔍
                        </div>

                        <h3>
                            <?= $totalNonResidents === 0 ? 'No non-residents yet' : 'No non-residents found' ?>
                        </h3>

                        <p>
                            <?= $totalNonResidents === 0
                                ? 'Use the Add Non-Resident button to add the first one.'
                                : 'Try changing your search or filters.' ?>
                        </p>

                    </div>


                </div>



                <!-- Footer -->

                <div class="table-footer">


                    <span id="resultCount">

                        Showing
                        <?= (int) $totalNonResidents ?>
                        <?= $totalNonResidents === 1 ? 'non-resident' : 'non-residents' ?>

                    </span>


                    <div class="pagination" id="nonResidentPagination">

                    </div>


                </div>


            </section>


        </section>



        <!-- ==================================================
             FOOTER
             ================================================== -->

        <footer class="main-footer">

            <span>
                © 2026 Barangay Management System.
                All rights reserved.
            </span>

            <span>
                <?= bms_h($barangay['footer']) ?>
            </span>

        </footer>


    </main>


</div>



<!-- ==========================================================
     ADD / EDIT NON-RESIDENT FORM
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="nonResidentFormModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="nonResidentFormTitle"
    <?= $openForm ? 'data-open-on-load' : '' ?>
    hidden
>
    <div class="bms-modal">

        <form class="bms-modal-form" method="post" action="non_residents.php" autocomplete="off" id="nonResidentForm">

            <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" id="formAction" value="<?= $formMode === 'update' ? 'update_non_resident' : 'create_non_resident' ?>">
            <input type="hidden" name="non_resident_id" id="formRecordId" value="<?= bms_h($form['non_resident_id']) ?>">

            <div class="bms-modal-header">
                <div>
                    <h2 id="nonResidentFormTitle"><?= $formMode === 'update' ? 'Edit Non-Resident' : 'Add Non-Resident' ?></h2>
                    <p id="nonResidentFormSubtitle"><?= $formMode === 'update' ? 'Change the details and save.' : 'Fill in the details below. The record is saved to the database.' ?></p>
                </div>
                <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
            </div>

            <div class="bms-modal-body">

                <?php if ($formErrors): ?>
                    <div class="bms-alert error in-modal" role="alert">
                        <div>
                            <strong>Please fix the following:</strong>
                            <ul>
                                <?php foreach ($formErrors as $message): ?>
                                    <li><?= bms_h($message) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="bms-form-grid">

                    <div class="bms-section-title">Personal Information</div>

                    <div class="bms-field">
                        <label for="nrFirstName">First Name <span>*</span></label>
                        <input type="text" id="nrFirstName" name="first_name" maxlength="60" value="<?= bms_h($form['first_name']) ?>" required data-autofocus>
                    </div>

                    <div class="bms-field">
                        <label for="nrMiddleName">Middle Name</label>
                        <input type="text" id="nrMiddleName" name="middle_name" maxlength="60" value="<?= bms_h($form['middle_name']) ?>">
                    </div>

                    <div class="bms-field">
                        <label for="nrLastName">Last Name <span>*</span></label>
                        <input type="text" id="nrLastName" name="last_name" maxlength="60" value="<?= bms_h($form['last_name']) ?>" required>
                    </div>

                    <div class="bms-field">
                        <label for="nrSuffix">Suffix</label>
                        <input type="text" id="nrSuffix" name="suffix" maxlength="10" placeholder="Jr., Sr., III" value="<?= bms_h($form['suffix']) ?>">
                    </div>

                    <div class="bms-field">
                        <label for="nrSex">Sex <span>*</span></label>
                        <select id="nrSex" name="sex" required>
                            <option value="">Select sex</option>
                            <option value="Male"<?= $form['sex'] === 'Male' ? ' selected' : '' ?>>Male</option>
                            <option value="Female"<?= $form['sex'] === 'Female' ? ' selected' : '' ?>>Female</option>
                        </select>
                    </div>

                    <div class="bms-field">
                        <label for="nrBirthDate">Birth Date <span>*</span></label>
                        <input
                            type="date"
                            id="nrBirthDate"
                            name="birth_date"
                            min="1900-01-01"
                            max="<?= bms_h($todayText) ?>"
                            value="<?= bms_h($form['birth_date']) ?>"
                            required
                        >
                    </div>

                    <div class="bms-field">
                        <label for="nrCivilStatus">Civil Status <span>*</span></label>
                        <select id="nrCivilStatus" name="civil_status" required>
                            <option value="">Select civil status</option>
                            <?php foreach ($civilStatuses as $civilName): ?>
                                <option value="<?= bms_h($civilName) ?>"<?= $form['civil_status'] === $civilName ? ' selected' : '' ?>>
                                    <?= bms_h($civilName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="bms-field">
                        <label for="nrContact">Contact Number</label>
                        <input type="text" id="nrContact" name="contact_number" maxlength="20" inputmode="tel" placeholder="e.g. 0917-111-2233" value="<?= bms_h($form['contact_number']) ?>">
                    </div>

                    <div class="bms-section-title">Visit Details</div>

                    <div class="bms-field full">
                        <label for="nrAddress">Current Address <span>*</span></label>
                        <input type="text" id="nrAddress" name="origin_address" maxlength="255" placeholder="Where the person lives (street, barangay, city)" value="<?= bms_h($form['origin_address']) ?>" required>
                    </div>

                    <div class="bms-field full">
                        <label for="nrPurpose">Purpose <span>*</span></label>
                        <input type="text" id="nrPurpose" name="purpose" maxlength="255" list="nrPurposeList" placeholder="e.g. Certificate Request" value="<?= bms_h($form['purpose']) ?>" required>
                        <datalist id="nrPurposeList">
                            <option value="Certificate Request"></option>
                            <option value="Document Request"></option>
                            <option value="Business Clearance"></option>
                            <option value="Barangay Inquiry"></option>
                        </datalist>
                    </div>

                    <div class="bms-field" id="nrStatusField"<?= $formMode === 'update' ? '' : ' hidden' ?>>
                        <label for="nrStatus">Record Status</label>
                        <select id="nrStatus" name="status">
                            <option value="Currently Staying"<?= $form['status'] === 'Currently Staying' ? ' selected' : '' ?>>Currently Staying (active)</option>
                            <option value="Departed"<?= $form['status'] === 'Departed' ? ' selected' : '' ?>>Departed</option>
                        </select>
                    </div>

                    <div class="bms-field full">
                        <label for="nrNotes">Notes</label>
                        <textarea id="nrNotes" name="notes" maxlength="2000" placeholder="Optional notes about this person or visit"><?= bms_h($form['notes']) ?></textarea>
                    </div>

                </div>

            </div>

            <div class="bms-modal-footer">
                <button type="button" class="bms-btn secondary" data-modal-close>Cancel</button>
                <button type="submit" class="bms-btn primary" id="nrSubmitButton"><?= $formMode === 'update' ? 'Save Changes' : 'Save Non-Resident' ?></button>
            </div>

        </form>

    </div>
</div>



<!-- ==========================================================
     VIEW NON-RESIDENT
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="nonResidentViewModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="nonResidentViewTitle"
    hidden
>
    <div class="bms-modal">

        <div class="bms-modal-header">
            <div>
                <h2 id="nonResidentViewTitle">Non-Resident Profile</h2>
                <p id="viewSubtitle"></p>
            </div>
            <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
        </div>

        <div class="bms-modal-body">
            <dl class="bms-detail-grid">
                <div class="bms-detail"><dt>Non-Resident ID</dt><dd data-view="code"></dd></div>
                <div class="bms-detail"><dt>Record Status</dt><dd data-view="status"></dd></div>
                <div class="bms-detail"><dt>Full Name</dt><dd data-view="fullName"></dd></div>
                <div class="bms-detail"><dt>Sex</dt><dd data-view="sex"></dd></div>
                <div class="bms-detail"><dt>Age</dt><dd data-view="age"></dd></div>
                <div class="bms-detail"><dt>Birth Date</dt><dd data-view="birthLabel"></dd></div>
                <div class="bms-detail"><dt>Civil Status</dt><dd data-view="civil"></dd></div>
                <div class="bms-detail"><dt>Contact Number</dt><dd data-view="contact"></dd></div>
                <div class="bms-detail full"><dt>Current Address</dt><dd data-view="address"></dd></div>
                <div class="bms-detail full"><dt>Purpose</dt><dd data-view="purpose"></dd></div>
                <div class="bms-detail"><dt>Date Recorded</dt><dd data-view="recorded"></dd></div>
                <div class="bms-detail"><dt>Date Departed</dt><dd data-view="departed"></dd></div>
                <div class="bms-detail full"><dt>Notes</dt><dd class="plain" data-view="notes"></dd></div>
            </dl>
        </div>

        <div class="bms-modal-footer">
            <button type="button" class="bms-btn secondary" data-modal-close>Close</button>
        </div>

    </div>
</div>


<script src="../js/records-ui.js"></script>
<script src="../js/non-residents.js"></script>

</body>

</html>
