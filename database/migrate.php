<?php
/**
 * CINEMA BOOKING - Database Migration Runner
 * Safe, idempotent, non-destructive migration engine with false-status recovery.
 *
 * Usage:
 *   php database/migrate.php         # Run all pending (or false-applied recovery) migrations
 *   php database/migrate.php status  # View migration status & live schema verification
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Access denied: This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../config/database.php';

$action = strtolower($argv[1] ?? 'migrate');

try {
    $pdo = getDBConnection();
} catch (Exception $e) {
    fwrite(STDERR, "[ERROR] Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$requiredAppTables = [
    'users',
    'admins',
    'cities',
    'theatres',
    'screens',
    'seats',
    'movies',
    'shows',
    'bookings',
    'booking_seats',
    'payments',
];

/**
 * Character-level SQL parser that strips standalone SQL comments safely
 * and never splits semicolons inside single-quoted, double-quoted, or backtick strings.
 *
 * @return string[]
 */
function split_sql_statements(string $sql): array {
    // Strip UTF-8 BOM if present
    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        $sql = substr($sql, 3);
    }

    $statements = [];
    $buffer = '';
    $len = strlen($sql);

    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if ($inSingle) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === "'") {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inSingle = false;
                }
            }
            continue;
        }

        if ($inDouble) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === '"') {
                if ($next === '"') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inDouble = false;
                }
            }
            continue;
        }

        if ($inBacktick) {
            $buffer .= $ch;
            if ($ch === '`') {
                if ($next === '`') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inBacktick = false;
                }
            }
            continue;
        }

        // Start of SQL comments outside quotes
        if ($ch === '-' && $next === '-') {
            $third = ($i + 2 < $len) ? $sql[$i + 2] : '';
            if ($third === ' ' || $third === "\t" || $third === "\r" || $third === "\n" || $third === '-' || $third === '') {
                $inLineComment = true;
                $i++;
                continue;
            }
        }
        if ($ch === '#') {
            $inLineComment = true;
            continue;
        }
        if ($ch === '/' && $next === '*') {
            // Preserve MySQL conditional directives /*! ... */
            $third = ($i + 2 < $len) ? $sql[$i + 2] : '';
            if ($third !== '!') {
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        // Quote toggles
        if ($ch === "'") {
            $inSingle = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '`') {
            $inBacktick = true;
            $buffer .= $ch;
            continue;
        }

        // Statement delimiter
        if ($ch === ';') {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    if ($inSingle || $inDouble || $inBacktick || $inBlockComment) {
        throw new RuntimeException('Unterminated SQL string literal, identifier, or block comment.');
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

/**
 * Inspect actual database tables currently present.
 *
 * @return string[]
 */
function fetch_existing_tables(PDO $pdo): array {
    return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Verify all required application tables exist.
 *
 * @return string[] List of missing tables
 */
function get_missing_required_tables(PDO $pdo, array $required): array {
    $existing = array_flip(fetch_existing_tables($pdo));
    $missing = [];
    foreach ($required as $tbl) {
        if (!isset($existing[$tbl])) {
            $missing[] = $tbl;
        }
    }
    return $missing;
}

/**
 * Execute all statements in one migration SQL file sequentially (safe with MySQL DDL).
 */
function execute_migration_file(PDO $pdo, string $filePath): int {
    $filename = basename($filePath);
    $sqlContent = file_get_contents($filePath);
    if ($sqlContent === false) {
        throw new RuntimeException("Cannot read migration file: {$filename}");
    }

    $statements = split_sql_statements($sqlContent);
    if (empty($statements)) {
        throw new RuntimeException("Migration file '{$filename}' is empty or contains no executable SQL statements.");
    }

    foreach ($statements as $index => $stmtSql) {
        try {
            $res = $pdo->query($stmtSql);
            if ($res instanceof PDOStatement) {
                do {
                    if ($res->columnCount() > 0) {
                        $res->fetchAll();
                    }
                } while ($res->nextRowset());
                $res->closeCursor();
            }
        } catch (PDOException $e) {
            $stmtNo = $index + 1;
            $preview = preg_replace('/\s+/', ' ', substr($stmtSql, 0, 140));
            throw new RuntimeException(
                "Migration '{$filename}' failed at statement #{$stmtNo} ({$preview}...): " . $e->getMessage(),
                0,
                $e
            );
        }
    }

    return count($statements);
}

// Acquire database-level advisory lock for write migrations so simultaneous instances never race
$migrationLockName = 'cinema_booking_migration_lock_' . substr(sha1(DB_NAME), 0, 12);
$migrationLockAcquired = false;

if ($action !== 'status') {
    $lockStmt = $pdo->prepare("SELECT GET_LOCK(?, 30)");
    $lockStmt->execute([$migrationLockName]);
    $lockResult = $lockStmt->fetchColumn();
    if ((int)$lockResult !== 1) {
        fwrite(STDERR, "[ERROR] Could not acquire database migration lock '{$migrationLockName}' within 30s.\n");
        exit(1);
    }
    $migrationLockAcquired = true;
    register_shutdown_function(static function () use ($pdo, $migrationLockName, &$migrationLockAcquired): void {
        if ($migrationLockAcquired) {
            try {
                $rel = $pdo->prepare("SELECT RELEASE_LOCK(?)");
                $rel->execute([$migrationLockName]);
            } catch (Throwable $e) {
                // Connection closing also releases MySQL session advisory locks
            }
            $migrationLockAcquired = false;
        }
    });
}

// 1. Ensure migrations tracking table exists
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `migrations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `migration` VARCHAR(255) NOT NULL UNIQUE,
        `batch` INT NOT NULL,
        `applied_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// 2. Discover migration files
$migrationDir = __DIR__ . '/migrations';
if (!is_dir($migrationDir)) {
    mkdir($migrationDir, 0755, true);
}

$files = glob($migrationDir . '/*.sql') ?: [];
sort($files);

// 3. Fetch applied migrations
$appliedStmt = $pdo->query("SELECT migration, batch, applied_at FROM migrations ORDER BY id ASC");
$appliedRows = $appliedStmt->fetchAll();
$appliedMap = [];
foreach ($appliedRows as $row) {
    $appliedMap[$row['migration']] = $row;
}

$maxBatch = (int)$pdo->query("SELECT COALESCE(MAX(batch), 0) FROM migrations")->fetchColumn();
$missingBaseline = get_missing_required_tables($pdo, $requiredAppTables);

// Handle 'status' command
if ($action === 'status') {
    echo "=================================================================================\n";
    echo "CINEMA BOOKING - Database Migration Status\n";
    echo "=================================================================================\n";
    printf("%-42s | %-12s | %-5s | %-20s\n", "Migration File", "Status", "Batch", "Applied At");
    echo "---------------------------------------------------------------------------------\n";

    if (empty($files)) {
        echo "No migration files found in database/migrations/\n";
    }

    foreach ($files as $file) {
        $name = basename($file);
        if (isset($appliedMap[$name])) {
            $status = 'Applied';
            if ($name === '001_create_tables.sql' && !empty($missingBaseline)) {
                $status = 'FALSE-APPLIED';
            }
            printf("%-42s | %-12s | %-5d | %-20s\n", $name, $status, $appliedMap[$name]['batch'], $appliedMap[$name]['applied_at']);
        } else {
            printf("%-42s | %-12s | %-5s | %-20s\n", $name, 'Pending', '-', '-');
        }
    }
    echo "---------------------------------------------------------------------------------\n";
    echo "Missing baseline tables: " . (empty($missingBaseline) ? 'None (All 11 present)' : implode(', ', $missingBaseline)) . "\n";
    echo "=================================================================================\n";
    exit(empty($missingBaseline) ? 0 : 1);
}

// 4. False-migration recovery + pending execution list
$newBatch = $maxBatch + 1;
$toExecute = [];

foreach ($files as $file) {
    $name = basename($file);
    $needsRun = !isset($appliedMap[$name]);
    $reason = 'pending';

    // Detect false baseline record (e.g., 001 recorded in migrations while tables do not exist)
    if ($name === '001_create_tables.sql' && isset($appliedMap[$name]) && !empty($missingBaseline)) {
        $needsRun = true;
        $reason = 'recovery (missing baseline tables: ' . implode(', ', $missingBaseline) . ')';
    }

    // Detect false seed record (002 recorded while cities/movies/seats are all completely empty)
    if ($name === '002_seed_initial_catalog.sql' && isset($appliedMap[$name]) && empty($missingBaseline)) {
        $citiesCnt = (int)$pdo->query("SELECT COUNT(*) FROM `cities`")->fetchColumn();
        $moviesCnt = (int)$pdo->query("SELECT COUNT(*) FROM `movies`")->fetchColumn();
        $seatsCnt  = (int)$pdo->query("SELECT COUNT(*) FROM `seats`")->fetchColumn();
        if ($citiesCnt === 0 && $moviesCnt === 0 && $seatsCnt === 0) {
            $needsRun = true;
            $reason = 'recovery (catalog tables empty)';
        }
    }

    if ($needsRun) {
        $toExecute[] = ['file' => $file, 'name' => $name, 'reason' => $reason];
    }
}

if (empty($toExecute)) {
    // Even if nothing pending, ensure baseline integrity holds
    if (!empty($missingBaseline)) {
        fwrite(STDERR, "[ERROR] Schema verification failed. Missing required tables: " . implode(', ', $missingBaseline) . "\n");
        exit(1);
    }
    echo "[MIGRATE] Database is already up to date and verified (" . count($requiredAppTables) . "/" . count($requiredAppTables) . " core tables intact).\n";
    exit(0);
}

echo "[MIGRATE] Processing " . count($toExecute) . " migration(s) (Batch {$newBatch})...\n";

$recordStmt = $pdo->prepare("
    INSERT INTO `migrations` (`migration`, `batch`, `applied_at`)
    VALUES (?, ?, NOW())
    ON DUPLICATE KEY UPDATE `batch` = VALUES(`batch`), `applied_at` = NOW()
");

foreach ($toExecute as $item) {
    $filename = $item['name'];
    $filePath = $item['file'];
    $reason   = $item['reason'];

    echo "  -> Applying {$filename} [{$reason}]... ";

    try {
        $stmtCount = execute_migration_file($pdo, $filePath);

        // Post-migration verification: once 001 has been processed, verify all 11 baseline tables exist
        if ($filename === '001_create_tables.sql' || isset($appliedMap['001_create_tables.sql'])) {
            $stillMissing = get_missing_required_tables($pdo, $requiredAppTables);
            if (!empty($stillMissing)) {
                throw new RuntimeException(
                    "Post-migration schema verification failed! Missing tables after {$filename}: " . implode(', ', $stillMissing)
                );
            }
        }

        // Only mark migration applied after successful execution AND schema verification
        $recordStmt->execute([$filename, $newBatch]);
        $appliedMap[$filename] = ['migration' => $filename, 'batch' => $newBatch];

        echo "DONE ({$stmtCount} SQL statements verified)\n";
    } catch (Exception $e) {
        echo "FAILED!\n";
        fwrite(STDERR, "[ERROR] " . $e->getMessage() . "\n");
        if ($filename === '005_integrity_constraints_and_archival.sql') {
            try {
                $recRows = $pdo->query("
                    SELECT duplicate_payment_id, kept_payment_id, booking_id, original_razorpay_payment_id, amount, original_status
                    FROM `payment_reconciliation_log`
                    ORDER BY id ASC
                ")->fetchAll();
                if (!empty($recRows)) {
                    fwrite(STDERR, "\n[RECONCILIATION REPORT] Duplicate Razorpay Payment IDs detected (records preserved untouched):\n");
                    foreach ($recRows as $r) {
                        fwrite(STDERR, sprintf(
                            "  - Duplicate payment #%d (kept #%d) | Booking #%d | RZP ID: %s | Amount: %.2f | Status: %s\n",
                            $r['duplicate_payment_id'],
                            $r['kept_payment_id'],
                            $r['booking_id'],
                            $r['original_razorpay_payment_id'],
                            (float)$r['amount'],
                            $r['original_status']
                        ));
                    }
                    fwrite(STDERR, "Action required: Reconcile duplicate payment rows cleanly and re-run `php database/migrate.php`.\n\n");
                }
            } catch (Throwable $ignore) {
                // Reconciliation table may not exist if failure happened earlier
            }
        }
        exit(1);
    }
}

// Final global table integrity check
$finalMissing = get_missing_required_tables($pdo, $requiredAppTables);
if (!empty($finalMissing)) {
    fwrite(STDERR, "[ERROR] Final verification failed. Missing tables: " . implode(', ', $finalMissing) . "\n");
    exit(1);
}

echo "[MIGRATE] All migrations executed and schema integrity verified!\n";
exit(0);
