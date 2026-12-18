# Aapla Sarthi — cPanel & Production Deployment Guide

## 1. Server Requirements
* **PHP:** 8.2 or 8.3 (`pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `json`, `curl`)
* **Database:** MySQL 8.0+ or MariaDB 10.6+ (`utf8mb4_unicode_ci`)
* **Web Server:** Apache 2.4 with `mod_rewrite` and `mod_authz_core` (`.htaccess` included at root, `config/`, `database/`, `storage/`)

## 2. Database Setup & Migrations
1. Create DB and user in cPanel MySQL Databases.
2. Import `database/schema.sql`, then `database/seed.sql`.
3. Run migrations in `database/migrations/` in numeric order (`001` → `002` → `003`).
   * Note: If cPanel restricts `CREATE TRIGGER` (`ERROR 1419`), import `database/schema.sql` / `001_...sql` with `log_bin_trust_function_creators = 1` or via host DBA.

## 3. Environment Configuration (`.env`)
Copy `.env.example` to `.env` (protected by root `.htaccess`):
* `APP_ENV=production`
* `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`
* `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION=tls`
* `GENERAL_EMAIL=aaplasarthi@gmail.com`
* `SUPPORT_EMAIL=support.aaplasarthi@gmail.com`
* Razorpay live keys (`RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`)

## 4. Permissions & Cron
* `storage/` writable (`0750`) and blocked from direct HTTP via `storage/.htaccess`.
* `assets/uploads/` writable (`0755`).
* Configure cPanel cron every 5 minutes to dispatch `email_outbox` retries via `\AaplaSarthi\Email\EmailService::processPendingOutbox($pdo, 50)`.
