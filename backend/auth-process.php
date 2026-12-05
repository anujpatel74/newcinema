<?php
/**
 * CINEMA BOOKING - Authentication Processing Backend
 */

require_once __DIR__ . '/../includes/functions.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security token expired. Please try submitting again.');
        redirect(base_url('login.php'));
    }
}

$pdo = getDBConnection();

switch ($action) {
    case 'login':
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            set_flash('danger', 'Please enter both email address and password.');
            redirect(base_url('login.php'));
        }

        $retryWait = check_login_rate_limit('user_login', $email);
        if ($retryWait > 0) {
            set_flash('danger', "Too many failed login attempts. Please wait {$retryWait} seconds before trying again.");
            redirect(base_url('login.php'));
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['status'] !== 'active') {
                set_flash('danger', 'Your account has been suspended. Please contact customer support.');
                redirect(base_url('login.php'));
            }

            clear_login_rate_limit('user_login', $email);

            // Regenerate session ID to prevent fixation attacks
            session_regenerate_id(true);

            // Set user session
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role'] = $user['role'];

            set_flash('success', 'Welcome back, ' . htmlspecialchars($user['full_name']) . '!');

            $redirectUrl = sanitize_redirect_url($_SESSION['redirect_after_login'] ?? '', base_url('index.php'));
            unset($_SESSION['redirect_after_login']);
            redirect($redirectUrl);
        } else {
            $lockRemaining = record_failed_login_attempt('user_login', $email);
            if ($lockRemaining > 0) {
                set_flash('danger', "Too many failed login attempts. Please wait {$lockRemaining} seconds before trying again.");
            } else {
                set_flash('danger', 'Invalid email address or password.');
            }
            redirect(base_url('login.php'));
        }
        break;

    case 'register':
        $regWait = check_login_rate_limit('user_register', 'ip', 10, 300);
        if ($regWait > 0) {
            set_flash('danger', "Too many registration attempts. Please wait {$regWait} seconds before retrying.");
            redirect(base_url('register.php'));
        }
        record_failed_login_attempt('user_register', 'ip', 10, 300);

        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (empty($fullName) || empty($email) || empty($password)) {
            set_flash('danger', 'Please fill in all required fields.');
            redirect(base_url('register.php'));
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            set_flash('danger', 'Please provide a valid email address.');
            redirect(base_url('register.php'));
        }

        if (strlen($password) < 6) {
            set_flash('danger', 'Password must be at least 6 characters long.');
            redirect(base_url('register.php'));
        }

        if ($password !== $confirmPassword) {
            set_flash('danger', 'Passwords do not match.');
            redirect(base_url('register.php'));
        }

        // Check if email already exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            set_flash('danger', 'An account with this email address already exists. Please sign in.');
            redirect(base_url('login.php'));
        }

        // Hash password securely with PASSWORD_DEFAULT
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare("INSERT INTO users (full_name, email, phone, password, role, status) VALUES (?, ?, ?, ?, 'user', 'active')");
        $success = $stmt->execute([$fullName, $email, $phone, $hashedPassword]);

        if ($success) {
            $newUserId = $pdo->lastInsertId();
            // Regenerate session ID for newly created authenticated user
            session_regenerate_id(true);

            $_SESSION['user_id'] = $newUserId;
            $_SESSION['user_name'] = $fullName;
            $_SESSION['user_email'] = $email;
            $_SESSION['user_role'] = 'user';

            set_flash('success', 'Registration successful! Welcome to CINEMA BOOKING.');
            $redirectUrl = sanitize_redirect_url($_SESSION['redirect_after_login'] ?? '', base_url('index.php'));
            unset($_SESSION['redirect_after_login']);
            redirect($redirectUrl);
        } else {
            set_flash('danger', 'Registration failed. Please try again.');
            redirect(base_url('register.php'));
        }
        break;

    case 'logout':
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            redirect(base_url('logout.php'));
        }
        logout_user();
        set_flash('info', 'You have been signed out successfully.');
        redirect(base_url('index.php'));
        break;

    case 'update_profile':
        if (!is_logged_in()) {
            redirect(base_url('login.php'));
        }
        $userId = (int)$_SESSION['user_id'];
        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');

        if (empty($fullName) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            set_flash('danger', 'Please enter a valid full name and email address.');
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        $chk = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
        $chk->execute([$email, $userId]);
        if ($chk->fetch()) {
            set_flash('danger', 'That email address is already registered to another account.');
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        $upd = $pdo->prepare("UPDATE users SET full_name = ?, email = ?, phone = ? WHERE id = ?");
        $upd->execute([$fullName, $email, $phone, $userId]);

        $_SESSION['user_name'] = $fullName;
        $_SESSION['user_email'] = $email;

        set_flash('success', 'Your profile details were updated successfully.');
        redirect(base_url('my-bookings.php?tab=settings'));
        break;

    case 'change_password':
        if (!is_logged_in()) {
            redirect(base_url('login.php'));
        }
        $userId = (int)$_SESSION['user_id'];
        $pwWait = check_login_rate_limit('user_pass_change', (string)$userId, 5, 300);
        if ($pwWait > 0) {
            set_flash('danger', "Too many failed password attempts. Please wait {$pwWait} seconds.");
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        $currentPass = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        $uStmt = $pdo->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$userId]);
        $userRow = $uStmt->fetch();

        if (!$userRow || !password_verify($currentPass, $userRow['password'])) {
            record_failed_login_attempt('user_pass_change', (string)$userId, 5, 300);
            set_flash('danger', 'Your current password is incorrect.');
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        clear_login_rate_limit('user_pass_change', (string)$userId);

        if (strlen($newPass) < 6) {
            set_flash('danger', 'New password must be at least 6 characters long.');
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        if ($newPass !== $confirmPass) {
            set_flash('danger', 'New password and confirmation do not match.');
            redirect(base_url('my-bookings.php?tab=settings'));
        }

        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
        $upd = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
        $upd->execute([$newHash, $userId]);

        session_regenerate_id(true);
        set_flash('success', 'Your password has been updated securely.');
        redirect(base_url('my-bookings.php?tab=settings'));
        break;

    default:
        redirect(base_url('index.php'));
}

