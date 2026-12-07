<?php
session_start();
require_once __DIR__ . '/includes/db.php';

// If the user is already signed in, send them to the dashboard.
if (isset($_SESSION['user_id'])) {
    header('Location: pages/dashboard.php');
    exit;
}

$username = '';
$loginError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $loginError = 'Please enter your username and password.';
    } else {
        try {
            $stmt = $conn->prepare(
                'SELECT user_id, full_name, username, password_hash, role, is_active
                 FROM users
                 WHERE username = ?
                 LIMIT 1'
            );
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $stmt->store_result();

            if ($stmt->num_rows === 1) {
                $stmt->bind_result(
                    $userId,
                    $fullName,
                    $dbUsername,
                    $passwordHash,
                    $role,
                    $isActive
                );
                $stmt->fetch();

                if ((int) $isActive === 1 && password_verify($password, $passwordHash)) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $userId;
                    $_SESSION['full_name'] = $fullName;
                    $_SESSION['username'] = $dbUsername;
                    $_SESSION['role'] = $role;

                    $stmt->close();
                    header('Location: pages/dashboard.php');
                    exit;
                }
            }

            $stmt->close();
            $loginError = 'Invalid username or password.';
        } catch (mysqli_sql_exception $e) {
            error_log('Login error: ' . $e->getMessage());
            $loginError = 'Login is temporarily unavailable. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Barangay Management System</title>

    <!-- Google Font -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Main CSS -->
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <main class="login-page">

        <!-- LEFT SIDE -->
        <section class="branding-panel">

            <div class="branding-overlay"></div>

            <div class="branding-content">

                <div class="system-brand">
                    <div class="logo-placeholder">
                        <img src="images/barangay logo.png" alt="BH">
                    </div>

                    <div>
                        <h1>BARANGAY TACLOBO</h1>
                        <p>MANAGEMENT SYSTEM</p>
                    </div>
                </div>

                <div class="brand-message">
                    <h2>Efficient Barangay<br>Record Management</h2>

                    <p>
                        An integrated system for managing residents,
                        households, certificates, documents, and other
                        barangay records efficiently.
                    </p>
                </div>

                <div class="feature-list">

                    <div class="feature-item">
                        <div class="feature-icon">♙</div>
                        <span>Manage<br>Residents</span>
                    </div>

                    <div class="feature-item">
                        <div class="feature-icon">▣</div>
                        <span>Issue &amp; Manage<br>Certificates</span>
                    </div>

                    <div class="feature-item">
                        <div class="feature-icon">▥</div>
                        <span>Generate Reports<br>&amp; Statistics</span>
                    </div>

                </div>

            </div>
        </section>


        <!-- RIGHT SIDE -->
        <section class="login-panel">

            <div class="login-card">

                <div class="lock-icon">
                    <span>🔒</span>
                </div>

                <div class="login-heading">
                    <h2>Welcome Back!</h2>
                    <p>Log in to your account to continue</p>
                </div>

                <?php if ($loginError !== ''): ?>
                    <div class="login-error" role="alert" style="margin: 0 0 16px; padding: 12px 14px; color: #991b1b; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; font-size: 14px;">
                        <?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <!-- Login Form -->
                <form id="loginForm" action="index.php" method="POST">

                    <div class="form-group">
                        <label for="username">Username</label>

                        <div class="input-wrapper">
                            <span class="input-icon">♙</span>

                            <input
                                type="text"
                                id="username"
                                name="username"
                                placeholder="Enter your username"
                                autocomplete="username"
                                value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                                required
                            >
                        </div>
                    </div>


                    <div class="form-group">
                        <label for="password">Password</label>

                        <div class="input-wrapper">
                            <span class="input-icon">🔒</span>

                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Enter your password"
                                autocomplete="current-password"
                                required
                            >

                            <button
                                type="button"
                                class="password-toggle"
                                id="passwordToggle"
                                aria-label="Show password"
                            >
                                👁
                            </button>
                        </div>
                    </div>


                    <div class="login-options">

                        <label class="remember-me">
                            <input type="checkbox" name="remember">
                            <span>Remember me</span>
                        </label>

                        <a href="#" class="forgot-password" onclick="return false;" aria-label="Forgot password feature not yet available">
                            Forgot Password?
                        </a>

                    </div>


                    <button type="submit" class="login-button">
                        <span>Log In</span>
                        <span class="arrow">→</span>
                    </button>

                </form>

            </div>

            <footer class="login-footer">
                © 2026 Barangay Management System. All rights reserved.
            </footer>

        </section>

    </main>

    <script src="js/script.js"></script>
</body>
</html>
