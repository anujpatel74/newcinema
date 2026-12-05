<?php
/**
 * CINEMA BOOKING - Server-Side Razorpay Payment Verification
 * Validates HMAC-SHA256 signature, ensures booking integrity,
 * and confirms reservation atomically.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';
require_once __DIR__ . '/../includes/refund-service.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/ticket-process.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    json_response(['success' => false, 'message' => 'Your authentication session has expired. Please log in.'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
}

if (!razorpay_is_configured()) {
    json_response(['success' => false, 'message' => 'Razorpay gateway is not configured on this server.'], 503);
}

// 1. Verify CSRF Token
$token = $_POST['csrf_token'] ?? '';
if (!verify_csrf($token)) {
    json_response(['success' => false, 'message' => 'Security token invalid or expired. Please refresh and retry.'], 403);
}

// 2. Extract payment response payload
$bookingRef = trim($_POST['booking_reference'] ?? '');
$paymentId  = trim($_POST['razorpay_payment_id'] ?? '');
$orderId    = trim($_POST['razorpay_order_id'] ?? '');
$signature  = trim($_POST['razorpay_signature'] ?? '');

if (empty($bookingRef) || empty($paymentId) || empty($orderId) || empty($signature)) {
    json_response(['success' => false, 'message' => 'Incomplete payment response payload received.'], 400);
}

if (stripos($paymentId, 'DEMO') === 0 || stripos($orderId, 'DEMO') === 0 || stripos($signature, 'DEMO') === 0) {
    error_log("[SECURITY ALERT] Rejected DEMO reference on Razorpay verification for booking {$bookingRef}");
    json_response(['success' => false, 'message' => 'Demo transaction references cannot be processed as Razorpay-verified payments.'], 400);
}

// 3. Server-side Cryptographic Signature Verification (with rate limit protection)
$verifyWait = check_login_rate_limit('rzp_verify', $bookingRef, 10, 300);
if ($verifyWait > 0) {
    json_response(['success' => false, 'message' => "Too many failed verification attempts. Please wait {$verifyWait} seconds."], 429);
}

if (!razorpay_verify_payment_signature($orderId, $paymentId, $signature)) {
    record_failed_login_attempt('rzp_verify', $bookingRef, 10, 300);
    error_log("[SECURITY ALERT] Razorpay payment signature verification failed for Order: {$orderId}, Payment: {$paymentId}");
    json_response(['success' => false, 'message' => 'Payment authenticity could not be verified by the server.'], 400);
}

$pdo = getDBConnection();

try {
    // 4. Lightweight non-locking pre-read BEFORE calling external Razorpay REST API (no row locks during HTTP)
    $preStmt = $pdo->prepare("SELECT id, user_id, show_id, grand_total, booking_status, razorpay_order_id, expires_at FROM bookings WHERE booking_reference = ? LIMIT 1");
    $preStmt->execute([$bookingRef]);
    $preBooking = $preStmt->fetch();

    if (!$preBooking) {
        json_response(['success' => false, 'message' => 'Associated booking reference not found.'], 404);
    }

    if ((int)$preBooking['user_id'] !== (int)$_SESSION['user_id'] && !is_admin_logged_in()) {
        json_response(['success' => false, 'message' => 'Unauthorized booking ownership mismatch.'], 403);
    }

    if ($preBooking['booking_status'] === 'confirmed') {
        unset($_SESSION['checkout_data']);
        json_response([
            'success'  => true,
            'message'  => 'Booking already verified and confirmed.',
            'redirect' => base_url('confirmation.php?ref=' . urlencode($bookingRef))
        ]);
    }

    if (empty($preBooking['razorpay_order_id']) || !hash_equals((string)$preBooking['razorpay_order_id'], $orderId)) {
        json_response(['success' => false, 'message' => 'Order identifier does not match this booking.'], 400);
    }

    // 5. Server-side Razorpay Payment API Status Check (OUTSIDE transaction; never trust client response alone)
    $apiRes = razorpay_fetch_payment($paymentId);
    if (!$apiRes['success'] || !is_array($apiRes['payment'])) {
        record_failed_login_attempt('rzp_verify', $bookingRef, 10, 300);
        json_response(['success' => false, 'message' => 'Unable to verify payment status with Razorpay gateway.'], 502);
    }

    $rp = $apiRes['payment'];
    $rpId = (string)($rp['id'] ?? '');
    $rpOrderId = (string)($rp['order_id'] ?? '');
    $rpStatus = strtolower(trim((string)($rp['status'] ?? '')));
    $rpCurrency = strtoupper(trim((string)($rp['currency'] ?? '')));
    $rpAmount = (int)($rp['amount'] ?? 0);
    $rpRefunded = (int)($rp['amount_refunded'] ?? 0);
    $expectedPaise = (int)round((float)$preBooking['grand_total'] * 100);

    if ($rpId !== $paymentId || $rpOrderId === '' || !hash_equals($orderId, $rpOrderId)) {
        error_log("[SECURITY ALERT] Razorpay API payment/order mismatch: expected {$orderId}/{$paymentId}, got {$rpOrderId}/{$rpId}");
        json_response(['success' => false, 'message' => 'Razorpay API order or payment identifier mismatch.'], 400);
    }

    if ($rpStatus !== 'captured' || $rpRefunded > 0) {
        error_log("[RAZORPAY VERIFY] Rejected non-captured or refunded payment {$paymentId}: status={$rpStatus}, refunded={$rpRefunded}");
        json_response(['success' => false, 'message' => 'Payment is not captured with Razorpay yet (status: ' . htmlspecialchars($rpStatus ?: 'unknown') . ').'], 400);
    }

    if ($rpCurrency === '' || $rpCurrency !== strtoupper(RAZORPAY_CURRENCY)) {
        json_response(['success' => false, 'message' => 'Payment currency mismatch.'], 400);
    }

    if ($expectedPaise <= 0 || abs($rpAmount - $expectedPaise) > 1) {
        error_log("[SECURITY ALERT] Razorpay amount mismatch on {$bookingRef}: API={$rpAmount}, expected={$expectedPaise}");
        json_response(['success' => false, 'message' => 'Captured payment amount does not match booking total.'], 400);
    }

    // 6. Lock booking row & seat locks inside short atomic transaction
    $stmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_reference = ? LIMIT 1 FOR UPDATE");
    $pdo->beginTransaction();
    $stmt->execute([$bookingRef]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        json_response(['success' => false, 'message' => 'Associated booking reference not found.'], 404);
    }

    if ($booking['booking_status'] === 'confirmed') {
        $pdo->rollBack();
        unset($_SESSION['checkout_data']);
        json_response([
            'success'  => true,
            'message'  => 'Booking already verified and confirmed.',
            'redirect' => base_url('confirmation.php?ref=' . urlencode($bookingRef))
        ]);
    }

    $lateCaptureReason = '';
    if (in_array($booking['booking_status'], ['cancelled', 'expired', 'payment_failed'], true)) {
        $lateCaptureReason = 'late_verify_terminal_booking';
    } elseif (!empty($booking['expires_at']) && strtotime($booking['expires_at']) < time()) {
        $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$booking['id']]);
        $pdo->prepare("UPDATE bookings SET booking_status = 'expired', payment_status = 'refund_pending' WHERE id = ?")->execute([$booking['id']]);
        $lateCaptureReason = 'late_verify_hold_expired';
    }

    if ($lateCaptureReason === '' && (empty($booking['razorpay_order_id']) || !hash_equals((string)$booking['razorpay_order_id'], $orderId))) {
        $pdo->rollBack();
        json_response(['success' => false, 'message' => 'Order identifier does not match this booking.'], 400);
    }

    // Ensure seat locks are still intact AND not assigned to any conflicting booking
    $heldSeats = [];
    if ($lateCaptureReason === '') {
        $heldSeatStmt = $pdo->prepare("SELECT show_id, seat_id FROM booking_seats WHERE booking_id = ? FOR UPDATE");
        $heldSeatStmt->execute([$booking['id']]);
        $heldSeats = $heldSeatStmt->fetchAll();

        if (empty($heldSeats) || (float)$booking['grand_total'] <= 0) {
            $lateCaptureReason = 'verify_missing_seats';
        } else {
            $seatIds = array_map(fn($r) => (int)$r['seat_id'], $heldSeats);
            $phSeats = implode(',', array_fill(0, count($seatIds), '?'));
            $conflictStmt = $pdo->prepare("
                SELECT COUNT(*) FROM booking_seats bs2
                JOIN bookings b2 ON bs2.booking_id = b2.id
                WHERE bs2.show_id = ?
                  AND bs2.seat_id IN ($phSeats)
                  AND bs2.booking_id != ?
                  AND (b2.booking_status = 'confirmed' OR (b2.booking_status = 'pending' AND b2.expires_at > NOW()))
            ");
            $conflictStmt->execute(array_merge([$booking['show_id']], $seatIds, [$booking['id']]));
            if ((int)$conflictStmt->fetchColumn() > 0) {
                $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$booking['id']]);
                $pdo->prepare("UPDATE bookings SET booking_status = 'cancelled', payment_status = 'refund_pending' WHERE id = ?")->execute([$booking['id']]);
                $lateCaptureReason = 'verify_seat_conflict';
            }
        }
    }

    if ($lateCaptureReason !== '') {
        // Money IS captured on Razorpay: record payment as 'refund_pending' (NEVER 'failed') and queue recovery refund
        $rec = ensure_captured_payment_and_queue_refund($pdo, $booking, [
            'razorpay_payment_id' => $paymentId,
            'razorpay_order_id'   => $orderId,
            'razorpay_signature'  => $signature,
            'amount'              => $rpAmount / 100,
            'payment_method'      => (string)($rp['method'] ?? 'razorpay'),
            'card_network'        => razorpay_is_live() ? 'Razorpay Gateway' : 'Razorpay Test Mode',
            'masked_account'      => (string)($rp['vpa'] ?? ($rp['card']['last4'] ?? 'Razorpay')),
            'payment_response'    => json_encode(['verified_via' => 'hmac_and_razorpay_api', 'late_reason' => $lateCaptureReason])
        ], $lateCaptureReason);
        $pdo->commit();
        unset($_SESSION['checkout_data']);

        if (!$rec['already_refunded']) {
            try {
                process_or_retry_razorpay_refund($pdo, $rec['refund_row_id']);
            } catch (Throwable $refEx) {
                error_log('[RAZORPAY VERIFY ALERT] Auto-refund exception preserved in refund_pending: ' . $refEx->getMessage());
            }
        }
        $httpCode = str_contains($lateCaptureReason, 'expired') ? 410 : 409;
        json_response([
            'success'  => false,
            'message'  => 'Seat hold expired or seats were assigned to another booking. Your captured payment has been queued for refund verification.',
            'redirect' => base_url("seats.php?show_id={$booking['show_id']}")
        ], $httpCode);
    }

    // 7. Atomic Update to Confirmed Status
    $updateStmt = $pdo->prepare("
        UPDATE bookings 
        SET booking_status = 'confirmed', 
            payment_status = 'paid' 
        WHERE id = ?
    ");
    $updateStmt->execute([$booking['id']]);

    // 8. Record verified payment idempotently in payments table
    $existingPayStmt = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ? AND payment_status IN ('success', 'refunded') LIMIT 1");
    $existingPayStmt->execute([$booking['id']]);
    if (!$existingPayStmt->fetch()) {
        $apiMethod = substr((string)($rp['method'] ?? 'razorpay'), 0, 50);
        $gatewayLabel = razorpay_is_live() ? 'Razorpay Gateway' : 'Razorpay Test Mode';
        $maskedAcct = (string)($rp['vpa'] ?? ($rp['card']['last4'] ?? ($rp['bank'] ?? $gatewayLabel)));
        $paymentStmt = $pdo->prepare("
            INSERT INTO payments (
                booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
                razorpay_signature, payment_method, amount, payment_status,
                card_network, masked_account, payment_response, created_at
            ) VALUES (
                ?, ?, ?, ?,
                ?, ?, ?, 'success',
                ?, ?, ?, NOW()
            )
        ");
        try {
            $paymentStmt->execute([
                $booking['id'],
                $paymentId,
                $orderId,
                $paymentId,
                $signature,
                $apiMethod ?: 'razorpay',
                $booking['grand_total'],
                $gatewayLabel,
                substr($maskedAcct, 0, 50),
                json_encode([
                    'verified_via' => 'hmac_and_razorpay_api',
                    'status'       => $rpStatus,
                    'currency'     => $rpCurrency,
                    'amount_paise' => $rpAmount
                ])
            ]);
        } catch (PDOException $dupEx) {
            if ($dupEx->getCode() !== '23000') {
                throw $dupEx;
            }
        }
    }

    $pdo->commit();
    clear_login_rate_limit('rzp_verify', $bookingRef);

    // Optional SMTP confirmation email (never fakes delivery if SMTP unconfigured)
    $fullDetails = get_booking_details_by_ref($bookingRef);
    if ($fullDetails) {
        $mailRes = send_booking_confirmation_email($fullDetails);
        $_SESSION['last_email_status'] = array_merge($mailRes, ['ref' => $bookingRef]);
    }

    // Clear checkout session
    unset($_SESSION['checkout_data']);

    // Set success notification
    set_flash('success', 'Payment verified and booking confirmed! Reference: ' . $bookingRef);

    json_response([
        'success'  => true,
        'message'  => 'Payment successfully verified.',
        'redirect' => base_url('confirmation.php?ref=' . urlencode($bookingRef))
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Payment verification failure: " . $e->getMessage());
    json_response(['success' => false, 'message' => 'Internal server error while confirming your payment.'], 500);
}
