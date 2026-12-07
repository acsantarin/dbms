<?php
// Resident edit page: updates the existing residents row; does not create duplicates.
require_once __DIR__ . '/../includes/auth.php';

function editEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function editPostString(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function editValidDate(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$residentIdRaw = $_GET['resident_id'] ?? '';
if (!is_string($residentIdRaw) || !ctype_digit($residentIdRaw) || (int) $residentIdRaw < 1) {
    header('Location: residents.php');
    exit;
}
$residentId = (int) $residentIdRaw;
$errors = [];
$success = '';

try {
    $stmt = $conn->prepare(
        'SELECT r.*, h.household_code
         FROM residents r
         LEFT JOIN households h ON h.household_id = r.household_id
         WHERE r.resident_id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $residentId);
    $stmt->execute();
    $resident = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$resident) {
        http_response_code(404);
        exit('Resident not found. <a href="residents.php">Return to Residents</a>');
    }
} catch (Throwable $e) {
    error_log('Load resident for edit failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load this resident right now. Please try again later.');
}

// The household head assignment is managed only through Add Household or a future
// dedicated head-transfer workflow. It cannot be changed from a regular resident edit.
$isCurrentHouseholdHead = (($resident['household_role'] ?? '') === 'Household Head');

$values = [
    'first_name' => (string) $resident['first_name'],
    'middle_name' => (string) ($resident['middle_name'] ?? ''),
    'last_name' => (string) $resident['last_name'],
    'suffix' => (string) ($resident['suffix'] ?? ''),
    'birth_date' => (string) $resident['birth_date'],
    'sex' => (string) $resident['sex'],
    'civil_status' => (string) $resident['civil_status'],
    'blood_type' => (string) ($resident['blood_type'] ?? ''),
    'contact_number' => (string) ($resident['contact_number'] ?? ''),
    'email' => (string) ($resident['email'] ?? ''),
    'house_number' => (string) ($resident['house_number'] ?? ''),
    'street' => (string) ($resident['street'] ?? ''),
    'purok' => (string) $resident['purok'],
    'address' => (string) $resident['address'],
    'occupation' => (string) ($resident['occupation'] ?? ''),
    'household_id' => (string) ($resident['household_id'] ?? ''),
    'household_role' => (string) ($resident['household_role'] ?? ''),
    'national_id_number' => (string) ($resident['national_id_number'] ?? ''),
    'resident_status' => (string) $resident['resident_status'],
    'registration_date' => (string) $resident['registration_date'],
];

$currentAssignedHouseholdId = (int) ($resident['household_id'] ?? 0);
$householdOptions = [];
try {
    $householdOptionsStmt = $conn->prepare(
        "SELECT household_id, household_code, address, purok, status
         FROM households
         WHERE status = 'Active' OR household_id = ?
         ORDER BY (status = 'Active') DESC, household_code ASC"
    );
    $householdOptionsStmt->bind_param('i', $currentAssignedHouseholdId);
    $householdOptionsStmt->execute();
    $householdOptionsResult = $householdOptionsStmt->get_result();
    while ($householdOption = $householdOptionsResult->fetch_assoc()) {
        $householdOptions[] = $householdOption;
    }
    $householdOptionsStmt->close();
} catch (Throwable $e) {
    error_log('Unable to load household choices for resident edit: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load household choices right now. Please try again later.');
}

$currentHouseholdLabel = 'Not assigned';
foreach ($householdOptions as $householdOption) {
    if ((string) $householdOption['household_id'] === (string) ($resident['household_id'] ?? '')) {
        $currentHouseholdLabel = $householdOption['household_code'] . ' — ' . $householdOption['purok'] . ' — ' . $householdOption['address'];
        if (($householdOption['status'] ?? '') === 'Inactive') {
            $currentHouseholdLabel .= ' (Inactive)';
        }
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $submittedToken)) {
        $errors[] = 'Security check failed. Please refresh the page and try again.';
    }

    foreach ($values as $key => $default) {
        // Even if someone alters the form request manually, keep a household head's
        // household and head role unchanged on this page.
        if ($isCurrentHouseholdHead && in_array($key, ['household_id', 'household_role'], true)) {
            continue;
        }
        $values[$key] = editPostString($key);
    }

    $allowedSex = ['Male', 'Female'];
    $allowedCivil = ['Single', 'Married', 'Widowed', 'Separated'];
    $allowedBlood = ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'];
    $allowedSuffix = ['', 'Jr.', 'Sr.', 'II', 'III', 'IV'];
    $allowedStatus = ['Active', 'Inactive'];
    $allowedRole = ['', 'Spouse', 'Child', 'Parent', 'Sibling', 'Relative', 'Other'];
    if ($isCurrentHouseholdHead) {
        $allowedRole[] = 'Household Head';
    }
    $allowedPuroks = ['Purok 1', 'Purok 2', 'Purok 3', 'Purok 4', 'Purok 5', 'Purok 6'];

    if ($values['first_name'] === '' || $values['last_name'] === '') {
        $errors[] = 'Name and last name are required.';
    }
    if (!editValidDate($values['birth_date']) || $values['birth_date'] > date('Y-m-d')) {
        $errors[] = 'Enter a valid birth date that is not in the future.';
    }
    if (!in_array($values['sex'], $allowedSex, true)) {
        $errors[] = 'Select a valid sex.';
    }
    if (!in_array($values['civil_status'], $allowedCivil, true)) {
        $errors[] = 'Select a valid civil status.';
    }
    if (!in_array($values['blood_type'], $allowedBlood, true)) {
        $errors[] = 'Select a valid blood type.';
    }
    if (!in_array($values['suffix'], $allowedSuffix, true)) {
        $errors[] = 'Select a valid suffix.';
    }
    if (!in_array($values['resident_status'], $allowedStatus, true)) {
        $errors[] = 'Select a valid resident status.';
    }
    if (!in_array($values['household_role'], $allowedRole, true)) {
        $errors[] = 'Select a valid household role.';
    }
    if (!in_array($values['purok'], $allowedPuroks, true)) {
        $errors[] = 'Select a valid Purok / Sitio.';
    }
    if ($values['address'] === '') {
        $errors[] = 'Full address is required.';
    }
    if (!editValidDate($values['registration_date'])) {
        $errors[] = 'Enter a valid registration date.';
    }
    if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address or leave the email field blank.';
    }

    $householdId = null;
    if ($values['household_id'] !== '') {
        if (!ctype_digit($values['household_id']) || (int) $values['household_id'] < 1) {
            $errors[] = 'Select a valid household or choose Not assigned.';
        } else {
            $selectedHouseholdId = (int) $values['household_id'];
            try {
                $householdStmt = $conn->prepare(
                    "SELECT household_id FROM households
                     WHERE household_id = ? AND (status = 'Active' OR household_id = ?)
                     LIMIT 1"
                );
                $householdStmt->bind_param('ii', $selectedHouseholdId, $currentAssignedHouseholdId);
                $householdStmt->execute();
                $householdRow = $householdStmt->get_result()->fetch_assoc();
                $householdStmt->close();
                if (!$householdRow) {
                    $errors[] = 'Select an existing active household. The current inactive household can be kept if it is already assigned.';
                } else {
                    $householdId = (int) $householdRow['household_id'];
                }
            } catch (Throwable $e) {
                error_log('Household lookup failed: ' . $e->getMessage());
                $errors[] = 'Unable to check the selected household right now.';
            }
        }
    }

    if (!$errors && !$isCurrentHouseholdHead && $householdId === null && $values['household_role'] !== '') {
        $errors[] = 'Select a household before choosing a household relationship, or choose Not specified.';
    }

    // Only Add Household may assign a head. A non-head resident cannot promote
    // themselves by crafting a custom POST request.
    if (!$errors && !$isCurrentHouseholdHead && $values['household_role'] === 'Household Head') {
        $errors[] = 'Household Head can only be assigned through the Add Household workflow.';
    }

    $newPicturePath = (string) ($resident['profile_picture_path'] ?? '');
    $uploadedNewPicture = false;
    if (!$errors && isset($_FILES['profile_picture']) && is_array($_FILES['profile_picture']) && ($_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $upload = $_FILES['profile_picture'];
        if (($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            $errors[] = 'The profile picture upload failed. Please try again.';
        } elseif (($upload['size'] ?? 0) > 5 * 1024 * 1024) {
            $errors[] = 'The profile picture must be 5 MB or smaller.';
        } else {
            $imageInfo = @getimagesize($upload['tmp_name']);
            $imageType = $imageInfo['mime'] ?? '';
            if ($imageType !== 'image/jpeg' && $imageType !== 'image/png') {
                $errors[] = 'Choose a valid JPG or PNG image.';
            } else {
                $extension = $imageType === 'image/png' ? 'png' : 'jpg';
                $uploadDirectory = dirname(__DIR__) . '/uploads/residents';
                if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                    $errors[] = 'The upload folder could not be created.';
                } else {
                    $fileName = 'resident_' . bin2hex(random_bytes(16)) . '.' . $extension;
                    $targetPath = $uploadDirectory . '/' . $fileName;
                    if (!move_uploaded_file($upload['tmp_name'], $targetPath)) {
                        $errors[] = 'The profile picture could not be saved.';
                    } else {
                        $newPicturePath = 'uploads/residents/' . $fileName;
                        $uploadedNewPicture = true;
                    }
                }
            }
        }
    }

    if (!$errors) {
        $nullable = static fn(string $value) => $value === '' ? null : $value;
        $middleName = $nullable($values['middle_name']);
        $suffix = $nullable($values['suffix']);
        $bloodType = $nullable($values['blood_type']);
        $contactNumber = $nullable($values['contact_number']);
        $email = $nullable($values['email']);
        $houseNumber = $nullable($values['house_number']);
        $street = $nullable($values['street']);
        $occupation = $nullable($values['occupation']);
        $householdRole = $nullable($values['household_role']);
        $nationalId = $nullable($values['national_id_number']);
        $picturePath = $newPicturePath === '' ? null : $newPicturePath;
        $firstName = $values['first_name'];
        $lastName = $values['last_name'];
        $birthDate = $values['birth_date'];
        $sex = $values['sex'];
        $civilStatus = $values['civil_status'];
        $purok = $values['purok'];
        $address = $values['address'];
        $residentStatus = $values['resident_status'];
        $registrationDate = $values['registration_date'];

        try {
            $update = $conn->prepare(
                'UPDATE residents SET
                    household_id = ?, first_name = ?, middle_name = ?, last_name = ?, suffix = ?,
                    birth_date = ?, sex = ?, civil_status = ?, blood_type = ?, contact_number = ?,
                    email = ?, house_number = ?, street = ?, purok = ?, address = ?, occupation = ?,
                    household_role = ?, national_id_number = ?, resident_status = ?, registration_date = ?,
                    profile_picture_path = ?
                 WHERE resident_id = ?'
            );
            $types = 'i' . str_repeat('s', 20) . 'i';
            $update->bind_param(
                $types,
                $householdId,
                $firstName,
                $middleName,
                $lastName,
                $suffix,
                $birthDate,
                $sex,
                $civilStatus,
                $bloodType,
                $contactNumber,
                $email,
                $houseNumber,
                $street,
                $purok,
                $address,
                $occupation,
                $householdRole,
                $nationalId,
                $residentStatus,
                $registrationDate,
                $picturePath,
                $residentId
            );
            $update->execute();
            $update->close();
            try {
                $clearDraft = $conn->prepare("DELETE FROM form_drafts WHERE user_id = ? AND form_type = 'edit_resident' AND record_key = ?");
                $clearUserId = (int) $_SESSION['user_id'];
                $clearRecordKey = (string) $residentId;
                $clearDraft->bind_param('is', $clearUserId, $clearRecordKey);
                $clearDraft->execute();
                $clearDraft->close();
            } catch (Throwable $draftError) {
                error_log('Unable to clear completed Edit Resident draft: ' . $draftError->getMessage());
            }
            header('Location: resident_profile.php?resident_id=' . $residentId . '&updated=1');
            exit;
        } catch (Throwable $e) {
            error_log('Update resident failed: ' . $e->getMessage());
            $errors[] = 'The resident information could not be updated. Please verify the entered details and try again.';
        }
    }
}

// Restore this user's unfinished edits on a normal page visit. POSTed values and
// validation errors are never overwritten by an older draft.
$draftRestored = false;
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $draftStmt = $conn->prepare("SELECT draft_data FROM form_drafts WHERE user_id = ? AND form_type = 'edit_resident' AND record_key = ? LIMIT 1");
        $draftUserId = (int) $_SESSION['user_id'];
        $draftRecordKey = (string) $residentId;
        $draftStmt->bind_param('is', $draftUserId, $draftRecordKey);
        $draftStmt->execute();
        $draftRow = $draftStmt->get_result()->fetch_assoc();
        $draftStmt->close();
        if ($draftRow) {
            $draftData = json_decode((string) $draftRow['draft_data'], true);
            if (is_array($draftData)) {
                foreach ($values as $draftField => $defaultValue) {
                    if (isset($draftData[$draftField]) && is_scalar($draftData[$draftField])) {
                        $values[$draftField] = (string) $draftData[$draftField];
                    }
                }
                $draftRestored = true;
            }
        }
    } catch (Throwable $e) {
        error_log('Unable to restore Edit Resident draft: ' . $e->getMessage());
    }
}

$currentPictureUrl = '';
$storedPicture = (string) ($resident['profile_picture_path'] ?? '');
if ($storedPicture !== '' && strpos($storedPicture, 'uploads/residents/') === 0) {
    $pictureFileName = basename($storedPicture);
    if (preg_match('/^resident_[a-f0-9]+\.(jpg|png)$/i', $pictureFileName)) {
        $currentPictureUrl = '../uploads/residents/' . rawurlencode($pictureFileName);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Resident | Barangay Management System</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/add-resident.css">
    <link rel="stylesheet" href="../css/profile-menu.css">
    <link rel="stylesheet" href="../css/household-search.css">
    <link rel="stylesheet" href="../css/form-drafts.css">
    <script src="../js/profile-menu.js" defer></script>
    <style>
        body { font-family: Inter, Arial, sans-serif; }
        .edit-page-content { padding: 28px 32px; }
        .edit-heading { display:flex; justify-content:space-between; gap:18px; align-items:flex-start; flex-wrap:wrap; margin-bottom:22px; }
        .edit-heading h1 { margin:10px 0 6px; color:#0f2748; }
        .edit-heading p { margin:0; color:#64748b; }
        .edit-link { color:#0757e9; text-decoration:none; font-weight:600; }
        .edit-notice { padding:13px 16px; border-radius:9px; margin-bottom:18px; }
        .edit-error { background:#fff1f2; border:1px solid #fecdd3; color:#9f1239; }
        .edit-panel { background:#fff; border:1px solid #dbe5f1; border-radius:14px; margin-bottom:18px; overflow:hidden; }
        .edit-panel h2 { margin:0; padding:18px 22px; border-bottom:1px solid #e2e8f0; font-size:18px; color:#15345a; }
        .edit-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:18px; padding:22px; }
        .edit-field { display:flex; flex-direction:column; gap:7px; min-width:0; }
        .edit-field.full { grid-column:1/-1; }
        .edit-field label { font-size:13px; font-weight:600; color:#243b5a; }
        .edit-field input,.edit-field select,.edit-field textarea { width:100%; box-sizing:border-box; padding:12px; border:1px solid #cbd8e8; border-radius:8px; background:#fff; color:#0f172a; font:inherit; font-size:14px; }
        .edit-field textarea { resize:vertical; min-height:76px; }
        .edit-picture { display:flex; align-items:center; gap:18px; }
        .edit-picture img { width:76px;height:76px;object-fit:cover;border-radius:50%;border:3px solid #dbeafe; }
        .edit-actions { display:flex; gap:12px; justify-content:flex-end; flex-wrap:wrap; padding:8px 0 22px; }
        .edit-actions button,.edit-actions a { display:inline-flex; align-items:center; justify-content:center; border-radius:8px; padding:12px 18px; font:inherit; font-weight:600; text-decoration:none; cursor:pointer; }
        .edit-save { background:#155eef; color:#fff; border:1px solid #155eef; }
        .edit-cancel { background:#fff; color:#1e3a5f; border:1px solid #cbd8e8; }
        @media(max-width:900px){ .edit-grid{grid-template-columns:repeat(2,minmax(0,1fr));}.edit-page-content{padding:22px 16px;} }
        @media(max-width:600px){ .edit-grid{grid-template-columns:1fr;}.edit-field.full{grid-column:auto;} }
    </style>
</head>
<body>
<div class="dashboard-wrapper">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <div class="sidebar-logo">BH</div>
            <div class="sidebar-brand-text"><h1>BARANGAY</h1><p>MANAGEMENT SYSTEM</p></div>
        </div>
        <nav class="sidebar-navigation">
            <a href="dashboard.php" class="nav-item"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
            <div class="nav-section-title">MAIN</div>
            <a href="residents.php" class="nav-item active"><span class="nav-icon">♟</span><span>Residents</span></a>
            <a href="non_residents.php" class="nav-item"><span class="nav-icon">♙</span><span>Non-Residents</span></a>
            <a href="households.php" class="nav-item"><span class="nav-icon">⌂</span><span>Households</span></a>
            <a href="certificates.php" class="nav-item"><span class="nav-icon">▣</span><span>Certificates</span></a>
            <a href="documents.php" class="nav-item"><span class="nav-icon">□</span><span>Documents</span></a>
            <a href="reports.php" class="nav-item"><span class="nav-icon">▥</span><span>Reports</span></a>
            <div class="nav-section-title">SYSTEM</div>
            <?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?>
                <a href="users.php" class="nav-item"><span class="nav-icon">♟</span><span>User Management</span></a>
            <?php endif; ?>
            <a href="#" class="nav-item"><span class="nav-icon">◷</span><span>Activity Logs</span></a>
            <a href="#" class="nav-item"><span class="nav-icon">⚙</span><span>Settings</span></a>
        </nav>
        <div class="sidebar-bottom">
            <form action="../logout.php" method="POST" class="sidebar-logout-form" style="margin:0;width:100%;">
                <input type="hidden" name="csrf_token" value="<?= editEscape($_SESSION['csrf_token'] ?? '') ?>">
                <button type="submit" class="nav-item logout-item" style="width:100%;border:0;background:transparent;text-align:left;font:inherit;cursor:pointer;">
                    <span class="nav-icon">↪</span><span>Logout</span>
                </button>
            </form>
        </div>
    </aside>
    <main class="main-content">
        <header class="top-header">
            <button class="menu-button" id="menuButton" type="button">☰</button>
            <div class="welcome-area"><span class="welcome-small">Welcome back,</span><h2><?= editEscape($_SESSION['role'] ?? 'Barangay Staff') ?> 👋</h2></div>
            <div class="header-right">
                <button class="notification-button" type="button">🔔</button>
                <?php require __DIR__ . '/../includes/profile_menu.php'; ?>
            </div>
        </header>
        <section class="edit-page-content">
            <div class="edit-heading">
                <div>
                    <a class="edit-link" href="resident_profile.php?resident_id=<?= $residentId ?>">← Back to Resident Profile</a>
                    <h1>Edit Resident Information</h1>
                    <p>Update the existing resident record. This will not create a duplicate.</p>
                </div>
                <div><strong>Resident Code:</strong> <?= editEscape($resident['resident_code']) ?></div>
            </div>

            <?php if ($errors): ?>
                <div class="edit-notice edit-error" role="alert">
                    <strong>Please check the following:</strong>
                    <ul><?php foreach ($errors as $error): ?><li><?= editEscape($error) ?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <?php if ($draftRestored): ?>
                <div class="draft-notice" role="status"><span>Your unfinished edits were restored.</span><button type="button" data-discard-draft>Discard draft</button></div>
            <?php endif; ?>
            <div class="draft-save-status" data-draft-status aria-live="polite"></div>
            <form data-draft-form data-draft-type="edit_resident" data-draft-key="<?= $residentId ?>" method="POST" action="edit_resident.php?resident_id=<?= $residentId ?>" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= editEscape($_SESSION['csrf_token'] ?? '') ?>">
                <section class="edit-panel">
                    <h2>Personal Information</h2>
                    <div class="edit-grid">
                        <div class="edit-field"><label for="first_name">Name *</label><input id="first_name" name="first_name" maxlength="60" required value="<?= editEscape($values['first_name']) ?>" placeholder="Enter given name(s)"></div>
                        <div class="edit-field"><label for="middle_name">Middle Name</label><input id="middle_name" name="middle_name" maxlength="60" value="<?= editEscape($values['middle_name']) ?>"></div>
                        <div class="edit-field"><label for="last_name">Last Name *</label><input id="last_name" name="last_name" maxlength="60" required value="<?= editEscape($values['last_name']) ?>"></div>
                        <div class="edit-field"><label for="suffix">Suffix</label><select id="suffix" name="suffix"><?php foreach ([''=>'None','Jr.'=>'Jr.','Sr.'=>'Sr.','II'=>'II','III'=>'III','IV'=>'IV'] as $val=>$label): ?><option value="<?= editEscape($val) ?>" <?= $values['suffix']===$val?'selected':'' ?>><?= editEscape($label) ?></option><?php endforeach; ?></select></div>
                        <div class="edit-field"><label for="birth_date">Date of Birth *</label><input type="date" id="birth_date" name="birth_date" required value="<?= editEscape($values['birth_date']) ?>" max="<?= date('Y-m-d') ?>"></div>
                        <div class="edit-field"><label for="sex">Sex *</label><select id="sex" name="sex" required><?php foreach (['Male','Female'] as $val): ?><option value="<?= $val ?>" <?= $values['sex']===$val?'selected':'' ?>><?= $val ?></option><?php endforeach; ?></select></div>
                        <div class="edit-field"><label for="civil_status">Civil Status *</label><select id="civil_status" name="civil_status" required><?php foreach (['Single','Married','Widowed','Separated'] as $val): ?><option value="<?= $val ?>" <?= $values['civil_status']===$val?'selected':'' ?>><?= $val ?></option><?php endforeach; ?></select></div>
                        <div class="edit-field"><label for="blood_type">Blood Type</label><select id="blood_type" name="blood_type"><?php foreach ([''=>'Not provided','A+'=>'A+','A-'=>'A-','B+'=>'B+','B-'=>'B-','AB+'=>'AB+','AB-'=>'AB-','O+'=>'O+','O-'=>'O-','Unknown'=>'Unknown'] as $val=>$label): ?><option value="<?= editEscape($val) ?>" <?= $values['blood_type']===$val?'selected':'' ?>><?= editEscape($label) ?></option><?php endforeach; ?></select></div>
                    </div>
                </section>

                <section class="edit-panel">
                    <h2>Contact and Address</h2>
                    <div class="edit-grid">
                        <div class="edit-field"><label for="contact_number">Contact Number</label><input id="contact_number" name="contact_number" type="tel" maxlength="20" value="<?= editEscape($values['contact_number']) ?>"></div>
                        <div class="edit-field"><label for="email">Email Address</label><input id="email" name="email" type="email" maxlength="100" value="<?= editEscape($values['email']) ?>"></div>
                        <div class="edit-field"><label for="occupation">Occupation</label><input id="occupation" name="occupation" maxlength="100" value="<?= editEscape($values['occupation']) ?>"></div>
                        <div class="edit-field"><label for="house_number">House / Block Number</label><input id="house_number" name="house_number" maxlength="30" value="<?= editEscape($values['house_number']) ?>"></div>
                        <div class="edit-field"><label for="street">Street</label><input id="street" name="street" maxlength="100" value="<?= editEscape($values['street']) ?>"></div>
                        <div class="edit-field"><label for="purok">Purok / Sitio *</label><select id="purok" name="purok" required><?php foreach (['Purok 1','Purok 2','Purok 3','Purok 4','Purok 5','Purok 6'] as $val): ?><option value="<?= $val ?>" <?= $values['purok']===$val?'selected':'' ?>><?= $val ?></option><?php endforeach; ?></select></div>
                        <div class="edit-field full"><label for="address">Complete Address *</label><textarea id="address" name="address" required maxlength="255"><?= editEscape($values['address']) ?></textarea></div>
                    </div>
                </section>

                <section class="edit-panel">
                    <h2>Household and Official Information</h2>
                    <div class="edit-grid">
                        <?php if ($isCurrentHouseholdHead): ?>
                            <div class="edit-field"><label>Household</label><input type="text" value="<?= editEscape($currentHouseholdLabel) ?>" readonly><small>The household head's assignment is managed from the Household workflow and is locked here to avoid breaking the household relationship.</small></div>
                            <div class="edit-field"><label>Role in Household</label><input type="text" value="Household Head" readonly><small>To change the designated head, use a dedicated household-head reassignment process.</small></div>
                        <?php else: ?>
                            <?php
                                $selectedEditHouseholdId = (string) $values['household_id'];
                                $selectedEditHouseholdLabel = 'Not assigned';
                                foreach ($householdOptions as $displayHousehold) {
                                    if ((string) $displayHousehold['household_id'] === $selectedEditHouseholdId) {
                                        $selectedEditHouseholdLabel = $displayHousehold['household_code'] . ' — ' . $displayHousehold['purok'] . ' — ' . $displayHousehold['address'];
                                        if (($displayHousehold['status'] ?? '') === 'Inactive') {
                                            $selectedEditHouseholdLabel .= ' (Inactive)';
                                        }
                                        break;
                                    }
                                }
                            ?>
                            <div class="edit-field household-search-field" data-household-search>
                                <label for="household-search-edit">Household</label>
                                <div class="household-search-picker">
                                    <div class="household-search-control">
                                        <span class="household-search-icon" aria-hidden="true">⌕</span>
                                        <input type="search" id="household-search-edit" class="household-search-input" value="<?= editEscape($selectedEditHouseholdLabel) ?>" placeholder="Search by household code, address, or Purok..." autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="household-options-edit" data-household-input>
                                        <span class="household-search-chevron" aria-hidden="true">▾</span>
                                    </div>
                                    <input type="hidden" id="household_id" name="household_id" value="<?= editEscape($selectedEditHouseholdId) ?>" data-household-value>
                                    <div class="household-search-results" id="household-options-edit" role="listbox" hidden data-household-results>
                                        <button type="button" class="household-search-option" role="option" aria-selected="<?= $selectedEditHouseholdId === '' ? 'true' : 'false' ?>" data-household-option data-household-id="" data-label="Not assigned" data-search="not assigned none">
                                            <strong>Not assigned</strong><span>No household selected</span>
                                        </button>
                                        <?php foreach ($householdOptions as $householdOption): ?>
                                            <?php
                                                $householdOptionId = (string) $householdOption['household_id'];
                                                $householdOptionCode = (string) $householdOption['household_code'];
                                                $householdOptionPurok = (string) $householdOption['purok'];
                                                $householdOptionAddress = (string) $householdOption['address'];
                                                $householdOptionInactive = (($householdOption['status'] ?? '') === 'Inactive');
                                                $householdOptionLabel = $householdOptionCode . ' — ' . $householdOptionPurok . ' — ' . $householdOptionAddress . ($householdOptionInactive ? ' (Inactive)' : '');
                                                $householdOptionSearch = $householdOptionCode . ' ' . $householdOptionPurok . ' ' . $householdOptionAddress . ($householdOptionInactive ? ' Inactive' : ' Active');
                                            ?>
                                            <button type="button" class="household-search-option" role="option" aria-selected="<?= $selectedEditHouseholdId === $householdOptionId ? 'true' : 'false' ?>" data-household-option data-household-id="<?= editEscape($householdOptionId) ?>" data-label="<?= editEscape($householdOptionLabel) ?>" data-search="<?= editEscape($householdOptionSearch) ?>">
                                                <strong><?= editEscape($householdOptionCode) ?><?= $householdOptionInactive ? ' · Inactive' : '' ?></strong>
                                                <span><?= editEscape($householdOptionPurok . ' · ' . $householdOptionAddress) ?></span>
                                            </button>
                                        <?php endforeach; ?>
                                        <p class="household-search-empty" data-household-empty hidden>No matching households found.</p>
                                    </div>
                                </div>
                                <small>Search by household code, address, or Purok, then select a result. The current inactive household is available so its existing assignment can be retained.</small>
                                <p class="household-search-message" data-household-message role="alert" hidden>Please select a household from the results or choose Not assigned.</p>
                            </div>
                            <div class="edit-field"><label for="household_role">Relationship to Household Head</label><select id="household_role" name="household_role"><?php foreach ([''=>'Not specified','Spouse'=>'Spouse','Child'=>'Child','Parent'=>'Parent','Sibling'=>'Sibling','Relative'=>'Relative','Other'=>'Other'] as $val=>$label): ?><option value="<?= editEscape($val) ?>" <?= $values['household_role']===$val?'selected':'' ?>><?= editEscape($label) ?></option><?php endforeach; ?></select><small>Select how this resident is related to the household head.</small></div>
                        <?php endif; ?>
                        <div class="edit-field"><label for="national_id_number">National ID Number</label><input id="national_id_number" name="national_id_number" maxlength="50" value="<?= editEscape($values['national_id_number']) ?>"></div>
                        <div class="edit-field"><label for="resident_status">Resident Status *</label><select id="resident_status" name="resident_status" required><?php foreach (['Active','Inactive'] as $val): ?><option value="<?= $val ?>" <?= $values['resident_status']===$val?'selected':'' ?>><?= $val ?></option><?php endforeach; ?></select></div>
                        <div class="edit-field"><label for="registration_date">Registration Date *</label><input type="date" id="registration_date" name="registration_date" required value="<?= editEscape($values['registration_date']) ?>"></div>
                        <div class="edit-field"><label for="profile_picture">Profile Picture (JPG or PNG, max 5 MB)</label><input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png"><?php if ($currentPictureUrl !== ''): ?><div class="edit-picture"><img src="<?= editEscape($currentPictureUrl) ?>" alt="Current resident picture"><span>Current picture</span></div><?php else: ?><small>No profile picture currently stored.</small><?php endif; ?></div>
                    </div>
                </section>

                <div class="edit-actions">
                    <a class="edit-cancel" href="resident_profile.php?resident_id=<?= $residentId ?>">Cancel</a>
                    <button type="submit" class="edit-save">Save Changes</button>
                </div>
            </form>
        </section>
    </main>
</div>
<script src="../js/add-resident.js"></script>
<script src="../js/household-search.js"></script>
<script src="../js/form-drafts.js"></script>
</body>
</html>
