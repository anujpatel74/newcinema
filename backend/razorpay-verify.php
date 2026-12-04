<?php
/**
 * CINEMA BOOKING - Server-Side Razorpay Payment Verification
 * Validates HMAC-SHA256 signature, ensures booking integrity,
 * and confirms reservation atomically.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    json_response(['success' => false, 'message' => 'Your authentication session has expired. Please log in.'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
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

// 3. Server-side Cryptographic Signature Verification
if (!razorpay_verify_payment_signature($orderId, $paymentId, $signature)) {
    error_log("[SECURITY ALERT] Razorpay payment signature verification failed for Order: {$orderId}, Payment: {$paymentId}");
    json_response(['success' => false, 'message' => 'Payment authenticity could not be verified by the server.'], 400);
}

$pdo = getDBConnection();

try {
    // 4. Query and lock booking record
    $stmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_reference = ? LIMIT 1 FOR UPDATE");
    $pdo->beginTransaction();
    $stmt->execute([$bookingRef]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        json_response(['success' => false, 'message' => 'Associated booking reference not found.'], 404);
    }

    // Verify ownership
    if ($booking['user_id'] != $_SESSION['user_id'] && !is_admin_logged_in()) {
        $pdo->rollBack();
        json_response(['success' => false, 'message' => 'Unauthorized booking ownership mismatch.'], 403);
    }

    // Idempotency: If booking is already confirmed (e.g. processed via Webhook)
    if ($booking['booking_status'] === 'confirmed') {
        $pdo->rollBack();
        unset($_SESSION['checkout_data']);
        json_response([
            'success'  => true,
            'message'  => 'Booking already verified and confirmed.',
            'redirect' => base_url('confirmation.php?ref=' . urlencode($bookingRef))
        ]);
    }

    // Reject cancelled or already expired reservations
    if (in_array($booking['booking_status'], ['cancelled', 'expired'], true)) {
        $pdo->rollBack();
        unset($_SESSION['checkout_data']);
        json_response([
            'success' => false,
            'message' => 'This booking reservation has already expired or been cancelled.'
        ], 409);
    }

    // Enforce 10-minute seat hold window if not yet expired
    if (!empty($booking['expires_at']) && strtotime($booking['expires_at']) < time()) {
        $expStmt = $pdo->prepare("UPDATE bookings SET booking_status = 'expired', payment_status = 'failed' WHERE id = ?");
        $expStmt->execute([$booking['id']]);
        $pdo->commit();
        unset($_SESSION['checkout_data']);
        json_response([
            'success'  => false,
            'message'  => 'Your 10-minute seat reservation window expired. Please choose your seats again.',
            'redirect' => base_url("seats.php?show_id={$booking['show_id']}")
        ], 410);
    }

    // Check if order ID matches
    if (!empty($booking['razorpay_order_id']) && $booking['razorpay_order_id'] !== $orderId) {
        $pdo->rollBack();
        json_response(['success' => false, 'message' => 'Order identifier does not match this booking.'], 400);
    }

    // 5. Atomic Update to Confirmed Status
    $updateStmt = $pdo->prepare("
        UPDATE bookings 
        SET booking_status = 'confirmed', 
            payment_status = 'paid' 
        WHERE id = ?
    ");
    $updateStmt->execute([$booking['id']]);

    // 6. Record verified payment in payments table
    $gatewayLabel = razorpay_is_live() ? 'Razorpay Gateway' : 'Razorpay Test Mode';
    $paymentStmt = $pdo->prepare("
        INSERT INTO payments (
            booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
            razorpay_signature, payment_method, amount, payment_status,
            card_network, masked_account, payment_response, created_at
        ) VALUES (
            ?, ?, ?, ?,
            ?, 'razorpay', ?, 'success',
            ?, ?, 'Verified HMAC-SHA256 signature successfully', NOW()
        )
    ");
    $paymentStmt->execute([
        $booking['id'],
        $paymentId,
        $orderId,
        $paymentId,
        $signature,
        $booking['grand_total'],
        $gatewayLabel,
        $gatewayLabel
    ]);

    $pdo->commit();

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
