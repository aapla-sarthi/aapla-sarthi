# Aapla Sarthi — Baseline Audit (`integration/complete-website-stabilization`)

**Audit Date:** 2026-12-18  
**Base Commit (`origin/main`):** `9856c71`  
**Integrated Branches:** `origin/team-e` (`b376894`), `origin/team-b` (`47b7e30`), `origin/team-d` (`7aaff01`), `origin/team-f` (`a957a6a`)  
**PHP Syntax Lint Baseline:** 244 PHP files linted, 0 syntax errors.

---

## 1. Branch & Ownership Status

| Team | Scope | Branch Status vs `origin/main` (`9856c71`) | Integration Action |
| :--- | :--- | :--- | :--- |
| **Team A** | Home, Header/Footer, i18n, Ads | Merged via PR #6, #10, #17, #20, #22 (`team-a` at `024deb9`) | Included in `main` |
| **Team B** | Cards, Member Reg, Payments, Renewals | `+5 / -20` (`47b7e30` — discount confirmation & visit logging) | Merged into integration branch |
| **Team C** | ASP Application, Directory, Admin | Merged via PR #8, #9, #15 (`team-c` at `5aba2dd`) | Included in `main` |
| **Team D** | Discount Matching & Discrepancies | `+17 / -40` (`7aaff01` — full `modules/discounts/`) | Merged into integration branch |
| **Team E** | Distributor Module (10% Comm, KYC, Ledger) | `+1 / -2` (`b376894` — `password_resets`, mailer, videos, ad tracking) | Merged into integration branch |
| **Team F** | Vendor Reg, Dashboard, Offline Sync | `+19 / -2` (`a957a6a` — security, commission helper, `register_customer.php`) | Merged into integration branch |
| **Team G** | Central DB, Auth, Admin, PWA, Email | Merged via PR #25 (`864afdd`) | Included in `main` |

---

## 2. Prioritized Findings Register

| ID | Sev | Team | Affected Files | Summary & Root Cause | Fix Target |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **ISS-001** | **P0** | B / G | `modules/cards/includes/card_payments.php:202-220` | `intdiv($card['paise'] * $percent, 10000) / 100` divides by `1,000,000` instead of `10,000` (100× underpayment: ₹50 × 20% = ₹0.10 instead of ₹10.00). Also hardcodes `20`/`10`, skips `commission_rules`, and stacks Vendor+Distributor on the same payment. | Central `includes/commission/` engine using integer paise + basis points & DB `commission_rules`. |
| **ISS-002** | **P0** | G / E / F | `database/schema.sql:489-493, 864-876` | `chk_commission_amounts` and `trg_commission_ledger_before_insert/update` force `pending_amount = commission_amount - paid_amount` even when `status = 'cancelled'`, leaving cancelled commissions with non-zero `pending_amount`. | Update check constraint & triggers via migration so `cancelled` / `reversed` sets `pending_amount = 0.00`. |
| **ISS-003** | **P0** | F / B | `modules/vendors/register_customer.php` | Vendor-assisted paid registration updates `member_registrations` and `payments` without creating a `member_cards` record, preventing customers from downloading their card. | Provision `member_cards` with paid-date rules (`+30d` / `+1y-1d`) upon verified settlement. |
| **ISS-004** | **P0** | All | Root `.htaccess`, `database/`, `config/`, `storage/` | Missing `.htaccess` files in root, `database/`, `config/`, and `storage/private_docs/` allow direct HTTP download of `.env`, `schema.sql`, `seed.sql`, and private files on Apache/cPanel. | Add `.htaccess` protection + `index.php`/router guards. |
| **ISS-005** | **P1** | E | `modules/distributors/includes/distributor_lib.php:754-758` | `NOT EXISTS (SELECT 1 FROM card_renewals cr WHERE cr.registration_id = ...)` hides original registration revenue once a member later renews their card. | Classify renewals at payment/registration level (`is_renewal` / `registration_type = 'renewal'`) instead of excluding all payments tied to a renewed `registration_id`. |
| **ISS-006** | **P1** | B / E | `modules/cards/process_registration.php`, `modules/cards/register.php` | Direct Distributor referral attribution (`?ref=DIS...` or `distributor_code`) missing in Member card checkout, whereas Vendor referral link needs persistent server-side session survival across payment retries. | Implement persistent server-side referral attribution (`includes/referral/` or shared helper) for `VEN*` and `DIS*`. |
| **ISS-007** | **P1** | A / G | `includes/header.php:105`, `includes/footer.php:66-69` | `dist_reg` points to `modules/distributors/index.php` instead of `register.php`; footer `Member Login`, `Distributor Login`, and `ASP Login` all point to `modules/admin/login.php`. | Fix `$asLinks` and `$footerGroups` in `header.php` & `footer.php`, and add Support link. |
| **ISS-008** | **P1** | C / G | `modules/asp/`, `modules/admin/partner_edit.php` | Approved ASPs need unified account creation (`users` + `user_roles` role `'asp'`), ASP login, and dashboard integration with Team D's discount submission. | Wire ASP login/dashboard & Admin approval provisioning. |
| **ISS-009** | **P1** | B / D | `modules/cards/includes/discount_transactions.php`, `modules/discounts/` | Team B implemented a separate discount handler instead of calling Team D's authoritative matching/discrepancy workflow. | Delegate Team B's member discount submission/history to Team D's workflow. |
| **ISS-010** | **P1** | All | `modules/support/` (missing) | Public Support feature (exactly 2 fields: `ID Card Number` + `Type of Support Required`, DB-managed categories, routed to `support.aaplasarthi@gmail.com`) is not yet built. | Build `modules/support/` + Admin Support management + migration for `support_categories` & `support_requests`. |
| **ISS-011** | **P2** | G / All | `includes/email/`, `modules/*/mailer.php` | Email sending and templates are duplicated across `modules/cards/`, `modules/asp/`, `modules/vendors/`, `modules/distributors/`, and `config/mail.php`. | Consolidate into central `includes/email/` outbox & routing (`support.aaplasarthi@gmail.com` vs `aaplasarthi@gmail.com`). |
| **ISS-012** | **P2** | B / A | `modules/cards/includes/card_pdf_helper.php`, `assets/` | Health Card & Gold Card need polished ID-1 (`85.60mm × 53.98mm`) English Front + Marathi Back (Devanagari) samples, mobile/desktop previews, and PDF download. | Build deterministic HTML/CSS + PDF card templates with Noto Sans Devanagari support. |
| **ISS-013** | **P2** | Docs | `README.md:83,103` | Outdated `30%` Distributor commission references still appear in root `README.md`. | Update to confirmed `10%` Distributor / `20%` Vendor rates. |
| **ISS-014** | **P2** | G | `database/migrations/` (missing), `database/schema.sql` | No versioned migration/rollback runner exists for upgrading existing DBs without dropping data; `payments.registration_id` is `NOT NULL` FK to `member_registrations`. | Create `database/migrations/` with idempotent upgrade scripts & rollback docs. |
| **ISS-015** | **P2** | All | Performance & Concurrency | `SchemaAdapter` runs repeated `INFORMATION_SCHEMA` queries per request; synchronous SMTP/PDF generation can block under 200–300 concurrent registrations. | Cache schema/plan lookups, queue emails in DB outbox, ensure atomic ID generation, and benchmark with load tests. |
