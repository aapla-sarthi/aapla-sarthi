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
| `login.php` / `logout.php` | Distributor login & POST logout | `§9.A`, `§18` (5-attempt lockout, timing-safe check, role + approval check, session regeneration) |
| `activate.php` / `forgot_password.php` | One-time hashed token activation & password reset | `§18` (SHA-256 hashed single-use tokens; zero plaintext password emailing) |
| `change_password.php` | Authenticated Distributor Change Password | `§18` (verifies current password, strong password check, invalidates open tokens, regenerates session) |
| `index.php` | Protected Distributor Dashboard & 16-col Ledger | `§9.B–E`, `§21` (7 live KPIs, IST Daily/Weekly/Monthly/Yearly/Custom filters, IDOR-safe scope, Team A subnav, ads) |
| `vendor_register.php` | Direct Authorised Vendor registration by approved Distributor | Client rule (Distributors register Vendors; Team F `business_name` + non-vendor `users` role check; Admin notify) |
| `tutorials.php` / `includes/tutorial_widget.php` | Help & Tutorials gallery + collapsible section guides | Client rule (`EN` / `HI` / `MR` language switch + responsive `16:9` players across forms/dashboard) |
| `export.php` | Scoped CSV export of 16-column Ledger | `§9.E`, `§15` (session-bound scope + CSV formula-injection escaping) |
| `includes/layout.php` | Shared Team A header/footer integration + `.dist-subnav` | Wraps public & logged-in pages in `includes/header.php` / `footer.php` when present |
| `admin/approvals.php` / `admin/kyc_doc.php` | Admin RBAC/draft approvals, `DIS0001` IDs & private Aadhaar viewer | `§9.A`, `§13.A` (`FOR UPDATE` lock, idempotent ID, `nosniff` + `realpath`-guarded KYC viewer, audit log) |
| `admin/commissions.php` | Admin commission calculation & `§21` settlements | `§9.D`, `§21` (excludes `card_renewals` & Vendor-referred Members; `Pending -> Approved -> Paid / Cancelled`) |
| `includes/CommissionCalculator.php` | Pure integer-paisa math & state transitions | Zero float drift, trigger-aligned idempotency keys, renewal/vendor-member guards |
| `includes/DateRangeFilter.php` | Pure IST date-range validator & boundary resolver | Strict calendar & `start <= end` validation |
| `includes/Validation.php` | Input normalization, validation, KYC MIME check & CSV sanitization | Indian mobile, 12-digit Aadhaar, IFSC/UPI, password policy, `finfo` MIME check |
| `includes/SchemaAdapter.php` | Read-only `INFORMATION_SCHEMA` column & `ENUM` adapter | Adapts queries cleanly to central `database/schema.sql` (`rbac_tables`, `card_renewals`) |
| `tests/run_tests.php` | Pure CLI unit tests (no DB needed) | Commission math, rounding, date filters, Aadhaar KYC & vendor validation |
| `tests/main_schema_compat_test.php` | Central `main` `database/schema.sql` + `config/*` test suite | RBAC, `DISxxxx`, `blocked` suspend, `card_renewals` & Vendor-member exclusion, trigger key align, IDOR, KYC `.htaccess` |
| `tests/integration_idor_test.php` | Draft token & integration test suite | Skips cleanly on `main` when `distributor_tokens` table is absent; central IDOR tested in `main_schema_compat_test.php` |

## Central `main` (`15569bd`) Integration Notes
1. **Verified working with `origin/main`:** `config/db.php` (`get_db_connection()`), `includes/header.php` / `footer.php` (Team A wrapper with `.dist-subnav`), `users.password_hash` + `roles` + `user_roles` RBAC lookup in `login.php` & `admin/login.php`, `distributors` (`PEND-*` -> `DISxxxx` + `blocked` suspend mapping), `vendor_register.php` -> `vendors`, `member_registrations` -> `payments` -> `commission_ledger` (excluding `card_renewals` & Vendor-registered Members, with `commission_key` matching `trg_commission_ledger_before_insert`), `audit_logs` fallback, private `.htaccess`-protected Aadhaar KYC storage + `admin/kyc_doc.php`, and `EN`/`HI`/`MR` tutorials.
2. **Remaining central `main` / cross-team items (outside `modules/distributors/`):**
   - `database/schema.sql` triggers (lines `581–649`) require `SUPER` / `log_bin_trust_function_creators = 1` for restricted MySQL users.
   - `database/schema.sql` has no `distributor_tokens` / `password_resets` table yet, so admin approval creates a `pending` RBAC user without a one-time email activation link until Team G adds a token table.
   - `distributors.distributor_code` and `vendors.vendor_code` remain `NOT NULL UNIQUE` (Team E works around this safely with `'PEND-'` placeholders).
   - Central `payments` lacks direct `vendor_id`/`distributor_id` (requires `registration_id` -> `member_registrations`), and `commission_ledger.status` lacks `'payable'` & `'reversed'` (Team E hides unsupported states dynamically in `admin/commissions.php`).
   - Team A `includes/header.php` primary navbar does not yet list a dedicated Distributor Portal link; Team E provides `.dist-subnav` across all Distributor pages.
   - Official legal Terms & Conditions text and final MP4 video files (`videoSrc`) are pending client sign-off.

## Testing Report (§31 — Verified Against `origin/main` `15569bd`)

| Feature Name | Test Scenario | Expected Result | Actual Result | Pass / Fail Status | Error Details | Correction Status |
|---|---|---|---|---|---|---|
| PHP Syntax Lint | `find modules/distributors -name '*.php' \| xargs -n1 php -l` | All PHP files parse cleanly | `28 / 28` tracked (`29 / 29` local) PHP files passed (`PHP 8.3.6`) | Pass | None | N/A |
| Unit Tests (`tests/run_tests.php`) | Commission `10%`/`20%` math, rounding, `§21` transitions, date filters, Aadhaar-only KYC, vendor validation, renewal/vendor-member guards | Exact integer math & validation rules enforced | `46 / 46` assertions passed | Pass | None | N/A |
| Central `main` Compat, Rules & IDOR (`tests/main_schema_compat_test.php`) | `database/schema.sql` + `seed.sql` + `config/*`: RBAC login, `DIS0001`/`DIS0003`, `blocked` suspend, `change_password`, trigger-aligned `commission_key`, `card_renewals` & Vendor-member exclusion, Vendor dup/role check, IDOR isolation, MIME + `.htaccess` KYC | Full Team E lifecycle + client rules execute cleanly on `main` | `28 / 28` assertions passed | Pass | None | Fixed `commission_key`, `card_renewals`, Vendor-member filter, Team F duplicate/role checks & MIME verification |
| Draft Token Suite (`tests/integration_idor_test.php`) | Token activation & password reset flow | Runs when `distributor_tokens` exists; skips cleanly on central `main` | Skipped (`distributor_tokens` absent in `main`); cross-distributor IDOR passes in `main_schema_compat_test.php` | Skip (External Schema) | No `distributor_tokens` table in `database/schema.sql` | Central IDOR covered in `main_schema_compat_test.php` |
| Live HTTP E2E + Team A Shell | `register.php` multipart PDF & spoofed JPG rejection, `approvals.php`, unauth/admin `kyc_doc.php`, `commissions.php` exclusion, `DIS0001` dashboard + `vendor_register.php` POST, `tutorials.php`, `export.php` | PRG `303`, `.dist-subnav` + Team A shell, `200 application/pdf` with `nosniff`, `0` PHP warnings | All HTTP flows verified cleanly (`php -S` against `aapla_sarthi_test`) | Pass | None | Fixed PRG HTTP test expectations, `.dist-subnav` light-bg contrast & `admin/kyc_doc.php` |
| Official T&Cs, Video MP4s & Cross-Team Integration | Official T&Cs wording, uploaded MP4 tutorials, Team A main navbar link, central `distributor_tokens` | Live integrated flows with final client media/legal text | Pending upstream `main` & client assets | Pending External | Outside `modules/distributors/` scope | Documented for repo lead & Team G |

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
