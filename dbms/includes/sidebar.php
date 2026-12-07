<?php
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$residentPages = ['residents.php', 'add_resident.php', 'edit_resident.php', 'resident_profile.php'];
$householdPages = ['households.php', 'add_household.php'];
$navActive = static function (array $pages) use ($currentPage): string {
    return in_array($currentPage, $pages, true) ? ' active' : '';
};
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <div class="sidebar-logo" style="width:64px;height:64px;min-width:64px;min-height:64px;flex:0 0 64px;display:flex;align-items:center;justify-content:center;overflow:hidden;border:0;border-radius:0;background:transparent;padding:0;"><img src="../images/barangay%20logo.png?v=2" alt="Barangay Taclob Official Seal" style="display:block;width:64px;height:64px;max-width:64px;max-height:64px;object-fit:contain;flex:none;border:0;border-radius:0;background:transparent;"></div>
        <div class="sidebar-brand-text">
            <h1>BARANGAY</h1>
            <p>MANAGEMENT SYSTEM</p>
        </div>
    </div>

    <nav class="sidebar-navigation" aria-label="Main navigation">
        <a href="dashboard.php" class="nav-item<?= $navActive(['dashboard.php']) ?>">
            <span class="nav-icon">⌂</span><span>Dashboard</span>
        </a>
        <div class="nav-section-title">MAIN</div>
        <a href="residents.php" class="nav-item<?= $navActive($residentPages) ?>">
            <span class="nav-icon">♟</span><span>Residents</span>
        </a>
        <a href="non_residents.php" class="nav-item<?= $navActive(['non_residents.php']) ?>">
            <span class="nav-icon">♙</span><span>Non-Residents</span>
        </a>
        <a href="households.php" class="nav-item<?= $navActive($householdPages) ?>">
            <span class="nav-icon">⌂</span><span>Households</span>
        </a>
        <a href="certificates.php" class="nav-item<?= $navActive(['certificates.php']) ?>">
            <span class="nav-icon">▣</span><span>Certificates</span>
        </a>
        <a href="documents.php" class="nav-item<?= $navActive(['documents.php']) ?>">
            <span class="nav-icon">□</span><span>Documents</span>
        </a>
        <a href="reports.php" class="nav-item<?= $navActive(['reports.php']) ?>">
            <span class="nav-icon">▥</span><span>Reports</span>
        </a>
        <div class="nav-section-title">ACCOUNT &amp; SYSTEM</div>
        <a href="my_account.php" class="nav-item<?= $navActive(['my_account.php']) ?>">
            <span class="nav-icon">◉</span><span>My Account</span>
        </a>
        <?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?>
        <a href="users.php" class="nav-item<?= $navActive(['users.php']) ?>">
            <span class="nav-icon">♟</span><span>User Management</span>
        </a>
        <?php endif; ?>
    </nav>

    <div class="sidebar-bottom">
        <form action="../logout.php" method="POST" class="sidebar-logout-form" style="margin:0;width:100%;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="nav-item logout-item" style="width:100%;border:0;background:transparent;text-align:left;font:inherit;cursor:pointer;">
                <span class="nav-icon">↪</span><span>Logout</span>
            </button>
        </form>
    </div>
</aside>
