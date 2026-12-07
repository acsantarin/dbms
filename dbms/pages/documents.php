<?php

// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// DOCUMENT MANAGEMENT PAGE - DATABASE CONNECTED
// ============================================================
//
// Document records are saved in the `documents` table and the
// uploaded files are saved in uploads/documents/ (a protected
// folder: files are only opened through document_file.php, and
// only for signed-in users).
//
//   Upload Document  -> saves the file and a new record (Pending Review)
//   View             -> shows the details and a preview of the file
//                       ("Mark as Verified" is inside this window)
//   Download         -> downloads the file
//   Email            -> sends the file as an email attachment
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

const BMS_MAX_UPLOAD_BYTES = 10 * 1024 * 1024;   // 10 MB

$pageError = '';
$formErrors = [];
$openUploadForm = false;

$form = [
    'resident_id'   => '',
    'document_type' => '',
    'remarks'       => '',
];

// Coming from a resident's profile ("+ Upload Document"): start with that resident chosen.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $presetResidentId = $_GET['resident_id'] ?? '';
    if (is_string($presetResidentId) && ctype_digit($presetResidentId) && (int) $presetResidentId > 0) {
        $form['resident_id'] = $presetResidentId;
    }
}

$mailReady = bms_mail_is_configured();
$barangay = bms_info();


// ============================================================
// FORM SUBMISSIONS
// ============================================================

$requestTooLarge = $_SERVER['REQUEST_METHOD'] === 'POST'
    && empty($_POST)
    && empty($_FILES)
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;

if ($requestTooLarge) {

    // PHP drops the whole form when the upload is bigger than post_max_size.
    $pageError = 'That upload is larger than this server allows (' . ini_get('post_max_size')
        . '). Choose a smaller file (10 MB at most).';

} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = bms_post('action');

    if (!bms_csrf_ok()) {

        $pageError = 'Security check failed. Refresh the page and try again.';

    } elseif ($action === 'upload_document') {

        // ---------- Upload a new document ----------

        foreach (array_keys($form) as $field) {
            $form[$field] = bms_post($field);
        }
        $openUploadForm = true;

        $resident = null;

        if (ctype_digit($form['resident_id']) && (int) $form['resident_id'] > 0) {
            try {
                $residentLookupId = (int) $form['resident_id'];
                $stmt = $conn->prepare(
                    'SELECT resident_id, first_name, middle_name, last_name, suffix, resident_status
                     FROM residents WHERE resident_id = ? LIMIT 1'
                );
                $stmt->bind_param('i', $residentLookupId);
                $stmt->execute();
                $resident = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            } catch (Throwable $e) {
                error_log('Document resident lookup failed: ' . $e->getMessage());
                $formErrors[] = 'The resident could not be checked right now. Please try again.';
            }
        }

        if (!$formErrors) {
            if (!$resident) {
                $formErrors[] = 'Choose a resident from the list.';
            } elseif ($resident['resident_status'] !== 'Active') {
                $formErrors[] = 'Documents can only be uploaded for active residents.';
            }
        }

        if (!array_key_exists($form['document_type'], bms_document_types())) {
            $formErrors[] = 'Choose a document type.';
        }

        if (bms_strlen($form['remarks']) > 2000) {
            $formErrors[] = 'The remarks are too long (2000 characters at most).';
        }

        // ----- the file -----

        $upload = $_FILES['document_file'] ?? null;
        $fileUsable = false;
        $detected = null;
        $originalName = '';

        if (!is_array($upload) || !isset($upload['error']) || is_array($upload['error'])) {
            $formErrors[] = 'Choose a file to upload.';
        } else {
            switch ((int) $upload['error']) {
                case UPLOAD_ERR_OK:
                    $fileUsable = true;
                    break;
                case UPLOAD_ERR_NO_FILE:
                    $formErrors[] = 'Choose a file to upload.';
                    break;
                case UPLOAD_ERR_INI_SIZE:
                case UPLOAD_ERR_FORM_SIZE:
                    $formErrors[] = 'The file is too large. The limit is 10 MB.';
                    break;
                default:
                    $formErrors[] = 'The file could not be uploaded (error ' . (int) $upload['error'] . '). Please try again.';
            }
        }

        if ($fileUsable) {
            $fileSize = (int) ($upload['size'] ?? 0);

            if (!is_uploaded_file((string) $upload['tmp_name'])) {
                $formErrors[] = 'The file could not be uploaded. Please try again.';
            } elseif ($fileSize <= 0) {
                $formErrors[] = 'The file is empty.';
            } elseif ($fileSize > BMS_MAX_UPLOAD_BYTES) {
                $formErrors[] = 'The file is too large. The limit is 10 MB.';
            } else {
                $originalName = bms_clean_file_name((string) ($upload['name'] ?? ''));
                $detected = bms_detect_upload_type((string) $upload['tmp_name']);
                $nameExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                $extensionsFor = ['pdf' => ['pdf'], 'jpg' => ['jpg', 'jpeg'], 'png' => ['png']];

                if ($detected === null) {
                    $formErrors[] = 'Only PDF, JPG or PNG files are accepted, and the file itself must really be one of those types.';
                } elseif (!in_array($nameExtension, $extensionsFor[$detected['ext']], true)) {
                    $formErrors[] = 'The file name ends in “.' . $nameExtension . '” but the file is really a '
                        . strtoupper($detected['ext']) . '. Rename it correctly and try again.';
                }
            }
        }

        if ($formErrors && $fileUsable) {
            $formErrors[] = 'Please choose the file again before saving.';
        }

        // ----- save -----

        if (!$formErrors) {
            $uploadDirectory = dirname(__DIR__) . '/uploads/documents';
            $storedName = 'doc_' . bin2hex(random_bytes(16)) . '.' . $detected['ext'];
            $storedPath = $uploadDirectory . '/' . $storedName;
            $relativePath = 'uploads/documents/' . $storedName;
            $fileMoved = false;

            try {
                if (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0775, true) && !is_dir($uploadDirectory)) {
                    throw new RuntimeException('The upload folder could not be created.');
                }

                // Keep the folder closed to direct web access (files are opened through document_file.php).
                $protectionFile = $uploadDirectory . '/.htaccess';
                if (!is_file($protectionFile)) {
                    @file_put_contents(
                        $protectionFile,
                        "# Uploaded documents are private. They are only opened through pages/document_file.php.\n"
                        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
                    );
                }

                $residentName = bms_full_name($resident);
                $title = $form['document_type'] . ' - ' . $residentName;
                if (bms_strlen($title) > 150) {
                    $title = function_exists('mb_substr') ? mb_substr($title, 0, 150, 'UTF-8') : substr($title, 0, 150);
                }

                $tempCode = bms_temp_code();
                $residentId = (int) $resident['resident_id'];
                $mime = $detected['mime'];
                $storedSize = (int) $upload['size'];
                $uploader = bms_user_id();
                $remarks = $form['remarks'] === '' ? null : $form['remarks'];

                $conn->begin_transaction();

                $stmt = $conn->prepare(
                    "INSERT INTO documents
                        (document_code, resident_id, title, document_type, original_file_name, file_path,
                         mime_type, file_size_bytes, uploaded_by_user_id, status, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Review', ?)"
                );
                $stmt->bind_param(
                    'sisssssiis',
                    $tempCode,
                    $residentId,
                    $title,
                    $form['document_type'],
                    $originalName,
                    $relativePath,
                    $mime,
                    $storedSize,
                    $uploader,
                    $remarks
                );
                $stmt->execute();
                $newDocumentId = (int) $conn->insert_id;
                $stmt->close();

                $newCode = bms_assign_code($conn, 'documents', 'document_id', 'document_code', $newDocumentId, 'DOC-');

                if (!move_uploaded_file((string) $upload['tmp_name'], $storedPath)) {
                    throw new RuntimeException('The uploaded file could not be saved in ' . $uploadDirectory);
                }
                $fileMoved = true;
                @chmod($storedPath, 0644);

                $conn->commit();

                bms_flash_set(
                    'documents',
                    'success',
                    'Document ' . $newCode . ' (' . $form['document_type'] . ' for ' . $residentName . ') was uploaded and is now pending review.'
                );
                header('Location: documents.php');
                exit;
            } catch (Throwable $e) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // nothing more to undo
                }
                if ($fileMoved && is_file($storedPath)) {
                    @unlink($storedPath);
                }
                error_log('Document could not be saved: ' . $e->getMessage());
                $formErrors[] = 'The document could not be saved. Please try again. If it keeps happening, check that the uploads folder can be written to.';
                $formErrors[] = 'Please choose the file again before saving.';
            }
        }

    } elseif ($action === 'verify_document') {

        // ---------- Mark a document as verified ----------

        $documentIdText = bms_post('document_id');
        $failure = '';
        $successMessage = '';

        if (!ctype_digit($documentIdText) || (int) $documentIdText < 1) {
            $failure = 'The selected document is not valid.';
        } else {
            $documentId = (int) $documentIdText;
            try {
                $stmt = $conn->prepare('SELECT document_code, status FROM documents WHERE document_id = ? LIMIT 1');
                $stmt->bind_param('i', $documentId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();

                if (!$target) {
                    $failure = 'This document could not be found.';
                } elseif ($target['status'] !== 'Pending Review') {
                    $failure = 'Document ' . $target['document_code'] . ' is not waiting for review (it is ' . $target['status'] . ').';
                } else {
                    $stmt = $conn->prepare("UPDATE documents SET status = 'Verified' WHERE document_id = ? AND status = 'Pending Review'");
                    $stmt->bind_param('i', $documentId);
                    $stmt->execute();
                    $changed = $stmt->affected_rows;
                    $stmt->close();

                    if ($changed === 1) {
                        $successMessage = 'Document ' . $target['document_code'] . ' was marked as verified.';
                    } else {
                        $failure = 'The document was not changed. It may have been updated by someone else. Refresh the page and check.';
                    }
                }
            } catch (Throwable $e) {
                error_log('Document could not be verified: ' . $e->getMessage());
                $failure = 'The document could not be updated. Please try again.';
            }
        }

        bms_flash_set('documents', $failure === '' ? 'success' : 'error', $failure === '' ? $successMessage : $failure);
        header('Location: documents.php');
        exit;

    } elseif ($action === 'email_document') {

        // ---------- Email a document ----------

        $documentIdText = bms_post('document_id');
        $toEmail = trim(bms_post('to_email'));
        $subject = trim(bms_post('subject'));
        $message = trim(bms_post('message'));
        $failure = '';
        $successMessage = '';

        if (!ctype_digit($documentIdText) || (int) $documentIdText < 1) {
            $failure = 'The selected document is not valid.';
        } elseif ($toEmail === '' || bms_strlen($toEmail) > 254 || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $failure = 'Enter a valid email address to send the document to.';
        } elseif ($subject === '' || bms_strlen($subject) > 150 || preg_match('/[\r\n]/', $subject)) {
            $failure = 'Enter a subject (one line, 150 characters at most).';
        } elseif (bms_strlen($message) > 2000) {
            $failure = 'The message is too long (2000 characters at most).';
        } elseif (!$mailReady) {
            $failure = 'Email is not set up yet. Copy includes/mail_config.example.php to includes/mail_config.php and fill in the email settings first.';
        } else {
            $documentId = (int) $documentIdText;
            try {
                $stmt = $conn->prepare('SELECT document_code, original_file_name, file_path, document_type FROM documents WHERE document_id = ? LIMIT 1');
                $stmt->bind_param('i', $documentId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();

                if (!$target) {
                    $failure = 'This document could not be found.';
                } else {
                    $diskPath = bms_document_disk_path((string) $target['file_path']);
                    if ($diskPath === null) {
                        $failure = 'The file for ' . $target['document_code'] . ' is missing on the server, so it cannot be emailed.';
                    } else {
                        if ($message === '') {
                            $message = "Good day,\n\nPlease find the attached document from Barangay "
                                . $barangay['barangay'] . ', ' . $barangay['city'] . ".\n\nThank you.";
                        }
                        $sent = bms_send_document_email($toEmail, '', $subject, $message, $diskPath, (string) $target['original_file_name']);
                        if ($sent['ok']) {
                            $successMessage = 'Document ' . $target['document_code'] . ' was emailed to ' . $toEmail . '.';
                        } else {
                            $failure = $sent['message'];
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('Document email failed: ' . $e->getMessage());
                $failure = 'The document could not be emailed. Please try again.';
            }
        }

        bms_flash_set('documents', $failure === '' ? 'success' : 'error', $failure === '' ? $successMessage : $failure);
        header('Location: documents.php');
        exit;

    } else {

        $pageError = 'That action is not recognised. Refresh the page and try again.';

    }
}

$flash = bms_flash_get('documents');


// ============================================================
// LOAD DATA
// ============================================================

$documents = [];
$residentOptions = [];
$dbError = false;

$totalDocuments = 0;
$verifiedDocuments = 0;
$pendingDocuments = 0;
$credentialCount = 0;
$hasArchived = false;

try {
    $result = $conn->query(
        "SELECT d.document_id, d.document_code, d.resident_id, d.document_type, d.original_file_name,
                d.file_path, d.file_size_bytes, d.uploaded_at, d.status, d.remarks,
                r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix,
                r.email AS resident_email,
                u.full_name AS uploaded_by_name
         FROM documents d
         LEFT JOIN residents r ON r.resident_id = d.resident_id
         LEFT JOIN users u ON u.user_id = d.uploaded_by_user_id
         ORDER BY d.uploaded_at DESC, d.document_id DESC"
    );
    while ($row = $result->fetch_assoc()) {
        $documents[] = $row;
    }
    $result->free();

    $residentOptions = bms_resident_picker_options($conn);
} catch (Throwable $e) {
    error_log('Documents page could not load: ' . $e->getMessage());
    $dbError = true;
}

foreach ($documents as $document) {
    $totalDocuments++;
    if ($document['status'] === 'Verified') {
        $verifiedDocuments++;
    } elseif ($document['status'] === 'Pending Review') {
        $pendingDocuments++;
    } else {
        $hasArchived = true;
    }
    if (bms_document_category((string) $document['document_type']) === 'Official Credential') {
        $credentialCount++;
    }
}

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
        Documents | Barangay Management System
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
        href="../css/documents.css"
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
                    <span>The document records could not be loaded from the database. Check that XAMPP MySQL is running and that the database update (SQL file) has been imported.</span>
                </div>
            <?php endif; ?>


            <!-- Page Heading -->

            <div class="page-heading">


                <div>

                    <h1>
                        Documents
                    </h1>

                    <p>
                        Manage resident credentials, certificates, and other official documents.
                    </p>

                </div>


                <button
                    type="button"
                    class="upload-document-button"
                    id="uploadDocumentButton"
                >

                    <span>
                        +
                    </span>

                    Upload Document

                </button>


            </div>



            <!-- ==================================================
                 STATISTICS
                 ================================================== -->

            <div class="document-statistics">


                <!-- Total -->

                <div class="document-stat-card">

                    <div class="stat-icon blue-stat">
                        □
                    </div>

                    <div>

                        <span>
                            Total Documents
                        </span>

                        <strong>
                            <?= (int) $totalDocuments ?>
                        </strong>

                    </div>

                </div>


                <!-- Verified -->

                <div class="document-stat-card">

                    <div class="stat-icon green-stat">
                        ✓
                    </div>

                    <div>

                        <span>
                            Verified Documents
                        </span>

                        <strong>
                            <?= (int) $verifiedDocuments ?>
                        </strong>

                    </div>

                </div>


                <!-- Pending -->

                <div class="document-stat-card">

                    <div class="stat-icon orange-stat">
                        ◷
                    </div>

                    <div>

                        <span>
                            Pending Review
                        </span>

                        <strong>
                            <?= (int) $pendingDocuments ?>
                        </strong>

                    </div>

                </div>


                <!-- Credentials -->

                <div class="document-stat-card">

                    <div class="stat-icon purple-stat">
                        ID
                    </div>

                    <div>

                        <span>
                            Official Credentials
                        </span>

                        <strong>
                            <?= (int) $credentialCount ?>
                        </strong>

                    </div>

                </div>


            </div>



            <!-- ==================================================
                 DOCUMENT PANEL
                 ================================================== -->

            <section class="document-panel">


                <!-- Search and Filters -->

                <div class="search-section">


                    <!-- Search -->

                    <div class="search-box">

                        <span>
                            🔍
                        </span>

                        <input
                            type="text"
                            id="documentSearch"
                            placeholder="Search document ID, resident name, resident ID, or file name..."
                        >

                    </div>


                    <!-- Category -->

                    <select
                        class="filter-select"
                        id="categoryFilter"
                    >

                        <option value="all">
                            All Categories
                        </option>

                        <option value="Official Credential">
                            Official Credential
                        </option>

                        <option value="Certificate">
                            Certificate
                        </option>

                        <option value="Personal Document">
                            Personal Document
                        </option>

                    </select>


                    <!-- Type -->

                    <select
                        class="filter-select"
                        id="typeFilter"
                    >

                        <option value="all">
                            All Document Types
                        </option>

                        <?php foreach (array_keys(bms_document_types()) as $typeName): ?>
                            <option value="<?= bms_h($typeName) ?>">
                                <?= bms_h($typeName) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>


                    <!-- Status -->

                    <select
                        class="filter-select"
                        id="statusFilter"
                    >

                        <option value="all">
                            All Status
                        </option>

                        <option value="Verified">
                            Verified
                        </option>

                        <option value="Pending Review">
                            Pending Review
                        </option>

                        <?php if ($hasArchived): ?>
                            <option value="Archived">
                                Archived
                            </option>
                        <?php endif; ?>

                    </select>


                </div>



                <!-- ==================================================
                     TABLE
                     ================================================== -->

                <div class="table-container">


                    <table class="document-table">


                        <thead>

                            <tr>

                                <th>
                                    Document ID
                                </th>

                                <th>
                                    Resident
                                </th>

                                <th>
                                    Document Type
                                </th>

                                <th>
                                    Category
                                </th>

                                <th>
                                    File Name
                                </th>

                                <th>
                                    Date Uploaded
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Actions
                                </th>

                            </tr>

                        </thead>


                        <tbody
                            id="documentTableBody"
                        >


                        <?php foreach ($documents as $document): ?>
                            <?php
                            $hasResident = $document['resident_id'] !== null && $document['resident_code'] !== null;
                            $residentName = $hasResident ? bms_full_name($document) : '—';
                            $residentCode = $hasResident ? (string) $document['resident_code'] : '';
                            $category = bms_document_category((string) $document['document_type']);

                            $storedExtension = strtolower(pathinfo((string) $document['file_path'], PATHINFO_EXTENSION));
                            $previewKind = $storedExtension === 'pdf' ? 'pdf' : (in_array($storedExtension, ['jpg', 'png'], true) ? 'image' : '');
                            $iconText = strtoupper(substr((string) pathinfo((string) $document['original_file_name'], PATHINFO_EXTENSION), 0, 4));
                            if ($iconText === '') {
                                $iconText = 'FILE';
                            }

                            $status = (string) $document['status'];
                            if ($status === 'Verified') {
                                $statusClass = 'verified';
                                $statusText = '✓ Verified';
                            } elseif ($status === 'Pending Review') {
                                $statusClass = 'pending';
                                $statusText = '◷ Pending';
                            } else {
                                $statusClass = 'archived';
                                $statusText = $status;
                            }

                            $details = [
                                'id'            => (int) $document['document_id'],
                                'code'          => (string) $document['document_code'],
                                'status'        => $status,
                                'resident'      => $residentName,
                                'residentCode'  => $residentCode,
                                'residentEmail' => (string) ($document['resident_email'] ?? ''),
                                'type'          => (string) $document['document_type'],
                                'category'      => $category,
                                'fileName'      => (string) $document['original_file_name'],
                                'fileSize'      => bms_format_bytes($document['file_size_bytes']),
                                'uploaded'      => bms_date_label($document['uploaded_at']),
                                'uploadedBy'    => (string) ($document['uploaded_by_name'] ?? ''),
                                'remarks'       => (string) ($document['remarks'] ?? ''),
                                'previewKind'   => $previewKind,
                                'viewUrl'       => 'document_file.php?id=' . (int) $document['document_id'],
                                'downloadUrl'   => 'document_file.php?id=' . (int) $document['document_id'] . '&download=1',
                            ];
                            ?>

                            <tr
                                data-id="<?= bms_h(bms_lower((string) $document['document_code'])) ?>"
                                data-resident="<?= bms_h(bms_lower($residentName)) ?>"
                                data-resident-id="<?= bms_h(bms_lower($residentCode)) ?>"
                                data-type="<?= bms_h($document['document_type']) ?>"
                                data-category="<?= bms_h($category) ?>"
                                data-file="<?= bms_h(bms_lower((string) $document['original_file_name'])) ?>"
                                data-status="<?= bms_h($status) ?>"
                                data-details="<?= bms_json_attr($details) ?>"
                            >


                                <!-- Document ID -->

                                <td>

                                    <span
                                        class="document-id"
                                    >
                                        <?= bms_h($document['document_code']) ?>
                                    </span>

                                </td>


                                <!-- Resident -->

                                <td>

                                    <div
                                        class="resident-name"
                                    >


                                        <div
                                            class="resident-avatar"
                                        >
                                            <?= bms_h(bms_initial($residentName)) ?>
                                        </div>


                                        <div>

                                            <strong>
                                                <?= bms_h($residentName) ?>
                                            </strong>

                                            <span>
                                                <?= bms_h($residentCode) ?>
                                            </span>

                                        </div>


                                    </div>

                                </td>


                                <!-- Type -->

                                <td>

                                    <span
                                        class="document-type"
                                    >
                                        <?= bms_h($document['document_type']) ?>
                                    </span>

                                </td>


                                <!-- Category -->

                                <td>
                                    <?= bms_h($category) ?>
                                </td>


                                <!-- File -->

                                <td>

                                    <div
                                        class="file-name"
                                    >

                                        <span
                                            class="file-icon<?= $previewKind === 'image' ? ' image' : '' ?>"
                                        >
                                            <?= bms_h($iconText) ?>
                                        </span>

                                        <span>
                                            <?= bms_h($document['original_file_name']) ?>
                                        </span>

                                    </div>

                                </td>


                                <!-- Date -->

                                <td>
                                    <?= bms_h(bms_date_label($document['uploaded_at'])) ?>
                                </td>


                                <!-- Status -->

                                <td>

                                    <span
                                        class="status-badge <?= bms_h($statusClass) ?>"
                                    >
                                        <?= bms_h($statusText) ?>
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


                                        <button
                                            type="button"
                                            class="action-button download-button"
                                        >
                                            Download
                                        </button>


                                        <button
                                            type="button"
                                            class="action-button email-button"
                                        >
                                            Email
                                        </button>


                                    </div>

                                </td>


                            </tr>


                        <?php endforeach; ?>


                        </tbody>


                    </table>


                    <!-- No Results -->

                    <div
                        class="no-results"
                        id="noResults"
                    >

                        <div>
                            🔍
                        </div>

                        <h3>
                            <?= $totalDocuments === 0 ? 'No documents yet' : 'No documents found' ?>
                        </h3>

                        <p>
                            <?= $totalDocuments === 0
                                ? 'Use the Upload Document button to add the first one.'
                                : 'Try changing your search or filters.' ?>
                        </p>

                    </div>


                </div>



                <!-- Table Footer -->

                <div class="table-footer">


                    <span id="resultCount">

                        Showing
                        <?= (int) $totalDocuments ?>
                        <?= $totalDocuments === 1 ? 'document' : 'documents' ?>

                    </span>


                    <div class="pagination" id="documentPagination">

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
     UPLOAD DOCUMENT FORM
     ========================================================== -->

<script type="application/json" id="residentOptions"><?= bms_json_script($residentOptions) ?></script>

<div
    class="bms-modal-overlay"
    id="documentFormModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="documentFormTitle"
    <?= $openUploadForm ? 'data-open-on-load' : '' ?>
    hidden
>
    <div class="bms-modal">

        <form
            class="bms-modal-form"
            method="post"
            action="documents.php"
            enctype="multipart/form-data"
            autocomplete="off"
        >

            <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="upload_document">

            <div class="bms-modal-header">
                <div>
                    <h2 id="documentFormTitle">Upload Document</h2>
                    <p>The file is saved on the server and the record in the database.</p>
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
                        <label for="documentResident">Resident <span>*</span></label>
                        <div class="bms-picker" id="documentResidentPicker" data-bms-picker data-source="residentOptions">
                            <input
                                type="text"
                                id="documentResident"
                                data-picker-input
                                data-autofocus
                                placeholder="Search by name or resident ID..."
                                autocomplete="off"
                                role="combobox"
                                aria-expanded="false"
                                aria-controls="documentResidentResults"
                                required
                            >
                            <input type="hidden" name="resident_id" data-picker-value value="<?= bms_h($form['resident_id']) ?>">
                            <div class="bms-picker-results" id="documentResidentResults" data-picker-results role="listbox" hidden></div>
                            <small class="bms-picker-message" data-picker-message hidden>Choose a resident from the list.</small>
                        </div>
                    </div>

                    <div class="bms-field">
                        <label for="documentType">Document Type <span>*</span></label>
                        <select id="documentType" name="document_type" required>
                            <option value="">Select document type</option>
                            <?php foreach (bms_document_types() as $typeName => $typeCategory): ?>
                                <option
                                    value="<?= bms_h($typeName) ?>"
                                    data-category="<?= bms_h($typeCategory) ?>"
                                    <?= $form['document_type'] === $typeName ? 'selected' : '' ?>
                                >
                                    <?= bms_h($typeName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="bms-field">
                        <label for="documentCategory">Category</label>
                        <input type="text" id="documentCategory" value="" placeholder="Set by the document type" readonly tabindex="-1">
                    </div>

                    <div class="bms-field full">
                        <label for="documentFile">File <span>*</span></label>
                        <input
                            type="file"
                            id="documentFile"
                            name="document_file"
                            accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                            required
                        >
                        <small>PDF, JPG or PNG, up to 10 MB.</small>
                    </div>

                    <div class="bms-field full">
                        <label for="documentRemarks">Remarks</label>
                        <textarea
                            id="documentRemarks"
                            name="remarks"
                            maxlength="2000"
                            placeholder="Optional notes about this document"
                        ><?= bms_h($form['remarks']) ?></textarea>
                    </div>

                </div>

            </div>

            <div class="bms-modal-footer">
                <button type="button" class="bms-btn secondary" data-modal-close>Cancel</button>
                <button type="submit" class="bms-btn primary" data-busy-text="Uploading…">Upload Document</button>
            </div>

        </form>

    </div>
</div>



<!-- ==========================================================
     VIEW DOCUMENT
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="documentViewModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="documentViewTitle"
    hidden
>
    <div class="bms-modal wide">

        <div class="bms-modal-header">
            <div>
                <h2 id="documentViewTitle">Document Details</h2>
                <p id="viewSubtitle"></p>
            </div>
            <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
        </div>

        <div class="bms-modal-body">

            <dl class="bms-detail-grid">
                <div class="bms-detail"><dt>Document ID</dt><dd data-view="code"></dd></div>
                <div class="bms-detail"><dt>Status</dt><dd data-view="status"></dd></div>
                <div class="bms-detail"><dt>Resident</dt><dd data-view="resident"></dd></div>
                <div class="bms-detail"><dt>Resident ID</dt><dd data-view="residentCode"></dd></div>
                <div class="bms-detail"><dt>Document Type</dt><dd data-view="type"></dd></div>
                <div class="bms-detail"><dt>Category</dt><dd data-view="category"></dd></div>
                <div class="bms-detail"><dt>File Name</dt><dd data-view="fileName"></dd></div>
                <div class="bms-detail"><dt>File Size</dt><dd data-view="fileSize"></dd></div>
                <div class="bms-detail"><dt>Date Uploaded</dt><dd data-view="uploaded"></dd></div>
                <div class="bms-detail"><dt>Uploaded By</dt><dd data-view="uploadedBy"></dd></div>
                <div class="bms-detail full"><dt>Remarks</dt><dd class="plain" data-view="remarks"></dd></div>
            </dl>

            <div class="bms-preview" id="documentPreview" hidden></div>

        </div>

        <div class="bms-modal-footer">
            <button type="button" class="bms-btn secondary" data-modal-close>Close</button>
            <button type="button" class="bms-btn secondary" id="viewOpenButton">Open File</button>

            <form class="bms-inline-form" method="post" action="documents.php" id="verifyForm" hidden>
                <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="verify_document">
                <input type="hidden" name="document_id" id="verifyDocumentId" value="">
                <button type="submit" class="bms-btn success" data-busy-text="Saving…">Mark as Verified</button>
            </form>
        </div>

    </div>
</div>



<!-- ==========================================================
     EMAIL DOCUMENT
     ========================================================== -->

<div
    class="bms-modal-overlay"
    id="documentEmailModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="documentEmailTitle"
    hidden
>
    <div class="bms-modal">

        <form class="bms-modal-form" method="post" action="documents.php" autocomplete="off">

            <input type="hidden" name="csrf_token" value="<?= bms_h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="email_document">
            <input type="hidden" name="document_id" id="emailDocumentId" value="">

            <div class="bms-modal-header">
                <div>
                    <h2 id="documentEmailTitle">Send Document via Email</h2>
                    <p id="emailSubtitle"></p>
                </div>
                <button type="button" class="bms-modal-close" data-modal-close aria-label="Close">×</button>
            </div>

            <div class="bms-modal-body">

                <?php if (!$mailReady): ?>
                    <div class="bms-alert error in-modal" role="alert">
                        <span>Email is not set up yet. Copy <strong>includes/mail_config.example.php</strong> to <strong>includes/mail_config.php</strong> and fill in the email account settings (the file explains how). Until then, documents cannot be sent.</span>
                    </div>
                <?php endif; ?>

                <div class="bms-form-grid">

                    <div class="bms-field full">
                        <label for="emailTo">Send to <span>*</span></label>
                        <input type="email" id="emailTo" name="to_email" maxlength="254" placeholder="name@example.com" required>
                        <small id="emailToHint">Type the email address of the person who should receive the file.</small>
                    </div>

                    <div class="bms-field full">
                        <label for="emailSubject">Subject <span>*</span></label>
                        <input type="text" id="emailSubject" name="subject" maxlength="150" required>
                    </div>

                    <div class="bms-field full">
                        <label for="emailMessage">Message</label>
                        <textarea id="emailMessage" name="message" maxlength="2000"></textarea>
                        <small id="emailAttachment"></small>
                    </div>

                </div>

            </div>

            <div class="bms-modal-footer">
                <button type="button" class="bms-btn secondary" data-modal-close>Cancel</button>
                <button
                    type="submit"
                    class="bms-btn primary"
                    data-busy-text="Sending…"
                    <?= $mailReady ? '' : 'disabled' ?>
                >Send Email</button>
            </div>

        </form>

    </div>
</div>


<script>
    window.BMS_DOCUMENT_PAGE = <?= json_encode([
        'barangay' => 'Barangay ' . $barangay['barangay'] . ', ' . $barangay['city'],
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="../js/records-ui.js"></script>
<script
    src="../js/documents.js"
></script>

</body>

</html>
