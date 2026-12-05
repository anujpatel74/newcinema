<?php
/**
 * CINEMA BOOKING - Admin Header Component
 * Luxury Cinematic Gold Admin Operations Shell
 */
require_once __DIR__ . '/../../includes/functions.php';

$adminTitle = isset($adminTitle) ? htmlspecialchars($adminTitle) . ' | Admin Portal' : 'Admin Portal - CINEMA BOOKING';
$currentAdmin = current_admin();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="<?= asset_url('images/cinema-favicon.png') ?>">
    <title><?= $adminTitle ?></title>

    <!-- Google Fonts: Plus Jakarta Sans, Space Grotesk, Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Plus+Jakarta+Sans:wght@600;700;800&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">

    <!-- Bootstrap 5.3.3 CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Admin Gold Theme CSS -->
    <link rel="stylesheet" href="<?= asset_url('css/admin.css') ?>">

    <!-- Chart.js for Dashboard Revenue & Booking Analytics -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
</head>
<body class="admin-body">
    <script>
        if (window.innerWidth >= 992 && localStorage.getItem('cinema_admin_sidebar_collapsed') === '1') {
            document.body.classList.add('sidebar-collapsed');
        }
    </script>

    <!-- Collapsible Sidebar -->
    <?php include __DIR__ . '/sidebar.php'; ?>

    <!-- Main Wrapper -->
    <div class="admin-main-wrapper">
        <!-- Top Navbar -->
        <header class="admin-topbar">
            <div class="d-flex align-items-center gap-3">
                <!-- Mobile Drawer Toggle -->
                <button class="btn btn-dark btn-sm d-lg-none border-secondary" type="button" onclick="document.querySelector('.admin-sidebar').classList.toggle('show')" aria-label="Open menu">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <!-- Desktop Sidebar Collapse Toggle -->
                <button class="btn btn-dark btn-sm d-none d-lg-inline-flex border-secondary text-gold-light" type="button" id="sidebarCollapseBtn" title="Toggle Sidebar">
                    <i class="bi bi-layout-sidebar"></i>
                </button>
                <h5 class="m-0 text-white fw-bold d-none d-sm-block" style="font-family: var(--font-display);">Cinema Operations Portal</h5>
            </div>

            <div class="d-flex align-items-center gap-3">
                <a href="<?= base_url('index.php') ?>" class="btn btn-sm btn-outline-light border-secondary rounded-pill px-3" target="_blank">
                    <i class="bi bi-box-arrow-up-right text-gold me-1"></i>View Live Site
                </a>

                <div class="dropdown">
                    <button class="btn btn-dark btn-sm rounded-pill border-secondary dropdown-toggle d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown">
                        <div class="rounded-circle d-flex align-items-center justify-content-center" style="width: 26px; height: 26px; background: linear-gradient(135deg, #D5B36D 0%, #B89146 100%); color: #090B10; font-size: 0.75rem; font-weight: 700;">
                            <?= strtoupper(substr($currentAdmin['full_name'] ?? 'A', 0, 1)) ?>
                        </div>
                        <span class="d-none d-md-inline small text-light"><?= htmlspecialchars($currentAdmin['full_name'] ?? 'Admin') ?></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-dark dropdown-menu-end shadow border-secondary">
                        <li class="px-3 py-2 border-bottom border-secondary border-opacity-25">
                            <strong class="d-block text-white"><?= htmlspecialchars($currentAdmin['full_name'] ?? 'Admin') ?></strong>
                            <small class="text-secondary d-block"><?= htmlspecialchars($currentAdmin['email'] ?? 'admin@cinemabooking.com') ?></small>
                            <span class="badge bg-dark border border-gold text-gold-light fs-xs mt-1 text-uppercase"><?= htmlspecialchars($currentAdmin['role'] ?? 'admin') ?></span>
                        </li>
                        <li>
                            <a class="dropdown-item py-2 text-light" href="<?= base_url('admin/profile.php') ?>">
                                <i class="bi bi-shield-lock me-2 text-gold"></i>Security &amp; Profile
                            </a>
                        </li>
                        <li>
                            <form action="<?= base_url('admin/logout.php') ?>" method="POST" class="m-0">
                                <?= csrf_input() ?>
                                <button type="submit" class="dropdown-item py-2 text-danger bg-transparent border-0 w-100 text-start">
                                    <i class="bi bi-box-arrow-right me-2"></i>Sign Out
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
        </header>

        <!-- Admin Content Container -->
        <main class="admin-content">
            <?= render_flash() ?>
