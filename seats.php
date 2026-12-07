<?php
/**
 * CINEMA BOOKING - Interactive Seat Layout & Real-Time Selection
 * Luxury Cinematic Gold Seating Experience with Server-Side Locking
 */

require_once __DIR__ . '/includes/functions.php';

$showId = isset($_GET['show_id']) ? (int)$_GET['show_id'] : 0;
if ($showId <= 0) {
    set_flash('danger', 'Invalid showtime selection.');
    redirect(base_url('movies.php'));
}

$pdo = getDBConnection();

// Clean expired pending holds before rendering seat map
release_expired_booking_holds($pdo);

$stmt = $pdo->prepare("
    SELECT s.*, 
           m.id AS movie_id, m.title AS movie_title, m.poster_url, m.certificate, m.duration_mins, m.language,
           t.name AS theatre_name, t.address AS theatre_address,
           sc.id AS screen_id, sc.screen_name, sc.screen_type, sc.total_seats
    FROM shows s
    JOIN movies m ON s.movie_id = m.id
    JOIN theatres t ON s.theatre_id = t.id
    JOIN screens sc ON s.screen_id = sc.id
    WHERE s.id = ?
      AND s.status = 'active'
      AND t.is_active = 1
      AND sc.is_active = 1
      AND m.status IN ('now_showing', 'coming_soon')
      AND CONCAT(s.show_date, ' ', s.show_time) >= NOW()
    LIMIT 1
");
$stmt->execute([$showId]);
$show = $stmt->fetch();

if (!$show) {
    set_flash('danger', 'Show not found or no longer available.');
    redirect(base_url('movies.php'));
}

$pageTitle = 'Select Seats - ' . $show['movie_title'];

$seatStmt = $pdo->prepare("
    SELECT * 
    FROM seats 
    WHERE screen_id = ? AND is_active = 1
    ORDER BY seat_row ASC, seat_number ASC
");
$seatStmt->execute([$show['screen_id']]);
$allSeats = $seatStmt->fetchAll();

$groupedSeats = [];
foreach ($allSeats as $st) {
    $row = $st['seat_row'];
    if (!isset($groupedSeats[$row])) {
        $groupedSeats[$row] = [
            'type'  => $st['seat_type'],
            'seats' => []
        ];
    }
    $groupedSeats[$row]['seats'][] = $st;
}

$bookedStmt = $pdo->prepare("
    SELECT bs.seat_id 
    FROM booking_seats bs
    JOIN bookings b ON bs.booking_id = b.id
    WHERE bs.show_id = ? 
      AND (
          b.booking_status = 'confirmed' 
          OR (b.booking_status = 'pending' AND b.expires_at > NOW())
      )
");
$bookedStmt->execute([$showId]);
$bookedSeatIds = array_map('intval', $bookedStmt->fetchAll(PDO::FETCH_COLUMN));

// Restore pending guest seat selection once user signs in and returns here
$restoredSeatIds = [];
$unavailableRestoredCount = 0;
if (is_logged_in() && !empty($_SESSION['pending_seat_selection'])) {
    $pendingSel = $_SESSION['pending_seat_selection'];
    if ((int)($pendingSel['show_id'] ?? 0) === $showId && (time() - (int)($pendingSel['saved_at'] ?? 0)) <= 1800) {
        foreach ((array)($pendingSel['seat_ids'] ?? []) as $candId) {
            $candInt = (int)$candId;
            if ($candInt <= 0) continue;
            if (in_array($candInt, $bookedSeatIds, true)) {
                $unavailableRestoredCount++;
            } else {
                $restoredSeatIds[] = $candInt;
            }
        }
    }
    unset($_SESSION['pending_seat_selection']);
}

$extraJs = '<script src="' . asset_url('js/seats.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <!-- Show Info Header Bar -->
    <div class="p-3 p-md-4 mb-4 rounded-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 bg-card-surface border border-secondary border-opacity-25">
        <div class="d-flex align-items-center gap-3">
            <a href="<?= base_url('movie-details.php?id=' . (int)$show['movie_id']) ?>" class="btn btn-sm btn-outline-gold rounded-circle" style="width: 38px; height: 38px; padding: 0;">
                <i class="bi bi-arrow-left"></i>
            </a>
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="badge-gold-soft fs-xs">Step 2 of 4 &bull; Seat Selection</span>
                </div>
                <h4 class="text-white fw-bold m-0" style="font-size: 1.2rem;"><?= htmlspecialchars($show['movie_title']) ?></h4>
                <div class="text-secondary small">
                    <span class="text-gold-light"><?= htmlspecialchars($show['theatre_name']) ?></span> &bull;
                    <span><?= htmlspecialchars($show['screen_name']) ?></span> &bull;
                    <span><?= format_date($show['show_date'], 'D, d M') ?> at <?= format_time($show['show_time']) ?></span>
                </div>
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <span class="badge-gold-soft px-3 py-2">
                <?= htmlspecialchars($show['screen_type']) ?>
            </span>
            <span class="badge-dark-clean px-3 py-2">
                <?= htmlspecialchars($show['certificate'] ?: 'UA') ?>
            </span>
        </div>
    </div>

    <div class="row g-4">
        <!-- Seat Map Column -->
        <div class="col-lg-8">
            <div class="seat-booking-container"
                 id="seatGrid"
                 data-show-id="<?= (int)$show['id'] ?>"
                 data-regular-price="<?= htmlspecialchars($show['regular_price']) ?>"
                 data-premium-price="<?= htmlspecialchars($show['premium_price']) ?>"
                 data-recliner-price="<?= htmlspecialchars($show['recliner_price']) ?>"
                 data-restored-seat-ids="<?= htmlspecialchars(json_encode($restoredSeatIds), ENT_QUOTES, 'UTF-8') ?>"
                 data-fee="35.00">
            <?php if (!empty($restoredSeatIds)): ?>
                <div class="alert alert-success border border-success border-opacity-50 py-2 px-3 small mb-3">
                    <i class="bi bi-check-circle-fill me-1"></i>
                    Welcome back! Your previously selected <?= count($restoredSeatIds) ?> seat(s) were restored<?= $unavailableRestoredCount > 0 ? " ({$unavailableRestoredCount} seat became unavailable during sign-in)" : '' ?>.
                </div>
            <?php elseif ($unavailableRestoredCount > 0): ?>
                <div class="alert alert-warning border border-warning border-opacity-50 py-2 px-3 small mb-3">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                    Your previously selected seat(s) were booked while you were signing in. Please choose new seats.
                </div>
            <?php endif; ?>

                <!-- Curved Luxury Gold Cinema Screen -->
                <div class="cinema-screen-wrap">
                    <div class="cinema-screen-curve"></div>
                    <div class="cinema-screen-label"><i class="bi bi-tv me-1 text-gold"></i>SCREEN THIS WAY</div>
                </div>

                <!-- Seat Tiers & Rows -->
                <div class="seat-layout-matrix">
                    <?php
                    $lastType = null;
                    foreach ($groupedSeats as $rowLabel => $rowGroup):
                        $currentType = $rowGroup['type'];
                        if ($currentType !== $lastType):
                            $tierNames = [
                                'recliner' => 'Luxury Gold Recliners',
                                'premium'  => 'Prime Executive',
                                'regular'  => 'Standard Classic'
                            ];
                            $tierPrices = [
                                'recliner' => $show['recliner_price'],
                                'premium'  => $show['premium_price'],
                                'regular'  => $show['regular_price']
                            ];
                    ?>
                            <div class="seat-tier-header <?= $lastType !== null ? 'mt-4' : '' ?>">
                                <span class="seat-tier-title">
                                    <i class="bi bi-gem text-gold me-1"></i>
                                    <?= $tierNames[$currentType] ?? ucfirst($currentType) ?>
                                </span>
                                <span class="seat-tier-price"><?= format_currency($tierPrices[$currentType] ?? 0) ?></span>
                            </div>
                    <?php
                            $lastType = $currentType;
                        endif;
                    ?>
                        <div class="seat-row" data-row="<?= htmlspecialchars($rowLabel) ?>">
                            <span class="row-label"><?= htmlspecialchars($rowLabel) ?></span>
                            <?php foreach ($rowGroup['seats'] as $seat): ?>
                                <?php $isBooked = in_array((int)$seat['id'], $bookedSeatIds); ?>
                                <div class="seat <?= htmlspecialchars($seat['seat_type']) ?> <?= $isBooked ? 'booked' : '' ?>"
                                     data-seat-id="<?= (int)$seat['id'] ?>"
                                     data-seat-code="<?= htmlspecialchars($seat['seat_code']) ?>"
                                     data-seat-type="<?= htmlspecialchars($seat['seat_type']) ?>"
                                     title="<?= htmlspecialchars($seat['seat_code']) ?> (<?= ucfirst($seat['seat_type']) ?> - ₹<?= number_format($tierPrices[$seat['seat_type']] ?? 0) ?>)">
                                    <?= htmlspecialchars($seat['seat_number']) ?>
                                </div>
                            <?php endforeach; ?>
                            <span class="row-label"><?= htmlspecialchars($rowLabel) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Legend -->
                <div class="seat-legend">
                    <div class="legend-item">
                        <div class="legend-box legend-available"></div>
                        <span>Standard</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-box legend-premium"></div>
                        <span>Executive</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-box legend-recliner"></div>
                        <span>VIP Recliner</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-box legend-selected"></div>
                        <span>Selected</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-box legend-booked"></div>
                        <span>Sold / Held</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Booking Summary & 10-Min Hold Notice Column -->
        <div class="col-lg-4">
            <div class="booking-summary-card position-sticky" style="top: 84px;">
                <h5 class="text-white fw-bold mb-3 pb-2 border-bottom border-secondary border-opacity-25" style="font-size: 1.1rem;">
                    Booking Summary
                </h5>

                <!-- 10-Minute Hold Info Strip -->
                <div class="seat-timer-box mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-clock-history text-gold fs-5"></i>
                        <div>
                            <span class="text-white fw-bold d-block fs-xs">10-Minute Seat Lock</span>
                            <span class="text-secondary" style="font-size: 0.7rem;">Hold timer activates at checkout</span>
                        </div>
                    </div>
                    <div class="seat-timer-digits" id="seatWindowPreview">10:00</div>
                </div>

                <div class="d-flex align-items-center gap-3 mb-3">
                    <img src="<?= movie_poster_url($show['poster_url']) ?>" alt="<?= htmlspecialchars($show['movie_title']) ?>" style="width: 52px; height: 76px; aspect-ratio: 2/3; object-fit: cover; border-radius: 6px; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                    <div>
                        <h6 class="text-white fw-bold mb-1" style="font-size: 0.95rem;"><?= htmlspecialchars($show['movie_title']) ?></h6>
                        <small class="text-secondary d-block"><?= htmlspecialchars($show['theatre_name']) ?></small>
                        <small class="text-gold-light"><?= format_date($show['show_date'], 'd M') ?>, <?= format_time($show['show_time']) ?></small>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center small text-secondary mb-1">
                        <span>Selected Seats (<span id="selectedSeatCount" class="text-gold-light fw-bold">0</span>/8):</span>
                    </div>
                    <div id="selectedSeatList" class="p-2 rounded bg-surface border border-secondary border-opacity-25" style="min-height: 46px;">
                        <span class="text-secondary small fst-italic">No seats selected yet</span>
                    </div>
                </div>

                <div class="price-breakdown small pt-2 border-top border-secondary border-opacity-25 mb-4">
                    <div class="d-flex justify-content-between text-secondary mb-1">
                        <span>Ticket(s) Subtotal</span>
                        <span id="summarySubtotal" class="text-white num-font">₹0.00</span>
                    </div>
                    <div class="d-flex justify-content-between text-secondary mb-1">
                        <span>Convenience Fee</span>
                        <span id="summaryFee" class="text-white num-font">₹0.00</span>
                    </div>
                    <div class="d-flex justify-content-between text-secondary mb-1">
                        <span>GST / Taxes (18%)</span>
                        <span id="summaryTax" class="text-white num-font">₹0.00</span>
                    </div>
                    <div class="d-flex justify-content-between text-white fw-bold fs-6 pt-2 border-top border-secondary border-opacity-25 mt-2">
                        <span>Grand Total</span>
                        <span id="summaryGrandTotal" class="text-gold-light num-font">₹0.00</span>
                    </div>
                </div>

                <form action="<?= base_url('backend/booking-process.php') ?>" method="POST" id="seatBookingForm">
                    <?= csrf_input() ?>
                    <input type="hidden" name="show_id" value="<?= (int)$show['id'] ?>">
                    <input type="hidden" name="selected_seats" id="hiddenSelectedSeats" value="[]">

                    <?php if (is_logged_in()): ?>
                        <button type="submit" class="btn btn-gold w-100 py-2" id="btnProceedToPayment" disabled>
                            Select Seats to Proceed
                        </button>
                    <?php else: ?>
                        <div class="p-2 rounded bg-surface border border-gold text-gold-light fs-xs mb-3">
                            <i class="bi bi-info-circle me-1"></i> You will be asked to sign in before finalizing checkout.
                        </div>
                        <button type="submit" class="btn btn-gold w-100 py-2" id="btnProceedToPayment" disabled>
                            Sign In &amp; Proceed
                        </button>
                    <?php endif; ?>
                </form>

                <div class="text-center mt-3">
                    <span class="text-secondary fs-xs">
                        <i class="bi bi-shield-check text-gold me-1"></i>Protected by MySQL row-level locking
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
