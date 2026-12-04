<?php
/**
 * CINEMA BOOKING - Digital Movie Ticket (Luxury Boarding Pass)
 * Includes QR verification reference, Print support, and high-DPI PNG Download.
 */

require_once __DIR__ . '/includes/auth-check.php';
require_once __DIR__ . '/backend/ticket-process.php';

$ref = trim($_GET['ref'] ?? '');
if (empty($ref)) {
    set_flash('danger', 'Booking reference is required.');
    redirect(base_url('my-bookings.php'));
}

$booking = get_booking_details_by_ref($ref);
if (!$booking) {
    set_flash('danger', 'Ticket not found.');
    redirect(base_url('my-bookings.php'));
}

if ($booking['user_id'] != $_SESSION['user_id'] && !is_admin_logged_in()) {
    set_flash('danger', 'Unauthorized ticket access.');
    redirect(base_url('my-bookings.php'));
}

$pageTitle = 'Digital Ticket - ' . $booking['booking_reference'];
$verifyQrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=140x140&data=' . urlencode(base_url('ticket.php?ref=' . $booking['booking_reference']));
$seatCodesStr = implode(', ', array_column($booking['seats'], 'seat_code'));
$paymentRefDisplay = $booking['razorpay_payment_id'] ?: ($booking['transaction_ref'] ?: 'N/A');
$isDemoMode = str_starts_with((string)($booking['transaction_ref'] ?? ''), 'DEMO-') || str_starts_with((string)($booking['razorpay_payment_id'] ?? ''), 'DEMO-');

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <!-- Top Actions Bar (Hidden in Print) -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print" style="max-width: 660px; margin-left: auto; margin-right: auto;">
        <a href="<?= base_url('my-bookings.php') ?>" class="btn btn-outline-gold btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to My Bookings
        </a>

        <div class="d-flex gap-2">
            <button type="button" id="btnDownloadTicket" class="btn btn-outline-gold btn-sm">
                <i class="bi bi-download me-1"></i>Download Pass
            </button>
            <button type="button" onclick="window.print()" class="btn btn-gold btn-sm">
                <i class="bi bi-printer-fill me-1"></i>Print Ticket
            </button>
        </div>
    </div>

    <!-- Digital Ticket Boarding Pass -->
    <div class="digital-ticket-container">
        <div class="cinema-ticket">
            <div class="ticket-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center gap-3">
                    <img src="<?= asset_url('images/cinema-logo.png') ?>" alt="CINEMA BOOKING" style="height: 40px; width: auto; object-fit: contain;">
                    <span class="fs-xs text-gold-light letter-spacing border-start border-secondary border-opacity-50 ps-3 d-none d-sm-inline">LUXURY ADMISSION PASS</span>
                </div>
                <div class="text-end">
                    <span class="badge-gold-soft px-3 py-1 fs-xs">
                        <?= htmlspecialchars($booking['screen_type']) ?>
                    </span>
                </div>
            </div>

            <div class="ticket-body">
                <div class="row g-3 align-items-center mb-3">
                    <div class="col-sm-3 col-4 text-center">
                        <img src="<?= movie_poster_url($booking['poster_url']) ?>" alt="<?= htmlspecialchars($booking['movie_title']) ?>" class="img-fluid rounded-2 shadow-sm" style="max-height: 145px; aspect-ratio: 2/3; object-fit: cover; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                    </div>
                    <div class="col-sm-9 col-8">
                        <span class="badge-gold-soft fs-xs mb-2"><?= htmlspecialchars($booking['certificate'] ?: 'UA') ?></span>
                        <h3 class="text-white fw-bold mb-1" style="font-size: 1.4rem;"><?= htmlspecialchars($booking['movie_title']) ?></h3>
                        <p class="text-secondary small mb-2"><?= htmlspecialchars($booking['language']) ?> &bull; <?= format_duration((int)$booking['duration_mins']) ?></p>
                        <div class="text-gold-light small fw-semibold">
                            <i class="bi bi-building me-1"></i><?= htmlspecialchars($booking['theatre_name']) ?>
                        </div>
                        <div class="text-secondary fs-xs">
                            <?= htmlspecialchars($booking['theatre_address']) ?>
                        </div>
                    </div>
                </div>

                <div class="ticket-tear-line">
                    <div class="tear-dots"></div>
                </div>

                <div class="row g-3 py-3">
                    <div class="col-6 col-md-3">
                        <span class="text-secondary fs-xs text-uppercase d-block">Show Date</span>
                        <strong class="text-white fs-6 num-font"><?= format_date($booking['show_date'], 'd M Y') ?></strong>
                        <div class="text-secondary fs-xs"><?= format_date($booking['show_date'], 'l') ?></div>
                    </div>

                    <div class="col-6 col-md-3">
                        <span class="text-secondary fs-xs text-uppercase d-block">Show Time</span>
                        <strong class="text-gold-light fs-6 num-font"><?= format_time($booking['show_time']) ?></strong>
                        <div class="text-secondary fs-xs">Doors open 15m prior</div>
                    </div>

                    <div class="col-6 col-md-3">
                        <span class="text-secondary fs-xs text-uppercase d-block">Auditorium</span>
                        <strong class="text-white fs-6"><?= htmlspecialchars($booking['screen_name']) ?></strong>
                    </div>

                    <div class="col-6 col-md-3">
                        <span class="text-secondary fs-xs text-uppercase d-block">Total Seats</span>
                        <strong class="text-white fs-6 num-font"><?= (int)$booking['total_seats'] ?> Seat(s)</strong>
                    </div>
                </div>

                <div class="p-3 rounded-2 mb-4 bg-surface border border-gold">
                    <span class="text-secondary fs-xs text-uppercase d-block mb-2">Reserved Seat Allocation</span>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($booking['seats'] as $st): ?>
                            <span class="badge-gold-soft px-3 py-2 fs-6 num-font">
                                Seat <?= htmlspecialchars($st['seat_code']) ?> <span class="fs-xs opacity-75">(<?= ucfirst($st['seat_type']) ?>)</span>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="row g-2 text-secondary fs-xs mb-3 align-items-center">
                    <div class="col-sm-6">
                        <span>Guest:</span> <strong class="text-white"><?= htmlspecialchars($booking['user_name']) ?></strong>
                    </div>
                    <div class="col-sm-6 text-sm-end">
                        <span>Payment:</span>
                        <strong class="text-gold-light text-uppercase num-font">
                            <?= htmlspecialchars($booking['payment_status']) ?> (<?= format_currency($booking['grand_total']) ?>)
                        </strong>
                    </div>
                    <div class="col-12 mt-2 d-flex flex-wrap gap-2">
                        <span class="badge-dark-clean fs-xs">
                            <i class="bi bi-credit-card text-gold me-1"></i><?= htmlspecialchars($booking['card_network'] ?: ucfirst($booking['payment_method'] ?? 'Razorpay')) ?>
                        </span>
                        <span class="badge <?= $isDemoMode ? 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50' : 'badge-dark-clean' ?> fs-xs font-monospace">
                            <i class="bi bi-<?= $isDemoMode ? 'exclamation-diamond text-warning' : 'shield-check text-success' ?> me-1"></i><?= $isDemoMode ? 'DEMO ONLY Ref:' : 'Razorpay Ref:' ?> <?= htmlspecialchars($paymentRefDisplay) ?>
                        </span>
                    </div>
                </div>

                <div class="ticket-barcode-wrap">
                    <div class="d-flex justify-content-center align-items-center gap-4">
                        <div style="height: 48px; width: 58%; background: repeating-linear-gradient(90deg, #E7D5A5 0px, #E7D5A5 3px, transparent 3px, transparent 6px, #E7D5A5 6px, #E7D5A5 10px, transparent 10px, transparent 12px); border-radius: 2px;"></div>
                        <div class="p-1 bg-white rounded">
                            <img id="ticketQrImg" crossorigin="anonymous" src="<?= $verifyQrUrl ?>" alt="Ticket QR Code" style="width: 58px; height: 58px; display: block;">
                        </div>
                    </div>
                    <div class="ticket-barcode-code"><?= htmlspecialchars($booking['booking_reference']) ?></div>
                    <span class="text-secondary fs-xs">Present this verified pass at the auditorium turnstile for contactless entry</span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Client-side High-DPI Digital Pass PNG Downloader -->
<script>
document.addEventListener('DOMContentLoaded', () => {
    const dlBtn = document.getElementById('btnDownloadTicket');
    if (!dlBtn) return;

    dlBtn.addEventListener('click', () => {
        const canvas = document.createElement('canvas');
        canvas.width = 960;
        canvas.height = 520;
        const ctx = canvas.getContext('2d');

        // Obsidian & Gold Pass Background
        ctx.fillStyle = '#090B10';
        ctx.fillRect(0, 0, canvas.width, canvas.height);

        ctx.fillStyle = '#171D28';
        ctx.fillRect(24, 24, 912, 472);

        ctx.strokeStyle = '#C9A45C';
        ctx.lineWidth = 2;
        ctx.strokeRect(24, 24, 912, 472);

        // Header Band
        ctx.fillStyle = '#121722';
        ctx.fillRect(26, 26, 908, 86);

        ctx.fillStyle = '#E7D5A5';
        ctx.font = '700 28px sans-serif';
        ctx.fillText('CINEMA BOOKING  •  DIGITAL PASS', 56, 78);

        ctx.fillStyle = '#C9A45C';
        ctx.font = '700 18px monospace';
        ctx.fillText('<?= addslashes($booking['booking_reference']) ?>', 710, 76);

        // Movie & Details
        ctx.fillStyle = '#F5F2EA';
        ctx.font = '700 32px sans-serif';
        ctx.fillText('<?= addslashes($booking['movie_title']) ?>', 56, 170);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 20px sans-serif';
        ctx.fillText('<?= addslashes($booking['theatre_name']) ?>  •  <?= addslashes($booking['screen_name']) ?>', 56, 208);

        ctx.fillStyle = '#E7D5A5';
        ctx.font = '600 22px monospace';
        ctx.fillText('<?= addslashes(format_date($booking['show_date'], 'D, d M Y') . '   |   ' . format_time($booking['show_time'])) ?>', 56, 258);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 18px sans-serif';
        ctx.fillText('SEATS RESERVED:', 56, 315);
        ctx.fillStyle = '#F5F2EA';
        ctx.font = '700 26px monospace';
        ctx.fillText('<?= addslashes($seatCodesStr) ?>', 56, 350);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 17px sans-serif';
        ctx.fillText('GUEST: <?= addslashes($booking['user_name']) ?>', 56, 412);
        ctx.fillText('PAYMENT REF: <?= addslashes($paymentRefDisplay) ?>   •   PAID: <?= addslashes(format_currency($booking['grand_total'])) ?>', 56, 444);

        const triggerDownload = () => {
            const link = document.createElement('a');
            link.download = 'CINEMA-PASS-<?= preg_replace('/[^A-Za-z0-9_-]/', '', $booking['booking_reference']) ?>.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
            if (typeof window.showCinemaToast === 'function') {
                window.showCinemaToast('Digital boarding pass downloaded!', 'success');
            }
        };

        const qrImg = document.getElementById('ticketQrImg');
        if (qrImg && qrImg.complete && qrImg.naturalWidth > 0) {
            try {
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(720, 290, 164, 164);
                ctx.drawImage(qrImg, 730, 300, 144, 144);
                triggerDownload();
            } catch (err) {
                triggerDownload();
            }
        } else {
            triggerDownload();
        }
    });

    <?php if (!empty($_GET['download']) && $_GET['download'] === '1'): ?>
    setTimeout(() => dlBtn.click(), 650);
    <?php endif; ?>
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
