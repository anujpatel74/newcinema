<?php
/**
 * CINEMA BOOKING - User Logout (CSRF-Protected POST)
 */

require_once __DIR__ . '/includes/functions.php';

if (!is_logged_in()) {
    redirect(base_url('index.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('danger', 'Invalid security token for sign out.');
        redirect(base_url('index.php'));
    }
    logout_user();
    set_flash('info', 'You have been safely signed out.');
    redirect(base_url('index.php'));
}

$pageTitle = 'Sign Out';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="p-4 rounded-3 bg-card-surface border border-gold text-center">
                <h4 class="text-white fw-bold mb-2">Confirm Sign Out</h4>
                <p class="text-secondary small mb-4">Sign out from your customer session securely?</p>
                <form method="POST" action="" class="d-flex justify-content-center gap-2">
                    <?= csrf_input() ?>
                    <a href="<?= base_url('index.php') ?>" class="btn btn-outline-gold btn-sm px-3">Cancel</a>
                    <button type="submit" class="btn btn-gold btn-sm px-4">Sign Out</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
