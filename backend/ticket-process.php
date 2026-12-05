<?php
/**
 * CINEMA BOOKING - Ticket Processing & Retrieval Backend
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';
require_once __DIR__ . '/../includes/refund-service.php';

/**
 * Fetch complete details for a booking reference
 */
function get_booking_details_by_ref(string $reference): ?array {
    $pdo = getDBConnection();

    $stmt = $pdo->prepare("
        SELECT b.*,
               u.full_name AS user_name, u.email AS user_email, u.phone AS user_phone,
               s.show_date, s.show_time,
               m.id AS movie_id, m.title AS movie_title, m.poster_url, m.certificate, m.duration_mins, m.language,
               t.name AS theatre_name, t.address AS theatre_address,
               sc.screen_name, sc.screen_type,
               p.transaction_ref, p.razorpay_payment_id, p.razorpay_order_id, p.payment_method, p.card_network, p.masked_account, p.created_at AS payment_date
        FROM bookings b
        JOIN users u ON b.user_id = u.id
        JOIN shows s ON b.show_id = s.id
        JOIN movies m ON s.movie_id = m.id
        JOIN theatres t ON s.theatre_id = t.id
        JOIN screens sc ON s.screen_id = sc.id
        LEFT JOIN payments p ON p.id = (
            SELECT p2.id FROM payments p2
            WHERE p2.booking_id = b.id
            ORDER BY CASE WHEN p2.payment_status IN ('success', 'refunded') THEN 0 ELSE 1 END, p2.id DESC
            LIMIT 1
        )
        WHERE b.booking_reference = ?
        LIMIT 1
    ");
    $stmt->execute([$reference]);
    $booking = $stmt->fetch();

    if (!$booking) {
        return null;
    }

    // Fetch seats associated with this booking
    $seatStmt = $pdo->prepare("
        SELECT bs.* 
        FROM booking_seats bs
        WHERE bs.booking_id = ?
        ORDER BY bs.seat_code ASC
    ");
    $seatStmt->execute([$booking['id']]);
    $booking['seats'] = $seatStmt->fetchAll();

    return $booking;
}

// Handle Cancel Booking action if triggered via POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'cancel_booking') {
    $isAdmin = is_admin_logged_in();
    $isUser  = is_logged_in();

    if (!$isUser && !$isAdmin) {
        redirect(base_url('login.php'));
    }

    $defaultReturn = ($isAdmin && !$isUser) ? base_url('admin/bookings.php') : base_url('my-bookings.php');
    $returnUrl = sanitize_redirect_url($_POST['redirect_to'] ?? '', $defaultReturn);

    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security token invalid.');
        redirect($returnUrl);
    }

    $ref = trim($_POST['booking_reference'] ?? '');
    $booking = $ref !== '' ? get_booking_details_by_ref($ref) : null;
    $isOwner = $isUser && $booking && ((int)$booking['user_id'] === (int)($_SESSION['user_id'] ?? 0));

    if ($booking && ($isOwner || $isAdmin)) {
        if ($booking['booking_status'] !== 'confirmed') {
            set_flash('warning', "Booking #{$ref} is already {$booking['booking_status']} and cannot be cancelled.");
            redirect($returnUrl);
        }

        if (strtotime($booking['show_date'] . ' ' . $booking['show_time']) < time()) {
            set_flash('danger', 'Past show bookings cannot be cancelled.');
            redirect($returnUrl);
        }

        $pdo = getDBConnection();
        $isPaidGatewayBooking = (
            ($booking['payment_status'] ?? '') === 'paid'
            && !is_demo_payment($booking)
            && !empty($booking['razorpay_payment_id'])
        );

        $pdo->beginTransaction();

        try {
            if ($isPaidGatewayBooking) {
                // Step 1: Atomically cancel booking, free seats, keep payment as 'refund_pending' (NEVER 'failed'), and create idempotent refund row
                $bLock = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND booking_status = 'confirmed' LIMIT 1 FOR UPDATE");
                $bLock->execute([$booking['id']]);
                $lockedBooking = $bLock->fetch();
                if (!$lockedBooking) {
                    $pdo->rollBack();
                    set_flash('warning', "Booking #{$ref} is no longer active.");
                    redirect($returnUrl);
                }

                $pdo->prepare("
                    UPDATE bookings
                    SET booking_status = 'cancelled',
                        payment_status = 'refund_pending'
                    WHERE id = ?
                ")->execute([$booking['id']]);

                $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?")->execute([$booking['id']]);

                $rec = ensure_captured_payment_and_queue_refund($pdo, $lockedBooking, [
                    'razorpay_payment_id' => (string)$booking['razorpay_payment_id'],
                    'razorpay_order_id'   => (string)($booking['razorpay_order_id'] ?? ''),
                    'amount'              => (float)$booking['grand_total'],
                    'payment_method'      => (string)($booking['payment_method'] ?? 'razorpay')
                ], 'booking_cancellation');

                $pdo->commit();

                // Step 2: Execute / verify Razorpay refund OUTSIDE transaction (NEVER show as refunded until Razorpay confirms processed)
                if ($rec['already_refunded']) {
                    set_flash('success', "Booking #{$ref} was cancelled and refund was already confirmed.");
                } else {
                    $rfRes = process_or_retry_razorpay_refund($pdo, $rec['refund_row_id']);
                    if ($rfRes['ok'] && $rfRes['state'] === 'processed') {
                        set_flash('success', "Booking #{$ref} cancelled and Razorpay refund {$rfRes['refund_id']} confirmed.");
                    } elseif ($rfRes['state'] === 'refund_pending') {
                        set_flash('warning', "Booking #{$ref} cancelled. Refund {$rfRes['refund_id']} is pending Razorpay confirmation.");
                    } else {
                        set_flash('warning', "Booking #{$ref} cancelled, but Razorpay refund requires retry (status: Refund Pending). Our team can retry cleanly without double-charging.");
                    }
                }
            } else {
                // Demo / offline booking cancellation
                $stmt = $pdo->prepare("
                    UPDATE bookings
                    SET booking_status = 'cancelled',
                        payment_status = IF(payment_status = 'paid', 'refunded', payment_status)
                    WHERE id = ? AND booking_status = 'confirmed'
                ");
                $stmt->execute([$booking['id']]);

                $stmt = $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?");
                $stmt->execute([$booking['id']]);

                $stmt = $pdo->prepare("UPDATE payments SET payment_status = 'refunded' WHERE booking_id = ? AND payment_status IN ('success', 'refund_pending')");
                $stmt->execute([$booking['id']]);

                $pdo->commit();
                set_flash('success', "Booking #{$ref} was cancelled successfully. Demo refund initiated.");
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Booking cancellation error: " . $e->getMessage());
            set_flash('danger', 'Unable to cancel booking at this moment due to a technical error. Please try again.');
        }
    } else {
        set_flash('danger', 'Unauthorized or booking not found.');
    }

    redirect($returnUrl);
}

