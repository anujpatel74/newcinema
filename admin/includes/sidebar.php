<?php
/**
 * CINEMA BOOKING - Admin Collapsible Sidebar Navigation
 */
require_once __DIR__ . '/../../includes/functions.php';

$activeNav = basename($_SERVER['PHP_SELF']);
?>
<aside class="admin-sidebar">
    <div class="admin-sidebar-header d-flex align-items-center justify-content-between">
        <a href="<?= base_url('admin/index.php') ?>" class="text-decoration-none d-flex align-items-center gap-2">
            <img src="<?= asset_url('images/cinema-logo.png') ?>" alt="CINEMA BOOKING" class="admin-sidebar-logo-full">
            <img src="<?= asset_url('images/cinema-favicon.png') ?>" alt="CINEMA BOOKING" class="admin-sidebar-logo-mini mx-auto">
        </a>
        <button class="btn btn-sm btn-dark d-lg-none text-secondary" onclick="document.querySelector('.admin-sidebar').classList.remove('show')">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>

    <nav class="admin-nav">
        <div class="admin-nav-section-label">Overview</div>
        <a href="<?= base_url('admin/index.php') ?>" class="nav-link <?= $activeNav === 'index.php' ? 'active' : '' ?>" title="Dashboard">
            <i class="bi bi-speedometer2"></i><span class="sidebar-label">Dashboard</span>
        </a>

        <div class="admin-nav-section-label mt-3">Operations</div>
        <a href="<?= base_url('admin/movies.php') ?>" class="nav-link <?= $activeNav === 'movies.php' ? 'active' : '' ?>" title="Movies">
            <i class="bi bi-camera-reels"></i><span class="sidebar-label">Movies</span>
        </a>
        <a href="<?= base_url('admin/theatres.php') ?>" class="nav-link <?= $activeNav === 'theatres.php' ? 'active' : '' ?>" title="Theatres">
            <i class="bi bi-building"></i><span class="sidebar-label">Theatres</span>
        </a>
        <a href="<?= base_url('admin/screens.php') ?>" class="nav-link <?= $activeNav === 'screens.php' ? 'active' : '' ?>" title="Screens & Seats">
            <i class="bi bi-grid-3x3"></i><span class="sidebar-label">Screens &amp; Seats</span>
        </a>
        <a href="<?= base_url('admin/shows.php') ?>" class="nav-link <?= $activeNav === 'shows.php' ? 'active' : '' ?>" title="Showtimes">
            <i class="bi bi-calendar-event"></i><span class="sidebar-label">Showtimes</span>
        </a>

        <div class="admin-nav-section-label mt-3">Bookings &amp; Users</div>
        <a href="<?= base_url('admin/bookings.php') ?>" class="nav-link <?= $activeNav === 'bookings.php' ? 'active' : '' ?>" title="Bookings & Tickets">
            <i class="bi bi-ticket-perforated"></i><span class="sidebar-label">Bookings &amp; Tickets</span>
        </a>
        <?php if (has_admin_role(['superadmin', 'admin'])): ?>
        <a href="<?= base_url('admin/users.php') ?>" class="nav-link <?= $activeNav === 'users.php' ? 'active' : '' ?>" title="User Accounts">
            <i class="bi bi-people"></i><span class="sidebar-label">User Accounts</span>
        </a>
        <?php endif; ?>

        <div class="admin-nav-section-label mt-3">System</div>
        <a href="<?= base_url('admin/profile.php') ?>" class="nav-link <?= $activeNav === 'profile.php' ? 'active' : '' ?>" title="Security & Profile">
            <i class="bi bi-shield-lock"></i><span class="sidebar-label">Security &amp; Profile</span>
        </a>
        <a href="<?= base_url('index.php') ?>" target="_blank" class="nav-link" title="Customer Site">
            <i class="bi bi-box-arrow-up-right"></i><span class="sidebar-label">Customer Site</span>
        </a>
        <form action="<?= base_url('admin/logout.php') ?>" method="POST" class="m-0">
            <?= csrf_input() ?>
            <button type="submit" class="nav-link text-danger bg-transparent border-0 w-100 text-start" title="Sign Out">
                <i class="bi bi-box-arrow-right"></i><span class="sidebar-label">Sign Out</span>
            </button>
        </form>
    </nav>
</aside>
