<?php
/**
 * Concurrent Seat Booking & Expired Hold Retry Test
 * Runs against an isolated temporary test database (never production).
 */

if (php_sapi_name() !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/functions.php';

function assert_true_conc(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        exit(1);
    }
    echo "[PASS] {$msg}\n";
}

$pdo = getDBConnection();

// Ensure two distinct test users exist
$pdo->exec("DELETE FROM users WHERE email IN ('conc_user_a@test.local', 'conc_user_b@test.local')");
$passHash = password_hash('Test@1234', PASSWORD_DEFAULT);
$insUser = $pdo->prepare("INSERT INTO users (full_name, email, phone, password, status) VALUES (?, ?, ?, ?, 'active')");
$insUser->execute(['Concurrent User A', 'conc_user_a@test.local', '9000000001', $passHash]);
$userA = (int)$pdo->lastInsertId();
$insUser->execute(['Concurrent User B', 'conc_user_b@test.local', '9000000002', $passHash]);
$userB = (int)$pdo->lastInsertId();

// Pick an active future show and an unbooked seat on its screen
$showRow = $pdo->query("
    SELECT s.id AS show_id, s.screen_id
    FROM shows s
    WHERE s.status = 'active' AND s.show_date >= CURDATE()
    ORDER BY s.id ASC LIMIT 1
")->fetch();
assert_true_conc((bool)$showRow, 'Found active show for concurrent booking test');
$showId = (int)$showRow['show_id'];

$seatStmt = $pdo->prepare("
    SELECT st.id, st.seat_code
    FROM seats st
    WHERE st.screen_id = ?
      AND st.id NOT IN (SELECT bs.seat_id FROM booking_seats bs WHERE bs.show_id = ?)
    ORDER BY st.id DESC LIMIT 1
");
$seatStmt->execute([(int)$showRow['screen_id'], $showId]);
$seatRow = $seatStmt->fetch();
assert_true_conc((bool)$seatRow, 'Found available seat (' . ($seatRow['seat_code'] ?? '?') . ') for concurrent race');
$seatId = (int)$seatRow['id'];

// Launch two simultaneous worker processes synchronized to start at barrierTs = now + 0.35s
$phpBin = PHP_BINARY;
$workerScript = __DIR__ . '/concurrent-worker.php';
$barrier = microtime(true) + 0.35;

$cmdA = escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . " {$userA} {$showId} {$seatId} {$barrier}";
$cmdB = escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . " {$userB} {$showId} {$seatId} {$barrier}";

$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$procA = proc_open($cmdA, $descriptors, $pipesA);
$procB = proc_open($cmdB, $descriptors, $pipesB);

fclose($pipesA[0]);
fclose($pipesB[0]);

$outA = stream_get_contents($pipesA[1]);
$errA = stream_get_contents($pipesA[2]);
fclose($pipesA[1]);
fclose($pipesA[2]);

$outB = stream_get_contents($pipesB[1]);
$errB = stream_get_contents($pipesB[2]);
fclose($pipesB[1]);
fclose($pipesB[2]);

$codeA = proc_close($procA);
$codeB = proc_close($procB);

$resA = json_decode(trim($outA), true);
$resB = json_decode(trim($outB), true);

assert_true_conc($codeA === 0 && is_array($resA), "Worker A exited cleanly: {$outA}");
assert_true_conc($codeB === 0 && is_array($resB), "Worker B exited cleanly: {$outB}");

$successCount = ((int)!empty($resA['ok'])) + ((int)!empty($resB['ok']));
$failCount    = ((int)empty($resA['ok'])) + ((int)empty($resB['ok']));

assert_true_conc($successCount === 1, "Exactly 1 user succeeded in reserving seat {$seatRow['seat_code']} (got {$successCount})");
assert_true_conc($failCount === 1, "Exactly 1 user received seat-unavailable conflict (got {$failCount})");

$loser = empty($resA['ok']) ? $resA : $resB;
$winner = !empty($resA['ok']) ? $resA : $resB;
assert_true_conc(($loser['code'] ?? 0) === 409, 'Loser received HTTP/conflict code 409: ' . ($loser['error'] ?? ''));

// Verify database consistency: only 1 booking_seats row for (show_id, seat_id)
$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_seats WHERE show_id = ? AND seat_id = ?");
$cntStmt->execute([$showId, $seatId]);
assert_true_conc((int)$cntStmt->fetchColumn() === 1, 'Database booking_seats contains exactly 1 lock row (zero duplicates)');

// Test Expired Seat Hold & Retry Behavior
$winningBookingId = (int)$winner['booking_id'];
$pdo->prepare("UPDATE bookings SET expires_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE id = ?")->execute([$winningBookingId]);

$retryUser = ($winner['user_id'] === $userA) ? $userB : $userA;
$barrier2 = microtime(true) + 0.05;
$retryOut = shell_exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . " {$retryUser} {$showId} {$seatId} {$barrier2}");
$retryRes = json_decode(trim((string)$retryOut), true);

assert_true_conc(is_array($retryRes) && !empty($retryRes['ok']), 'Second user succeeded after previous hold expired: ' . $retryOut);

$oldStatus = $pdo->prepare("SELECT booking_status FROM bookings WHERE id = ?");
$oldStatus->execute([$winningBookingId]);
assert_true_conc($oldStatus->fetchColumn() === 'expired', 'Expired booking transitioned to booking_status=expired');

// Clean up test booking & test users so suite remains tidy
$newBookingId = (int)$retryRes['booking_id'];
$pdo->prepare("DELETE FROM booking_seats WHERE booking_id IN (?, ?)")->execute([$winningBookingId, $newBookingId]);
$pdo->prepare("DELETE FROM bookings WHERE id IN (?, ?)")->execute([$winningBookingId, $newBookingId]);
$pdo->prepare("DELETE FROM users WHERE id IN (?, ?)")->execute([$userA, $userB]);

echo "CONCURRENT_BOOKING_TEST_PASSED\n";
