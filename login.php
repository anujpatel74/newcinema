<?php
/**
 * CINEMA BOOKING - User Login Page
 */

require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect(base_url('index.php'));
}

$pageTitle = 'Sign In to Your Account';
$extraJs = '<script src="' . asset_url('js/validation.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<div class="container auth-wrapper">
    <div class="row justify-content-center w-100">
        <div class="col-md-6 col-lg-5 col-xl-4">
            <div class="auth-card">
                <div class="text-center mb-4">
                    <div class="mb-3">
                        <img src="<?= asset_url('images/cinema-logo.png') ?>" alt="CINEMA BOOKING" class="auth-logo-img">
                    </div>
                    <h2 class="text-white fw-bold mb-1" style="font-size: 1.45rem;">Welcome Back</h2>
                    <p class="text-secondary small">Sign in to manage passes and reserve seats</p>
                </div>

                <form action="<?= base_url('backend/auth-process.php') ?>" method="POST" id="loginForm">
                    <?= csrf_input() ?>
                    <input type="hidden" name="action" value="login">

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Email Address</label>
                        <input type="email" name="email" id="loginEmail" class="form-control cinematic-input" placeholder="name@example.com" required autocomplete="email">
                    </div>

                    <div class="mb-4">
                        <label class="form-label text-white small fw-bold">Password</label>
                        <input type="password" name="password" id="loginPassword" class="form-control cinematic-input" placeholder="••••••••" required autocomplete="current-password">
                    </div>

                    <button type="submit" class="btn btn-gold w-100 py-2 fw-bold mb-3">
                        Sign In
                    </button>
                </form>

                <?php if (!defined('APP_IS_PRODUCTION') || !APP_IS_PRODUCTION): ?>
                <div class="p-3 rounded-2 text-center mb-4 bg-surface border border-secondary border-opacity-25">
                    <span class="text-secondary fs-xs d-block mb-2">Quick Demo Customer Access (Localhost Only):</span>
                    <button type="button" class="btn btn-sm btn-outline-gold px-3 fs-xs" onclick="document.getElementById('loginEmail').value='john@example.com'; document.getElementById('loginPassword').value='User@123';">
                        <i class="bi bi-person-fill text-gold me-1"></i>Fill Demo User (john@example.com)
                    </button>
                </div>
                <?php endif; ?>

                <div class="text-center">
                    <p class="text-secondary small mb-0">
                        New to CINEMA BOOKING?
                        <a href="<?= base_url('register.php') ?>" class="text-gold-light fw-semibold ms-1">Create Account</a>
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
