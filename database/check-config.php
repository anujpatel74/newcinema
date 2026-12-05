<?php
/**
 * CINEMA BOOKING - CLI Startup Database Configuration Validator
 * Validates mandatory DB configuration without printing passwords or full connection URLs.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Access denied: CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';

if (defined('DB_CONFIG_ERROR') && DB_CONFIG_ERROR !== '') {
    fwrite(STDERR, '[ENTRYPOINT FATAL] Invalid database configuration: ' . DB_CONFIG_ERROR . "\n");
    exit(1);
}

$missing = [];
if (DB_HOST === '') $missing[] = 'host';
if (DB_PORT === '' || !ctype_digit((string)DB_PORT) || (int)DB_PORT < 1 || (int)DB_PORT > 65535) $missing[] = 'port';
if (DB_NAME === '') $missing[] = 'database';
if (DB_USER === '') $missing[] = 'username';

if (!empty($missing)) {
    fwrite(STDERR, '[ENTRYPOINT FATAL] Missing or invalid database configuration field(s): ' . implode(', ', $missing) . "\n");
    exit(1);
}

echo sprintf(
    "[CONFIG OK] Environment=%s Host=%s Port=%s Database=%s User=%s\n",
    APP_ENV,
    DB_HOST,
    DB_PORT,
    DB_NAME,
    DB_USER
);
exit(0);
