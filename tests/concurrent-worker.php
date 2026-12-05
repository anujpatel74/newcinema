<?php
/**
 * Concurrent Booking Worker Process
 * Invoked in parallel by tests/concurrent-booking-test.php to race two distinct users
 * attempting to lock the exact same (show_id, seat_id) simultaneously at a barrier timestamp.
 */

if (php_sapi_name() !== 'cli') {
    exit(1);
}

$userId      = (int)($argv[1] ?? 0);
$showId      = (int)($argv[2] ?? 0);
$seatId      = (int)($argv[3] ?? 0);
$barrierTs   = (float)($argv[4] ?? 0);

if ($userId <= 0 || $showId <= 0 || $seatId <= 0) {
    echo json_encode(['ok' => false, 'code' => 400, 'error' => 'Invalid worker arguments']);
    exit(1);
}

require_once __DIR__ . '/../includes/functions.php';

// Wait until shared microsecond barrier so both OS processes hit MySQL at the exact same instant
while (microtime(true) < $barrierTs) {
    usleep(500);
}

$pdo = getDBConnection();

try {
    $pdo->beginTransaction();

    // Release expired holds first, mirroring backend/booking-process.php
    $expStmt = $pdo->prepare("
        SELECT id FROM bookings
        WHERE show_id = ? AND booking_status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()
        FOR UPDATE
    ");
    $expStmt->execute([$showId]);
    $expiredIds = $expStmt->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($expiredIds)) {
        $ph = implode(',', array_fill(0, count($expiredIds), '?'));
        $pdo->prepare("UPDATE bookings SET booking_status = 'expired' WHERE id IN ($ph)")->execute($expiredIds);
        $pdo->prepare("DELETE FROM booking_seats WHERE booking_id IN ($ph)")->execute($expiredIds);
    }

    // Lock target seat row with FOR UPDATE
    $seatStmt = $pdo->prepare("SELECT id, seat_code, seat_type FROM seats WHERE id = ? FOR UPDATE");
    $seatStmt->execute([$seatId]);
    $seat = $seatStmt->fetch();
    if (!$seat) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'code' => 404, 'error' => 'Seat not found']);
        exit(0);
    }

    // Check existing booking_seats lock
    $chkStmt = $pdo->prepare("
        SELECT bs.id
        FROM booking_seats bs
        JOIN bookings b ON bs.booking_id = b.id
        WHERE bs.show_id = ? AND bs.seat_id = ?
          AND (b.booking_status = 'confirmed' OR (b.booking_status = 'pending' AND b.expires_at >= NOW()))
        FOR UPDATE
    ");
    $chkStmt->execute([$showId, $seatId]);
    if ($chkStmt->fetch()) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'code' => 409, 'error' => 'Seat ' . $seat['seat_code'] . ' is already booked or held.']);
        exit(0);
    }

    $showStmt = $pdo->prepare("SELECT regular_price, premium_price, recliner_price FROM shows WHERE id = ? LIMIT 1");
    $showStmt->execute([$showId]);
    $show = $showStmt->fetch();
    $price = (float)($show['regular_price'] ?? 250.00);
    if ($seat['seat_type'] === 'premium') $price = (float)$show['premium_price'];
    if ($seat['seat_type'] === 'recliner') $price = (float)$show['recliner_price'];

    $fee = 20.00;
    $tax = round($fee * 0.18, 2);
    $total = round($price + $fee + $tax, 2);
    $ref = 'CNM-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

    $insB = $pdo->prepare("
        INSERT INTO bookings (user_id, show_id, booking_reference, total_seats, subtotal, convenience_fee, tax_amount, grand_total, booking_status, payment_status, expires_at)
        VALUES (?, ?, ?, 1, ?, ?, ?, ?, 'pending', 'pending', DATE_ADD(NOW(), INTERVAL 10 MINUTE))
    ");
    $insB->execute([$userId, $showId, $ref, $price, $fee, $tax, $total]);
    $bookingId = (int)$pdo->lastInsertId();

    $insBs = $pdo->prepare("INSERT INTO booking_seats (booking_id, show_id, seat_id, seat_code, price) VALUES (?, ?, ?, ?, ?)");
    $insBs->execute([$bookingId, $showId, $seatId, $seat['seat_code'], $price]);

    $pdo->commit();
    echo json_encode(['ok' => true, 'code' => 200, 'user_id' => $userId, 'booking_id' => $bookingId, 'booking_reference' => $ref]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $isConflict = ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1213') || str_contains($e->getMessage(), '1205'));
    echo json_encode([
        'ok'    => false,
        'code'  => $isConflict ? 409 : 500,
        'error' => $isConflict ? 'Concurrent seat conflict: seat already reserved by another transaction.' : $e->getMessage()
    ]);
}
