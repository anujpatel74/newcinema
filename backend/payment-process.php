<?php
/**
 * CINEMA BOOKING - Academic Demo Payment Processor
 * Handles simulated UPI QR/VPA, RuPay/Card (with Demo OTP 123456), and NetBanking
 * for BCA practical demonstrations.
 *
 * NOTE: Real cryptographic payment verification is handled separately in
 * backend/razorpay-verify.php and backend/razorpay-webhook.php.
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/ticket-process.php';

if (!is_logged_in()) {
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) || (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') || isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => 'Please log in to complete your booking.'], 401);
    }
    set_flash('danger', 'Please log in to complete your purchase.');
    redirect(base_url('login.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(base_url('index.php'));
}

$token = $_POST['csrf_token'] ?? '';
if (!verify_csrf($token)) {
    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => 'Session security token expired. Please refresh and try again.'], 403);
    }
    set_flash('danger', 'Payment session timed out. Please try again.');
    redirect(base_url('payment.php'));
}

$checkout = $_SESSION['checkout_data'] ?? null;
if (!$checkout || empty($checkout['seats']) || empty($checkout['booking_reference'])) {
    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => 'No active booking session found.'], 400);
    }
    set_flash('warning', 'No active booking session found. Please select your show and seats.');
    redirect(base_url('movies.php'));
}

if (!are_demo_payments_enabled()) {
    $disabledMsg = razorpay_is_live()
        ? 'Simulated demo payments are disabled while live Razorpay mode is active. Please use official Razorpay Checkout.'
        : 'Simulated demo payments are disabled. Enable ALLOW_DEMO_PAYMENT=true for demo checkout, or use official Razorpay Checkout.';
    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => $disabledMsg], 403);
    }
    set_flash('danger', $disabledMsg);
    redirect(base_url('payment.php'));
}

$rateKey = (string)($checkout['booking_reference'] ?? ($_SESSION['user_id'] ?? 'guest'));
$demoWait = check_login_rate_limit('demo_payment', $rateKey, 10, 300);
if ($demoWait > 0) {
    $rlMsg = "Too many failed demo payment attempts. Please wait {$demoWait} seconds before retrying.";
    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => $rlMsg], 429);
    }
    set_flash('danger', $rlMsg);
    redirect(base_url('payment.php'));
}

$pdo = getDBConnection();

try {
    $pdo->beginTransaction();

    $bookingRef = $checkout['booking_reference'];
    $postedRef = trim($_POST['booking_reference'] ?? '');
    if ($postedRef !== '' && $postedRef !== $bookingRef) {
        $pdo->rollBack();
        throw new Exception('Submitted booking reference does not match active checkout session.');
    }
    $userId = (int)$_SESSION['user_id'];

    // 1. Lock pending booking row
    $stmt = $pdo->prepare("
        SELECT id, booking_reference, user_id, show_id, grand_total, booking_status, expires_at, razorpay_order_id
        FROM bookings
        WHERE booking_reference = ? AND user_id = ?
        FOR UPDATE
    ");
    $stmt->execute([$bookingRef, $userId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        throw new Exception('Active booking reference not found or belongs to another user.');
    }

    // 2. Idempotency if already confirmed
    if ($booking['booking_status'] === 'confirmed') {
        $pdo->commit();
        unset($_SESSION['checkout_data']);
        $redirectUrl = base_url('confirmation.php?ref=' . urlencode($bookingRef));
        if (isset($_POST['is_ajax'])) {
            json_response(['success' => true, 'redirect' => $redirectUrl]);
        }
        redirect($redirectUrl);
    }

    // 2b. Reject terminal states (cancelled / expired / payment_failed)
    if (in_array($booking['booking_status'], ['cancelled', 'expired', 'payment_failed'], true)) {
        $pdo->commit();
        unset($_SESSION['checkout_data']);
        $errMsg = 'This booking reservation has already expired or been cancelled. Please select seats again.';
        if (isset($_POST['is_ajax'])) {
            json_response(['success' => false, 'message' => $errMsg, 'redirect' => base_url("seats.php?show_id={$booking['show_id']}")], 409);
        }
        set_flash('danger', $errMsg);
        redirect(base_url("seats.php?show_id={$booking['show_id']}"));
    }

    // 3. Enforce 10-minute seat hold expiry and release locked seats atomically
    if (!empty($booking['expires_at']) && strtotime($booking['expires_at']) < time()) {
        $delSeats = $pdo->prepare("DELETE FROM booking_seats WHERE booking_id = ?");
        $delSeats->execute([$booking['id']]);
        $updateStmt = $pdo->prepare("UPDATE bookings SET booking_status = 'expired', payment_status = 'failed' WHERE id = ?");
        $updateStmt->execute([$booking['id']]);
        $pdo->commit();
        unset($_SESSION['checkout_data']);

        $errMsg = 'Your 10-minute seat reservation window expired. Please select your seats again.';
        if (isset($_POST['is_ajax'])) {
            json_response(['success' => false, 'message' => $errMsg, 'redirect' => base_url("seats.php?show_id={$booking['show_id']}")], 410);
        }
        set_flash('danger', $errMsg);
        redirect(base_url("seats.php?show_id={$booking['show_id']}"));
    }

    // Verify seats are still actively held for this booking
    $seatCountStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_seats WHERE booking_id = ?");
    $seatCountStmt->execute([$booking['id']]);
    if ((int)$seatCountStmt->fetchColumn() <= 0 || (float)$booking['grand_total'] <= 0) {
        $pdo->rollBack();
        throw new Exception('Seat reservation is no longer intact. Please re-select your seats.');
    }

    // Optional Step 4 Customer Details validation & profile update when submitted from Checkout UI
    if (array_key_exists('customer_name', $_POST) || array_key_exists('customer_phone', $_POST)) {
        $custName  = trim((string)($_POST['customer_name'] ?? ''));
        $custEmail = trim((string)($_POST['customer_email'] ?? ''));
        $custPhone = trim((string)($_POST['customer_phone'] ?? ''));

        if (mb_strlen($custName) < 2) {
            throw new Exception('Please enter customer full name (minimum 2 characters).');
        }
        if ($custEmail !== '' && !filter_var($custEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Please enter a valid customer email address.');
        }
        $phoneDigits = preg_replace('/\D/', '', $custPhone);
        if (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15) {
            throw new Exception('Please enter a valid 10-digit mobile number.');
        }

        $updUser = $pdo->prepare("UPDATE users SET full_name = ?, phone = ? WHERE id = ?");
        $updUser->execute([substr($custName, 0, 120), substr($custPhone, 0, 20), $userId]);
        $_SESSION['user_name'] = substr($custName, 0, 120);
    }

    // 4. Validate and process selected Academic Demo method
    $paymentMethod = trim($_POST['payment_method'] ?? '');
    if (!in_array($paymentMethod, ['demo_instant', 'upi', 'card', 'netbanking'], true)) {
        throw new Exception('Please select a valid demo payment method (Demo Confirm, UPI, Card, or NetBanking).');
    }

    $storedMethod = ($paymentMethod === 'demo_instant') ? 'demo' : $paymentMethod;
    $cardNetwork = 'Demo Payment';
    $maskedAccount = '';
    $txnPrefix = 'DEMO';

    if ($paymentMethod === 'demo_instant') {
        $cardNetwork = 'Demo Checkout Simulation';
        $maskedAccount = 'Classroom Demo';
        $txnPrefix = 'DEMO-PASS';
    } elseif ($paymentMethod === 'upi') {
        $upiProviderRaw = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $_POST['upi_provider'] ?? 'UPI QR Demo'));
        $upiProvider = substr($upiProviderRaw !== '' ? $upiProviderRaw : 'UPI QR Demo', 0, 50);
        $upiId = trim($_POST['upi_id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9.\-_]{2,64}@[a-zA-Z0-9]{2,32}$/', $upiId)) {
            throw new Exception('Please enter a valid UPI ID (for example: student@okhdfcbank).');
        }
        $cardNetwork = 'Demo UPI (' . $upiProvider . ')';
        $maskedAccount = $upiId;
        $txnPrefix = 'DEMO-UPI';
    } elseif ($paymentMethod === 'card') {
        $rawCard = preg_replace('/\D/', '', $_POST['card_number'] ?? '');
        $cardHolder = trim($_POST['card_name'] ?? '');
        $otp = trim($_POST['otp'] ?? '');

        if (strlen($rawCard) < 13 || strlen($rawCard) > 19) {
            throw new Exception('Please enter a valid 13 to 19 digit card number.');
        }
        if (empty($cardHolder)) {
            throw new Exception('Cardholder name is required.');
        }
        if ($otp !== '123456') {
            throw new Exception('Invalid 3D-Secure Demo OTP. Enter 123456 to complete demo authorization.');
        }

        $cardType = 'RuPay';
        if (str_starts_with($rawCard, '4')) $cardType = 'Visa';
        elseif (str_starts_with($rawCard, '5')) $cardType = 'Mastercard';

        $last4 = substr($rawCard, -4);
        $cardNetwork = 'Demo ' . $cardType . ' Card';
        $maskedAccount = '•••• •••• •••• ' . $last4;
        $txnPrefix = 'DEMO-' . strtoupper($cardType);
    } elseif ($paymentMethod === 'netbanking') {
        $bankName = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $_POST['bank_name'] ?? ''));
        $bankName = substr($bankName, 0, 60);
        if (empty($bankName)) {
            throw new Exception('Please select a bank to simulate NetBanking.');
        }
        $cardNetwork = 'Demo NetBanking (' . $bankName . ')';
        $maskedAccount = 'Demo NetBanking A/C';
        $txnPrefix = 'DEMO-NB';
    }

    $transactionRef = $txnPrefix . '-' . strtoupper(bin2hex(random_bytes(3))) . '-' . rand(10, 99);

    // 5. Mark booking confirmed (Academic Demo Mode)
    $updateStmt = $pdo->prepare("
        UPDATE bookings
        SET booking_status = 'confirmed',
            payment_status = 'paid',
            razorpay_order_id = NULL
        WHERE id = ?
    ");
    $updateStmt->execute([$booking['id']]);

    // 6. Save transparent demo payment record idempotently (never stores full card number, CVV, or PIN)
    $dupDemoPay = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ? AND payment_status IN ('success', 'refunded') LIMIT 1");
    $dupDemoPay->execute([$booking['id']]);
    if (!$dupDemoPay->fetch()) {
        $payStmt = $pdo->prepare("
            INSERT INTO payments (
                booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
                payment_method, amount, payment_status, card_network, masked_account,
                payment_response, created_at
            ) VALUES (
                ?, ?, ?, ?,
                ?, ?, 'success', ?, ?,
                ?, NOW()
            )
        ");
        $payStmt->execute([
            $booking['id'],
            $transactionRef,
            null,
            null,
            $storedMethod,
            $booking['grand_total'],
            $cardNetwork,
            $maskedAccount,
            json_encode([
                'mode'      => 'academic_demo_simulation',
                'channel'   => $paymentMethod,
                'reference' => $transactionRef,
                'timestamp' => date('Y-m-d H:i:s')
            ])
        ]);
    }

    $pdo->commit();
    clear_login_rate_limit('demo_payment', $rateKey);
    unset($_SESSION['checkout_data']);

    // Optional SMTP confirmation email (never fakes delivery if SMTP unconfigured)
    $fullDetails = get_booking_details_by_ref($bookingRef);
    if ($fullDetails) {
        $mailRes = send_booking_confirmation_email($fullDetails);
        $_SESSION['last_email_status'] = array_merge($mailRes, ['ref' => $bookingRef]);
    }

    $redirectUrl = base_url('confirmation.php?ref=' . urlencode($bookingRef));

    if (isset($_POST['is_ajax'])) {
        json_response([
            'success'         => true,
            'message'         => 'Demo booking confirmed successfully!',
            'transaction_ref' => $transactionRef,
            'redirect'        => $redirectUrl
        ]);
    }

    set_flash('success', 'Demo ticket booking confirmed! Reference: ' . $bookingRef);
    redirect($redirectUrl);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Demo payment database error: " . $e->getMessage());
    $safeMsg = 'Unable to process demo payment right now due to a database error. Please try again.';
    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => $safeMsg], 500);
    }
    set_flash('danger', $safeMsg);
    redirect(base_url('payment.php'));
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    record_failed_login_attempt('demo_payment', $rateKey ?? 'guest', 10, 300);
    error_log("Demo payment validation error: " . $e->getMessage());

    if (isset($_POST['is_ajax'])) {
        json_response(['success' => false, 'message' => $e->getMessage()], 400);
    }

    set_flash('danger', $e->getMessage());
    redirect(base_url('payment.php'));
}
