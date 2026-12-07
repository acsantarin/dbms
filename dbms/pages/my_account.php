<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function accountH($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function accountRedirect(string $message, string $type = 'success'): void
{
    $_SESSION['account_flash_message'] = $message;
    $_SESSION['account_flash_type'] = $type;
    header('Location: my_account.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string) $_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        accountRedirect('Security check failed. Please try again.', 'error');
    }

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'update_profile') {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            if ($fullName === '' || strlen($fullName) > 100) {
                accountRedirect('Enter a full name with no more than 100 characters.', 'error');
            }
            if (!preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $username)) {
                accountRedirect('Username must be 3–50 characters and use only letters, numbers, dots, underscores, or hyphens.', 'error');
            }

            $stmt = $conn->prepare('UPDATE users SET full_name = ?, username = ? WHERE user_id = ?');
            $stmt->bind_param('ssi', $fullName, $username, $userId);
            $stmt->execute();
            $stmt->close();
            $_SESSION['full_name'] = $fullName;
            $_SESSION['username'] = $username;
            accountRedirect('Your name and username were updated successfully.');
        }

        if ($action === 'change_password') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if (strlen($newPassword) < 10) {
                accountRedirect('Your new password must contain at least 10 characters.', 'error');
            }
            if ($newPassword !== $confirmPassword) {
                accountRedirect('The new passwords do not match.', 'error');
            }

            $stmt = $conn->prepare('SELECT password_hash FROM users WHERE user_id = ? LIMIT 1');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->bind_result($storedHash);
            $found = $stmt->fetch();
            $stmt->close();
            if (!$found || !password_verify($currentPassword, (string) $storedHash)) {
                accountRedirect('Your current password is incorrect.', 'error');
            }
            if (password_verify($newPassword, (string) $storedHash)) {
                accountRedirect('Choose a password different from your current password.', 'error');
            }

            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
            $stmt->bind_param('si', $newHash, $userId);
            $stmt->execute();
            $stmt->close();
            session_regenerate_id(true);
            accountRedirect('Your password was changed successfully.');
        }

        accountRedirect('Unknown action. Please try again.', 'error');
    } catch (mysqli_sql_exception $e) {
        error_log('My Account update failed: ' . $e->getMessage());
        if ((int) $e->getCode() === 1062) {
            accountRedirect('That username is already in use. Please choose another.', 'error');
        }
        accountRedirect('The change could not be completed. Please try again.', 'error');
    }
}

$flashMessage = (string) ($_SESSION['account_flash_message'] ?? '');
$flashType = (string) ($_SESSION['account_flash_type'] ?? 'success');
unset($_SESSION['account_flash_message'], $_SESSION['account_flash_type']);

$stmt = $conn->prepare('SELECT full_name, username, role FROM users WHERE user_id = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$stmt->bind_result($fullName, $username, $role);
$found = $stmt->fetch();
$stmt->close();
if (!$found) {
    $_SESSION = [];
    session_destroy();
    header('Location: ../index.php');
    exit;
}
$_SESSION['full_name'] = $fullName;
$_SESSION['username'] = $username;
$_SESSION['role'] = $role;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Account | Barangay Management System</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--navy:#17365d;--navy-dark:#102844;--page:#f3f6fb;--line:#e2e8f0;--text:#1e293b;--muted:#64748b}*{box-sizing:border-box}body{margin:0;background:var(--page);color:var(--text);font-family:Inter,Arial,sans-serif}.topbar{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:20px clamp(18px,4vw,48px);color:white;background:var(--navy)}.topbar h1{margin:0;font-size:clamp(20px,3vw,28px)}.topbar p{margin:5px 0 0;color:#dbeafe;font-size:13px}.top-actions{display:flex;flex-wrap:wrap;gap:10px}.top-actions a{display:inline-block;color:white;border:1px solid #9fb2cb;border-radius:8px;padding:9px 12px;text-decoration:none;font-size:13px}.top-actions .logout-form{display:inline-flex;margin:0}.top-actions .logout-button{display:inline-flex;align-items:center;gap:8px;border:1px solid #fecaca;border-radius:8px;padding:9px 12px;color:#fff;background:#b91c1c;font-size:13px;font-weight:600;cursor:pointer}.top-actions .logout-button:hover{background:#991b1b}.container{width:min(980px,calc(100% - 32px));margin:28px auto 50px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:22px}.card{background:white;border:1px solid var(--line);border-radius:14px;box-shadow:0 5px 18px rgba(15,23,42,.04);overflow:hidden}.card-head{padding:20px 22px;border-bottom:1px solid var(--line)}.card-head h2{margin:0;font-size:18px}.card-head p{color:var(--muted);margin:7px 0 0;font-size:13px;line-height:1.5}.card-body{padding:22px}label{display:block;font-size:13px;font-weight:600;margin:0 0 7px}input{width:100%;border:1px solid #cbd5e1;background:white;border-radius:8px;padding:11px 12px;color:var(--text);font:inherit;font-size:14px;margin-bottom:16px}input:focus{outline:3px solid #bfdbfe;border-color:#3b82f6}.primary{width:100%;color:white;background:var(--navy);border:0;border-radius:8px;padding:12px 14px;font:inherit;font-weight:600;cursor:pointer}.primary:hover{background:var(--navy-dark)}.alert{margin-bottom:20px;padding:13px 16px;border-radius:9px;font-size:14px;line-height:1.45}.alert.success{color:#166534;border:1px solid #bbf7d0;background:#f0fdf4}.alert.error{color:#991b1b;border:1px solid #fecaca;background:#fef2f2}.hint{color:var(--muted);font-size:12px;line-height:1.5;margin-top:-8px}.tag{display:inline-block;background:#e2e8f0;color:#334155;border-radius:999px;padding:5px 9px;font-size:12px;font-weight:700}@media(max-width:760px){.grid{grid-template-columns:1fr}.topbar{align-items:flex-start;flex-direction:column}.card-body{padding:17px}}

.account-page-nav{display:flex;flex-wrap:wrap;gap:8px;padding:10px clamp(18px,4vw,48px);background:#fff;border-bottom:1px solid #e2e8f0}.account-page-nav a{display:inline-block;padding:8px 11px;border-radius:8px;color:#17365d;text-decoration:none;font-size:13px;font-weight:600}.account-page-nav a:hover,.account-page-nav a:focus{background:#eaf1fa;outline:none}
</style>
<link rel="stylesheet" href="../css/profile-menu.css">
<script src="../js/profile-menu.js" defer></script>
</head><body>
<header class="topbar"><div><h1>My Account</h1><p>Update your profile and password</p></div><nav class="top-actions">
<a href="dashboard.php">← Dashboard</a>
<?php require __DIR__ . '/../includes/profile_menu.php'; ?>
<form class="logout-form" action="../logout.php" method="POST" onsubmit="return confirm('Are you sure you want to log out?');"><input type="hidden" name="csrf_token" value="<?= accountH($_SESSION['csrf_token'] ?? '') ?>"><button class="logout-button" type="submit"><span aria-hidden="true">↪</span> Logout</button></form>
</nav></header>
<nav class="account-page-nav" aria-label="Quick navigation">
<a href="dashboard.php">Dashboard</a><a href="residents.php">Residents</a><a href="non_residents.php">Non-Residents</a><a href="households.php">Households</a><a href="certificates.php">Certificates</a><a href="documents.php">Documents</a><a href="reports.php">Reports</a><a href="my_account.php">My Account</a><?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?><a href="users.php">User Management</a><?php endif; ?>
</nav>

<main class="container">
<?php if($flashMessage!==''): ?><div class="alert <?= $flashType==='error'?'error':'success' ?>" role="status"><?= accountH($flashMessage) ?></div><?php endif; ?>
<div class="grid">
<section class="card"><div class="card-head"><h2>Profile Information</h2><p>Correct your full name or username if there is a typo.</p></div><div class="card-body"><form method="POST" action="my_account.php"><input type="hidden" name="csrf_token" value="<?= accountH($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="update_profile"><label for="full_name">Full name</label><input id="full_name" name="full_name" type="text" maxlength="100" required value="<?= accountH($fullName) ?>" autocomplete="name"><label for="username">Username</label><input id="username" name="username" type="text" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" required value="<?= accountH($username) ?>" autocomplete="username"><p class="hint">Username must be 3–50 letters, numbers, dots, underscores, or hyphens. Your role: <span class="tag"><?= accountH($role) ?></span></p><button class="primary" type="submit">Save Profile Changes</button></form></div></section>
<section class="card"><div class="card-head"><h2>Change Password</h2><p>Enter your current password before choosing a new one.</p></div><div class="card-body"><form method="POST" action="my_account.php" autocomplete="off"><input type="hidden" name="csrf_token" value="<?= accountH($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="change_password"><label for="current_password">Current password</label><input id="current_password" name="current_password" type="password" required autocomplete="current-password"><label for="new_password">New password</label><input id="new_password" name="new_password" type="password" minlength="10" required autocomplete="new-password"><label for="confirm_password">Confirm new password</label><input id="confirm_password" name="confirm_password" type="password" minlength="10" required autocomplete="new-password"><p class="hint">Use at least 10 characters. Never share your password with anyone.</p><button class="primary" type="submit">Change Password</button></form></div></section>
</div></main></body></html>
