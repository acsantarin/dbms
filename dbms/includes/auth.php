<?php
// Require a valid, active account on every protected page request.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: ../index.php');
    exit;
}

require_once __DIR__ . '/db.php';

try {
    $sessionUserId = (int) $_SESSION['user_id'];
    $stmt = $conn->prepare(
        'SELECT full_name, username, role, is_active FROM users WHERE user_id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $sessionUserId);
    $stmt->execute();
    $stmt->bind_result($currentFullName, $currentUsername, $currentRole, $currentIsActive);
    $userExists = $stmt->fetch();
    $stmt->close();

    if (!$userExists || (int) $currentIsActive !== 1) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookieParams = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $cookieParams['path'],
                $cookieParams['domain'],
                $cookieParams['secure'],
                $cookieParams['httponly']
            );
        }
        session_destroy();
        header('Location: ../index.php?session=expired');
        exit;
    }

    // Create a CSRF token for actions such as logging out.
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    // Refresh session details in case an administrator edited the account.
    $_SESSION['full_name'] = $currentFullName;
    $_SESSION['username'] = $currentUsername;
    $_SESSION['role'] = $currentRole;
} catch (mysqli_sql_exception $e) {
    error_log('Authentication check failed: ' . $e->getMessage());
    http_response_code(503);
    exit('Unable to verify your session right now. Please try again later.');
}
