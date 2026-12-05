<?php
/**
 * CINEMA BOOKING - Database Configuration
 * Supports Railway, Cloud Containers, Docker, and Local XAMPP/Localhost environments.
 */

// --------------------------------------------------------
// 0. Optional Local .env Loader (Railway/OS env vars always win)
// --------------------------------------------------------
if (!function_exists('load_local_env_file')) {
    function load_local_env_file(): void {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;
        $envPath = __DIR__ . '/../.env';
        if (!is_file($envPath) || !is_readable($envPath)) {
            return;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val);
            if ($key === '' || !preg_match('/^[A-Z0-9_]+$/i', $key)) {
                continue;
            }
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) || (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
                @putenv("{$key}={$val}");
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
            }
        }
    }
}
load_local_env_file();

if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', getenv('APP_TIMEZONE') ?: 'Asia/Kolkata');
}
date_default_timezone_set(APP_TIMEZONE);

if (!function_exists('env_setting')) {
    function env_setting(string $key, string $default = ''): string {
        $v = getenv($key);
        if ($v !== false && $v !== '') return (string)$v;
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') return (string)$_ENV[$key];
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') return (string)$_SERVER[$key];
        return $default;
    }
}

$rawAppEnv = strtolower(trim(env_setting('APP_ENV', '')));
$rawAppDebug = strtolower(trim(env_setting('APP_DEBUG', 'false')));
$rawAppUrl = trim(env_setting('APP_URL', ''));

if (!function_exists('parse_mysql_connection_url')) {
    /**
     * Parse mysql:// / mysql2:// URL safely with rawurldecode() support for credentials
     * containing special characters (@, %, :, #, /).
     * Never exposes raw passwords or unredacted URLs in error messages.
     *
     * @return array{ok: bool, host: string, port: string, database: string, user: string, pass: string, error: string}
     */
    function parse_mysql_connection_url(string $url): array {
        $url = trim($url);
        if ($url === '') {
            return ['ok' => false, 'host' => '', 'port' => '', 'database' => '', 'user' => '', 'pass' => '', 'error' => 'Empty connection URL'];
        }
        if (str_contains($url, "\r") || str_contains($url, "\n") || str_contains($url, "\0")) {
            return ['ok' => false, 'host' => '', 'port' => '', 'database' => '', 'user' => '', 'pass' => '', 'error' => 'Malformed characters in database URL'];
        }

        // Match scheme://userinfo@host[:port]/database[?query] anchoring at rightmost '@' before host/database
        if (!preg_match('~^(mysql2?)://(.+)@(\[[0-9a-fA-F:]+\](?::(\d+))?|([^/@?#:\s]+)(?::(\d+))?)/([^/?#\s]+)(?:\?([^#\s]*))?$~i', $url, $m)) {
            return ['ok' => false, 'host' => '', 'port' => '', 'database' => '', 'user' => '', 'pass' => '', 'error' => 'Invalid MySQL connection URL format'];
        }

        $userinfo = $m[2];
        if (!str_contains($userinfo, ':')) {
            $rawUser = $userinfo;
            $rawPass = '';
        } else {
            [$rawUser, $rawPass] = explode(':', $userinfo, 2);
        }

        $user = rawurldecode($rawUser);
        $pass = rawurldecode($rawPass);

        $rawHostPort = $m[3];
        if (str_starts_with($rawHostPort, '[')) {
            $host = trim(preg_replace('/:\d+$/', '', $rawHostPort), '[]');
            $port = $m[4] !== '' ? $m[4] : '3306';
        } else {
            $host = $m[5];
            $port = ($m[6] ?? '') !== '' ? $m[6] : '3306';
        }

        $database = rawurldecode($m[7]);

        if ($host === '' || $database === '' || $user === '') {
            return ['ok' => false, 'host' => '', 'port' => '', 'database' => '', 'user' => '', 'pass' => '', 'error' => 'Missing required host, user, or database segment in connection URL'];
        }
        if (!ctype_digit((string)$port) || (int)$port < 1 || (int)$port > 65535) {
            return ['ok' => false, 'host' => '', 'port' => '', 'database' => '', 'user' => '', 'pass' => '', 'error' => 'Database port out of range (1-65535)'];
        }

        return ['ok' => true, 'host' => $host, 'port' => (string)(int)$port, 'database' => $database, 'user' => $user, 'pass' => $pass, 'error' => ''];
    }
}

// --------------------------------------------------------
// 1. Resolve Credentials from Environment Variables
// --------------------------------------------------------
$dbConfigError = '';

// Priority 1: Individual Railway MYSQL* variables
$envHost = env_setting('MYSQLHOST');
$envPort = env_setting('MYSQLPORT');
$envName = env_setting('MYSQLDATABASE');
$envUser = env_setting('MYSQLUSER');
$envPass = getenv('MYSQLPASSWORD') !== false ? getenv('MYSQLPASSWORD') : ($_ENV['MYSQLPASSWORD'] ?? ($_SERVER['MYSQLPASSWORD'] ?? null));

// Priority 2: Standard DB_* variables (fallback if MYSQL* not defined)
if ($envHost === '') $envHost = env_setting('DB_HOST');
if ($envPort === '') $envPort = env_setting('DB_PORT');
if ($envName === '') $envName = env_setting('DB_NAME', env_setting('DB_DATABASE'));
if ($envUser === '') $envUser = env_setting('DB_USER', env_setting('DB_USERNAME'));
if ($envPass === null) {
    $envPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : (getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : ($_ENV['DB_PASS'] ?? ($_ENV['DB_PASSWORD'] ?? ($_SERVER['DB_PASS'] ?? null))));
}

// Priority 3: DATABASE_URL or MYSQL_URL (fills missing slots safely via parse_mysql_connection_url)
$databaseUrl = env_setting('DATABASE_URL', env_setting('MYSQL_URL', ''));
if ($databaseUrl !== '') {
    $parsedUrl = parse_mysql_connection_url($databaseUrl);
    if ($parsedUrl['ok']) {
        if ($envHost === '') $envHost = $parsedUrl['host'];
        if ($envPort === '') $envPort = $parsedUrl['port'];
        if ($envName === '') $envName = $parsedUrl['database'];
        if ($envUser === '') $envUser = $parsedUrl['user'];
        if ($envPass === null) $envPass = $parsedUrl['pass'];
    } else {
        $dbConfigError = $parsedUrl['error'];
        error_log('[DATABASE CONFIG ERROR] ' . $dbConfigError);
    }
}

if ($envPort !== '' && (!ctype_digit((string)$envPort) || (int)$envPort < 1 || (int)$envPort > 65535)) {
    $dbConfigError = 'Invalid database port configured (must be 1-65535).';
    error_log('[DATABASE CONFIG ERROR] ' . $dbConfigError);
}

$hasEnvConfig = ($envHost !== '' || $databaseUrl !== '' || $envName !== '' || $envUser !== '');

// --------------------------------------------------------
// 2. Environment Auto-Detection & Definition
// --------------------------------------------------------
$httpHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
$hostWithoutPort = $httpHost;
if (str_starts_with($httpHost, '[')) {
    $bracketEnd = strpos($httpHost, ']');
    $hostWithoutPort = $bracketEnd !== false ? substr($httpHost, 0, $bracketEnd + 1) : $httpHost;
} elseif (substr_count($httpHost, ':') === 1) {
    $hostWithoutPort = explode(':', $httpHost, 2)[0];
}

$isRfc1918Private = (
    str_starts_with($hostWithoutPort, '10.') ||
    str_starts_with($hostWithoutPort, '192.168.') ||
    (bool)preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $hostWithoutPort)
);

$isLocal = (
    $rawAppEnv !== 'production' &&
    (
        in_array($hostWithoutPort, ['localhost', '127.0.0.1', '::1', '[::1]'], true) ||
        $isRfc1918Private ||
        (php_sapi_name() === 'cli' && !$hasEnvConfig)
    )
);

$isProduction = ($rawAppEnv === 'production') || $hasEnvConfig || !$isLocal;
$resolvedAppEnv = $rawAppEnv !== '' ? $rawAppEnv : ($isProduction ? 'production' : 'local');
$resolvedAppDebug = !$isProduction && filter_var($rawAppDebug, FILTER_VALIDATE_BOOLEAN);

if (!defined('APP_IS_PRODUCTION')) define('APP_IS_PRODUCTION', $isProduction);
if (!defined('APP_ENV')) define('APP_ENV', $resolvedAppEnv);
if (!defined('APP_DEBUG')) define('APP_DEBUG', $resolvedAppDebug);
if (!defined('APP_URL')) define('APP_URL', $rawAppUrl !== '' ? rtrim($rawAppUrl, '/') : '');
if (!defined('DB_CONFIG_ERROR')) define('DB_CONFIG_ERROR', $dbConfigError);

if (APP_IS_PRODUCTION && php_sapi_name() !== 'cli') {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
}

if ($dbConfigError !== '') {
    if (!defined('DB_HOST')) define('DB_HOST', '');
    if (!defined('DB_NAME')) define('DB_NAME', '');
    if (!defined('DB_USER')) define('DB_USER', '');
    if (!defined('DB_PASS')) define('DB_PASS', '');
    if (!defined('DB_PORT')) define('DB_PORT', '3306');
} elseif ($hasEnvConfig) {
    // Explicit production / Docker / Railway configuration (do NOT silently substitute localhost defaults on partial vars)
    if ($envHost === '' || $envName === '' || $envUser === '') {
        $missingFields = [];
        if ($envHost === '') $missingFields[] = 'host';
        if ($envName === '') $missingFields[] = 'database';
        if ($envUser === '') $missingFields[] = 'username';
        error_log('[DATABASE CONFIG ERROR] Incomplete environment database variables (missing: ' . implode(', ', $missingFields) . ').');
    }
    if (!defined('DB_HOST')) define('DB_HOST', $envHost);
    if (!defined('DB_NAME')) define('DB_NAME', $envName);
    if (!defined('DB_USER')) define('DB_USER', $envUser);
    if (!defined('DB_PASS')) define('DB_PASS', $envPass !== null ? $envPass : '');
    if (!defined('DB_PORT')) define('DB_PORT', $envPort !== '' ? $envPort : '3306');
} elseif ($isLocal) {
    // Local development configuration (XAMPP / Localhost without DB env vars)
    if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
    if (!defined('DB_NAME')) define('DB_NAME', 'cinema_booking');
    if (!defined('DB_USER')) define('DB_USER', 'root');
    if (!defined('DB_PASS')) define('DB_PASS', '');
    if (!defined('DB_PORT')) define('DB_PORT', '3306');
} else {
    // Remote / Production without provided environment variables (Strictly fail-closed)
    if (!defined('DB_HOST')) define('DB_HOST', '');
    if (!defined('DB_NAME')) define('DB_NAME', '');
    if (!defined('DB_USER')) define('DB_USER', '');
    if (!defined('DB_PASS')) define('DB_PASS', '');
    if (!defined('DB_PORT')) define('DB_PORT', '3306');
}

if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

/**
 * Returns a PDO database connection instance.
 *
 * @return PDO
 */
function getDBConnection(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        if (empty(DB_HOST) || empty(DB_NAME)) {
            error_log("Database Configuration Error: Missing DB_HOST or DB_NAME environment variables.");
            http_response_code(500);
            die(renderDatabaseConnectionError('Database environment configuration is missing on this host.'));
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_PORT,
            DB_NAME,
            DB_CHARSET
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Keep prepared statement emulation disabled for security against SQL injection
            PDO::ATTR_EMULATE_PREPARES   => false,
            // Keep persistent connections disabled to prevent exhaustion of MySQL connection limits
            PDO::ATTR_PERSISTENT         => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $offsetSecs = (new DateTimeZone(APP_TIMEZONE))->getOffset(new DateTime('now', new DateTimeZone('UTC')));
            $sign = $offsetSecs >= 0 ? '+' : '-';
            $absSecs = abs($offsetSecs);
            $tzSql = sprintf('%s%02d:%02d', $sign, intdiv($absSecs, 3600), intdiv($absSecs % 3600, 60));
            $pdo->exec("SET time_zone = '{$tzSql}'");
        } catch (PDOException $e) {
            // Log technical details securely on the server
            error_log("Database Connection Failure: " . $e->getMessage() . " (Code: " . $e->getCode() . ")");
            http_response_code(500);

            // Check if database does not exist
            if ($e->getCode() == 1049) {
                die(renderDatabaseMissingError());
            }
            // General connection error - safe user display
            die(renderDatabaseConnectionError($e->getMessage()));
        }
    }

    return $pdo;
}

/**
 * Diagnostic screen when the database cannot be found
 */
function renderDatabaseMissingError(): string {
    $isProd = defined('APP_IS_PRODUCTION') ? APP_IS_PRODUCTION : !empty($GLOBALS['isProduction']);

    if ($isProd) {
        return '
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Service Unavailable - CINEMA BOOKING</title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
            <style>
                body { background: #06070a; color: #f3f4f6; font-family: system-ui, -apple-system, sans-serif; display: flex; align-items: center; min-height: 100vh; }
                .card { background: #0f121c; border: 1px solid rgba(255, 0, 85, 0.3); border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.8); }
            </style>
        </head>
        <body>
            <div class="container py-5">
                <div class="row justify-content-center">
                    <div class="col-md-7 col-lg-6">
                        <div class="card p-4 p-md-5 text-center">
                            <span class="fs-1 text-danger mb-3 d-inline-block"><i class="bi bi-database-slash"></i></span>
                            <h3 class="text-white fw-bold mb-2">Service Setup In Progress</h3>
                            <p class="text-secondary small mb-4">The application database is currently initializing or undergoing routine maintenance. Please check back in a few moments.</p>
                            <div>
                                <a href="" class="btn btn-danger px-4 py-2 rounded-pill fw-semibold" style="background: linear-gradient(135deg, #ff0055 0%, #7928ca 100%); border:none;">Retry Connection</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </body>
        </html>';
    }

    return '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Database Setup Required - Local Development</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            body { background: #07080c; color: #f3f4f6; font-family: system-ui, -apple-system, sans-serif; display: flex; align-items: center; min-height: 100vh; }
            .card { background: #0e111a; border: 1px solid rgba(255, 0, 85, 0.3); border-radius: 16px; box-shadow: 0 10px 30px rgba(0,0,0,0.7); }
        </style>
    </head>
    <body>
        <div class="container py-5">
            <div class="row justify-content-center">
                <div class="col-md-8">
                    <div class="card p-4 p-md-5">
                        <div class="d-flex align-items-center mb-3">
                            <span class="badge bg-danger fs-6 me-2">Setup Required</span>
                            <h3 class="m-0 text-white">Database <code>cinema_booking</code> Not Found</h3>
                        </div>
                        <p class="text-secondary">Please import the provided SQL file into your local MySQL server (XAMPP phpMyAdmin).</p>
                        <h6 class="text-white mt-4">Local Setup Steps:</h6>
                        <ol class="text-light">
                            <li>Open XAMPP Control Panel and start <strong>Apache</strong> and <strong>MySQL</strong>.</li>
                            <li>Go to <a href="http://localhost/phpmyadmin" target="_blank" class="text-danger fw-bold">http://localhost/phpmyadmin</a>.</li>
                            <li>Click on the <strong>Import</strong> tab.</li>
                            <li>Choose the file located at: <code>database/cinema_booking.sql</code></li>
                            <li>Click <strong>Import</strong> at the bottom.</li>
                        </ol>
                        <div class="mt-4">
                            <a href="" class="btn btn-danger px-4 py-2" style="background: linear-gradient(135deg, #ff0055 0%, #7928ca 100%); border:none;">Refresh Page</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </body>
    </html>';
}

/**
 * Diagnostic screen for connection errors
 */
function renderDatabaseConnectionError(string $debugMessage = ''): string {
    $isProd = defined('APP_IS_PRODUCTION') ? APP_IS_PRODUCTION : !empty($GLOBALS['isProduction']);

    if ($isProd) {
        // Safe, generic production error page: NEVER expose host, user, password, or DSN
        return '
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Service Unavailable - CINEMA BOOKING</title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
            <style>
                body { background: #06070a; color: #f3f4f6; font-family: system-ui, -apple-system, sans-serif; display: flex; align-items: center; min-height: 100vh; }
                .card { background: #0f121c; border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.8); }
            </style>
        </head>
        <body>
            <div class="container py-5">
                <div class="row justify-content-center">
                    <div class="col-md-7 col-lg-6">
                        <div class="card p-4 p-md-5 text-center">
                            <span class="fs-1 text-danger mb-3 d-inline-block"><i class="bi bi-exclamation-octagon-fill"></i></span>
                            <h3 class="text-white fw-bold mb-2">Service Temporarily Unavailable</h3>
                            <p class="text-secondary small mb-4">We are experiencing technical difficulties establishing a connection to our database. Our systems have logged this issue. Please try again in a few moments.</p>
                            <div>
                                <a href="" class="btn btn-outline-danger px-4 py-2 rounded-pill fw-semibold">Refresh Page</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </body>
        </html>';
    }

    // Localhost debug screen for developer assistance
    return '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Database Connection Error - Local Development</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            body { background: #07080c; color: #f3f4f6; font-family: system-ui, -apple-system, sans-serif; display: flex; align-items: center; min-height: 100vh; }
            .card { background: #0e111a; border: 1px solid rgba(239, 68, 68, 0.4); border-radius: 16px; }
        </style>
    </head>
    <body>
        <div class="container py-5">
            <div class="row justify-content-center">
                <div class="col-md-8">
                    <div class="card p-4 p-md-5">
                        <h3 class="text-danger mb-3">Database Connection Error (Local)</h3>
                        <p class="text-secondary">Could not connect to MySQL server with current local configuration.</p>
                        ' . (!empty($debugMessage) ? '<div class="alert alert-dark border-secondary text-warning small font-monospace">' . htmlspecialchars($debugMessage) . '</div>' : '') . '
                        <p class="text-secondary small mb-1">Host: <code>' . htmlspecialchars(DB_HOST) . '</code> | Port: <code>' . htmlspecialchars(DB_PORT) . '</code> | Database: <code>' . htmlspecialchars(DB_NAME) . '</code></p>
                        <p class="text-light small mt-3">Ensure MySQL is running in XAMPP and check credentials in <code>config/database.php</code> or environment variables.</p>
                        <div class="mt-4">
                            <a href="" class="btn btn-danger px-4 py-2">Retry</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </body>
    </html>';
}
