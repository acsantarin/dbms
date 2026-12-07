<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

if (($_SESSION['role'] ?? '') !== 'Administrator') {
    http_response_code(403);
    exit('Access denied. Only an Administrator can manage user accounts.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$allowedRoles = ['Administrator', 'Punong Barangay', 'Barangay Staff'];

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function usersRedirect(string $message, string $type = 'success'): void
{
    $_SESSION['users_flash_message'] = $message;
    $_SESSION['users_flash_type'] = $type;
    header('Location: users.php');
    exit;
}

function countActiveAdmins(mysqli $conn): int
{
    $result = $conn->query("SELECT COUNT(*) AS total FROM users WHERE role = 'Administrator' AND is_active = 1");
    $row = $result->fetch_assoc();
    return (int) ($row['total'] ?? 0);
}

function findUser(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare('SELECT user_id, full_name, username, role, is_active FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->bind_result($id, $fullName, $username, $role, $isActive);
    $found = $stmt->fetch();
    $stmt->close();
    if (!$found) {
        return null;
    }
    return [
        'user_id' => (int) $id,
        'full_name' => (string) $fullName,
        'username' => (string) $username,
        'role' => (string) $role,
        'is_active' => (int) $isActive,
    ];
}

function validFullName(string $fullName): bool
{
    return trim($fullName) !== '' && strlen($fullName) <= 100;
}

function validUsername(string $username): bool
{
    return (bool) preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $username);
}

$currentUserId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $submittedToken)) {
        usersRedirect('Security check failed. Please try again.', 'error');
    }

    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_user') {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            $role = (string) ($_POST['role'] ?? 'Barangay Staff');

            if (!validFullName($fullName)) {
                usersRedirect('Enter a full name with no more than 100 characters.', 'error');
            }
            if (!validUsername($username)) {
                usersRedirect('Username must be 3–50 characters and use only letters, numbers, dots, underscores, or hyphens.', 'error');
            }
            if (!in_array($role, $allowedRoles, true)) {
                usersRedirect('Choose a valid account role.', 'error');
            }
            if (strlen($password) < 10) {
                usersRedirect('Password must contain at least 10 characters.', 'error');
            }
            if ($password !== $confirmPassword) {
                usersRedirect('The passwords do not match.', 'error');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)');
            $stmt->bind_param('ssss', $fullName, $username, $passwordHash, $role);
            $stmt->execute();
            $stmt->close();
            usersRedirect('Account created successfully for ' . $username . '.');
        }

        if ($action === 'edit_user') {
            $targetUserId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            if (!$targetUserId || !validFullName($fullName)) {
                usersRedirect('Enter a valid user and full name.', 'error');
            }
            if (!validUsername($username)) {
                usersRedirect('Username must be 3–50 characters and use only letters, numbers, dots, underscores, or hyphens.', 'error');
            }

            $target = findUser($conn, (int) $targetUserId);
            if (!$target) {
                usersRedirect('User account not found.', 'error');
            }

            // Administrators may correct their own name/username but cannot change their own role here.
            $newRole = ((int) $targetUserId === $currentUserId)
                ? $target['role']
                : (string) ($_POST['role'] ?? '');

            if (!in_array($newRole, $allowedRoles, true)) {
                usersRedirect('Choose a valid account role.', 'error');
            }
            if (
                $target['role'] === 'Administrator' &&
                $target['is_active'] === 1 &&
                $newRole !== 'Administrator' &&
                countActiveAdmins($conn) <= 1
            ) {
                usersRedirect('You cannot remove the role of the last active administrator.', 'error');
            }

            $stmt = $conn->prepare('UPDATE users SET full_name = ?, username = ?, role = ? WHERE user_id = ?');
            $stmt->bind_param('sssi', $fullName, $username, $newRole, $targetUserId);
            $stmt->execute();
            $stmt->close();

            if ((int) $targetUserId === $currentUserId) {
                $_SESSION['full_name'] = $fullName;
                $_SESSION['username'] = $username;
                $_SESSION['role'] = $newRole;
            }
            usersRedirect('Account details updated successfully.');
        }

        if ($action === 'reset_password') {
            $targetUserId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $password = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            if (!$targetUserId) {
                usersRedirect('Select a valid account.', 'error');
            }
            if ((int) $targetUserId === $currentUserId) {
                usersRedirect('Use My Account to change your own password.', 'error');
            }
            if (!$target = findUser($conn, (int) $targetUserId)) {
                usersRedirect('User account not found.', 'error');
            }
            if (strlen($password) < 10) {
                usersRedirect('The new password must contain at least 10 characters.', 'error');
            }
            if ($password !== $confirmPassword) {
                usersRedirect('The new passwords do not match.', 'error');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
            $stmt->bind_param('si', $passwordHash, $targetUserId);
            $stmt->execute();
            $stmt->close();
            usersRedirect('Password reset successfully for ' . $target['username'] . '. Give the new password to the user privately.');
        }

        if ($action === 'toggle_status') {
            $targetUserId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetUserId) {
                usersRedirect('Invalid user account.', 'error');
            }
            if ((int) $targetUserId === $currentUserId) {
                usersRedirect('You cannot deactivate or reactivate your own account here.', 'error');
            }
            $target = findUser($conn, (int) $targetUserId);
            if (!$target) {
                usersRedirect('User account not found.', 'error');
            }

            $newStatus = ($target['is_active'] === 1) ? 0 : 1;
            if ($newStatus === 0 && $target['role'] === 'Administrator' && countActiveAdmins($conn) <= 1) {
                usersRedirect('You cannot deactivate the last active administrator.', 'error');
            }
            $stmt = $conn->prepare('UPDATE users SET is_active = ? WHERE user_id = ?');
            $stmt->bind_param('ii', $newStatus, $targetUserId);
            $stmt->execute();
            $stmt->close();
            usersRedirect($newStatus === 1 ? 'User account reactivated.' : 'User account deactivated.');
        }

        if ($action === 'delete_user') {
            $targetUserId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetUserId) {
                usersRedirect('Select a valid account to delete.', 'error');
            }
            if ((int) $targetUserId === $currentUserId) {
                usersRedirect('You cannot delete the account you are currently using.', 'error');
            }
            $target = findUser($conn, (int) $targetUserId);
            if (!$target) {
                usersRedirect('User account not found.', 'error');
            }
            if (
                $target['role'] === 'Administrator' &&
                $target['is_active'] === 1 &&
                countActiveAdmins($conn) <= 1
            ) {
                usersRedirect('You cannot delete the last active administrator.', 'error');
            }

            // Related certificate/document records are preserved; their user reference is set to NULL by the foreign keys.
            $stmt = $conn->prepare('DELETE FROM users WHERE user_id = ?');
            $stmt->bind_param('i', $targetUserId);
            $stmt->execute();
            $stmt->close();
            usersRedirect('Account ' . $target['username'] . ' was permanently deleted. Related barangay records were not deleted.');
        }

        usersRedirect('Unknown action. Please try again.', 'error');
    } catch (mysqli_sql_exception $e) {
        error_log('User management error: ' . $e->getMessage());
        if ((int) $e->getCode() === 1062) {
            usersRedirect('That username is already in use. Please choose another.', 'error');
        }
        usersRedirect('The request could not be completed. Check the database settings and try again.', 'error');
    }
}

$flashMessage = (string) ($_SESSION['users_flash_message'] ?? '');
$flashType = (string) ($_SESSION['users_flash_type'] ?? 'success');
unset($_SESSION['users_flash_message'], $_SESSION['users_flash_type']);

$users = [];
try {
    $result = $conn->query('SELECT user_id, full_name, username, role, is_active, created_at FROM users ORDER BY created_at DESC, user_id DESC');
    while ($row = $result->fetch_assoc()) {
        $users[] = $row;
    }
} catch (mysqli_sql_exception $e) {
    error_log('User list error: ' . $e->getMessage());
    $loadError = 'Unable to load the account list right now.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>User Management | Barangay Management System</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--navy:#17365d;--navy-dark:#102844;--page:#f3f6fb;--line:#e2e8f0;--text:#1e293b;--muted:#64748b;--danger:#991b1b;--danger-bg:#fef2f2}
*{box-sizing:border-box}body{margin:0;background:var(--page);color:var(--text);font-family:Inter,Arial,sans-serif}.topbar{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:20px clamp(18px,4vw,48px);color:white;background:var(--navy)}.topbar h1{margin:0;font-size:clamp(20px,3vw,28px)}.topbar p{margin:5px 0 0;color:#dbeafe;font-size:13px}.top-actions{display:flex;flex-wrap:wrap;gap:10px}.top-actions a{display:inline-block;color:white;border:1px solid #9fb2cb;border-radius:8px;padding:9px 12px;text-decoration:none;font-size:13px}.top-actions .logout-form{display:inline-flex;margin:0}.top-actions .logout-button{display:inline-flex;align-items:center;gap:8px;border:1px solid #fecaca;border-radius:8px;padding:9px 12px;color:#fff;background:#b91c1c;font-size:13px;font-weight:600;cursor:pointer}.top-actions .logout-button:hover{background:#991b1b}.container{width:min(1380px,calc(100% - 32px));margin:28px auto 50px}.grid{display:grid;grid-template-columns:minmax(290px,350px) minmax(0,1fr);gap:22px;align-items:start}.card{background:white;border:1px solid var(--line);border-radius:14px;box-shadow:0 5px 18px rgba(15,23,42,.04);overflow:hidden}.card-head{padding:20px 22px;border-bottom:1px solid var(--line)}.card-head h2{margin:0;font-size:18px}.card-head p{color:var(--muted);margin:7px 0 0;font-size:13px;line-height:1.5}.card-body{padding:22px}label{display:block;font-size:13px;font-weight:600;margin:0 0 7px}input,select{width:100%;border:1px solid #cbd5e1;background:white;border-radius:8px;padding:11px 12px;color:var(--text);font:inherit;font-size:14px;margin-bottom:14px}input:focus,select:focus{outline:3px solid #bfdbfe;border-color:#3b82f6}.hint{color:var(--muted);font-size:12px;margin:-7px 0 14px;line-height:1.5}button{cursor:pointer;font:inherit}.primary{width:100%;color:white;background:var(--navy);border:0;border-radius:8px;padding:12px 14px;font-weight:600}.primary:hover{background:var(--navy-dark)}.alert{margin-bottom:20px;padding:13px 16px;border-radius:9px;font-size:14px;line-height:1.45}.alert.success{color:#166534;border:1px solid #bbf7d0;background:#f0fdf4}.alert.error{color:#991b1b;border:1px solid #fecaca;background:#fef2f2}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:900px}th,td{padding:13px 14px;text-align:left;border-bottom:1px solid var(--line);vertical-align:top;font-size:13px}th{background:#f8fafc;color:#475569;font-weight:700;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.name{font-weight:700}.sub{display:block;color:var(--muted);font-size:12px;margin-top:4px}.pill{display:inline-block;padding:5px 8px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap}.pill.active{color:#166534;background:#dcfce7}.pill.inactive{color:#991b1b;background:#fee2e2}.small-btn{display:inline-block;border:1px solid #cbd5e1;border-radius:7px;background:white;color:#334155;padding:8px 10px;font-size:12px;font-weight:600;text-decoration:none}.small-btn:hover{background:#f1f5f9}.danger-btn{border-color:#fecaca;color:#991b1b}.danger-btn:hover{background:#fef2f2}.action-stack{display:grid;gap:8px;min-width:225px}.action-box{border:1px solid var(--line);border-radius:8px;padding:9px}.action-box summary{cursor:pointer;font-weight:700;font-size:12px;color:#334155}.action-box form{margin-top:12px}.action-box input,.action-box select{margin-bottom:10px;padding:9px;font-size:12px}.action-box .hint{margin-top:-5px}.self-note{display:inline-block;color:var(--muted);font-size:12px;margin-top:6px}.empty{color:var(--muted);padding:28px;text-align:center}.footer-note{color:var(--muted);font-size:12px;line-height:1.6;margin-top:20px}.actions-inline{display:flex;flex-wrap:wrap;gap:7px}.subtle{font-weight:400;color:var(--muted);font-size:12px}@media(max-width:980px){.grid{grid-template-columns:1fr}}@media(max-width:540px){.topbar{align-items:flex-start;flex-direction:column}.card-body{padding:16px}.card-head{padding:18px 16px}}

.account-page-nav{display:flex;flex-wrap:wrap;gap:8px;padding:10px clamp(18px,4vw,48px);background:#fff;border-bottom:1px solid #e2e8f0}.account-page-nav a{display:inline-block;padding:8px 11px;border-radius:8px;color:#17365d;text-decoration:none;font-size:13px;font-weight:600}.account-page-nav a:hover,.account-page-nav a:focus{background:#eaf1fa;outline:none}
</style>
<link rel="stylesheet" href="../css/profile-menu.css">
<script src="../js/profile-menu.js" defer></script>
</head>
<body>
<header class="topbar"><div><h1>User Management</h1><p>Barangay Management System · Administrator access</p></div><nav class="top-actions">
<a href="dashboard.php">← Dashboard</a>
<?php require __DIR__ . '/../includes/profile_menu.php'; ?>
<form class="logout-form" action="../logout.php" method="POST" onsubmit="return confirm('Are you sure you want to log out?');"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>"><button class="logout-button" type="submit"><span aria-hidden="true">↪</span> Logout</button></form>
</nav></header>
<nav class="account-page-nav" aria-label="Quick navigation">
<a href="dashboard.php">Dashboard</a><a href="residents.php">Residents</a><a href="non_residents.php">Non-Residents</a><a href="households.php">Households</a><a href="certificates.php">Certificates</a><a href="documents.php">Documents</a><a href="reports.php">Reports</a><a href="my_account.php">My Account</a><?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?><a href="users.php">User Management</a><?php endif; ?>
</nav>

<main class="container">
<?php if ($flashMessage !== ''): ?><div class="alert <?= $flashType === 'error' ? 'error' : 'success' ?>" role="status"><?= h($flashMessage) ?></div><?php endif; ?>
<?php if (isset($loadError)): ?><div class="alert error" role="alert"><?= h($loadError) ?></div><?php endif; ?>
<div class="grid">
<section class="card"><div class="card-head"><h2>Create a User Account</h2><p>Create individual accounts for barangay staff and officials. Passwords are stored as secure hashes.</p></div><div class="card-body">
<form method="POST" action="users.php" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="create_user">
<label for="full_name">Full name</label><input id="full_name" name="full_name" type="text" maxlength="100" required autocomplete="name" placeholder="Enter full name">
<label for="username">Username</label><input id="username" name="username" type="text" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" required autocomplete="off" placeholder="e.g. staff.juan"><p class="hint">Use 3–50 letters, numbers, dots, underscores, or hyphens.</p>
<label for="password">Initial password</label><input id="password" name="password" type="password" minlength="10" required autocomplete="new-password" placeholder="At least 10 characters">
<label for="confirm_password">Confirm password</label><input id="confirm_password" name="confirm_password" type="password" minlength="10" required autocomplete="new-password" placeholder="Enter the password again">
<label for="role">Account role</label><select id="role" name="role" required><option value="Barangay Staff" selected>Barangay Staff</option><option value="Punong Barangay">Punong Barangay</option><option value="Administrator">Administrator</option></select>
<button class="primary" type="submit">Create Account</button></form><p class="footer-note">Give the initial credentials to the intended user privately. Account creation does not send an email.</p></div></section>
<section class="card"><div class="card-head"><h2>Existing Accounts (<?= count($users) ?>)</h2><p>Edit names/usernames, change roles, reset passwords, deactivate/reactivate, or permanently delete accounts. Your own account cannot be deactivated or deleted, and the last active administrator is protected.</p></div>
<?php if (count($users) === 0): ?><div class="empty">No user accounts were found.</div><?php else: ?><div class="table-wrap"><table><thead><tr><th>User</th><th>Role</th><th>Status</th><th>Created</th><th>Account actions</th></tr></thead><tbody>
<?php foreach ($users as $user): ?>
<?php $id=(int)$user['user_id']; $isSelf=($id===$currentUserId); $isActive=((int)$user['is_active']===1); ?>
<tr><td><span class="name"><?= h($user['full_name']) ?></span><span class="sub">@<?= h($user['username']) ?> · ID <?= $id ?></span><?php if($isSelf): ?><span class="self-note">Your account</span><?php endif; ?></td>
<td><?= h($user['role']) ?></td><td><span class="pill <?= $isActive ? 'active' : 'inactive' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></td><td><?= h(date('M j, Y', strtotime((string)$user['created_at']))) ?></td>
<td><div class="action-stack">
<details class="action-box"><summary>Edit name, username<?= $isSelf ? '' : ', role' ?></summary><form method="POST" action="users.php">
<input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="edit_user"><input type="hidden" name="user_id" value="<?= $id ?>">
<label for="full_name_<?= $id ?>">Full name</label><input id="full_name_<?= $id ?>" name="full_name" type="text" maxlength="100" required value="<?= h($user['full_name']) ?>">
<label for="username_<?= $id ?>">Username</label><input id="username_<?= $id ?>" name="username" type="text" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" required value="<?= h($user['username']) ?>">
<?php if(!$isSelf): ?><label for="role_<?= $id ?>">Role</label><select id="role_<?= $id ?>" name="role" required><?php foreach($allowedRoles as $roleOption): ?><option value="<?= h($roleOption) ?>" <?= $user['role']===$roleOption?'selected':'' ?>><?= h($roleOption) ?></option><?php endforeach; ?></select><?php else: ?><p class="hint">Use My Account to change your password. Your administrator role cannot be changed here.</p><?php endif; ?>
<button class="small-btn" type="submit">Save account details</button></form></details>
<?php if(!$isSelf): ?><details class="action-box"><summary>Reset password</summary><form method="POST" action="users.php"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?= $id ?>"><label for="pw_<?= $id ?>">New password</label><input id="pw_<?= $id ?>" name="new_password" type="password" minlength="10" required autocomplete="new-password" placeholder="At least 10 characters"><label for="pw_confirm_<?= $id ?>">Confirm new password</label><input id="pw_confirm_<?= $id ?>" name="confirm_password" type="password" minlength="10" required autocomplete="new-password"><button class="small-btn" type="submit">Reset password</button><p class="hint">Give the new password to the user privately.</p></form></details>
<div class="actions-inline"><form method="POST" action="users.php" onsubmit="return confirm('<?= $isActive ? 'Deactivate' : 'Reactivate' ?> this account?');"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="user_id" value="<?= $id ?>"><button class="small-btn" type="submit"><?= $isActive ? 'Deactivate' : 'Reactivate' ?></button></form>
<form method="POST" action="users.php" onsubmit="return confirm('PERMANENTLY DELETE the account for <?= h(addslashes((string)$user['username'])) ?>? This cannot be undone. Related barangay records will be kept.');"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= $id ?>"><button class="small-btn danger-btn" type="submit">Delete account</button></form></div>
<?php else: ?><span class="subtle">Use My Account to edit your password.</span><?php endif; ?>
</div></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></section>
</div>
<p class="footer-note">Security: use a unique password, keep administrator access limited, and prefer deactivation if an account may be needed again. Passwords are never displayed or stored as plain text.</p>
</main></body></html>
