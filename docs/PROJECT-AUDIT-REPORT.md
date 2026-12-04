# CINEMA BOOKING — Complete Project Audit, Security Review & Architecture Report

**Project Type:** BCA College Academic Project (Core PHP 8.2+, MySQL/MariaDB, Bootstrap 5.3.3, Vanilla ES6 JavaScript)  
**Audit Date:** 2026-12-04  
**Scope:** Complete read-only codebase inspection, live MySQL schema/data audit, static security scan, and non-destructive HTTP/functional verification against `http://127.0.0.1:8000`.  
**Constraint Notice:** No existing source files, assets, or database records were modified or deleted during this audit. All credential/secret values are omitted per security policy.

---

## 1. Overall Project Health

**Overall Health Score: 7.4 / 10 (Functional Core with High-Impact Concurrency, Authorization & Security Hardening Gaps)**

### Strengths Observed
- Clean Core PHP architecture without bloated enterprise frameworks—well suited for a BCA viva demonstration.
- Parameterized PDO queries (`PDO::ATTR_EMULATE_PREPARES => false`) are consistently used across customer and admin endpoints.
- Strong CSRF protection (`hash_equals()`), `password_hash()`/`password_verify()`, `session_regenerate_id(true)` on login/registration/password change, and `HttpOnly` + `SameSite=Lax` cookies.
- Dual-mode checkout cleanly separates **Razorpay** (`backend/razorpay-verify.php` HMAC-SHA256 verification) from offline simulated flows clearly marked **`DEMO ONLY`** (`backend/payment-process.php`).
- Mobile-responsive gold-on-black design with working customer and admin portals.

### Critical & High-Priority Gaps Requiring Immediate Attention
1. **Stale Rows in `booking_seats` Permanently Block Re-Booking After Hold Expiry (`Critical / High`):** `booking_seats` enforces `UNIQUE KEY uq_show_seat_booked (show_id, seat_id)`, yet expired and abandoned pending holds only update `bookings.booking_status` without deleting the orphaned rows in `booking_seats`—reproduced with **3 stale rows** currently locking seats in MySQL (`show_id=1` `B1`,`B2` and `show_id=37` `E7`).
2. **Admin-Only Session Blocked from Viewing Tickets (`High`):** `ticket.php` includes customer-only `includes/auth-check.php`, redirecting admin-only sessions (`$_SESSION['admin_id']`) to customer `login.php` when clicking "View Ticket" from `admin/index.php` or `admin/bookings.php` (reproduced live: `HTTP 302 -> /login.php`).
3. **Hardcoded Fallback Razorpay Secrets in Source Code (`High`):** `config/razorpay.php` defines fallback secret strings when `RAZORPAY_KEY_SECRET` and `RAZORPAY_WEBHOOK_SECRET` are unset in environment variables.
4. **SQL Dump & Schema Directly Accessible Over PHP Built-In Dev Server (`High`):** `.htaccess` blocks work under Apache, but on PHP's built-in server (`start-server.bat`), `/database/cinema_booking.sql` (`HTTP 200`), `/database/migrations/001_create_tables.sql` (`HTTP 200`), and `/Dockerfile` (`HTTP 200`) are directly downloadable.
5. **Unescaped JSON / HTML Attribute & Inline Script XSS Vectors (`High`):** `admin/movies.php`, `admin/theatres.php`, `payment.php`, and `ticket.php` embed strings via unescaped `json_encode()` inside single-quoted `onclick='...'` attributes or `addslashes()` inside `<script>`.

---

## 2. Project Structure Analysis

### Current Inventory Summary
- **Root Customer Pages (12):** `index.php`, `movies.php`, `movie-details.php`, `theatres.php`, `booking.php`, `seats.php`, `payment.php`, `confirmation.php`, `my-bookings.php`, `ticket.php`, `login.php`, `register.php`, `logout.php` (13 root customer `.php` entrypoints).
- **Redundant Auth Wrapper Stubs (`auth/`, 3 files):** `auth/login.php` (47 B), `auth/logout.php` (48 B), `auth/register.php` (50 B) — thin `require_once __DIR__ . '/../...'` forwards.
- **Shared Core Includes (`includes/`, 5 files):** `header.php`, `navbar.php`, `footer.php`, `functions.php`, `auth-check.php`.
- **Backend Endpoints (`backend/`, 9 files):** `auth-process.php`, `movie-process.php`, `movie-search.php`, `movie-details.php`, `booking-process.php`, `payment-process.php`, `razorpay-verify.php`, `razorpay-webhook.php`, `seat-process.php`, `ticket-process.php` (10 files total — mixed library functions and HTTP endpoints).
- **Admin Portal (`admin/`, 9 views + 3 includes):** `index.php`, `login.php`, `logout.php`, `profile.php`, `movies.php`, `theatres.php`, `screens.php`, `shows.php`, `bookings.php`, `users.php`, plus `admin/includes/{auth-check,header,sidebar,footer}.php` (4 includes).
- **Configs & CLI Tools (`config/`, `bin/`, `database/`):** `config/{database,razorpay,tmdb}.php`, `bin/admin-cli.php`, `database/{cinema_booking.sql,migrate.php,backup.php}`, `database/migrations/{001,002,003}_*.sql`.
- **Frontend Assets (`assets/`):**
  - `css/`: `style.css` (50.8 KB), `responsive.css` (4.7 KB), `admin.css` (7.7 KB).
  - `js/`: `hero-slider.js`, `main.js`, `booking.js`, `movie-search.js`, `seats.js`, `validation.js`.
  - `images/` (47 files) and `posters/` (8 files): **28 image/poster files are completely unused** (including all 8 files in `assets/posters/`, duplicate `Jumanji Next Level (1).jpg`, typo `Harry Potter And The Gobet Of Fire.jpg`, non-ASCII `📸 2000x3000.jpg`, generic `download (5..19).jpg`, and 4 stale QR assets).
  - **2 corrupt JPEG files** (`assets/images/deadpool3_bg.jpg` and `dune2_bg.jpg`, both `1,957 B` with MIME type `text/html`).
- **Workspace Clutter / Tooling Artifacts:** `.agents/` folder (`skills/gravitas/...`, 28 files) and `skills-lock.json` reside inside the web root `d:\movie-ticket`. Under Apache/PHP servers without dotfiles blocking `.agents`, agent metadata is inside the web root.

---

## 3. Security Audit Findings

### FINDING SEC-01 — Stale `booking_seats` Rows Lock Seats Permanently After Expiry or Pending Cancellation
- **Severity:** Critical  
- **Affected Files & Lines:** `backend/booking-process.php` (lines 49–54, 86–92, 199–214), `backend/seat-process.php` (lines 22–28), `database/migrations/001_create_tables.sql` (line 161)  
- **Explanation:** `booking_seats` defines `UNIQUE KEY uq_show_seat_booked (show_id, seat_id)`. When pending holds expire (`expires_at < NOW()`) or when a user switches seats on the same show (updating their previous `pending` booking to `cancelled`), only `bookings.booking_status` is updated—the child rows in `booking_seats` are **never deleted**.  
- **Potential Impact:** Those seats appear green/available in `seats.php`, yet any customer attempting to reserve them triggers a MySQL `1062 Duplicate entry` exception, permanently denying service for those seats.  
- **Recommended Solution:** Wrap expiry/pending cancellation cleanup in a transaction that deletes `booking_seats` rows (e.g., `DELETE bs FROM booking_seats bs JOIN bookings b ON bs.booking_id = b.id WHERE ...`) whenever a booking transitions to `expired`, `cancelled`, or `payment_failed`.  
- **Verification Status:** **Reproduced Live** (MySQL query found 3 stale rows currently stuck in `booking_seats`: `show_id=1` seats `B1`,`B2` and `show_id=37` seat `E7`).

---

### FINDING SEC-02 — Admin-Only Session Blocked from Viewing Tickets & Redirected on Admin Cancel
- **Severity:** High  
- **Affected Files & Lines:** `ticket.php` (line 7, line 22), `backend/ticket-process.php` (lines 53–56, 95), `admin/index.php` (line 216), `admin/bookings.php` (lines 136–148)  
- **Explanation:** `ticket.php` loads `includes/auth-check.php` on line 7, which checks `if (!is_logged_in())` (`$_SESSION['user_id']` only) before `ticket.php` ever reaches line 22 (`&& !is_admin_logged_in()`). Similarly, `backend/ticket-process.php` rejects an admin-only session on line 54 (`if (!is_logged_in())`) and always redirects back to `my-bookings.php` on line 95 instead of `admin/bookings.php`.  
- **Potential Impact:** Administrators using `/admin/` without an active customer login cannot open ticket passes or cancel confirmed bookings from `admin/bookings.php`.  
- **Recommended Solution:** Replace `require_once __DIR__ . '/includes/auth-check.php'` in `ticket.php` with `functions.php` plus `if (!is_logged_in() && !is_admin_logged_in()) redirect(...)`. Allow `is_logged_in() || is_admin_logged_in()` in `backend/ticket-process.php` and redirect admins back to `admin/bookings.php`.  
- **Verification Status:** **Reproduced Live** (`GET /ticket.php?ref=CNM-67DDA-35` with admin cookie jar returned `HTTP 302 -> /login.php`).

---

### FINDING SEC-03 — Hardcoded Fallback Secret Keys in Razorpay Config
- **Severity:** High  
- **Affected Files & Lines:** `config/razorpay.php` (lines 38–45)  
- **Explanation:** When `RAZORPAY_KEY_SECRET` and `RAZORPAY_WEBHOOK_SECRET` are unset in environment variables, `config/razorpay.php` defines non-empty hardcoded default strings directly inside PHP source code.  
- **Potential Impact:** If deployed without setting environment secrets, attackers reading public repositories or source leaks could forge valid Razorpay HMAC-SHA256 signatures and fake paid bookings (`backend/razorpay-verify.php`) or forge webhooks (`backend/razorpay-webhook.php`).  
- **Recommended Solution:** Default unset secrets to empty strings (`''`) in production (`!is_local`), reject verification when `RAZORPAY_KEY_SECRET === ''` or `RAZORPAY_WEBHOOK_SECRET === ''`, and load `.env` safely on localhost without committing real secrets.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-04 — SQL Dump, Migrations & Project Config Exposed Over Built-In Server
- **Severity:** High  
- **Affected Files & Lines:** `start-server.bat`, `database/cinema_booking.sql`, `database/migrations/*.sql`, `.env.example`, `Dockerfile`  
- **Explanation:** `.htaccess` files in root, `config/`, and `database/` block HTTP requests under Apache, **but PHP's built-in development server (`php -S 0.0.0.0:8000`) ignores `.htaccess` completely**. Moreover, `.agents/`, `includes/`, and `bin/` lack `.htaccess` rules.  
- **Potential Impact:** Running `start-server.bat` exposes full SQL schemas, admin usernames/emails in seeds (`002_seed_initial_catalog.sql`), `.env` (if present on local disk), and container configs to anyone on the LAN.  
- **Recommended Solution:** Add a lightweight front-controller router script for `start-server.bat` (`php -S 0.0.0.0:8000 router.php`) that blocks `.sql`, `.env`, `.log`, `.htaccess`, `database/`, `config/`, `.agents/`, `bin/`, and `includes/`. Keep `database/backups/` protected outside docroot or via router block.  
- **Verification Status:** **Reproduced Live** (`GET /database/cinema_booking.sql -> HTTP 200 (34,387 B)`).

---

### FINDING SEC-05 — Stored/DOM XSS Risks via Unescaped `json_encode` in `onclick` Attributes & `addslashes` in JS
- **Severity:** High  
- **Affected Files & Lines:**
  - `admin/movies.php` (line 162: `onclick='openEditModal(<?= json_encode($m) ?>)'`)
  - `admin/theatres.php` (line 118: `onclick='openEditModal(<?= json_encode($t) ?>)'`)
  - `payment.php` (line 757: `addslashes($checkout['movie_title'])`, line 459: `showAlert` via `innerHTML`)
  - `ticket.php` (lines 193–218: `addslashes(...)` inside `<script>`)
  - `includes/header.php` (line 8 vs `movie-details.php` line 37, `includes/header.php` line 24: `pageTitle` works only because line 8 escapes `$pageTitle`, EXCEPT HTML tags inside `extraCss` are unescaped; raw variable audit passed on `$pageTitle` in line 8)
  - `assets/js/main.js` (line 104: `showCinemaToast` uses `innerHTML`)  
- **Explanation:** Placing raw `json_encode($m)` inside single-quoted HTML attributes (`onclick='...'`) allows any single quote `'` or `</script>` in a movie description or theatre address to break out of the HTML attribute and execute JS. Using `addslashes()` inside `<script>` fails to escape `</script>` tags. Inserting error/message strings via `innerHTML` in `showAlert()` and `showCinemaToast()` lacks HTML escaping (`escapeHtml` was implemented properly only in `assets/js/movie-search.js`).  
- **Potential Impact:** Stored XSS in Admin Movies/Theatres modals and Customer Checkout/Ticket pages if malicious strings enter movie titles, descriptions, theatre names, or user names.  
- **Recommended Solution:** Replace inline `onclick='openEditModal(...)'` with `data-*` attributes escaped via `htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8')` (matching `my-bookings.php` line 208). Use `json_encode($str, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)` for JS string literals in `payment.php`/`ticket.php`, and switch `innerHTML` in `showAlert`/`showCinemaToast` to `textContent`.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-06 — Open Redirect Risk on Post-Login Redirect (`redirect_after_login`)
- **Severity:** Medium  
- **Affected Files & Lines:** `includes/auth-check.php` (line 9), `backend/booking-process.php` (line 13), `backend/auth-process.php` (lines 51–53, 112–114)  
- **Explanation:** `$_SESSION['redirect_after_login']` accepts `$_SERVER['HTTP_REFERER']` (attacker-controllable header in `booking-process.php` line 13) or `$_SERVER['REQUEST_URI']` and passes it straight into `redirect($redirectUrl)` after login/registration without checking same-origin host/path.  
- **Potential Impact:** A crafted request setting `Referer: https://evil.example` before triggering an unauthenticated POST to `backend/booking-process.php` could store an external phishing URL in session for redirect upon login.  
- **Recommended Solution:** Validate redirect targets to allow only local relative paths (`str_starts_with($url, '/') && !str_starts_with($url, '//')`) or matching `parse_url($url, PHP_URL_HOST) === $_SERVER['HTTP_HOST']`.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-07 — Missing Rate Limiting & Brute-Force Protection on Authentication & Payment Endpoints
- **Severity:** Medium  
- **Affected Files & Lines:** `backend/auth-process.php` (`login`, `change_password`), `admin/login.php`, `backend/razorpay-verify.php`, `backend/payment-process.php`  
- **Explanation:** Neither customer login, admin login, password change, nor Demo OTP (`123456`) throttles failed attempts per session or IP.  
- **Potential Impact:** Automated scripts can brute-force weak passwords or enumerate accounts.  
- **Recommended Solution:** Add a lightweight session/DB attempt counter + cooldown (e.g., 5 failed attempts -> 60s lockout) suitable for a BCA project.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-08 — Missing Session Idle Timeout & Cross-Session Separation Details
- **Severity:** Medium  
- **Affected Files & Lines:** `includes/functions.php` (lines 6–32), `logout.php`, `admin/logout.php`, `backend/auth-process.php` (lines 121–125)  
- **Explanation:** Session lifetime is set to `0` (browser session), with no server-side inactivity timeout check (`$_SESSION['last_activity']`). Additionally, `GET /backend/auth-process.php?action=logout`, `/logout.php`, and `/admin/logout.php` execute logout on un-tokened `GET` requests (minor Logout CSRF).  
- **Potential Impact:** Idle admin sessions left open on shared lab PCs remain authenticated until browser restart.  
- **Recommended Solution:** Enforce a 30-minute idle timeout in `functions.php` and optionally require `POST` + CSRF for logout actions.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-09 — Admin Role RBAC Unused (`role` Enum Is Stored But Never Checked)
- **Severity:** Medium  
- **Affected Files & Lines:** `admin/includes/auth-check.php`, `admin/movies.php`, `admin/theatres.php`, `admin/screens.php`, `admin/shows.php`, `admin/users.php`  
- **Explanation:** The `admins` schema and `bin/admin-cli.php` define roles (`superadmin`, `admin`, `manager`) and store `$_SESSION['admin_role']`, yet `admin/includes/auth-check.php` only verifies `!is_admin_logged_in()`. Any `manager` can ban customers, delete theatres/movies/shows (cascading all bookings!), or wipe screens.  
- **Potential Impact:** Privilege escalation if a lower-privileged `manager` account is created.  
- **Recommended Solution:** Add a simple `require_admin_role(array $roles)` helper or guard destructive actions (`delete`, `users.php`) to `admin`/`superadmin`.  
- **Verification Status:** **Identified via Code Inspection**.

---

### FINDING SEC-10 — Server-Side Validation Gaps on Booking Cancellation, Password Strength & Movie Fields
- **Severity:** Medium  
- **Affected Files & Lines:** `backend/ticket-process.php` (lines 67–85), `backend/auth-process.php` (line 77), `admin/movies.php` (lines 33–91), `admin/shows.php` (lines 33–53)  
- **Explanation:**
  - `backend/ticket-process.php` allows cancelling **pending/failed/expired/already-cancelled** or past-showtime bookings via crafted POST and unconditionally updates `payments.payment_status = 'refunded'`.
  - `admin/shows.php` does not verify `$screenId` belongs to `$theatreId` (which produced **2 mismatched rows** in `shows`: `show_id=29` & `show_id=31`), nor does it validate non-negative prices or duplicate/overlapping showtimes.
  - Customer password minimum is 6 chars (`auth-process.php`) while admin minimum is 8 chars (`admin/profile.php`, `bin/admin-cli.php`).
- **Potential Impact:** Corrupted booking/refund records, inconsistent show/screen mappings, weak user passwords.  
- **Recommended Solution:** Restrict `cancel_booking` to `booking_status = 'confirmed'` (with upcoming show check for customers), validate `screen.theatre_id === theatre_id` in `admin/shows.php`, and validate `trailer_url`/`poster_url` schemes (`http`/`https`/relative `assets/`) in `admin/movies.php`.  
- **Verification Status:** **Reproduced Partially** (`shows` theatre/screen mismatch `2` rows confirmed in MySQL; cancellation logic verified via inspection).

---

### FINDING SEC-11 — Localhost Connection Diagnostic Screen & PHP `X-Powered-By` Header Under Built-In Server
- **Severity:** Low  
- **Affected Files & Lines:** `config/database.php` (lines 53–68, 268–298), `start-server.bat`, `.htaccess`  
- **Explanation:** Under `php -S`, Apache `.htaccess` security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`) and `expose_php = Off` do not run—observed live headers returned `X-Powered-By: PHP/8.2.12` without clickjacking/MIME-sniffing headers. Additionally, `config/database.php` lines 60–63 classify reverse tunnels (`.ngrok`, `.trycloudflare.com`, `.localtunnel.me`) as `$isLocal`, exposing `DB_HOST`, `DB_NAME`, and raw `PDOException` messages on error if `$envHost` is empty.  
- **Potential Impact:** Technology fingerprinting and database detail leakage during public tunnel testing.  
- **Recommended Solution:** Emit baseline security headers (`header_remove('X-Powered-By')`, `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`) in `includes/functions.php` as fallback for non-Apache runtimes, and remove tunnel domains from `$isLocal`.  
- **Verification Status:** **Reproduced Live** (Observed `X-Powered-By: PHP/8.2.12` and missing security headers on `GET /index.php`).

---

## 4. Functional Testing Results

All results below reflect observed behavior on `http://127.0.0.1:8000` + MySQL `cinema_booking` + complete code inspection as of 2026-12-04.

### Customer Module
| Feature | Status | Evidence / Notes |
|:---|:---|:---|
| Registration (`register.php`) | **Working** | Password hashed via `PASSWORD_DEFAULT`, CSRF & email uniqueness verified; session regenerated. |
| Login (`login.php`) | **Working** | HTTP 200 E2E tested (`john@example.com`), `banned` status blocked; no rate limiting. |
| Logout (`logout.php` / `auth-process.php`) | **Working** | `logout_user()` clears user session keys and regenerates session ID. |
| Movie Browsing (`index.php`, `movies.php`) | **Working** | 14 Now Showing + 7 Coming Soon movies verified live; Hero slider, Trending & Genres render cleanly. |
| Movie Search (`backend/movie-search.php`) | **Working** | Local LIKE search tested HTTP 200; TMDB live extension unconfigured offline. |
| Genre & Language Filters (`movies.php`) | **Working** | Combined status + genre + language client filtering implemented in `booking.js`. |
| Movie Details (`movie-details.php`) | **Working** | Displays metadata, trailer modal, city selector, date pills, and multiplex showtimes. |
| Theatre Selection (`theatres.php`) | **Working** | Lists active theatres per selected city with up to 8 upcoming screenings. |
| Show Selection (`booking.php`) | **Working** | 4-step Movie -> City -> Date -> Showtime flow renders clean `seats.php?show_id=` links. |
| Seat Selection (`seats.php`, `seat-process.php`) | **Working** | 60-seat grid, tier prices, live `get_booked_seats` polling & JS total calc verified HTTP 200. |
| Booking Creation (`booking-process.php`) | **Partially Working** | **Bug (SEC-01):** `FOR UPDATE` locking + 10m hold work for fresh seats, but stale expired rows in `booking_seats` (`uq_show_seat_booked`) block re-booking previously expired/abandoned seats. Also guest checkout returns to `seats.php` losing clicked seats after login. |
| Payment (`payment.php`, `payment-process.php`, `razorpay-verify.php`) | **Working** | Both Razorpay HMAC verification (incl. tampered & `pay_test_` rejection HTTP 400) and `DEMO ONLY` UPI/Card/NetBanking validation tested HTTP 200/400. |
| Booking Confirmation (`confirmation.php`) | **Working** | Displays confirmed ref, `PAID (DEMO ONLY)` vs `PAID (VERIFIED)`, seats, and totals. |
| QR Ticket (`ticket.php`) | **Working (Customer) / Broken (Admin-only)** | Customer ticket QR + Print + Canvas PNG download (`?download=1`) work; external QR API requires internet (`api.qrserver.com`). **Bug:** Admin-only session gets redirected to `login.php`. |
| Booking History (`my-bookings.php`) | **Working** | Upcoming, History, Cancelled, and Account Settings tabs + details modal tested HTTP 200. |
| Booking Cancellation (`ticket-process.php`) | **Working** | Cancels booking, deletes `booking_seats`, marks payment `refunded`; lacks guard restricting cancel to `confirmed` future bookings. |

### Admin Module
| Feature | Status | Evidence / Notes |
|:---|:---|:---|
| Admin Login (`admin/login.php`) | **Working** | Verified HTTP 200 login against `admins` table with session regeneration. |
| Dashboard Statistics (`admin/index.php`) | **Working** | Live revenue, counts, Chart.js `revenueChart` & `statusBreakdownChart`, recent orders load HTTP 200. |
| Add/Edit/Delete Movies (`admin/movies.php`) | **Partially Working** | CRUD SQL works HTTP 200, **but** edit button `onclick='openEditModal(<?= json_encode($m) ?>)'` has an attribute-escaping XSS bug on quotes. |
| Manage Theatres (`admin/theatres.php`) | **Partially Working** | CRUD SQL works HTTP 200, **but** edit button has same unescaped `json_encode($t)` in `onclick` attribute. |
| Manage Screens (`admin/screens.php`) | **Working** | Creates screen + 60-seat matrix (`A`–`F`), verified HTTP 200 (not wrapped in SQL transaction). |
| Manage Shows (`admin/shows.php`) | **Partially Working** | Schedules shows & shows occupancy HTTP 200, **but** lacks validation checking `screen.theatre_id === theatre_id` (**2 mismatched rows in DB**) and occupancy badge counts non-confirmed seats against hardcoded `/ 60`. |
| Manage Bookings (`admin/bookings.php`) | **Partially Working** | Lists/filters bookings HTTP 200, **but** View Ticket fails for admin-only sessions (SEC-02) and Cancel redirects to `my-bookings.php` instead of `admin/bookings.php`. |
| Manage Users (`admin/users.php`) | **Working** | Lists users with aggregate spend and active/banned toggle HTTP 200. |
| Access Restrictions | **Partially Working** | Unauthenticated and customer sessions are blocked from `/admin/*.php` (`HTTP 302 -> admin/login.php`), **but** admin role levels (`superadmin`/`admin`/`manager`) are not enforced inside admin pages. |

### Integrations
| Integration | Status | Evidence / Notes |
|:---|:---|:---|
| TMDB API (`config/tmdb.php`) | **Not Testable in Current Environment** | `tmdb_is_configured()` returned `NO` (`TMDB_API_KEY` / `TMDB_READ_TOKEN` empty in env). Code inspection shows safe cURL proxy with SSL peer verification and graceful fallback to local catalog. |
| Razorpay (`config/razorpay.php`, `razorpay-verify.php`, `razorpay-webhook.php`) | **Partially Working (Local Env)** / **Working (Logic)** | Server HMAC-SHA256 verification, tamper rejection, and webhook signature verification verified (18/18 checks passed). Live `https://api.razorpay.com/v1/orders` call hit local Windows SSL CA error and fell back safely to unsigned `order_test_*` (needs real Test keys + CA cert / online host to exercise live modal). |
| Database Connection (`config/database.php`) | **Working** | Live MySQL `cinema_booking` (12 tables) connected via PDO `utf8mb4` cleanly. |
| QR Code Generation (`payment.php`, `ticket.php`) | **Partially Working** | Renders via external `https://api.qrserver.com/v1/create-qr-code/...` URL—works online, shows broken/fallback alt offline (`ticket.php` PNG export catches missing QR CORS smoothly). |
| Email Functionality | **Not Implemented** | No SMTP/PHPMailer or email confirmation helper exists anywhere in the project. |

---

## 5. Database Audit (`cinema_booking`, InnoDB, `utf8mb4_unicode_ci`)

### Schema Inventory (12 Live Tables)
1. `admins` (1 row) — `PK(id)`, `UNIQUE(username)`, `UNIQUE(email)`
2. `users` (4 rows) — `PK(id)`, `UNIQUE(email)`, **duplicate index** `idx_user_email(email)`
3. `cities` (4 rows) — `PK(id)`, `UNIQUE(name)`
4. `theatres` (6 rows) — `PK(id)`, `FK(city_id) -> cities.id ON DELETE CASCADE`
5. `screens` (6 rows) — `PK(id)`, `FK(theatre_id) -> theatres.id ON DELETE CASCADE`
6. `seats` (360 rows) — `PK(id)`, `UNIQUE uq_screen_seat(screen_id, seat_code)`, `FK(screen_id) -> screens.id ON DELETE CASCADE`
7. `movies` (21 rows) — `PK(id)`, `UNIQUE(slug)`, **duplicate index** `idx_movies_slug(slug)`, `idx_movies_status`, `idx_movies_tmdb`
8. `shows` (46 rows; 13 future active) — `PK(id)`, `FK(movie_id)`, `FK(theatre_id)`, `FK(screen_id)` all `ON DELETE CASCADE`
9. `bookings` (24 rows) — `PK(id)`, `UNIQUE(booking_reference)`, **duplicate index** `idx_bookings_ref(booking_reference)`, `idx_bookings_user`, `idx_bookings_show`, `idx_bookings_rzp_order`, `idx_bookings_expires`, `FK(user_id)`, `FK(show_id)`
10. `booking_seats` (23 rows) — `PK(id)`, `UNIQUE uq_show_seat_booked(show_id, seat_id)`, `FK(booking_id)`, `FK(show_id)`, `FK(seat_id)`
11. `payments` (22 rows) — `PK(id)`, `UNIQUE(transaction_ref)`, `idx_payments_booking(booking_id)`, `idx_payments_rzp_payment(razorpay_payment_id)`, `FK(booking_id)`
12. `migrations` (3 rows) — `PK(id)`, `UNIQUE(migration)`

### Verified Anomalies & Design Risks
- **Critical Concurrency Blocker:** `booking_seats.uq_show_seat_booked (show_id, seat_id)` paired with leaving expired/cancelled `booking_seats` rows in the table leaves **3 orphaned rows** blocking seats (`show_id=1` `B1, B2`; `show_id=37` `E7`).
- **Referential Anomaly in `shows`:** `shows` stores both `theatre_id` and `screen_id` (`2` rows have `shows.theatre_id != screens.theatre_id`: `show_id=29` & `show_id=31`).
- **Missing Uniqueness on `payments`:** `payments.booking_id` and `payments.razorpay_payment_id` are non-unique keys; while `FOR UPDATE` guards sequential verification, adding `UNIQUE` or `ON DUPLICATE KEY` / checking existing `payments` row prevents duplicate payment rows if webhook + sync verification ever race differently.
- **Redundant Indexes:** `idx_user_email`, `idx_movies_slug`, and `idx_bookings_ref` duplicate existing `UNIQUE` constraints on the exact same single column, adding minor write overhead.
- **Destructive `ON DELETE CASCADE` Chain:** Deleting a movie, theatre, or screen (`admin/movies.php`, `admin/theatres.php`, `admin/screens.php`) cascades silently and permanently erases historical `shows`, `bookings`, `booking_seats`, and `payments` financial audit records!

---

## 6. Payment Security Review

| Control | Status | Details & Evidence |
|:---|:---|:---|
| Key Storage & Exposure | **Fail (Fallback) / Pass (Frontend)** | `RAZORPAY_KEY_SECRET` and `RAZORPAY_WEBHOOK_SECRET` never reach HTML/JS (`payment.php` only emits `RAZORPAY_KEY_ID`). However, `config/razorpay.php` lines 39 & 44 contain hardcoded fallback defaults if env vars are unset. |
| Server-Side Order Creation | **Pass** | `backend/booking-process.php` calls `razorpay_create_order()` on the server using server-calculated `$grandTotal * 100`. *Perf note:* cURL runs inside active MySQL `FOR UPDATE` transaction. |
| Signature Verification | **Pass** | `razorpay_verify_payment_signature()` now strictly requires HMAC-SHA256 `hash_equals()` match (no `pay_test_` shortcut). |
| Server-Side Amount Authority | **Pass** | `backend/booking-process.php` recalculates seat tier prices, ₹35 fee, and 18% GST from DB `shows` + `seats`, ignoring client-submitted prices in JSON. |
| Ownership & Expiry Checks | **Pass** | `razorpay-verify.php` verifies `booking.user_id === $_SESSION['user_id']`, `booking.razorpay_order_id === $orderId`, rejects `cancelled`/`expired` bookings (`HTTP 409`/`410`), and enforces `expires_at` hold window. |
| Webhook Security & Idempotency | **Partial** | `backend/razorpay-webhook.php` verifies `X-Razorpay-Signature` via `hash_equals()` and skips already-`confirmed` bookings (`status => already_processed`), **but** does not check if the booking is `cancelled`/`expired` before confirming a late webhook, nor validate payment amount match (`$amountInRupees == $booking['grand_total']`). |
| Demo Separation | **Pass** | Simulated UPI/Card/NetBanking tabs submit to `backend/payment-process.php`, prefix refs `DEMO-*`, set `razorpay_payment_id = NULL`, and display `DEMO ONLY` badges across UI, confirmation, ticket, and history. |

---

## 7. Systematic File Organization Recommendations

Keep the Core PHP structure simple for a BCA student while resolving clutter, unused files, and overly monolithic pages. **Note:** Do not move any PHP entrypoints (`login.php`, `payment.php`, `backend/*.php`, `admin/*.php`) without updating every `base_url()`, `form action`, `fetch()`, and `require_once` path listed in the dependency map.

### Current Reference Dependencies Before Restructuring
- **`includes/*.php`** is required via relative `__DIR__` across all 13 root pages, all 10 `backend/*.php` scripts, and 4 `admin/includes/*.php` files. Note `base_url()` in `includes/functions.php` (lines 48–54) explicitly strips only `/admin/includes`, `/admin`, `/backend`, `/auth`, `/includes` — adding nested folders under `backend/` (e.g. `backend/payment/`) **would break `base_url()`** unless `$subdirs` in `functions.php` is updated first!
- **`backend/*.php` URLs referenced by forms & JS:**
  - `backend/auth-process.php` <- `login.php`, `register.php`, `my-bookings.php`, `includes/navbar.php`
  - `backend/booking-process.php` <- `seats.php`
  - `backend/payment-process.php` <- `payment.php` JS `fetch()`
  - `backend/razorpay-verify.php` <- `payment.php` JS `fetch()`
  - `backend/seat-process.php` <- `assets/js/seats.js` (`fetch('backend/seat-process.php...')` — relative path!)
  - `backend/movie-search.php` <- `assets/js/movie-search.js`
  - `backend/ticket-process.php` <- `my-bookings.php`, `admin/bookings.php`
- **`assets/` references:** Every movie row in MySQL `movies.poster_url` and `movies.backdrop_url` stores exact relative strings (`assets/images/...`); relocating active files in `assets/images/` requires updating DB rows simultaneously.

### Practical Cleanup Plan (Minimal Breakage for BCA Project)
1. **Clean Unused & Broken Assets (Safe, Zero Code Impact once verified):**
   - Archive/remove the 2 corrupt 1,957 B HTML-in-JPG files (`assets/images/deadpool3_bg.jpg`, `assets/images/dune2_bg.jpg`) and the 28 unused files across `assets/posters/` and `assets/images/` (after verifying none will be added to future seeds).
2. **Extract Inline JS from Huge Views into `assets/js/`:**
   - Move ~350 lines of inline JS from `payment.php` (`48.7 KB`) -> `assets/js/payment.js`.
   - Move inline JS from `my-bookings.php` (`26.7 KB`) -> `assets/js/my-bookings.js`.
   - Clean dead card-preview code from `assets/js/validation.js` (or merge cleanly).
3. **Remove Redundant/Non-App Folders (With Approval):**
   - Delete or remove `auth/` only if unused externally (root `login.php`, `register.php`, `logout.php` already serve directly; keep `auth/` only if grading rubric expects it).
   - Move `.agents/` / `skills-lock.json` outside web root or block `.agents/` in `.htaccess` and dev router.
   - Add `router.php` (for `start-server.bat`) to block `.sql`, `.env`, `database/`, `config/`, `bin/`, `includes/`, and `.agents/`.
4. **Separate Library Helpers vs HTTP Endpoints Inside `backend/` (Optional Cleanliness):**
   - Currently `backend/movie-process.php`, `backend/movie-details.php`, and `backend/ticket-process.php` mix reusable query functions with POST handlers or direct HTTP exit blocks; extracting query functions cleanly or documenting clearly aids viva walkthroughs.
   - Add `docs/` (now created cleanly with this audit report & checklist).

---

## 8. Performance, Code Quality & Responsiveness Review

### Code Quality Findings
1. **Monolithic Files:** `payment.php` (`48.7 KB`, 795 lines) mixes session validation, QR URL construction, 4 payment UI panels, modal HTML, and 350+ lines of vanilla JS. `index.php` (`31.1 KB`) and `my-bookings.php` (`26.7 KB`) also contain inline scripts.
2. **Duplicate Payment State Logic:** Checking `$isDemoMode` (`str_starts_with($transaction_ref, 'DEMO-')`) is repeated across `confirmation.php`, `ticket.php`, and `my-bookings.php`; should be one reusable helper `is_demo_payment(array $row): bool` in `includes/functions.php`.
3. **Dead JS & Unused CSS/Functions:**
   - `assets/js/validation.js` (lines 26–63) binds to `#demoCardNumber`, `#demoCardHolder`, `#demoCardExpiry` IDs that no longer exist in `payment.php`.
   - `includes/functions.php` line 279 defines `generate_transaction_reference()` (`TXN-DEMO-...`), which is never called anywhere.
   - `admin/{movies,theatres,screens,shows}.php` use legacy `.btn-cinematic-gradient` on modal submit buttons while the rest of the admin theme uses `.btn-admin-gold`.
4. **UI/Nav Usability Glitch (`includes/navbar.php` line 35):** Changing city from the navbar dropdown links to `?city=X`, dropping any active `id`, `movie_id`, `show_id`, or `q` URL parameters on inner pages.

### Performance & Asset Optimization
1. **N+1 Correlated Queries:**
   - `theatres.php` lines 60–71 execute a separate prepared query per active theatre inside `foreach ($theatres as $theatre)`.
   - `admin/movies.php`, `admin/bookings.php`, `admin/shows.php`, `index.php` use correlated subqueries in `SELECT` lists (`LIMIT 8`/`6` keeps latency low right now for BCA scale, though `LEFT JOIN` + `GROUP BY` scales better).
2. **Blocking External HTTP inside Transaction (`backend/booking-process.php`):** `razorpay_create_order()` (10s cURL timeout) executes *after* `beginTransaction()` and `FOR UPDATE`, holding MySQL row locks unnecessarily during external network latency.
3. **Uncompressed / Oversized & Broken Images:** `cinema-logo.png` is `334 KB` (can be optimized to `<60 KB` PNG/WebP); `oppenheimer_bg.jpg` is `296.6 KB`; 2 corrupt HTML files exist as `.jpg` (`deadpool3_bg.jpg`, `dune2_bg.jpg`).
4. **Offline/CDN Fragility:** Pages load Bootstrap 5.3.3, Bootstrap Icons, Google Fonts, Chart.js (`admin/`), Razorpay Checkout SDK (`payment.php`), and `api.qrserver.com` (`payment.php`, `ticket.php`) from external CDNs without local offline fallbacks for air-gapped college lab Wi-Fi.
5. **Responsiveness:** `assets/css/responsive.css` handles `<992px`, `<768px`, and `<576px` (`360px`–`390px` phones) with horizontal matrix scrolling (`.seat-layout-matrix { overflow-x: auto }`) and collapsing navbar/sidebars; minor improvement needed for long filter badge rows on `<380px` phones cleanly wrapping without overflow.

---

## 9. Prioritized Fix Plan (Phase 9)

### 1. Critical Security & Concurrency Fixes (Do First)
- **[Confirmed]** Clean up existing 3 orphaned `booking_seats` rows AND update `backend/booking-process.php` + `backend/seat-process.php` (plus `backend/razorpay-verify.php`) so transitioning bookings to `expired`, `cancelled`, or `payment_failed` deletes child `booking_seats` rows cleanly (or drop unique key on inactive states by deleting `booking_seats`).
- **[Confirmed]** Remove hardcoded fallback secret defaults in `config/razorpay.php` (fail closed if unset in production).
- **[Confirmed]** Add `router.php` for `start-server.bat` (and block `.agents/`) so PHP built-in server denies HTTP access to `*.sql`, `.env*`, `config/`, `database/`, `bin/`, `includes/`, and `.agents/`.

### 2. High-Priority Functional & Security Fixes
- **[Confirmed]** Fix `ticket.php` auth guard (`is_logged_in() || is_admin_logged_in()`) and `backend/ticket-process.php` admin support + return redirect to `admin/bookings.php`.
- **[Confirmed]** Fix attribute XSS in `admin/movies.php` (`line 162`) and `admin/theatres.php` (`line 118`) using `data-*` + `htmlspecialchars(json_encode(...), ENT_QUOTES, 'UTF-8')`, plus `JSON_HEX_*` in `payment.php` / `ticket.php` inline scripts and text escaping in `showAlert()` / `showCinemaToast()`.
- **[Confirmed]** Validate `$screenId` belongs to `$theatreId` in `admin/shows.php`, check showtime conflicts, and clean the 2 inconsistent existing show records (`show_id=29, 31`).
- **[Confirmed]** Validate `$_SESSION['redirect_after_login']` is same-origin/relative path only (fixing open redirect).

### 3. Payment & Booking Integrity
- **[Confirmed]** Move `razorpay_create_order()` call outside the `FOR UPDATE` MySQL transaction lock or release gracefully before network call? Wait: compute seat totals and order *only* cleanly minimizing lock hold, or generate Razorpay order after locking/inserting commit or check rollback safely; in `backend/razorpay-webhook.php`, check `booking_status` is `pending` (not `cancelled`/`expired`), validate `$amountInRupees == $booking['grand_total']`, and reject duplicate payment rows safely.
- **[Confirmed]** Restrict customer/admin `cancel_booking` in `backend/ticket-process.php` so only `confirmed` bookings can be refunded/cancelled.

### 4. Database Improvements
- **[Confirmed]** Reconcile `shows` (`id=29`, `id=31`) screen/theatre mismatch and clear 3 stuck `booking_seats` rows.
- **[Recommendation]** Add migration `004` removing redundant indexes (`idx_user_email`, `idx_movies_slug`, `idx_bookings_ref`), adding uniqueness on `payments.razorpay_payment_id` (allowing NULL) or `payments(booking_id, payment_status)`, and reconsidering `ON DELETE CASCADE` on `movies`/`theatres` vs soft-delete (`is_active = 0`).

### 5. File Organization & Asset Hygiene
- **[Confirmed]** Delete 2 corrupt `1,957 B` `.jpg` files (`deadpool3_bg.jpg`, `dune2_bg.jpg`) and prune unused duplicate assets in `assets/images/` & `assets/posters/` after user sign-off.
- **[Recommendation]** Extract inline JS from `payment.php` -> `assets/js/payment.js` and `my-bookings.php` -> `assets/js/my-bookings.js`, remove dead card code in `validation.js`, and move/block `.agents/`.

### 6. Code Quality, Security Hardening & Performance
- **[Confirmed]** Emit fallback HTTP security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`) and hide `X-Powered-By` in `includes/functions.php`.
- **[Confirmed]** Add 30-min session idle timeout + simple login rate limiting + `require_admin_role()` RBAC checks (`admin/`).
- **[Confirmed]** Unify modal buttons `.btn-cinematic-gradient` -> `.btn-admin-gold` in admin CRUD views and fix navbar city dropdown query preservation (`?city=...`).
- **[Untested / Needs Keys]** Re-test live Razorpay Checkout Orders API + TMDB API enrichment once valid keys & SSL CA bundle / online host are configured.
