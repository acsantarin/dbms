<?php
// Shared signed-in user profile dropdown. All protected pages include auth.php first.
$bmsProfileName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
$bmsProfileRole = trim((string) ($_SESSION['role'] ?? 'Barangay Staff'));
$bmsProfileNameParts = preg_split('/\s+/', $bmsProfileName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$bmsProfileInitials = strtoupper(
    substr($bmsProfileNameParts[0] ?? 'U', 0, 1)
    . (count($bmsProfileNameParts) > 1
        ? substr($bmsProfileNameParts[count($bmsProfileNameParts) - 1], 0, 1)
        : '')
);
?>
<details class="bms-profile-menu">
    <summary class="bms-profile-trigger" aria-label="Open account menu" title="Account menu">
        <span class="bms-profile-avatar" aria-hidden="true"><?= htmlspecialchars($bmsProfileInitials, ENT_QUOTES, 'UTF-8') ?></span>
        <span class="bms-profile-copy">
            <strong><?= htmlspecialchars($bmsProfileName, ENT_QUOTES, 'UTF-8') ?></strong>
            <span><?= htmlspecialchars($bmsProfileRole, ENT_QUOTES, 'UTF-8') ?></span>
        </span>
        <span class="bms-profile-arrow" aria-hidden="true">▼</span>
    </summary>
    <div class="bms-profile-dropdown" role="menu">
        <div class="bms-profile-menu-identity">
            <strong><?= htmlspecialchars($bmsProfileName, ENT_QUOTES, 'UTF-8') ?></strong>
            <span><?= htmlspecialchars($bmsProfileRole, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <a class="bms-profile-menu-link" href="my_account.php" role="menuitem">
            <span aria-hidden="true">⚙</span><span>My Account</span>
        </a>
        <?php if ($bmsProfileRole === 'Administrator'): ?>
        <a class="bms-profile-menu-link" href="users.php" role="menuitem">
            <span aria-hidden="true">♟</span><span>User Management</span>
        </a>
        <?php endif; ?>
    </div>
</details>
