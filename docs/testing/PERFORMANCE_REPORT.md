# Performance & Concurrency Benchmark Report (Phase 3)

**Test Environment:**
- OS: Windows (AMD Ryzen 5 7530U, 6 cores / 12 threads)
- Database: MySQL 8.0.46 (`MySQL80` on `127.0.0.1:3306`, InnoDB, default `max_connections = 151`)
- Web Servers Tested:
  1. Single-threaded `php -S 127.0.0.1:8000` (PHP 8.3.37) — baseline only
  2. Isolated Docker `php:8.3-apache` (`mpm_prefork`, `MaxRequestWorkers 256`, `opcache.enable=1`) connected to `aapla_sarthi_integration_test`

## 1. Real HTTP Registration POST Load Test (Apache 2.4 + PHP 8.3 + MySQL 8.0)
Executed via `python tests/performance/http_registration_load_test.py http://127.0.0.1:18080`:
Each virtual user executed `GET /modules/cards/register.php?card=health` (session cookie + CSRF token) followed by `POST /modules/cards/process_registration.php` (`multipart/form-data` with unique user/mobile/email and 1x1 PNG photo upload), counting ONLY verified HTTP `303` redirects to `payment.php`.

| Concurrent | Success | Failed | Wall (s) | Avg (ms) | P95 (ms) | P99 (ms) | Throughput (reg/s) | Sample Failure |
|---:|---:|---:|---:|---:|---:|---:|---:|---|
| 10 | 10 | 0 | 2.31 | 1626.4 | 2130.9 | 2130.9 | 4.33 | - |
| 25 | 25 | 0 | 4.24 | 1932.8 | 2986.2 | 3177.6 | 5.90 | - |
| 50 | 50 | 0 | 8.13 | 3465.8 | 5659.5 | 5937.4 | 6.15 | - |
| 100 | 100 | 0 | 15.70 | 6261.9 | 10967.9 | 11487.4 | 6.37 | - |
| 200 | 200 | 0 | 30.74 | 11696.8 | 21194.1 | 22046.6 | 6.51 | - |
| 300 | 234 | 66 | 36.31 | 11150.2 | 24792.0 | 25649.4 | 6.44 | `http_500_loc_` |

- **Post-test DB reconciliation:** `users=620, members=620, regs=620, cards=620` (`10 + 25 + 50 + 100 + 200 + 234 + 1` smoke test = `620`), zero orphaned records or partial writes.

## 2. Multi-Process Overlapping MySQL InnoDB Stress Test (200 & 300 Workers)
Executed via `php tests/performance/db_concurrent_registration_test.php` (barrier-synchronized PHP CLI workers executing `users` + `members` + `member_registrations` + `payments` + `CardProvisioner` + `CommissionService` + 20-worker duplicate-callback race):

- **50 parallel workers:** `50/50` succeeded, `0` failed, Wall `1.45s`, Avg `22.3 ms`, P95 `25.2 ms`
- **100 parallel workers:** `100/100` succeeded, `0` failed, Wall `2.73s`, Avg `21.0 ms`, P95 `22.5 ms`
- **200 parallel overlapping workers:** `180/200` succeeded, `20` failed (`SQLSTATE 1040` Too many connections against MySQL default `max_connections = 151`), Launch `5.57s`, Exec `0.87s`, Avg Tx `354.1 ms`, P95 `553.0 ms`, P99 `587.2 ms`. Reconciled `180` across all 6 tables, `sum = Rs 10764.00` (`180 * 59.80`). Duplicate race: `1/20` created (`PASS`).
- **300 parallel overlapping workers:** `300/300` succeeded, `0` failed, Launch `9.62s`, Exec `1.36s`, Avg Tx `341.3 ms`, P95 `866.4 ms`, P99 `948.5 ms`. Reconciled `300` across all 6 tables, `sum = Rs 17940.00` (`300 * 59.80`). Duplicate race: `1/20` created (`PASS`).

## 3. Production Capacity Assessment (200–300 Simultaneous Registrations)
- **Measured capacity:** Under Apache 2.4 + PHP 8.3 + OPcache + MySQL 8.0, the platform completed **200/200** simultaneous registration POSTs with `0` failures and **234/300** at 300 concurrent (`66` failed with HTTP 500 when simultaneous DB connections exceeded MySQL's default `max_connections = 151`).
- **Production requirement:** To sustain 300+ simultaneous registrations reliably on cPanel/VPS, configure MySQL `max_connections >= 350` (or PHP-FPM process pool <= `max_connections - 20` so Apache queues excess requests instead of throwing HTTP 500) and run `cron/process_email_outbox.php` via cron so SMTP never blocks HTTP workers.
