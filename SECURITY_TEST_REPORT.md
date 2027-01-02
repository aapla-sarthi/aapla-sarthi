# Aapla Sarthi — Security & Regression Test Report

**Test Date:** 2026-12-29 *(All non-DB, HTTP, Node, SQLite, and MariaDB `10.4.32` isolated `*_test` suites re-executed after the final code edit)*
**Branch:** `security/comprehensive-security-remediation` (`1371c90`)
**PHP Binary:** `C:\php82\php.exe` (PHP `8.2.37`)
**Database Engine:** `10.4.32-MariaDB` (isolated disposable `*_test` schemas on `127.0.0.1:3307`)
**JavaScript Runtime:** `node.exe` (`v24.20.0`)

---

## 1. Test Execution Summary

| Suite / Command | Scope | Passed | Failed | Outcome & Notes |
|---|---|---|---|---|
| Full-repository PHP syntax lint | All 271 `.php` files in repository | 271 | 0 | **PASS** (`errors=0`) |
| `node --check` across tracked `.js` files + `entry_frontend.test.js` | 8 JS files + 9 Discount UI tests | 9 | 0 | **PASS** (`JS_COUNT=8, JS_ERRORS=0; entry_frontend cancelled=0, skipped=0`) |
| `git diff --check` & conflict marker scan | Whitespace & `<<<<<<<`/`=======`/`>>>>>>>` | 0 markers | 0 | **PASS** |
| `tests/security_remediation_verify.php` | `FUNC-01`, `FUNC-03`, `VULN-08..14`, `NEW-SEC-01` JSON 401 (`php -S`) | 70 | 0 | **PASS** |
| `tests/live_db_security_suite.php` (`aapla_sarthi_sec_test`) | Live HTTP + MariaDB tests for `NEW-SEC-01`, `NEW-SEC-02` Option B, `FUNC-01..04` (`FUNC-02` Option B + prospective-only), `VULN-01..09`, `VULN-15`, `POT-01`, `MON-01..06` | 63 | 0 | **PASS** (`failed=0`, includes concurrent 2-process Admin cash approval, 2-process cross-writer commission concurrency, `approve_cash` CSRF/Razorpay rejection, Cash-Vendor pre/post-approval receipt checks, failed-cash consistency, duplicate replay denial, historical `commission_ledger` preservation, and local fake-SMTP `MON-06` alert delivery) |
| `modules/distributors/tests/run_tests.php` | Team E pure logic + CSV + commission calculator unit checks (incl. embedded `vendor_id` exclusion) | 47 | 0 | **PASS** |
| `modules/discounts/tests/integration/run.php` | Discounts unit, sprint, hardening (`member5_admin`, `boundary`, `notifications`), E2E views | 817 | 0 | **PASS** (executed with `php -n`) |
| `modules/discounts/tests/member4_run_tests.php` + `member4_sql_fixture_test.py` | Discounts history service, views & SQLite query-plan fixture | 120 + 23 | 0 | **PASS** (`php -n` -> 120 PHP assertions + `Python 3.14.7` / `PHP 8.2.37` -> 23 SQLite assertions) |
| `modules/distributors/tests/main_schema_compat_test.php` | Team E against `database/schema.sql` (`aapla_sarthi_sec_test`) | 36 | 0 | **PASS** |
| `modules/cards/tests/payments.php` (`cards_test_1`) | Card orders, Razorpay capture, refunds, Vendor-only & Distributor-only commissions (`resort_gold`/`beauty_gold`), cancelled-row retry & collision checks, cross-writer idempotency | All | 0 | **PASS** (exit code `0`) |
| `modules/cards/tests/recovery.php` (`cards_test_2`) | Pending payment recovery, Vendor-only recovered credit & cross-account isolation | All | 0 | **PASS** (exit code `0`) |
| `modules/distributors/tests/auth_security_test.php` | Team E central RBAC + HTTP session checks | 20 | 0 | **PASS** (Isolated Test #8 `APP_ENV` fail-closed default check from `.env` overrides; HTTP `APP_ENV=production` `forgot_password.php` check verified) |
| `modules/distributors/tests/pr33_remediation_test.php` | Team E PR #33 security & mail checks | 16 | 0 | **PASS** (Isolated `F4a` default `'auto'` mail-transport check from developer `.env` `MAIL_MAILER=smtp`) |
| Schema fresh install + repeat run + upgrade migration (`init_sec_test_db.php`) | `database/schema.sql`, `database/seed.sql`, `20261228_security_and_functional_remediation.sql` | 5 steps | 0 | **PASS** (`rc=0`, verified `diagnostic` ENUM & `chk_card_prefix`) |

---

## 2. Not Executed / Blocked Checks

| Check | Status | Reason |
|---|---|---|
| Live production HTTPS / HSTS verification on `https://aaplasarthi.in` and subdomains | **Not Executed (Blocked in local workspace)** | External production server testing/deployment explicitly out of scope prior to owner approval. |
| Live Apache `.htaccess` evaluation (`mod_headers` / `mod_php` / `.user.ini` on Hostinger cPanel) | **Not Executed locally** | Local tests ran under PHP `8.2.37` built-in server (`php -S`) rather than Apache/cPanel; deploy checklist requires staging/post-deploy HTTP probe. |
| SQLite fixture check (`modules/discounts/tests/member4_sql_fixture_test.py`) | **Executed & Passed (`23/23`)** | Aligned fixture `discount_transactions` DDL/rows with `database/schema.sql` (`entered_by`, `verified_by`, `verified_at`). |
| Production database backup/restore | **Operational Action (Owner)** | Only isolated disposable `*_test` schemas were touched (`aapla_sarthi_sec_test`, `cards_test_1`, `cards_test_2`); production database was never accessed. |

---

## 3. Troubleshooting & Verification Notes

During testing on Windows PHP `8.2.37`:
1. **`VULN-13` double-sanitization edge case found & fixed:** `\r=1+1` and `\n=1+1` initially failed strict idempotency on second pass due to regex matching leading `'`. Fixed by handling embedded newlines on `substr($text, 1)` when already quoted.
2. **`modules/cards/photo.php` unauthenticated ordering fix:** Moving `require_login('login.php')` ahead of `get_db_connection()` ensured unauthenticated calls cleanly return HTTP `302` (`login.php`) rather than throwing `503`/`500` if DB is unavailable.
3. **`modules/asp/apply.php` leaf category requirement:** Verified `asp_validate_application()` correctly requires active child `business_categories` rows before duplicate checks; tested with seeded leaf category to confirm `VULN-04` returns generic anti-enumeration text.
4. **CLI `headers_sent()` warning fix:** Added `if (headers_sent()) return;` inside `start_secure_session()` in `config/security.php` so CLI test suites echoing output before invoking helpers run cleanly with zero PHP warnings.
5. **Developer `.env` isolation in Team E test suites:** Updated `modules/distributors/tests/auth_security_test.php` (Test #8) and `modules/distributors/tests/pr33_remediation_test.php` (`F4a`) so default-fallback probes clear `$_ENV`/`$_SERVER` / child env overrides before `config/app.php` loads root `.env` (`APP_ENV=development`, `MAIL_MAILER=smtp`). Both suites pass `20/20` and `16/16`.
6. **Alert email lazy-loading fix (`MON-06`):** Updated `security_maybe_send_alert()` in `config/auth.php` to `require_once` `modules/notifications/includes/notifications_lib.php` when `send_logged_email()` is not yet loaded on non-notification endpoints (e.g., `modules/cards/*`), verified over isolated local fake SMTP in `tests/live_db_security_suite.php`. Live Hostinger `.env` alert delivery remains pending deployment.
7. **Discounts SQLite fixture alignment:** Updated `modules/discounts/tests/member4_sql_fixture_test.py` in-memory `discount_transactions` fixture DDL/inserts to include `entered_by`, `verified_by`, and `verified_at` (already present in `database/schema.sql` and queried by `history_service.php`). All `23/23` SQLite assertions now pass under `Python 3.14.7` + `PHP 8.2.37`.
