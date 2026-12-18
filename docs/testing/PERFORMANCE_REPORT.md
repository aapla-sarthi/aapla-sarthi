# Aapla Sarthi — Concurrency & Performance Report

**Tool:** `tests/performance/concurrent_benchmark.php`  
**Environment:** Windows, PHP 8.3.37 single-threaded built-in server (`php -S 127.0.0.1:8000`), `MySQL80` stopped (causing ~2.0s PDO connect timeout per request).

## Measured Results (`GET /modules/home/index.php`, 15s burst deadline)

| Concurrent Users | Total Requests | Success (2xx/3xx) | Failed / Timed Out | Avg Latency (ms) | P95 Latency (ms) | P99 Latency (ms) | Throughput (req/s) |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 1 | 1 | 0 | 2066.5 | 2066.5 | 2066.5 | 0.5 |
| 10 | 10 | 7 | 3 | 10283.9 | 15008.0 | 15008.0 | 0.7 |
| 25 | 25 | 6 | 19 | 13544.1 | 15054.5 | 15054.6 | 1.7 |
| 50 | 50 | 6 | 44 | 14299.8 | 15099.8 | 15100.2 | 3.3 |
| 100 | 100 | 6 | 94 | 14646.7 | 15051.9 | 15052.8 | 6.6 |
| 200 | 200 | 6 | 194 | 14883.9 | 15083.8 | 15086.1 | 13.2 |

## Bottleneck Analysis & 200–300 Concurrent Registration Readiness
1. **Single-Threaded Dev Server vs Production:** `php -S` processes 1 request at a time. Under Apache MPM Event/Prefork or PHP-FPM on cPanel/VPS, workers execute in parallel.
2. **Blocking Operations Removed/Mitigated:**
   * Email delivery moved to `email_outbox` (`includes/email/EmailService.php`) so SMTP latency does not block registration/support HTTP responses.
   * Commission creation uses atomic `commission_key` uniqueness + `SELECT ... FOR UPDATE` inside short transactions (`includes/commission/CommissionService.php`).
3. **Target Hosting Requirements for 200–300 Simultaneous Registrations:**
   * Apache/PHP-FPM with `pm.max_children >= 150` (or LiteSpeed/CloudLinux Entry Processes >= 150–300), MySQL `max_connections >= 250`, and `innodb_buffer_pool_size` sized appropriately.
   * Standard budget shared hosting (typically 20–30 Entry Processes) will throttle bursts of 200–300 simultaneous POSTs; a VPS or high-concurrency CloudLinux plan is recommended.
