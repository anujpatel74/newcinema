<?php
/**
 * CINEMA BOOKING - Helper & Utility Functions
 */

if (php_sapi_name() !== 'cli' && !headers_sent()) {
    @header_remove('X-Powered-By');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE) {
    // Detect HTTPS (including reverse proxies like Railway, Cloudflare, AWS)
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') ||
        (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    );

    // Set secure session cookie parameters
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $isHttps, true);
    }

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');

    session_start();

    // Enforce 30-minute idle session timeout
    $idleTimeoutSeconds = 1800;
    $nowTs = time();
    if (!empty($_SESSION['last_activity']) && ($nowTs - (int)$_SESSION['last_activity']) > $idleTimeoutSeconds) {
        $wasAuthenticated = !empty($_SESSION['user_id']) || !empty($_SESSION['admin_id']);
        unset(
            $_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email'], $_SESSION['user_role'],
            $_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_name'], $_SESSION['admin_email'], $_SESSION['admin_role'],
            $_SESSION['checkout_data']
        );
        session_regenerate_id(true);
        if ($wasAuthenticated) {
            $_SESSION['flash'] = ['type' => 'warning', 'message' => 'Your session expired due to inactivity. Please sign in again.'];
        }
    }
    $_SESSION['last_activity'] = $nowTs;
}

require_once __DIR__ . '/../config/database.php';

/**
 * Get the base application URL dynamically.
 * Works seamlessly whether hosted at root, /CINEMA-BOOKING/, or a subdirectory.
 */
function base_url(string $path = ''): string {
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = dirname($scriptName);
    
    // Normalize backslashes on Windows
    $dir = str_replace('\\', '/', $dir);

    // If script is in admin/ or backend/ or auth/, climb back to project root
    $subdirs = ['/admin/includes', '/admin', '/backend', '/auth', '/includes'];
    foreach ($subdirs as $sub) {
        if (substr($dir, -strlen($sub)) === $sub) {
            $dir = substr($dir, 0, -strlen($sub));
            break;
        }
    }

    $base = rtrim($dir, '/');
    $path = ltrim($path, '/');
    
    if (empty($path)) {
        return $base ?: '/';
    }
    
    return ($base ? $base . '/' : '/') . $path;
}

/**
 * Helper to generate asset URLs
 */
function asset_url(string $path = ''): string {
    return base_url('assets/' . ltrim($path, '/'));
}

/**
 * Robust movie poster resolver (handles local assets, relative paths, and CDN URLs)
 * Automatically verifies physical presence on disk and provides clean SVG fallback
 */
function movie_poster_url(?string $posterUrl): string {
    if (empty($posterUrl)) {
        return asset_url('images/poster-placeholder.svg');
    }
    if (str_starts_with($posterUrl, 'http://') || str_starts_with($posterUrl, 'https://')) {
        return $posterUrl;
    }
    
    $relative = ltrim(str_replace('\\', '/', $posterUrl), '/');
    $fullPath = __DIR__ . '/../' . $relative;

    if (file_exists($fullPath) && is_file($fullPath)) {
        $parts = explode('/', $relative);
        $encoded = array_map('rawurlencode', $parts);
        return base_url(implode('/', $encoded));
    }

    return asset_url('images/poster-placeholder.svg');
}

/**
 * Robust movie backdrop resolver with size verification and fallback
 */
function movie_backdrop_url(?string $backdropUrl, ?string $posterUrl = null): string {
    if (!empty($backdropUrl)) {
        if (str_starts_with($backdropUrl, 'http://') || str_starts_with($backdropUrl, 'https://')) {
            return $backdropUrl;
        }
        $rel = ltrim(str_replace('\\', '/', $backdropUrl), '/');
        $full = __DIR__ . '/../' . $rel;
        if (file_exists($full) && is_file($full) && filesize($full) > 4096) {
            $parts = explode('/', $rel);
            $encoded = array_map('rawurlencode', $parts);
            return base_url(implode('/', $encoded));
        }
    }
    if (!empty($posterUrl)) {
        return movie_poster_url($posterUrl);
    }
    return asset_url('images/oppenheimer_bg.jpg');
}

/**
 * Sanitize string input to prevent XSS
 */
function sanitize(?string $data): string {
    if ($data === null) return '';
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

/**
 * CSRF Protection
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_input(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

function verify_csrf(?string $token): bool {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Flash messaging system (success, danger, warning, info)
 */
function set_flash(string $type, string $message): void {
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function get_flash(): ?array {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function render_flash(): string {
    $flash = get_flash();
    if (!$flash) return '';
    
    $iconMap = [
        'success' => 'bi-check-circle-fill',
        'danger'  => 'bi-exclamation-triangle-fill',
        'warning' => 'bi-exclamation-circle-fill',
        'info'    => 'bi-info-circle-fill'
    ];
    $icon = $iconMap[$flash['type']] ?? 'bi-info-circle';

    return sprintf(
        '<div class="alert alert-%s alert-dismissible fade show cinematic-alert" role="alert">
            <i class="bi %s me-2"></i>%s
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>',
        htmlspecialchars($flash['type']),
        $icon,
        htmlspecialchars($flash['message'])
    );
}

/**
 * User Authentication Helpers
 */
function is_logged_in(): bool {
    return !empty($_SESSION['user_id']);
}

function current_user(): ?array {
    if (!is_logged_in()) return null;
    return [
        'id'        => $_SESSION['user_id'],
        'full_name' => $_SESSION['user_name'] ?? 'User',
        'email'     => $_SESSION['user_email'] ?? '',
        'role'      => $_SESSION['user_role'] ?? 'user'
    ];
}

function logout_user(): void {
    unset(
        $_SESSION['user_id'],
        $_SESSION['user_name'],
        $_SESSION['user_email'],
        $_SESSION['user_role'],
        $_SESSION['checkout_data'],
        $_SESSION['redirect_after_login'],
        $_SESSION['pending_seat_selection'],
        $_SESSION['csrf_token']
    );
    if (empty($_SESSION['admin_id'])) {
        $_SESSION = [];
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/**
 * Admin Authentication Helpers
 */
function is_admin_logged_in(): bool {
    return !empty($_SESSION['admin_id']);
}

function current_admin(): ?array {
    if (!is_admin_logged_in()) return null;
    return [
        'id'        => $_SESSION['admin_id'],
        'username'  => $_SESSION['admin_username'] ?? 'admin',
        'full_name' => $_SESSION['admin_name'] ?? 'Administrator',
        'email'     => $_SESSION['admin_email'] ?? '',
        'role'      => $_SESSION['admin_role'] ?? 'admin'
    ];
}

function logout_admin(): void {
    unset(
        $_SESSION['admin_id'],
        $_SESSION['admin_username'],
        $_SESSION['admin_name'],
        $_SESSION['admin_email'],
        $_SESSION['admin_role'],
        $_SESSION['csrf_token']
    );
    if (empty($_SESSION['user_id'])) {
        $_SESSION = [];
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/**
 * Check if admin holds one of the allowed RBAC roles without exiting
 */
function has_admin_role(array $allowedRoles = ['superadmin', 'admin']): bool {
    return is_admin_logged_in() && in_array($_SESSION['admin_role'] ?? '', $allowedRoles, true);
}

/**
 * Verify admin holds one of the allowed RBAC roles
 */
function require_admin_role(array $allowedRoles = ['superadmin', 'admin']): void {
    if (!has_admin_role($allowedRoles)) {
        set_flash('danger', 'You do not have permission for this administrative action.');
        redirect(base_url('admin/index.php'));
    }
}

/**
 * Restrict redirects to safe same-origin internal URLs (prevents open redirects)
 */
function sanitize_redirect_url(?string $url, string $fallback = ''): string {
    $default = $fallback !== '' ? $fallback : base_url('index.php');
    if ($url === null) {
        return $default;
    }
    $url = trim(str_replace(["\r", "\n", "\0"], '', $url));
    if ($url === '' || str_contains($url, '\\')) {
        return $default;
    }
    if (str_starts_with($url, '//')) {
        return $default;
    }

    $parsed = parse_url($url);
    if ($parsed === false) {
        return $default;
    }

    if (isset($parsed['scheme']) || isset($parsed['host'])) {
        $currentHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $targetHost = strtolower((string)($parsed['host'] ?? ''));
        if (!empty($parsed['port'])) {
            $targetHost .= ':' . $parsed['port'];
        }
        $scheme = strtolower((string)($parsed['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $currentHost === '' || $targetHost !== $currentHost) {
            return $default;
        }
    }

    $path = $parsed['path'] ?? '';
    if ($path === '') {
        return $default;
    }
    $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';
    return $path . $query;
}

/**
 * Persistent lightweight brute-force throttle per client IP + scope
 */
function get_client_ip_for_rate_limit(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    return preg_replace('/[^0-9a-fA-F:.\-]/', '', (string)$ip) ?: 'unknown';
}

function get_rate_limit_file(string $scope, string $identifier = ''): string {
    $ip = get_client_ip_for_rate_limit();
    $key = sha1($scope . '|' . $ip . '|' . strtolower(trim($identifier)));
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cinema_rl_' . $key . '.json';
}

function check_login_rate_limit(string $scope, string $identifier = '', int $maxAttempts = 5, int $lockoutSeconds = 300): int {
    $file = get_rate_limit_file($scope, $identifier);
    $now = time();
    if (!is_file($file)) {
        return 0;
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return 0;
    }
    $attempts = array_values(array_filter((array)($data['attempts'] ?? []), fn($ts) => ($now - (int)$ts) < 600));
    $lockedUntil = (int)($data['locked_until'] ?? 0);
    if ($lockedUntil > $now) {
        return $lockedUntil - $now;
    }
    if (count($attempts) >= $maxAttempts) {
        return $lockoutSeconds;
    }
    return 0;
}

function record_failed_login_attempt(string $scope, string $identifier = '', int $maxAttempts = 5, int $lockoutSeconds = 300): int {
    $file = get_rate_limit_file($scope, $identifier);
    $now = time();
    $data = ['attempts' => [], 'locked_until' => 0];
    $fp = @fopen($file, 'c+');
    if ($fp) {
        if (@flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $data = $decoded;
            }
            $attempts = array_values(array_filter((array)($data['attempts'] ?? []), fn($ts) => ($now - (int)$ts) < 600));
            $attempts[] = $now;
            $lockedUntil = (count($attempts) >= $maxAttempts) ? ($now + $lockoutSeconds) : (int)($data['locked_until'] ?? 0);
            $data = ['attempts' => $attempts, 'locked_until' => $lockedUntil];
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    }
    return max(0, (int)($data['locked_until'] ?? 0) - $now);
}

function clear_login_rate_limit(string $scope, string $identifier = ''): void {
    $file = get_rate_limit_file($scope, $identifier);
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Identify whether a booking/payment was processed through Academic Demo mode
 */
function is_demo_payment(array $record): bool {
    $txn = (string)($record['transaction_ref'] ?? '');
    $rzpPay = (string)($record['razorpay_payment_id'] ?? '');
    return stripos($txn, 'DEMO-') === 0
        || stripos($rzpPay, 'DEMO-') === 0
        || ($txn !== '' && $rzpPay === '');
}

/**
 * Atomically release expired pending holds and orphaned cancelled/failed booking_seats rows
 * so uq_show_seat_booked never blocks valid re-bookings.
 */
function release_expired_booking_holds(PDO $pdo): int {
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $sql = "SELECT id FROM bookings WHERE booking_status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()";
        if ($pdo->inTransaction()) {
            $sql .= " FOR UPDATE";
        }
        $expiredIds = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        $count = count($expiredIds);

        if ($count > 0) {
            $placeholders = implode(',', array_fill(0, $count, '?'));
            $delSeats = $pdo->prepare("DELETE FROM booking_seats WHERE booking_id IN ($placeholders)");
            $delSeats->execute($expiredIds);

            $updBookings = $pdo->prepare("
                UPDATE bookings
                SET booking_status = 'expired',
                    payment_status = IF(payment_status = 'pending', 'failed', payment_status)
                WHERE id IN ($placeholders) AND booking_status = 'pending'
            ");
            $updBookings->execute($expiredIds);
        }

        // Sweep any orphan locks left by cancelled, expired, or failed bookings
        $pdo->exec("
            DELETE bs FROM booking_seats bs
            JOIN bookings b ON bs.booking_id = b.id
            WHERE b.booking_status IN ('expired', 'cancelled', 'payment_failed')
        ");

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
        return $count;
    } catch (Exception $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Formatting Utilities
 */
function format_currency($amount): string {
    return '₹' . number_format((float)$amount, 2);
}

function format_date(string $date, string $format = 'D, d M Y'): string {
    try {
        $dt = new DateTime($date);
        return $dt->format($format);
    } catch (Exception $e) {
        return $date;
    }
}

function format_time(string $time, string $format = 'h:i A'): string {
    try {
        $dt = new DateTime($time);
        return $dt->format($format);
    } catch (Exception $e) {
        return $time;
    }
}

function format_duration(int $minutes): string {
    $hours = floor($minutes / 60);
    $mins = $minutes % 60;
    if ($hours > 0 && $mins > 0) {
        return "{$hours}h {$mins}m";
    } elseif ($hours > 0) {
        return "{$hours}h";
    }
    return "{$mins}m";
}

function generate_booking_reference(): string {
    return 'CNM-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)) . '-' . rand(10, 99);
}

function generate_transaction_reference(): string {
    return 'TXN-DEMO-' . rand(100000, 999999);
}

/**
 * Safe JSON response helper for API endpoints
 */
function json_response(array $data, int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/**
 * Check if the current page matches the given page name for navbar active status
 */
function is_active_page(string $page): string {
    $currentPage = basename($_SERVER['PHP_SELF']);
    return ($currentPage === $page) ? 'active' : '';
}

/**
 * Get or set the active browsing city
 */
function get_selected_city(): array {
    $pdo = getDBConnection();
    
    // Check if city_id query param is passed
    if (!empty($_GET['city'])) {
        $cityId = (int)$_GET['city'];
        $stmt = $pdo->prepare("SELECT * FROM cities WHERE id = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$cityId]);
        $city = $stmt->fetch();
        if ($city) {
            $_SESSION['selected_city'] = $city;
            return $city;
        }
    }
    
    if (!empty($_SESSION['selected_city'])) {
        return $_SESSION['selected_city'];
    }

    // Default to first city (e.g. Mumbai)
    $stmt = $pdo->query("SELECT * FROM cities WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
    $city = $stmt->fetch();
    if ($city) {
        $_SESSION['selected_city'] = $city;
        return $city;
    }

    return ['id' => 1, 'name' => 'Mumbai', 'state' => 'Maharashtra'];
}

function get_all_cities(): array {
    $pdo = getDBConnection();
    return $pdo->query("SELECT * FROM cities WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
}

/**
 * Validate safe media URLs (local relative assets/* path or http/https URL)
 */
function is_valid_media_url(string $url, bool $allowEmpty = false): bool {
    $url = trim(str_replace(["\r", "\n", "\0"], '', $url));
    if ($url === '') {
        return $allowEmpty;
    }
    if (str_contains($url, '..') || str_contains($url, '\\')) {
        return false;
    }
    if (str_starts_with($url, 'assets/')) {
        return (bool)preg_match('#^assets/[a-zA-Z0-9_\-./ %()]+\.(jpg|jpeg|png|webp|svg|gif)$#i', $url);
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true);
}

/**
 * Validate official YouTube trailer URLs cleanly (youtube.com, youtu.be, youtube-nocookie.com)
 */
function is_valid_trailer_url(string $url): bool {
    $url = trim(str_replace(["\r", "\n", "\0"], '', $url));
    if ($url === '') {
        return true; // optional field
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $allowedHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtu.be', 'www.youtube-nocookie.com'];
    if (!in_array($host, $allowedHosts, true)) {
        return false;
    }
    return (bool)preg_match('#(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/))([A-Za-z0-9_-]{11})#', $url);
}

/**
 * Redirect utility
 */
function redirect(string $url): void {
    $cleanUrl = str_replace(["\r", "\n", "\0"], '', $url);
    header('Location: ' . $cleanUrl);
    exit;
}

