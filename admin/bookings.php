<?php
/**
 * CINEMA BOOKING - Admin Bookings Management
 */

require_once __DIR__ . '/includes/auth-check.php';
require_once __DIR__ . '/../includes/refund-service.php';

$adminTitle = 'View Bookings & Refunds';
$pdo = getDBConnection();

// Handle Admin Refund Retry / Sync Action (superadmin & admin roles only)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'retry_refund') {
    require_admin_role(['superadmin', 'admin']);
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('danger', 'Security token invalid.');
        redirect(base_url('admin/bookings.php'));
    }
    $refundRowId = (int)($_POST['refund_id'] ?? 0);
    if ($refundRowId <= 0) {
        set_flash('danger', 'Invalid refund record identifier.');
        redirect(base_url('admin/bookings.php'));
    }
    $rfOutcome = process_or_retry_razorpay_refund($pdo, $refundRowId);
    if ($rfOutcome['ok'] && $rfOutcome['state'] === 'processed') {
        set_flash('success', $rfOutcome['message']);
    } elseif ($rfOutcome['state'] === 'processing') {
        set_flash('info', $rfOutcome['message']);
    } elseif ($rfOutcome['state'] === 'refund_pending' || $rfOutcome['state'] === 'stale_claim') {
        set_flash('warning', $rfOutcome['message']);
    } else {
        set_flash('danger', 'Refund retry failed: ' . $rfOutcome['message']);
    }
    redirect(base_url('admin/bookings.php'));
}

// Fetch Pending / Failed Refunds recovery queue (if migration 007 applied)
$pendingRefunds = [];
try {
    $pendingRefunds = $pdo->query("
        SELECT pr.*, b.booking_reference, u.full_name AS customer_name, u.email AS customer_email
        FROM payment_refunds pr
        JOIN bookings b ON pr.booking_id = b.id
        JOIN users u ON b.user_id = u.id
        WHERE pr.refund_status IN ('refund_pending', 'failed', 'processing')
        ORDER BY pr.updated_at DESC
    ")->fetchAll();
} catch (Throwable $e) {
    $pendingRefunds = [];
}

$search = trim($_GET['q'] ?? '');

$sql = "
    SELECT b.*, u.full_name AS customer_name, u.email AS customer_email, u.phone AS customer_phone,
           s.show_date, s.show_time,
           m.title AS movie_title, t.name AS theatre_name, sc.screen_name,
           (SELECT GROUP_CONCAT(bs.seat_code SEPARATOR ', ') FROM booking_seats bs WHERE bs.booking_id = b.id) AS seat_codes,
           p.transaction_ref, p.razorpay_payment_id, p.payment_method, p.payment_status AS tx_payment_status,
           pr.refund_status AS pr_refund_status, pr.razorpay_refund_id AS pr_refund_id
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN shows s ON b.show_id = s.id
    JOIN movies m ON s.movie_id = m.id
    JOIN theatres t ON s.theatre_id = t.id
    JOIN screens sc ON s.screen_id = sc.id
    LEFT JOIN payments p ON p.id = (
        SELECT p2.id FROM payments p2
        WHERE p2.booking_id = b.id
        ORDER BY CASE WHEN p2.payment_status IN ('success', 'refund_pending', 'refunded') THEN 0 ELSE 1 END, p2.id DESC
        LIMIT 1
    )
    LEFT JOIN payment_refunds pr ON pr.payment_id = p.id
    WHERE 1=1
";
$params = [];

if (!empty($search)) {
    $sql .= " AND (b.booking_reference LIKE ? OR u.full_name LIKE ? OR u.email LIKE ? OR m.title LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$sql .= " ORDER BY b.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1">Customer Bookings</h2>
        <p class="text-secondary small mb-0">Total of <?= count($bookings) ?> ticket transactions recorded</p>
    </div>

    <div class="d-flex flex-wrap gap-2 align-items-center">
        <select class="form-select form-select-sm cinematic-input" style="width: 155px;" data-table-filter="#adminBookingsTable">
            <option value="">All Status</option>
            <option value="confirmed">Confirmed</option>
            <option value="pending">Pending</option>
            <option value="payment_failed">Payment Failed</option>
            <option value="expired">Hold Expired</option>
            <option value="cancelled">Cancelled</option>
        </select>

        <form class="d-flex" action="" method="GET">
            <div class="input-group input-group-sm">
                <input type="text" name="q" class="form-control cinematic-input" placeholder="Search ref, customer, movie..." value="<?= htmlspecialchars($search) ?>" data-table-search="#adminBookingsTable">
                <button class="btn btn-admin-gold" type="submit">
                    <i class="bi bi-search"></i>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Pending & Failed Refunds Recovery Queue -->
<div class="admin-card mb-4" id="pendingRefundsSection">
    <div class="admin-card-header d-flex justify-content-between align-items-center">
        <h5 class="text-white fw-bold m-0">
            <i class="bi bi-arrow-counterclockwise text-warning me-2"></i>Pending &amp; Failed Refunds
            <span class="badge <?= count($pendingRefunds) > 0 ? 'bg-warning text-dark' : 'bg-dark text-secondary border border-secondary' ?> ms-2"><?= count($pendingRefunds) ?></span>
        </h5>
        <span class="text-secondary fs-xs">Refunds remain <code>refund_pending</code> until Razorpay confirms <code>processed</code></span>
    </div>
    <div class="table-responsive">
        <table class="table admin-table mb-0" id="adminPendingRefundsTable">
            <thead>
                <tr>
                    <th>Booking Ref</th>
                    <th>Customer</th>
                    <th>Razorpay Payment / Refund ID</th>
                    <th>Amount</th>
                    <th>Attempts / Last Try</th>
                    <th>Status &amp; Failure Reason</th>
                    <th class="text-end">Recovery Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pendingRefunds)): ?>
                    <tr data-empty-row="1">
                        <td colspan="7" class="text-center py-3 text-secondary small">No pending or failed refunds right now.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pendingRefunds as $pr): ?>
                        <tr>
                            <td><strong class="text-white font-monospace"><?= htmlspecialchars($pr['booking_reference']) ?></strong><br><small class="text-secondary"><?= htmlspecialchars($pr['reason']) ?></small></td>
                            <td><div class="text-white"><?= htmlspecialchars($pr['customer_name']) ?></div><small class="text-secondary"><?= htmlspecialchars($pr['customer_email']) ?></small></td>
                            <td>
                                <span class="font-monospace text-light fs-xs d-block">Pay: <?= htmlspecialchars($pr['razorpay_payment_id'] ?: 'N/A') ?></span>
                                <?php if (!empty($pr['razorpay_refund_id'])): ?>
                                    <span class="font-monospace text-warning fs-xs d-block">Ref: <?= htmlspecialchars($pr['razorpay_refund_id']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><strong class="text-gold-light font-monospace"><?= format_currency($pr['refund_amount']) ?></strong></td>
                            <td>
                                <span class="badge bg-dark border border-secondary text-light"><?= (int)$pr['attempt_count'] ?> attempt(s)</span>
                                <?php if (!empty($pr['last_attempted_at'])): ?>
                                    <small class="text-secondary d-block fs-xs mt-1"><?= htmlspecialchars($pr['last_attempted_at']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($pr['refund_status'] === 'refund_pending'): ?>
                                    <span class="badge bg-warning bg-opacity-25 text-warning">Refund Pending</span>
                                <?php elseif ($pr['refund_status'] === 'processing'): ?>
                                    <span class="badge bg-info bg-opacity-25 text-info">Processing Refund</span>
                                <?php else: ?>
                                    <span class="badge bg-danger bg-opacity-25 text-danger">Retry Failed</span>
                                <?php endif; ?>
                                <?php if (!empty($pr['failure_reason'])): ?>
                                    <div class="text-secondary fs-xs mt-1" style="max-width: 260px;"><?= htmlspecialchars($pr['failure_reason']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if (has_admin_role(['superadmin', 'admin'])): ?>
                                    <form action="" method="POST" class="d-inline">
                                        <?= csrf_input() ?>
                                        <input type="hidden" name="action" value="retry_refund">
                                        <input type="hidden" name="refund_id" value="<?= (int)$pr['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning">
                                            <i class="bi bi-arrow-repeat me-1"></i>Retry / Sync
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-secondary fs-xs">Admin Role Required</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="admin-card">
    <div class="table-responsive">
        <table class="table admin-table admin-data-table" id="adminBookingsTable" data-page-size="10">
            <thead>
                <tr>
                    <th>Ref / Date</th>
                    <th>Customer</th>
                    <th>Movie & Theatre</th>
                    <th>Showtime</th>
                    <th>Seats</th>
                    <th>Grand Total</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($bookings)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-4 text-secondary">No customer bookings found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($bookings as $b): ?>
                        <tr data-filter-val="<?= htmlspecialchars($b['booking_status']) ?>">
                            <td>
                                <strong class="text-white font-monospace d-block"><?= htmlspecialchars($b['booking_reference']) ?></strong>
                                <small class="text-secondary"><?= format_date($b['created_at'], 'd M, H:i') ?></small>
                            </td>
                            <td>
                                <div class="text-white fw-bold"><?= htmlspecialchars($b['customer_name']) ?></div>
                                <small class="text-secondary"><?= htmlspecialchars($b['customer_email']) ?></small>
                            </td>
                            <td>
                                <strong class="text-white d-block"><?= htmlspecialchars($b['movie_title']) ?></strong>
                                <small class="text-secondary"><?= htmlspecialchars($b['theatre_name']) ?> &bull; <?= htmlspecialchars($b['screen_name']) ?></small>
                            </td>
                            <td>
                                <span class="text-light"><?= format_date($b['show_date'], 'D, d M') ?></span>
                                <div class="text-gold-light fw-bold fs-xs font-monospace"><?= format_time($b['show_time']) ?></div>
                            </td>
                            <td>
                                <span class="badge bg-dark border border-secondary text-light">
                                    <?= htmlspecialchars($b['seat_codes'] ?? 'None') ?>
                                </span>
                            </td>
                            <td>
                                <strong class="text-gold-light font-monospace"><?= format_currency($b['grand_total']) ?></strong>
                                <small class="text-secondary d-block fs-xs text-uppercase">
                                    <?= htmlspecialchars($b['payment_method'] ?? 'card') ?>
                                    <?php if (is_demo_payment($b)): ?>
                                        <span class="badge bg-warning bg-opacity-25 text-warning ms-1">DEMO ONLY</span>
                                    <?php elseif (!empty($b['razorpay_payment_id'])): ?>
                                        <span class="badge bg-info bg-opacity-25 text-info ms-1">Razorpay</span>
                                    <?php endif; ?>
                                </small>
                            </td>
                            <td>
                                <?php if ($b['booking_status'] === 'confirmed'): ?>
                                    <span class="badge bg-success bg-opacity-25 text-success">Confirmed</span>
                                <?php elseif ($b['booking_status'] === 'pending'): ?>
                                    <span class="badge bg-warning bg-opacity-25 text-warning">Pending</span>
                                <?php elseif ($b['booking_status'] === 'payment_failed'): ?>
                                    <span class="badge bg-danger bg-opacity-25 text-danger">Payment Failed</span>
                                <?php elseif ($b['booking_status'] === 'expired'): ?>
                                    <span class="badge bg-secondary bg-opacity-25 text-secondary">Hold Expired</span>
                                <?php else: ?>
                                    <span class="badge bg-danger bg-opacity-25 text-danger">Cancelled</span>
                                <?php endif; ?>
                                <?php if (($b['payment_status'] ?? '') === 'refund_pending'): ?>
                                    <span class="badge bg-warning bg-opacity-25 text-warning d-block mt-1">Refund Pending</span>
                                <?php elseif (($b['payment_status'] ?? '') === 'refunded'): ?>
                                    <span class="badge bg-info bg-opacity-25 text-info d-block mt-1">Refunded (Confirmed)</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <a href="<?= base_url('ticket.php?ref=' . urlencode($b['booking_reference'])) ?>" target="_blank" class="btn btn-sm btn-outline-info rounded-circle me-1" title="View Digital Ticket">
                                    <i class="bi bi-eye"></i>
                                </a>

                                <?php if ($b['booking_status'] === 'confirmed'): ?>
                                    <form action="<?= base_url('backend/ticket-process.php') ?>" method="POST" class="d-inline" onsubmit="return confirm('Cancel this booking and release the seats?');">
                                        <?= csrf_input() ?>
                                        <input type="hidden" name="action" value="cancel_booking">
                                        <input type="hidden" name="booking_reference" value="<?= htmlspecialchars($b['booking_reference']) ?>">
                                        <input type="hidden" name="redirect_to" value="<?= htmlspecialchars(base_url('admin/bookings.php')) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Cancel Booking">
                                            <i class="bi bi-x-circle"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>

