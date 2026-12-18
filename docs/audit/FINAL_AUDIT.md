# Aapla Sarthi — Final Integration Audit (`integration/complete-website-stabilization`)

## Summary of Fixes Implemented
1. **Central Commission Engine (`includes/commission/`):** Fixed Team B's 100× commission underpayment bug (`intdiv($card['paise'] * $percent, 10000) / 100` in `modules/cards/includes/card_payments.php`), enforced non-stacking (`vendor` 20% vs direct `distributor` 10%), and resolved `commission_rules` from DB.
2. **Database Migrations (`database/migrations/001..003` & `schema.sql`):** Fixed `chk_commission_amounts` & triggers so `cancelled` / `reversed` commissions have `pending_amount = 0.00`; added `support_categories`, `support_requests`, `email_outbox`, and `schema_migrations`.
3. **Navigation & Routing (`includes/header.php`, `includes/footer.php`):** Fixed `dist_reg` (`register.php`), `member_login`, `dist_login`, `asp_login`, and added `support`.
4. **Referral Persistence (`includes/referral/ReferralTracker.php`):** Added 30-day session-backed `?ref=VEN*` / `?ref=DIS*` attribution across `modules/cards/register.php` & `process_registration.php`.
5. **Vendor-Assisted Card Provisioning (`includes/cards/CardProvisioner.php`):** Wired `modules/vendors/register_customer.php` to provision `member_cards` with `+30d` activation & `+1y - 1d` expiry on verified payment.
6. **Public Support System (`modules/support/` & `modules/admin/support.php`):** Built 2-field public form (`ID Card Number` + `Type of Support Required`), 7 DB-managed categories, `SUP-YYYY-XXXXXX` references, and `support.aaplasarthi@gmail.com` outbox routing.
7. **Health & Gold Card Samples (`modules/cards/samples/card_samples.php`):** Built ID-1 (`85.60mm × 53.98mm`) English Front + Marathi Devanagari Back samples with print/PDF support.
8. **Security Hardening:** Added `.htaccess` rules at root, `config/`, `database/`, and `storage/` to block direct HTTP access to `.env` and `.sql` files; updated `sw.js` exclusions and `README.md` (`10%` Distributor / `20%` Vendor); added `.github/workflows/ci.yml`.

## Remaining External Dependencies
* `MySQL80` is currently `Stopped` after the system restart, so DB integration tests (`main_schema_compat_test.php`, `modules/cards/tests/payments.php`) and live HTTP form/DB E2E flows need to be run once `MySQL80` is started as Administrator.
* Production `.env` SMTP credentials, live Razorpay keys/webhooks, and recorded EN/HI/MR tutorial video files must be supplied before production launch.
