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
| `index.php` | Protected Distributor Dashboard & 16-col Ledger | `§9.B–E`, `§21` (7 live KPIs, IST Daily/Weekly/Monthly/Yearly/Custom filters, IDOR-safe session scope, central ads) |
| `export.php` | Scoped CSV export of 16-column Ledger | `§9.E`, `§15` (session-bound scope + CSV formula-injection escaping) |
| `admin/approvals.php` | Admin approval, `DIS0001` ID generation & status control | `§9.A`, `§13.A` (`FOR UPDATE` lock, idempotent ID assignment, audit log) |
| `admin/commissions.php` | Admin commission calculation & `§21` settlements | `§9.D`, `§21` (`Pending -> Approved -> Payable -> Paid / Reversed / Cancelled`) |
| `includes/CommissionCalculator.php` | Pure integer-paisa math & state transitions | Zero float drift, idempotency keys, verified-payment guard |
| `includes/DateRangeFilter.php` | Pure IST date-range validator & boundary resolver | Strict calendar & `start <= end` validation |
| `includes/Validation.php` | Input normalization, validation & CSV sanitization | Indian mobile, 6-digit pincode, password policy, consent |
| `includes/SchemaAdapter.php` | Read-only `INFORMATION_SCHEMA` column adapter | Bridges Team G's `admin_draft_tables.sql` & `database/schema.sql` |
| `sql/distributor_draft_tables.sql` | Local dev SQL draft (until `main` schema merges) | Seeds `10%` Distributor & `20%` Vendor rules |
| `tests/run_tests.php` | Pure CLI unit tests (no DB needed) | Commission math, rounding, date filters, validation |
| `tests/integration_idor_test.php` | End-to-end PDO/MySQL + IDOR verification | Duplicate checks, idempotent approvals, cross-tenant isolation |

## Schema Integration Notes for Team G (Before Merging `team-g` → `main`)
1. `users` in `database/schema.sql` needs `password_hash`, `username`, `role` (or wired `user_roles`), `failed_logins`, `locked_until`, and `last_login_at`, and `config/auth.php` needs real DB queries (`SCHEMA_PENDING` stubs replaced) plus `config/db.example.php`.
2. `distributors.distributor_code` and `vendors.vendor_code` should be `NULL UNIQUE` so pending applications do not require placeholder codes prior to Admin approval (`DIS0001` / `VEN0001`).
3. `payments.registration_id` must allow vendor registration payments (not only `member_registrations` FKs) so Vendor Revenue (`§9.B`) and Vendor Registration commissions (`§9.D`) can join to verified payments.
4. `commission_ledger.status` needs `'payable'` and `'reversed'` from Spec `§21`.

## Local Setup & Testing (Linux / XAMPP)
1. Install PHP 8.2+ (`php-cli`, `php-mysql`, `php-mbstring`, `php-bcmath`) and start MySQL.
2. Run unit tests (no DB required):
   ```bash
   php modules/distributors/tests/run_tests.php
   ```
3. Create local DB & import Team E draft schema:
   ```sql
   CREATE DATABASE aapla_sarthi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
   ```bash
   mysql -u root -p aapla_sarthi < modules/distributors/sql/distributor_draft_tables.sql
   ```
4. Copy `modules/distributors/config.local.example.php` to `modules/distributors/config.local.php` and set DB credentials.
5. Run integration & IDOR tests (in a rolled-back transaction):
   ```bash
   php modules/distributors/tests/integration_idor_test.php
   ```
6. Start local PHP dev server from repository root:
   ```bash
   php -S 127.0.0.1:8000
   ```
   Open `http://127.0.0.1:8000/modules/distributors/register.php`.
