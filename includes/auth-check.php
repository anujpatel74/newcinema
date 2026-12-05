<?php
/**
 * CINEMA BOOKING - User Authentication Middleware
 */

require_once __DIR__ . '/functions.php';

if (!is_logged_in()) {
    $_SESSION['redirect_after_login'] = sanitize_redirect_url($_SERVER['REQUEST_URI'] ?? '', base_url('index.php'));
    set_flash('warning', 'Please sign in or create an account to proceed with your booking.');
    redirect(base_url('login.php'));
}

// Verify account remains active (immediately invalidates banned/deleted accounts)
try {
    $pdoAuth = getDBConnection();
    $uStatusStmt = $pdoAuth->prepare("SELECT status FROM users WHERE id = ? LIMIT 1");
    $uStatusStmt->execute([(int)$_SESSION['user_id']]);
    $uStatus = $uStatusStmt->fetchColumn();
    if ($uStatus !== 'active') {
        logout_user();
        set_flash('danger', 'Your account is no longer active. Please contact support.');
        redirect(base_url('login.php'));
    }
} catch (Exception $e) {
    error_log('User session verification check failed: ' . $e->getMessage());
}

