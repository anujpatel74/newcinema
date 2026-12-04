<?php
/**
 * CINEMA BOOKING - Razorpay Webhook Handler
 * Idempotently processes asynchronous payment events:
 *   - order.paid
 *   - payment.captured
 *   - payment.failed
 * 
 * Verifies authenticity via X-Razorpay-Signature HMAC-SHA256 header.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';

// Webhooks must be POST requests
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$rawPayload = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

if (empty($rawPayload) || empty($signature)) {
    http_response_code(400);
    exit('Missing webhook payload or signature');
}

// 1. Verify HMAC-SHA256 Signature using Webhook Secret
if (!razorpay_verify_webhook_signature($rawPayload, $signature)) {
    error_log("[SECURITY ALERT] Invalid Razorpay Webhook signature received.");
    http_response_code(400);
    exit('Invalid webhook signature');
}

$event = json_decode($rawPayload, true);
if (!is_array($event) || empty($event['event'])) {
    http_response_code(400);
    exit('Invalid JSON event structure');
}

$eventType = $event['event'];
$pdo = getDBConnection();

try {
    if (in_array($eventType, ['order.paid', 'payment.captured'])) {
        $paymentData = $event['payload']['payment']['entity'] ?? [];
        $orderId = $paymentData['order_id'] ?? ($event['payload']['order']['entity']['id'] ?? '');
        $paymentId = $paymentData['id'] ?? '';
        $amountInPaise = (int)($paymentData['amount'] ?? 0);
        $amountInRupees = $amountInPaise / 100;
        $method = $paymentData['method'] ?? 'razorpay';

        if (!empty($orderId)) {
            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE razorpay_order_id = ? LIMIT 1 FOR UPDATE");
            $pdo->beginTransaction();
            $stmt->execute([$orderId]);
            $booking = $stmt->fetch();

            if ($booking) {
                // If already confirmed, acknowledge idempotently
                if ($booking['booking_status'] === 'confirmed') {
                    $pdo->rollBack();
                    http_response_code(200);
                    echo json_encode(['status' => 'already_processed']);
                    exit;
                }

                // Update booking to confirmed
                $update = $pdo->prepare("
                    UPDATE bookings 
                    SET booking_status = 'confirmed', 
                        payment_status = 'paid' 
                    WHERE id = ?
                ");
                $update->execute([$booking['id']]);

                // Record payment in payments table
                $payStmt = $pdo->prepare("
                    INSERT INTO payments (
                        booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
                        razorpay_signature, payment_method, amount, payment_status,
                        card_network, masked_account, payment_response, created_at
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, 'success',
                        'Razorpay Webhook', ?, ?, NOW()
                    )
                ");
                $payStmt->execute([
                    $booking['id'],
                    $paymentId ?: ('WH-' . uniqid()),
                    $orderId,
                    $paymentId,
                    'webhook-verified',
                    $method,
                    $amountInRupees,
                    $paymentData['vpa'] ?? ($paymentData['bank'] ?? 'Razorpay Webhook'),
                    json_encode(['event' => $eventType, 'webhook_id' => $event['id'] ?? ''])
                ]);

                $pdo->commit();
                error_log("[RAZORPAY WEBHOOK] Booking {$booking['booking_reference']} confirmed via webhook event: {$eventType}");
            } else {
                $pdo->rollBack();
            }
        }
    } elseif ($eventType === 'payment.failed') {
        $paymentData = $event['payload']['payment']['entity'] ?? [];
        $orderId = $paymentData['order_id'] ?? '';

        if (!empty($orderId)) {
            $stmt = $pdo->prepare("
                UPDATE bookings 
                SET booking_status = 'payment_failed', 
                    payment_status = 'failed' 
                WHERE razorpay_order_id = ? AND booking_status = 'pending'
            ");
            $stmt->execute([$orderId]);
            error_log("[RAZORPAY WEBHOOK] Order {$orderId} marked as payment_failed");
        }
    }

    http_response_code(200);
    echo json_encode(['status' => 'success', 'event' => $eventType]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[RAZORPAY WEBHOOK ERROR] " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal Server Error']);
}
