<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// RESIDENT MANAGEMENT PAGE - DATABASE CONNECTED
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$actionError = '';
$actionSuccess = '';

if (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
    $actionSuccess = 'Resident record deleted successfully.';
}

// Permanent deletion is restricted to administrators and protected by CSRF validation.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'delete_resident')) {
    if (($_SESSION['role'] ?? '') !== 'Administrator') {
        http_response_code(403);
        $actionError = 'You are not authorized to delete resident records.';
    } else {
        $submittedToken = $_POST['csrf_token'] ?? '';
        $residentIdRaw = $_POST['resident_id'] ?? '';

        if (
            !is_string($submittedToken) ||
            empty($_SESSION['csrf_token']) ||
            !hash_equals((string) $_SESSION['csrf_token'], $submittedToken)
        ) {
            $actionError = 'Security check failed. Refresh the page and try again.';
        } elseif (!is_string($residentIdRaw) || !ctype_digit($residentIdRaw) || (int) $residentIdRaw < 1) {
            $actionError = 'The selected resident ID is invalid.';
        } else {
            $deleteResidentId = (int) $residentIdRaw;
            $pictureToRemove = '';

            try {
                $pictureStmt = $conn->prepare(
                    'SELECT profile_picture_path FROM residents WHERE resident_id = ? LIMIT 1'
                );
                $pictureStmt->bind_param('i', $deleteResidentId);
                $pictureStmt->execute();
                $pictureRow = $pictureStmt->get_result()->fetch_assoc();
                $pictureStmt->close();

                if (!$pictureRow) {
                    $actionError = 'This resident record could not be found. It may already have been removed.';
                } else {
                    $storedPicturePath = (string) ($pictureRow['profile_picture_path'] ?? '');
                    if (strpos($storedPicturePath, 'uploads/residents/') === 0) {
                        $pictureFileName = basename($storedPicturePath);
                        if (preg_match('/^resident_[a-f0-9]+\.(jpg|png)$/i', $pictureFileName)) {
                            $pictureToRemove = dirname(__DIR__) . '/uploads/residents/' . $pictureFileName;
                        }
                    }

                    $deleteStmt = $conn->prepare('DELETE FROM residents WHERE resident_id = ?');
                    $deleteStmt->bind_param('i', $deleteResidentId);
                    $deleteStmt->execute();
                    $rowsDeleted = $deleteStmt->affected_rows;
                    $deleteStmt->close();

                    if ($rowsDeleted === 1) {
                        if ($pictureToRemove !== '' && is_file($pictureToRemove)) {
                            @unlink($pictureToRemove);
                        }
                        header('Location: residents.php?deleted=1');
                        exit;
                    }

                    $actionError = 'The resident record was not deleted. Please refresh the page and try again.';
                }
            } catch (mysqli_sql_exception $e) {
                error_log('Resident deletion failed: ' . $e->getMessage());
                if ((int) $e->getCode() === 1451) {
                    $actionError = 'This resident is linked to certificate or document records and cannot be permanently deleted. For record keeping, edit the resident and change the status to Inactive instead.';
                } else {
                    $actionError = 'The resident could not be deleted. Please try again or set the resident status to Inactive.';
                }
            } catch (Throwable $e) {
                error_log('Resident deletion failed: ' . $e->getMessage());
                $actionError = 'The resident could not be deleted. Please try again later.';
            }
        }
    }
}

$residents = [];
$dbError = false;

try {
    $sql = "SELECT
                resident_id,
                resident_code,
                first_name,
                middle_name,
                last_name,
                suffix,
                birth_date,
                sex,
                civil_status,
                contact_number,
                purok,
                resident_status
            FROM residents
            ORDER BY last_name ASC, first_name ASC";

    $result = $conn->query($sql);
    $today = new DateTimeImmutable('today');

    while ($row = $result->fetch_assoc()) {
        $birthDate = new DateTimeImmutable($row['birth_date']);
        $row['age'] = $birthDate > $today ? 0 : $birthDate->diff($today)->y;

        $nameParts = [
            $row['first_name'],
            $row['middle_name'],
            $row['last_name'],
            $row['suffix']
        ];
        $nameParts = array_values(array_filter(
            $nameParts,
            static fn($part) => $part !== null && trim((string) $part) !== ''
        ));

        $row['name'] = implode(' ', $nameParts);
        $row['id'] = $row['resident_code'];
        $row['contact'] = $row['contact_number'] ?? '';
        $row['purok'] = $row['purok'] ?? '';
        $row['status'] = $row['resident_status'];
        $residents[] = $row;
    }

    $result->free();
} catch (Throwable $e) {
    error_log('Unable to load residents: ' . $e->getMessage());
    $dbError = true;
}

$totalResidents = count($residents);
$seniorCount = 0;
$singleCount = 0;
$activeCount = 0;

foreach ($residents as $resident) {
    if ((int) $resident['age'] >= 60) {
        $seniorCount++;
    }
    if ($resident['civil_status'] === 'Single') {
        $singleCount++;
    }
    if ($resident['status'] === 'Active') {
        $activeCount++;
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
        Residents | Barangay Management System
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


    <!-- Residents CSS -->

    <link
        rel="stylesheet"
        href="../css/residents.css"
    >
    <link rel="stylesheet" href="../css/profile-menu.css">

    <script src="../js/profile-menu.js" defer></script>
    <style>
        .status-inactive {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border-radius: 999px;
            background: #fee2e2;
            color: #991b1b;
            font-weight: 600;
        }
        .status-inactive .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #dc2626;
            display: inline-block;
        }
        .database-message {
            margin: 16px 0;
            padding: 12px 16px;
            border: 1px solid #fca5a5;
            border-radius: 8px;
            background: #fef2f2;
            color: #991b1b;
        }
        .action-success-message {
            margin: 16px 0;
            padding: 12px 16px;
            border: 1px solid #86efac;
            border-radius: 8px;
            background: #f0fdf4;
            color: #166534;
        }
        .resident-delete-form {
            display: inline-block;
            margin: 0;
        }
        .delete-button {
            border: 1px solid #fecaca !important;
            background: #fff1f2 !important;
            color: #b91c1c !important;
            cursor: pointer;
        }
        .delete-button:hover {
            background: #ffe4e6 !important;
        }
        .action-buttons {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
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
             PAGE CONTENT
             ================================================== -->

        <section class="content-area">

            <?php if ($actionSuccess !== ''): ?>
                <div class="action-success-message" role="status">
                    <?= htmlspecialchars($actionSuccess, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($actionError !== ''): ?>
                <div class="database-message" role="alert">
                    <?= htmlspecialchars($actionError, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError): ?>
                <div class="database-message" role="alert">
                    Resident records could not be loaded. Please check the database connection and try refreshing the page.
                </div>
            <?php endif; ?>


            <!-- Page Header -->

            <div class="page-heading">


                <div>

                    <h1>
                        Residents
                    </h1>

                    <p>
                        Manage and view registered barangay residents.
                    </p>

                </div>


                <!-- Add Resident -->

                <a
                    href="add_resident.php"
                    class="add-resident-button"
                >

                    <span>
                        +
                    </span>

                    Add Resident

                </a>

            </div>



            <!-- ==================================================
                 STATISTICS
                 ================================================== -->

            <div class="resident-statistics">


                <div class="resident-stat-card">

                    <div class="stat-icon blue-stat">
                        ♟
                    </div>

                    <div>

                        <span>
                            Total Residents
                        </span>

                        <strong>
                            <?php echo $totalResidents; ?>
                        </strong>

                    </div>

                </div>


                <div class="resident-stat-card">

                    <div class="stat-icon purple-stat">
                        ♙
                    </div>

                    <div>

                        <span>
                            Senior Citizens
                        </span>

                        <strong>
                            <?php echo $seniorCount; ?>
                        </strong>

                    </div>

                </div>


                <div class="resident-stat-card">

                    <div class="stat-icon green-stat">
                        ✓
                    </div>

                    <div>

                        <span>
                            Active Residents
                        </span>

                        <strong>
                            <?php echo $activeCount; ?>
                        </strong>

                    </div>

                </div>


                <div class="resident-stat-card">

                    <div class="stat-icon orange-stat">
                        ●
                    </div>

                    <div>

                        <span>
                            Single Residents
                        </span>

                        <strong>
                            <?php echo $singleCount; ?>
                        </strong>

                    </div>

                </div>


            </div>



            <!-- ==================================================
                 SEARCH / FILTER AREA
                 ================================================== -->

            <section class="resident-panel">


                <div class="search-section">


                    <!-- Search -->

                    <div class="search-box">

                        <span class="search-icon">
                            🔍
                        </span>

                        <input
                            type="text"
                            id="residentSearch"
                            placeholder="Search by name, Resident ID, or contact number..."
                        >

                    </div>


                    <!-- Civil Status -->

                    <select
                        id="civilStatusFilter"
                        class="filter-select"
                    >

                        <option value="all">
                            All Civil Status
                        </option>

                        <option value="Single">
                            Single
                        </option>

                        <option value="Married">
                            Married
                        </option>

                        <option value="Widowed">
                            Widowed
                        </option>

                        <option value="Separated">
                            Separated
                        </option>

                    </select>


                    <!-- Age -->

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


                    <!-- Purok -->

                    <select
                        id="purokFilter"
                        class="filter-select"
                    >

                        <option value="all">
                            All Puroks
                        </option>

                        <option value="Purok 1">
                            Purok 1
                        </option>

                        <option value="Purok 2">
                            Purok 2
                        </option>

                        <option value="Purok 3">
                            Purok 3
                        </option>

                        <option value="Purok 4">
                            Purok 4
                        </option>

                        <option value="Purok 5">
                            Purok 5
                        </option>

                        <option value="Purok 6">
                            Purok 6
                        </option>

                    </select>


                </div>



                <!-- ==================================================
                     RESIDENT TABLE
                     ================================================== -->

                <div class="table-container">


                    <table class="resident-table">


                        <thead>

                            <tr>

                                <th>
                                    Resident ID
                                </th>

                                <th>
                                    Resident Name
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
                                    Purok
                                </th>

                                <th>
                                    Contact Number
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody id="residentTableBody">

                        <?php foreach ($residents as $resident): ?>
                            <?php
                            $statusIsActive = $resident['status'] === 'Active';
                            $escapedName = htmlspecialchars($resident['name'], ENT_QUOTES, 'UTF-8');
                            $escapedCode = htmlspecialchars($resident['id'], ENT_QUOTES, 'UTF-8');
                            $escapedContact = htmlspecialchars($resident['contact'], ENT_QUOTES, 'UTF-8');
                            $escapedCivilStatus = htmlspecialchars($resident['civil_status'], ENT_QUOTES, 'UTF-8');
                            $escapedPurok = htmlspecialchars($resident['purok'], ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr
                                data-name="<?= htmlspecialchars(strtolower($resident['name']), ENT_QUOTES, 'UTF-8') ?>"
                                data-id="<?= htmlspecialchars(strtolower($resident['id']), ENT_QUOTES, 'UTF-8') ?>"
                                data-contact="<?= htmlspecialchars(strtolower($resident['contact']), ENT_QUOTES, 'UTF-8') ?>"
                                data-civil="<?= $escapedCivilStatus ?>"
                                data-age="<?= (int) $resident['age'] ?>"
                                data-purok="<?= $escapedPurok ?>"
                            >
                                <td>
                                    <span class="resident-id"><?= $escapedCode ?></span>
                                </td>
                                <td>
                                    <div class="resident-name">
                                        <div class="resident-avatar"><?= htmlspecialchars(strtoupper(substr($resident['name'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></div>
                                        <strong><?= $escapedName ?></strong>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($resident['sex'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int) $resident['age'] ?></td>
                                <td>
                                    <span class="civil-status <?= htmlspecialchars(strtolower($resident['civil_status']), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= $escapedCivilStatus ?>
                                    </span>
                                </td>
                                <td><?= $escapedPurok !== '' ? $escapedPurok : '—' ?></td>
                                <td><?= $escapedContact !== '' ? $escapedContact : '—' ?></td>
                                <td>
                                    <span class="<?= $statusIsActive ? 'status-active' : 'status-inactive' ?>">
                                        <span class="status-dot"></span>
                                        <?= htmlspecialchars($resident['status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <a
                                            href="resident_profile.php?resident_id=<?= (int) $resident['resident_id'] ?>"
                                            class="action-button view-button"
                                        >View</a>
                                        <a
                                            href="edit_resident.php?resident_id=<?= (int) $resident['resident_id'] ?>"
                                            class="action-button edit-button"
                                            title="Edit Resident"
                                        >Edit</a>
                                        <?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?>
                                            <form
                                                method="POST"
                                                action="residents.php"
                                                class="resident-delete-form"
                                                onsubmit="return confirm('Permanently delete this resident record? This action cannot be undone. If the resident has certificate records, deletion will be blocked.');"
                                            >
                                                <input type="hidden" name="action" value="delete_resident">
                                                <input type="hidden" name="resident_id" value="<?= (int) $resident['resident_id'] ?>">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" class="action-button delete-button" title="Permanently delete resident">Delete</button>
                                            </form>
                                        <?php endif; ?>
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

                        <div class="no-results-icon">
                            🔍
                        </div>

                        <h3>
                            No residents found
                        </h3>

                        <p>
                            Try changing your search or filters.
                        </p>

                    </div>


                </div>



                <!-- ==================================================
                     TABLE FOOTER
                     ================================================== -->

                <div class="table-footer">


                    <span id="resultCount">

                        Showing
                        <?php echo $totalResidents; ?>
                        residents

                    </span>


                    <div class="pagination">

                        <button
                            class="pagination-button disabled"
                            disabled
                        >
                            ←
                        </button>

                        <button
                            class="pagination-button active-page"
                        >
                            1
                        </button>

                        <button
                            class="pagination-button"
                        >
                            2
                        </button>

                        <button
                            class="pagination-button"
                        >
                            3
                        </button>

                        <button
                            class="pagination-button"
                        >
                            →
                        </button>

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
                <?= htmlspecialchars(bms_info()['footer'], ENT_QUOTES, 'UTF-8') ?>
            </span>

        </footer>


    </main>

</div>



<script src="../js/residents.js"></script>

</body>

</html>