<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// ADD RESIDENT / REGISTRATION PAGE
// Saves resident records to the MySQL residents table.
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$errors = [];
$old = [];
$successMessage = (string) ($_SESSION['resident_success_message'] ?? '');
unset($_SESSION['resident_success_message']);

$fieldNames = [
    'first_name', 'middle_name', 'last_name', 'suffix', 'birth_date',
    'sex', 'civil_status', 'blood_type', 'contact_number', 'email',
    'house_number', 'street', 'purok', 'occupation', 'address',
    'household_id', 'household_role', 'national_id', 'resident_status',
    'registration_date'
];

function residentRegistrationDateIsValid(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($dateErrors === false || (
            $dateErrors['warning_count'] === 0
            && $dateErrors['error_count'] === 0
        ))
        && $date->format('Y-m-d') === $value;
}


// Active households are selected by their internal numeric key, not typed code.
$householdOptions = [];
try {
    $householdResult = $conn->query(
        "SELECT household_id, household_code, address, purok FROM households WHERE status = 'Active' ORDER BY household_code ASC"
    );
    while ($householdRow = $householdResult->fetch_assoc()) {
        $householdOptions[] = $householdRow;
    }
    $householdResult->free();
} catch (Throwable $e) {
    error_log('Unable to load household choices for resident registration: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($fieldNames as $fieldName) {
        $value = $_POST[$fieldName] ?? '';
        $old[$fieldName] = is_string($value) ? trim($value) : '';
    }

    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    $submittedToken = $_POST['csrf_token'] ?? '';
    $csrfValid = is_string($submittedToken)
        && $sessionToken !== ''
        && hash_equals($sessionToken, $submittedToken);

    if (!$csrfValid) {
        $errors[] = 'The security check failed. Please refresh the page and try again.';
    } else {
        // Required fields.
        $requiredFields = [
            'first_name' => 'Name',
            'last_name' => 'Last name',
            'birth_date' => 'Date of birth',
            'sex' => 'Sex',
            'civil_status' => 'Civil status',
            'purok' => 'Purok / Sitio',
            'address' => 'Full address',
            'resident_status' => 'Resident status',
            'registration_date' => 'Registration date'
        ];

        foreach ($requiredFields as $field => $label) {
            if ($old[$field] === '') {
                $errors[] = $label . ' is required.';
            }
        }

        // Keep values within the database column limits.
        $maxLengths = [
            'first_name' => 60,
            'middle_name' => 60,
            'last_name' => 60,
            'suffix' => 10,
            'contact_number' => 20,
            'email' => 100,
            'house_number' => 30,
            'street' => 100,
            'purok' => 50,
            'address' => 255,
            'occupation' => 100,
            'household_id' => 20,
            'household_role' => 30,
            'national_id' => 50
        ];

        foreach ($maxLengths as $field => $maxLength) {
            if (strlen($old[$field]) > $maxLength) {
                $errors[] = ucfirst(str_replace('_', ' ', $field))
                    . ' must be ' . $maxLength . ' characters or fewer.';
            }
        }

        if ($old['birth_date'] !== '' && !residentRegistrationDateIsValid($old['birth_date'])) {
            $errors[] = 'Please enter a valid date of birth.';
        } elseif ($old['birth_date'] !== '' && $old['birth_date'] > date('Y-m-d')) {
            $errors[] = 'Date of birth cannot be in the future.';
        }

        if ($old['registration_date'] !== '' && !residentRegistrationDateIsValid($old['registration_date'])) {
            $errors[] = 'Please enter a valid registration date.';
        }

        if (!in_array($old['sex'], ['Male', 'Female'], true)) {
            $errors[] = 'Please select a valid sex.';
        }

        if (!in_array($old['civil_status'], ['Single', 'Married', 'Widowed', 'Separated'], true)) {
            $errors[] = 'Please select a valid civil status.';
        }

        if ($old['blood_type'] !== '' && !in_array(
            $old['blood_type'],
            ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'],
            true
        )) {
            $errors[] = 'Please select a valid blood type.';
        }

        if ($old['suffix'] !== '' && !in_array($old['suffix'], ['Jr.', 'Sr.', 'II', 'III', 'IV'], true)) {
            $errors[] = 'Please select a valid suffix.';
        }

        if (!in_array($old['purok'], ['Purok 1', 'Purok 2', 'Purok 3', 'Purok 4', 'Purok 5', 'Purok 6'], true)) {
            $errors[] = 'Please select a valid Purok / Sitio.';
        }

        // Household Head is assigned only through the Add Household workflow.
        // Resident forms can select a relationship for additional household members.
        if ($old['household_role'] !== '' && !in_array(
            $old['household_role'],
            ['Spouse', 'Child', 'Parent', 'Sibling', 'Relative', 'Other'],
            true
        )) {
            $errors[] = 'Please select a valid household relationship. Household Head can only be assigned from Add Household.';
        }

        if (!in_array($old['resident_status'], ['Active', 'Inactive'], true)) {
            $errors[] = 'Please select a valid resident status.';
        }

        if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }

        // Validate the optional profile picture before moving it to uploads/.
        $upload = $_FILES['profile_picture'] ?? null;
        $uploadExtension = null;
        $uploadTemporaryPath = null;
        $picturePath = null;
        $uploadedAbsolutePath = null;

        if (is_array($upload)) {
            $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);

            if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                if ($uploadError !== UPLOAD_ERR_OK) {
                    $errors[] = 'The profile picture could not be uploaded. Please choose the picture again.';
                } elseif ((int) ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
                    $errors[] = 'The profile picture must be 5 MB or smaller.';
                } elseif (!is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
                    $errors[] = 'The uploaded profile picture is invalid. Please choose it again.';
                } else {
                    $allowedMimeTypes = [
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png'
                    ];
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $detectedMime = $finfo->file((string) $upload['tmp_name']);
                    $imageDetails = @getimagesize((string) $upload['tmp_name']);

                    if (
                        !is_string($detectedMime)
                        || !isset($allowedMimeTypes[$detectedMime])
                        || $imageDetails === false
                        || ($imageDetails['mime'] ?? '') !== $detectedMime
                    ) {
                        $errors[] = 'Profile pictures must be valid JPG or PNG images.';
                    } else {
                        $uploadExtension = $allowedMimeTypes[$detectedMime];
                        $uploadTemporaryPath = (string) $upload['tmp_name'];
                    }
                }
            }
        }

        // The dropdown submits the selected numeric household_id.
        $householdId = null;
        if (!$errors && $old['household_id'] !== '') {
            if (!ctype_digit($old['household_id']) || (int) $old['household_id'] < 1) {
                $errors[] = 'Select a valid household or choose Not assigned.';
            } else {
                $selectedHouseholdId = (int) $old['household_id'];
                try {
                    $householdStmt = $conn->prepare(
                        "SELECT household_id FROM households WHERE household_id = ? AND status = 'Active' LIMIT 1"
                    );
                    $householdStmt->bind_param('i', $selectedHouseholdId);
                    $householdStmt->execute();
                    $householdStmt->bind_result($foundHouseholdId);
                    $householdFound = $householdStmt->fetch();
                    $householdStmt->close();

                    if ($householdFound) {
                        $householdId = (int) $foundHouseholdId;
                    } else {
                        $errors[] = 'The selected household is no longer available. Refresh the page and select an active household.';
                    }
                } catch (mysqli_sql_exception $e) {
                    error_log('Resident household lookup failed: ' . $e->getMessage());
                    $errors[] = 'Unable to verify the selected household right now. Please try again.';
                }
            }
        }

        // A household relationship only makes sense when a household is selected.
        // Household Head is deliberately excluded here; Add Household sets it atomically.
        if (!$errors && $householdId === null && $old['household_role'] !== '') {
            $errors[] = 'Select a household before choosing a household relationship, or leave the relationship as Not specified.';
        }

        // Only move the file and save the resident after all form checks pass.
        if (!$errors && $uploadExtension !== null && $uploadTemporaryPath !== null) {
            $uploadDirectory = __DIR__ . '/../uploads/residents';

            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0775, true) && !is_dir($uploadDirectory)) {
                $errors[] = 'The picture upload folder could not be created. Check your project folder permissions.';
            } else {
                $pictureFileName = 'resident_' . bin2hex(random_bytes(16)) . '.' . $uploadExtension;
                $uploadedAbsolutePath = $uploadDirectory . DIRECTORY_SEPARATOR . $pictureFileName;

                if (!move_uploaded_file($uploadTemporaryPath, $uploadedAbsolutePath)) {
                    $uploadedAbsolutePath = null;
                    $errors[] = 'The profile picture could not be saved. Please try again.';
                } else {
                    $picturePath = 'uploads/residents/' . $pictureFileName;
                }
            }
        }

        if (!$errors) {
            $residentCode = 'RES-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $firstName = $old['first_name'];
            $middleName = $old['middle_name'] !== '' ? $old['middle_name'] : null;
            $lastName = $old['last_name'];
            $suffixValue = $old['suffix'] !== '' ? $old['suffix'] : null;
            $birthDate = $old['birth_date'];
            $sex = $old['sex'];
            $civilStatus = $old['civil_status'];
            $bloodType = $old['blood_type'] !== '' ? $old['blood_type'] : null;
            $contactNumber = $old['contact_number'] !== '' ? $old['contact_number'] : null;
            $email = $old['email'] !== '' ? $old['email'] : null;
            $houseNumber = $old['house_number'] !== '' ? $old['house_number'] : null;
            $street = $old['street'] !== '' ? $old['street'] : null;
            $purok = $old['purok'];
            $address = $old['address'];
            $occupation = $old['occupation'] !== '' ? $old['occupation'] : null;
            $householdRole = $old['household_role'] !== '' ? $old['household_role'] : null;
            $nationalIdNumber = $old['national_id'] !== '' ? $old['national_id'] : null;
            $residentStatus = $old['resident_status'];
            $registrationDate = $old['registration_date'];

            try {
                $stmt = $conn->prepare(
                    'INSERT INTO residents (
                        resident_code, household_id, first_name, middle_name,
                        last_name, suffix, birth_date, sex, civil_status,
                        blood_type, contact_number, email, house_number, street,
                        purok, address, occupation, household_role,
                        national_id_number, resident_status, registration_date,
                        profile_picture_path
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );

                $stmt->bind_param(
                    'sissssssssssssssssssss',
                    $residentCode,
                    $householdId,
                    $firstName,
                    $middleName,
                    $lastName,
                    $suffixValue,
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
                    $nationalIdNumber,
                    $residentStatus,
                    $registrationDate,
                    $picturePath
                );

                $stmt->execute();
                $stmt->close();

                try {
                    $clearDraft = $conn->prepare("DELETE FROM form_drafts WHERE user_id = ? AND form_type = 'add_resident' AND record_key = 'new'");
                    $clearUserId = (int) $_SESSION['user_id'];
                    $clearDraft->bind_param('i', $clearUserId);
                    $clearDraft->execute();
                    $clearDraft->close();
                } catch (Throwable $draftError) {
                    error_log('Unable to clear completed Add Resident draft: ' . $draftError->getMessage());
                }

                $_SESSION['resident_success_message'] =
                    'Resident registered successfully. Resident code: ' . $residentCode . '.';
                header('Location: add_resident.php?registered=1');
                exit;
            } catch (mysqli_sql_exception $e) {
                if ($uploadedAbsolutePath !== null && is_file($uploadedAbsolutePath)) {
                    unlink($uploadedAbsolutePath);
                }
                error_log('Resident registration failed: ' . $e->getMessage());
                $errors[] = 'The resident could not be saved. Please check the details and try again.';
            }
        }

        // If moving a picture succeeded but another server-side error occurred,
        // remove the file to avoid leaving an unused upload behind.
        if ($errors && $uploadedAbsolutePath !== null && is_file($uploadedAbsolutePath)) {
            unlink($uploadedAbsolutePath);
        }
    }
}

// Restore this user's unfinished Add Resident draft on a normal page visit.
$draftRestored = false;
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $draftStmt = $conn->prepare("SELECT draft_data FROM form_drafts WHERE user_id = ? AND form_type = 'add_resident' AND record_key = 'new' LIMIT 1");
        $draftUserId = (int) $_SESSION['user_id'];
        $draftStmt->bind_param('i', $draftUserId);
        $draftStmt->execute();
        $draftRow = $draftStmt->get_result()->fetch_assoc();
        $draftStmt->close();
        if ($draftRow) {
            $draftData = json_decode((string) $draftRow['draft_data'], true);
            if (is_array($draftData)) {
                foreach ($fieldNames as $draftField) {
                    if (isset($draftData[$draftField]) && is_scalar($draftData[$draftField])) {
                        $old[$draftField] = (string) $draftData[$draftField];
                    }
                }
                $draftRestored = true;
            }
        }
    } catch (Throwable $e) {
        error_log('Unable to restore Add Resident draft: ' . $e->getMessage());
    }
}

// Preserve the selected household label if validation fails and the form is redisplayed.
$selectedHouseholdIdForDisplay = (string) ($old['household_id'] ?? '');
$selectedHouseholdLabelForDisplay = 'Not assigned';
foreach ($householdOptions as $displayHousehold) {
    if ((string) $displayHousehold['household_id'] === $selectedHouseholdIdForDisplay) {
        $selectedHouseholdLabelForDisplay = $displayHousehold['household_code']
            . ' — ' . $displayHousehold['purok']
            . ' — ' . $displayHousehold['address'];
        break;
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
        Add Resident | Barangay Management System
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
        href="../css/add-resident.css"
    >
    <link rel="stylesheet" href="../css/profile-menu.css">
    <link rel="stylesheet" href="../css/household-search.css">
    <link rel="stylesheet" href="../css/form-drafts.css">

    <script src="../js/profile-menu.js" defer></script>
</head>


<body>


<div class="dashboard-wrapper">


    <!-- ======================================================
         SIDEBAR
         ====================================================== -->

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>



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

            <?php if ($successMessage !== ''): ?>
                <div role="status" style="margin: 0 0 22px; padding: 14px 16px; border: 1px solid #86efac; border-radius: 10px; background: #f0fdf4; color: #166534;">
                    <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div role="alert" style="margin: 0 0 22px; padding: 14px 16px; border: 1px solid #fca5a5; border-radius: 10px; background: #fef2f2; color: #991b1b;">
                    <strong>Please correct the following:</strong>
                    <ul style="margin: 8px 0 0; padding-left: 22px;">
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>


            <!-- Page Heading -->

            <div class="page-heading">


                <div>

                    <a
                        href="residents.php"
                        class="back-link"
                    >
                        ← Back to Residents
                    </a>


                    <h1>
                        Register New Resident
                    </h1>

                    <p>
                        Enter the resident's information below.
                    </p>

                </div>


            </div>



            <!-- ==================================================
                 FORM
                 ================================================== -->

            <?php if ($draftRestored): ?>
                <div class="draft-notice" role="status"><span>Your unfinished resident form was restored.</span><button type="button" data-discard-draft>Discard draft</button></div>
            <?php endif; ?>
            <div class="draft-save-status" data-draft-status aria-live="polite"></div>
            <form
                id="residentForm"
                data-draft-form data-draft-type="add_resident" data-draft-key="new"
                class="resident-form"
                action=""
                method="POST"
                enctype="multipart/form-data"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars((string) ($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                >


                <!-- ==================================================
                     PERSONAL INFORMATION
                     ================================================== -->

                <section class="form-panel">


                    <div class="form-panel-header">

                        <div class="section-number">
                            1
                        </div>

                        <div>

                            <h2>
                                Personal Information
                            </h2>

                            <p>
                                Basic information about the resident.
                            </p>

                        </div>

                    </div>


                    <div class="form-panel-body">


                        <!-- Name (given name(s)) -->

                        <div class="form-group">

                            <label for="first_name">
                                Name
                                <span>*</span>
                            </label>

                            <input
                                type="text"
                                id="first_name"
                                name="first_name"
                                value="<?= htmlspecialchars($old['first_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter given name(s)"
                                required
                            >

                        </div>


                        <!-- Middle Name -->

                        <div class="form-group">

                            <label for="middle_name">
                                Middle Name
                            </label>

                            <input
                                type="text"
                                id="middle_name"
                                name="middle_name"
                                value="<?= htmlspecialchars($old['middle_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter middle name"
                            >

                        </div>


                        <!-- Last Name -->

                        <div class="form-group">

                            <label for="last_name">
                                Last Name
                                <span>*</span>
                            </label>

                            <input
                                type="text"
                                id="last_name"
                                name="last_name"
                                value="<?= htmlspecialchars($old['last_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter last name"
                                required
                            >

                        </div>


                        <!-- Suffix -->

                        <div class="form-group">

                            <label for="suffix">
                                Suffix
                            </label>

                            <select
                                id="suffix"
                                name="suffix"
                            >

                                <option value="">
                                    None
                                </option>

                                <option value="Jr." <?= (($old['suffix'] ?? '') === 'Jr.') ? 'selected' : '' ?>>
                                    Jr.
                                </option>

                                <option value="Sr." <?= (($old['suffix'] ?? '') === 'Sr.') ? 'selected' : '' ?>>
                                    Sr.
                                </option>

                                <option value="II" <?= (($old['suffix'] ?? '') === 'II') ? 'selected' : '' ?>>
                                    II
                                </option>

                                <option value="III" <?= (($old['suffix'] ?? '') === 'III') ? 'selected' : '' ?>>
                                    III
                                </option>

                                <option value="IV" <?= (($old['suffix'] ?? '') === 'IV') ? 'selected' : '' ?>>
                                    IV
                                </option>

                            </select>

                        </div>


                        <!-- Date of Birth -->

                        <div class="form-group">

                            <label for="birth_date">
                                Date of Birth
                                <span>*</span>
                            </label>

                            <input
                                type="date"
                                id="birth_date"
                                name="birth_date"
                                value="<?= htmlspecialchars($old['birth_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                required
                            >

                        </div>


                        <!-- Age -->

                        <div class="form-group">

                            <label for="age">
                                Age
                            </label>

                            <input
                                type="number"
                                id="age"
                                name="age"
                                placeholder="Auto-calculated"
                                readonly
                            >

                        </div>


                        <!-- Sex -->

                        <div class="form-group">

                            <label for="sex">
                                Sex
                                <span>*</span>
                            </label>

                            <select
                                id="sex"
                                name="sex"
                                required
                            >

                                <option value="">
                                    Select sex
                                </option>

                                <option value="Male" <?= (($old['sex'] ?? '') === 'Male') ? 'selected' : '' ?>>
                                    Male
                                </option>

                                <option value="Female" <?= (($old['sex'] ?? '') === 'Female') ? 'selected' : '' ?>>
                                    Female
                                </option>

                            </select>

                        </div>


                        <!-- Civil Status -->

                        <div class="form-group">

                            <label for="civil_status">
                                Civil Status
                                <span>*</span>
                            </label>

                            <select
                                id="civil_status"
                                name="civil_status"
                                required
                            >

                                <option value="">
                                    Select status
                                </option>

                                <option value="Single" <?= (($old['civil_status'] ?? '') === 'Single') ? 'selected' : '' ?>>
                                    Single
                                </option>

                                <option value="Married" <?= (($old['civil_status'] ?? '') === 'Married') ? 'selected' : '' ?>>
                                    Married
                                </option>

                                <option value="Widowed" <?= (($old['civil_status'] ?? '') === 'Widowed') ? 'selected' : '' ?>>
                                    Widowed
                                </option>

                                <option value="Separated" <?= (($old['civil_status'] ?? '') === 'Separated') ? 'selected' : '' ?>>
                                    Separated
                                </option>

                            </select>

                        </div>


                        <!-- Blood Type -->

                        <div class="form-group">

                            <label for="blood_type">
                                Blood Type
                            </label>

                            <select
                                id="blood_type"
                                name="blood_type"
                            >

                                <option value="">
                                    Select blood type
                                </option>

                                <option value="A+" <?= (($old['blood_type'] ?? '') === 'A+') ? 'selected' : '' ?>>
                                    A+
                                </option>

                                <option value="A-" <?= (($old['blood_type'] ?? '') === 'A-') ? 'selected' : '' ?>>
                                    A-
                                </option>

                                <option value="B+" <?= (($old['blood_type'] ?? '') === 'B+') ? 'selected' : '' ?>>
                                    B+
                                </option>

                                <option value="B-" <?= (($old['blood_type'] ?? '') === 'B-') ? 'selected' : '' ?>>
                                    B-
                                </option>

                                <option value="AB+" <?= (($old['blood_type'] ?? '') === 'AB+') ? 'selected' : '' ?>>
                                    AB+
                                </option>

                                <option value="AB-" <?= (($old['blood_type'] ?? '') === 'AB-') ? 'selected' : '' ?>>
                                    AB-
                                </option>

                                <option value="O+" <?= (($old['blood_type'] ?? '') === 'O+') ? 'selected' : '' ?>>
                                    O+
                                </option>

                                <option value="O-" <?= (($old['blood_type'] ?? '') === 'O-') ? 'selected' : '' ?>>
                                    O-
                                </option>

                                <option value="Unknown" <?= (($old['blood_type'] ?? '') === 'Unknown') ? 'selected' : '' ?>>
                                    Unknown
                                </option>

                            </select>

                        </div>


                    </div>

                </section>



                <!-- ==================================================
                     CONTACT AND ADDRESS
                     ================================================== -->

                <section class="form-panel">


                    <div class="form-panel-header">

                        <div class="section-number">
                            2
                        </div>

                        <div>

                            <h2>
                                Contact &amp; Address
                            </h2>

                            <p>
                                Contact information and current residence.
                            </p>

                        </div>

                    </div>


                    <div class="form-panel-body">


                        <!-- Contact Number -->

                        <div class="form-group">

                            <label for="contact_number">
                                Contact Number
                            </label>

                            <input
                                type="tel"
                                id="contact_number"
                                name="contact_number"
                                value="<?= htmlspecialchars($old['contact_number'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="09XXXXXXXXX"
                            >

                        </div>


                        <!-- Email -->

                        <div class="form-group">

                            <label for="email">
                                Email Address
                            </label>

                            <input
                                type="email"
                                id="email"
                                name="email"
                                value="<?= htmlspecialchars($old['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="example@email.com"
                            >

                        </div>


                        <!-- House Number -->

                        <div class="form-group">

                            <label for="house_number">
                                House / Block Number
                            </label>

                            <input
                                type="text"
                                id="house_number"
                                name="house_number"
                                value="<?= htmlspecialchars($old['house_number'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="House number"
                            >

                        </div>


                        <!-- Street -->

                        <div class="form-group">

                            <label for="street">
                                Street
                            </label>

                            <input
                                type="text"
                                id="street"
                                name="street"
                                value="<?= htmlspecialchars($old['street'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Street name"
                            >

                        </div>


                        <!-- Purok -->

                        <div class="form-group">

                            <label for="purok">
                                Purok / Sitio
                                <span>*</span>
                            </label>

                            <select
                                id="purok"
                                name="purok"
                                required
                            >

                                <option value="">
                                    Select Purok / Sitio
                                </option>

                                <option value="Purok 1" <?= (($old['purok'] ?? '') === 'Purok 1') ? 'selected' : '' ?>>
                                    Purok 1
                                </option>

                                <option value="Purok 2" <?= (($old['purok'] ?? '') === 'Purok 2') ? 'selected' : '' ?>>
                                    Purok 2
                                </option>

                                <option value="Purok 3" <?= (($old['purok'] ?? '') === 'Purok 3') ? 'selected' : '' ?>>
                                    Purok 3
                                </option>

                                <option value="Purok 4" <?= (($old['purok'] ?? '') === 'Purok 4') ? 'selected' : '' ?>>
                                    Purok 4
                                </option>

                                <option value="Purok 5" <?= (($old['purok'] ?? '') === 'Purok 5') ? 'selected' : '' ?>>
                                    Purok 5
                                </option>

                                <option value="Purok 6" <?= (($old['purok'] ?? '') === 'Purok 6') ? 'selected' : '' ?>>
                                    Purok 6
                                </option>

                            </select>

                        </div>


                        <!-- Occupation -->

                        <div class="form-group">

                            <label for="occupation">
                                Occupation
                            </label>

                            <input
                                type="text"
                                id="occupation"
                                name="occupation"
                                value="<?= htmlspecialchars($old['occupation'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter occupation"
                            >

                        </div>


                        <!-- Full Address -->

                        <div class="form-group full-width">

                            <label for="address">
                                Full Address
                                <span>*</span>
                            </label>

                            <textarea
                                id="address"
                                name="address"
                                rows="3"
                                placeholder="Enter complete address"
                                required
                            ></textarea>

                        </div>


                    </div>

                </section>



                <!-- ==================================================
                     HOUSEHOLD INFORMATION
                     ================================================== -->

                <section class="form-panel">


                    <div class="form-panel-header">

                        <div class="section-number">
                            3
                        </div>

                        <div>

                            <h2>
                                Household Information
                            </h2>

                            <p>
                                Information used to group the resident with a household.
                            </p>

                        </div>

                    </div>


                    <div class="form-panel-body">
                        <!-- Searchable Household Selection -->

                        <div class="form-group household-search-field" data-household-search>
                            <label for="household-search-add">Household</label>

                            <div class="household-search-picker">
                                <div class="household-search-control">
                                    <span class="household-search-icon" aria-hidden="true">⌕</span>
                                    <input
                                        type="search"
                                        id="household-search-add"
                                        class="household-search-input"
                                        value="<?= htmlspecialchars($selectedHouseholdLabelForDisplay, ENT_QUOTES, 'UTF-8') ?>"
                                        placeholder="Search by household code, address, or Purok..."
                                        autocomplete="off"
                                        role="combobox"
                                        aria-autocomplete="list"
                                        aria-expanded="false"
                                        aria-controls="household-options-add"
                                        data-household-input
                                    >
                                    <span class="household-search-chevron" aria-hidden="true">▾</span>
                                </div>

                                <input
                                    type="hidden"
                                    id="household_id"
                                    name="household_id"
                                    value="<?= htmlspecialchars($selectedHouseholdIdForDisplay, ENT_QUOTES, 'UTF-8') ?>"
                                    data-household-value
                                >

                                <div class="household-search-results" id="household-options-add" role="listbox" hidden data-household-results>
                                    <button type="button" class="household-search-option" role="option" aria-selected="<?= $selectedHouseholdIdForDisplay === '' ? 'true' : 'false' ?>" data-household-option data-household-id="" data-label="Not assigned" data-search="not assigned none">
                                        <strong>Not assigned</strong>
                                        <span>No household selected</span>
                                    </button>
                                    <?php foreach ($householdOptions as $householdOption): ?>
                                        <?php
                                            $householdOptionId = (string) $householdOption['household_id'];
                                            $householdOptionCode = (string) $householdOption['household_code'];
                                            $householdOptionPurok = (string) $householdOption['purok'];
                                            $householdOptionAddress = (string) $householdOption['address'];
                                            $householdOptionLabel = $householdOptionCode . ' — ' . $householdOptionPurok . ' — ' . $householdOptionAddress;
                                            $householdOptionSearch = $householdOptionCode . ' ' . $householdOptionPurok . ' ' . $householdOptionAddress;
                                        ?>
                                        <button
                                            type="button"
                                            class="household-search-option"
                                            role="option"
                                            aria-selected="<?= $selectedHouseholdIdForDisplay === $householdOptionId ? 'true' : 'false' ?>"
                                            data-household-option
                                            data-household-id="<?= htmlspecialchars($householdOptionId, ENT_QUOTES, 'UTF-8') ?>"
                                            data-label="<?= htmlspecialchars($householdOptionLabel, ENT_QUOTES, 'UTF-8') ?>"
                                            data-search="<?= htmlspecialchars($householdOptionSearch, ENT_QUOTES, 'UTF-8') ?>"
                                        >
                                            <strong><?= htmlspecialchars($householdOptionCode, ENT_QUOTES, 'UTF-8') ?></strong>
                                            <span><?= htmlspecialchars($householdOptionPurok . ' · ' . $householdOptionAddress, ENT_QUOTES, 'UTF-8') ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                    <p class="household-search-empty" data-household-empty hidden>No matching active households found.</p>
                                </div>
                            </div>
                            <small>Type to search by household code, address, or Purok, then select a result. Choose Not assigned if the resident does not belong to a household.</small>
                            <?php if (!$householdOptions): ?>
                                <small>No active households are available yet. <a href="households.php">Open Households</a> to create one first.</small>
                            <?php endif; ?>
                            <p class="household-search-message" data-household-message role="alert" hidden>Please select a household from the results or choose Not assigned.</p>
                        </div>


                        <!-- Household Role -->

                        <div class="form-group">

                            <label for="household_role">
                                Relationship to Household Head
                            </label>

                            <select
                                id="household_role"
                                name="household_role"
                            >

                                <option value="">
                                    Not specified
                                </option>

                                <option value="Spouse" <?= (($old['household_role'] ?? '') === 'Spouse') ? 'selected' : '' ?>>
                                    Spouse
                                </option>

                                <option value="Child" <?= (($old['household_role'] ?? '') === 'Child') ? 'selected' : '' ?>>
                                    Child
                                </option>

                                <option value="Parent" <?= (($old['household_role'] ?? '') === 'Parent') ? 'selected' : '' ?>>
                                    Parent
                                </option>

                                <option value="Sibling" <?= (($old['household_role'] ?? '') === 'Sibling') ? 'selected' : '' ?>>
                                    Sibling
                                </option>

                                <option value="Relative" <?= (($old['household_role'] ?? '') === 'Relative') ? 'selected' : '' ?>>
                                    Relative
                                </option>

                                <option value="Other" <?= (($old['household_role'] ?? '') === 'Other') ? 'selected' : '' ?>>
                                    Other
                                </option>

                            </select>
                            <small>Select how this resident is related to the household head. The household head is assigned when a household is created from the Households page.</small>

                        </div>


                    </div>

                </section>



                <!-- ==================================================
                     OFFICIAL INFORMATION
                     ================================================== -->

                <section class="form-panel">


                    <div class="form-panel-header">

                        <div class="section-number">
                            4
                        </div>

                        <div>

                            <h2>
                                Official Information
                            </h2>

                            <p>
                                Identification and barangay registration details.
                            </p>

                        </div>

                    </div>


                    <div class="form-panel-body">


                        <!-- National ID -->

                        <div class="form-group">

                            <label for="national_id">
                                National ID Number
                            </label>

                            <input
                                type="text"
                                id="national_id"
                                name="national_id"
                                value="<?= htmlspecialchars($old['national_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter National ID number"
                            >

                        </div>


                        <!-- Resident Status -->

                        <div class="form-group">

                            <label for="resident_status">
                                Resident Status
                                <span>*</span>
                            </label>

                            <select
                                id="resident_status"
                                name="resident_status"
                                required
                            >

                                <option value="Active" <?= (($old['resident_status'] ?? '') === 'Active') ? 'selected' : '' ?>>
                                    Active
                                </option>

                                <option value="Inactive" <?= (($old['resident_status'] ?? '') === 'Inactive') ? 'selected' : '' ?>>
                                    Inactive
                                </option>

                            </select>

                        </div>


                        <!-- Registration Date -->

                        <div class="form-group">

                            <label for="registration_date">
                                Registration Date
                                <span>*</span>
                            </label>

                            <input
                                type="date"
                                id="registration_date"
                                name="registration_date"
                                value="<?= htmlspecialchars($old['registration_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                required
                            >

                        </div>


                    </div>

                </section>



                <!-- ==================================================
                     PROFILE PICTURE
                     ================================================== -->

                <section class="form-panel">


                    <div class="form-panel-header">

                        <div class="section-number">
                            5
                        </div>

                        <div>

                            <h2>
                                Profile Picture
                            </h2>

                            <p>
                                Upload a picture for the resident's profile.
                            </p>

                        </div>

                    </div>


                    <div class="form-panel-body picture-section">


                        <div class="picture-preview">

                            <img
                                id="profilePreview"
                                src=""
                                alt="Profile preview"
                            >

                            <div
                                class="picture-placeholder"
                                id="picturePlaceholder"
                            >
                                👤
                            </div>

                        </div>


                        <div class="picture-upload">

                            <label
                                for="profile_picture"
                                class="upload-button"
                            >
                                Choose Picture
                            </label>

                            <input
                                type="file"
                                id="profile_picture"
                                name="profile_picture"
                                accept="image/png, image/jpeg, image/jpg"
                            >

                            <p>
                                Accepted formats: JPG, JPEG, PNG
                            </p>

                        </div>


                    </div>

                </section>



                <!-- ==================================================
                     FORM ACTIONS
                     ================================================== -->

                <div class="form-actions">


                    <a
                        href="residents.php"
                        class="cancel-button"
                    >
                        Cancel
                    </a>


                    <button
                        type="reset"
                        class="reset-button"
                    >
                        Clear Form
                    </button>


                    <button
                        type="submit"
                        class="save-button"
                    >
                        <span>
                            ✓
                        </span>

                        Register Resident
                    </button>


                </div>


            </form>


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


<script
    src="../js/add-resident.js"
></script>
<script src="../js/household-search.js"></script>
<script src="../js/form-drafts.js"></script>

</body>

</html>