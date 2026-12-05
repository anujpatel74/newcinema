<?php
/**
 * CINEMA BOOKING - Admin Authentication Middleware
 */

require_once __DIR__ . '/../../includes/functions.php';

if (!is_admin_logged_in()) {
    set_flash('warning', 'Please sign in with administrator credentials.');
    redirect(base_url('admin/login.php'));
}

// Verify admin account remains active and synchronize current RBAC role
try {
    $pdoAdminAuth = getDBConnection();
    $aStmt = $pdoAdminAuth->prepare("SELECT status, role FROM admins WHERE id = ? LIMIT 1");
    $aStmt->execute([(int)$_SESSION['admin_id']]);
    $aRow = $aStmt->fetch();
    if (!$aRow || $aRow['status'] !== 'active') {
        logout_admin();
        set_flash('danger', 'Administrator session revoked or inactive.');
        redirect(base_url('admin/login.php'));
    }
    $_SESSION['admin_role'] = $aRow['role'];
} catch (Exception $e) {
    error_log('Admin session verification check failed: ' . $e->getMessage());
}

