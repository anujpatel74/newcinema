# CINEMA BOOKING — Project Audit & Verification Report

**Date:** 2026-12-05  
**Repository:** `d:\movie-ticket`  
**Stack:** Core PHP 8.2 (`8.2.12`), MySQL 8 (`8.0.46`), Bootstrap 5.3.3, Vanilla ES6 JS, Apache / Docker (Railway)  

---

## 1. Executive Summary

| Area | Status | Summary |
| :--- | :--- | :--- |
| Shell Scripts (`verify.sh`, `run-checks.sh`, `docker-entrypoint.sh`) | **PASS** | Fixed CRLF line endings, literal glob tests, `grep -c` under `set -e`, `echo -e`, and unquoted `find`/Python args; `bash -n` and execution verified. |
| PHP Syntax Lint (`php -l`) | **PASS** | 59/59 `.php` files passed with 0 errors. |
| JavaScript Syntax Check (`node --check`) | **PASS** | 10/10 `.js` files passed with 0 errors. |
| MySQL 8 Migrations (`001`–`009`) & Idempotency | **PASS** | Executed all 9 migrations on isolated MySQL `8.0.46` (`127.0.0.1:3307`), verified 16 tables, FKs, indexes, idempotency, Railway env vars, recovery, and failure handling. |
| Automated Application Test Suite (`tests/run-tests.php`) | **PASS** | 37/37 end-to-end HTTP + MySQL assertions passed (USER, ADMIN, BOOKING, DEMO PAYMENT). |
| Concurrent Seat Booking Test (`tests/concurrent-booking-test.php`) | **PASS** | 10/10 assertions passed: 2 parallel OS processes raced on the same `(show_id, seat_id)`; 1 succeeded, 1 got `409` conflict; expired hold retry succeeded. |
| Demo Payment Configuration Matrix | **PASS** | All 7 environment combinations verified (`production` + `ALLOW_DEMO_PAYMENT` true/false/missing + `rzp_live_*` + `rzp_test_*`). |
| Docker Image Build & Container Runtime | **NOT TESTED** | Docker Engine / Podman / WSL is not installed on this Windows host. Static audit + `docker-entrypoint.sh` `bash -n` + `check-config.php` CLI checks passed. |
| Live Railway Deployment & Browser E2E | **NEEDS MANUAL VERIFICATION** | Requires live Railway container deploy, MySQL plugin wiring, and real browser checkout walkthrough. |

---

## 2. Problems Fixed & Files Changed

### 2.1 Shell Scripts Fixed (`.agents/skills/gravitas/scripts/`)
- [verify.sh](file:///d:/movie-ticket/.agents/skills/gravitas/scripts/verify.sh)
  - Converted 308 CRLF (`\r\n`) lines to LF (`\n`) and set `+x` mode in Git index (`100755`).
  - Replaced literal quoted globs `[ -f "*.csproj" ]`, `[ -f "*.sln" ]`, `[ -f ".eslintrc*" ]`, `[ -f "eslint.config*" ]` with `compgen -G` checks.
  - Guarded `grep` / `grep -c` pipelines under `set -e` (`|| true`) so 0-match counts do not abort execution.
  - Added `-e` to `echo -e "Results: ..."` for proper ANSI color output.
- [run-checks.sh](file:///d:/movie-ticket/.agents/skills/gravitas/scripts/run-checks.sh)
  - Converted 181 CRLF (`\r\n`) lines to LF (`\n`) and set `+x` mode in Git index (`100755`).
  - Replaced unquoted `$(find ...)` command substitution in Python syntax check with safe `while IFS= read -r` array population (`py_files`), avoiding word-splitting and empty-arg failures under `set -euo pipefail`.
  - Quoted `"$PYTHON_CMD"` across checks.
- [docker-entrypoint.sh](file:///d:/movie-ticket/docker-entrypoint.sh)
  - Set `+x` mode in Git index (`100755`), confirmed LF line endings (`0` CRLF), and verified `bash -n` exit code `0`.

### 2.2 Docker Build Context Hygiene
- [.dockerignore](file:///d:/movie-ticket/.dockerignore)
  - Added `*.zip` exclusion alongside existing exclusions (`.git/`, `.env`, `.env.*`, `database/cinema_booking.sql`, `database/backups/`, `tests/`, `.agents/`, `docs/`) while keeping `database/migrations/` included.

### 2.3 Automated & Concurrent Test Suite Added
- [tests/run-tests.php](file:///d:/movie-ticket/tests/run-tests.php) — Real HTTP + MySQL 8 end-to-end test suite launching an isolated `php -S 127.0.0.1:<port> router.php` server against a temporary test database.
- [tests/concurrent-booking-test.php](file:///d:/movie-ticket/tests/concurrent-booking-test.php) — Multi-process concurrency race and expired-hold retry test.
- [tests/concurrent-worker.php](file:///d:/movie-ticket/tests/concurrent-worker.php) — Barrier-synchronized worker process executing transactional `SELECT ... FOR UPDATE` seat locking.

### 2.4 Git Working Tree Review (Preserved, Not Auto-Committed)
- **9 Deleted Files Reviewed:** `assets/images/Harry Potter And The Gobet Of Fire.jpg`, `assets/images/Jumanji Next Level (1).jpg`, `assets/images/deadpool3_bg.jpg`, `assets/images/dune2_bg.jpg`, `assets/images/qr-live.png`, `assets/images/qr-wifi.png`, `assets/images/qr_mobile_8000.svg`, `assets/images/qr_mobile_xampp.svg`, `assets/posters/avatar3.jpg`. Verified that all 42 active poster/backdrop paths referenced by `002_seed_initial_catalog.sql` and `004_catalog_constraints_and_trailers.sql` exist on disk and none of the 9 deleted files are referenced anywhere in the codebase.
- **Database Backup Preserved Locally, Excluded from Deployment Artifacts:** `database/backups/backup_cinema_booking_20261204_215714.sql` remains ignored by `.gitignore`, `.dockerignore`, and excluded from the clean distribution ZIP.

---

## 3. Tests Executed & Actual Results

### 3.1 Syntax & Shell Checks — **PASS**
- **PHP Lint (`php -l`):** `59` `.php` files checked, `0` failures.
- **JS Syntax (`node --check`):** `10` `.js` files checked, `0` failures.
- **Bash Syntax (`bash -n`):**
  - `.agents/skills/gravitas/scripts/verify.sh` -> exit `0` (`0` CRLF lines)
  - `.agents/skills/gravitas/scripts/run-checks.sh` -> exit `0` (`0` CRLF lines)
  - `docker-entrypoint.sh` -> exit `0` (`0` CRLF lines)
- **Gravitas Execution:**
  - `./.agents/skills/gravitas/scripts/run-checks.sh .` -> exit `0` (`=== All checks passed ===`)
  - `./.agents/skills/gravitas/scripts/verify.sh` -> exit `1` (`VERDICT: UNKNOWN — language not identified`, expected for PHP repo)

### 3.2 MySQL 8 Complete Testing (Isolated `mysqld 8.0.46` on `127.0.0.1:3307`) — **PASS**
- **Fresh Migration Run (`php database/migrate.php`):** Executed all 9 migrations (`001` through `009`) in order on `cinema_test_mig` using non-root user `railway_test` with special-character password.
- **Schema Verification:** Verified all 16 tables (`admins`, `booking_seats`, `bookings`, `cities`, `migrations`, `movies`, `payment_reconciliation_log`, `payment_refund_history`, `payment_refunds`, `payments`, `razorpay_webhook_events`, `screens`, `seats`, `shows`, `theatres`, `users`), foreign keys (`RESTRICT` on `bookings`, `payments`, `payment_refunds`, `payment_refund_history`, `shows`; `CASCADE` on `booking_seats`, `screens`, `seats`, `theatres`), and unique/composite indexes (`uq_show_seat_booked`, `uq_payments_rzp_payment_id`, etc.).
- **Idempotency (`php database/migrate.php` 2nd run):** Exited `0` (`[MIGRATE] Database is already up to date and verified (11/11 core tables intact).`).
- **Status (`php database/migrate.php status`):** Exited `0` (all 9 `Applied`, `Missing baseline tables: None (All 11 present)`).
- **Railway Env Vars Verified:** Tested `MYSQLHOST`/`MYSQL_*`, `MYSQL_URL` (with URL-encoded special chars), `DATABASE_URL`, `DB_*`, and fail-closed exit `1` on missing production DB config via `database/check-config.php`.
- **Recovery & Failure Handling:**
  - False-applied `001` in empty DB `cinema_test_mig_fail`: `migrate.php status` flagged `FALSE-APPLIED` (exit `1`), then `migrate.php` recovered and applied all 9 migrations (exit `0`).
  - Duplicate `razorpay_payment_id` before `005` in `cinema_test_mig_dup`: `005` aborted with exit `1` and printed `[RECONCILIATION REPORT]` preserving duplicate rows untouched.

### 3.3 Automated End-to-End Application Test Suite (`tests/run-tests.php`) — **PASS (37/37)**
Executed against isolated `cinema_test_suite` on MySQL `8.0.46` (`127.0.0.1:3307`):
- **USER:** CSRF token on `register.php`, registration with `password_hash()`, authenticated `my-bookings.php`, CSRF-protected `logout.php` session invalidation, wrong-password rejection, valid login, anonymous access redirect, IDOR prevention (`User B` blocked from `User A` ticket).
- **ADMIN:** Unauthenticated `/admin/index.php` redirect, customer session blocked from `/admin/index.php`, invalid password rejection, valid `superadmin` login, RBAC (`manager` blocked from `admin/users.php`), Movie creation, Theatre creation, Show creation.
- **BOOKING:** `seats.php` load, `backend/seat-process.php?action=get_booked_seats` JSON, seat lock (`CNM-*`), duplicate hold prevention by second user, expired hold rejection (`HTTP 410`) and seat release, ticket rendering with QR SVG data URI, cancellation setting `booking_status='cancelled'` and releasing `booking_seats`.
- **DEMO PAYMENT:** Invalid OTP (`999999`) rejected (`HTTP 400`), invalid UPI VPA rejected (`HTTP 400`), fake Razorpay verification with `DEMO-UPI-*` rejected (`HTTP 400`), forged HMAC signature rejected (`HTTP 400`), UPI success (`DEMO-UPI-*`), Card success (`DEMO-VISA-*` with OTP `123456`), NetBanking success (`DEMO-NB-*`), `razorpay_payment_id IS NULL` verification, duplicate payment idempotency (zero duplicate payment rows).

### 3.4 Concurrent Seat Booking Test (`tests/concurrent-booking-test.php`) — **PASS (10/10)**
- Spawned two simultaneous PHP worker processes (`Worker A`, `Worker B`) synchronized via microsecond barrier on the exact same `(show_id, seat_id)`:
  - Exactly 1 worker succeeded (`code: 200`); the other received `code: 409` (`Concurrent seat conflict: seat already reserved by another transaction.`).
  - Verified `booking_seats` contained exactly `1` row (zero duplicate bookings).
- Expired hold retry: Expired winning hold (`expires_at = NOW() - 2m`), retried as losing user -> succeeded (`code: 200`), and prior booking transitioned to `booking_status = 'expired'`.

### 3.5 Demo Payment Configuration Matrix — **PASS (7/7)**
Verified directly against [config/razorpay.php](file:///d:/movie-ticket/config/razorpay.php):
1. `APP_ENV=production`, `ALLOW_DEMO_PAYMENT=true`, no keys -> `demo_enabled=true`
2. `APP_ENV=production`, `ALLOW_DEMO_PAYMENT=false`, no keys -> `demo_enabled=false`
3. `APP_ENV=production`, missing `ALLOW_DEMO_PAYMENT` -> `demo_enabled=false`
4. `APP_ENV=production`, `rzp_live_*` + `ALLOW_DEMO_PAYMENT=true` -> `rzp_live=true`, `demo_enabled=false`
5. `APP_ENV=production`, `rzp_test_*` + `ALLOW_DEMO_PAYMENT=true` -> `rzp_test=true`, `demo_enabled=true`
6. `APP_ENV=production`, `rzp_test_*` + `ALLOW_DEMO_PAYMENT=false` -> `rzp_test=true`, `demo_enabled=false`
7. `APP_ENV=production`, `rzp_test_*` + missing `ALLOW_DEMO_PAYMENT` -> `rzp_test=true`, `demo_enabled=false`

### 3.6 Docker Build & Runtime — **NOT TESTED**
- **Reason:** Neither Docker Engine, Podman, nor WSL is installed on this Windows host.
- **Static & Entrypoint Verification Completed:** Audited `Dockerfile` (`php:8.2-apache`, required extensions `pdo`, `pdo_mysql`, `mysqli`, `curl`, `mbstring`, `opcache`, `mpm_prefork` single-MPM fix, `apache2ctl configtest`, `EXPOSE 80`), `docker-entrypoint.sh` (`bash -n` exit `0`, dynamic `PORT`, `check-config.php`, 15-attempt migration loop), and `database/check-config.php` missing-var failure (`exit 1`). Actual container build and Apache runtime **MUST** be executed on a Docker-enabled host or Railway.

---

## 4. Exact Test Commands

```powershell
# 1. PHP & JS Syntax Checks
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
Get-ChildItem -Recurse -Filter *.js  | ForEach-Object { node --check $_.FullName }

# 2. Shell Script Syntax & Gravitas Checks (Git Bash)
bash -n .agents/skills/gravitas/scripts/verify.sh
bash -n .agents/skills/gravitas/scripts/run-checks.sh
bash -n docker-entrypoint.sh
./.agents/skills/gravitas/scripts/run-checks.sh .

# 3. MySQL 8 Migrations & Automated Test Suite (Isolated Test DB)
$env:MYSQLHOST='127.0.0.1'; $env:MYSQLPORT='3307'; $env:MYSQLDATABASE='cinema_test_suite'; $env:MYSQLUSER='root'; $env:MYSQLPASSWORD=''
php database/check-config.php
php database/migrate.php
php database/migrate.php status
php tests/run-tests.php
php tests/concurrent-booking-test.php

# 4. Docker Build & Runtime (Run on a Docker-enabled host)
docker build -t cinema-booking:verify .
docker run --rm -e PORT=8080 -e APP_ENV=production -e MYSQLHOST=<host> -e MYSQLPORT=3306 -e MYSQLDATABASE=<db> -e MYSQLUSER=<user> -e MYSQLPASSWORD=<pass> -e ALLOW_DEMO_PAYMENT=true -p 8080:8080 cinema-booking:verify
```

---

## 5. Remaining Limitations & Manual Verification

1. **Docker Build & Container Runtime (`NOT TESTED`):** Needs execution on a machine with Docker Desktop / Linux Docker Engine or directly via Railway's Dockerfile builder.
2. **Live Railway Deployment & Browser Checkout (`NEEDS MANUAL VERIFICATION`):** Verify live Railway MySQL service connection, HTTPS `APP_URL`, Razorpay Checkout.js modal flow (if live/test keys are configured), and Demo Payment UI flow in a real browser.
3. **External TMDB & SMTP Delivery (`NEEDS MANUAL VERIFICATION`):** Live external API calls to TMDB (`config/tmdb.php`) and SMTP email delivery (`includes/mailer.php`) depend on external credentials and network access not exercised in offline tests.
