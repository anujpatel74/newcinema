<?php
/**
 * CINEMA BOOKING - Checkout Hub (Academic Demo Mode + Real Razorpay Verification)
 * Clearly separates simulated Indian demo payment methods (for college viva / offline labs)
 * from cryptographic Razorpay Gateway verification (for real API testing).
 */

require_once __DIR__ . '/includes/auth-check.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/includes/qr-generator.php';

$checkout = $_SESSION['checkout_data'] ?? null;
if (!$checkout || empty($checkout['seats']) || empty($checkout['booking_reference'])) {
    set_flash('warning', 'Your booking session has expired or no seats were selected. Please choose your seats again.');
    redirect(base_url('movies.php'));
}

// Check 10-minute seat hold countdown
$timeRemaining = max(0, ($checkout['expires_at_timestamp'] ?? (time() + 600)) - time());
if ($timeRemaining <= 0) {
    unset($_SESSION['checkout_data']);
    set_flash('danger', 'Your 10-minute seat reservation window has expired. Please select your seats again.');
    redirect(base_url("seats.php?show_id={$checkout['show_id']}"));
}

$pageTitle = 'Checkout - ' . $checkout['movie_title'];
$user = current_user();
$pdo = getDBConnection();
$uDetailStmt = $pdo->prepare("SELECT full_name, email, phone FROM users WHERE id = ? LIMIT 1");
$uDetailStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
$uDetail = $uDetailStmt->fetch() ?: [];
$custName  = (string)($uDetail['full_name'] ?? ($user['full_name'] ?? ''));
$custEmail = (string)($uDetail['email'] ?? ($user['email'] ?? ''));
$custPhone = (string)($uDetail['phone'] ?? '');

$orderId = (string)($checkout['razorpay_order_id'] ?? '');
$razorpayConfigured = razorpay_is_configured();
$razorpayReady = $razorpayConfigured && $orderId !== '';
$isFallbackTestOrder = $razorpayReady && str_starts_with($orderId, 'order_test_');
$demoEnabled = are_demo_payments_enabled();
$defaultTab = ($demoEnabled && !$razorpayReady) ? 'upi' : 'razorpay';

// UPI intent QR payload tied to the booking reference and INR total (rendered offline locally)
$upiAmount = number_format((float)$checkout['grand_total'], 2, '.', '');
$upiVpa = 'cinemanetwork@icici';
$upiName = 'CINEMA BOOKING';
$upiRef = $checkout['booking_reference'];
$upiIntent = "upi://pay?pa={$upiVpa}&pn=" . urlencode($upiName) . "&am={$upiAmount}&tr={$upiRef}&cu=INR&tn=" . urlencode("Tickets {$upiRef}");
$upiQrUrl = generate_qr_data_uri($upiIntent, 180);

$checkoutJsConfig = [
    'csrfToken'           => csrf_token(),
    'bookingRef'          => (string)$checkout['booking_reference'],
    'timeRemaining'       => (int)$timeRemaining,
    'seatsRedirectUrl'    => base_url('seats.php?show_id=' . (int)$checkout['show_id']),
    'paymentProcessUrl'   => base_url('backend/payment-process.php'),
    'razorpayVerifyUrl'   => base_url('backend/razorpay-verify.php'),
    'razorpayReady'       => (bool)$razorpayReady,
    'razorpayKeyId'       => (string)($checkout['razorpay_key_id'] ?? ''),
    'amountPaise'         => (int)$checkout['amount_paise'],
    'description'         => (string)($checkout['movie_title'] . ' (' . $checkout['theatre_name'] . ')'),
    'imageUrl'            => asset_url('images/cinema-favicon.png'),
    'orderId'             => $orderId,
    'isFallbackTestOrder' => (bool)$isFallbackTestOrder,
    'isLive'              => razorpay_is_live(),
    'prefillName'         => (string)($user['full_name'] ?? 'Cinema Guest'),
    'prefillEmail'        => (string)($user['email'] ?? 'guest@example.com'),
];

$extraJs = '<script src="https://checkout.razorpay.com/v1/checkout.js"></script>'
         . '<script src="' . asset_url('js/payment.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5" id="paymentCheckoutApp" data-config="<?= htmlspecialchars(json_encode($checkoutJsConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>">
    <div class="page-header-wrap text-center mb-4">
        <div class="d-inline-flex align-items-center gap-2 mb-2 flex-wrap justify-content-center">
            <span class="badge-gold-soft px-3 py-1 fs-xs text-uppercase letter-spacing">Step 3 of 4</span>
            <span class="badge-dark-clean px-3 py-1 fs-xs"><i class="bi bi-shield-check text-gold me-1"></i><?= razorpay_is_live() ? 'Razorpay Live Gateway' : 'Razorpay Test Mode' ?><?= $demoEnabled ? ' &bull; Simulated Tabs: DEMO ONLY' : '' ?></span>
        </div>
        <h1 class="page-title">Checkout &amp; Payment</h1>
        <p class="page-subtitle"><?= $demoEnabled ? 'Complete payment via Razorpay (UPI, Cards &amp; NetBanking) or use clearly marked DEMO ONLY academic flows' : 'Complete payment securely via Razorpay (UPI, Cards, NetBanking &amp; Wallets)' ?></p>
    </div>

    <div class="row g-4 justify-content-center">
        <!-- Main Payment Channel Column -->
        <div class="col-lg-7">
            <div class="checkout-box mb-4">
                <!-- Live 10-Minute Seat Hold Countdown -->
                <div class="seat-timer-box mb-4" id="seatTimerBox">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-clock-history text-gold fs-5"></i>
                        <div>
                            <span class="text-white fw-bold d-block small">Seat Hold Active (Ref: <?= htmlspecialchars($checkout['booking_reference']) ?>)</span>
                            <span class="text-secondary fs-xs">Seats stay locked in MySQL until timer expires</span>
                        </div>
                    </div>
                    <div class="seat-timer-digits" id="timerDisplay">
                        <?= sprintf('%02d:%02d', floor($timeRemaining / 60), $timeRemaining % 60) ?>
                    </div>
                </div>

                <!-- Movie & Showtime Summary Strip -->
                <div class="d-flex gap-3 mb-4 pb-4 border-bottom border-secondary border-opacity-25">
                    <img src="<?= movie_poster_url($checkout['poster_url']) ?>" alt="<?= htmlspecialchars($checkout['movie_title']) ?>" style="width: 78px; height: 114px; aspect-ratio: 2/3; object-fit: cover; border-radius: 6px; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                    <div class="flex-grow-1">
                        <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                            <span class="badge-gold-soft fs-xs"><?= htmlspecialchars($checkout['certificate'] ?: 'UA') ?></span>
                            <span class="badge-dark-clean fs-xs"><?= htmlspecialchars($checkout['screen_type']) ?></span>
                            <span class="badge-dark-clean fs-xs"><?= htmlspecialchars($checkout['language'] ?? 'English') ?></span>
                        </div>
                        <h4 class="text-white fw-bold mb-1" style="font-size: 1.25rem;"><?= htmlspecialchars($checkout['movie_title']) ?></h4>
                        <div class="text-secondary small mb-1">
                            <i class="bi bi-building text-gold me-1"></i><?= htmlspecialchars($checkout['theatre_name']) ?>
                        </div>
                        <div class="text-secondary fs-xs">
                            <i class="bi bi-calendar-event text-gold me-1"></i><?= format_date($checkout['show_date'], 'D, d M Y') ?> &bull;
                            <i class="bi bi-clock text-gold me-1"></i><?= format_time($checkout['show_time']) ?> &bull;
                            <span class="text-light"><?= htmlspecialchars($checkout['screen_name']) ?></span>
                        </div>
                    </div>
                </div>

                <!-- Allocated Seats -->
                <div class="mb-4 pb-4 border-bottom border-secondary border-opacity-25">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-secondary small fw-semibold">Allocated Seats (<?= (int)$checkout['total_seats'] ?>):</span>
                        <span class="text-gold-light fs-xs"><?= htmlspecialchars($checkout['screen_name']) ?></span>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($checkout['seats'] as $st): ?>
                            <div class="d-flex align-items-center gap-2 px-3 py-2 rounded-2 bg-surface border border-secondary border-opacity-25">
                                <span class="text-gold-light fw-bold num-font">Seat <?= htmlspecialchars($st['seat_code']) ?></span>
                                <span class="badge-dark-clean fs-xs"><?= ucfirst($st['seat_type']) ?></span>
                                <span class="text-white small fw-semibold num-font">₹<?= number_format($st['price']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Step 4: Customer Details Verification -->
                <div class="mb-4 pb-4 border-bottom border-secondary border-opacity-25">
                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                        <h6 class="text-white fw-bold m-0"><i class="bi bi-person-vcard text-gold me-2"></i>Customer Details</h6>
                        <span class="badge-gold-soft fs-xs">Ticket &amp; Confirmation Recipient</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-4">
                            <label for="customerNameInput" class="form-label text-secondary fs-xs mb-1">Full Name</label>
                            <input type="text" id="customerNameInput" class="form-control cinematic-input form-control-sm" value="<?= htmlspecialchars($custName) ?>" placeholder="Full Name" required>
                        </div>
                        <div class="col-md-4">
                            <label for="customerEmailInput" class="form-label text-secondary fs-xs mb-1">Email Address</label>
                            <input type="email" id="customerEmailInput" class="form-control cinematic-input form-control-sm" value="<?= htmlspecialchars($custEmail) ?>" placeholder="email@example.com" required>
                        </div>
                        <div class="col-md-4">
                            <label for="customerPhoneInput" class="form-label text-secondary fs-xs mb-1">Mobile Number</label>
                            <input type="tel" id="customerPhoneInput" class="form-control cinematic-input form-control-sm" value="<?= htmlspecialchars($custPhone) ?>" placeholder="+91 9876543210" required>
                        </div>
                    </div>
                </div>

                <!-- Payment Status Messages -->
                <div id="paymentAlertArea"></div>

                <!-- Dual-Mode Explanation Note -->
                <div class="row g-2 mb-3">
                    <div class="<?= $demoEnabled ? 'col-md-6' : 'col-12' ?>">
                        <div class="p-2 px-3 rounded-2 bg-surface border border-gold fs-xs text-secondary h-100">
                            <div class="text-gold-light fw-bold mb-1"><i class="bi bi-shield-lock me-1"></i>Razorpay <?= razorpay_is_live() ? 'Live' : 'Test' ?> Mode</div>
                            <span>Supports real UPI, Cards &amp; NetBanking modals. Bookings confirm only after server HMAC-SHA256 verification.</span>
                        </div>
                    </div>
                    <?php if ($demoEnabled): ?>
                    <div class="col-md-6">
                        <div class="p-2 px-3 rounded-2 bg-surface border border-warning border-opacity-50 fs-xs text-secondary h-100">
                            <div class="text-warning fw-bold mb-1"><i class="bi bi-exclamation-diamond me-1"></i>Simulated Channels (DEMO ONLY)</div>
                            <span>Offline classroom demonstration flows tagged <code>DEMO-*</code>. No real money or bank gateway debit occurs.</span>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($demoEnabled): ?>
                <!-- Instant Classroom Demo Confirmation Box -->
                <div class="p-3 rounded-2 mb-3 bg-surface border border-warning border-opacity-50 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50 fs-xs">DEMO PAYMENT MODE</span>
                            <strong class="text-white small">Academic Viva Instant Checkout</strong>
                        </div>
                        <p class="text-secondary fs-xs mb-0">No real money transaction. Saves booking directly to MySQL and generates your ticket.</p>
                    </div>
                    <button type="button" id="btnDemoInstantConfirm" class="btn btn-gold btn-sm px-3 py-2 fw-bold flex-shrink-0">
                        <i class="bi bi-check2-circle me-1"></i>Confirm Demo Booking
                    </button>
                </div>
                <?php endif; ?>

                <!-- Payment Channel Tabs -->
                <div class="mb-3">
                    <div class="indian-pay-nav" role="tablist">
                        <button type="button" class="indian-pay-tab<?= $defaultTab === 'razorpay' ? ' active' : '' ?>" data-tab-target="tab-razorpay">
                            <i class="bi bi-shield-check text-gold"></i> Razorpay <?= razorpay_is_live() ? 'API' : 'Test Mode' ?>
                        </button>
                        <?php if ($demoEnabled): ?>
                        <button type="button" class="indian-pay-tab<?= $defaultTab === 'upi' ? ' active' : '' ?>" data-tab-target="tab-upi">
                            <i class="bi bi-qr-code text-warning"></i> UPI <span class="badge bg-warning bg-opacity-25 text-warning ms-1" style="font-size: 0.6rem;">DEMO ONLY</span>
                        </button>
                        <button type="button" class="indian-pay-tab" data-tab-target="tab-cards">
                            <i class="bi bi-credit-card text-warning"></i> Cards <span class="badge bg-warning bg-opacity-25 text-warning ms-1" style="font-size: 0.6rem;">DEMO ONLY</span>
                        </button>
                        <button type="button" class="indian-pay-tab" data-tab-target="tab-netbanking">
                            <i class="bi bi-bank text-warning"></i> NetBanking <span class="badge bg-warning bg-opacity-25 text-warning ms-1" style="font-size: 0.6rem;">DEMO ONLY</span>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($demoEnabled): ?>
                <!-- TAB 1: ACADEMIC DEMO - UPI & DYNAMIC QR -->
                <div class="pay-tab-content<?= $defaultTab === 'upi' ? '' : ' d-none' ?>" id="tab-upi">
                    <div class="upi-qr-card border border-warning border-opacity-25">
                        <div class="row g-4 align-items-center">
                            <div class="col-md-5 text-center">
                                <div class="upi-qr-box mb-2">
                                    <img src="<?= $upiQrUrl ?>" alt="Simulated UPI QR Code" style="width: 150px; height: 150px; object-fit: contain;">
                                </div>
                                <span class="npci-seal"><i class="bi bi-qr-code"></i> DEMO ONLY QR</span>
                            </div>
                            <div class="col-md-7 text-start">
                                <div class="d-flex justify-content-between align-items-center mb-1 gap-2 flex-wrap">
                                    <h6 class="text-white fw-bold m-0">UPI &amp; QR Simulation</h6>
                                    <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50 fs-xs">DEMO ONLY</span>
                                </div>
                                <p class="text-secondary fs-xs mb-3">
                                    Simulated UPI flow (<strong>DEMO ONLY</strong>) for offline project viva testing. No real debit occurs.
                                </p>

                                <form id="upiDemoForm" class="mb-3">
                                    <label class="form-label text-white fs-xs fw-bold mb-1">Enter Simulated UPI ID (VPA)</label>
                                    <div class="input-group mb-2">
                                        <span class="input-group-text bg-card-surface border-secondary border-opacity-25 text-gold"><i class="bi bi-at"></i></span>
                                        <input type="text" id="upiVpaInput" class="form-control cinematic-input" placeholder="e.g. student@okhdfcbank" value="student@okhdfcbank" required>
                                        <button type="submit" class="btn btn-gold px-3 fs-xs" id="btnDemoUpiVpa">
                                            Pay (DEMO ONLY)
                                        </button>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                        <span class="text-secondary fs-xs me-1">Handles:</span>
                                        <button type="button" class="btn btn-sm btn-outline-gold py-0 px-2 fs-xs" data-upi-handle="@okhdfcbank">@okhdfcbank</button>
                                        <button type="button" class="btn btn-sm btn-outline-gold py-0 px-2 fs-xs" data-upi-handle="@ybl">@ybl</button>
                                        <button type="button" class="btn btn-sm btn-outline-gold py-0 px-2 fs-xs" data-upi-handle="@paytm">@paytm</button>
                                    </div>
                                </form>

                                <button type="button" class="btn btn-outline-gold w-100 py-2 fs-xs fw-bold" id="btnSimulateQrDemo">
                                    <i class="bi bi-qr-code-scan text-gold me-1"></i> Simulate QR Scan &amp; Pay <?= format_currency($checkout['grand_total']) ?> (DEMO ONLY)
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- TAB 2: ACADEMIC DEMO - DEBIT / CREDIT CARD + 3D-SECURE OTP -->
                <div class="pay-tab-content d-none" id="tab-cards">
                    <div class="pay-channel-panel border border-warning border-opacity-25">
                        <div class="d-flex justify-content-between align-items-center mb-3 gap-2 flex-wrap">
                            <h6 class="text-white fw-bold m-0">RuPay / Visa / Mastercard Simulation</h6>
                            <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50 fs-xs">DEMO ONLY</span>
                        </div>

                        <div class="card-mockup mx-auto mb-4" style="max-width: 360px;">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div class="card-chip"></div>
                                <span id="cardNetworkBadge" class="badge-gold-soft fs-xs">RuPay</span>
                            </div>
                            <div class="card-number-display mb-3" id="displayCardNumber">6071 8923 4512 9012</div>
                            <div class="d-flex justify-content-between align-items-end fs-xs">
                                <div>
                                    <span class="text-secondary d-block text-uppercase" style="font-size: 0.65rem;">Cardholder</span>
                                    <strong id="displayCardHolder" class="text-white text-uppercase"><?= htmlspecialchars($user['full_name'] ?? 'MOVIE GUEST') ?></strong>
                                </div>
                                <div class="text-end">
                                    <span class="text-secondary d-block text-uppercase" style="font-size: 0.65rem;">Expires</span>
                                    <strong id="displayCardExpiry" class="text-white">12/28</strong>
                                </div>
                            </div>
                        </div>

                        <form id="cardDemoForm">
                            <div class="row g-3">
                                <div class="col-12">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="form-label text-white fs-xs fw-bold m-0">Card Number (Test Digits Only — DEMO ONLY)</label>
                                        <button type="button" class="btn btn-link text-gold-light p-0 fs-xs text-decoration-none" id="btnAutofillRuPay">
                                            <i class="bi bi-magic me-1"></i>Autofill RuPay Test Card
                                        </button>
                                    </div>
                                    <input type="text" id="inputCardNumber" class="form-control cinematic-input" placeholder="6071 XXXX XXXX XXXX" maxlength="19" value="6071 8923 4512 9012" required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-white fs-xs fw-bold mb-1">Cardholder Name</label>
                                    <input type="text" id="inputCardName" class="form-control cinematic-input" value="<?= htmlspecialchars($user['full_name'] ?? 'Movie Guest') ?>" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-white fs-xs fw-bold mb-1">Expiry (MM/YY)</label>
                                    <input type="text" id="inputCardExpiry" class="form-control cinematic-input text-center" maxlength="5" value="12/28" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-white fs-xs fw-bold mb-1">Demo CVV</label>
                                    <input type="password" id="inputCardCvv" class="form-control cinematic-input text-center" maxlength="4" value="123" required>
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-gold w-100 py-2">
                                        <i class="bi bi-shield-lock-fill me-1"></i> Proceed to 3D-Secure OTP (DEMO ONLY)
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- TAB 3: ACADEMIC DEMO - INDIAN NETBANKING -->
                <div class="pay-tab-content d-none" id="tab-netbanking">
                    <div class="pay-channel-panel border border-warning border-opacity-25">
                        <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                            <h6 class="text-white fw-bold m-0">Indian NetBanking Simulation</h6>
                            <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50 fs-xs">DEMO ONLY</span>
                        </div>
                        <p class="text-secondary fs-xs mb-3">Simulated NetBanking authorization flow (<strong>DEMO ONLY</strong>). Select a bank to test checkout:</p>

                        <div class="bank-grid">
                            <div class="bank-btn active" data-bank="State Bank of India">
                                <i class="bi bi-bank2 text-gold fs-4"></i><span>SBI</span>
                            </div>
                            <div class="bank-btn" data-bank="HDFC Bank">
                                <i class="bi bi-building text-gold fs-4"></i><span>HDFC</span>
                            </div>
                            <div class="bank-btn" data-bank="ICICI Bank">
                                <i class="bi bi-wallet2 text-gold fs-4"></i><span>ICICI</span>
                            </div>
                            <div class="bank-btn" data-bank="Axis Bank">
                                <i class="bi bi-shield-fill text-gold fs-4"></i><span>Axis</span>
                            </div>
                            <div class="bank-btn" data-bank="Punjab National Bank">
                                <i class="bi bi-bank text-gold fs-4"></i><span>PNB</span>
                            </div>
                            <div class="bank-btn" data-bank="Kotak Mahindra Bank">
                                <i class="bi bi-safe2 text-gold fs-4"></i><span>Kotak</span>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label text-secondary fs-xs mb-1">Or choose another Indian Bank:</label>
                            <select id="otherBanksSelect" class="form-select cinematic-input fs-xs">
                                <option value="">-- Other Scheduled Banks --</option>
                                <option value="Bank of Baroda">Bank of Baroda</option>
                                <option value="Canara Bank">Canara Bank</option>
                                <option value="Union Bank of India">Union Bank of India</option>
                                <option value="IDFC FIRST Bank">IDFC FIRST Bank</option>
                            </select>
                        </div>

                        <button type="button" class="btn btn-gold w-100 py-2" id="btnDemoNetbanking">
                            <i class="bi bi-box-arrow-up-right me-1"></i> Pay via <span id="selectedBankName">State Bank of India</span> (DEMO ONLY)
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <!-- TAB 4: RAZORPAY GATEWAY VERIFICATION (UPI, CARDS, NETBANKING) -->
                <div class="pay-tab-content<?= $defaultTab === 'razorpay' ? '' : ' d-none' ?>" id="tab-razorpay">
                    <div class="pay-channel-panel border border-gold">
                        <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                            <h5 class="text-white fw-bold m-0">Razorpay Checkout Gateway</h5>
                            <span class="badge-gold-soft fs-xs">
                                <i class="bi bi-shield-check me-1"></i><?= razorpay_is_live() ? 'Live Verified Mode' : 'Razorpay Test Mode' ?>
                            </span>
                        </div>
                        <p class="text-secondary small mb-3">
                            Pay securely using Razorpay Checkout with server-side order creation and strict HMAC-SHA256 signature verification (<code>backend/razorpay-verify.php</code>). Secret keys stay exclusively on the server.
                        </p>

                        <!-- Supported Razorpay Channels Grid -->
                        <div class="row g-2 mb-3">
                            <div class="col-sm-4">
                                <div class="p-2 rounded-2 bg-card-surface border border-secondary border-opacity-25 text-center h-100">
                                    <i class="bi bi-qr-code-scan text-gold fs-5 d-block mb-1"></i>
                                    <span class="text-white fw-semibold d-block fs-xs">UPI</span>
                                    <span class="text-secondary" style="font-size: 0.7rem;">GPay, PhonePe, Paytm</span>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="p-2 rounded-2 bg-card-surface border border-secondary border-opacity-25 text-center h-100">
                                    <i class="bi bi-credit-card-2-front text-gold fs-5 d-block mb-1"></i>
                                    <span class="text-white fw-semibold d-block fs-xs">Cards</span>
                                    <span class="text-secondary" style="font-size: 0.7rem;">RuPay, Visa, Mastercard</span>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="p-2 rounded-2 bg-card-surface border border-secondary border-opacity-25 text-center h-100">
                                    <i class="bi bi-bank2 text-gold fs-5 d-block mb-1"></i>
                                    <span class="text-white fw-semibold d-block fs-xs">NetBanking</span>
                                    <span class="text-secondary" style="font-size: 0.7rem;">SBI, HDFC, ICICI &amp; 50+</span>
                                </div>
                            </div>
                        </div>

                        <?php if (!$razorpayConfigured): ?>
                            <div class="alert alert-warning border border-warning border-opacity-50 fs-xs mb-3">
                                <i class="bi bi-info-circle-fill me-1"></i>
                                <strong>Razorpay Gateway Not Configured:</strong> Server environment variables <code>RAZORPAY_KEY_ID</code> and <code>RAZORPAY_KEY_SECRET</code> are not set. Add Razorpay Test/Live credentials in <code>.env</code> (or Railway variables) to enable Razorpay Checkout<?= $demoEnabled ? ', or use the <strong>DEMO ONLY</strong> tabs above for classroom demonstrations' : ', or set <code>ALLOW_DEMO_PAYMENT=true</code> to enable Classroom Demo Mode' ?>.
                            </div>
                        <?php elseif ($isFallbackTestOrder): ?>
                            <div class="alert alert-warning border border-warning border-opacity-50 fs-xs mb-3">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                <strong>Offline Test Fallback Active:</strong> Server generated unsigned fallback ID <code><?= htmlspecialchars($orderId) ?></code> because live Razorpay Orders API keys could not be reached. Add valid Razorpay Test API keys in <code>.env</code> for full signed Razorpay Test Mode verification<?= $demoEnabled ? ', or use the <strong>DEMO ONLY</strong> tabs above for offline classroom demos' : '' ?>. This gateway never fakes payment success.
                            </div>
                        <?php endif; ?>

                        <div class="p-3 rounded-2 text-start mb-3 bg-card-surface border border-secondary border-opacity-25">
                            <div class="text-secondary fs-xs mb-1"><strong>Gateway Environment:</strong> <span class="text-gold-light fw-semibold"><?= !$razorpayConfigured ? 'Not Configured (Fail-Closed)' : (razorpay_is_live() ? 'Production Live' : 'Razorpay Test Mode') ?></span></div>
                            <div class="text-secondary fs-xs mb-1"><strong>Gateway Order Ref:</strong> <span class="font-monospace text-gold-light"><?= $orderId !== '' ? htmlspecialchars($orderId) : 'Unavailable' ?></span></div>
                            <div class="text-secondary fs-xs mb-1"><strong>Amount (Paise):</strong> <span class="text-white num-font"><?= (int)$checkout['amount_paise'] ?> (<?= format_currency($checkout['grand_total']) ?>)</span></div>
                            <div class="text-secondary fs-xs"><strong>Trust Policy:</strong> <span class="text-success fw-semibold">Booking marked PAID only after HMAC-SHA256 verification</span></div>
                        </div>

                        <button type="button" id="btnRazorpayPay" class="btn-razorpay" <?= $razorpayReady ? '' : 'disabled aria-disabled="true"' ?>>
                            <i class="bi bi-lock-fill"></i>
                            <span id="btnRzpText"><?= $razorpayReady ? ('Pay Securely via Razorpay ' . (razorpay_is_live() ? '' : '(Test Mode)')) : 'Razorpay Credentials Required' ?></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Order Summary Sidebar -->
        <div class="col-lg-5">
            <div class="checkout-box position-sticky" style="top: 84px;">
                <h5 class="text-white fw-bold mb-3 pb-2 border-bottom border-secondary border-opacity-25">
                    Price Breakdown
                </h5>

                <div class="d-flex justify-content-between text-secondary mb-2 small">
                    <span>Ticket Subtotal (<?= (int)$checkout['total_seats'] ?> seats)</span>
                    <span class="text-white fw-semibold num-font"><?= format_currency($checkout['subtotal']) ?></span>
                </div>

                <div class="d-flex justify-content-between text-secondary mb-2 small">
                    <span>Convenience Fee</span>
                    <span class="text-white num-font"><?= format_currency($checkout['convenience_fee']) ?></span>
                </div>

                <div class="d-flex justify-content-between text-secondary mb-3 small">
                    <span>Integrated GST (18%)</span>
                    <span class="text-white num-font"><?= format_currency($checkout['tax_amount']) ?></span>
                </div>

                <div class="d-flex justify-content-between align-items-center pt-3 border-top border-secondary border-opacity-25 mb-4">
                    <div>
                        <span class="text-secondary fs-xs text-uppercase d-block">Total Payable</span>
                        <span class="text-gold-light fw-bold fs-4 num-font"><?= format_currency($checkout['grand_total']) ?></span>
                    </div>
                    <span class="badge-gold-soft px-3 py-1 fs-xs">INR ₹</span>
                </div>

                <div class="p-3 rounded-2 text-secondary fs-xs mb-3 bg-surface border border-secondary border-opacity-25">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <i class="bi bi-shield-check text-gold fs-5"></i>
                        <div>
                            <span class="text-white fw-bold d-block">Concurrency &amp; Audit Guarantee</span>
                            <span>Demo transactions are tagged <code>DEMO-*</code>; Razorpay requires valid server HMAC signatures.</span>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between border-top border-secondary border-opacity-25 pt-2 mb-2">
                        <span>Booking Payment Status:</span>
                        <span class="badge bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50">PENDING</span>
                    </div>
                    <div class="d-flex justify-content-between border-top border-secondary border-opacity-25 pt-2">
                        <span>Hold Remaining:</span>
                        <strong class="text-gold-light num-font" id="summaryTimerDisplay"><?= sprintf('%02d:%02d', floor($timeRemaining / 60), $timeRemaining % 60) ?></strong>
                    </div>
                </div>

                <div class="text-center">
                    <a href="<?= base_url('seats.php?show_id=' . (int)$checkout['show_id']) ?>" class="text-secondary small text-decoration-underline">
                        <i class="bi bi-arrow-left me-1"></i>Change Seats
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 3D-Secure Bank Demo OTP Modal -->
<div class="modal fade" id="bankOtpModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-surface border border-gold">
            <div class="modal-header border-secondary border-opacity-25 pb-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="npci-seal"><i class="bi bi-shield-check"></i> DEMO ONLY</span>
                    <h6 class="modal-title fw-bold m-0 text-white">Simulated 3D-Secure OTP</h6>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="p-3 rounded-2 mb-3 bg-card-surface border border-secondary border-opacity-25">
                    <div class="d-flex justify-content-between text-secondary fs-xs mb-1">
                        <span>Merchant:</span> <strong class="text-white">CINEMA BOOKING (DEMO ONLY)</strong>
                    </div>
                    <div class="d-flex justify-content-between text-secondary fs-xs mb-1">
                        <span>Amount:</span> <strong class="text-gold-light fs-6 num-font"><?= format_currency($checkout['grand_total']) ?></strong>
                    </div>
                    <div class="d-flex justify-content-between text-secondary fs-xs">
                        <span>Card:</span> <span class="text-light" id="otpModalCardDisplay">RuPay Card (•••• 9012)</span>
                    </div>
                </div>

                <p class="text-secondary fs-xs mb-3">
                    Enter Demo OTP <strong class="text-gold-light">123456</strong> to complete the simulated 3D-Secure authorization for card ending <strong class="text-white" id="otpCardDigits">9012</strong>.
                </p>

                <div class="mb-3">
                    <label class="form-label text-white fs-xs fw-bold">Enter 6-Digit Demo OTP</label>
                    <input type="text" id="bankOtpInput" class="form-control cinematic-input text-center fw-bold fs-5 letter-spacing" maxlength="6" value="123456">
                </div>

                <div class="mb-3 text-center">
                    <button type="button" class="btn btn-sm btn-outline-gold fs-xs" id="btnAutofillDemoOtp">
                        <i class="bi bi-key-fill text-gold me-1"></i>Autofill Demo OTP (123456)
                    </button>
                </div>

                <div id="otpErrorAlert" class="alert alert-danger fs-xs d-none mb-3"></div>

                <button type="button" class="btn btn-gold w-100 py-2 fw-bold" id="btnSubmitBankOtp">
                    <span id="btnOtpText"><i class="bi bi-check2-circle me-1"></i>Authorize Payment (DEMO ONLY)</span>
                </button>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
