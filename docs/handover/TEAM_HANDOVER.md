# Team Handover & Recommended Integration Sequence

Branch: `integration/complete-website-stabilization`

## 1. Module Ownership & Change Mapping
- **Shared Core & DB (Team G + Coordinated):** `database/schema.sql`, `database/migrations/001..003`, `config/db.php`, `includes/commission/{CommissionCalculator,CommissionService}.php`, `includes/cards/CardProvisioner.php`, `includes/referral/ReferralTracker.php`, `includes/email/EmailService.php`, `cron/process_email_outbox.php`, `assets/uploads/.htaccess`, `storage/.htaccess`, `.htaccess`, `sw.js`.
- **Team A:** `includes/header.php`, `includes/footer.php` (`$GLOBALS['asLinks']`, Support & ASP links).
- **Team B:** `modules/cards/{process_registration,paid_card,register}.php`, `modules/cards/includes/{paid_dates,card_payments,discount_transactions}.php`, `modules/cards/samples/card_samples.php`, `modules/cards/tests/payments.php`.
- **Team C:** `modules/asp/{login,logout,dashboard}.php`, `modules/asp/includes/{bootstrap,asp_lib}.php`.
- **Team D:** `modules/discounts/` (authoritative dual-entry matching workflow).
- **Team E:** `modules/distributors/includes/distributor_lib.php`, `modules/distributors/tests/{run_tests,main_schema_compat_test}.php`.
- **Team F:** `modules/vendors/dashboard.php` (referral URL + Copy/WhatsApp share), `modules/vendors/commission_helper.php` (cross-path duplicate guard).
- **Team G (Support & Admin):** `modules/support/{index,submit,confirmation}.php`, `modules/admin/support.php`, `modules/admin/includes/layout_lib.php`.
- **Verification & Benchmarks:** `tests/unit/run_all.php`, `tests/integration/{phase2_gates_test,phase3_verification_test,refund_edge_cases_test}.php`, `tests/performance/{concurrent_benchmark,db_concurrent_registration_test}.php`, `tests/performance/http_registration_load_test.py`.

## 2. Recommended Merge Order
1. Central Schema, Migrations (`001..003`), `config/db.php`, Shared Services (`Commission*`, `EmailService`, `CardProvisioner`, `ReferralTracker`), `.htaccess` & `cron/process_email_outbox.php`.
2. Team A (`includes/header.php`, `includes/footer.php`, `sw.js`).
3. Team C (`modules/asp/*`) → Team D (`modules/discounts/*`).
4. Team B (`modules/cards/*`).
5. Team E (`modules/distributors/*`) & Team F (`modules/vendors/*`).
6. Support (`modules/support/*`, `modules/admin/support.php`) & `tests/*`.

## 3. Proposed Integration PR Description
- **Title:** `Stabilize Aapla Sarthi platform: 20%/10% commission engine, bilingual cards, ASP RBAC, public support & 300-user concurrency fixes`
- **Summary:** Integrates Teams A–G on `database/schema.sql` + migrations `001`–`003`; enforces 20% Vendor / 10% Distributor non-stacking commissions with idempotent trigger-aligned keys and full-refund reversals; restores `+30d` activation and Marathi-back dynamic cards; wires ASP RBAC login/dashboard and Team D discount matching; adds 2-field Public Support + async email outbox; eliminates `process_registration.php` InnoDB gap-lock deadlocks and `password_hash` transaction blocking (verified `300/300` simultaneous HTTP registrations).
