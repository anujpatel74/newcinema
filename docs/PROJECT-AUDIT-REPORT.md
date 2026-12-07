# CINEMA BOOKING — Project Audit & Verification Report

**Date:** 2026-12-07  
**Repository:** `d:\movie-ticket`  
**Stack:** Core PHP 8.2 (`8.2.12`), MySQL 8 (`8.0.46`), Bootstrap 5.3.3, Vanilla ES6 JS, Apache / Docker (Railway)  

---

## 1. Executive Summary

| Area | Status | Summary |
| :--- | :--- | :--- |
| Shell Scripts (`verify.sh`, `run-checks.sh`, `docker-entrypoint.sh`) | **PASS** | LF line endings, syntax/portability fixes, `+x` permissions; `bash -n` exited `0` on all 3 scripts. |
| PHP Syntax Lint (`php -l`) | **PASS** | 61/61 `.php` files passed with 0 errors. |
| JavaScript Syntax Check (`node --check`) | **PASS** | 10/10 `.js` files passed with 0 errors. |
| MySQL 8 Migrations (`001`–`011`) & Idempotency | **PASS** | Executed all 11 migrations in order on isolated MySQL `8.0.46` (`127.0.0.1:3307`), verified 16 tables, FKs, indexes, idempotency, Railway env vars, recovery, and rolling showtimes. |
| Automated Application Test Suite (`tests/run-tests.php`) | **PASS** | 48/48 end-to-end HTTP + MySQL assertions passed (Public pages, USER, ADMIN `anujdeva`, BOOKING, PDF ticket download, Customer Details, and DEMO PAYMENT). |
| Concurrent Seat Booking Test (`tests/concurrent-booking-test.php`) | **PASS** | 10/10 assertions passed: 2 parallel OS processes raced on the same `(show_id, seat_id)`; 1 succeeded, 1 got `409` conflict; expired hold retry succeeded. |
| Demo Payment Configuration Matrix | **PASS** | All 7 environment combinations verified (`production` + `ALLOW_DEMO_PAYMENT` true/false/missing + `rzp_live_*` + `rzp_test_*`). |
| Docker Image Build & Container Runtime | **NOT TESTED** | Docker Engine / Podman / WSL is not installed on this Windows host. Fixed `Dockerfile` `Zend OPcache` check; static audit & `docker-entrypoint.sh` `bash -n` passed. |
| Live Railway Deployment & Browser E2E | **NEEDS MANUAL VERIFICATION** | Requires live Railway container deploy, MySQL wiring, and mobile/desktop browser walkthrough. |

---

## 2. Problems Fixed & Enhancements Applied

### 2.1 Rolling Showtime Availability Fix (Why Showtimes Stopped Appearing After 48h)
- **Root Cause:** [002_seed_initial_catalog.sql](file:///d:/movie-ticket/database/migrations/002_seed_initial_catalog.sql) only seeded shows for `CURDATE()` and `CURDATE() + 1` at initial migration time. Once 48+ hours elapsed (e.g. on Railway), all seeded shows aged into the past, causing `"No Shows Available"` across movies and theatres.
- **Fix:**
  - Added [011_extend_upcoming_shows.sql](file:///d:/movie-ticket/database/migrations/011_extend_upcoming_shows.sql) seeding a 5-day showtime slate across Mumbai, Delhi NCR, Bengaluru, and Hyderabad (including Screen 7 for Theatre 6).
  - Added `ensure_upcoming_shows_available()` in [backend/movie-process.php](file:///d:/movie-ticket/backend/movie-process.php) (invoked on showtime lookup and [theatres.php](file:///d:/movie-ticket/theatres.php)) with advisory locking (`GET_LOCK`) so future shows roll forward automatically only when active upcoming shows reach `0`.

### 2.2 Complete Demo Booking Workflow, Customer Details & PDF Tickets
- **Customer Details & Instant Demo Confirmation:**
  - Added Step 4 Customer Details verification (`Full Name`, `Email`, `Mobile Number` prefilled from `users` and validated client/server-side) and prominent **Confirm Demo Booking** (`payment_method=demo_instant`, `DEMO-PASS-*` txn ref) in [payment.php](file:///d:/movie-ticket/payment.php), [assets/js/payment.js](file:///d:/movie-ticket/assets/js/payment.js), and [backend/payment-process.php](file:///d:/movie-ticket/backend/payment-process.php), while preserving Demo UPI, Card + OTP (`123456`), NetBanking, and Razorpay HMAC verification.
- **Zero-Dependency Server-Side PDF Ticket Download:**
  - Added [includes/pdf-generator.php](file:///d:/movie-ticket/includes/pdf-generator.php) and [backend/ticket-pdf.php](file:///d:/movie-ticket/backend/ticket-pdf.php) generating A4 `%PDF-1.4` boarding passes (`CINEMA-TICKET-<REF>.pdf`) with strict login & ownership/IDOR checks.
  - Wired **Download PDF** alongside **Download PNG** and **Print Ticket** in [ticket.php](file:///d:/movie-ticket/ticket.php), [confirmation.php](file:///d:/movie-ticket/confirmation.php), and [my-bookings.php](file:///d:/movie-ticket/my-bookings.php).

### 2.3 Mobile & Admin Responsiveness (`320px`, `375px`, `425px`, Tablet, Desktop)
- Updated [assets/css/responsive.css](file:///d:/movie-ticket/assets/css/responsive.css) with `@media (max-width: 425px)` and `@media (max-width: 359.98px)` rules (navbar fit, payment tab grid, UPI form stacking, date pill horizontal scroll, seat sizing down to `20px`, zero horizontal page overflow).
- Updated [assets/css/admin.css](file:///d:/movie-ticket/assets/css/admin.css) with `@media (max-width: 575.98px)` and `@media (max-width: 375px)` rules for admin topbar, stat cards, and horizontally scrollable tables.

### 2.4 Railway Dockerfile, Admin Credentials & Shell Scripts
- Updated [Dockerfile](file:///d:/movie-ticket/Dockerfile#L30) OPcache verification from `'opcache'` to `'Zend OPcache'` while keeping `opcache` in `docker-php-ext-install`.
- Added [010_seed_default_admin.sql](file:///d:/movie-ticket/database/migrations/010_seed_default_admin.sql) and updated [database/cinema_booking.sql](file:///d:/movie-ticket/database/cinema_booking.sql) so superadmin `anujdeva` (`10juneanuj` bcrypt-hashed) is available automatically on Railway/Docker migrations and local SQL imports.
- Fixed CRLF line endings, glob tests, `grep -c` under `set -e`, `echo -e`, and Python `find` quoting in [verify.sh](file:///d:/movie-ticket/.agents/skills/gravitas/scripts/verify.sh) and [run-checks.sh](file:///d:/movie-ticket/.agents/skills/gravitas/scripts/run-checks.sh).
- Added `*.zip` exclusion in [.dockerignore](file:///d:/movie-ticket/.dockerignore).

---

## 3. Latest Test Execution Results (Isolated MySQL `8.0.46`)

- **PHP Syntax Lint (`php -l`):** `61/61` files passed (`0` failures).
- **JS Syntax Check (`node --check`):** `10/10` files passed (`0` failures).
- **Shell Script Syntax (`bash -n`):** `3/3` scripts passed (`verify.sh`, `run-checks.sh`, `docker-entrypoint.sh`).
- **Migrations (`php database/migrate.php`):** `11/11` migrations (`001`–`011`) applied cleanly; 2nd run idempotent (`exit 0`); `status` reports all `Applied`, `Missing baseline tables: None (All 11 present)`.
- **Rolling Showtimes Recovery Test:** Moved all `shows` 10 days into past -> `get_movie_show_dates(1)` automatically generated `4` upcoming dates starting current date (`ROLLED_DATES=4`).
- **Automated Application Suite (`php tests/run-tests.php`):** **48/48 passed** (`SUITE_EXIT=0`), covering homepage/public pages, USER auth/IDOR/PDF-IDOR, ADMIN RBAC + `anujdeva` login + CRUD, BOOKING seat lock/expiry/cancel/PDF/HTML pass, Customer Details validation, Instant Demo Confirm (`DEMO-PASS-*`), UPI/Card/NetBanking Demo, and Razorpay `DEMO*`/HMAC rejection.
- **Concurrent Booking Test (`php tests/concurrent-booking-test.php`):** **10/10 passed** (`CONC_EXIT=0`).
- **Docker Build & Runtime:** **NOT TESTED** (Docker Engine not installed on Windows host).
- **Railway Production Deploy & Live Browser Walkthrough:** **NEEDS MANUAL VERIFICATION**.
