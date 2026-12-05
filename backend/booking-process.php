<?php
/**
 * CINEMA BOOKING - Booking Process Handler
 * Validates selected seats with transactional concurrency locks,
 * reserves seats with a 10-minute hold window, creates a Razorpay Order,
 * and initiates secure checkout.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';

if (!is_logged_in()) {
    $guestShowId = isset($_POST['show_id']) ? (int)$_POST['show_id'] : 0;
    $guestSeatsRaw = json_decode($_POST['selected_seats'] ?? '[]', true);
    $guestSeatIds = is_array($guestSeatsRaw)
        ? array_values(array_unique(array_filter(array_map(fn($s) => (int)($s['id'] ?? 0), $guestSeatsRaw), fn($id) => $id > 0)))
        : [];
    if ($guestShowId > 0 && !empty($guestSeatIds)) {
        $_SESSION['pending_seat_selection'] = [
            'show_id'  => $guestShowId,
            'seat_ids' => array_slice($guestSeatIds, 0, 8),
            'saved_at' => time()
        ];
        $_SESSION['redirect_after_login'] = base_url("seats.php?show_id={$guestShowId}");
    } else {
        $_SESSION['redirect_after_login'] = sanitize_redirect_url($_SERVER['HTTP_REFERER'] ?? '', base_url('movies.php'));
    }
    set_flash('warning', 'Please sign in to lock your selected seats and proceed to payment.');
    redirect(base_url('login.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(base_url('movies.php'));
}

$token = $_POST['csrf_token'] ?? '';
if (!verify_csrf($token)) {
    set_flash('danger', 'Security validation failed. Please refresh the page and select your seats again.');
    redirect(base_url('movies.php'));
}

$showId = isset($_POST['show_id']) ? (int)$_POST['show_id'] : 0;
$rawSeats = $_POST['selected_seats'] ?? '[]';

if ($showId <= 0) {
    set_flash('danger', 'Invalid showtime selected.');
    redirect(base_url('movies.php'));
}

$seats = json_decode($rawSeats, true);
$seatIds = is_array($seats)
    ? array_values(array_unique(array_filter(array_map(fn($s) => (int)($s['id'] ?? 0), $seats), fn($id) => $id > 0)))
    : [];

if (empty($seatIds)) {
    set_flash('warning', 'Please select at least one valid seat to proceed.');
    redirect(base_url("seats.php?show_id={$showId}"));
}

if (count($seatIds) > 8) {
    set_flash('warning', 'You can select a maximum of 8 seats per booking.');
    redirect(base_url("seats.php?show_id={$showId}"));
}

$pdo = getDBConnection();

// Fetch Show and Movie details (verify active show, theatre, screen, and future showtime)
$stmt = $pdo->prepare("
    SELECT s.*, 
           m.title AS movie_title, m.poster_url, m.certificate, m.duration_mins,
           t.name AS theatre_name, t.address AS theatre_address,
           sc.screen_name, sc.screen_type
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
    set_flash('danger', 'The selected show has already started or is no longer active.');
    redirect(base_url('movies.php'));
}

// 3. Begin Transaction with Pessimistic Concurrency Locking (DB lock only, no HTTP calls inside tx)
$pdo->beginTransaction();

try {
    $userId = (int)$_SESSION['user_id'];
    $inPlaceholders = implode(',', array_fill(0, count($seatIds), '?'));

    // Release expired holds atomically inside lock window
    release_expired_booking_holds($pdo);

    // Cancel any previous uncompleted pending bookings by this user for this show AND free their seat locks
    $prevStmt = $pdo->prepare("
        SELECT id FROM bookings
        WHERE user_id = ? AND show_id = ? AND booking_status = 'pending'
        FOR UPDATE
    ");
    $prevStmt->execute([$userId, $showId]);
    $prevPendingIds = $prevStmt->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($prevPendingIds)) {
        $prevPh = implode(',', array_fill(0, count($prevPendingIds), '?'));
        $pdo->prepare("DELETE FROM booking_seats WHERE booking_id IN ($prevPh)")->execute($prevPendingIds);
        $pdo->prepare("UPDATE bookings SET booking_status = 'cancelled', payment_status = 'failed' WHERE id IN ($prevPh)")->execute($prevPendingIds);
    }

    // Check if any seat is already confirmed OR held by another user with active hold
    $checkSql = "
        SELECT bs.seat_code 
        FROM booking_seats bs
        JOIN bookings b ON bs.booking_id = b.id
        WHERE bs.show_id = ? 
          AND bs.seat_id IN ($inPlaceholders) 
          AND (
              b.booking_status = 'confirmed' 
              OR (b.booking_status = 'pending' AND b.expires_at > NOW() AND b.user_id != ?)
          )
        FOR UPDATE
    ";
    $stmt = $pdo->prepare($checkSql);
    $stmt->execute(array_merge([$showId], $seatIds, [$userId]));
    $alreadyBooked = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!empty($alreadyBooked)) {
        $pdo->rollBack();
        set_flash('danger', 'The following seat(s) are currently reserved or already booked: ' . implode(', ', $alreadyBooked) . '. Please select other seats.');
        redirect(base_url("seats.php?show_id={$showId}"));
    }

    // Re-verify active seats exist in screen and calculate authoritative server-side prices
    $stmt = $pdo->prepare("
        SELECT id, seat_code, seat_type 
        FROM seats 
        WHERE screen_id = ? AND is_active = 1 AND id IN ($inPlaceholders)
    ");
    $stmt->execute(array_merge([$show['screen_id']], $seatIds));
    $validSeats = $stmt->fetchAll();

    if (count($validSeats) !== count($seatIds)) {
        $pdo->rollBack();
        set_flash('danger', 'One or more selected seats are invalid for this screen layout.');
        redirect(base_url("seats.php?show_id={$showId}"));
    }

    $subtotal = 0.00;
    $verifiedSeats = [];

    foreach ($validSeats as $st) {
        $price = (float)$show['regular_price'];
        if ($st['seat_type'] === 'premium') $price = (float)$show['premium_price'];
        if ($st['seat_type'] === 'recliner') $price = (float)$show['recliner_price'];

        $subtotal += $price;
        $verifiedSeats[] = [
            'id'        => (int)$st['id'],
            'seat_code' => $st['seat_code'],
            'seat_type' => $st['seat_type'],
            'price'     => $price
        ];
    }

    $convenienceFee = 35.00;
    $taxAmount = round($subtotal * 0.18, 2); // 18% GST standard
    $grandTotal = $subtotal + $convenienceFee + $taxAmount;

    // Generate unique booking reference
    $bookingReference = generate_booking_reference();

    // 10 minutes hold window (computed directly in synchronized MySQL clock)
    $holdSeconds = 600;
    $expiresAtTimestamp = time() + $holdSeconds;

    // Insert pending booking into bookings table (razorpay_order_id attached after commit)
    $stmt = $pdo->prepare("
        INSERT INTO bookings (
            booking_reference, user_id, show_id, total_seats,
            subtotal, convenience_fee, tax_amount, grand_total,
            booking_status, payment_status, razorpay_order_id, expires_at, created_at
        ) VALUES (
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            'pending', 'pending', NULL, DATE_ADD(NOW(), INTERVAL 600 SECOND), NOW()
        )
    ");
    $stmt->execute([
        $bookingReference,
        $userId,
        $showId,
        count($verifiedSeats),
        $subtotal,
        $convenienceFee,
        $taxAmount,
        $grandTotal
    ]);

    $bookingId = (int)$pdo->lastInsertId();

    // Insert reserved seats into booking_seats
    $seatInsertStmt = $pdo->prepare("
        INSERT INTO booking_seats (
            booking_id, show_id, seat_id, seat_code, seat_type, price
        ) VALUES (?, ?, ?, ?, ?, ?)
    ");

    foreach ($verifiedSeats as $seat) {
        $seatInsertStmt->execute([
            $bookingId,
            $showId,
            $seat['id'],
            $seat['seat_code'],
            $seat['seat_type'],
            $seat['price']
        ]);
    }

    $pdo->commit();
    unset($_SESSION['pending_seat_selection']);

    // Create Razorpay Order OUTSIDE DB transaction so external HTTP latency never holds seat locks
    $amountInPaise = (int)round($grandTotal * 100);
    $razorpayOrderId = '';
    if (razorpay_is_configured()) {
        $orderResult = razorpay_create_order($amountInPaise, $bookingReference, [
            'booking_reference' => $bookingReference,
            'movie_title'       => $show['movie_title'],
            'show_id'           => $showId,
            'user_id'           => $userId
        ]);
        if (!empty($orderResult['success']) && !empty($orderResult['order_id'])) {
            $razorpayOrderId = (string)$orderResult['order_id'];
            $ordStmt = $pdo->prepare("UPDATE bookings SET razorpay_order_id = ? WHERE id = ? AND booking_status = 'pending'");
            $ordStmt->execute([$razorpayOrderId, $bookingId]);
        }
    }

    // Store in checkout session
    $_SESSION['checkout_data'] = [
        'booking_id'           => $bookingId,
        'booking_reference'    => $bookingReference,
        'razorpay_order_id'    => $razorpayOrderId,
        'razorpay_key_id'      => RAZORPAY_KEY_ID,
        'user_id'              => $userId,
        'show_id'              => $showId,
        'movie_title'          => $show['movie_title'],
        'poster_url'           => $show['poster_url'],
        'certificate'          => $show['certificate'],
        'duration_mins'        => $show['duration_mins'],
        'theatre_name'         => $show['theatre_name'],
        'theatre_address'      => $show['theatre_address'],
        'screen_name'          => $show['screen_name'],
        'screen_type'          => $show['screen_type'],
        'show_date'            => $show['show_date'],
        'show_time'            => $show['show_time'],
        'seats'                => $verifiedSeats,
        'total_seats'          => count($verifiedSeats),
        'subtotal'             => $subtotal,
        'convenience_fee'      => $convenienceFee,
        'tax_amount'           => $taxAmount,
        'grand_total'          => $grandTotal,
        'amount_paise'         => $amountInPaise,
        'expires_at_timestamp' => $expiresAtTimestamp,
        'created_timestamp'    => time()
    ];

    redirect(base_url('payment.php'));

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Booking reservation exception: " . $e->getMessage());
    set_flash('danger', 'Unable to reserve selected seats. Please try again.');
    redirect(base_url("seats.php?show_id={$showId}"));
}
