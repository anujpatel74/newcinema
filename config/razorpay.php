<?php
/**
 * CINEMA BOOKING - Razorpay Payment Gateway Configuration & SDK Client
 * 
 * Provides secure server-side order generation, payment verification,
 * and webhook authentication for Razorpay (India: UPI, Cards, NetBanking, Wallets).
 * 
 * API Secrets are strictly loaded from environment variables and NEVER exposed to frontend.
 */

require_once __DIR__ . '/database.php';

// --------------------------------------------------------------------------
// 1. Resolve Razorpay API Credentials (Fail-Closed: no hardcoded fallback secrets)
// --------------------------------------------------------------------------

function razorpay_get_credential(string $key, string $default = ''): string {
    if (defined($key)) {
        $constVal = (string)constant($key);
        if ($constVal !== '') {
            return $constVal;
        }
    }
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (!empty($_ENV[$key])) {
        return (string)$_ENV[$key];
    }
    if (!empty($_SERVER[$key])) {
        return (string)$_SERVER[$key];
    }
    return $default;
}

// Razorpay Key ID (Public, used by Checkout.js in browser)
if (!defined('RAZORPAY_KEY_ID')) {
    define('RAZORPAY_KEY_ID', razorpay_get_credential('RAZORPAY_KEY_ID', ''));
}

// Razorpay Key Secret (Server-Only, NEVER sent to client)
if (!defined('RAZORPAY_KEY_SECRET')) {
    define('RAZORPAY_KEY_SECRET', razorpay_get_credential('RAZORPAY_KEY_SECRET', ''));
}

// Razorpay Webhook Secret (Server-Only)
if (!defined('RAZORPAY_WEBHOOK_SECRET')) {
    define('RAZORPAY_WEBHOOK_SECRET', razorpay_get_credential('RAZORPAY_WEBHOOK_SECRET', ''));
}

// Currency Standard
if (!defined('RAZORPAY_CURRENCY')) {
    define('RAZORPAY_CURRENCY', 'INR');
}

/**
 * Check whether Razorpay API Key ID and Secret are both configured on server
 */
function razorpay_is_configured(): bool {
    return RAZORPAY_KEY_ID !== '' && RAZORPAY_KEY_SECRET !== '';
}

/**
 * Check whether Razorpay Webhook Secret is configured on server
 */
function razorpay_is_webhook_configured(): bool {
    return RAZORPAY_WEBHOOK_SECRET !== '';
}

/**
 * Check if active credentials use Live mode keys
 */
function razorpay_is_live(): bool {
    return razorpay_is_configured() && str_starts_with(RAZORPAY_KEY_ID, 'rzp_live_');
}

/**
 * Check if active credentials use Razorpay Test Mode (rzp_test_*)
 */
function razorpay_is_test_mode(): bool {
    return razorpay_is_configured() && !razorpay_is_live();
}

/**
 * Determine whether simulated DEMO ONLY checkout is permitted in the current environment.
 * Enabled ONLY when ALLOW_DEMO_PAYMENT is explicitly truthy (both local dev and Railway)
 * and live real-money Razorpay keys are not active. Disabled when false or missing.
 */
function are_demo_payments_enabled(): bool {
    if (razorpay_is_live() || str_starts_with(RAZORPAY_KEY_ID, 'rzp_live_')) {
        return false;
    }
    $explicit = getenv('ALLOW_DEMO_PAYMENT');
    if ($explicit === false && isset($_ENV['ALLOW_DEMO_PAYMENT'])) {
        $explicit = $_ENV['ALLOW_DEMO_PAYMENT'];
    }
    if ($explicit === false && isset($_SERVER['ALLOW_DEMO_PAYMENT'])) {
        $explicit = $_SERVER['ALLOW_DEMO_PAYMENT'];
    }
    if (is_string($explicit)) {
        $trimmed = trim($explicit);
        if ($trimmed !== '') {
            return filter_var($trimmed, FILTER_VALIDATE_BOOLEAN);
        }
    }
    return false;
}

/**
 * Resolve Razorpay REST API base URL.
 * Production ALWAYS uses https://api.razorpay.com/v1. Loopback mock override is
 * permitted strictly in non-production environments for automated HTTP tests.
 */
function razorpay_api_base_url(): string {
    if (defined('APP_IS_PRODUCTION') && APP_IS_PRODUCTION) {
        return 'https://api.razorpay.com/v1';
    }
    $custom = razorpay_get_credential('RAZORPAY_API_BASE', '');
    if ($custom !== '' && str_starts_with($custom, 'http://127.0.0.1:')) {
        return rtrim($custom, '/');
    }
    return 'https://api.razorpay.com/v1';
}

/**
 * Resolve cURL timeout for Razorpay REST API requests.
 * Production uses fixed 12s request / 6s connect timeouts; non-production tests may override safely.
 */
function razorpay_api_timeout_seconds(): int {
    $isProd = defined('APP_IS_PRODUCTION') && APP_IS_PRODUCTION;
    if (!$isProd) {
        $raw = razorpay_get_credential('RAZORPAY_API_TIMEOUT', '');
        if ($raw !== '' && ctype_digit($raw)) {
            return max(1, min(30, (int)$raw));
        }
    }
    return 12;
}

/**
 * Shared authenticated cURL helper for Razorpay REST API v1 requests.
 * Detects TCP/cURL timeouts (CURLE_OPERATION_TIMEDOUT) and uncertain gateway outcomes explicitly.
 *
 * @return array{ok: bool, http_code: int, curl_errno: int, is_timeout: bool, uncertain: bool, data: ?array, raw: string, error: string}
 */
function razorpay_curl_request(string $method, string $path, ?array $payload = null): array {
    if (!razorpay_is_configured()) {
        return [
            'ok'         => false,
            'http_code'  => 0,
            'curl_errno' => 0,
            'is_timeout' => false,
            'uncertain'  => false,
            'data'       => null,
            'raw'        => '',
            'error'      => 'Razorpay API credentials are not configured on the server.'
        ];
    }

    $timeoutSec = razorpay_api_timeout_seconds();
    $connectSec = min(6, $timeoutSec);

    $url = razorpay_api_base_url() . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    $headers = [
        'Content-Type: application/json',
        'User-Agent: CinemaBooking/2.0 PHP/' . PHP_VERSION
    ];

    $curlOptions = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => $connectSec,
        CURLOPT_PROXY          => str_starts_with($url, 'http://127.0.0.1:') ? '' : null,
    ];
    if ($curlOptions[CURLOPT_PROXY] === null) {
        unset($curlOptions[CURLOPT_PROXY]);
    }

    if (strtoupper($method) === 'POST') {
        $curlOptions[CURLOPT_POST] = true;
        $curlOptions[CURLOPT_POSTFIELDS] = json_encode($payload ?? new stdClass());
    }

    if (file_exists('C:/xampp/apache/bin/curl-ca-bundle.crt') && str_starts_with($url, 'https://')) {
        $curlOptions[CURLOPT_CAINFO] = 'C:/xampp/apache/bin/curl-ca-bundle.crt';
    }

    curl_setopt_array($ch, $curlOptions);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErrno = curl_errno($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $rawStr = is_string($response) ? $response : '';
    $decoded = $rawStr !== '' ? json_decode($rawStr, true) : null;
    $ok = ($response !== false && $rawStr !== '' && $httpCode >= 200 && $httpCode < 300 && is_array($decoded));
    $isTimeout = ($curlErrno === CURLE_OPERATION_TIMEDOUT || $httpCode === 408 || $httpCode === 504);
    $uncertain = (!$ok && ($response === false || $httpCode === 0 || $isTimeout || $httpCode === 429 || $httpCode >= 500));

    return [
        'ok'         => $ok,
        'http_code'  => $httpCode,
        'curl_errno' => $curlErrno,
        'is_timeout' => $isTimeout,
        'uncertain'  => $uncertain,
        'data'       => is_array($decoded) ? $decoded : null,
        'raw'        => $rawStr,
        'error'      => $curlErr ?: (($decoded['error']['description'] ?? '') ?: ($ok ? '' : "HTTP {$httpCode}"))
    ];
}

/**
 * Creates a server-side Order with Razorpay API. Fails closed on error.
 *
 * @param int $amountInPaise Amount in lowest denomination (e.g. ₹500.00 = 50000 paise)
 * @param string $receipt Unique order receipt identifier (e.g. CNM-A1B2C)
 * @param array $notes Optional key-value metadata for the order
 * @return array ['success' => bool, 'order_id' => string, 'amount' => int, 'currency' => string, 'error' => ?string]
 */
function razorpay_create_order(int $amountInPaise, string $receipt, array $notes = []): array {
    if (!razorpay_is_configured()) {
        return [
            'success'  => false,
            'order_id' => '',
            'amount'   => $amountInPaise,
            'currency' => RAZORPAY_CURRENCY,
            'error'    => 'Razorpay API credentials are not configured on the server.'
        ];
    }

    $res = razorpay_curl_request('POST', '/orders', [
        'amount'   => $amountInPaise,
        'currency' => RAZORPAY_CURRENCY,
        'receipt'  => $receipt,
        'notes'    => $notes
    ]);

    if ($res['ok'] && !empty($res['data']['id'])) {
        return [
            'success'  => true,
            'order_id' => (string)$res['data']['id'],
            'amount'   => (int)($res['data']['amount'] ?? $amountInPaise),
            'currency' => (string)($res['data']['currency'] ?? RAZORPAY_CURRENCY),
            'raw'      => $res['data']
        ];
    }

    error_log("[RAZORPAY ERROR] Order creation failed (HTTP {$res['http_code']}): " . ($res['error'] ?: $res['raw']));
    return [
        'success'  => false,
        'order_id' => '',
        'amount'   => $amountInPaise,
        'currency' => RAZORPAY_CURRENCY,
        'error'    => 'Unable to initialize Razorpay order with the payment gateway.'
    ];
}

/**
 * Fetch authoritative payment details from Razorpay REST API (`/v1/payments/{id}`).
 *
 * @return array{success: bool, http_code: int, payment: ?array, error: string}
 */
function razorpay_fetch_payment(string $paymentId): array {
    $cleanId = trim($paymentId);
    if (!razorpay_is_configured() || $cleanId === '' || !preg_match('/^[A-Za-z0-9_.-]{4,80}$/', $cleanId)) {
        return ['success' => false, 'http_code' => 400, 'payment' => null, 'error' => 'Invalid payment ID or missing credentials.'];
    }

    $res = razorpay_curl_request('GET', '/payments/' . rawurlencode($cleanId));
    if ($res['ok'] && is_array($res['data']) && !empty($res['data']['id'])) {
        return ['success' => true, 'http_code' => $res['http_code'], 'payment' => $res['data'], 'error' => ''];
    }

    error_log("[RAZORPAY ERROR] Fetch payment {$cleanId} failed (HTTP {$res['http_code']}): " . $res['error']);
    return ['success' => false, 'http_code' => $res['http_code'], 'payment' => null, 'error' => $res['error']];
}

/**
 * Issue a full or partial refund via Razorpay REST API (`/v1/payments/{id}/refund`).
 * Note: Razorpay PG refund endpoints do not support universal Idempotency-Key deduplication,
 * so callers must pair this with application-level single-operation DB locking and prior refund reconciliation.
 *
 * @return array{success: bool, http_code: int, is_timeout: bool, uncertain: bool, refund_id: string, payment_id: string, status: string, amount: int, currency: string, error: string}
 */
function razorpay_refund_payment(string $paymentId, ?int $amountInPaise = null, array $notes = [], string $claimToken = ''): array {
    $cleanId = trim($paymentId);
    if (!razorpay_is_configured() || $cleanId === '' || !preg_match('/^[A-Za-z0-9_.-]{4,80}$/', $cleanId)) {
        return ['success' => false, 'http_code' => 400, 'is_timeout' => false, 'uncertain' => false, 'refund_id' => '', 'payment_id' => '', 'status' => '', 'amount' => 0, 'currency' => '', 'error' => 'Invalid payment ID or unconfigured gateway.'];
    }

    $payload = [];
    if ($amountInPaise !== null && $amountInPaise > 0) {
        $payload['amount'] = $amountInPaise;
    }
    if ($claimToken !== '' && count($notes) < 15 && !isset($notes['refund_claim_token'])) {
        $notes['refund_claim_token'] = substr($claimToken, 0, 64);
    }
    if (!empty($notes)) {
        $payload['notes'] = $notes;
    }

    $res = razorpay_curl_request('POST', '/payments/' . rawurlencode($cleanId) . '/refund', $payload ?: null);
    if ($res['ok'] && is_array($res['data']) && !empty($res['data']['id'])) {
        return [
            'success'    => true,
            'http_code'  => $res['http_code'],
            'is_timeout' => false,
            'uncertain'  => false,
            'refund_id'  => (string)$res['data']['id'],
            'payment_id' => (string)($res['data']['payment_id'] ?? ''),
            'status'     => strtolower(trim((string)($res['data']['status'] ?? 'pending'))),
            'amount'     => (int)($res['data']['amount'] ?? ($amountInPaise ?? 0)),
            'currency'   => strtoupper(trim((string)($res['data']['currency'] ?? ''))),
            'error'      => ''
        ];
    }

    error_log("[RAZORPAY ERROR] Refund failed for payment {$cleanId} (HTTP {$res['http_code']}, errno {$res['curl_errno']}): " . $res['error']);
    return [
        'success'    => false,
        'http_code'  => $res['http_code'],
        'is_timeout' => !empty($res['is_timeout']),
        'uncertain'  => !empty($res['uncertain']),
        'refund_id'  => '',
        'payment_id' => '',
        'status'     => '',
        'amount'     => 0,
        'currency'   => '',
        'error'      => $res['error']
    ];
}

/**
 * Verify authoritative refund status from Razorpay REST API (`/v1/refunds/{id}`).
 *
 * @return array{success: bool, http_code: int, is_timeout: bool, uncertain: bool, refund_id: string, payment_id: string, status: string, amount: int, currency: string, error: string}
 */
function razorpay_fetch_refund(string $refundId): array {
    $cleanId = trim($refundId);
    if (!razorpay_is_configured() || $cleanId === '' || !preg_match('/^[A-Za-z0-9_.-]{4,80}$/', $cleanId)) {
        return ['success' => false, 'http_code' => 400, 'is_timeout' => false, 'uncertain' => false, 'refund_id' => '', 'payment_id' => '', 'status' => '', 'amount' => 0, 'currency' => '', 'error' => 'Invalid refund ID or unconfigured gateway.'];
    }

    $res = razorpay_curl_request('GET', '/refunds/' . rawurlencode($cleanId));
    if ($res['ok'] && is_array($res['data']) && !empty($res['data']['id'])) {
        return [
            'success'    => true,
            'http_code'  => $res['http_code'],
            'is_timeout' => false,
            'uncertain'  => false,
            'refund_id'  => (string)$res['data']['id'],
            'payment_id' => (string)($res['data']['payment_id'] ?? ''),
            'status'     => strtolower(trim((string)($res['data']['status'] ?? ''))),
            'amount'     => (int)($res['data']['amount'] ?? 0),
            'currency'   => strtoupper(trim((string)($res['data']['currency'] ?? ''))),
            'error'      => ''
        ];
    }

    error_log("[RAZORPAY ERROR] Fetch refund {$cleanId} failed (HTTP {$res['http_code']}, errno {$res['curl_errno']}): " . $res['error']);
    return ['success' => false, 'http_code' => $res['http_code'], 'is_timeout' => !empty($res['is_timeout']), 'uncertain' => !empty($res['uncertain']), 'refund_id' => '', 'payment_id' => '', 'status' => '', 'amount' => 0, 'currency' => '', 'error' => $res['error']];
}

/**
 * Fetch all refunds already issued on Razorpay for a payment (`/v1/payments/{id}/refunds?count=100`).
 * Used for idempotent retry recovery so timed-out requests never create duplicate refunds.
 *
 * @return array{success: bool, http_code: int, is_timeout: bool, uncertain: bool, items: array, error: string}
 */
function razorpay_fetch_payment_refunds(string $paymentId): array {
    $cleanId = trim($paymentId);
    if (!razorpay_is_configured() || $cleanId === '' || !preg_match('/^[A-Za-z0-9_.-]{4,80}$/', $cleanId)) {
        return ['success' => false, 'http_code' => 400, 'is_timeout' => false, 'uncertain' => false, 'items' => [], 'error' => 'Invalid payment ID or unconfigured gateway.'];
    }

    $res = razorpay_curl_request('GET', '/payments/' . rawurlencode($cleanId) . '/refunds?count=100');
    if ($res['ok'] && is_array($res['data'])) {
        $items = isset($res['data']['items']) && is_array($res['data']['items']) ? $res['data']['items'] : [];
        return ['success' => true, 'http_code' => $res['http_code'], 'is_timeout' => false, 'uncertain' => false, 'items' => $items, 'error' => ''];
    }

    return ['success' => false, 'http_code' => $res['http_code'], 'is_timeout' => !empty($res['is_timeout']), 'uncertain' => !empty($res['uncertain']), 'items' => [], 'error' => $res['error']];
}

/**
 * Validates the server-side payment signature returned by Razorpay Checkout.
 * 
 * Signature = HMAC_SHA256(order_id + "|" + payment_id, secret)
 *
 * @param string $orderId Razorpay Order ID
 * @param string $paymentId Razorpay Payment ID
 * @param string $signature Razorpay Signature received from frontend
 * @return bool True if authentic and cryptographically valid
 */
function razorpay_verify_payment_signature(string $orderId, string $paymentId, string $signature): bool {
    $secret = RAZORPAY_KEY_SECRET;
    if ($secret === '' || $orderId === '' || $paymentId === '' || $signature === '') {
        return false;
    }

    $expectedSignature = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);

    return hash_equals($expectedSignature, $signature);
}

/**
 * Validates incoming webhook signature from Razorpay.
 *
 * @param string $payload Raw request body string
 * @param string $signature Value of X-Razorpay-Signature header
 * @return bool True if webhook payload signature matches
 */
function razorpay_verify_webhook_signature(string $payload, string $signature): bool {
    $secret = RAZORPAY_WEBHOOK_SECRET;
    if ($secret === '' || $payload === '' || $signature === '') {
        return false;
    }

    $expectedSignature = hash_hmac('sha256', $payload, $secret);

    return hash_equals($expectedSignature, $signature);
}
