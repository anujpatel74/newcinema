<?php
require_once __DIR__ . '/includes/auth-check.php';
require_once __DIR__ . '/backend/ticket-process.php';

$ref = trim($_GET['ref'] ?? '');
if (empty($ref)) {
    set_flash('danger', 'Booking reference not provided.');
    redirect(base_url('my-bookings.php'));
}

$booking = get_booking_details_by_ref($ref);
if (!$booking) {
    set_flash('danger', 'Booking not found.');
    redirect(base_url('my-bookings.php'));
}

if ($booking['user_id'] != $_SESSION['user_id'] && !is_admin_logged_in()) {
    set_flash('danger', 'Unauthorized booking access.');
    redirect(base_url('my-bookings.php'));
}

$pageTitle = 'Booking Confirmed - ' . $booking['booking_reference'];
$paymentRefDisplay = $booking['razorpay_payment_id'] ?: ($booking['transaction_ref'] ?: 'N/A');
$isDemoMode = is_demo_payment($booking);
$emailNotice = null;
if (!empty($_SESSION['last_email_status']) && ($_SESSION['last_email_status']['ref'] ?? '') === $booking['booking_reference']) {
    $emailNotice = $_SESSION['last_email_status'];
    unset($_SESSION['last_email_status']);
}

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="p-4 p-md-5 rounded-3 text-center bg-card-surface border border-gold" style="box-shadow: 0 20px 50px rgba(0, 0, 0, 0.55);">
                <div class="mb-3">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 72px; height: 72px; background: var(--accent-subtle); border: 2px solid var(--accent); color: var(--accent-light); font-size: 2.2rem;">
                        <i class="bi bi-check-lg"></i>
                    </div>
                </div>

                <span class="badge-gold-soft px-3 py-1 fs-xs text-uppercase letter-spacing mb-2">
                    <?php if ($isDemoMode): ?>
                        <i class="bi bi-exclamation-diamond me-1"></i>DEMO ONLY &middot; Simulated Booking Confirmed
                    <?php else: ?>
                        <i class="bi bi-shield-check me-1"></i>Verified Razorpay Payment &middot; Confirmed
                    <?php endif; ?>
                </span>
                <h1 class="text-white fw-bold mb-2">Booking Confirmed</h1>
                <p class="text-secondary small mb-3">Your digital boarding pass is active and ready for auditorium check-in.</p>

                <?php if (!empty($emailNotice['sent']) && !empty($booking['user_email'])): ?>
                    <div class="alert alert-success border border-success border-opacity-50 fs-xs d-inline-block py-1 px-3 mb-3">
                        <i class="bi bi-envelope-check me-1"></i>Confirmation emailed via SMTP to <?= htmlspecialchars($booking['user_email']) ?>
                    </div>
                <?php endif; ?>

                <div class="p-3 rounded-2 mb-4 d-inline-block mx-auto bg-surface border border-gold">
                    <span class="text-secondary fs-xs text-uppercase d-block">Booking Reference</span>
                    <span class="text-gold-light font-monospace fs-4 fw-bold letter-spacing"><?= htmlspecialchars($booking['booking_reference']) ?></span>
                </div>

                <div class="p-4 rounded-2 text-start mb-4 bg-surface border border-secondary border-opacity-25">
                    <div class="row g-3 align-items-center">
                        <div class="col-md-3 text-center text-md-start">
                            <img src="<?= movie_poster_url($booking['poster_url']) ?>" alt="<?= htmlspecialchars($booking['movie_title']) ?>" style="width: 105px; height: 152px; aspect-ratio: 2/3; object-fit: cover; border-radius: 8px; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                        </div>
                        <div class="col-md-9">
                            <h4 class="text-white fw-bold mb-1"><?= htmlspecialchars($booking['movie_title']) ?></h4>
                            <div class="text-secondary small mb-3 d-flex align-items-center gap-2 flex-wrap">
                                <span class="badge-gold-soft"><?= htmlspecialchars($booking['certificate'] ?: 'UA') ?></span>
                                <span class="badge-dark-clean"><?= htmlspecialchars($booking['screen_type']) ?></span>
                                <span><?= format_duration((int)$booking['duration_mins']) ?></span>
                            </div>

                            <div class="row g-2 small">
                                <div class="col-sm-6 text-secondary">
                                    <i class="bi bi-building text-gold me-1"></i><strong>Cinema:</strong><br>
                                    <span class="text-white"><?= htmlspecialchars($booking['theatre_name']) ?></span>
                                </div>
                                <div class="col-sm-6 text-secondary">
                                    <i class="bi bi-calendar3 text-gold me-1"></i><strong>Show Date &amp; Time:</strong><br>
                                    <span class="text-white"><?= format_date($booking['show_date'], 'D, d M Y') ?> at <?= format_time($booking['show_time']) ?></span>
                                </div>
                                <div class="col-sm-6 text-secondary mt-2">
                                    <i class="bi bi-person-badge text-gold me-1"></i><strong>Customer Details:</strong><br>
                                    <span class="text-white"><?= htmlspecialchars($booking['user_name']) ?></span>
                                    <div class="fs-xs text-secondary"><?= htmlspecialchars($booking['user_email'] ?? '') ?><?= !empty($booking['user_phone']) ? ' &bull; ' . htmlspecialchars($booking['user_phone']) : '' ?></div>
                                </div>
                                <div class="col-sm-6 text-secondary mt-2">
                                    <i class="bi bi-ticket-perforated text-gold me-1"></i><strong>Seats (<?= (int)$booking['total_seats'] ?>):</strong><br>
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        <?php foreach ($booking['seats'] as $st): ?>
                                            <span class="badge-gold-soft"><?= htmlspecialchars($st['seat_code']) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="col-sm-6 text-secondary mt-2">
                                    <i class="bi bi-credit-card text-gold me-1"></i><strong>Total Paid &amp; Status:</strong><br>
                                    <div class="d-flex align-items-center gap-2 flex-wrap mt-1">
                                        <span class="text-gold-light fw-bold fs-6 num-font"><?= format_currency($booking['grand_total']) ?></span>
                                        <?php
                                            $confPaySt = (string)($booking['payment_status'] ?? 'paid');
                                            $confPayBadge = $confPaySt === 'refund_pending' ? 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50' : ($isDemoMode ? 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50' : 'bg-success bg-opacity-25 text-success border border-success border-opacity-25');
                                            $confPayText = $confPaySt === 'refund_pending' ? 'REFUND PENDING' : ($confPaySt === 'refunded' ? 'REFUNDED (CONFIRMED)' : strtoupper($confPaySt) . ($isDemoMode ? ' (DEMO ONLY)' : ' (VERIFIED)'));
                                        ?>
                                        <span class="badge <?= htmlspecialchars($confPayBadge) ?> fs-xs">
                                            <?= htmlspecialchars($confPayText) ?>
                                        </span>
                                    </div>
                                    <div class="fs-xs text-secondary font-monospace mt-1">
                                        Ref: <?= htmlspecialchars($paymentRefDisplay) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-center gap-3">
                    <a href="<?= base_url('backend/ticket-pdf.php?ref=' . urlencode($booking['booking_reference'])) ?>" class="btn btn-gold px-4 py-2">
                        <i class="bi bi-file-earmark-pdf-fill"></i> Download PDF Ticket
                    </a>
                    <a href="<?= base_url('ticket.php?ref=' . urlencode($booking['booking_reference'])) ?>" class="btn btn-outline-gold px-4 py-2">
                        <i class="bi bi-qr-code"></i> View &amp; Print Pass
                    </a>
                    <a href="<?= base_url('my-bookings.php') ?>" class="btn btn-outline-gold px-4 py-2">
                        <i class="bi bi-clock-history"></i> My Bookings
                    </a>
                    <a href="<?= base_url('index.php') ?>" class="btn btn-outline-gold px-4 py-2">
                        <i class="bi bi-house"></i> Return Home
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
