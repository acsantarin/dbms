<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// RESIDENT PROFILE PAGE - DATABASE CONNECTED
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

function profileEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$residentId = $_GET['resident_id'] ?? '';
if (!is_string($residentId) || !ctype_digit($residentId) || (int) $residentId < 1) {
    header('Location: residents.php');
    exit;
}
$residentId = (int) $residentId;

try {
    $stmt = $conn->prepare(
        'SELECT r.*, h.household_code
         FROM residents r
         LEFT JOIN households h ON h.household_id = r.household_id
         WHERE r.resident_id = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $residentId);
    $stmt->execute();
    $result = $stmt->get_result();
    $resident = $result->fetch_assoc();
    $stmt->close();

    if (!$resident) {
        http_response_code(404);
        exit(
            '<!doctype html><html lang="en"><meta charset="utf-8"><title>Resident Not Found</title>' .
            '<body style="font-family:Arial,sans-serif;padding:40px">' .
            '<h1>Resident not found</h1><p>The selected resident record may have been removed.</p>' .
            '<p><a href="residents.php">Return to Residents</a></p></body></html>'
        );
    }

    $householdMembers = [];
    if ($resident['household_id'] !== null) {
        $householdStmt = $conn->prepare(
            'SELECT first_name, middle_name, last_name, suffix, household_role, resident_status
             FROM residents
             WHERE household_id = ?
             ORDER BY
                CASE WHEN household_role = "Household Head" THEN 0 ELSE 1 END,
                last_name ASC,
                first_name ASC'
        );
        $profileHouseholdId = (int) $resident['household_id'];
        $householdStmt->bind_param('i', $profileHouseholdId);
        $householdStmt->execute();
        $householdResult = $householdStmt->get_result();

        while ($member = $householdResult->fetch_assoc()) {
            $parts = array_filter(
                [$member['first_name'], $member['middle_name'], $member['last_name'], $member['suffix']],
                static fn($part) => $part !== null && trim((string) $part) !== ''
            );
            $member['full_name'] = implode(' ', $parts);
            $initials = '';
            foreach (array_filter([$member['first_name'], $member['last_name']]) as $part) {
                $initials .= strtoupper(substr((string) $part, 0, 1));
            }
            $member['initials'] = $initials;
            $householdMembers[] = $member;
        }

        $householdStmt->close();
    }
} catch (Throwable $e) {
    error_log('Unable to load resident profile: ' . $e->getMessage());
    http_response_code(500);
    exit(
        '<!doctype html><html lang="en"><meta charset="utf-8"><title>Resident Profile Error</title>' .
        '<body style="font-family:Arial,sans-serif;padding:40px">' .
        '<h1>Unable to load resident profile</h1><p>Please return to Residents and try again.</p>' .
        '<p><a href="residents.php">Return to Residents</a></p></body></html>'
    );
}

// Documents and certificates that belong to this resident (read-only list).
// Each one is read on its own, so the profile still opens if one of them cannot be read.
$profileDocuments = [];
$profileCertificates = [];

try {
    $recordStmt = $conn->prepare(
        'SELECT document_id, document_code, document_type, status, mime_type, uploaded_at
         FROM documents
         WHERE resident_id = ?
         ORDER BY uploaded_at DESC, document_id DESC
         LIMIT 25'
    );
    $recordStmt->bind_param('i', $residentId);
    $recordStmt->execute();
    $profileDocuments = $recordStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $recordStmt->close();
} catch (Throwable $e) {
    error_log('Resident profile: documents could not be read: ' . $e->getMessage());
}

try {
    $recordStmt = $conn->prepare(
        'SELECT certificate_id, certificate_code, certificate_type, status, request_date, release_date
         FROM certificates
         WHERE resident_id = ?
         ORDER BY certificate_id DESC
         LIMIT 25'
    );
    $recordStmt->bind_param('i', $residentId);
    $recordStmt->execute();
    $profileCertificates = $recordStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $recordStmt->close();
} catch (Throwable $e) {
    error_log('Resident profile: certificates could not be read: ' . $e->getMessage());
}

$nameParts = array_filter(
    [$resident['first_name'], $resident['middle_name'], $resident['last_name'], $resident['suffix']],
    static fn($part) => $part !== null && trim((string) $part) !== ''
);
$fullName = implode(' ', $nameParts);

$birthDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $resident['birth_date']);
$today = new DateTimeImmutable('today');
$age = $birthDateObject && $birthDateObject <= $today
    ? $birthDateObject->diff($today)->y
    : 'N/A';
$birthDateDisplay = $birthDateObject ? $birthDateObject->format('F j, Y') : 'Not provided';

$registrationDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $resident['registration_date']);
$registrationDateDisplay = $registrationDateObject
    ? $registrationDateObject->format('F j, Y')
    : 'Not provided';

$resident['id'] = $resident['resident_code'];
$resident['national_id'] = (string) ($resident['national_id_number'] ?? '');
$resident['household_code'] = (string) ($resident['household_code'] ?? '');
$resident['household_role'] = (string) ($resident['household_role'] ?? '');
$resident['household_label'] = $resident['household_code'] !== ''
    ? $resident['household_code']
    : 'Not assigned';

$nationalIdDisplay = 'Not provided';
if ($resident['national_id'] !== '') {
    $nationalIdPlain = trim($resident['national_id']);
    $nationalIdDisplay = str_repeat('•', max(0, strlen($nationalIdPlain) - 4))
        . substr($nationalIdPlain, -4);
}

$profilePictureUrl = '';
$storedPicture = (string) ($resident['profile_picture_path'] ?? '');
if ($storedPicture !== '' && strpos($storedPicture, 'uploads/residents/') === 0) {
    $pictureFileName = basename($storedPicture);
    if (preg_match('/^resident_[a-f0-9]+\.(jpg|png)$/i', $pictureFileName)) {
        $profilePictureUrl = '../uploads/residents/' . rawurlencode($pictureFileName);
    }
}

$initials = '';
foreach (array_filter([$resident['first_name'], $resident['last_name']]) as $part) {
    $initials .= strtoupper(substr((string) $part, 0, 1));
}

$statusClass = strtolower((string) $resident['resident_status']) === 'active'
    ? 'active-badge'
    : 'inactive-badge';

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
        Resident Profile | Barangay Management System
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
        href="../css/resident-profile.css"
    >
    <link rel="stylesheet" href="../css/profile-menu.css">

    <script src="../js/profile-menu.js" defer></script>
    <style>
        .inactive-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 999px;
            background: #fee2e2;
            color: #991b1b;
            font-weight: 600;
        }
        .inactive-badge .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #dc2626;
            display: inline-block;
        }
        #uploadDocumentButton:disabled {
            opacity: .65;
            cursor: not-allowed;
        }
    </style>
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
                    <?= htmlspecialchars((string) ($_SESSION['role'] ?? 'Barangay Staff'), ENT_QUOTES, 'UTF-8') ?> 👋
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


            <!-- Back -->

            <a
                href="residents.php"
                class="back-link"
            >

                ← Back to Residents

            </a>



            <?php if (($_GET['updated'] ?? '') === '1'): ?>
                <div role="status" style="margin:0 0 18px;padding:14px 16px;border:1px solid #86efac;background:#f0fdf4;color:#166534;border-radius:10px;">
                    Resident information updated successfully.
                </div>
            <?php endif; ?>

            <!-- ==================================================
                 PROFILE HEADER
                 ================================================== -->

            <section class="profile-header-panel">


                <div class="profile-main">


                    <!-- Picture -->

                    <div class="large-profile-picture">
                        <?php if ($profilePictureUrl !== ''): ?>
                            <img
                                src="<?= profileEscape($profilePictureUrl) ?>"
                                alt="<?= profileEscape($fullName) ?> profile picture"
                                style="width:100%;height:100%;object-fit:cover;border-radius:inherit;"
                            >
                        <?php else: ?>
                            <span><?= profileEscape($initials !== '' ? $initials : 'R') ?></span>
                        <?php endif; ?>
                    </div>


                    <!-- Main Information -->

                    <div class="profile-main-information">

                        <div class="name-row">

                            <h1>
                                <?= profileEscape($fullName) ?>
                            </h1>

                            <span class="<?= profileEscape($statusClass) ?>">

                                <span class="status-dot">
                                </span>

                                <?= profileEscape($resident['resident_status']) ?>

                            </span>

                        </div>


                        <p class="resident-id">
                            <?= profileEscape($resident["id"]) ?>
                        </p>


                        <p class="profile-address">

                            📍
                            <?= profileEscape($resident["address"]) ?>

                        </p>

                    </div>


                </div>


                <!-- Profile Actions -->

                <div class="profile-actions">

                    <a
                        class="secondary-button"
                        href="edit_resident.php?resident_id=<?= (int) $residentId ?>"
                        style="text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;"
                    >
                        ✎ Edit Profile
                    </a>


                    <button
                        class="primary-button"
                        id="printProfileButton"
                    >

                        🖨
                        Print

                    </button>

                </div>


            </section>



            <!-- ==================================================
                 PROFILE GRID
                 ================================================== -->

            <div class="profile-grid">


                <!-- ==============================================
                     PERSONAL INFORMATION
                     ============================================== -->

                <section class="profile-panel">


                    <div class="profile-panel-header">

                        <div class="panel-title-icon blue-title-icon">
                            ♙
                        </div>

                        <div>

                            <h2>
                                Personal Information
                            </h2>

                            <p>
                                Basic personal details
                            </p>

                        </div>

                    </div>


                    <div class="information-grid">


                        <div class="information-item">

                            <span>
                                Full Name
                            </span>

                            <strong>
                                <?= profileEscape($fullName) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Date of Birth
                            </span>

                            <strong>
                                <?= profileEscape($birthDateDisplay) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Age
                            </span>

                            <strong>
                                <?= profileEscape($age) ?> years old
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Sex
                            </span>

                            <strong>
                                <?= profileEscape($resident["sex"]) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Civil Status
                            </span>

                            <strong>
                                <?= profileEscape($resident["civil_status"]) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Blood Type
                            </span>

                            <strong>
                                <?= profileEscape($resident["blood_type"] ?: "Not provided") ?>
                            </strong>

                        </div>


                    </div>


                </section>



                <!-- ==============================================
                     CONTACT INFORMATION
                     ============================================== -->

                <section class="profile-panel">


                    <div class="profile-panel-header">

                        <div class="panel-title-icon green-title-icon">
                            ☎
                        </div>

                        <div>

                            <h2>
                                Contact Information
                            </h2>

                            <p>
                                Contact details
                            </p>

                        </div>

                    </div>


                    <div class="information-grid">


                        <div class="information-item">

                            <span>
                                Contact Number
                            </span>

                            <strong>
                                <?= profileEscape($resident["contact_number"] ?: "Not provided") ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Email Address
                            </span>

                            <strong>
                                <?= profileEscape($resident["email"] ?: "Not provided") ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Occupation
                            </span>

                            <strong>
                                <?= profileEscape($resident["occupation"] ?: "Not provided") ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Purok / Sitio
                            </span>

                            <strong>
                                <?= profileEscape($resident["purok"]) ?>
                            </strong>

                        </div>


                    </div>


                </section>



                <!-- ==============================================
                     HOUSEHOLD INFORMATION
                     ============================================== -->

                <section class="profile-panel">


                    <div class="profile-panel-header">

                        <div class="panel-title-icon purple-title-icon">
                            ⌂
                        </div>

                        <div>

                            <h2>
                                Household Information
                            </h2>

                            <p>
                                Family and household details
                            </p>

                        </div>

                    </div>


                    <div class="household-summary">


                        <div class="household-id-card">

                            <span>
                                Household ID
                            </span>

                            <strong>
                                <?= profileEscape($resident['household_label']) ?>
                            </strong>

                        </div>


                        <div class="household-id-card">

                            <span>
                                Role in Household
                            </span>

                            <strong>
                                <?= profileEscape($resident["household_role"] !== "" ? $resident["household_role"] : "Not specified") ?>
                            </strong>

                        </div>


                        <div class="household-id-card">

                            <span>
                                Household Members
                            </span>

                            <strong>
                                <?= count($householdMembers) ?> <?= count($householdMembers) === 1 ? 'Member' : 'Members' ?>
                            </strong>

                        </div>


                    </div>


                    <div class="family-member-list">
                        <?php if ($householdMembers): ?>
                            <?php foreach ($householdMembers as $member): ?>
                                <div class="family-member">
                                    <div class="family-avatar"><?= profileEscape($member['initials'] ?: 'R') ?></div>
                                    <div>
                                        <strong><?= profileEscape($member['full_name']) ?></strong>
                                        <span><?= profileEscape($member['household_role'] ?: 'Role not specified') ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p>No household members are linked to this resident yet.</p>
                        <?php endif; ?>
                    </div>


                </section>



                <!-- ==============================================
                     OFFICIAL INFORMATION
                     ============================================== -->

                <section class="profile-panel">


                    <div class="profile-panel-header">

                        <div class="panel-title-icon orange-title-icon">
                            ◈
                        </div>

                        <div>

                            <h2>
                                Official Information
                            </h2>

                            <p>
                                Registration and identification
                            </p>

                        </div>

                    </div>


                    <div class="information-grid">


                        <div class="information-item">

                            <span>
                                Resident ID
                            </span>

                            <strong>
                                <?= profileEscape($resident["id"]) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                National ID
                            </span>

                            <strong>
                                <?= profileEscape($nationalIdDisplay) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Resident Status
                            </span>

                            <strong class="green-text">
                                <?= profileEscape($resident["resident_status"]) ?>
                            </strong>

                        </div>


                        <div class="information-item">

                            <span>
                                Registration Date
                            </span>

                            <strong>
                                <?= profileEscape($registrationDateDisplay) ?>
                            </strong>

                        </div>


                        <div class="information-item full-width-item">

                            <span>
                                Complete Address
                            </span>

                            <strong>
                                <?= profileEscape($resident["address"]) ?>
                            </strong>

                        </div>


                    </div>


                </section>


            </div>



            <!-- ==================================================
                 DOCUMENTS
                 ================================================== -->

            <section class="profile-panel documents-panel">


                <div class="profile-panel-header">

                    <div class="panel-title-icon blue-title-icon">
                        □
                    </div>

                    <div>

                        <h2>
                            Documents &amp; Credentials
                        </h2>

                        <p>
                            Resident's official documents
                        </p>

                    </div>


                    <a
                        class="upload-document-button"
                        id="uploadDocumentButton"
                        href="documents.php?new=1&amp;resident_id=<?= (int) $residentId ?>"
                        style="display:inline-flex;align-items:center;text-decoration:none;"
                    >
                        + Upload Document
                    </a>

                </div>


                <div class="document-list">
                    <?php if ($profileDocuments || $profileCertificates): ?>

                        <?php foreach ($profileDocuments as $profileDocument): ?>
                            <?php $profileIsImage = strpos((string) $profileDocument['mime_type'], 'image/') === 0; ?>
                            <div class="document-item">
                                <div class="document-icon <?= $profileIsImage ? 'purple-document' : 'blue-document' ?>">
                                    <?= $profileIsImage ? 'IMG' : 'PDF' ?>
                                </div>
                                <div class="document-information">
                                    <strong><?= profileEscape($profileDocument['document_type']) ?></strong>
                                    <span>
                                        <?= profileEscape($profileDocument['document_code']) ?>
                                        &bull; <?= profileEscape($profileDocument['status']) ?>
                                        &bull; Uploaded <?= profileEscape(bms_date_label($profileDocument['uploaded_at'])) ?>
                                    </span>
                                </div>
                                <div class="document-actions">
                                    <a href="document_file.php?id=<?= (int) $profileDocument['document_id'] ?>" target="_blank" rel="noopener">View</a>
                                    <a href="document_file.php?id=<?= (int) $profileDocument['document_id'] ?>&amp;download=1">Download</a>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <?php foreach ($profileCertificates as $profileCertificate): ?>
                            <?php $profileIssued = $profileCertificate['status'] === 'Released'; ?>
                            <div class="document-item">
                                <div class="document-icon green-document">CERT</div>
                                <div class="document-information">
                                    <strong><?= profileEscape($profileCertificate['certificate_type']) ?></strong>
                                    <span>
                                        <?= profileEscape($profileCertificate['certificate_code']) ?>
                                        <?php if ($profileIssued): ?>
                                            &bull; Issued <?= profileEscape(bms_date_label($profileCertificate['release_date'])) ?>
                                        <?php else: ?>
                                            &bull; <?= profileEscape(bms_certificate_bucket((string) $profileCertificate['status'])) ?>
                                            &bull; Requested <?= profileEscape(bms_date_label($profileCertificate['request_date'])) ?>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <?php if ($profileIssued): ?>
                                    <div class="document-actions">
                                        <a href="certificate_print.php?id=<?= (int) $profileCertificate['certificate_id'] ?>" target="_blank" rel="noopener">Print</a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>

                    <?php else: ?>
                        <div class="document-item">
                            <div class="document-icon blue-document">—</div>
                            <div class="document-information">
                                <strong>No documents or certificates yet</strong>
                                <span>Documents uploaded and certificates issued to this resident will appear here.</span>
                            </div>
                        </div>
                    <?php endif; ?>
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
                <?= htmlspecialchars(bms_info()['footer'], ENT_QUOTES, 'UTF-8') ?>
            </span>

        </footer>


    </main>

</div>


<script src="../js/resident-profile.js"></script>

</body>

</html>