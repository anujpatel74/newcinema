<?php
/**
 * CINEMA BOOKING - Customer Dashboard
 * Includes Profile overview, Upcoming bookings, Booking History, Cancelled bookings,
 * Booking Details modal, Download Ticket, Cancellation, and Account Settings.
 */

require_once __DIR__ . '/includes/auth-check.php';

$pageTitle = 'My Bookings & Account';
$pdo = getDBConnection();
$userId = (int)$_SESSION['user_id'];

$userStmt = $pdo->prepare("SELECT id, full_name, email, phone, status, created_at FROM users WHERE id = ? LIMIT 1");
$userStmt->execute([$userId]);
$userRecord = $userStmt->fetch() ?: current_user();

$stmt = $pdo->prepare("
    SELECT b.*,
           s.show_date, s.show_time,
           m.id AS movie_id, m.title AS movie_title, m.poster_url, m.certificate, m.duration_mins, m.language,
           t.name AS theatre_name, t.address AS theatre_address,
           sc.screen_name, sc.screen_type,
           (SELECT GROUP_CONCAT(bs.seat_code ORDER BY bs.seat_code SEPARATOR ', ') 
            FROM booking_seats bs WHERE bs.booking_id = b.id) AS seat_codes,
           p.transaction_ref, p.razorpay_payment_id, p.payment_method, p.card_network
    FROM bookings b
    JOIN shows s ON b.show_id = s.id
    JOIN movies m ON s.movie_id = m.id
    JOIN theatres t ON s.theatre_id = t.id
    JOIN screens sc ON s.screen_id = sc.id
    LEFT JOIN payments p ON p.booking_id = b.id
    WHERE b.user_id = ?
    ORDER BY b.created_at DESC
");
$stmt->execute([$userId]);
$bookings = $stmt->fetchAll();

$nowTs = time();
$upcomingCount = 0;
$cancelledCount = 0;
$historyCount = count($bookings);

foreach ($bookings as $bk) {
    $showTs = strtotime($bk['show_date'] . ' ' . $bk['show_time']);
    if ($bk['booking_status'] === 'cancelled') {
        $cancelledCount++;
    }
    if ($showTs >= $nowTs && in_array($bk['booking_status'], ['confirmed', 'pending'], true)) {
        $upcomingCount++;
    }
}

$activeTab = $_GET['tab'] ?? 'history';
if (!in_array($activeTab, ['upcoming', 'history', 'cancelled', 'settings'], true)) {
    $activeTab = 'history';
}

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <!-- Customer Profile Banner -->
    <div class="p-4 rounded-3 mb-4 bg-card-surface border border-secondary border-opacity-25">
        <div class="row align-items-center g-3">
            <div class="col-md-7 d-flex align-items-center gap-3">
                <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold flex-shrink-0" style="width: 58px; height: 58px; background: linear-gradient(135deg, #E5C77E 0%, #C69B45 100%); color: #080808; font-size: 1.35rem;">
                    <?= strtoupper(substr($userRecord['full_name'] ?? 'U', 0, 1)) ?>
                </div>
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge-gold-soft fs-xs">Member Account</span>
                        <?php if (!empty($userRecord['created_at'])): ?>
                            <span class="text-secondary fs-xs">Joined <?= format_date($userRecord['created_at'], 'M Y') ?></span>
                        <?php endif; ?>
                    </div>
                    <h1 class="h4 text-white fw-bold mb-0"><?= htmlspecialchars($userRecord['full_name'] ?? 'Guest') ?></h1>
                    <div class="text-secondary small">
                        <?= htmlspecialchars($userRecord['email'] ?? '') ?>
                        <?php if (!empty($userRecord['phone'])): ?>
                            &bull; <?= htmlspecialchars($userRecord['phone']) ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-md-5 d-flex justify-content-md-end gap-2 gap-sm-3 flex-wrap align-items-center">
                <div class="text-center px-3 py-2 rounded-2 bg-surface border border-secondary border-opacity-25">
                    <div class="text-gold-light fw-bold num-font fs-5"><?= $upcomingCount ?></div>
                    <div class="text-secondary fs-xs">Upcoming</div>
                </div>
                <div class="text-center px-3 py-2 rounded-2 bg-surface border border-secondary border-opacity-25">
                    <div class="text-white fw-bold num-font fs-5"><?= $historyCount ?></div>
                    <div class="text-secondary fs-xs">Total</div>
                </div>
                <div class="text-center px-3 py-2 rounded-2 bg-surface border border-secondary border-opacity-25">
                    <div class="text-secondary fw-bold num-font fs-5"><?= $cancelledCount ?></div>
                    <div class="text-secondary fs-xs">Cancelled</div>
                </div>
                <a href="<?= base_url('movies.php') ?>" class="btn btn-gold btn-sm">
                    <i class="bi bi-plus-circle"></i> Book Tickets
                </a>
            </div>
        </div>
    </div>

    <!-- Dashboard Tabs: Upcoming / Booking History / Cancelled / Account Settings -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div class="filter-segmented-rail" role="tablist">
            <button type="button" class="filter-seg-btn booking-tab-btn <?= $activeTab === 'upcoming' ? 'active' : '' ?>" data-booking-tab="upcoming">
                Upcoming (<?= $upcomingCount ?>)
            </button>
            <button type="button" class="filter-seg-btn booking-tab-btn <?= $activeTab === 'history' ? 'active' : '' ?>" data-booking-tab="history">
                Booking History (<?= $historyCount ?>)
            </button>
            <button type="button" class="filter-seg-btn booking-tab-btn <?= $activeTab === 'cancelled' ? 'active' : '' ?>" data-booking-tab="cancelled">
                Cancelled (<?= $cancelledCount ?>)
            </button>
            <button type="button" class="filter-seg-btn booking-tab-btn <?= $activeTab === 'settings' ? 'active' : '' ?>" data-booking-tab="settings">
                <i class="bi bi-gear me-1 text-gold"></i>Account Settings
            </button>
        </div>
    </div>

    <!-- Bookings List Panel -->
    <div id="bookingsPanel" class="<?= $activeTab === 'settings' ? 'd-none' : '' ?>">
        <?php if (empty($bookings)): ?>
            <div class="p-5 text-center my-5 rounded-3 bg-card-surface border border-secondary border-opacity-25">
                <div class="fs-1 text-gold mb-3"><i class="bi bi-ticket-perforated"></i></div>
                <h4 class="text-white fw-semibold">No Bookings Found</h4>
                <p class="text-secondary small mb-4">You have not reserved any seats yet. Explore movies currently in theatres.</p>
                <a href="<?= base_url('movies.php') ?>" class="btn btn-gold px-4">Explore Now Showing</a>
            </div>
        <?php else: ?>
            <div class="d-flex flex-column gap-3" id="myBookingsList">
                <?php foreach ($bookings as $b): ?>
                    <?php
                        $isConfirmed = ($b['booking_status'] === 'confirmed');
                        $isCancelled = ($b['booking_status'] === 'cancelled');
                        $showDateTime = strtotime($b['show_date'] . ' ' . $b['show_time']);
                        $isUpcoming = ($showDateTime >= $nowTs && in_array($b['booking_status'], ['confirmed', 'pending'], true));
                        $isDemoTxn = str_starts_with((string)($b['transaction_ref'] ?? ''), 'DEMO-') || str_starts_with((string)($b['razorpay_payment_id'] ?? ''), 'DEMO-');
                        $payStatusLabel = strtoupper((string)($b['payment_status'] ?? 'pending')) . ($isDemoTxn ? ' · DEMO ONLY' : ($isConfirmed ? ' · VERIFIED' : ''));

                        $detailPayload = [
                            'reference'     => $b['booking_reference'],
                            'movie_title'   => $b['movie_title'],
                            'theatre_name'  => $b['theatre_name'],
                            'theatre_addr'  => $b['theatre_address'],
                            'screen'        => $b['screen_name'] . ' (' . $b['screen_type'] . ')',
                            'show_datetime' => format_date($b['show_date'], 'D, d M Y') . ' at ' . format_time($b['show_time']),
                            'seats'         => $b['seat_codes'] ?: 'Released / N/A',
                            'subtotal'      => format_currency($b['subtotal']),
                            'fee'           => format_currency($b['convenience_fee']),
                            'tax'           => format_currency($b['tax_amount']),
                            'grand_total'   => format_currency($b['grand_total']),
                            'status'        => ucfirst(str_replace('_', ' ', $b['booking_status'])) . ' (' . $payStatusLabel . ')',
                            'payment_ref'   => $b['razorpay_payment_id'] ?: ($b['transaction_ref'] ?: 'N/A'),
                            'payment_via'   => $b['card_network'] ?: ucfirst($b['payment_method'] ?? 'Razorpay')
                        ];
                    ?>
                    <div class="p-4 rounded-3 bg-card-surface border border-secondary border-opacity-25 booking-history-card"
                         data-is-upcoming="<?= $isUpcoming ? '1' : '0' ?>"
                         data-is-cancelled="<?= $isCancelled ? '1' : '0' ?>">
                        <div class="row align-items-center g-3">
                            <div class="col-md-2 col-sm-3 text-center text-sm-start">
                                <img src="<?= movie_poster_url($b['poster_url']) ?>" alt="<?= htmlspecialchars($b['movie_title']) ?>" class="img-fluid rounded-2" style="max-height: 125px; aspect-ratio: 2/3; object-fit: cover; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                            </div>

                            <div class="col-md-7 col-sm-9">
                                <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
                                    <span class="badge-dark-clean font-monospace"><?= htmlspecialchars($b['booking_reference']) ?></span>
                                    <?php if ($b['booking_status'] === 'confirmed'): ?>
                                        <span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-25">Confirmed</span>
                                    <?php elseif ($b['booking_status'] === 'pending'): ?>
                                        <span class="badge-gold-soft">Payment Pending</span>
                                    <?php elseif ($b['booking_status'] === 'payment_failed'): ?>
                                        <span class="badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-25">Payment Failed</span>
                                    <?php elseif ($b['booking_status'] === 'expired'): ?>
                                        <span class="badge-dark-clean">Hold Expired</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-25">Cancelled</span>
                                    <?php endif; ?>
                                    <?php if ($isDemoTxn): ?>
                                        <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50 fs-xs">DEMO ONLY</span>
                                    <?php elseif (!empty($b['razorpay_payment_id'])): ?>
                                        <span class="badge-gold-soft fs-xs"><i class="bi bi-shield-check me-1"></i>Razorpay Verified</span>
                                    <?php endif; ?>
                                </div>

                                <h4 class="text-white fw-bold mb-1" style="font-size: 1.15rem;"><?= htmlspecialchars($b['movie_title']) ?></h4>
                                <div class="text-secondary small mb-2">
                                    <i class="bi bi-building me-1 text-gold"></i><?= htmlspecialchars($b['theatre_name']) ?> &bull;
                                    <span class="text-light"><?= htmlspecialchars($b['screen_name']) ?></span>
                                </div>

                                <div class="d-flex flex-wrap gap-3 text-secondary small">
                                    <span><i class="bi bi-calendar3 me-1 text-gold"></i><?= format_date($b['show_date'], 'D, d M Y') ?></span>
                                    <span><i class="bi bi-clock me-1 text-gold"></i><?= format_time($b['show_time']) ?></span>
                                    <span><i class="bi bi-ticket-perforated me-1 text-gold"></i>Seats: <strong class="text-white num-font"><?= htmlspecialchars($b['seat_codes'] ?? 'Released') ?></strong></span>
                                    <span><i class="bi bi-currency-rupee me-1 text-gold"></i>Total: <strong class="text-gold-light num-font"><?= format_currency($b['grand_total']) ?></strong></span>
                                </div>
                            </div>

                            <div class="col-md-3 text-md-end text-start pt-2 pt-md-0 border-top border-md-top-0 border-secondary border-opacity-25">
                                <div class="d-flex flex-md-column gap-2 justify-content-md-end justify-content-start">
                                    <?php if ($isConfirmed): ?>
                                        <a href="<?= base_url('ticket.php?ref=' . urlencode($b['booking_reference']) . '&download=1') ?>" class="btn btn-sm btn-gold px-3">
                                            <i class="bi bi-download me-1"></i>Download Ticket
                                        </a>
                                        <a href="<?= base_url('ticket.php?ref=' . urlencode($b['booking_reference'])) ?>" class="btn btn-sm btn-outline-gold px-3">
                                            <i class="bi bi-qr-code me-1"></i>View Pass
                                        </a>
                                    <?php endif; ?>

                                    <button type="button" class="btn btn-sm btn-outline-gold px-3 btn-view-booking-detail" data-booking='<?= htmlspecialchars(json_encode($detailPayload), ENT_QUOTES, 'UTF-8') ?>'>
                                        <i class="bi bi-receipt me-1"></i>Booking Details
                                    </button>

                                    <?php if ($isConfirmed && $showDateTime >= $nowTs): ?>
                                        <form action="<?= base_url('backend/ticket-process.php') ?>" method="POST" onsubmit="return confirm('Cancel booking #<?= htmlspecialchars($b['booking_reference']) ?> and release these seats?');">
                                            <?= csrf_input() ?>
                                            <input type="hidden" name="action" value="cancel_booking">
                                            <input type="hidden" name="booking_reference" value="<?= htmlspecialchars($b['booking_reference']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger w-100 px-3">
                                                <i class="bi bi-x-circle me-1"></i>Cancel Booking
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div id="bookingsTabEmpty" class="p-5 text-center my-4 rounded-3 bg-card-surface border border-secondary border-opacity-25 d-none">
                <i class="bi bi-calendar-check fs-2 text-gold mb-2 d-block"></i>
                <h5 class="text-white fw-semibold">No Bookings in This Category</h5>
                <p class="text-secondary small mb-0">Switch tabs above to browse your other reservations.</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- Account Settings Panel -->
    <div id="settingsPanel" class="<?= $activeTab === 'settings' ? '' : 'd-none' ?>">
        <div class="row g-4">
            <div class="col-lg-6">
                <div class="p-4 rounded-3 bg-card-surface border border-secondary border-opacity-25 h-100">
                    <h5 class="text-white fw-bold mb-1"><i class="bi bi-person-gear text-gold me-2"></i>Profile Settings</h5>
                    <p class="text-secondary small mb-4">Keep your passenger name, email, and mobile contact updated</p>

                    <form action="<?= base_url('backend/auth-process.php') ?>" method="POST">
                        <?= csrf_input() ?>
                        <input type="hidden" name="action" value="update_profile">

                        <div class="mb-3">
                            <label class="form-label text-white small fw-bold">Full Name</label>
                            <input type="text" name="full_name" class="form-control cinematic-input" value="<?= htmlspecialchars($userRecord['full_name'] ?? '') ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label text-white small fw-bold">Email Address</label>
                            <input type="email" name="email" class="form-control cinematic-input" value="<?= htmlspecialchars($userRecord['email'] ?? '') ?>" required>
                        </div>

                        <div class="mb-4">
                            <label class="form-label text-white small fw-bold">Phone Number</label>
                            <input type="tel" name="phone" class="form-control cinematic-input" value="<?= htmlspecialchars($userRecord['phone'] ?? '') ?>" placeholder="+91 9876543210">
                        </div>

                        <button type="submit" class="btn btn-gold px-4">
                            <i class="bi bi-check2-circle me-1"></i>Save Profile
                        </button>
                    </form>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="p-4 rounded-3 bg-card-surface border border-secondary border-opacity-25 h-100">
                    <h5 class="text-white fw-bold mb-1"><i class="bi bi-shield-lock text-gold me-2"></i>Security &amp; Password</h5>
                    <p class="text-secondary small mb-4">Change your password to keep your ticket passes protected</p>

                    <form action="<?= base_url('backend/auth-process.php') ?>" method="POST">
                        <?= csrf_input() ?>
                        <input type="hidden" name="action" value="change_password">

                        <div class="mb-3">
                            <label class="form-label text-white small fw-bold">Current Password</label>
                            <input type="password" name="current_password" class="form-control cinematic-input" required autocomplete="current-password">
                        </div>

                        <div class="mb-3">
                            <label class="form-label text-white small fw-bold">New Password</label>
                            <input type="password" name="new_password" class="form-control cinematic-input" minlength="6" required autocomplete="new-password">
                        </div>

                        <div class="mb-4">
                            <label class="form-label text-white small fw-bold">Confirm New Password</label>
                            <input type="password" name="confirm_password" class="form-control cinematic-input" minlength="6" required autocomplete="new-password">
                        </div>

                        <button type="submit" class="btn btn-outline-gold px-4">
                            <i class="bi bi-key-fill text-gold me-1"></i>Update Password
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Booking Details Modal -->
<div class="modal fade" id="bookingDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-surface border border-gold">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white fw-bold"><i class="bi bi-receipt text-gold me-2"></i>Booking Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom border-secondary border-opacity-25">
                    <span class="text-secondary small">Booking Reference</span>
                    <strong class="text-gold-light font-monospace" id="mdRef">-</strong>
                </div>
                <h5 class="text-white fw-bold mb-1" id="mdMovie">-</h5>
                <div class="text-secondary small mb-3" id="mdTheatre">-</div>

                <div class="p-3 rounded-2 bg-card-surface border border-secondary border-opacity-25 small mb-3">
                    <div class="d-flex justify-content-between mb-1"><span class="text-secondary">Showtime:</span><strong class="text-white" id="mdShowtime">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-secondary">Screen:</span><span class="text-light" id="mdScreen">-</span></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-secondary">Seats:</span><strong class="text-gold-light font-monospace" id="mdSeats">-</strong></div>
                    <div class="d-flex justify-content-between"><span class="text-secondary">Status:</span><strong class="text-white" id="mdStatus">-</strong></div>
                </div>

                <div class="p-3 rounded-2 bg-card-surface border border-secondary border-opacity-25 small">
                    <div class="d-flex justify-content-between text-secondary mb-1"><span>Ticket Subtotal:</span><span class="text-white num-font" id="mdSubtotal">-</span></div>
                    <div class="d-flex justify-content-between text-secondary mb-1"><span>Convenience Fee:</span><span class="text-white num-font" id="mdFee">-</span></div>
                    <div class="d-flex justify-content-between text-secondary mb-2"><span>GST (18%):</span><span class="text-white num-font" id="mdTax">-</span></div>
                    <div class="d-flex justify-content-between fw-bold border-top border-secondary border-opacity-25 pt-2 mb-2">
                        <span class="text-white">Total Paid:</span><span class="text-gold-light num-font" id="mdTotal">-</span>
                    </div>
                    <div class="d-flex justify-content-between fs-xs text-secondary">
                        <span>Payment Ref (<span id="mdVia">-</span>):</span>
                        <span class="font-monospace text-light" id="mdPayRef">-</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabBtns = document.querySelectorAll('.booking-tab-btn');
    const cards = document.querySelectorAll('.booking-history-card');
    const emptyBox = document.getElementById('bookingsTabEmpty');
    const bookingsPanel = document.getElementById('bookingsPanel');
    const settingsPanel = document.getElementById('settingsPanel');

    function switchTab(tab) {
        tabBtns.forEach(b => b.classList.toggle('active', b.getAttribute('data-booking-tab') === tab));

        if (tab === 'settings') {
            if (bookingsPanel) bookingsPanel.classList.add('d-none');
            if (settingsPanel) settingsPanel.classList.remove('d-none');
            return;
        }

        if (settingsPanel) settingsPanel.classList.add('d-none');
        if (bookingsPanel) bookingsPanel.classList.remove('d-none');

        let count = 0;
        cards.forEach(card => {
            const isUp = card.getAttribute('data-is-upcoming') === '1';
            const isCan = card.getAttribute('data-is-cancelled') === '1';
            let show = false;
            if (tab === 'history') show = true;
            else if (tab === 'upcoming') show = isUp;
            else if (tab === 'cancelled') show = isCan;

            card.style.display = show ? '' : 'none';
            if (show) count++;
        });

        if (emptyBox) emptyBox.classList.toggle('d-none', count > 0);
    }

    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            switchTab(btn.getAttribute('data-booking-tab'));
        });
    });

    // Apply initial tab filtering on load
    const initialTab = '<?= htmlspecialchars($activeTab) ?>';
    switchTab(initialTab);

    // Booking Details modal
    const detailModalEl = document.getElementById('bookingDetailModal');
    const detailModal = detailModalEl ? new bootstrap.Modal(detailModalEl) : null;
    document.querySelectorAll('.btn-view-booking-detail').forEach(btn => {
        btn.addEventListener('click', () => {
            const d = JSON.parse(btn.getAttribute('data-booking') || '{}');
            document.getElementById('mdRef').textContent = d.reference || '-';
            document.getElementById('mdMovie').textContent = d.movie_title || '-';
            document.getElementById('mdTheatre').textContent = (d.theatre_name || '') + (d.theatre_addr ? ' — ' + d.theatre_addr : '');
            document.getElementById('mdShowtime').textContent = d.show_datetime || '-';
            document.getElementById('mdScreen').textContent = d.screen || '-';
            document.getElementById('mdSeats').textContent = d.seats || '-';
            document.getElementById('mdStatus').textContent = d.status || '-';
            document.getElementById('mdSubtotal').textContent = d.subtotal || '-';
            document.getElementById('mdFee').textContent = d.fee || '-';
            document.getElementById('mdTax').textContent = d.tax || '-';
            document.getElementById('mdTotal').textContent = d.grand_total || '-';
            document.getElementById('mdVia').textContent = d.payment_via || '-';
            document.getElementById('mdPayRef').textContent = d.payment_ref || '-';
            if (detailModal) detailModal.show();
        });
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
