# Performance & Concurrency Benchmark Report (Phase 2)

**Test Environment:**
- OS: Windows (AMD Ryzen 5 7530U, 6 cores / 12 threads)
- PHP: 8.3.37 CLI + built-in development server (`php -S 127.0.0.1:8000`)
- Database: MySQL 8.0.46 (`MySQL80` Running on `127.0.0.1:3306`, InnoDB)
- Note: Apache / XAMPP is not installed on this local machine, so HTTP tests reflect single-threaded `php -S` limits rather than multi-worker Apache/PHP-FPM cPanel capacity.

## 1. DB-Backed HTTP Benchmark — Public Support (`/modules/support/index.php`)
Executed via `php tests/performance/concurrent_benchmark.php /modules/support/index.php`:

| Concurrent | Total | Success (2xx/3xx) | Failed | Avg (ms) | P95 (ms) | P99 (ms) | Throughput (req/s) |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 1 | 1 | 0 | 25.3 | 25.3 | 25.3 | 38.6 |
| 10 | 10 | 10 | 0 | 130.5 | 226.2 | 226.2 | 38.6 |
| 25 | 25 | 25 | 0 | 405.3 | 685.6 | 716.0 | 33.7 |
| 50 | 50 | 49 | 1 | 1061.9 | 1416.7 | 1459.3 | 3.3 |
| 100 | 100 | 99 | 1 | 1680.2 | 2775.2 | 2865.2 | 6.6 |
| 200 | 200 | 194 | 6 | 3317.4 | 5772.9 | 15137.5 | 13.2 |
| 300 | 300 | 201 | 99 | 8205.1 | 26689.7 | 26690.4 | 11.2 |

## 2. DB-Backed HTTP Benchmark — Card Registration (`/modules/cards/register.php?card=health`)
Executed via `php tests/performance/concurrent_benchmark.php "/modules/cards/register.php?card=health"`:

| Concurrent | Total | Success (2xx/3xx) | Failed | Avg (ms) | P95 (ms) | P99 (ms) | Throughput (req/s) |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 1 | 1 | 0 | 33.9 | 33.9 | 33.9 | 29.1 |
| 10 | 10 | 10 | 0 | 177.1 | 288.0 | 288.0 | 31.7 |
| 25 | 25 | 25 | 0 | 476.5 | 884.2 | 943.2 | 25.5 |
| 50 | 50 | 50 | 0 | 1060.6 | 1943.9 | 2001.4 | 24.3 |
| 100 | 100 | 95 | 5 | 2460.4 | 3586.3 | 15057.1 | 6.6 |
| 200 | 200 | 194 | 6 | 4472.9 | 7837.4 | 15059.3 | 13.3 |
| 300 | 300 | 201 | 99 | 9351.7 | 31261.7 | 37325.0 | 7.6 |

## 3. Multi-Process MySQL InnoDB Registration + Card + Commission Stress Test
Executed via `php tests/performance/db_concurrent_registration_test.php` (parallel PHP CLI worker processes executing full `users` + `members` + `member_registrations` + `payments` + `CardProvisioner::ensureCardForRegistration` + `CommissionService::recordForMemberPayment` transactions against `aapla_sarthi_integration_test`):

- **50 parallel workers:** `50/50` succeeded, `0` failed, Wall time `1.45s`, Avg `22.3 ms`, P95 `25.2 ms`
- **100 parallel workers:** `100/100` succeeded, `0` failed, Wall time `2.73s`, Avg `21.0 ms`, P95 `22.5 ms`

## 4. Production Capacity Conclusion
- **Database layer:** MySQL 8.0 InnoDB transaction path (unique `commission_key`, `member_cards.registration_id`, and `payments.gateway_order_id` constraints) handled 100 concurrent registration+card+commission transactions in `2.73s` with `0` deadlocks or failures.
- **Web server layer:** `php -S` is single-threaded and saturates above ~50–100 simultaneous connections on Windows. Sustaining 200–300 simultaneous HTTP registrations in production requires multi-worker Apache/LiteSpeed/PHP-FPM on cPanel with OPcache enabled and async email outbox cron (`cron/process_email_outbox.php`) so SMTP never blocks HTTP workers.
