# Distributor Module — Team E (`modules/distributors/`)

Plain PHP 8.2+ + PDO (MySQL/MariaDB) implementation for **Team E — Distributor Module** on branch `team-e`, aligned with `Apala sarathi website.docx` (`§§9, 15, 18, 21, 26`) and the central repository rules in `README.md`.

## Confirmed Business Rules & Scope Constraints
- **Branch & Ownership:** Work lives strictly inside `modules/distributors/` on branch `team-e`. Never touch `database/schema.sql`, `config/*`, `includes/*`, or other teams' folders.
- **Commission Rates (Admin-configurable in `commission_rules`):**
  - **Distributor Commission:** `10.00%`
  - **Authorised Vendor Commission:** `20.00%`
  - Only server-verified successful transactions (`status = 'successful'` and `verification_status = 'verified'`) earn commission.
- **Brand Palette:** Royal Blue (`#173A8A`), Bright Yellow (`#FFDF00`), White (`#FFFFFF`).

## File Architecture

| File | Purpose | Spec / Security Coverage |
|---|---|---|
| `register.php` | Public Distributor application form | `§9.A`, `§15`, `§26` (consent, expandable T&Cs, duplicate check, CSRF, PRG) |
| `login.php` / `logout.php` | Distributor login & POST logout | `§9.A`, `§18` (5-attempt lockout, timing-safe check, role + approval check, session regeneration) |
| `activate.php` / `forgot_password.php` | One-time hashed token activation & password reset | `§18` (SHA-256 hashed single-use tokens; zero plaintext password emailing) |
| `change_password.php` | Authenticated Distributor Change Password | `§18` (verifies current password, strong password check, invalidates open tokens, regenerates session) |
| `index.php` | Protected Distributor Dashboard & 16-col Ledger | `§9.B–E`, `§21` (7 live KPIs, IST Daily/Weekly/Monthly/Yearly/Custom filters, IDOR-safe session scope, central ads) |
| `export.php` | Scoped CSV export of 16-column Ledger | `§9.E`, `§15` (session-bound scope + CSV formula-injection escaping) |
| `admin/login.php` / `admin/approvals.php` | Admin RBAC/draft login, `DIS0001` ID generation & status control | `§9.A`, `§13.A` (`roles`/`user_roles` & draft support, `FOR UPDATE` lock, idempotent ID, audit log) |
| `admin/commissions.php` | Admin commission calculation & `§21` settlements | `§9.D`, `§21` (`Pending -> Approved -> [Payable] -> Paid / [Reversed] / Cancelled`) |
| `includes/CommissionCalculator.php` | Pure integer-paisa math & state transitions | Zero float drift, idempotency keys, verified-payment guard |
| `includes/DateRangeFilter.php` | Pure IST date-range validator & boundary resolver | Strict calendar & `start <= end` validation |
| `includes/Validation.php` | Input normalization, validation & CSV sanitization | Indian mobile, 6-digit pincode, password policy, consent |
| `includes/SchemaAdapter.php` | Read-only `INFORMATION_SCHEMA` column & `ENUM` adapter | Bridges `database/schema.sql` (`rbac_tables`) & local draft schema |
| `sql/distributor_draft_tables.sql` | Local dev SQL draft (for isolated full-feature dev/testing) | Seeds `10%` Distributor & `20%` Vendor rules |
| `tests/run_tests.php` | Pure CLI unit tests (no DB needed) | Commission math, rounding, date filters, validation |
| `tests/main_schema_compat_test.php` | Central `main` `database/schema.sql` + `config/*` test suite | RBAC roles, `PEND-*` -> `DISxxxx`, `blocked` suspend mapping, `ENUM` guards, `member_registrations` ledger |
| `tests/integration_idor_test.php` | Full draft-schema PDO/MySQL + IDOR verification | Tokens, duplicate checks, idempotent approvals, cross-tenant isolation, `payable`/`reversed` |

## Central `main` (`7528bcf`) Integration Notes
1. **Verified working with `origin/main`:** `config/db.php` (`get_db_connection()`), `.env`/`.gitignore`, `users.password_hash` + `roles` + `user_roles` RBAC lookup in `login.php` & `admin/login.php`, `distributors` (`PEND-*` -> `DISxxxx` + `blocked` suspend mapping), `member_registrations` -> `payments` -> `commission_ledger` (`10%` fallback when `commission_rules` is unseeded), `audit_logs` fallback, and `SchemaAdapter::enumValues()` UI/service guards.
2. **Remaining central `main` limitations (outside `modules/distributors/`):**
   - `database/schema.sql` triggers (lines `581–649`) fail with `ERROR 1419` for restricted MySQL users unless binary logging is trusted (`log_bin_trust_function_creators = 1`) or executed by `root`/Workbench.
   - `database/schema.sql` has no `distributor_tokens` / `password_resets` table yet, so admin approval creates a `pending` RBAC user without a one-time activation link until Team G adds a token table.
   - `distributors.distributor_code` and `vendors.vendor_code` remain `NOT NULL UNIQUE` (Team E works around this cleanly with `'PEND-'` placeholders).
   - `payments` still lacks `vendor_id`/`distributor_id` for direct vendor registration payments, and `commission_ledger.status` lacks `'payable'` & `'reversed'` (Team E dynamically hides unsupported states in `admin/commissions.php` and keeps `Approved -> Paid` working).
   - `config/auth.php` (`attempt_login`, `check_account_eligibility`, `log_audit`) still returns `SCHEMA_PENDING` stubs (Team E handles authentication & `audit_logs` writes safely alongside it).

## Testing Report (§31 — Verified After Merging `origin/main` `7528bcf`)

| Feature Name | Test Scenario | Expected Result | Actual Result | Pass / Fail Status | Error Details | Correction Status |
|---|---|---|---|---|---|---|
| PHP Syntax Lint | `find modules/distributors -name '*.php' \| xargs -n1 php -l` | All PHP files parse cleanly | `25 / 25` files passed (`PHP 8.3.6`) | Pass | None | N/A |
| Commission Engine (`CommissionCalculator`) | Verified/ineligible payments, `10%` / `20%` paisa math, rounding, keys, `§21` states | Exact paise math; unverified/refunded blocked | `38 / 38` assertions passed (`tests/run_tests.php`) | Pass | None | N/A |
| Central `main` Schema & RBAC (`7528bcf`) | `database/schema.sql` + `seed.sql` + `config/*`: RBAC login, `DIS0001`, `blocked` suspend, `change_password`, `member_registrations` 10% payment, `payable` guard, KPIs/ledger/audit | Full Team E lifecycle works on `main` without SQL errors | `19 / 19` passed (`tests/main_schema_compat_test.php`) | Pass | Prior `suspended` & `payable` ENUM truncation + missing `failed_logins` in `change_password` + `admin/login.php` RBAC | Fixed via `SchemaAdapter::enumValues()`, `dist_update_user_password()`, and `admin/login.php` |
| Draft Schema Integration + IDOR | Full flow including `distributor_tokens`, `change_password`, cross-distributor IDOR, `payable`/`reversed` payouts | Zero cross-tenant leakage; atomic ID & payout rules | `25 / 25` passed (`tests/integration_idor_test.php`) | Pass | Comment semicolon inside draft SQL loader | Fixed comment stripping in test loader |
| Live HTTP E2E Flows (`main` + `draft`) | PRG registration, RBAC/draft Admin login, approve/reject/suspend/reactivate, commission calc/paid payout, Dist login, dashboard, CSV export, `change_password`, logout | All HTTP flows succeed with `0` PHP errors/warnings | Verified cleanly (`php -S` HTTP E2E against `aapla_sarthi_test`) | Pass | None | N/A |
| Responsive UI (Desktop & Mobile) | Browser check at `1280x800` & `390x844` | Zero console errors, no horizontal overflow | Verified (`distributors.css` & `commissions.php`) | Pass | None | N/A |
| Cross-Module & Official Legal T&Cs | End-to-end test with Team A/B/C/D/F UI, Vendor payments, & Monday T&Cs + SMTP | Live cross-module nav, vendor commissions, official T&Cs | Pending other teams & official legal T&Cs | Pending External | `database/schema.sql` triggers require `SUPER` unless `root`/Workbench; `distributor_tokens` & Vendor `payments` pending on `main` | Documented for Team G / repo lead |

## Local Setup & Testing (Linux / XAMPP)
1. Install PHP 8.2+ (`php-cli`, `php-mysql`, `php-mbstring`, `php-bcmath`) and start MySQL.
2. Run unit tests (no DB required):
   ```bash
   php modules/distributors/tests/run_tests.php
   ```
3. Run central `main` schema compatibility tests (uses a `*_test` DB only):
   ```bash
   DB_HOST=127.0.0.1 DB_NAME=aapla_sarthi_test DB_USER=aapla_dev DB_PASS=local_dev_only php modules/distributors/tests/main_schema_compat_test.php
   ```
4. Run full draft-schema IDOR & integration tests (uses a `*_test` DB only):
   ```bash
   DB_HOST=127.0.0.1 DB_NAME=aapla_sarthi_test DB_USER=aapla_dev DB_PASS=local_dev_only php modules/distributors/tests/integration_idor_test.php
   ```
5. Create root `.env` from `.env.example` (after importing `database/schema.sql` + `database/seed.sql` into `aapla_sarthi`) or copy `modules/distributors/config.local.example.php` to `modules/distributors/config.local.php`, then start PHP dev server:
   ```bash
   php -S 127.0.0.1:8000
   ```
   Open `http://127.0.0.1:8000/modules/distributors/register.php`.
