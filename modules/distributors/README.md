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
| `register.php` | Public Distributor application + Aadhaar KYC & Bank/UPI | `§9.A`, `§15`, `§26` (Aadhaar-only KYC, MIME check, atomic PDO tx, consent, T&Cs, CSRF, PRG `303`) |
| `login.php` / `logout.php` | Distributor login & POST logout | `§9.A`, `§18` (5-attempt lockout, timing-safe check, role + approval check, `start_secure_session()` logout flash continuity) |
| `activate.php` / `forgot_password.php` | One-time hashed token activation & password reset | `§18` (supports `distributor_tokens` & central `password_resets`; SHA-256 single-use tokens) |
| `change_password.php` | Authenticated Distributor Change Password | `§18` (verifies current password, strong password check, invalidates open tokens, regenerates session) |
| `index.php` | Protected Distributor Dashboard & 16-col Ledger | `§9.B–E`, `§21` (7 KPIs, IST filters, IDOR scope, Team B `source_type='payment'` member join, subnav, ads) |
| `vendor_register.php` | Direct Authorised Vendor registration by approved Distributor | Client rule (Distributors register Vendors; `business_name` + role check; `vendor_registration` ads; Admin notify) |
| `tutorials.php` / `includes/tutorial_widget.php` | Help & Tutorials gallery + collapsible section guides | Client rule (`EN`/`HI`/`MR` switch, dynamic active Admin `videos` table merge, `16:9` / safe links) |
| `export.php` | Scoped CSV export of 16-column Ledger | `§9.E`, `§15` (session-bound scope + CSV formula-injection escaping) |
| `includes/layout.php` | Shared Team A header/footer integration, ads & nav | Wraps pages in `includes/header.php` / `footer.php`, `includes/ad_click.php` tracking, `Central Admin` link |
| `includes/mailer.php` | Shared notification, template & email log adapter | Resolves admin email, uses `config/mail.php` (`PHPMailer`) + `email_template()` + `email_logs` with dev-log fallback |
| `admin/approvals.php` / `admin/kyc_doc.php` | Admin RBAC/draft approvals, `DIS0001` IDs & private Aadhaar viewer | `§9.A`, `§13.A` (`FOR UPDATE` lock, `password_resets` / `distributor_tokens` issuance, templated email, `nosniff` KYC) |
| `admin/commissions.php` | Admin commission calculation & `§21` settlements | `§9.D`, `§21` (excludes `card_renewals` & Vendor-referred Members; `Pending -> Approved -> Paid / Cancelled`) |
| `includes/CommissionCalculator.php` | Pure integer-paisa math & state transitions | Zero float drift, trigger-aligned idempotency keys, renewal/vendor-member guards |
| `includes/DateRangeFilter.php` | Pure IST date-range validator & boundary resolver | Strict calendar & `start <= end` validation |
| `includes/Validation.php` | Input normalization, validation, KYC MIME check & CSV sanitization | Indian mobile, 12-digit Aadhaar, IFSC/UPI, password policy, `finfo` MIME check |
| `includes/SchemaAdapter.php` | Read-only `INFORMATION_SCHEMA` column & `ENUM` adapter | Adapts queries cleanly to central `database/schema.sql` (`rbac_tables`, `password_resets`, `videos`, `email_logs`) |
| `tests/run_tests.php` | Pure CLI unit tests (no DB needed) | Commission math, rounding, date filters, Aadhaar KYC & vendor validation |
| `tests/main_schema_compat_test.php` | Central `main` `database/schema.sql` + `config/*` test suite | RBAC, `password_resets`, `email_logs`, Admin `videos`, `DIS0001`/`DIS0003`, `blocked`, Team B `payment` ledger join, `card_renewals`/Vendor-member exclusion, IDOR, KYC `.htaccess`, `login_instances` |
| `tests/auth_security_test.php` | Live HTTP & DB central authentication regression suite | Cookie name (`aapla_sarthi_session`), legacy `dist_user`/`admin` bypass denial, revoked `login_instances` rejection, `roles.is_active = 0` checks, cross-role `403`, `change_password` session hash sync |
| `tests/integration_idor_test.php` | Draft token & integration test suite | Skips cleanly on `main` when `distributor_tokens` table is absent; central IDOR tested in `main_schema_compat_test.php` |

## Central `main` (`56fd7c0`) Integration Notes
1. **Verified working with `origin/main` (`56fd7c0`):**
   - `config/db.php` (`get_db_connection()`), `config/auth.php` + `config/security.php` (central `aapla_sarthi_session` session, `login_instances` validation, `start_secure_session()` logout flash continuity), root `index.php` -> `modules/home/index.php`, `includes/header.php` / `footer.php` (Team A shell + `.dist-subnav`), and `Central Admin` link (`../../admin/registrations.php?type=distributors`).
   - Central in-app notifications (`modules/notifications/includes/notifications_lib.php` loaded in `includes/bootstrap.php`): `notifications_safe_notify_admins()` & `notifications_safe_notify()` send bell alerts on Distributor/Vendor applications, approvals, status transitions, activation, commission recording, and payouts.
   - `users.password_hash` + `roles` + `user_roles` RBAC lookup, `distributors` (`PEND-*` -> `DISxxxx` + `blocked` suspend mapping), and single-use SHA-256 `password_resets` token activation (`admin/approvals.php` -> `activate.php`) and password recovery (`forgot_password.php`).
   - Central `config/mail.php` (`PHPMailer`) + Admin `email_template()` + `email_logs` integration in `includes/mailer.php` (with safe fallback when `website_settings` is absent or SMTP credentials remain placeholder values).
   - Dynamic active Admin `videos` table merge in `tutorials.php` / `includes/tutorial_widget.php` (filtering placeholder `watch?v=example` seed URLs), plus `includes/ad_click.php` click tracking and `sliding_interval_seconds` slider interval in `includes/layout.php` + `assets/distributors.js`.
   - `member_registrations` -> `payments` -> `commission_ledger` (including Team B `source_type = 'payment'` member join via `COALESCE(cl.member_id, mr.member_id, p.member_id)`, excluding `card_renewals` & Vendor-registered Members, with `commission_key` matching `trg_commission_ledger_before_insert`), `audit_logs`, private `.htaccess`-protected Aadhaar KYC storage + `admin/kyc_doc.php`, and `EN`/`HI`/`MR` tutorials.
2. **Remaining upstream / external items (outside `modules/distributors/`):**
   - **Central auth cleanup (`includes/header.php`, `modules/admin/login.php`, `config/security.php`):** `includes/header.php` (`L28–L29`) still checks legacy `$_SESSION['admin']` / `$_SESSION['dist_user']` (Team E no longer writes those keys and scrubs them); `modules/admin/login.php` (`L33`) still omits `r.is_active = 1` when querying `roles`; `validate_session_timeout()` (`config/security.php:153`) rotates session ID without syncing `login_instances.session_id_hash`.
   - **Team B (`modules/cards/includes/card_payments.php`, `modules/cards/register.php`):** `card_payments.php` loops `['vendor', 'distributor']` without enforcing mutual exclusion when both `vendor_id` and `distributor_id` are set on a Vendor-referred Member card; `modules/cards/register.php` collects `vendor_code` only.
   - **Central schema constraints (`database/schema.sql`):** Triggers require `SUPER` / `log_bin_trust_function_creators = 1` for restricted MySQL users; `distributors.distributor_code` & `vendors.vendor_code` remain `NOT NULL UNIQUE` (`PEND-` placeholder used); `payments` lacks direct `vendor_id`/`distributor_id`; `commission_ledger.status` lacks `'payable'` & `'reversed'` (hidden dynamically in `admin/commissions.php`).
   - **Client deliverables:** Official legal Terms & Conditions text and uploaded production MP4 video files (`videos` / `videoSrc`) are pending client sign-off.

## Testing Report (§31 — Verified Against `origin/main` `56fd7c0`)

| Feature Name | Test Scenario | Expected Result | Actual Result | Pass / Fail Status | Error Details | Correction Status |
|---|---|---|---|---|---|---|
| PHP Syntax Lint | `find modules/distributors -name '*.php' \| sort \| xargs -n1 php -l` | All PHP files parse cleanly | `30 / 30` tracked (`31 / 31` local) PHP files passed (`PHP 8.3.6`) | Pass | None | Verified after central-auth hardening |
| Unit Tests (`tests/run_tests.php`) | Commission `10%`/`20%` math, rounding, `§21` transitions, date filters, Aadhaar-only KYC, vendor validation, renewal/vendor-member guards | Exact integer math & validation rules enforced | `46 / 46` assertions passed | Pass | None | N/A |
| Central `main` Compat, Rules & IDOR (`tests/main_schema_compat_test.php`) | `database/schema.sql` + `seed.sql` + `config/*`: RBAC login (`r.is_active = 1`), `password_resets`, `email_logs`, `notifications`, Admin `videos`, `DIS0001`/`DIS0003`, `blocked`, Team B `payment` join, `card_renewals` & Vendor-member exclusion, Vendor dup/role check, IDOR, KYC `.htaccess`, `login_instances` | Full Team E lifecycle + client rules execute cleanly on `main` | `36 / 36` assertions passed | Pass | None | Added `r.is_active` & `login_instances` checks |
| Central Auth Security (`tests/auth_security_test.php`) | Live `php -S` HTTP + DB: `aapla_sarthi_session` cookie, legacy `dist_user`/`admin` denial, revoked `login_instances` rejection, `roles.is_active = 0` checks, cross-role `403`, `change_password` session hash sync, Central Admin SSO | Central auth & `login_instances` enforced with zero legacy bypasses | `17 / 17` assertions passed | Pass | None | Removed legacy fallbacks, enforced `r.is_active = 1` & session hash sync |
| Draft Token Suite (`tests/integration_idor_test.php`) | Draft `distributor_tokens` table lifecycle | Runs when `distributor_tokens` exists; skips cleanly on central `main` | Skipped (`distributor_tokens` absent in `main`); central `password_resets` & IDOR tested in `main_schema_compat_test.php` | Skip (External Schema) | No `distributor_tokens` table in `database/schema.sql` | Central `password_resets` & IDOR covered in `main_schema_compat_test.php` |
| Live HTTP E2E + Integration | `register.php` ads (`ad_click.php` + `data-ad-interval`), `approvals.php` (`Central Admin` link + `password_resets` approve -> `activate.php` -> `login.php` -> `index.php`), `forgot_password.php` reset, `logout.php` flash under `start_secure_session()`, `tutorials.php` Admin `videos` merge, `notifications` bell | PRG `303`, live DB session/email/notification/token/video/ad integration, `0` PHP warnings | All HTTP flows verified cleanly (`php -S` against `aapla_sarthi_test`) | Pass | None | Verified live across Homepage + Team E modules |
| Official T&Cs, Video MP4s & Cross-Team Fixes | Official T&Cs wording, uploaded MP4 tutorials, Team B mutual-exclusion commission guard | Live integrated flows across all modules with final client media/legal text | Pending upstream `main` & client assets | Pending External | Outside `modules/distributors/` scope | Documented for repo lead, Team B & Team G |

## Local Setup & Testing (Linux / XAMPP)
1. Install PHP 8.2+ (`php-cli`, `php-mysql`, `php-mbstring`, `php-bcmath`) and start MySQL.
2. Run unit tests (no DB required):
   ```bash
   php modules/distributors/tests/run_tests.php
   ```
3. Configure `DB_HOST`, `DB_PORT`, `DB_NAME`, and either supported username/password pair in a private environment for a disposable `*_test` database. Never put credentials in the command line or use production data.
4. Run `php modules/distributors/tests/main_schema_compat_test.php` and, if its required test schema is available, `php modules/distributors/tests/integration_idor_test.php`. These tests write test fixtures; do not point them at a shared or production database.
5. Create root `.env` from `.env.example` and fill the database settings. The distributor module uses the shared `config/db.php` connection. The ignored `modules/distributors/config.local.php` is a compatibility fallback only when no root/process `DB_*` settings are supplied; its database values are passed through the shared connector. Then start the PHP development server:
   ```bash
   php -S 127.0.0.1:8000
   ```
   Open `http://127.0.0.1:8000/modules/distributors/register.php`.
