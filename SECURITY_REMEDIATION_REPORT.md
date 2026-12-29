# Aapla Sarthi — Security Remediation Report

**Date:** 2026-12-29
**Branch:** `security/comprehensive-security-remediation` (`HEAD` commit `1371c9042e4a6acba59cb1cdb2ae062e24b46837`)
**Assessment Baseline:** Aapla Sarthi Independent Security Assessment dated 26 December 2026 (commit `fe3b7428cf8e61e86681352a0d96886f4649b785`; `origin/main` is at `1371c9042e4a6acba59cb1cdb2ae062e24b46837`)
**Runtime Verified:** PHP `8.2.37` (CLI & built-in HTTP server), `10.4.32-MariaDB` (isolated disposable `*_test` DBs)

---

## 1. Executive Summary

Comprehensive security remediation, functional defect resolution, active session revocation (`NEW-SEC-01`), payment/activation integrity hardening (`NEW-SEC-02`), owner-approved Vendor-only commission alignment (`FUNC-02`), and centralized security monitoring (`MON-01`–`MON-06`) were implemented across the Aapla Sarthi PHP/MariaDB codebase without redesigning the application or removing existing role workflows (Admin, Distributor, Authorised Vendor, Member, ASP).

Key outcomes:
- **Immediate Session Revocation (`NEW-SEC-01` — Verified Fixed Locally):** Member suspension in `modules/admin/registrations.php` now transactionally updates `members.status = 'blocked'`, syncs `users.status = 'blocked'`, revokes all active rows in `login_instances`, and records revocation counts in `audit_logs` and `system_logs`. `is_logged_in()` in `config/auth.php` now validates both `users.status` and live role-profile eligibility (`enforce_active_session_eligibility()`) on every protected request across Member Dashboard, Receipts, Notifications, Photo Controller, and Discount routes, failing closed with `Cache-Control: no-store, private` and JSON `401` on XHR/JSON requests.
- **Payment & Activation Integrity (`NEW-SEC-02` — Fixed & Verified Locally per Owner Option B):** Verified Razorpay signature, server-side API capture, amount/currency matching, and `FOR UPDATE` transactional locks remain enforced across `modules/cards/`. Admin `create_user` / `update_roles` in `modules/admin/users.php` blocks bare `member` accounts without a verified `members` profile/registration (`FUNC-04`). Per explicit owner approval of **Option B (Independent Admin Cash Verification)**, Vendor `cash` submissions in `modules/vendors/register_customer.php` stay `status='pending'`, `verification_status='unverified'` with pending `members`/`member_cards` and zero commission; Vendor self-verification (`update_payment_status`) and forged Razorpay bypasses are rejected; and `modules/admin/payments.php` (`admin_approve_cash_payment()`) atomically verifies cash payments with Admin ID/timestamp, activates Member + Card, issues Vendor-only commission idempotently, and prevents replay/concurrent double-approvals.
- **Functional Defects (`FUNC-01`..`FUNC-04`):** Restored `'diagnostic'` plan support (`FUNC-01`), eliminated duplicate `approved_discount_admin_write_evidence()` declaration fatal (`FUNC-03`), implemented owner-approved **Option B (Vendor-Only Commission)** and **Prospective-Only** historical preservation across `modules/cards/includes/card_payments.php`, `modules/distributors/includes/CommissionCalculator.php`, and `modules/vendors/commission_helper.php` (`FUNC-02`), and blocked orphaned Admin member creation (`FUNC-04`).
- **Assessment Findings (`VULN-01`..`VULN-15`, `POT-01`):** Remediated account-status/duplicate-check enumerations, replaced session-bypassable and single-dimension throttles with persistent multi-dimensional progressive throttling (`auth_rate_limit_check/hit/reset`), enforced CSPRNG OTP 2-factor public membership verification (`verify.php`), moved Member photo uploads out of public assets with deny-all `.htaccess` and authenticated controllers (`modules/cards/photo.php`, `modules/vendors/customer_photo.php`), hardened canonical URL resolution (`app_canonical_url()`), unified spreadsheet formula sanitization (`sanitize_csv_cell()`), excluded SQL/test/backup artifacts from `.github/workflows/deploy.yml`, suppressed `X-Powered-By`, added conditional HSTS, and added CLI guards to `modules/distributors/tests/run_tests.php`.
- **Untracked User Work Preserved:** `modules/discounts/storage/pdo_evidence.php.before-receipt-patch.bak` and all ASP Member Discount Entry work remain untouched and verified passing.

---

## 2. Repository Baseline & Environment Notes

- Working repository: `C:\xampp1\htdocs\aapla-sarthi-git`
- Current branch: `security/comprehensive-security-remediation` (`HEAD` at `1371c90`, synchronized with `origin/main`, 2 commits ahead of assessment baseline `fe3b742`)
- Preserved `.gitignore`d / untracked files: `.env`, `modules/discounts/storage/pdo_evidence.php.before-receipt-patch.bak`.

---

## 3. Architecture & Central Authentication Flow

| Component | File | Security Role |
|---|---|---|
| Canonical config & proxy IP | `config/app.php` | `trusted_client_ip()`, `is_trusted_proxy_request()`, `is_allowed_app_host()`, `app_canonical_url()` |
| Security headers, CSRF, CSV | `config/security.php` | `apply_security_headers()`, `start_secure_session()`, `require_valid_csrf()`, `sanitize_csv_cell()`, `e()` |
| DB connector | `config/db.php` | Single `PDO` connector with `ATTR_EMULATE_PREPARES => false` |
| Central auth, RBAC, throttling, monitoring | `config/auth.php` | `enforce_active_session_eligibility()`, `is_logged_in()`, `require_role()`, `auth_rate_limit_*()`, `security_log_event()`, `security_correlation_id()` |

---

## 4. Detailed Analysis of `NEW-SEC-01` (Active Session Revocation)

**Root Cause:** `modules/admin/registrations.php` updated `members.status = 'blocked'` without updating `users.status` or calling `revoke_all_user_login_instances()`. Meanwhile `config/auth.php` `is_logged_in()` only queried `users.status = 'active'` and `roles.is_active = 1`, ignoring `members.status`.
**CWE Mapping:** CWE-613 (Insufficient Session Expiration) & CWE-284 (Improper Access Control).
**Implemented Fix:**
1. Added `enforce_active_session_eligibility(PDO $pdo, int $userId, string $role)` in `config/auth.php` checking BOTH `users.status = 'active'`/`user_roles` AND `resolve_role_profile_for_login()` + `check_account_eligibility()` on every protected request.
2. Updated `is_logged_in()` in `config/auth.php` to revoke the active `login_instance_id`, unset `$_SESSION['auth_user']`, regenerate anonymous session ID, store a safe non-PII suspension notice (`take_auth_revoked_notice()`), and log `session_revoked_access_denied` / `session_ineligible_terminated` to `system_logs`.
3. Updated `require_login()` and `deny_unauthorized_access()` in `config/auth.php` to emit `Cache-Control: no-store, private` & `Pragma: no-cache`, and return HTTP `401`/`403` JSON directly on `Accept: application/json` or `XMLHttpRequest` requests.
4. Updated `modules/admin/registrations.php` (`suspend` & `activate` for `members`) to transactionally sync `users.status`, count active `login_instances`, fail-closed if `revoke_all_user_login_instances()` fails, block reactivation of `rejected` accounts, and log suspension reason + revoked session count.
5. Updated `modules/admin/users.php` (`update_status`) to also sync `members.status = 'blocked'` when blocking a member user.

---

## 5. Detailed Analysis of `NEW-SEC-02` (Payment & Activation Integrity)

| Creation / Activation Path | Payment Required? | Verification Mechanism | Authorised Actor | Status Transition & Controls |
|---|---|---|---|---|
| Public Self Registration (`modules/cards/process_registration.php`) | Yes for Health (`₹50`–`₹200`) / Gold (`₹299`); No for Diagnostic (`₹0`) | Razorpay Checkout HMAC + Server API fetch (`cards_settle()`), or Razorpay Webhook HMAC | Customer + Server Gateway | Starts `pending`/`unverified`. Paid card activates only after `status='successful' AND verification_status='verified'`. |
| Recovery / Late Checkout (`modules/cards/includes/checkout.php`, `recovery.php`) | Yes | Razorpay Server API check (`cards_review_orders()`) | Customer with password-verified recovery handle | Cannot mint active card or open `auth_user` dashboard session until verified payment + approval. |
| Vendor-Assisted Customer Registration (`modules/vendors/register_customer.php`) | Yes (`Health`/`Gold`) | Razorpay Gateway API (`viaGateway`) OR pending `vendor_cash` verified by Admin (`modules/admin/payments.php`) | Approved & Active Vendor submits; Authorized Admin verifies cash | Atomically creates pending `members`, `member_registrations`, and `member_cards` (`H`/`G`). Cash submissions start `status='pending'`, `verification_status='unverified'` with `0` commission; Vendor self-verification (`update_payment_status`) and forged Razorpay cash overrides are blocked (`vendor_cash_self_verify_denied`). Independent Admin `approve_cash` activates Member + Card and records Vendor-only commission idempotently (`admin_approve_cash_payment()`). |
| Admin User Management (`modules/admin/users.php`) | Blocked for incomplete members | Enforces Member profile/registration workflow | Admin (`require_admin()`) | Bare `create_user` / `update_roles` for `'member'` rejected (`FUNC-04` + `NEW-SEC-02`). |
| Direct Database-Owner Access | Out-of-scope privilege boundary | MySQL/MariaDB server grants & credential isolation | DBA / Hosting Owner | Application uses least-privilege credentials; DBA direct SQL edits cannot be blocked by PHP code alone. |

---

## 6. Owner-Approved Policy Resolutions & Remaining Operational Decisions

1. **`FUNC-02` Commission Policy — Implemented & Verified Locally (Option B: Vendor-Only; Prospective-Only):**
   - **Approved Policy:** Whenever a Member registration has an associated Vendor (`vendor_id > 0`), commission is awarded strictly to the Vendor (`0%` to Distributor, including any parent `vendors.distributor_id`); direct Distributor referrals (`vendor_id IS NULL`) and direct `vendor_registration` onboarding commissions remain unchanged. Applied **prospective-only**—all historical `commission_ledger` entries remain intact without deletes, reversals, backfills, or status edits.
   - **Implemented Changes:**
     - `modules/cards/includes/card_payments.php` (`cards_register_paid()`, `cards_resolve_purchase_plan()`): Skips the `'distributor'` loop whenever `$card['vendor_id'] > 0`, supports `resort_gold` / `beauty_gold` rates (10% Vendor when Vendor associated; 20% Distributor when Distributor-only) and optional `calculated_by`, and enforces cross-writer duplicate checks across both `source_payment_id` and `source_registration_id`.
     - `modules/distributors/includes/CommissionCalculator.php` (`isDistributorEligibleRegistration()`): Excludes Distributor member commission whenever `$vendorId > 0` or embedded `$payment['vendor_id'] > 0`, while preserving direct member referrals and `vendor_registration` onboarding.
     - `modules/vendors/commission_helper.php` (`calculate_vendor_commission_amount()`, `record_vendor_registration_commission()`): Standardized on half-up integer-paise calculation (`calculate_commission_amount_decimal()`), added `resort_gold`/`beauty_gold` 10% support, and deduplicated across both `vendor:<id>:member_registration:<rid>` and `vendor:<id>:payment:<pid>` / `p.registration_id`.
     - `modules/cards/includes/paid_dates.php` & `bootstrap.php`: Shared `cards_table_has_column()` cleanly so Admin-invoked settlements populate `calculated_by` and optional card columns without duplicating helpers.
2. **`NEW-SEC-02` Vendor Cash Verification — Implemented & Verified Locally (Option B: Independent Admin Verification):**
   - **Approved Policy:** Approved Vendors can submit walk-in `cash` registrations, which remain `gateway='vendor_cash'`, `payment_method='cash'`, `status='pending'`, `verification_status='unverified'` with `pending` Member/Card status and `0` commission until independently verified by an authorized Admin.
   - **Implemented Changes:**
     - `modules/vendors/register_customer.php`: Preserves atomic pending creation (`submit_customer_reg`), blocks Vendor cash self-verification in `update_payment_status`, `vp_settle_registration_payment()`, and `verify_razorpay_payment` (`vendor_cash_self_verify_denied`), removes the Vendor self-confirm button, and shows `"Awaiting Admin Verification"`.
     - `modules/admin/includes/payments_lib.php` & `modules/admin/payments.php`: Added `?tab=cash_pending` queue and atomic transactional `admin_approve_cash_payment(PDO $pdo, int $paymentId, int $adminUserId)` (`FOR UPDATE` locks, `cards_register_paid()` Vendor-only credit, `members.status='active'`, `member_registrations.status='successful'`, `cards_issue_receipt()`, `audit_logs`, `system_logs`, plus `Verified by Admin` detail attribution and duplicate/concurrent lock protection). `modules/cards/includes/receipts.php` accepts both `'vendor_cash'` and `'Cash-Vendor'`.
3. **Synthetic Artifact Cleanup — Owner Decision: No Cleanup:**
   - All 8 synthetic `.png` files (`storage/private_docs/members/test_mem_a_*.png`, `storage/vendor_member_photos/cust_1_test_*.png`) and `modules/distributors/mail_dev.log` were left completely untouched per owner approval.
4. **`FUNC-04` Admin Member Creation Scope (Optional Future Enhancement):**
   - `modules/admin/users.php` refuses creating bare `'member'` logins without a `members` profile and directs Admins to Self/Diagnostic/Vendor Registration workflows. No further code change needed unless the owner later defines an explicit complimentary Admin onboarding flow with full KYC and audit rules.
