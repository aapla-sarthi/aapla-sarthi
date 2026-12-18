# Performance & Concurrency Benchmark Report (Final Release Candidate)

**Test Environment:**
- OS: Windows (AMD Ryzen 5 7530U, 6 cores / 12 threads)
- Database: MySQL 8.0.46 (`MySQL80` on `127.0.0.1:3306`, InnoDB, default `max_connections = 151`)
- Web Server: Isolated Docker `php:8.3-apache` (`mpm_prefork`, `opcache.enable=1`) connected to `aapla_sarthi_integration_test`

## 1. Confirmed Root Causes of Initial 300-User Failures
Before optimization (`MaxRequestWorkers 256`, unoptimized `process_registration.php`):
- **HTTP 500s (`65–66/300`):** MySQL `Connection_errors_max_connections=255` (`Max_used_connections=152`, `SQLSTATE 1040`) because 256 Apache PHP workers opened >151 simultaneous MySQL connections while holding connections for ~113.5 ms `password_hash()` CPU time inside transactions.
- **InnoDB Lock Contention & Deadlocks:** `Innodb_row_lock_waits=1237` (`11,162,286 ms` cumulative wait) and `SQLSTATE 40001 / 1213` deadlocks caused by `SELECT ... FROM users WHERE LOWER(email) ... FOR UPDATE` (full-table next-key locks) and `SELECT id FROM members WHERE user_id = :user_id LIMIT 1 FOR UPDATE` (gap-lock deadlock on brand-new users).

## 2. Optimizations Implemented
1. **`modules/cards/process_registration.php`:** Moved `password_hash()` (~113.5 ms) and metadata/role lookups outside `$pdo->beginTransaction()`; removed `LOWER(email)` and `FOR UPDATE` from `users` lookup; skipped `SELECT ... FROM members WHERE user_id = ... FOR UPDATE` for brand-new users; added a 4-attempt `SQLSTATE 40001 / 1213` deadlock retry loop with jittered backoff.
2. **`config/db.php`:** Added bounded 3-attempt jittered retry (`25–75 ms`) for transient `1040`/`2002` connection-slot saturation.
3. **Apache Worker Sizing:** Bounded `MaxRequestWorkers 120` with `ListenBacklog 511` so Apache queues excess bursts at the TCP socket layer instead of exceeding MySQL's `151` connection limit.

## 3. Before-and-After Synchronized HTTP Registration POST Results
Executed via `python tests/performance/http_registration_load_test.py http://127.0.0.1:18080` (full `GET` CSRF + `POST` multipart with PNG photo upload, counting ONLY verified `303` redirects to `payment.php`):

### Before Fixes (`MaxRequestWorkers 256`, unoptimized transaction)
- `100`: `100/100`, `6.41 reg/s` | `200`: `200/200`, `6.34 reg/s` | `300`: `235/300` (`65` HTTP 500s), `6.32 reg/s`

### After Fixes (`MaxRequestWorkers 120`, `ListenBacklog 511`, transaction + retry fixes) — 3 Independent Repeatable Runs

| Run | Concurrent | Peak In-Flight | Success | Failed | Wall (s) | P50 (ms) | P95 (ms) | P99 (ms) | Throughput (reg/s) | DB Reconcile |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|
| 1 | 100 | 100 | 100 | 0 | 4.46 | 1458.9 | 2300.9 | 2317.2 | 22.41 | 100/100 |
| 1 | 200 | 200 | 200 | 0 | 9.32 | 3173.8 | 4762.1 | 4817.3 | 21.47 | 200/200 |
| 1 | 300 | 300 | 300 | 0 | 14.08 | 4331.4 | 7083.0 | 7138.7 | 21.31 | 300/300 |
| 2 | 100 | 98 | 98 | 2* | 33.86 | 1504.9 | 2087.6 | 2098.6 | 2.89 | 98/98 |
| 2 | 200 | 200 | 200 | 0 | 15.50 | 2601.6 | 4191.0 | 4232.9 | 12.90 | 200/200 |
| 2 | 300 | 300 | 300 | 0 | 12.90 | 3977.6 | 6745.9 | 6823.6 | 23.25 | 300/300 |
| 3 | 100 | 98 | 98 | 2* | 32.81 | 1583.0 | 2112.7 | 2122.8 | 2.99 | 98/98 |
| 3 | 200 | 200 | 200 | 0 | 8.27 | 2691.1 | 4478.5 | 4520.5 | 24.20 | 200/200 |
| 3 | 300 | 300 | 300 | 0 | 13.18 | 4175.4 | 7009.5 | 7076.8 | 22.75 | 300/300 |

*\* 2 client `GET` socket timeouts during setup under Windows `ThreadPoolExecutor`; 0 HTTP 500s and 0 deadlocks across all 3 runs. Post-run reconciliation: Run 1 `600/600`, Run 2 `598/598`, Run 3 `598/598` across `users`, `members`, `member_registrations`, and `member_cards`. Container peak memory: `125.3 MiB` (`1.26%` of 9.7 GiB).*

## 4. Direct Multi-Process MySQL InnoDB Stress Test (`db_concurrent_registration_test.php`)
- **200 overlapping workers:** `180/200` (`20` failed `1040` on un-queued direct CLI connections vs MySQL `max_connections = 151`), Exec `0.87s`, Avg Tx `354.1 ms`. Reconciled `180`, `Rs 10764.00`. Duplicate race `1/20` (`PASS`).
- **300 overlapping workers:** `300/300` (`0` failed), Exec `1.36s`, Avg Tx `341.3 ms`, P95 `866.4 ms`. Reconciled `300`, `Rs 17940.00`. Duplicate race `1/20` (`PASS`).

## 5. Final Verified Maximum Capacity
- **300/300 simultaneous HTTP registration submissions** verified reliably across 3 independent runs (`21.3–23.2 reg/s`, `0` HTTP 500s, `0` deadlocks, `125.3 MiB` Apache RAM) when Apache `MaxRequestWorkers` (`120`) is kept below MySQL `max_connections` (`151`) with `ListenBacklog 511` and OPcache enabled.
