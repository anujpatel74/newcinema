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
require_once __DIR__ . '/../includes/refund-service.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/ticket-process.php';

// Webhooks must be POST requests
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

if (!razorpay_is_webhook_configured()) {
    error_log('[RAZORPAY WEBHOOK ERROR] RAZORPAY_WEBHOOK_SECRET is not configured.');
    http_response_code(503);
    exit('Webhook secret not configured');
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

$eventType = trim((string)$event['event']);
$eventId = trim((string)($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? ($event['id'] ?? '')));
if ($eventId === '') {
    $eventId = 'hash_' . hash('sha256', $rawPayload);
}
$eventId = substr($eventId, 0, 120);

$metaPayment = $event['payload']['payment']['entity'] ?? [];
$metaRefund  = $event['payload']['refund']['entity'] ?? [];
$metaOrder   = $event['payload']['order']['entity'] ?? [];
$metaPayId   = substr(trim((string)($metaRefund['payment_id'] ?? ($metaPayment['id'] ?? ''))), 0, 100);
$metaOrderId = substr(trim((string)($metaPayment['order_id'] ?? ($metaOrder['id'] ?? ''))), 0, 100);

$pdo = getDBConnection();

if (!function_exists('webhook_stale_seconds')) {
    function webhook_stale_seconds(): int {
        $isProd = defined('APP_IS_PRODUCTION') && APP_IS_PRODUCTION;
        if (!$isProd) {
            $raw = razorpay_get_credential('WEBHOOK_STALE_SECONDS', '');
            if ($raw !== '' && ctype_digit($raw)) {
                return max(1, min(300, (int)$raw));
            }
        }
        return 60;
    }

    function claim_webhook_event(PDO $pdo, string $eventId, string $eventType, ?string $payId, ?string $orderId): array {
        $staleSeconds = webhook_stale_seconds();
        $claimToken = bin2hex(random_bytes(16));

        // Step 1: Atomic lock-free INSERT IGNORE prevents InnoDB gap-lock deadlocks (SQLSTATE 40001)
        // when two simultaneous requests claim the same brand-new event_id concurrently.
        $ins = $pdo->prepare("
            INSERT IGNORE INTO razorpay_webhook_events (
                event_id, event_type, razorpay_payment_id, razorpay_order_id,
                processing_status, processing_token, processing_started_at, attempt_count, created_at
            ) VALUES (?, ?, ?, ?, 'processing', ?, NOW(), 1, NOW())
        ");
        $ins->execute([$eventId, substr($eventType, 0, 80), $payId, $orderId, $claimToken]);
        if ($ins->rowCount() === 1) {
            return ['claimed' => true, 'duplicate_status' => '', 'processing_token' => $claimToken];
        }

        // Step 2: Row already exists — lock ONLY the existing record via FOR UPDATE (record lock, no gap lock).
        $pdo->beginTransaction();
        try {
            $sel = $pdo->prepare("
                SELECT *, TIMESTAMPDIFF(SECOND, COALESCE(processing_started_at, created_at), NOW()) AS lock_age_secs
                FROM razorpay_webhook_events
                WHERE event_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $sel->execute([$eventId]);
            $existing = $sel->fetch();

            if ($existing) {
                $st = (string)$existing['processing_status'];
                if ($st === 'processed' || $st === 'ignored') {
                    $pdo->commit();
                    return ['claimed' => false, 'duplicate_status' => $st, 'processing_token' => ''];
                }
                if ($st === 'processing') {
                    $age = $existing['lock_age_secs'] !== null ? (int)$existing['lock_age_secs'] : 999999;
                    if ($age < $staleSeconds) {
                        $pdo->commit();
                        return ['claimed' => false, 'duplicate_status' => 'processing', 'processing_token' => ''];
                    }
                    error_log("[RAZORPAY WEBHOOK RECOVERY] Reclaiming abandoned processing event {$eventId} (age={$age}s)");
                }
                $pdo->prepare("
                    UPDATE razorpay_webhook_events
                    SET event_type = ?,
                        razorpay_payment_id = COALESCE(?, razorpay_payment_id),
                        razorpay_order_id = COALESCE(?, razorpay_order_id),
                        processing_status = 'processing',
                        processing_token = ?,
                        processing_started_at = NOW(),
                        attempt_count = attempt_count + 1,
                        error_message = NULL
                    WHERE id = ?
                ")->execute([substr($eventType, 0, 80), $payId, $orderId, $claimToken, (int)$existing['id']]);
            }

            $pdo->commit();
            return ['claimed' => true, 'duplicate_status' => '', 'processing_token' => $claimToken];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    function finish_webhook_event(PDO $pdo, string $eventId, string $status, ?string $errorMessage = null, ?string $claimToken = null): bool {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $GLOBALS['__webhook_finished'] = true;

        if ($claimToken !== null && $claimToken !== '') {
            $stmt = $pdo->prepare("
                UPDATE razorpay_webhook_events
                SET processing_status = ?,
                    error_message = ?,
                    processing_token = NULL,
                    processing_started_at = NULL,
                    processed_at = CASE WHEN ? IN ('processed', 'ignored') THEN NOW() ELSE processed_at END
                WHERE event_id = ? AND processing_status = 'processing' AND processing_token = ?
            ");
            $stmt->execute([
                $status,
                $errorMessage !== null ? substr($errorMessage, 0, 500) : null,
                $status,
                $eventId,
                $claimToken
            ]);
            return $stmt->rowCount() > 0;
        }

        $stmt = $pdo->prepare("
            UPDATE razorpay_webhook_events
            SET processing_status = ?,
                error_message = ?,
                processing_token = NULL,
                processing_started_at = NULL,
                processed_at = CASE WHEN ? IN ('processed', 'ignored') THEN NOW() ELSE processed_at END
            WHERE event_id = ?
        ");
        $stmt->execute([
            $status,
            $errorMessage !== null ? substr($errorMessage, 0, 500) : null,
            $status,
            $eventId
        ]);
        return $stmt->rowCount() > 0;
    }
}

try {
    $claim = claim_webhook_event(
        $pdo,
        $eventId,
        $eventType,
        $metaPayId !== '' ? $metaPayId : null,
        $metaOrderId !== '' ? $metaOrderId : null
    );
} catch (Throwable $claimEx) {
    error_log('[RAZORPAY WEBHOOK CLAIM ERROR] ' . $claimEx->getMessage());
    header('Retry-After: 5');
    http_response_code(503);
    echo json_encode(['error' => 'Temporary webhook lock contention; retry shortly', 'retryable' => true]);
    exit;
}
if (!$claim['claimed']) {
    if ($claim['duplicate_status'] === 'processing') {
        // NEVER return HTTP 200 while in 'processing' — original worker may have crashed or is mid-flight!
        // HTTP 503 forces Razorpay retry cleanly while preventing concurrent duplicate execution.
        header('Retry-After: 5');
        http_response_code(503);
        echo json_encode([
            'status'          => 'event_processing_in_progress',
            'retryable'       => true,
            'event_id'        => $eventId,
            'previous_status' => 'processing'
        ]);
        exit;
    }
    http_response_code(200);
    echo json_encode([
        'status'          => 'duplicate_event_ignored',
        'event_id'        => $eventId,
        'previous_status' => $claim['duplicate_status']
    ]);
    exit;
}

$evtClaimToken = (string)$claim['processing_token'];
$GLOBALS['__webhook_finished'] = false;
$verifiedCapturedContext = null;
$handledEvent = false;

register_shutdown_function(static function () use ($pdo, $eventId, $evtClaimToken, &$verifiedCapturedContext): void {
    if (!empty($GLOBALS['__webhook_finished'])) {
        return;
    }
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_array($verifiedCapturedContext)) {
            $pdo->beginTransaction();
            ensure_captured_payment_and_queue_refund(
                $pdo,
                $verifiedCapturedContext['booking'],
                $verifiedCapturedContext['pay_info'],
                'webhook_worker_crash_recovery'
            );
            $pdo->commit();
        }
        finish_webhook_event(
            $pdo,
            $eventId,
            'failed',
            'Webhook worker crashed or exited abnormally before completion',
            $evtClaimToken
        );
    } catch (Throwable $ignored) {
    }
});

try {
    if (in_array($eventType, ['order.paid', 'payment.captured'], true)) {
        $handledEvent = true;
        $paymentData = $event['payload']['payment']['entity'] ?? [];
        $orderId = (string)($paymentData['order_id'] ?? ($event['payload']['order']['entity']['id'] ?? ''));
        $paymentId = (string)($paymentData['id'] ?? '');
        $amountInPaise = (int)($paymentData['amount'] ?? 0);
        $amountInRupees = $amountInPaise / 100;
        $currency = strtoupper(trim((string)($paymentData['currency'] ?? '')));
        $payStatus = strtolower(trim((string)($paymentData['status'] ?? '')));
        $method = (string)($paymentData['method'] ?? 'razorpay');

        if ($orderId === '' || $paymentId === '') {
            finish_webhook_event($pdo, $eventId, 'ignored', 'Missing Razorpay order or payment ID', $evtClaimToken);
            http_response_code(400);
            echo json_encode(['error' => 'Missing Razorpay order or payment ID']);
            exit;
        }

        if (stripos($paymentId, 'DEMO') === 0 || stripos($orderId, 'DEMO') === 0) {
            error_log("[RAZORPAY WEBHOOK REJECTED] Rejected DEMO reference in Razorpay webhook ({$paymentId} / {$orderId})");
            finish_webhook_event($pdo, $eventId, 'ignored', 'Demo reference rejected from Razorpay webhook', $evtClaimToken);
            http_response_code(400);
            echo json_encode(['error' => 'Demo transaction references cannot be processed as Razorpay-verified payments.']);
            exit;
        }

        if ($payStatus !== '' && $payStatus !== 'captured') {
            error_log("[RAZORPAY WEBHOOK ALERT] Non-captured status '{$payStatus}' for payment {$paymentId}");
            finish_webhook_event($pdo, $eventId, 'ignored', "Payment not captured ({$payStatus})", $evtClaimToken);
            http_response_code(400);
            echo json_encode(['error' => 'Payment not captured']);
            exit;
        }

        if ($currency === '' || $currency !== strtoupper(RAZORPAY_CURRENCY)) {
            error_log("[RAZORPAY WEBHOOK ALERT] Missing or mismatched currency '{$currency}' for payment {$paymentId}");
            finish_webhook_event($pdo, $eventId, 'ignored', "Payment currency mismatch ({$currency})", $evtClaimToken);
            http_response_code(400);
            echo json_encode(['error' => 'Payment currency mismatch']);
            exit;
        }

        // Cross-verify against Razorpay REST API outside transaction when API credentials are active
        if (razorpay_is_configured()) {
            $apiVerify = razorpay_fetch_payment($paymentId);
            if (!$apiVerify['success'] || !is_array($apiVerify['payment'])) {
                error_log("[RAZORPAY WEBHOOK ERROR] Could not cross-verify payment {$paymentId} via Razorpay API");
                finish_webhook_event($pdo, $eventId, 'failed', 'Unable to cross-verify payment with Razorpay API', $evtClaimToken);
                http_response_code(502);
                echo json_encode(['error' => 'Unable to cross-verify payment with Razorpay API']);
                exit;
            }
            $rp = $apiVerify['payment'];
            if (($rp['id'] ?? '') !== $paymentId
                || ($rp['order_id'] ?? '') !== $orderId
                || strtolower((string)($rp['status'] ?? '')) !== 'captured'
                || strtoupper((string)($rp['currency'] ?? '')) !== strtoupper(RAZORPAY_CURRENCY)
                || abs((int)($rp['amount'] ?? 0) - $amountInPaise) > 1
            ) {
                error_log("[SECURITY ALERT] Webhook payload disagreed with Razorpay API for {$paymentId}");
                finish_webhook_event($pdo, $eventId, 'ignored', 'Webhook payload failed Razorpay API cross-check', $evtClaimToken);
                http_response_code(400);
                echo json_encode(['error' => 'Webhook payload failed Razorpay API cross-check']);
                exit;
            }
            $method = (string)($rp['method'] ?? $method);
        }

        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE razorpay_order_id = ? LIMIT 1 FOR UPDATE");
        $pdo->beginTransaction();
        $stmt->execute([$orderId]);
        $booking = $stmt->fetch();

        if ($booking) {
            // If already confirmed, acknowledge idempotently
            if ($booking['booking_status'] === 'confirmed') {
                $pdo->rollBack();
                finish_webhook_event($pdo, $eventId, 'processed', null, $evtClaimToken);
                http_response_code(200);
                echo json_encode(['status' => 'already_processed']);
                exit;
            }

            // Require matching server order ID on booking
            if (empty($booking['razorpay_order_id']) || !hash_equals((string)$booking['razorpay_order_id'], $orderId)) {
                $pdo->rollBack();
                finish_webhook_event($pdo, $eventId, 'ignored', 'Order ID mismatch', $evtClaimToken);
                http_response_code(400);
                echo json_encode(['error' => 'Order ID mismatch']);
                exit;
            }

            // Validate paid amount matches server grand_total within 1 paisa tolerance
            if (abs($amountInRupees - (float)$booking['grand_total']) > 0.01) {
                $pdo->rollBack();
                error_log("[RAZORPAY WEBHOOK ALERT] Amount mismatch for booking {$booking['booking_reference']}: paid {$amountInRupees}, expected {$booking['grand_total']}");
                finish_webhook_event($pdo, $eventId, 'ignored', 'Payment amount mismatch', $evtClaimToken);
                http_response_code(400);
                echo json_encode(['error' => 'Payment amount mismatch']);
                exit;
            }

            // Save verified captured context so even an unexpected downstream failure never loses captured money
            $verifiedCapturedContext = [
                'booking'  => $booking,
                'pay_info' => [
                    'razorpay_payment_id' => $paymentId,
                    'razorpay_order_id'   => $orderId,
                    'amount'              => $amountInRupees,
                    'payment_method'      => $method,
                    'card_network'        => 'Razorpay Webhook',
                    'masked_account'      => (string)($paymentData['vpa'] ?? ($paymentData['bank'] ?? 'Razorpay Webhook')),
                    'payment_response'    => json_encode(['event' => $eventType, 'event_id' => $eventId])
                ]
            ];

            $needsLateRefund = false;
            $lateReason = '';

            // Never confirm cancelled, expired, or failed bookings whose seats were released
            if (in_array($booking['booking_status'], ['cancelled', 'expired', 'payment_failed'], true)) {
                $needsLateRefund = true;
                $lateReason = 'late_payment_terminal_booking';
            } elseif (!empty($booking['expires_at']) && strtotime($booking['expires_at']) < time()) {
                // Hold window expired cleanly: release seats and mark booking expired (payment captured -> refund_pending)
                $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$booking['id']]);
                $pdo->prepare("UPDATE bookings SET booking_status = 'expired', payment_status = 'refund_pending' WHERE id = ?")->execute([$booking['id']]);
                $needsLateRefund = true;
                $lateReason = 'ignored_hold_expired';
            }

            if (!$needsLateRefund) {
                $heldSeatStmt = $pdo->prepare("SELECT seat_id FROM booking_seats WHERE booking_id = ? FOR UPDATE");
                $heldSeatStmt->execute([$booking['id']]);
                $seatIds = $heldSeatStmt->fetchAll(PDO::FETCH_COLUMN);

                if (empty($seatIds)) {
                    $needsLateRefund = true;
                    $lateReason = 'ignored_no_seats';
                } else {
                    $ph = implode(',', array_fill(0, count($seatIds), '?'));
                    $conflictStmt = $pdo->prepare("
                        SELECT COUNT(*) FROM booking_seats bs2
                        JOIN bookings b2 ON bs2.booking_id = b2.id
                        WHERE bs2.show_id = ?
                          AND bs2.seat_id IN ($ph)
                          AND bs2.booking_id != ?
                          AND (b2.booking_status = 'confirmed' OR (b2.booking_status = 'pending' AND b2.expires_at > NOW()))
                    ");
                    $conflictStmt->execute(array_merge([$booking['show_id']], $seatIds, [$booking['id']]));
                    if ((int)$conflictStmt->fetchColumn() > 0) {
                        $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$booking['id']]);
                        $pdo->prepare("UPDATE bookings SET booking_status = 'cancelled', payment_status = 'refund_pending' WHERE id = ?")->execute([$booking['id']]);
                        $needsLateRefund = true;
                        $lateReason = 'seat_conflict_prevented';
                    }
                }
            }

            if ($needsLateRefund) {
                // Record captured payment cleanly with 'refund_pending' (NEVER mark captured payment as 'failed')
                $rec = ensure_captured_payment_and_queue_refund($pdo, $booking, [
                    'razorpay_payment_id' => $paymentId,
                    'razorpay_order_id'   => $orderId,
                    'amount'              => $amountInRupees,
                    'payment_method'      => $method,
                    'card_network'        => 'Razorpay Webhook',
                    'masked_account'      => (string)($paymentData['vpa'] ?? ($paymentData['bank'] ?? 'Late Capture')),
                    'payment_response'    => json_encode(['event' => $eventType, 'late_reason' => $lateReason])
                ], $lateReason);
                $pdo->commit();

                if (!$rec['already_refunded'] && razorpay_is_configured()) {
                    try {
                        process_or_retry_razorpay_refund($pdo, $rec['refund_row_id']);
                    } catch (Throwable $refEx) {
                        error_log("[RAZORPAY WEBHOOK ALERT] Auto-refund exception preserved in refund_pending: " . $refEx->getMessage());
                    }
                }

                error_log("[RAZORPAY WEBHOOK ALERT] {$lateReason} for booking {$booking['booking_reference']} (Order {$orderId})");
                finish_webhook_event($pdo, $eventId, 'processed', null, $evtClaimToken);
                http_response_code(200);
                echo json_encode(['status' => $lateReason]);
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

            // Record payment idempotently in payments table (DB UNIQUE constraint also guards razorpay_payment_id)
            $dupStmt = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ? AND payment_status IN ('success', 'refunded') LIMIT 1");
            $dupStmt->execute([$booking['id']]);
            if (!$dupStmt->fetch()) {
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
                try {
                    $payStmt->execute([
                        $booking['id'],
                        $paymentId,
                        $orderId,
                        $paymentId,
                        'webhook-verified',
                        substr($method, 0, 50),
                        $amountInRupees,
                        substr((string)($paymentData['vpa'] ?? ($paymentData['bank'] ?? 'Razorpay Webhook')), 0, 50),
                        json_encode(['event' => $eventType, 'webhook_id' => $event['id'] ?? ''])
                    ]);
                } catch (PDOException $dupEx) {
                    if ($dupEx->getCode() !== '23000') {
                        throw $dupEx;
                    }
                }
            }

            $pdo->commit();
            $verifiedCapturedContext = null; // Capture safely persisted in DB
            error_log("[RAZORPAY WEBHOOK] Booking {$booking['booking_reference']} confirmed via webhook event: {$eventType}");

            $fullDetails = get_booking_details_by_ref($booking['booking_reference']);
            if ($fullDetails) {
                send_booking_confirmation_email($fullDetails);
            }
        } else {
            $pdo->rollBack();
            finish_webhook_event($pdo, $eventId, 'ignored', "Booking not found for order {$orderId}", $evtClaimToken);
            http_response_code(200);
            echo json_encode(['status' => 'ignored_unknown_order', 'event' => $eventType]);
            exit;
        }
    } elseif ($eventType === 'payment.failed') {
        $handledEvent = true;
        $paymentData = $event['payload']['payment']['entity'] ?? [];
        $orderId = (string)($paymentData['order_id'] ?? '');
        $paymentId = (string)($paymentData['id'] ?? '');
        $amountInRupees = ((int)($paymentData['amount'] ?? 0)) / 100;

        if ($orderId !== '') {
            $pdo->beginTransaction();
            $failSel = $pdo->prepare("SELECT id, expires_at, grand_total FROM bookings WHERE razorpay_order_id = ? AND booking_status = 'pending' FOR UPDATE");
            $failSel->execute([$orderId]);
            $failedBookings = $failSel->fetchAll();
            foreach ($failedBookings as $fb) {
                $holdExpired = !empty($fb['expires_at']) && strtotime($fb['expires_at']) <= time();
                if ($holdExpired) {
                    // Hold expired: safe to release seats
                    $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$fb['id']]);
                    $pdo->prepare("UPDATE bookings SET booking_status = 'payment_failed', payment_status = 'failed' WHERE id = ?")->execute([$fb['id']]);
                } else {
                    // Hold still active: DO NOT release seats so customer can retry another payment method!
                    if ($paymentId !== '') {
                        try {
                            $pdo->prepare("
                                INSERT INTO payments (
                                    booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
                                    razorpay_signature, payment_method, amount, payment_status,
                                    card_network, masked_account, payment_response, created_at
                                ) VALUES (
                                    ?, ?, ?, ?,
                                    'webhook-failed', ?, ?, 'failed',
                                    'Razorpay Webhook', 'Attempt Failed', ?, NOW()
                                )
                            ")->execute([
                                $fb['id'],
                                $paymentId,
                                $orderId,
                                $paymentId,
                                substr((string)($paymentData['method'] ?? 'razorpay'), 0, 50),
                                $amountInRupees > 0 ? $amountInRupees : (float)$fb['grand_total'],
                                json_encode(['event' => 'payment.failed', 'reason' => $paymentData['error_description'] ?? 'Payment attempt failed'])
                            ]);
                        } catch (PDOException $dupEx) {
                            if ($dupEx->getCode() !== '23000') {
                                throw $dupEx;
                            }
                        }
                    }
                }
            }
            $pdo->commit();
            error_log("[RAZORPAY WEBHOOK] Processed payment.failed for Order {$orderId} (active holds preserved for retry)");
        }
    } elseif (in_array($eventType, ['refund.processed', 'refund.created', 'refund.failed'], true)) {
        $handledEvent = true;
        $refundEntity = $event['payload']['refund']['entity'] ?? [];
        $paymentEntity = $event['payload']['payment']['entity'] ?? [];
        $paymentId = trim((string)($refundEntity['payment_id'] ?? ($paymentEntity['id'] ?? '')));
        $refundId  = trim((string)($refundEntity['id'] ?? ''));
        $entityStatus = strtolower(trim((string)($refundEntity['status'] ?? '')));
        $entityAmtPaise = (int)($refundEntity['amount'] ?? 0);
        $entityCurrency = strtoupper(trim((string)($refundEntity['currency'] ?? '')));

        if ($refundId !== '' && razorpay_is_configured()) {
            // Verify refund status & amount authoritatively via Razorpay API outside transaction
            $apiRef = razorpay_fetch_refund($refundId);
            if ($apiRef['success']) {
                if ($paymentId !== '' && $apiRef['payment_id'] !== '' && !hash_equals($paymentId, $apiRef['payment_id'])) {
                    finish_webhook_event($pdo, $eventId, 'ignored', "Gateway fetch payment_id mismatch ({$apiRef['payment_id']} vs {$paymentId})", $evtClaimToken);
                    http_response_code(200);
                    echo json_encode(['status' => 'refund_validation_rejected', 'reason' => 'payment_id_mismatch']);
                    exit;
                }
                if ($entityAmtPaise > 0 && $apiRef['amount'] > 0 && $apiRef['amount'] !== $entityAmtPaise) {
                    finish_webhook_event($pdo, $eventId, 'ignored', "Gateway fetch amount mismatch ({$apiRef['amount']} vs {$entityAmtPaise})", $evtClaimToken);
                    http_response_code(200);
                    echo json_encode(['status' => 'refund_validation_rejected', 'reason' => 'amount_mismatch']);
                    exit;
                }
                $entityStatus = $apiRef['status'] !== '' ? $apiRef['status'] : $entityStatus;
                if ($paymentId === '' && $apiRef['payment_id'] !== '') {
                    $paymentId = $apiRef['payment_id'];
                }
                if ($apiRef['amount'] > 0) {
                    $entityAmtPaise = $apiRef['amount'];
                }
                if (!empty($apiRef['currency'])) {
                    $entityCurrency = $apiRef['currency'];
                }
            } elseif (!empty($apiRef['uncertain']) || (int)$apiRef['http_code'] === 0 || (int)$apiRef['http_code'] >= 500) {
                finish_webhook_event($pdo, $eventId, 'failed', 'Transient failure fetching refund from Razorpay API: ' . $apiRef['error'], $evtClaimToken);
                header('Retry-After: 5');
                http_response_code(502);
                echo json_encode(['error' => 'Unable to verify refund via Razorpay API']);
                exit;
            }
        }

        if ($paymentId !== '') {
            $pdo->beginTransaction();
            $pSel = $pdo->prepare("SELECT * FROM payments WHERE razorpay_payment_id = ? LIMIT 1 FOR UPDATE");
            $pSel->execute([$paymentId]);
            $pRow = $pSel->fetch();
            if ($pRow) {
                $bSel = $pdo->prepare("SELECT * FROM bookings WHERE id = ? LIMIT 1 FOR UPDATE");
                $bSel->execute([$pRow['booking_id']]);
                $bRow = $bSel->fetch();
                if ($bRow) {
                    $rec = ensure_captured_payment_and_queue_refund($pdo, $bRow, [
                        'razorpay_payment_id' => $paymentId,
                        'razorpay_order_id'   => (string)($pRow['razorpay_order_id'] ?? ''),
                        'amount'              => (float)$pRow['amount']
                    ], 'webhook_refund_event');

                    $prSel = $pdo->prepare("
                        SELECT *, TIMESTAMPDIFF(SECOND, processing_started_at, NOW()) AS lock_age_secs
                        FROM payment_refunds WHERE id = ? LIMIT 1 FOR UPDATE
                    ");
                    $prSel->execute([$rec['refund_row_id']]);
                    $prRow = $prSel->fetch();

                    // Active worker protection: NEVER allow webhook update to overwrite an active worker's processing state!
                    if (!$rec['already_refunded'] && $prRow && $prRow['refund_status'] === 'processing') {
                        $rfLockAge = $prRow['lock_age_secs'] !== null ? (int)$prRow['lock_age_secs'] : 999999;
                        if ($rfLockAge < 120) {
                            append_refund_history(
                                $pdo,
                                $rec['refund_row_id'],
                                (int)$bRow['id'],
                                (int)$pRow['id'],
                                $refundId ?: null,
                                'webhook',
                                'processing',
                                'processing',
                                (float)$prRow['refund_amount'],
                                (string)$prRow['currency'],
                                (string)$prRow['processing_token'],
                                "Deferred {$eventType} webhook: active refund worker holds lock (age={$rfLockAge}s)"
                            );
                            $pdo->commit();
                            finish_webhook_event($pdo, $eventId, 'failed', "Active refund worker in progress (deferred {$eventType})", $evtClaimToken);
                            header('Retry-After: 5');
                            http_response_code(503);
                            echo json_encode(['status' => 'refund_worker_in_progress', 'retryable' => true]);
                            exit;
                        }
                    }

                    if (!$rec['already_refunded'] && $prRow) {
                        $gwCheck = validate_razorpay_refund_payload([
                            'refund_id'  => $refundId,
                            'payment_id' => $paymentId,
                            'amount'     => $entityAmtPaise,
                            'currency'   => $entityCurrency,
                            'status'     => $entityStatus,
                        ], $prRow, true, true);

                        if (!$gwCheck['valid']) {
                            $saved = record_refund_pending_or_failed($pdo, $rec['refund_row_id'], null, 'refund_pending', $gwCheck['reason'], false, null, true, 'webhook');
                            if (!$saved) {
                                $pdo->commit();
                                finish_webhook_event($pdo, $eventId, 'failed', "Concurrent refund worker fenced webhook validation ({$eventType})", $evtClaimToken);
                                header('Retry-After: 5');
                                http_response_code(503);
                                echo json_encode(['status' => 'refund_worker_in_progress', 'retryable' => true]);
                                exit;
                            }
                            $pdo->commit();
                            finish_webhook_event($pdo, $eventId, 'ignored', $gwCheck['reason'], $evtClaimToken);
                            http_response_code(200);
                            echo json_encode(['status' => 'refund_validation_rejected', 'reason' => $gwCheck['reason']]);
                            exit;
                        }

                        if ($entityStatus === 'processed') {
                            $applied = mark_refund_processed_atomic($pdo, $rec['refund_row_id'], $gwCheck['refund_id'], null, 'webhook');
                            if (!$applied) {
                                $pdo->commit();
                                finish_webhook_event($pdo, $eventId, 'failed', 'Concurrent refund worker holds active lock during refund.processed', $evtClaimToken);
                                header('Retry-After: 5');
                                http_response_code(503);
                                echo json_encode(['status' => 'refund_worker_in_progress', 'retryable' => true]);
                                exit;
                            }
                            $pdo->prepare("UPDATE bookings SET booking_status = 'cancelled' WHERE id = ? AND booking_status = 'confirmed'")->execute([$bRow['id']]);
                            $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$bRow['id']]);
                        } elseif ($entityStatus === 'failed' || $eventType === 'refund.failed') {
                            $failMsg = (string)($refundEntity['error_description'] ?? ($event['payload']['refund']['entity']['status'] ?? 'Gateway refund failed'));
                            record_refund_pending_or_failed($pdo, $rec['refund_row_id'], $gwCheck['refund_id'], 'failed', $failMsg, true, null, false, 'webhook');
                        } else {
                            // refund.created with 'pending' stays 'refund_pending' (NEVER mark refunded prematurely!)
                            record_refund_pending_or_failed($pdo, $rec['refund_row_id'], $gwCheck['refund_id'], 'refund_pending', "Razorpay refund status: " . ($entityStatus ?: 'pending'), true, null, false, 'webhook');
                        }
                    }
                }
            }
            $pdo->commit();
            error_log("[RAZORPAY WEBHOOK] Synchronized refund event {$eventType} ({$entityStatus}) for Payment {$paymentId}");
        }
    }

    finish_webhook_event(
        $pdo,
        $eventId,
        $handledEvent ? 'processed' : 'ignored',
        $handledEvent ? null : "Unhandled webhook event type: {$eventType}",
        $evtClaimToken
    );
    http_response_code(200);
    echo json_encode(['status' => $handledEvent ? 'success' : 'ignored', 'event' => $eventType, 'event_id' => $eventId]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (is_array($verifiedCapturedContext)) {
        try {
            $pdo->beginTransaction();
            ensure_captured_payment_and_queue_refund(
                $pdo,
                $verifiedCapturedContext['booking'],
                $verifiedCapturedContext['pay_info'],
                'webhook_event_processing_failed'
            );
            $pdo->commit();
        } catch (Throwable $preserveEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[RAZORPAY WEBHOOK CRITICAL] Could not preserve captured payment after failure: " . $preserveEx->getMessage());
        }
    }
    try {
        finish_webhook_event($pdo, $eventId, 'failed', $e->getMessage(), $evtClaimToken);
    } catch (Throwable $ignored) {
    }
    error_log("[RAZORPAY WEBHOOK ERROR] " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal Server Error']);
}
