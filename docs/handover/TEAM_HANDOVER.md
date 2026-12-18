# Team Handover & Recommended Integration Sequence

Branch: `integration/complete-website-stabilization`

## 1. Module Ownership & Change Mapping

### Shared Core & Database (Team G + Cross-Team Coordinated)
- `database/schema.sql`, `database/migrations/001_commission_cancelled_pending_and_rules.sql`, `002_public_support_system.sql`, `003_central_email_outbox_and_indexes.sql`
- `includes/commission/CommissionCalculator.php`, `includes/commission/CommissionService.php` (20% Vendor / 10% Distributor, non-stacking, trigger-aligned `commission_key`, renewal/refund guards)
- `includes/cards/CardProvisioner.php` (`+30d` activation, `+1y-1d` expiry, `verification_token`)
- `includes/referral/ReferralTracker.php` (session-persisted referral attribution supporting hyphen/underscore codes)
- `includes/email/EmailService.php`, `cron/process_email_outbox.php` (`support.aaplasarthi@gmail.com` vs `aaplasarthi@gmail.com` vs user transactional emails)
- `includes/header.php`, `includes/footer.php` (`$GLOBALS['asLinks']` sharing, Support & ASP login links)
- `assets/uploads/.htaccess`, `storage/.htaccess`, `.htaccess`, `sw.js`

### Team A (Frontend, Navigation & Shared Layout)
- Shared header/footer link fixes (`includes/header.php`, `includes/footer.php`) and PWA service worker cache exclusions (`sw.js`).

### Team B (Cards, Registrations & Member Portal)
- `modules/cards/includes/paid_dates.php`, `modules/cards/includes/card_payments.php` (`+30d` activation, `paid_state()`, full refund commission reversal)
- `modules/cards/includes/discount_transactions.php` (safe `SHOW TABLES LIKE`, central ENUM compatibility, non-bypassing member confirmation)
- `modules/cards/paid_card.php` (bilingual English front + Marathi back with `Noto Sans Devanagari`, QR verify link, PDF download)
- `modules/cards/samples/card_samples.php` (4-side Health & Gold card samples)
- `modules/cards/register.php`, `process_registration.php` (`ReferralTracker` integration), `modules/cards/tests/payments.php`

### Team C (Authorised Service Providers)
- `modules/asp/login.php`, `modules/asp/logout.php`, `modules/asp/dashboard.php`
- `modules/asp/includes/bootstrap.php` (`function_exists('e')` guard), `modules/asp/includes/asp_lib.php` (RBAC `asp` role provisioning on approval, `users.status = 'blocked'` on suspension)

### Team D (Discount Matching & Verification)
- `modules/discounts/` (merged and verified against `discount_purchases` / `discount_transactions` triggers and `uk_discount_purchase_entry_mode`)

### Team E (Distributors)
- `modules/distributors/includes/distributor_lib.php` (payment-level renewal exclusion preserving original registration revenue)
- `modules/distributors/tests/main_schema_compat_test.php`, `modules/distributors/tests/run_tests.php`

### Team F (Authorised Vendors)
- `modules/vendors/dashboard.php` (Customer Referral URL widget + Copy Link + WhatsApp Share controls)
- `modules/vendors/commission_helper.php` (cross-path duplicate guard across `payment` and `member_registration` source types)

### Team G (Admin, Support & Email Outbox)
- `modules/support/index.php`, `submit.php`, `confirmation.php` (2-field public support form, 7 initial categories)
- `modules/admin/support.php`, `modules/admin/includes/layout_lib.php` (Admin Support queue + expandable categories + sidebar link)

## 2. Recommended Merge Order
1. **Team G / Central Schema & Shared Core first:** `database/schema.sql`, `database/migrations/001..003`, `includes/commission/*`, `includes/email/*`, `includes/cards/CardProvisioner.php`, `includes/referral/ReferralTracker.php`, `cron/process_email_outbox.php`, `.htaccess` hardening.
2. **Team A (Header/Footer/PWA):** `includes/header.php`, `includes/footer.php`, `sw.js`.
3. **Team C (ASP Auth & RBAC):** `modules/asp/*` (required before Team D ASP discount submissions).
4. **Team D (Discounts):** `modules/discounts/*`.
5. **Team B (Cards & Payments):** `modules/cards/*` (depends on `CommissionService`, `CardProvisioner`, `ReferralTracker`, and Team D schema).
6. **Team E & Team F (Distributors & Vendors):** `modules/distributors/*`, `modules/vendors/*` (depend on central `CommissionService` & `ReferralTracker`).
7. **Support & Verification Suites:** `modules/support/*`, `modules/admin/support.php`, `tests/*`.
