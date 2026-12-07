<?php

// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// CERTIFICATE MANAGEMENT PAGE - DATABASE CONNECTED
// ============================================================
//
// Everything on this page is saved in the `certificates` table.
//
//   Issue Certificate (top button)  -> saves a new certificate,
//                                      either issued right away or pending.
//   Issue (on a pending row)        -> marks it as issued (Released).
//   View                            -> shows all details of the certificate.
//   Download (issued rows)          -> opens the printable certificate.
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$today = bms_today();
$todayText = $today->format('Y-m-d');

$pageError = '';
$formErrors = [];
$openCreateForm = false;

$form = [
    'resident_id'             => '',
    'certificate_type'        => '',
    'purpose'                 => '',
    'request_date'            => $todayText,
    'fee'                     => '',
    'official_receipt_number' => '',
    'remarks'                 => '',
    'save_as'                 => 'issue',
];


// ============================================================
// FORM SUBMISSIONS
// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = bms_post('action');

    if (!bms_csrf_ok()) {

        $pageError = 'Security check failed. Refresh the page and try again.';

    } elseif ($action === 'create_certificate') {

        // ---------- Save a new certificate ----------

        foreach (array_keys($form) as $field) {
            $form[$field] = bms_post($field);
        }
        $openCreateForm = true;

        $resident = null;

        if (ctype_digit($form['resident_id']) && (int) $form['resident_id'] > 0) {
            try {
                $residentLookupId = (int) $form['resident_id'];
                $stmt = $conn->prepare(
                    'SELECT resident_id, resident_code, first_name, middle_name, last_name, suffix, resident_status
                     FROM residents WHERE resident_id = ? LIMIT 1'
                );
                $stmt->bind_param('i', $residentLookupId);
                $stmt->execute();
                $resident = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            } catch (Throwable $e) {
                error_log('Certificate resident lookup failed: ' . $e->getMessage());
                $formErrors[] = 'The resident could not be checked right now. Please try again.';
            }
        }

        if (!$formErrors) {
            if (!$resident) {
                $formErrors[] = 'Choose a resident from the list.';
            } elseif ($resident['resident_status'] !== 'Active') {
                $formErrors[] = 'Certificates can only be issued to active residents.';
            }
        }

        if (!in_array($form['certificate_type'], bms_certificate_types(), true)) {
            $formErrors[] = 'Choose a certificate type.';
        }

        if ($form['purpose'] === '') {
            $formErrors[] = 'Enter the purpose of the certificate.';
        } elseif (bms_strlen($form['purpose']) > 255) {
            $formErrors[] = 'The purpose is too long (255 characters at most).';
        }

        $requestDate = bms_parse_date($form['request_date']);
        if (!$requestDate) {
            $formErrors[] = 'Enter a valid date requested.';
        } elseif ($requestDate > $today) {
            $formErrors[] = 'The date requested cannot be in the future.';
        } elseif ((int) $requestDate->format('Y') < 2000) {
            $formErrors[] = 'The date requested is too far in the past. Please check the year.';
        }

        $fee = bms_parse_money($form['fee']);
        if ($fee === null) {
            $formErrors[] = 'The fee must be an amount such as 50 or 50.00.';
        }

        if (bms_strlen($form['official_receipt_number']) > 50) {
            $formErrors[] = 'The official receipt number is too long (50 characters at most).';
        }

        if (bms_strlen($form['remarks']) > 2000) {
            $formErrors[] = 'The remarks are too long (2000 characters at most).';
        }

        if (!in_array($form['save_as'], ['issue', 'pending'], true)) {
            $formErrors[] = 'Choose whether the certificate is issued now or kept pending.';
        }

        // ---------- Insert ----------

        if (!$formErrors) {
            $issueNow = $form['save_as'] === 'issue';
            $status = $issueNow ? 'Released' : 'Pending';
            $releaseDate = $issueNow ? $todayText : null;
            $processedBy = $issueNow ? bms_user_id() : null;
            $receipt = $form['official_receipt_number'] === '' ? null : $form['official_receipt_number'];
            $remarks = $form['remarks'] === '' ? null : $form['remarks'];
            $residentId = (int) $resident['resident_id'];
            $requestDateText = $requestDate->format('Y-m-d');
            $tempCode = bms_temp_code();

            try {
                $conn->begin_transaction();

                $stmt = $conn->prepare(
                    'INSERT INTO certificates
                        (certificate_code, resident_id, certificate_type, purpose, request_date, status,
                         fee, official_receipt_number, release_date, processed_by_user_id, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'sisssssssis',
                    $tempCode,
                    $residentId,
                    $form['certificate_type'],
                    $form['purpose'],
                    $requestDateText,
                    $status,
                    $fee,
                    $receipt,
                    $releaseDate,
                    $processedBy,
                    $remarks
                );
                $stmt->execute();
                $newCertificateId = (int) $conn->insert_id;
                $stmt->close();

                $newCode = bms_assign_code($conn, 'certificates', 'certificate_id', 'certificate_code', $newCertificateId, 'CERT-');

                $conn->commit();

                bms_flash_set(
                    'certificates',
                    'success',
                    'Certificate ' . $newCode . ' for ' . bms_full_name($resident) . ' was saved'
                    . ($issueNow ? ' and issued.' : ' as pending.')
                );
                header('Location: certificates.php');
                exit;
            } catch (Throwable $e) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // nothing more to undo
                }
                error_log('Certificate could not be saved: ' . $e->getMessage());
                $formErrors[] = 'The certificate could not be saved. Please try again.';
            }
        }

    } elseif ($action === 'issue_certificate') {

        // ---------- Issue a pending certificate ----------

        $certificateIdText = bms_post('certificate_id');
        $feeText = bms_post('fee');
        $receiptText = bms_post('official_receipt_number');
        $fee = bms_parse_money($feeText);
        $failure = '';
        $successMessage = '';

        if (!ctype_digit($certificateIdText) || (int) $certificateIdText < 1) {
            $failure = 'The selected certificate is not valid.';
        } elseif ($fee === null) {
            $failure = 'The fee must be an amount such as 50 or 50.00.';
        } elseif (bms_strlen($receiptText) > 50) {
            $failure = 'The official receipt number is too long (50 characters at most).';
        } else {
            $certificateId = (int) $certificateIdText;
            try {
                $stmt = $conn->prepare(
                    'SELECT c.certificate_code, c.status, r.first_name, r.middle_name, r.last_name, r.suffix, r.resident_status
                     FROM certificates c
                     JOIN residents r ON r.resident_id = c.resident_id
                     WHERE c.certificate_id = ? LIMIT 1'
                );
                $stmt->bind_param('i', $certificateId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();

                if (!$target) {
                    $failure = 'This certificate could not be found.';
                } elseif (bms_certificate_bucket((string) $target['status']) !== 'Pending') {
                    $failure = 'Certificate ' . $target['certificate_code'] . ' is already '
                        . ($target['status'] === 'Released' ? 'issued.' : 'rejected and cannot be issued.');
                } elseif ($target['resident_status'] !== 'Active') {
                    $failure = 'The resident is no longer active, so this certificate cannot be issued.';
                } else {
                    $receipt = $receiptText === '' ? null : $receiptText;
                    $currentUser = bms_user_id();
                    $stmt = $conn->prepare(
                        "UPDATE certificates
                         SET status = 'Released', release_date = ?, processed_by_user_id = ?, fee = ?, official_receipt_number = ?
                         WHERE certificate_id = ? AND status IN ('Pending', 'Processing', 'Ready for Release')"
                    );
                    $stmt->bind_param('sissi', $todayText, $currentUser, $fee, $receipt, $certificateId);
                    $stmt->execute();
                    $changed = $stmt->affected_rows;
                    $stmt->close();

                    if ($changed === 1) {
                        $successMessage = 'Certificate ' . $target['certificate_code'] . ' for '
                            . bms_full_name($target) . ' was issued.';
                    } else {
                        $failure = 'The certificate was not issued. It may have been changed by someone else. Refresh the page and check.';
                    }
                }
            } catch (Throwable $e) {
                error_log('Certificate could not be issued: ' . $e->getMessage());
                $failure = 'The certificate could not be issued. Please try again.';
            }
        }

        bms_flash_set('certificates', $failure === '' ? 'success' : 'error', $failure === '' ? $successMessage : $failure);
        header('Location: certificates.php');
        exit;

    } else {

        $pageError = 'That action is not recognised. Refresh the page and try again.';

    }
}

$flash = bms_flash_get('certificates');


// ============================================================
// LOAD DATA
// ============================================================

$certificates = [];
$residentOptions = [];
$dbError = false;

$totalCertificates = 0;
$issuedCount = 0;
$pendingCount = 0;
$clearanceCount = 0;
$hasRejected = false;

try {
    $result = $conn->query(
        "SELECT c.certificate_id, c.certificate_code, c.certificate_type, c.purpose, c.request_date,
                c.status, c.fee, c.official_receipt_number, c.release_date, c.remarks,
                r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix,
                u.full_name AS processed_by_name
         FROM certificates c
         JOIN residents r ON r.resident_id = c.resident_id
         LEFT JOIN users u ON u.user_id = c.processed_by_user_id
         ORDER BY c.request_date DESC, c.certificate_id DESC"
    );
    while ($row = $result->fetch_assoc()) {
        $certificates[] = $row;
    }
    $result->free();

    $residentOptions = bms_resident_picker_options($conn);
} catch (Throwable $e) {
    error_log('Certificates page could not load: ' . $e->getMessage());
    $dbError = true;
}

foreach ($certificates as $certificate) {
    $bucket = bms_certificate_bucket((string) $certificate['status']);
    $totalCertificates++;
    if ($bucket === 'Issued') {
        $issuedCount++;
    } elseif ($bucket === 'Pending') {
        $pendingCount++;
    } else {
        $hasRejected = true;
    }
    if ($certificate['certificate_type'] === 'Barangay Clearance') {
        $clearanceCount++;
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
        Certificates | Barangay Management System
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
        href="../css/certificates.css"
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


        <!-- Header -->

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
                    <span>The certificate records could not be loaded from the database. Check that XAMPP MySQL is running and that the database update (SQL file) has been imported.</span>
                </div>
            <?php endif; ?>


            <!-- Page heading -->

            <div class="page-heading">


                <div>

                    <h1>
                        Certificates
                    </h1>

                    <p>
                        Manage and monitor barangay certificate requests and records.
                    </p>

                </div>


                <button
                    type="button"
                    class="issue-certificate-button"
                    id="issueCertificateButton"
                >

                    <span>
                        +
                    </span>

                    Issue Certificate

                </button>


            </div>



            <!-- ==================================================
                 STATISTICS
                 ================================================== -->

            <div class="certificate-statistics">


                <!-- Total -->

                <div class="certificate-stat-card">

                    <div class="stat-icon blue-stat">
                        ▣
                    </div>

                    <div>

                        <span>
                            Total Certificates
                        </span>

                        <strong>
                            <?= (int) $totalCertificates ?>
                        </strong>

                    </div>

                </div>


                <!-- Issued -->

                <div class="certificate-stat-card">

                    <div class="stat-icon green-stat">
                        ✓
                    </div>

                    <div>

                        <span>
                            Issued
                        </span>

                        <strong>
                            <?= (int) $issuedCount ?>
                        </strong>

                    </div>

                </div>


                <!-- Pending -->

                <div class="certificate-stat-card">

                    <div class="stat-icon orange-stat">
                        ◷
                    </div>

                    <div>

                        <span>
                            Pending
                        </span>

                        <strong>
                            <?= (int) $pendingCount ?>
                        </strong>

                    </div>

                </div>


                <!-- Clearance -->

                <div class="certificate-stat-card">

                    <div class="stat-icon purple-stat">
                        □
                    </div>

                    <div>

                        <span>
                            Barangay Clearances
                        </span>

                        <strong>
                            <?= (int) $clearanceCount ?>
                        </strong>

                    </div>

                </div>


            </div>



            <!-- ==================================================
                 CERTIFICATE PANEL
                 ================================================== -->

            <section class="certificate-panel">


                <!-- Search/filter -->

                <div class="search-section">


                    <div class="search-box">

                        <span>
                            🔍
                        </span>

                        <input
                            type="text"
                            id="certificateSearch"
                            placeholder="Search certificate ID, resident name, or purpose..."
                        >

                    </div>


                    <!-- Certificate Type -->

                    <select
                        class="filter-select"
                        id="certificateTypeFilter"
                    >

                        <option value="all">
                            All Certificate Types
                        </option>

                        <?php foreach (bms_certificate_types() as $typeName): ?>
                            <option value="<?= bms_h($typeName) ?>">
                                <?= bms_h($typeName) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>


                    <!-- Status -->

                    <select
                        class="filter-select"
                        id="certificateStatusFilter"
                    >

                        <option value="all">
                            All Status
                        </option>

                        <option value="Issued">
                            Issued
                        </option>

                        <option value="Pending">
                            Pending
                        </option>

                        <?php if ($hasRejected): ?>
                            <option value="Rejected">
                                Rejected
                            </option>
                        <?php endif; ?>

                    </select>


                </div>



                <!-- ==================================================
                     TABLE
                     ================================================== -->

                <div class="table-container">


                    <table class="certificate-table">


                        <thead>

                            <tr>

                                <th>
                                    Certificate ID
                                </th>

                                <th>
                                    Resident
                                </th>

                                <th>
                                    Certificate Type
                                </th>

                                <th>
                                    Purpose
                                </th>

                                <th>
                                    Date Requested
                                </th>

                                <th>
                                    Date Issued
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody
                            id="certificateTableBody"
                        >


                        <?php foreach ($certificates as $certificate): ?>
                            <?php
                            $residentName = bms_full_name($certificate);
                            $bucket = bms_certificate_bucket((string) $certificate['status']);
                            $statusText = $certificate['status'] === 'Released' ? 'Issued' : (string) $certificate['status'];
                            $statusClass = $bucket === 'Issued' ? 'issued' : ($bucket === 'Rejected' ? 'rejected' : 'pending');
                            $statusIcon = $bucket === 'Issued' ? '✓' : ($bucket === 'Rejected' ? '✕' : '◷');

                            $details = [
                                'id'           => (int) $certificate['certificate_id'],
                                'code'         => (string) $certificate['certificate_code'],
                                'status'       => $statusText,
                                'bucket'       => $bucket,
                                'resident'     => $residentName,
                                'residentCode' => (string) $certificate['resident_code'],
                                'type'         => (string) $certificate['certificate_type'],
                                'purpose'      => (string) $certificate['purpose'],
                                'requested'    => bms_date_label($certificate['request_date']),
                                'issued'       => bms_date_label($certificate['release_date']),
                                'fee'          => bms_money($certificate['fee']),
                                'feeRaw'       => number_format((float) $certificate['fee'], 2, '.', ''),
                                'receipt'      => (string) ($certificate['official_receipt_number'] ?? ''),
                                'processedBy'  => (string) ($certificate['processed_by_name'] ?? ''),
                                'remarks'      => (string) ($certificate['remarks'] ?? ''),
                                'printUrl'     => 'certificate_print.php?id=' . (int) $certificate['certificate_id'],
                            ];
                            ?>

                            <tr
                                data-id="<?= bms_h(bms_lower((string) $certificate['certificate_code'])) ?>"
                                data-resident="<?= bms_h(bms_lower($residentName . ' ' . $certificate['resident_code'])) ?>"
                                data-purpose="<?= bms_h(bms_lower((string) $certificate['purpose'])) ?>"
                                data-type="<?= bms_h($certificate['certificate_type']) ?>"
                                data-status="<?= bms_h($bucket) ?>"
                                data-details="<?= bms_json_attr($details) ?>"
                            >


                                <!-- Certificate ID -->

                                <td>

                                    <span
                                        class="certificate-id"
                                    >
                                        <?= bms_h($certificate['certificate_code']) ?>
                                    </span>

                                </td>


                                <!-- Resident -->

                                <td>

                                    <div class="resident-name">


                                        <div class="resident-avatar">
                                            <?= bms_h(bms_initial($residentName)) ?>
                                        </div>


                                        <div>

                                            <strong>
                                                <?= bms_h($residentName) ?>
                                            </strong>

                                            <span>
                                                <?= bms_h($certificate['resident_code']) ?>
                                            </span>

                                        </div>


                                    </div>

                                </td>


                                <!-- Certificate type -->

                                <td>

                                    <span
                                        class="certificate-type"
                                    >
                                        <?= bms_h($certificate['certificate_type']) ?>
                                    </span>

                                </td>


                                <!-- Purpose -->

                                <td>
                                    <?= bms_h($certificate['purpose']) ?>
                                </td>


                                <!-- Date requested -->

                                <td>
                                    <?= bms_h(bms_date_label($certificate['request_date'])) ?>
                                </td>


                                <!-- Date issued -->

                                <td>
                                    <?= bms_h(bms_date_label($certificate['release_date'])) ?>
                                </td>


                                <!-- Status -->

                                <td>

                                    <span
                                        class="status-badge <?= bms_h($statusClass) ?>"
                                    >
                                        <?= $statusIcon ?> <?= bms_h($statusText) ?>
                                    </span>

                                </td>


                                <!-- Actions -->

                                <td>

                                    <div
                                        class="action-buttons"
                                    >


                                        <button
                                            type="button"
                                            class="action-button view-button"
                                        >
                                            View
                                        </button>


                                        <?php if ($bucket === 'Issued'): ?>

                                            <button
                                                type="button"
                                                class="action-button download-button"
                                            >
                                                Download
                                            </button>

                                        <?php elseif ($bucket === 'Pending'): ?>

                                            <button
                                                type="button"
                                                class="action-button issue-button"
                                            >
                                                Issue
                                            </button>

                                        <?php endif; ?>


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
                            <?= $totalCertificates === 0 ? 'No certificates yet' : 'No certificates found' ?>
                        </h3>

                        <p>
                            <?= $totalCertificates === 0
                                ? 'Use the Issue Certificate button to add the first one.'
                                : 'Try changing your search or filters.' ?>
                        </p>

                    </div>


                </div>



                <!-- Table footer -->

                <div class="table-footer">


                    <span id="resultCount">

                        Showing
                        <?= (int) $totalCertificates ?>
                        <?= $totalCertificates === 1 ? 'certificate' : 'certificates' ?>

                    </span>


                    <div class="pagination" id="certificatePagination">

                    </div>


                </div>


            </section>


        </section>



        <!-- Footer -->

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
     ISSUE CERTIFICATE FORM
     ========================================================== -->

<script type="application/json" id="residentOptions"><?= bms_json_script($residentOptions) ?></script>

<div
    class="bms-modal-overlay"
    id="certificateFormModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="certificateFormTitle"
    <?= $openCreateForm ? 'data-open-on-load' : '' ?>
    hidden
>
    <div class="bms-modal">

        <form class="bms-modal-form" method="post" action="certificates.php" autocomplete="off">

            <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="create_certificate">

            <div class="bms-modal-header">
                <div>
                    <h2 id="certificateFormTitle">Issue Certificate</h2>
                    <p>Fill in the details below. The certificate is saved to the database.</p>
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

                    <div class="bms-field full">
                        <label for="certificateResident">Resident <span>*</span></label>
                        <div class="bms-picker" id="certificateResidentPicker" data-bms-picker data-source="residentOptions">
                            <input
                                type="text"
                                id="certificateResident"
                                data-picker-input
                                data-autofocus
                                placeholder="Search by name or resident ID..."
                                autocomplete="off"
                                role="combobox"
                                aria-expanded="false"
                                aria-controls="certificateResidentResults"
                                required
                            >
                            <input type="hidden" name="resident_id" data-picker-value value="<?= bms_h($form['resident_id']) ?>">
                            <div class="bms-picker-results" id="certificateResidentResults" data-picker-results role="listbox" hidden></div>
                            <small class="bms-picker-message" data-picker-message hidden>Choose a resident from the list.</small>
                        </div>
                    </div>

                    <div class="bms-field">
                        <label for="certificateType">Certificate Type <span>*</span></label>
                        <select id="certificateType" name="certificate_type" required>
                            <option value="">Select certificate type</option>
                            <?php foreach (bms_certificate_types() as $typeName): ?>
                                <option value="<?= bms_h($typeName) ?>"<?= $form['certificate_type'] === $typeName ? ' selected' : '' ?>>
                                    <?= bms_h($typeName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="bms-field">
                        <label for="certificatePurpose">Purpose <span>*</span></label>
                        <input
                            type="text"
                            id="certificatePurpose"
                            name="purpose"
                            maxlength="255"
                            placeholder="e.g. Employment, School Requirement"
                            value="<?= bms_h($form['purpose']) ?>"
                            required
                        >
                    </div>

                    <div class="bms-field">
                        <label for="certificateRequestDate">Date Requested <span>*</span></label>
                        <input
                            type="date"
                            id="certificateRequestDate"
                            name="request_date"
                            min="2000-01-01"
                            max="<?= bms_h($todayText) ?>"
                            value="<?= bms_h($form['request_date']) ?>"
                            required
                        >
                    </div>

                    <div class="bms-field">
                        <label for="certificateSaveAs">Status</label>
                        <select id="certificateSaveAs" name="save_as">
                            <option value="issue"<?= $form['save_as'] === 'issue' ? ' selected' : '' ?>>Issued (release it now)</option>
                            <option value="pending"<?= $form['save_as'] === 'pending' ? ' selected' : '' ?>>Pending (issue it later)</option>
                        </select>
                    </div>

                    <div class="bms-field">
                        <label for="certificateFee">Fee (₱)</label>
                        <input
                            type="text"
                            id="certificateFee"
                            name="fee"
                            inputmode="decimal"
                            placeholder="0.00"
                            value="<?= bms_h($form['fee']) ?>"
                        >
                    </div>

                    <div class="bms-field">
                        <label for="certificateReceipt">Official Receipt No.</label>
                        <input
                            type="text"
                            id="certificateReceipt"
                            name="official_receipt_number"
                            maxlength="50"
                            placeholder="Optional"
                            value="<?= bms_h($form['official_receipt_number']) ?>"
                        >
                    </div>

                    <div class="bms-field full">
                        <label for="certificateRemarks">Remarks</label>
                        <textarea
                            id="certificateRemarks"
                            name="remarks"
                            maxlength="2000"
                            placeholder="Optional notes about this certificate"
                        ><?= bms_h($form['remarks']) ?></textarea>
                    </div>

                </div>

            </div>

            <div class="bms-modal-footer">
                <button type="button" class="bms-btn secondary" data-modal-close>Cancel</button>
                <button type="submit" class="bms-btn primary">Save Certificate</button>
            </div>

        </form>

    </div>
</div>



<!-- ==========================================================
     VIEW CERTIFICATE
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="certificateViewModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="certificateViewTitle"
    hidden
>
    <div class="bms-modal">

        <div class="bms-modal-header">
            <div>
                <h2 id="certificateViewTitle">Certificate Details</h2>
                <p id="viewSubtitle"></p>
            </div>
            <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
        </div>

        <div class="bms-modal-body">
            <dl class="bms-detail-grid">
                <div class="bms-detail"><dt>Certificate ID</dt><dd data-view="code"></dd></div>
                <div class="bms-detail"><dt>Status</dt><dd data-view="status"></dd></div>
                <div class="bms-detail"><dt>Resident</dt><dd data-view="resident"></dd></div>
                <div class="bms-detail"><dt>Resident ID</dt><dd data-view="residentCode"></dd></div>
                <div class="bms-detail"><dt>Certificate Type</dt><dd data-view="type"></dd></div>
                <div class="bms-detail"><dt>Purpose</dt><dd data-view="purpose"></dd></div>
                <div class="bms-detail"><dt>Date Requested</dt><dd data-view="requested"></dd></div>
                <div class="bms-detail"><dt>Date Issued</dt><dd data-view="issued"></dd></div>
                <div class="bms-detail"><dt>Fee</dt><dd data-view="fee"></dd></div>
                <div class="bms-detail"><dt>Official Receipt No.</dt><dd data-view="receipt"></dd></div>
                <div class="bms-detail full"><dt>Processed By</dt><dd data-view="processedBy"></dd></div>
                <div class="bms-detail full"><dt>Remarks</dt><dd class="plain" data-view="remarks"></dd></div>
            </dl>
        </div>

        <div class="bms-modal-footer">
            <button type="button" class="bms-btn secondary" data-modal-close>Close</button>
            <button type="button" class="bms-btn success" id="viewDownloadButton" hidden>Download</button>
        </div>

    </div>
</div>



<!-- ==========================================================
     ISSUE A PENDING CERTIFICATE
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="certificateIssueModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="certificateIssueTitle"
    hidden
>
    <div class="bms-modal small">

        <form class="bms-modal-form" method="post" action="certificates.php" autocomplete="off">

            <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="issue_certificate">
            <input type="hidden" name="certificate_id" id="issueCertificateId" value="">

            <div class="bms-modal-header">
                <div>
                    <h2 id="certificateIssueTitle">Issue Certificate</h2>
                    <p>The certificate is marked as issued today.</p>
                </div>
                <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
            </div>

            <div class="bms-modal-body">

                <p class="bms-modal-text" id="issueSummary"></p>

                <div class="bms-form-grid">

                    <div class="bms-field">
                        <label for="issueFee">Fee (₱)</label>
                        <input type="text" id="issueFee" name="fee" inputmode="decimal" placeholder="0.00">
                    </div>

                    <div class="bms-field">
                        <label for="issueReceipt">Official Receipt No.</label>
                        <input type="text" id="issueReceipt" name="official_receipt_number" maxlength="50" placeholder="Optional">
                    </div>

                </div>

            </div>

            <div class="bms-modal-footer">
                <button type="button" class="bms-btn secondary" data-modal-close>Cancel</button>
                <button type="submit" class="bms-btn primary">Issue Certificate</button>
            </div>

        </form>

    </div>
</div>


<script src="../js/records-ui.js"></script>
<script
    src="../js/certificates.js"
></script>

</body>

</html>
