# CINEMA BOOKING – FULL-STACK MOVIE TICKET BOOKING SYSTEM (BCA COLLEGE PROJECT)

**CINEMA BOOKING** is a full-stack Movie Ticket Booking Web Application built with Core PHP, MySQL/MariaDB, Bootstrap 5, and Vanilla JavaScript for academic demonstration (BCA practical & viva examination). It features a custom **Luxury Cinema Gold** dark interface (`#080808` deep black canvas, `#151515` charcoal surfaces, `#1A1A1D` cards, `#C69B45` champagne gold primary accent, and `#E5C77E` soft gold highlights), a **Dual-Mode Indian Payment System** (Offline **Academic Demo Mode** for UPI QR/VPA, RuPay 3D-Secure OTP, NetBanking + Real **Razorpay Checkout SDK** HMAC-SHA256 verification), **10-minute pessimistic seat-hold concurrency**, and printable digital boarding passes with QR verification.

---

## 1. KEY FEATURES

- **Cinematic Discovery & Search:**
  - Full-width homepage hero slider (`assets/js/hero-slider.js`) with auto-pause on hover/hidden tab, swipe support, keyboard navigation, and 3D poster framing, alongside **Now Showing**, **Trending Movies**, **Coming Soon**, **Browse by Genre**, and **Why Choose Cinema Booking?**.
  - Genre, language, and release-status filtering (`movies.php`), plus live AJAX title suggestions (`assets/js/movie-search.js`) backed by local catalog + optional TMDB API integration.
- **Interactive Multiplex Seat Booking:**
  - City & multiplex theatre discovery (`theatres.php`), date/showtime selection (`movie-details.php`, `booking.php`), and live interactive seat grid (`seats.php`).
  - Categorized seating tiers (**Luxury Recliners**, **Prime Premium**, **Standard Regular**) with automatic calculation of subtotal, ₹35 convenience fee, and **18% GST**.
- **Indian Payment Hub & Razorpay Integration (`payment.php`):**
  - **UPI & Dynamic QR Code:** NPCI-style live UPI QR code (`upi://pay?...`) and VPA entry (`@okhdfcbank`, `@okaxis`, `@paytm`, `@ybl`) plus 1-click Viva QR payment simulation.
  - **RuPay / Visa / Mastercard Cards:** Automatic card network detection, live card preview, 1-click RuPay test card autofill, and an interactive **Bank 3D-Secure OTP** modal.
  - **Indian NetBanking:** Quick-select grid for SBI, HDFC, ICICI, Axis, PNB, Kotak + dropdown for 50+ Indian banks.
  - **Razorpay Checkout SDK:** Official `checkout.razorpay.com/v1/checkout.js` modal with server-side Order creation (`config/razorpay.php`), HMAC-SHA256 verification (`backend/razorpay-verify.php`), and webhook handler (`backend/razorpay-webhook.php`).
- **Concurrency Safety & Digital Tickets:**
  - **10-Minute Seat Hold (`FOR UPDATE`):** Pending bookings temporarily lock selected seats and automatically release them once `expires_at` passes.
  - **Digital Boarding Pass (`ticket.php`) & History (`my-bookings.php`):** Perforated cinema pass showing seat codes, payment reference, QR turnstile pass, and `@media print` support.
- **Role-Based Admin Portal (`admin/`):**
  - Discreetly accessible via a subtle footer cinema-reel icon (`footer-stealth-icon` in `includes/footer.php`) without cluttering the customer navbar.
  - Dashboard analytics, Movie/Theatre/Screen/Show CRUD, booking inspection, cancellation, and customer management.

---

## 2. TECHNOLOGY STACK

- **Frontend:** HTML5, CSS3 (`assets/css/style.css`, `responsive.css`, `admin.css`), Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Vanilla ES6 JavaScript (`hero-slider.js`, `main.js`, `booking.js`, `movie-search.js`, `seats.js`, `validation.js`).
- **Backend:** Core PHP 8.2+ (PDO prepared statements, transactional locking, CSRF protection, `password_hash()` / `hash_equals()`).
- **Database:** MySQL 8.0+ / MariaDB with foreign-key constraints, concurrency indexes, and versioned SQL migrations.
- **Deployment:** Local PHP Built-in Server / XAMPP (Apache + MySQL) and production Docker containerization (`Dockerfile`, `railway.json`) for Railway.app.

---

## 3. PROJECT ARCHITECTURE

```text
movie-ticket/
│
├── index.php                     # Homepage: Hero Slider, Now Showing, Trending, Coming Soon, Genres
├── movies.php                    # Movie Catalog with Search, Status, Genre & Language Filters
├── movie-details.php             # Synopsis, Cast & Crew, Trailer Modal & Date/Showtime Selector
├── theatres.php                  # City Multiplex Directory & Running Shows
├── booking.php                   # Multi-step Showtime Finder (Movie -> City -> Theatre -> Show)
├── seats.php                     # Interactive Seat Layout Grid & 10-Min Hold Price Summary
├── payment.php                   # Dual-Mode Payment Hub (Academic Demo Mode + Real Razorpay SDK)
├── confirmation.php              # Verified / Demo Booking Confirmation Summary
├── my-bookings.php               # Upcoming, History, Cancelled Bookings & Account Settings
├── ticket.php                    # Printable & PNG-Downloadable Digital Pass with QR Verification
├── login.php                     # Customer Login (with 1-Click Demo Credentials Fill)
├── register.php                  # Customer Account Registration
├── logout.php                    # Customer Session Logout
│
├── auth/                         # Alternative Auth Entrypoints (login.php, register.php, logout.php)
│
├── admin/                        # Administrative Control Portal
│   ├── includes/                 # Admin auth-check, header, sidebar, footer
│   ├── index.php                 # Admin Dashboard (Revenue, Bookings & Analytics)
│   ├── login.php                 # Admin Sign In (Session Fixation Protected)
│   ├── logout.php                # Admin Logout
│   ├── profile.php               # Admin Profile & Password Update
│   ├── movies.php                # Movie Catalog CRUD
│   ├── theatres.php              # Multiplex Venues CRUD
│   ├── screens.php               # Auditoriums & Seat Matrix Management
│   ├── shows.php                 # Showtime Scheduling & Tier Pricing
│   ├── bookings.php              # Orders, Payment Status & Cancellations
│   └── users.php                 # Customer Accounts Management
│
├── backend/                      # Server Processing Endpoints
│   ├── auth-process.php          # Auth Handler with CSRF & Session Regeneration
│   ├── movie-process.php         # Movie Queries, Trending Aggregation & Schedule Lookups
│   ├── booking-process.php       # Pessimistic Seat Lock (FOR UPDATE), 10m Hold & Razorpay Order
│   ├── payment-process.php       # Academic Demo Payment Validator & Transaction Processor (DEMO-*)
│   ├── razorpay-verify.php       # HMAC-SHA256 Razorpay Signature Verifier
│   ├── razorpay-webhook.php      # Webhook Listener (order.paid, payment.captured, payment.failed)
│   ├── seat-process.php          # JSON API: Live Booked & Held Seats
│   └── ticket-process.php        # Ticket Retrieval & Seat-Releasing Cancellation
│
├── bin/
│   └── admin-cli.php             # CLI Utility to Create, Reset, and List Admin Accounts
│
├── config/
│   ├── database.php              # PDO Manager (Auto-detects Localhost/XAMPP vs Docker/Railway)
│   ├── razorpay.php              # Razorpay API Client & Signature Verification Helpers
│   └── tmdb.php                  # TMDB API Proxy Client
│
├── database/
│   ├── cinema_booking.sql        # Baseline Database Schema & Seed
│   ├── migrate.php               # Idempotent Migration Runner
│   ├── backup.php                # Timestamped SQL Backup Script
│   └── migrations/
│       ├── 001_create_tables.sql                       # Core Schema Tables (IF NOT EXISTS)
│       ├── 002_seed_initial_catalog.sql                # Initial Master Catalog & Demo Seed
│       ├── 003_add_razorpay_and_hold_columns.sql       # Payment Gateway & Seat Hold Expiry Columns
│       ├── 004_catalog_constraints_and_trailers.sql    # Trailer URLs & Catalog Constraints
│       ├── 005_integrity_constraints_and_archival.sql  # RBAC, Soft-Delete & Rate-Limit Tables
│       ├── 006_optimize_indexes_and_payment_uniqueness.sql # Index Cleanup & Payment Uniqueness
│       ├── 007_refund_recovery_and_financial_audit.sql # Refund Recovery Queue & Ledger Columns
│       ├── 008_webhook_events_and_refund_concurrency.sql # Webhook Event Idempotency & Locks
│       └── 009_fencing_and_webhook_recovery.sql        # Fencing Tokens & Refund Audit History
│
├── includes/
│   ├── header.php                # Global HTML Head, Meta & Fonts
│   ├── navbar.php                # Fixed Top Navbar with City Selector & Live Movie Search
│   ├── footer.php                # Cinematic Footer + Discreet Admin Reel Icon
│   ├── functions.php             # Security Helpers, CSRF, Sanitizers & Formatters
│   └── auth-check.php            # Customer Route Guard
│
├── assets/
│   ├── css/                      # style.css, responsive.css, admin.css
│   ├── images/                   # Brand Logo (cinema-logo.png), Favicon, Posters & Placeholders
│   └── js/                       # hero-slider.js, main.js, booking.js, movie-search.js, seats.js, validation.js
│
├── start-server.bat              # Windows Quick Launcher (PHP Built-in Server on 0.0.0.0:8000)
├── Dockerfile                    # Production PHP 8.2 + Apache (mpm_prefork) Container
├── docker-entrypoint.sh          # Dynamic $PORT Binding Entrypoint
├── railway.json                  # Railway Deployment Manifest
├── .env.example                  # Environment Variables Template
└── README.md                     # Project Documentation
```

---

## 4. QUICK START (LOCAL WINDOWS / XAMPP)

### Prerequisites
- **XAMPP** (PHP 8.2+ and MySQL/MariaDB)

### Step 1: Start MySQL
Open **XAMPP Control Panel** and start **MySQL** (port `3306`).

### Step 2: Import Schema & Run Migrations
1. Create the database `cinema_booking` in phpMyAdmin (`http://localhost/phpmyadmin`), or import `database/cinema_booking.sql`.
2. Run migrations safely via CLI:
   ```bash
   php database/migrate.php
   ```

### Step 3: Start the Web Server
Run `start-server.bat` (or execute directly from the project folder):
```bash
C:\xampp\php\php.exe -S 0.0.0.0:8000 -t d:\movie-ticket
```
- **Local PC URL:** `http://localhost:8000`
- **Same Wi-Fi Mobile / LAN URL:** `http://<your-local-ip>:8000`

*(Alternative XAMPP Apache setup: copy or link the project into `C:/xampp/htdocs/CINEMA-BOOKING/` and visit `http://localhost/CINEMA-BOOKING/`.)*

---

## 5. DEMO CREDENTIALS & TESTING GUIDE

### Customer Account
Use the **"Fill Demo User"** button on `login.php` or sign in directly:
- **Email:** `john@example.com`
- **Password:** `User@123`

### Administrator Account Management
Create or reset administrator accounts securely using the CLI utility (`bin/admin-cli.php`):
```bash
# Create a new administrator
php bin/admin-cli.php create --username=admin --email=admin@example.com --name="Admin Name" --password="StrongPassword123!" --role=superadmin

# Reset an existing administrator password
php bin/admin-cli.php reset-password --username=admin --password="NewPassword123!"

# List registered administrators
php bin/admin-cli.php list
```
**Admin Portal Access:** Open `/admin/login.php` directly or click the discreet cinema-reel icon (`bi-camera-reels`) in the bottom-right corner of the footer next to *Secure Sessions*.

---

## 6. PAYMENT MODES: ACADEMIC DEMO VS. REAL RAZORPAY VERIFICATION

To keep the platform safe, honest, and easy to demonstrate during college viva examinations, checkout ([payment.php](payment.php)) cleanly separates **Academic Demo Mode** from **Real Gateway Verification**:

### A. Academic Demo Payment Mode (`backend/payment-process.php`)
Designed for offline lab demonstrations without external internet dependencies:
- **UPI & QR Demo:** Simulated VPA validation (`student@okhdfcbank`) and instant QR scan simulation.
- **Card Demo + 3D-Secure OTP:** Live RuPay/Visa/Mastercard card preview, MM/YY & CVV validation, 1-click RuPay test card autofill, and simulated 3D-Secure Bank OTP modal (`123456`). Full card numbers and CVVs are **never stored** in MySQL (only `•••• •••• •••• last4`).
- **NetBanking Demo:** Simulated authorization across SBI, HDFC, ICICI, Axis, PNB, Kotak, etc.
- Stored transparently with `DEMO-*` transaction prefixes (`DEMO-UPI-...`, `DEMO-RUPAY-...`, `DEMO-NB-...`).

### B. Real Payment Verification Mode (`backend/razorpay-verify.php`)
- Calls Razorpay Orders API (`POST https://api.razorpay.com/v1/orders`) in `backend/booking-process.php` during the 10-minute `FOR UPDATE` seat lock.
- Launches official `checkout.razorpay.com/v1/checkout.js` modal.
- Confirms booking **only** after server-side constant-time HMAC-SHA256 verification (`hash_equals(hash_hmac('sha256', "$orderId|$paymentId", RAZORPAY_KEY_SECRET), $signature)`) and supports asynchronous webhooks (`backend/razorpay-webhook.php`).

---

## 7. BCA VIVA ARCHITECTURE & DATABASE RELATIONSHIPS

1. **Normalized MySQL Schema (16 Tables across Migrations `001`–`009`):**
   - `cities` 1→N `theatres` 1→N `screens` 1→N `seats` (60 configured seats/screen: Recliner, Premium, Regular)
   - `movies` & `screens` → `shows` (scheduled date/time + tier pricing, soft-archival columns)
   - `users` & `shows` → `bookings` 1→N `booking_seats` & `payments` (with unique payment ID guards)
   - `payment_refunds`, `payment_refund_history`, `razorpay_webhook_events` (idempotent webhook & refund recovery)
   - `admins` (RBAC: `superadmin`, `admin`, `manager`), `login_attempts`, `schema_migrations`
2. **End-to-End Booking Lifecycle:**
   1. Browse/Filter Movies (`index.php`, `movies.php`) → Pick Theatre & Showtime (`movie-details.php`, `theatres.php`, `booking.php`)
   2. Choose Seats (`seats.php`) → Server row lock (`FOR UPDATE`) creates `pending` booking with 10-minute `expires_at` (`backend/booking-process.php`)
   3. Complete Payment via Academic Demo (`backend/payment-process.php`) OR Razorpay Gateway (`backend/razorpay-verify.php`)
   4. View/Download/Print QR Ticket (`confirmation.php`, `ticket.php`) or manage/cancel bookings & profile (`my-bookings.php`)

---

## 8. ENVIRONMENT VARIABLES (`.env`)

Copy `.env.example` to `.env` for local overrides or configure variables in your hosting dashboard:

| Variable Name | Required | Description |
|:---|:---|:---|
| `APP_ENV` | Optional / Cloud | Set `production` on Railway (controls debug masking & cookie flags) |
| `APP_URL` | Recommended | Public base URL (e.g. `http://127.0.0.1:8000` or your Railway HTTPS domain) |
| `ALLOW_DEMO_PAYMENT` | Demo Mode | Set `true` to enable clearly labeled **DEMO ONLY** channels (`UPI`, `Card`, `NetBanking`) locally or on Railway; stays disabled if `false`, missing, or live Razorpay keys are active |
| `MYSQLHOST` / `DB_HOST` | Cloud / Optional | MySQL host (defaults to `localhost` in local dev) |
| `MYSQLPORT` / `DB_PORT` | Cloud / Optional | MySQL port (defaults to `3306`) |
| `MYSQLDATABASE` / `DB_NAME` | Cloud / Optional | Database name (defaults to `cinema_booking`) |
| `MYSQLUSER` / `DB_USER` | Cloud / Optional | Database user (defaults to `root` locally) |
| `MYSQLPASSWORD` / `DB_PASS` | Cloud / Optional | Database password |
| `DATABASE_URL` / `MYSQL_URL` | Cloud Alternate | Single MySQL URI supported automatically alongside split `MYSQL*`/`DB_*` vars |
| `PORT` | Railway | Listening port bound dynamically by `docker-entrypoint.sh` |
| `RAZORPAY_KEY_ID` | Optional Payment | Razorpay API Key ID (`rzp_test_...` / `rzp_live_...`) |
| `RAZORPAY_KEY_SECRET` | Optional Payment | Razorpay API Secret (server-only, never exposed in JS) |
| `RAZORPAY_WEBHOOK_SECRET` | Optional Webhooks | Secret configured in Razorpay Dashboard Webhooks |
| `TMDB_API_KEY` | Optional | TMDB v3 API Key for external movie lookups |
| `TMDB_READ_TOKEN` | Optional | TMDB v4 Bearer Read Access Token |

---

## 9. RAILWAY.APP & DOCKER DEPLOYMENT

1. **Connect Repository:** Create a new project on [Railway.app](https://railway.com/) from GitHub (`railway.json` triggers the root `Dockerfile`).
2. **Provision MySQL:** Add a Railway MySQL database service; Railway automatically injects `MYSQLHOST`, `MYSQLPORT`, `MYSQLDATABASE`, `MYSQLUSER`, and `MYSQLPASSWORD`.
3. **Apache MPM & Port Binding:** `Dockerfile` enforces single-MPM `mpm_prefork` for PHP 8.2, and `docker-entrypoint.sh` binds Apache to `0.0.0.0:${PORT}` at startup.
4. **Initialize Production Data & Admin:**
   ```bash
   php database/migrate.php
   php bin/admin-cli.php create --username=admin --email=admin@yourdomain.com --name="Super Admin" --password="StrongPassword123!" --role=superadmin
   ```

---

## 10. DATABASE MIGRATIONS, BACKUPS & SECURITY

- **Migrations:** Check status with `php database/migrate.php status`; apply updates non-destructively with `php database/migrate.php` (`001`–`009` incremental idempotent SQL migrations).
- **Backups:** Export full timestamped SQL dumps via `php database/backup.php` (saved inside `database/backups/` and blocked from HTTP access via `.htaccess`).
- **Hardening:**
  - `session_regenerate_id(true)` on login/logout to prevent session fixation.
  - CSRF token checks across state-changing forms and AJAX payment verification.
  - `HttpOnly` + `SameSite=Lax` cookies with dynamic HTTPS detection.
  - `.htaccess` denies direct browser access to `.env`, `.sql`, `.bak`, `.log`, `.git`, `Dockerfile`, and `railway.json`.
#   n e w c i n e m a  
 