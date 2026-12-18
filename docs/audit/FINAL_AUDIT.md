# Final Audit — Release Candidate (`integration/complete-website-stabilization`)

## 1. Confirmed Defects Resolved Across Phases 2–4
1. **300-User Registration Concurrency & Deadlocks ([process_registration.php](../../modules/cards/process_registration.php), [db.php](../../config/db.php)):**
   - Moved `password_hash()` (~113.5 ms) and metadata/role queries outside `$pdo->beginTransaction()`.
   - Removed full-table `LOWER(email) ... FOR UPDATE` and brand-new-user `members.user_id ... FOR UPDATE` gap locks that caused InnoDB `1213` deadlocks.
   - Added 4-attempt deadlock retry (`SQLSTATE 40001 / 1213`) and bounded 3-attempt transient connection retry (`1040`/`2002`).
2. **Commission Idempotency & Cross-Path Safety ([CommissionService.php](../../includes/commission/CommissionService.php), [commission_helper.php](../../modules/vendors/commission_helper.php), [card_payments.php](../../modules/cards/includes/card_payments.php)):**
   - Aligned `CommissionService` `commission_key` with `trg_commission_ledger_before_insert` (`registration_id`) and checked `source_type IN ('payment', 'member_registration')` across both engines.
   - Added internal renewal/refund guards in `CommissionService` and full-refund reversal of unpaid commissions in `cards_record_refund()` (preserving settled `paid_amount > 0` and partial refunds for Admin review).
3. **Bilingual Card & Date Policy ([paid_card.php](../../modules/cards/paid_card.php), [paid_dates.php](../../modules/cards/includes/paid_dates.php), [CardProvisioner.php](../../includes/cards/CardProvisioner.php)):**
   - Restored `+30 days` activation and `+1 year - 1 day` expiry, fixed `CardProvisioner` columns, and updated `paid_card.php` with Marathi back (`हे विमा कार्ड नाही`), `Noto Sans Devanagari`, `Verify QR`, and PDF download.
4. **ASP Auth, Discount Workflow, Support & Navigation:**
   - Fixed `modules/asp/login.php` (`current_user_id()`), `dashboard.php` (removed `business_subcategories` join), `bootstrap.php` (`e()` guard), `modules/cards/includes/discount_transactions.php` (safe `SHOW TABLES` + ENUM check), `modules/admin/support.php` (`$pageTitle`/`$active` + sidebar link), `ReferralTracker.php` (underscore codes), `modules/vendors/dashboard.php` (referral URL + Copy/WhatsApp controls), `includes/header.php`/`footer.php` (`$GLOBALS['asLinks']`), `cron/process_email_outbox.php`, and `assets/uploads/.htaccess`.

## 2. Documented Business Policy Boundaries
- **Non-Stacking Commission:** Vendor-referred member registrations credit the Vendor (`20%`) only; direct Distributor referrals (no Vendor) credit the Distributor (`10%`).
- **Refunds After Payout / Partial Refunds:** Historical `paid_amount > 0` and partial refunds are preserved without silent deductions; exceptional clawbacks are handled by Admin per client policy.
