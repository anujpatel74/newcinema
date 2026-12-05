<?php
/**
 * CINEMA BOOKING - Administrator Login
 */

require_once __DIR__ . '/../includes/functions.php';

if (is_admin_logged_in()) {
    redirect(base_url('admin/index.php'));
}

$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        $error = 'Security session expired. Please retry.';
    } else {
        $usernameOrEmail = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($usernameOrEmail) || empty($password)) {
            $error = 'Please enter both username/email and password.';
        } else {
            $retryWait = check_login_rate_limit('admin_login', $usernameOrEmail);
            if ($retryWait > 0) {
                $error = "Too many failed login attempts. Please wait {$retryWait} seconds before retrying.";
            } else {
                $pdo = getDBConnection();
                $stmt = $pdo->prepare("
                    SELECT * FROM admins 
                    WHERE (username = ? OR email = ?) AND status = 'active'
                    LIMIT 1
                ");
                $stmt->execute([$usernameOrEmail, $usernameOrEmail]);
                $admin = $stmt->fetch();

                if ($admin && password_verify($password, $admin['password'])) {
                    clear_login_rate_limit('admin_login', $usernameOrEmail);
                    session_regenerate_id(true);

                    $_SESSION['admin_id'] = $admin['id'];
                    $_SESSION['admin_username'] = $admin['username'];
                    $_SESSION['admin_name'] = $admin['full_name'];
                    $_SESSION['admin_email'] = $admin['email'];
                    $_SESSION['admin_role'] = $admin['role'];

                    set_flash('success', 'Welcome to Admin Control, ' . htmlspecialchars($admin['full_name']) . '!');
                    redirect(base_url('admin/index.php'));
                } else {
                    $lockRemaining = record_failed_login_attempt('admin_login', $usernameOrEmail);
                    $error = $lockRemaining > 0
                        ? "Too many failed attempts. Please wait {$lockRemaining} seconds."
                        : 'Invalid administrator credentials or inactive account.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Sign In - CINEMA BOOKING</title>
    <link rel="icon" type="image/png" href="<?= asset_url('images/cinema-favicon.png') ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= asset_url('css/admin.css') ?>">
    <style>
        body {
            background: #080808;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 20px;
        }
        .admin-login-box {
            background: #151518;
            border: 1px solid rgba(198, 155, 69, 0.36);
            border-radius: 14px;
            padding: 38px;
            width: 100%;
            max-width: 440px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.85);
        }
    </style>
</head>
<body>
    <div class="admin-login-box">
        <div class="text-center mb-4">
            <div class="mb-3">
                <img src="<?= asset_url('images/cinema-logo.png') ?>" alt="CINEMA BOOKING" style="height: 50px; width: auto; max-width: 100%; object-fit: contain;">
            </div>
            <h3 class="text-white fw-bold mb-1" style="font-family: var(--font-display);">Admin Portal</h3>
            <p class="text-secondary small">Sign in with authorized administrator credentials</p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger py-2 small mb-3">
                <i class="bi bi-exclamation-triangle-fill me-1"></i><?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="" autocomplete="off">
            <?= csrf_input() ?>

            <div class="mb-3">
                <label class="form-label text-white small fw-bold">Admin ID / Username</label>
                <input type="text" name="username" id="adminUser" class="form-control cinematic-input" placeholder="Enter username or email" autocomplete="off" required>
            </div>

            <div class="mb-4">
                <label class="form-label text-white small fw-bold">Password</label>
                <input type="password" name="password" id="adminPass" class="form-control cinematic-input" placeholder="••••••••" autocomplete="new-password" required>
            </div>

            <button type="submit" class="btn btn-admin-gold w-100 py-2 rounded-2 fw-bold mb-3">
                <i class="bi bi-box-arrow-in-right me-2"></i>Authenticate Admin
            </button>
        </form>

        <div class="text-center mt-4">
            <a href="<?= base_url('index.php') ?>" class="text-secondary small text-decoration-none">
                <i class="bi bi-arrow-left text-gold me-1"></i>Return to Customer Website
            </a>
        </div>
    </div>
</body>
</html>
