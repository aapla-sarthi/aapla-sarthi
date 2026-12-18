# Aapla Sarthi — cPanel & Production Deployment Guide

## 1. Server Requirements
* **PHP:** 8.2 or 8.3 (`pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `json`, `curl`, `opcache`)
* **Database:** MySQL 8.0+ or MariaDB 10.6+ (`utf8mb4_unicode_ci`)
* **Web Server:** Apache 2.4 with `mod_rewrite` and `mod_authz_core` (`.htaccess` included at root, `config/`, `database/`, `storage/`, `assets/uploads/`)

## 2. Recommended Concurrency & Resource Sizing (Based on 300-User Benchmark)
* **OPcache:** `opcache.enable=1`, `opcache.memory_consumption=128`, `opcache.max_accelerated_files=10000`
* **Apache / PHP-FPM vs MySQL Connection Ratio:** Keep `MaxRequestWorkers` / PHP-FPM `pm.max_children` **strictly below** MySQL `max_connections` (e.g., `MaxRequestWorkers 120` with `ListenBacklog 511` when MySQL `max_connections = 151`, or `pm.max_children = 150` with MySQL `max_connections >= 200`). This queues burst traffic cleanly at the socket layer instead of causing `SQLSTATE 1040` HTTP 500s.
* **Observed Memory Footprint:** `120` Apache prefork workers peaked at ~`125.3 MiB` under `300`-concurrent registration bursts.

## 3. Database Setup & Migrations
1. Create DB and user in cPanel MySQL Databases.
2. Import `database/schema.sql`, then `database/seed.sql`.
3. Run migrations in `database/migrations/` in numeric order (`001` → `002` → `003`).
   * Note: If cPanel restricts `CREATE TRIGGER` (`ERROR 1419`), import `database/schema.sql` / `001_...sql` with `log_bin_trust_function_creators = 1` or via host DBA.
   * Note: MariaDB 10.6+ uses `DROP CONSTRAINT` instead of MySQL 8.0 `DROP CHECK` if re-running `001` manually.

## 4. Environment Configuration (`.env`)
Copy `.env.example` to `.env` (protected by root `.htaccess`):
* `APP_ENV=production`
* `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD`
* `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION=tls`
* `GENERAL_EMAIL=aaplasarthi@gmail.com`
* `SUPPORT_EMAIL=support.aaplasarthi@gmail.com`
* Razorpay live keys (`RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`)

## 5. Permissions & Cron
* `storage/` writable (`0750`) and blocked from direct HTTP via `storage/.htaccess`.
* `assets/uploads/` writable (`0755`) with PHP execution blocked via `assets/uploads/.htaccess`.
* Configure cPanel cron every 2 minutes to dispatch `email_outbox` retries:
  `*/2 * * * * /usr/local/bin/php /home/<user>/public_html/cron/process_email_outbox.php >/dev/null 2>&1`
