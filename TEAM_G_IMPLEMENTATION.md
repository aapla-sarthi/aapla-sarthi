# Aapla Sarthi – Team G Implementation Guide

## 1. Commission System (Vendor 20% / Distributor 10%)

### Configuration & Single Source of Truth
- **Database rules:** `commission_rules` in `database/schema.sql`, seeded idempotently by `database/seed.sql`:
  - `vendor` + `member_registration`: **20.00%** (`effective_from = '2025-01-01'`)
  - `distributor` + `member_registration`: **10.00%** (`effective_from = '2025-01-01'`)
  - `distributor` + `vendor_registration`: **10.00%** (`effective_from = '2025-01-01'`)
- **Application helpers (`config/app.php`):**
  - `AAPLA_VENDOR_COMMISSION_PERCENT` (`20.00`)
  - `AAPLA_DISTRIBUTOR_COMMISSION_PERCENT` (`10.00`)
  - `resolve_active_commission_rule(PDO $pdo, string $recipientType, string $transactionType = 'member_registration', ?string $asOfDate = null): array`
  - `calculate_commission_amount_decimal(string|int|float $amount, float $percent): array` — uses integer-paise half-up arithmetic (`intdiv(($basePaise * $rateBps) + 5000, 10000)`) to avoid floating-point drift.

### Calculation Flow & Preservation
- **Team B (`modules/cards/includes/card_payments.php` -> `cards_register_paid()`):** Queries `resolve_active_commission_rule()` and computes amounts with `calculate_commission_amount_decimal()`, preventing duplicate ledger entries via `WHERE recipient_type = ? AND (source_payment_id = ? OR source_registration_id = ?)`.
- **Team E (`modules/distributors/includes/distributor_lib.php` & `CommissionCalculator.php`):** Queries active `commission_rules` (falling back to 10% Distributor / 20% Vendor) and computes commissions in basis points/paise.
- **Team F (`modules/vendors/commission_helper.php`):** Delegates `get_active_vendor_commission_rule()` and `calculate_vendor_commission_amount()` to the shared helpers in `config/app.php`.
- **Admin Reports (`modules/admin/commissions.php` & `modules/admin/includes/commissions_lib.php`):** Uses `commission_by_rate()` backed by `calculate_commission_amount_decimal()`, displays stored historical ledger rows (`commission_percent`, `commission_amount`, `paid_amount`, `pending_amount`) without altering past transactions, and locks editing `%`/`effective_from` on rules already referenced by `commission_ledger`.

> **Unresolved Policy Note:** When a member registration carries *both* `vendor_id` and `distributor_id`, Team B's existing card test contract expects both Vendor (20%) and Distributor (10%) commission entries, whereas Team E's distributor test suite excludes Distributor commission when `vendor_id IS NOT NULL`. Both contracts remain intact pending project-lead confirmation.

---

## 2. Public & Member Support Backend

### Database Schema (`database/schema.sql` & `database/seed.sql`)
- **`support_categories`**:
  - Columns: `id`, `name` (UNIQUE), `is_active`, `display_order`, `created_at`, `updated_at`.
  - Seeded idempotently (`INSERT IGNORE`) with all 8 initial categories: `Home Diagnosis`, `Medical Store`, `Hospital`, `Doctor / Clinic`, `Diagnostic Centre`, `Resort`, `Beauty Parlour`, `Other Support Categories`.
- **`support_requests`**:
  - Columns: `id`, `request_reference` (`SUP-YYYYMMDD-XXXXXXXX`, UNIQUE), `id_card_number`, `category_id` (`FOREIGN KEY REFERENCES support_categories(id) ON DELETE RESTRICT`), `category_name_snapshot`, `member_card_id` (nullable FK to `member_cards.id`), `card_verification_state` (`verified_active | verified_inactive | unverified_public`), `status` (`pending | in_progress | resolved | rejected`), `email_status` (`pending | sent | failed`), `email_log_id` (nullable FK to `email_logs.id`), `submitted_at`, `status_updated_at`, `status_updated_by`, `created_at`, `updated_at`.
  - No mandatory user FK and no extraneous PII fields (`full_name`, `email`, `phone`, `address`, `message`, `date_of_birth`, passwords, or tokens are never stored).

### Backend API & Validation (`modules/support/`)
- **`modules/support/includes/support_lib.php`**:
  - `support_get_active_categories(PDO $pdo)` returns only `is_active = 1` categories ordered by `display_order, name`.
  - `support_validate_card_number_format(string $raw)` trims, normalizes uppercase, rejects malformed strings (`4..40` alphanumeric/hyphen chars), and classifies Team B `H-` (Health) / `G-` (Gold) series or public card IDs.
  - `support_lookup_card_status(PDO $pdo, string $normalized)` records internal `verified_active` / `verified_inactive` / `unverified_public` status against `member_cards` without rejecting unverified public submissions and without exposing any personal details or account existence hints to the public caller.
  - `support_submit_request(PDO $pdo, string $rawCardNumber, int $categoryId)` prevents rapid duplicate submissions (5-minute window), inserts the `Pending` request in a transaction + writes `audit_logs`, then dispatches an HTML + plain-text email strictly to `SUPPORT_EMAIL` (`support.aaplasarthi@gmail.com`). SMTP failures are logged in `email_logs` and recorded on `support_requests.email_status = 'failed'` without losing the saved support request.
- **`modules/support/categories.php`**: `GET` JSON endpoint for Team A's public Support dropdown (`?include_csrf=1` optionally provides `csrf_token`).
- **`modules/support/submit.php`**: `POST` backend handler accepting **only** `id_card_number` and `category_id` (supports both PRG form POST and JSON AJAX), enforced with `require_valid_csrf()` and a 5-requests-per-5-minutes session rate limiter.

### Admin Support Management (`modules/admin/`)
- **`modules/admin/support.php`**: Admin-only (`require_admin()` / `require_role(['admin'])`) list, filter (category, status, email status, search by reference or card number), pagination, detail view with `email_logs` link, and audited status transitions (`in_progress`, `resolved`, `rejected`).
- **`modules/admin/support_categories.php`**: Admin-only category creation (duplicate-checked), display-order editing, and safe `Activate` / `Deactivate` toggles (`ON DELETE RESTRICT` ensures historical requests keep their category snapshot intact).

---

## 3. Centralized Email Routing & SMTP Configuration

### Destination Routing (`config/mail.php`)
- `GENERAL_EMAIL` (`AAPLA_GENERAL_EMAIL`): defaults strictly to **`aaplasarthi@gmail.com`** (registration, password resets, notifications, vendor/general admin emails).
- `SUPPORT_EMAIL` (`AAPLA_SUPPORT_EMAIL`): defaults strictly to **`support.aaplasarthi@gmail.com`** (public/member support request alerts).
- `mail_recipient_for_purpose(string $purpose = 'general'): string` enforces trusted server-side selection; forms cannot supply arbitrary recipient addresses.

### Environment Variables (`.env.example`)
Administrators must configure real secrets in `.env` on staging/production (never commit `.env`):
- `SMTP_HOST` (e.g. `smtp.gmail.com`)
- `SMTP_PORT` (e.g. `587` for TLS or `465` for SSL)
- `SMTP_USERNAME`
- `SMTP_PASSWORD` (Gmail App Password when using Gmail SMTP)
- `SMTP_ENCRYPTION` (`tls` | `ssl` | `none`)
- `SMTP_FROM_EMAIL`
- `SMTP_FROM_NAME`
- `GENERAL_EMAIL=aaplasarthi@gmail.com`
- `SUPPORT_EMAIL=support.aaplasarthi@gmail.com`

*(Legacy `MAIL_*` keys remain supported as fallbacks for backward compatibility.)*

---

## 4. Team Dependencies & Coordination
- **Team A (Public Support UI):** Render a form with strictly two user inputs (`id_card_number` text field and `category_id` `<select>` loaded via `support_get_active_categories($pdo)` or `GET modules/support/categories.php?include_csrf=1`) and POST with `csrf_token` to `modules/support/submit.php`.
- **Operations / Admin:** Populate `.env` with valid SMTP credentials and import/apply the updated `database/schema.sql` and idempotent `database/seed.sql` to staging/production MySQL before live email testing.
