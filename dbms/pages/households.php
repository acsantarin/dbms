<?php
// Household Management page — MySQL-backed records.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

function householdEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$households = [];
$databaseError = false;
$totalHouseholds = 0;
$totalFamilyMembers = 0;
$averageMembers = 0;
$largestHouseholdMembers = 0;

$successMessage = (string) ($_SESSION['household_success_message'] ?? '');
unset($_SESSION['household_success_message']);

try {
    $sql = "SELECT
                h.household_id,
                h.household_code,
                h.house_number,
                h.street,
                h.purok,
                h.address,
                h.status,
                COUNT(r.resident_id) AS members,
                COALESCE(
                    MAX(
                        CASE
                            WHEN r.household_role = 'Household Head'
                            THEN TRIM(CONCAT_WS(' ',
                                NULLIF(r.first_name, ''),
                                NULLIF(r.middle_name, ''),
                                NULLIF(r.last_name, ''),
                                NULLIF(r.suffix, '')
                            ))
                        END
                    ),
                    'Not assigned'
                ) AS head
            FROM households h
            LEFT JOIN residents r ON r.household_id = h.household_id
            GROUP BY
                h.household_id,
                h.household_code,
                h.house_number,
                h.street,
                h.purok,
                h.address,
                h.status
            ORDER BY h.household_code ASC";

    $result = $conn->query($sql);
    while ($row = $result->fetch_assoc()) {
        $households[] = [
            'household_id' => (int) $row['household_id'],
            'id' => (string) $row['household_code'],
            'head' => (string) $row['head'],
            'address' => (string) $row['address'],
            'purok' => (string) $row['purok'],
            'members' => (int) $row['members'],
            'status' => (string) $row['status'],
        ];
    }
    $result->free();
} catch (Throwable $e) {
    error_log('Unable to load household records: ' . $e->getMessage());
    $databaseError = true;
}

$totalHouseholds = count($households);
foreach ($households as $household) {
    $totalFamilyMembers += $household['members'];
    $largestHouseholdMembers = max($largestHouseholdMembers, $household['members']);
}
if ($totalHouseholds > 0) {
    $averageMembers = round($totalFamilyMembers / $totalHouseholds, 1);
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
        Households | Barangay Management System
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


    <!-- Household CSS -->

    <link
        rel="stylesheet"
        href="../css/households.css"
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
            color: #991b1b;
            background: #fee2e2;
        }
        .status-inactive .status-dot { background: #dc2626; }
        .database-notice {
            padding: 14px 16px;
            margin-bottom: 18px;
            border: 1px solid #fca5a5;
            border-radius: 10px;
            background: #fef2f2;
            color: #991b1b;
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
                <div class="household-success-notice" role="status" style="padding:14px 16px;margin-bottom:18px;border:1px solid #86efac;border-radius:10px;background:#f0fdf4;color:#166534;">
                    <?= householdEscape($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($databaseError): ?>
                <div class="database-notice" role="alert">
                    Household records could not be loaded. Please check the database connection and try again.
                </div>
            <?php endif; ?>


            <!-- Page Heading -->

            <div class="page-heading">


                <div>

                    <h1>
                        Households
                    </h1>

                    <p>
                        Manage and monitor household records in the barangay.
                    </p>

                </div>


                <a
                    href="add_household.php"
                    class="add-household-button"
                    style="display:inline-flex;align-items:center;gap:8px;text-decoration:none;"
                >
                    <span>+</span>
                    Add Household
                </a>


            </div>



            <!-- ==================================================
                 STATISTICS
                 ================================================== -->

            <div class="household-statistics">


                <!-- Total Households -->

                <div class="household-stat-card">

                    <div class="stat-icon blue-stat">
                        ⌂
                    </div>

                    <div>

                        <span>
                            Total Households
                        </span>

                        <strong>
                            <?php echo $totalHouseholds; ?>
                        </strong>

                    </div>

                </div>


                <!-- Family Members -->

                <div class="household-stat-card">

                    <div class="stat-icon green-stat">
                        ♟
                    </div>

                    <div>

                        <span>
                            Total Family Members
                        </span>

                        <strong>
                            <?php echo $totalFamilyMembers; ?>
                        </strong>

                    </div>

                </div>


                <!-- Average -->

                <div class="household-stat-card">

                    <div class="stat-icon purple-stat">
                        ≈
                    </div>

                    <div>

                        <span>
                            Average Members / Household
                        </span>

                        <strong>
                            <?php echo $averageMembers; ?>
                        </strong>

                    </div>

                </div>


                <!-- Largest Household -->

                <div class="household-stat-card">

                    <div class="stat-icon orange-stat">
                        ↑
                    </div>

                    <div>

                        <span>
                            Largest Household
                        </span>
                        <strong><?= (int) $largestHouseholdMembers ?> <?= $largestHouseholdMembers === 1 ? 'Member' : 'Members' ?></strong>

                    </div>

                </div>


            </div>



            <!-- ==================================================
                 SEARCH AND FILTER
                 ================================================== -->

            <section class="household-panel">


                <div class="search-section">


                    <div class="search-box">

                        <span>
                            🔍
                        </span>

                        <input
                            type="text"
                            id="householdSearch"
                            placeholder="Search household ID, head of household, or address..."
                        >

                    </div>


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


                    <select
                        id="memberFilter"
                        class="filter-select"
                    >

                        <option value="all">
                            All Household Sizes
                        </option>

                        <option value="small">
                            1–3 Members
                        </option>

                        <option value="medium">
                            4–5 Members
                        </option>

                        <option value="large">
                            6+ Members
                        </option>

                    </select>


                </div>



                <!-- ==================================================
                     TABLE
                     ================================================== -->

                <div class="table-container">


                    <table class="household-table">


                        <thead>

                            <tr>

                                <th>
                                    Household ID
                                </th>

                                <th>
                                    Head of Household
                                </th>

                                <th>
                                    Address
                                </th>

                                <th>
                                    Purok
                                </th>

                                <th>
                                    Members
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody id="householdTableBody">


                            <?php foreach ($households as $household): ?>


                            <tr

                                data-id="<?php
                                echo householdEscape(strtolower($household["id"]));
                                ?>"

                                data-head="<?php
                                echo householdEscape(strtolower($household["head"]));
                                ?>"

                                data-address="<?php
                                echo householdEscape(strtolower($household["address"]));
                                ?>"

                                data-purok="<?php
                                echo householdEscape($household["purok"]);
                                ?>"

                                data-members="<?php
                                echo (int) $household["members"];
                                ?>"

                            >


                                <!-- ID -->

                                <td>

                                    <span class="household-id">

                                        <?php
                                        echo householdEscape($household["id"]);
                                        ?>

                                    </span>

                                </td>


                                <!-- Household Head -->

                                <td>

                                    <div class="head-information">


                                        <div class="head-avatar">

                                            <?php

                                            echo householdEscape(strtoupper(substr($household["head"], 0, 1)));

                                            ?>

                                        </div>


                                        <strong>

                                            <?php
                                            echo householdEscape($household["head"]);
                                            ?>

                                        </strong>


                                    </div>

                                </td>


                                <!-- Address -->

                                <td>

                                    <?php
                                    echo householdEscape($household["address"]);
                                    ?>

                                </td>


                                <!-- Purok -->

                                <td>

                                    <span class="purok-badge">

                                        <?php
                                        echo householdEscape($household["purok"]);
                                        ?>

                                    </span>

                                </td>


                                <!-- Members -->

                                <td>

                                    <span class="member-count">

                                        <?php
                                        echo (int) $household["members"];
                                        ?>

                                        <?php

                                        if (
                                            $household["members"] == 1
                                        ) {

                                            echo " Member";

                                        } else {

                                            echo " Members";

                                        }

                                        ?>

                                    </span>

                                </td>


                                <!-- Status -->

                                <td>

                                    <span class="<?= strtolower($household['status']) === 'active' ? 'status-active' : 'status-inactive' ?>">
                                        <span class="status-dot"></span>
                                        <?= householdEscape($household['status']) ?>
                                    </span>

                                </td>


                                <!-- Action -->

                                <td>

                                    <div class="action-buttons">


                                        <a href="household_profile.php?id=<?= (int) $household['household_id'] ?>" class="action-button view-button" style="text-decoration:none;">View</a>
                                        <a href="edit_household.php?id=<?= (int) $household['household_id'] ?>" class="action-button edit-button" style="text-decoration:none;">Edit</a>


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
                        <?= $totalHouseholds === 0 ? 'style="display:block;"' : '' ?>
                    >

                        <div>
                            🔍
                        </div>

                        <h3>
                            No households found
                        </h3>

                        <p>
                            Try changing your search or filters.
                        </p>

                    </div>


                </div>



                <!-- Table Footer -->

                <div class="table-footer">


                    <span id="resultCount">

                        Showing
                        <?php echo $totalHouseholds; ?>
                        households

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



        <!-- Footer -->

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
    src="../js/households.js"
></script>

</body>

</html>