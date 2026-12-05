<?php
/**
 * CINEMA BOOKING - Admin Logout (CSRF-Protected POST)
 */

require_once __DIR__ . '/../includes/functions.php';

if (!is_admin_logged_in()) {
    redirect(base_url('admin/login.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('danger', 'Invalid security token for admin sign out.');
        redirect(base_url('admin/index.php'));
    }
    logout_admin();
    set_flash('info', 'Admin session terminated securely.');
    redirect(base_url('admin/login.php'));
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm Admin Sign Out - CINEMA BOOKING</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_url('css/admin.css') ?>">
</head>
<body class="bg-dark text-white d-flex align-items-center justify-content-center min-vh-100 p-3">
    <div class="p-4 rounded-3 border border-secondary bg-black text-center" style="max-width: 400px; width: 100%;">
        <h5 class="fw-bold mb-2">Confirm Admin Sign Out</h5>
        <p class="text-secondary small mb-4">Close the administrator portal session?</p>
        <form method="POST" action="" class="d-flex justify-content-center gap-2">
            <?= csrf_input() ?>
            <a href="<?= base_url('admin/index.php') ?>" class="btn btn-outline-light btn-sm px-3">Cancel</a>
            <button type="submit" class="btn btn-admin-gold btn-sm px-4">Sign Out</button>
        </form>
    </div>
</body>
</html>
