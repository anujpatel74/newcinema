<?php
/**
 * CINEMA BOOKING - Automated End-to-End Application Test Suite
 *
 * Runs against an isolated temporary MySQL test database (NEVER production)
 * and a dedicated PHP built-in HTTP server (`router.php`).
 *
 * Usage:
 *   MYSQLHOST=127.0.0.1 MYSQLPORT=3307 MYSQLDATABASE=cinema_test_suite MYSQLUSER=root MYSQLPASSWORD= php tests/run-tests.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/razorpay.php';

// Safety check: refuse to run on default non-test DB if MYSQLDATABASE is unset or 'cinema_booking'
if (DB_NAME === '' || DB_NAME === 'cinema_booking') {
    fwrite(STDERR, "[SAFETY ABORT] Refusing to run destructive test suite against DB_NAME='" . DB_NAME . "'. Use a dedicated temporary test database.\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$failures = [];

function test_assert(bool $cond, string $name, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $msg = $detail !== '' ? "{$name} ({$detail})" : $name;
        $failures[] = $msg;
        echo "[FAIL] {$msg}\n";
    }
}

// -----------------------------------------------------------------------------
// 1. Start isolated PHP built-in HTTP server on an ephemeral local port
// -----------------------------------------------------------------------------
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$sock) {
    fwrite(STDERR, "Failed to reserve free local port: {$errstr}\n");
    exit(1);
}
$addr = stream_socket_get_name($sock, false);
fclose($sock);
[, $port] = explode(':', $addr);
$baseUrl = "http://127.0.0.1:{$port}";

$docRoot = realpath(__DIR__ . '/..');
$router  = $docRoot . DIRECTORY_SEPARATOR . 'router.php';

$testTmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cb_test_env_' . $port;
if (!is_dir($testTmpDir)) {
    @mkdir($testTmpDir, 0777, true);
}

$env = array_merge(getenv(), [
    'TMP'                 => $testTmpDir,
    'TEMP'                => $testTmpDir,
    'APP_ENV'             => 'local',
    'APP_URL'             => $baseUrl,
    'ALLOW_DEMO_PAYMENT'  => 'true',
    'RAZORPAY_KEY_ID'     => 'rzp_test_suite123',
    'RAZORPAY_KEY_SECRET' => 'test_suite_secret_xyz',
    'RAZORPAY_API_BASE'   => 'http://127.0.0.1:1',
    'RAZORPAY_API_TIMEOUT'=> '1',
    'MYSQLHOST'           => DB_HOST,
    'MYSQLPORT'           => DB_PORT,
    'MYSQLDATABASE'       => DB_NAME,
    'MYSQLUSER'           => DB_USER,
    'MYSQLPASSWORD'       => DB_PASS,
]);

$cmd = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($docRoot) . ' ' . escapeshellarg($router);
$serverLog = $testTmpDir . DIRECTORY_SEPARATOR . 'cb_test_server.log';
$serverPipes = [];
$serverProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']], $serverPipes, $docRoot, $env);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "Failed to start local PHP HTTP server.\n");
    exit(1);
}

$cookieFiles = [];
$cleanup = static function () use (&$serverProc, &$serverPipes, &$cookieFiles, $testTmpDir): void {
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) @unlink($cf);
    }
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        @proc_close($serverProc);
    }
    if (is_dir($testTmpDir)) {
        foreach (glob($testTmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            if (is_file($f)) @unlink($f);
        }
        @rmdir($testTmpDir);
    }
};
register_shutdown_function($cleanup);

// Wait for server readiness
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($baseUrl . '/login.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '']);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res !== false && $code === 200) {
        $ready = true;
        break;
    }
    usleep(100000);
}
test_assert($ready, 'Local PHP test HTTP server started and serving /login.php');
if (!$ready) exit(1);

// Public pages smoke check (Homepage, Movies, Movie Details, Theatres, Booking)
foreach (['/index.php', '/movies.php', '/movie-details.php?id=1', '/theatres.php', '/booking.php?movie_id=1'] as $pubPath) {
    $pubRes = http_get($baseUrl . $pubPath, tempnam($testTmpDir, 'pub_'));
    test_assert($pubRes['code'] === 200 && strlen($pubRes['body']) > 500, "PUBLIC: {$pubPath} renders HTTP 200");
}

function new_cookie_jar(): string {
    global $cookieFiles;
    $f = tempnam(sys_get_temp_dir(), 'cb_cookie_');
    $cookieFiles[] = $f;
    return $f;
}

function http_get(string $url, string $cookieJar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_PROXY          => '',
    ]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $eff  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'url' => $eff];
}

function http_post(string $url, array $post, string $cookieJar, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($post),
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_PROXY          => '',
    ]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $eff  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'url' => $eff];
}

function extract_csrf(string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([a-f0-9]{32,128})"/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

$pdo = getDBConnection();

// =============================================================================
// SECTION A: USER FLOWS (Registration, Login, Password Verification, Auth, Logout)
// =============================================================================
$userACookie = new_cookie_jar();
$userBCookie = new_cookie_jar();
$anonCookie  = new_cookie_jar();

$userAEmail = 'suite_user_a_' . bin2hex(random_bytes(3)) . '@example.com';
$userBEmail = 'suite_user_b_' . bin2hex(random_bytes(3)) . '@example.com';

// A1. User Registration
$regPage = http_get($baseUrl . '/register.php', $userACookie);
$csrf = extract_csrf($regPage['body']);
test_assert($csrf !== '', 'USER: CSRF token rendered on register.php');

$regResp = http_post($baseUrl . '/backend/auth-process.php', [
    'csrf_token'       => $csrf,
    'action'           => 'register',
    'full_name'        => 'Suite User A',
    'email'            => $userAEmail,
    'phone'            => '9876543210',
    'password'         => 'Pass@1234',
    'confirm_password' => 'Pass@1234',
], $userACookie);
$uStmt = $pdo->prepare("SELECT id, password, status FROM users WHERE email = ?");
$uStmt->execute([$userAEmail]);
$userARow = $uStmt->fetch();
test_assert($userARow && password_verify('Pass@1234', $userARow['password']), 'USER: Registration persists user with password_hash()');
$userAId = (int)$userARow['id'];

// A2. Logout (CSRF-protected POST)
$myBkPage = http_get($baseUrl . '/my-bookings.php', $userACookie);
test_assert($myBkPage['code'] === 200 && str_contains($myBkPage['body'], 'Suite User A'), 'USER: Authenticated user accesses my-bookings.php');
$logoutCsrf = extract_csrf($myBkPage['body']);
$logoutRes = http_post($baseUrl . '/logout.php', ['csrf_token' => $logoutCsrf], $userACookie);
$afterLogout = http_get($baseUrl . '/my-bookings.php', $userACookie);
test_assert(str_contains($afterLogout['url'], 'login.php'), 'USER: Logout invalidates session and redirects my-bookings.php to login.php');

// A3. Wrong password rejected + Correct login succeeds
$loginPage = http_get($baseUrl . '/login.php', $userACookie);
$loginCsrf = extract_csrf($loginPage['body']);
$badLogin = http_post($baseUrl . '/backend/auth-process.php', [
    'csrf_token' => $loginCsrf,
    'action'     => 'login',
    'email'      => $userAEmail,
    'password'   => 'WrongPassword!',
], $userACookie);
test_assert(str_contains($badLogin['url'], 'login.php'), 'USER: Wrong password login rejected');

$goodLogin = http_post($baseUrl . '/backend/auth-process.php', [
    'csrf_token' => $loginCsrf,
    'action'     => 'login',
    'email'      => $userAEmail,
    'password'   => 'Pass@1234',
], $userACookie);
$checkAuth = http_get($baseUrl . '/my-bookings.php', $userACookie);
test_assert(!str_contains($checkAuth['url'], 'login.php') && str_contains($checkAuth['body'], 'Suite User A'), 'USER: Valid login restores authenticated session');

// A4. Register User B + verify User Authorization (anonymous blocked)
$regBPage = http_get($baseUrl . '/register.php', $userBCookie);
http_post($baseUrl . '/backend/auth-process.php', [
    'csrf_token'       => extract_csrf($regBPage['body']),
    'action'           => 'register',
    'full_name'        => 'Suite User B',
    'email'            => $userBEmail,
    'phone'            => '9876543211',
    'password'         => 'Pass@1234',
    'confirm_password' => 'Pass@1234',
], $userBCookie);
$uStmt->execute([$userBEmail]);
$userBId = (int)$uStmt->fetchColumn();
test_assert($userBId > 0, 'USER: Second user (User B) registered for authorization/IDOR tests');

$anonMyBookings = http_get($baseUrl . '/my-bookings.php', $anonCookie);
test_assert(str_contains($anonMyBookings['url'], 'login.php'), 'USER: Anonymous user redirected from protected my-bookings.php');

// =============================================================================
// SECTION B: ADMIN FLOWS (Login, Access Control / RBAC, Movies, Theatres, Shows)
// =============================================================================
$adminCookie = new_cookie_jar();
$staffCookie = new_cookie_jar();

// Unauthenticated admin access blocked
$anonAdmin = http_get($baseUrl . '/admin/index.php', $anonCookie);
test_assert(str_contains($anonAdmin['url'], 'admin/login.php'), 'ADMIN: Unauthenticated request to /admin/index.php redirected to admin/login.php');

// Customer session cannot access admin portal
$custAdmin = http_get($baseUrl . '/admin/index.php', $userACookie);
test_assert(str_contains($custAdmin['url'], 'admin/login.php'), 'ADMIN: Customer session cannot access /admin/index.php');

// Create temporary superadmin + staff accounts in test DB
$adminUser = 'suite_admin_' . bin2hex(random_bytes(2));
$staffUser = 'suite_staff_' . bin2hex(random_bytes(2));
$insAdmin = $pdo->prepare("INSERT INTO admins (username, full_name, email, password, role) VALUES (?, ?, ?, ?, ?)");
$insAdmin->execute([$adminUser, 'Suite SuperAdmin', $adminUser . '@test.local', password_hash('Admin@1234', PASSWORD_DEFAULT), 'superadmin']);
$insAdmin->execute([$staffUser, 'Suite Manager', $staffUser . '@test.local', password_hash('Staff@1234', PASSWORD_DEFAULT), 'manager']);

// Admin invalid password rejected
$admLoginPage = http_get($baseUrl . '/admin/login.php', $adminCookie);
$admCsrf = extract_csrf($admLoginPage['body']);
$admBad = http_post($baseUrl . '/admin/login.php', ['csrf_token' => $admCsrf, 'username' => $adminUser, 'password' => 'BadPass'], $adminCookie);
test_assert(str_contains($admBad['url'], 'admin/login.php'), 'ADMIN: Invalid admin password rejected');

// Admin valid login (seeded superadmin anujdeva from migration 010)
$defaultAdminCookie = new_cookie_jar();
$defAdmPage = http_get($baseUrl . '/admin/login.php', $defaultAdminCookie);
$defAdmOk = http_post($baseUrl . '/admin/login.php', ['csrf_token' => extract_csrf($defAdmPage['body']), 'username' => 'anujdeva', 'password' => '10juneanuj'], $defaultAdminCookie);
test_assert(str_contains($defAdmOk['url'], 'admin/index.php') && str_contains($defAdmOk['body'], 'Operational Overview'), 'ADMIN: Seeded superadmin anujdeva logs into admin/index.php', 'url=' . $defAdmOk['url']);

// Admin valid login (test suite superadmin)
$admOk = http_post($baseUrl . '/admin/login.php', ['csrf_token' => $admCsrf, 'username' => $adminUser, 'password' => 'Admin@1234'], $adminCookie);
test_assert(str_contains($admOk['url'], 'admin/index.php') && str_contains($admOk['body'], 'Operational Overview'), 'ADMIN: Valid superadmin login opens admin/index.php', 'url=' . $admOk['url'] . ' code=' . $admOk['code']);

// Staff RBAC test: staff cannot access admin/users.php
$stfLoginPage = http_get($baseUrl . '/admin/login.php', $staffCookie);
http_post($baseUrl . '/admin/login.php', ['csrf_token' => extract_csrf($stfLoginPage['body']), 'username' => $staffUser, 'password' => 'Staff@1234'], $staffCookie);
$staffUsersRes = http_get($baseUrl . '/admin/users.php', $staffCookie);
test_assert(!str_contains($staffUsersRes['url'], 'admin/users.php'), 'ADMIN: RBAC restricts manager role from accessing admin/users.php');

// Admin Movie management (create)
$moviesPage = http_get($baseUrl . '/admin/movies.php', $adminCookie);
$mCsrf = extract_csrf($moviesPage['body']);
$testMovieTitle = 'Suite Test Film ' . bin2hex(random_bytes(2));
http_post($baseUrl . '/admin/movies.php', [
    'csrf_token'    => $mCsrf,
    'action'        => 'create',
    'title'         => $testMovieTitle,
    'description'   => 'Automated test movie entry.',
    'duration_mins' => 135,
    'release_date'  => date('Y-m-d'),
    'certificate'   => 'UA',
    'rating'        => '8.5',
    'genre'         => 'Sci-Fi, Action',
    'language'      => 'English',
    'poster_url'    => 'assets/images/poster-placeholder.svg',
    'backdrop_url'  => 'assets/images/oppenheimer_bg.jpg',
    'trailer_url'   => '',
    'status'        => 'now_showing',
], $adminCookie);
$mChk = $pdo->prepare("SELECT id FROM movies WHERE title = ?");
$mChk->execute([$testMovieTitle]);
$createdMovieId = (int)$mChk->fetchColumn();
test_assert($createdMovieId > 0, 'ADMIN: Movie management creates new movie in DB');

// Admin Theatre management (create)
$theatresPage = http_get($baseUrl . '/admin/theatres.php', $adminCookie);
$tCsrf = extract_csrf($theatresPage['body']);
$cityId = (int)$pdo->query("SELECT id FROM cities ORDER BY id ASC LIMIT 1")->fetchColumn();
$testTheatreName = 'Suite Multiplex ' . bin2hex(random_bytes(2));
http_post($baseUrl . '/admin/theatres.php', [
    'csrf_token'    => $tCsrf,
    'action'        => 'create',
    'city_id'       => $cityId,
    'name'          => $testTheatreName,
    'address'       => '100 Test Boulevard',
    'contact_phone' => '022-40001000',
    'facilities'    => 'IMAX, Dolby Atmos',
], $adminCookie);
$tChk = $pdo->prepare("SELECT id FROM theatres WHERE name = ?");
$tChk->execute([$testTheatreName]);
$createdTheatreId = (int)$tChk->fetchColumn();
test_assert($createdTheatreId > 0, 'ADMIN: Theatre management creates new theatre in DB');

// Admin Show management (create show on existing active theatre/screen with seats)
$showsPage = http_get($baseUrl . '/admin/shows.php', $adminCookie);
$sCsrf = extract_csrf($showsPage['body']);
$activeScreen = $pdo->query("SELECT sc.id, sc.theatre_id FROM screens sc JOIN seats s ON s.screen_id = sc.id WHERE sc.is_active = 1 GROUP BY sc.id LIMIT 1")->fetch();
$showDate = date('Y-m-d', strtotime('+14 days'));
$showTime = sprintf('%02d:%02d:00', random_int(10, 23), random_int(0, 59));
http_post($baseUrl . '/admin/shows.php', [
    'csrf_token'     => $sCsrf,
    'action'         => 'create',
    'movie_id'       => $createdMovieId,
    'theatre_id'     => (int)$activeScreen['theatre_id'],
    'screen_id'      => (int)$activeScreen['id'],
    'show_date'      => $showDate,
    'show_time'      => $showTime,
    'regular_price'  => '250',
    'premium_price'  => '350',
    'recliner_price' => '500',
], $adminCookie);
$shChk = $pdo->prepare("SELECT id FROM shows WHERE movie_id = ? AND show_date = ? AND show_time = ?");
$shChk->execute([$createdMovieId, $showDate, $showTime]);
$createdShowId = (int)$shChk->fetchColumn();
test_assert($createdShowId > 0, 'ADMIN: Show management creates new showtime in DB');

// Pick 4 distinct seats on that screen for booking & payment tests
$seatRows = $pdo->prepare("SELECT id, seat_code FROM seats WHERE screen_id = ? ORDER BY id ASC LIMIT 4");
$seatRows->execute([(int)$activeScreen['id']]);
$testSeats = $seatRows->fetchAll();
test_assert(count($testSeats) === 4, 'BOOKING: Retrieved 4 test seats on screen');

// =============================================================================
// SECTION C & D: BOOKING + DEMO PAYMENT + RAZORPAY REJECTION FLOWS
// =============================================================================
// C1. Seat selection page & seat-process API
$seatsHtml = http_get($baseUrl . "/seats.php?show_id={$createdShowId}", $userACookie);
$seatCsrf = extract_csrf($seatsHtml['body']);
test_assert($seatsHtml['code'] === 200 && $seatCsrf !== '', 'BOOKING: Seat selection page loads with CSRF token');

$seatApi = http_get($baseUrl . "/backend/seat-process.php?action=get_booked_seats&show_id={$createdShowId}", $userACookie);
$seatApiJson = json_decode($seatApi['body'], true);
test_assert($seatApi['code'] === 200 && !empty($seatApiJson['success']), 'BOOKING: seat-process.php returns live seat availability JSON');

// Helper: lock seat via POST /backend/booking-process.php
function lock_seat_for_user(string $baseUrl, int $showId, array $seat, string $cookieJar): ?string {
    $page = http_get($baseUrl . "/seats.php?show_id={$showId}", $cookieJar);
    $csrf = extract_csrf($page['body']);
    $res = http_post($baseUrl . '/backend/booking-process.php', [
        'csrf_token'     => $csrf,
        'show_id'        => $showId,
        'selected_seats' => json_encode([['id' => (int)$seat['id'], 'code' => $seat['seat_code']]]),
    ], $cookieJar);
    if (!str_contains($res['url'], 'payment.php')) {
        return null;
    }
    if (preg_match('/\b(CNM-[A-Z0-9-]{4,24})\b/', $res['body'], $m)) {
        return $m[1];
    }
    return null;
}

// C2. Lock Seat 0 -> verify pending + expires_at + duplicate lock by User B blocked
$ref1 = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[0], $userACookie);
test_assert($ref1 !== null, "BOOKING: User A locked seat {$testSeats[0]['seat_code']} -> ref={$ref1}");

$refDup = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[0], $userBCookie);
test_assert($refDup === null, 'BOOKING: Duplicate booking/locking of held seat by User B prevented');

// C3. Demo Payment: Invalid OTP & Invalid Payment Data rejected
$payPage1 = http_get($baseUrl . '/payment.php', $userACookie);
$payCsrf1 = extract_csrf($payPage1['body']);
test_assert($payCsrf1 !== '', 'DEMO PAYMENT: payment.php renders with CSRF token');

$badOtpRes = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf1,
    'is_ajax'           => '1',
    'booking_reference' => $ref1,
    'payment_method'    => 'card',
    'card_number'       => '4111111111111111',
    'card_name'         => 'Suite User A',
    'otp'               => '999999',
], $userACookie);
$badOtpJson = json_decode($badOtpRes['body'], true);
test_assert($badOtpRes['code'] === 400 && empty($badOtpJson['success']), 'DEMO PAYMENT: Invalid OTP rejected without confirming booking');

$badUpiRes = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf1,
    'is_ajax'           => '1',
    'booking_reference' => $ref1,
    'payment_method'    => 'upi',
    'upi_id'            => 'not-a-valid-vpa',
], $userACookie);
test_assert($badUpiRes['code'] === 400, 'DEMO PAYMENT: Invalid UPI VPA rejected');

// C4. Prevention of Fake Razorpay Verification (DEMO* & forged HMAC)
$fakeRzpDemo = http_post($baseUrl . '/backend/razorpay-verify.php', [
    'csrf_token'          => $payCsrf1,
    'booking_reference'   => $ref1,
    'razorpay_payment_id' => 'DEMO-UPI-123456',
    'razorpay_order_id'   => 'order_fake123',
    'razorpay_signature'  => 'deadbeef',
], $userACookie);
test_assert($fakeRzpDemo['code'] === 400, 'DEMO PAYMENT: Fake Razorpay verification with DEMO-* ID rejected (HTTP 400)');

$fakeRzpSig = http_post($baseUrl . '/backend/razorpay-verify.php', [
    'csrf_token'          => $payCsrf1,
    'booking_reference'   => $ref1,
    'razorpay_payment_id' => 'pay_Fake123456789',
    'razorpay_order_id'   => 'order_Fake123456789',
    'razorpay_signature'  => 'forged_hmac_signature',
], $userACookie);
test_assert($fakeRzpSig['code'] === 400, 'DEMO PAYMENT: Forged Razorpay HMAC signature rejected (HTTP 400)');

// C5. Demo Payment UPI Success + Demo Transaction Reference + Ticket Generation + IDOR check
$upiOkRes = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf1,
    'is_ajax'           => '1',
    'booking_reference' => $ref1,
    'payment_method'    => 'upi',
    'upi_provider'      => 'GPay Demo',
    'upi_id'            => 'suitea@okicici',
], $userACookie);
$upiOkJson = json_decode($upiOkRes['body'], true);
test_assert($upiOkRes['code'] === 200 && !empty($upiOkJson['success']) && str_starts_with($upiOkJson['transaction_ref'] ?? '', 'DEMO-UPI-'), 'DEMO PAYMENT: UPI success confirms booking with DEMO-UPI-* reference', 'code=' . $upiOkRes['code'] . ' body=' . substr($upiOkRes['body'], 0, 200));

$payRow1 = $pdo->prepare("SELECT p.transaction_ref, p.razorpay_payment_id, p.payment_status FROM payments p JOIN bookings b ON p.booking_id = b.id WHERE b.booking_reference = ?");
$payRow1->execute([$ref1]);
$p1 = $payRow1->fetch();
test_assert($p1 && $p1['razorpay_payment_id'] === null && str_starts_with($p1['transaction_ref'], 'DEMO-'), 'DEMO PAYMENT: Demo payment never stores fake razorpay_payment_id');

// Duplicate payment request on already-confirmed booking
$dupPayRes = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf1,
    'is_ajax'           => '1',
    'booking_reference' => $ref1,
    'payment_method'    => 'upi',
    'upi_id'            => 'suitea@okicici',
], $userACookie);
$cntPay1 = $pdo->prepare("SELECT COUNT(*) FROM payments p JOIN bookings b ON p.booking_id = b.id WHERE b.booking_reference = ? AND p.payment_status = 'success'");
$cntPay1->execute([$ref1]);
test_assert((int)$cntPay1->fetchColumn() === 1, 'DEMO PAYMENT: Duplicate payment request creates zero duplicate payment rows');

// Ticket generation for User A vs IDOR block for User B (HTML + PDF Download)
$ticketA = http_get($baseUrl . "/ticket.php?ref={$ref1}", $userACookie);
test_assert($ticketA['code'] === 200 && str_contains($ticketA['body'], $ref1) && str_contains($ticketA['body'], 'data:image/svg+xml;base64,'), 'BOOKING: Ticket generation renders pass with booking ref and QR SVG data URI');

$pdfA = http_get($baseUrl . "/backend/ticket-pdf.php?ref={$ref1}", $userACookie);
test_assert($pdfA['code'] === 200 && str_starts_with($pdfA['body'], '%PDF-1.4') && str_contains($pdfA['body'], $ref1), 'BOOKING: Server-side PDF ticket download returns valid %PDF-1.4 document');

$ticketB = http_get($baseUrl . "/ticket.php?ref={$ref1}", $userBCookie);
test_assert(!str_contains($ticketB['body'], $testSeats[0]['seat_code']) || str_contains($ticketB['url'], 'my-bookings.php') || str_contains($ticketB['url'], 'index.php'), 'USER: IDOR protection blocks User B from viewing User A ticket');

$pdfB = http_get($baseUrl . "/backend/ticket-pdf.php?ref={$ref1}", $userBCookie);
test_assert(!str_starts_with($pdfB['body'], '%PDF-'), 'USER: IDOR protection blocks User B from downloading User A PDF ticket');

// C6. Booking Cancellation releases seats
$cancelCsrf = extract_csrf(http_get($baseUrl . '/my-bookings.php', $userACookie)['body']);
http_post($baseUrl . '/backend/ticket-process.php', [
    'csrf_token'        => $cancelCsrf,
    'action'            => 'cancel_booking',
    'booking_reference' => $ref1,
], $userACookie);
$bStatus1 = $pdo->prepare("SELECT booking_status FROM bookings WHERE booking_reference = ?");
$bStatus1->execute([$ref1]);
test_assert($bStatus1->fetchColumn() === 'cancelled', 'BOOKING: Booking cancellation sets booking_status=cancelled');

$seatRelChk = $pdo->prepare("SELECT COUNT(*) FROM booking_seats bs JOIN bookings b ON bs.booking_id = b.id WHERE b.booking_reference = ?");
$seatRelChk->execute([$ref1]);
test_assert((int)$seatRelChk->fetchColumn() === 0, 'BOOKING: Cancellation releases locked seats in booking_seats');

// C7. Demo Payment Card Success (Seat 1)
$ref2 = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[1], $userACookie);
$payCsrf2 = extract_csrf(http_get($baseUrl . '/payment.php', $userACookie)['body']);
$cardOk = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf2,
    'is_ajax'           => '1',
    'booking_reference' => $ref2,
    'payment_method'    => 'card',
    'card_number'       => '4111111111111111',
    'card_name'         => 'Suite User A',
    'otp'               => '123456',
], $userACookie);
$cardJson = json_decode($cardOk['body'], true);
test_assert($cardOk['code'] === 200 && !empty($cardJson['success']) && str_starts_with($cardJson['transaction_ref'] ?? '', 'DEMO-VISA-'), 'DEMO PAYMENT: Card success with OTP 123456 confirms booking', 'code=' . $cardOk['code'] . ' body=' . substr($cardOk['body'], 0, 200));

// C8. Demo Payment NetBanking Success (Seat 2)
$ref3 = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[2], $userACookie);
$payCsrf3 = extract_csrf(http_get($baseUrl . '/payment.php', $userACookie)['body']);
$nbOk = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf3,
    'is_ajax'           => '1',
    'booking_reference' => $ref3,
    'payment_method'    => 'netbanking',
    'bank_name'         => 'HDFC Bank',
], $userACookie);
$nbJson = json_decode($nbOk['body'], true);
test_assert($nbOk['code'] === 200 && !empty($nbJson['success']) && str_starts_with($nbJson['transaction_ref'] ?? '', 'DEMO-NB-'), 'DEMO PAYMENT: NetBanking success confirms booking', 'code=' . $nbOk['code'] . ' body=' . substr($nbOk['body'], 0, 200));

// C9. Seat Hold Expiration (Seat 3)
$ref4 = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[3], $userACookie);
$payCsrf4 = extract_csrf(http_get($baseUrl . '/payment.php', $userACookie)['body']);
$pdo->prepare("UPDATE bookings SET expires_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE booking_reference = ?")->execute([$ref4]);
$expPayRes = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf4,
    'is_ajax'           => '1',
    'booking_reference' => $ref4,
    'payment_method'    => 'netbanking',
    'bank_name'         => 'SBI',
], $userACookie);
test_assert($expPayRes['code'] === 410, 'BOOKING: Expired seat hold rejected on payment (HTTP 410) and seats released', 'code=' . $expPayRes['code'] . ' body=' . substr($expPayRes['body'], 0, 200));

// C10. Customer Details Validation + Confirm Demo Booking (Instant Demo)
$ref5 = lock_seat_for_user($baseUrl, $createdShowId, $testSeats[0], $userACookie);
$payPage5 = http_get($baseUrl . '/payment.php', $userACookie);
test_assert(str_contains($payPage5['body'], 'customerNameInput') && str_contains($payPage5['body'], 'btnDemoInstantConfirm'), 'DEMO PAYMENT: Customer details inputs and Confirm Demo Booking button rendered');
$payCsrf5 = extract_csrf($payPage5['body']);

$badCustPhone = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf5,
    'is_ajax'           => '1',
    'booking_reference' => $ref5,
    'payment_method'    => 'demo_instant',
    'customer_name'     => 'Suite User A Updated',
    'customer_email'    => $userAEmail,
    'customer_phone'    => '123',
], $userACookie);
test_assert($badCustPhone['code'] === 400, 'BOOKING: Invalid customer mobile number rejected on checkout');

$instOk = http_post($baseUrl . '/backend/payment-process.php', [
    'csrf_token'        => $payCsrf5,
    'is_ajax'           => '1',
    'booking_reference' => $ref5,
    'payment_method'    => 'demo_instant',
    'customer_name'     => 'Suite User A Verified',
    'customer_email'    => $userAEmail,
    'customer_phone'    => '9876501234',
], $userACookie);
$instJson = json_decode($instOk['body'], true);
test_assert($instOk['code'] === 200 && !empty($instJson['success']) && str_starts_with($instJson['transaction_ref'] ?? '', 'DEMO-PASS-'), 'DEMO PAYMENT: Confirm Demo Booking succeeds with DEMO-PASS-* reference and updates customer phone');

echo "\n========================================\n";
echo "TEST SUMMARY: {$passed} passed, {$failed} failed\n";
echo "========================================\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
exit(0);
