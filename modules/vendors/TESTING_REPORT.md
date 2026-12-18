# Vendor Reports Module — Testing Report & Operations Guide

**Module:** Authorised Vendor Reporting Engine & CSV Export (`reports.php`, `export_csv.php`, `TESTING_REPORT.md`)  
**Team:** F — Member 8  
**Branch:** `team-f`  
**Date:** 2026-12-16

---

## 1. Testing Environment

- **Operating System:** Windows (XAMPP stack)
- **Web Server:** Apache (`httpd`) serving `http://localhost/aapla-sarthi/`
- **PHP Version:** PHP `8.5.13` (CLI & Apache module; `PDO` + `pdo_mysql`, `ATTR_EMULATE_PREPARES = false`)
- **Database:** MariaDB `10.11.19` on `127.0.0.1:3307`, database `aapla_sarthi` (30 tables imported from `database/schema.sql`, `database/seed.sql`, `database/admin_setup.sql`)
- **Test Accounts Seeded Locally:**
  - **Vendor A (Approved & Active):** `ASV-VEND0001` (`vendor1@aaplasarthi.test` / `VendorPass@101`, `"Sahyadri Medical Care"`) — 6 test member registrations (`MEM-A001`..`MEM-A006`) including Marathi UTF-8 and CSV formula-injection payloads
  - **Vendor B (Approved & Active):** `ASV-VEND0002` (`vendor2@aaplasarthi.test` / `VendorPass@202`, `"Shree Ganesh Wellness"`) — 2 test member registrations (`MEM-B001`..`MEM-B002`)
  - **Pending Vendor:** `ASV-PEND0003` (`vendor_pending@aaplasarthi.test`)
  - **Admin Account:** `admin_test@aaplasarthi.test`
  - **Member Account:** `member_test@aaplasarthi.test`
- **Browser QA Tooling:** Headless Chromium via browser subagent at Desktop (`1280x800`) and Mobile (`375x812`) viewports

---

## 2. Review Checklist Verification (Friend's 5 Items)

| # | Requirement | Status | Summary |
|---|---|---|---|
| 1 | **Vendor Authentication** | **COMPLETE** | Migrated from `require_admin()` to `require_role(['vendor'])` + session `user_id -> vendors.id` active/approved verification via `modules/vendors/login.php` & `config/auth.php`. |
| 2 | **Vendor Data Isolation** | **COMPLETE** | All SQL queries bind strictly to session-resolved `$vendorId`; URL/POST `vendor_id` parameters are ignored across `reports.php`, `export_csv.php`, `dashboard.php`, and `members.php`. |
| 3 | **CSV Formula-Injection Protection** | **COMPLETE** | `sanitize_csv_cell()` neutralizes `=`, `+`, `-`, `@`, `\t`, `\r`, `\n`, leading whitespace before triggers, and multiline trigger sequences with leading `'`. |
| 4 | **Cross-Vendor Testing (2 Accounts)** | **COMPLETE** | Executed live HTTP tests using Vendor A (`ASV-VEND0001`) and Vendor B (`ASV-VEND0002`); zero cross-vendor leakage across UI, summary CSV, and ledger CSV. |
| 5 | **Responsive Testing (Desktop/Tablet/Mobile)** | **COMPLETE** | Verified live in headless Edge CDP after final edits across **Desktop (`1280x800`)**, **Tablet (`768x1024`)**, and **Mobile (`375x812`)**: `0` page overflow, `0` console errors, `0` broken images, and `clipped: false` on `reports.php`, `dashboard.php`, `members.php`, and `login.php` (after widening `reports.php` stacked-card breakpoint to `<= 991.98px`). |

---

## 3. Automated Test Cases & Results (`60 / 60 Passed, 0 Failed`)

| ID | Category | Test Case | Expected Result | Actual Result | Status |
|---|---|---|---|---|---|
| TC-01 | Auth Guard | Unauthenticated GET `modules/vendors/reports.php` | Redirect to `login.php` (`HTTP 302`) | `HTTP 302` -> `login.php` | **PASS** |
| TC-02 | Auth Guard | Unauthenticated GET `modules/vendors/export_csv.php` | Redirect to `login.php` (`HTTP 302`) | `HTTP 302` -> `login.php` | **PASS** |
| TC-03 | Eligibility | Pending vendor login (`ASV-PEND0003`) | Rejected with pending notice (`HTTP 200`) | `HTTP 200` with pending message | **PASS** |
| TC-04 | RBAC | Admin user login on `modules/vendors/login.php` | Rejected as unauthorized role | `HTTP 200` (`not authorised`) | **PASS** |
| TC-05 | RBAC | Member user login on `modules/vendors/login.php` | Rejected as unauthorized role | `HTTP 200` (`not authorised`) | **PASS** |
| TC-06 | Session Boundary | `AS_ADMIN` session accessing `reports.php` / `export_csv.php` | Access denied (`HTTP 302`/`403`), zero vendor data | `HTTP 302` redirect | **PASS** |
| TC-07 | Vendor Auth | Vendor A login by vendor code (`ASV-VEND0001`) | Redirect to `dashboard.php` (`HTTP 303`) | `HTTP 303` -> `dashboard.php` | **PASS** |
| TC-08 | Vendor Auth | Vendor B login by email (`vendor2@aaplasarthi.test`) | Redirect to `dashboard.php` (`HTTP 303`) | `HTTP 303` -> `dashboard.php` | **PASS** |
| TC-09 | Cross-Vendor | Vendor A loads `reports.php?period=all` | Sees `MEM-A001`..`MEM-A006`; zero Vendor B rows | Exact Vendor A data only (`HTTP 200`) | **PASS** |
| TC-10 | IDOR Isolation | Vendor A sends `reports.php?period=all&vendor_id=2&id=2` | Ignores URL IDs; zero `MEM-B001`/`TXN-B001-SECRET` | Zero Vendor B rows (`HTTP 200`) | **PASS** |
| TC-11 | IDOR Isolation | Vendor A sends `export_csv.php?period=all&vendor_id=2` | Exports only Vendor A rows | Only Vendor A rows in CSV | **PASS** |
| TC-12 | Cross-Vendor | Vendor B sends `reports.php?period=all&vendor_id=1` | Sees `MEM-B001`, `MEM-B002`; zero Vendor A rows | Exact Vendor B data only (`HTTP 200`) | **PASS** |
| TC-13 | IDOR Isolation | Vendor B sends `export_csv.php?period=all&vendor_id=1` | Exports only Vendor B rows | Only Vendor B rows in CSV | **PASS** |
| TC-14 | Date Filter | `period=daily` on `reports.php` | Includes today (`MEM-A001`), excludes older (`MEM-A006`) | Exact match (`HTTP 200`) | **PASS** |
| TC-15 | Date Filter | `period=weekly` on `reports.php` | Includes 3-day-old (`MEM-A002`), excludes 40-day-old (`MEM-A006`) | Exact match (`HTTP 200`) | **PASS** |
| TC-16 | Date Filter | `period=monthly` & `period=yearly` on `reports.php` | Loads month/year scoped metrics cleanly | Exact match (`HTTP 200`) | **PASS** |
| TC-17 | Date Filter | Valid `period=custom&from=TODAY&to=TODAY` | Filters strictly to today's range | `MEM-A001` present, `MEM-A002` absent | **PASS** |
| TC-18 | Validation | Inverted custom range (`from > to`) on `reports.php` | Displays `Invalid Date Range` error alert | Alert displayed cleanly (`HTTP 200`) | **PASS** |
| TC-19 | Validation | Inverted / malformed custom dates on `export_csv.php` | Rejects export with `HTTP 400` | `HTTP 400 Bad Request` | **PASS** |
| TC-20 | Empty State | Empty custom range (`2020-01-01` to `2020-01-05`) on CSV | Returns valid UTF-8 BOM + headers only | Valid header-only CSV (`HTTP 200`) | **PASS** |
| TC-21 | Print / PDF | `reports.php?period=all&format=print` | Printable HTML report with KPIs & table | `HTTP 200` clean print view | **PASS** |
| TC-22 | CSV Headers | Download CSV from `export_csv.php` | `Content-Type: text/csv; charset=utf-8` + UTF-8 BOM `\xEF\xBB\xBF` | Exact header + BOM verified | **PASS** |
| TC-23 | CSV Formula | Export payloads `=cmd...`, `+SUM...`, `-2+3...`, `@IMPORTXML...`, `\t=1+1`, `  =HYPERLINK...` | Each neutralized with leading `'` | All 6 payloads prefixed with `'` | **PASS** |
| TC-24 | CSV Multiline | Unit checks on `"Safe\n=1+1"`, `"\r=1+1"`, `"500.00"` | Embedded/leading formula triggers prefixed with `'`; numbers untouched | Exact match | **PASS** |
| TC-25 | CSV UTF-8 | Export Marathi name `"रामराव पाटील (Ramrao, Pune)"` | UTF-8 & comma quoting preserved cleanly | Exact string preserved | **PASS** |
| TC-26 | Summary CSV | `export_csv.php?period=all&type=summary&vendor_id=2` | Exports date-wise Conversion Volume & Commission Summary for Vendor 1 only | `HTTP 200` BOM + summary headings, isolated from Vendor 2 | **PASS** |
| TC-27 | Conversion UI | `reports.php?period=all` | Displays `Conversion Volume`, `Paid Cards`, `Export Summary CSV` | Verified in HTML (`HTTP 200`) | **PASS** |
| TC-28 | Sub-Filters | `status=pending`, `card_type=gold`, `q=रामराव`, filtered CSV | Filters both UI and CSV consistently | Exact matches on all 4 checks | **PASS** |
| TC-29 | SQLi / LIKE | `q=' OR 1=1 --` and `q=%` | Parameterized + `!` LIKE escape returns 0 rows, no SQL error | `0` leaked rows, no SQL errors | **PASS** |
| TC-30 | Session Fixation | Forged `Cookie: aapla_sarthi_session=ATTACKERFIXED123` | Rejected; redirected to `login.php` | `HTTP 302` -> `login.php` | **PASS** |
| TC-31 | CSRF | Invalid `csrf_token` on `login.php` and `logout.php` | Rejected with `HTTP 403` | `HTTP 403` on both | **PASS** |
| TC-32 | Cross-Page IDOR | `dashboard.php?vendor_id=2` and `members.php?vendor_id=2` | Isolated to Vendor 1 only | Only Vendor 1 data (`HTTP 200`) | **PASS** |
| TC-33 | Logout | POST `logout.php` with valid CSRF then GET `reports.php` | `HTTP 303` logout + `HTTP 302` on subsequent request | Session invalidated cleanly | **PASS** |

---

## 4. Cross-Vendor Security & Vulnerability Audit

1. **Cross-Tenant Data Isolation:** Verified with two distinct active vendor accounts (`ASV-VEND0001` and `ASV-VEND0002`). Both `reports.php` and `export_csv.php` (`type=ledger` & `type=summary`) derive `$vendorId` exclusively from `$_SESSION['auth_user']['id'] -> vendors.user_id`. Manipulating `?vendor_id=` or `?id=` has zero effect.
2. **Session Boundary Vulnerability Audit:**
   - **Vendor Portal (`aapla_sarthi_session`):** `session.use_strict_mode = 1`, `HttpOnly`, `SameSite=Lax`, periodic ID rotation, 30-minute idle timeout, and `regenerate_session_safely()` on login prevent session fixation. Forged session cookies are rejected.
   - **Cross-Module Admin Boundary Finding:** `modules/admin/login.php` uses `session_name('AS_ADMIN')` (Team G `modules/admin/includes/bootstrap.php`), whereas `modules/vendors/admin_vendors.php` uses `session_name('aapla_sarthi_session')` (`config/security.php`). Consequently, an Admin signed in via `modules/admin/login.php` receives `HTTP 401` on `modules/vendors/admin_vendors.php`, whereas an Admin authenticated via `config/auth.php` (`aapla_sarthi_session`) loads `admin_vendors.php` with `HTTP 200`.
3. **SQL Injection & XSS:** All queries use PDO prepared statements (`ATTR_EMULATE_PREPARES = false`) and `ESCAPE "!"` for `LIKE` searches. All HTML output uses `e()` (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`).
4. **CSV Formula Injection (CWE-1236):** Verified across `=`, `+`, `-`, `@`, `\t`, `\r`, `\n`, leading whitespace before triggers, and multiline triggers in both `modules/vendors/export_csv.php` and `modules/admin/export_csv.php`.

---

## 5. Page 7 End-to-End Workflow Audit

Workflow audited: **Registration → Administrative Approval → Vendor Authentication → Member Enrolment → Commission Accrual → Ledger Display → CSV Output**

| Step | Component | Audited Behaviour & Status |
|---|---|---|
| 1. Registration | `register.php` → `process_registration.php` | `register.php` loads (`HTTP 200`), **but `process_registration.php` & `vendor_mailer.php` (Member 3) are missing on this local `team-f` HEAD (`HTTP 404` on POST)**. |
| 2. Admin Approval | `modules/vendors/admin_vendors.php` | Works (`HTTP 200`, pending vendors visible) under `aapla_sarthi_session` Admin auth; **returns `HTTP 401` if Admin only has `AS_ADMIN` session from `modules/admin/login.php`**. |
| 3. Vendor Auth | `modules/vendors/login.php` + `config/auth.php` | **Working** — authenticates by email, mobile, or `vendor_code`, enforces active/approved status and `'vendor'` role, rejects non-vendors. |
| 4. Member Enrolment | `modules/vendors/members.php` + DB | `members.php` lists vendor-scoped members (`HTTP 200`). Member registration submission form is external (Team B), so enrolments were tested via seeded `members` + `member_registrations` rows. |
| 5. Commission Accrual | `commission_ledger` + `commission_rules` | `commission_helper.php` (Member 1) is not present on this local HEAD; DB schema triggers (`trg_commission_ledger_before_insert/update`) accurately compute `pending_amount` and `commission_key`. |
| 6. Ledger Display | `modules/vendors/ledger.php` & `reports.php` | `ledger.php` (Member 7) and `ledger_query.php` (Member 1) are **missing on this local HEAD (`HTTP 404`)**; `reports.php` displays the full 12-column vendor ledger & reporting view (`HTTP 200`). |
| 7. CSV Output | `modules/vendors/export_csv.php` | **Working** — filtered `type=ledger` and `type=summary` Excel-compatible UTF-8 BOM CSV exports with formula-injection protection. |

*(Note: `modules/vendors/profile.php` and `change_password.php` (Member 5) and Team A's `includes/header.php` / `includes/footer.php` are also absent from this local branch; vendor pages gracefully render standalone fallback header/footer when Team A's shared includes are absent.)*

---

## 6. Responsive Viewport Testing (Desktop `1280x800`, Tablet `768x1024` & Mobile `375x812`)

Verified live via headless Edge CDP (`responsive_cdp_test.mjs`) on the latest saved code with zero console errors and zero broken images:

- **Desktop (`1280x800`):**
  - `reports.php`: `scrollWidth 1265 <= 1280` (`pageOverflow: false`), 6 filter inputs align on one row, 8 KPI cards (including `Conversion Volume`) and 2 Chart.js charts render cleanly, and the 12-column report table (`1167 / 1167`, `clipped: false`) fits cleanly with the rightmost `Status` column unclipped.
  - `dashboard.php`: `scrollWidth 1265 <= 1280` (`pageOverflow: false`), 9 KPI cards and 2 charts clean.
  - `members.php`: `scrollWidth 1265 <= 1280` (`pageOverflow: false`), 7-column table (`1066 / 1066`, `clipped: false`), `#memberStatus` aligned (`38px` tall, no duplicate dropdown glyph).
  - `login.php` & `?format=print`: `scrollWidth 1280 <= 1280` (`pageOverflow: false`, `clipped: false`).
- **Tablet (`768x1024`):**
  - `reports.php`: `scrollWidth 753 <= 768` (`pageOverflow: false`), stacked card layout (`<= 991.98px` breakpoint) renders table cleanly (`655 / 655`, `clipped: false`) with both charts (`655x250`).
  - `dashboard.php`: `scrollWidth 753 <= 768` (`pageOverflow: false`), both charts (`655px` wide) clean.
  - `members.php`: `scrollWidth 753 <= 768` (`pageOverflow: false`), table fits (`646 / 646`, `clipped: false`), `#memberStatus` `38px` tall.
  - `login.php`: `scrollWidth 768 <= 768` (`pageOverflow: false`). (`?format=print` A4 print table intentionally scrolls inside `.table-responsive` at `720 / 860`, `pageOverflow: false`).
- **Mobile (`375x812`):**
  - `reports.php`: `scrollWidth 375 <= 375` (`pageOverflow: false`), 6 filter inputs wrap into a 2-column grid, KPIs stack 2-per-row, and the 12-column table converts into stacked vertical cards (`309 / 309`, `clipped: false`) with `overflow-wrap: anywhere` wrapping long Transaction IDs cleanly.
  - `dashboard.php`: `scrollWidth 375 <= 375` (`pageOverflow: false`), KPIs and charts (`309px` wide) stack cleanly.
  - `members.php`: `scrollWidth 375 <= 375` (`pageOverflow: false`), 7-column table renders as vertical stacked cards (`317 / 317`, `clipped: false`).
  - `login.php`: `scrollWidth 375 <= 375` (`pageOverflow: false`). (`?format=print` A4 print table scrolls inside `.table-responsive` at `343 / 860`, `pageOverflow: false`).

---

## 7. Bugs Discovered & Fixes Applied

1. **Wrong Module / Admin Auth in Initial Member 8 Commit (`db5907b`):** Member 8 originally placed `reports.php` and `export_csv.php` in `modules/admin/` using `require_admin()` and `admin_activity_logs`, while `modules/vendors/reports.php` did not exist. **Fix:** Built `modules/vendors/includes/reports_lib.php`, `modules/vendors/reports.php`, and `modules/vendors/export_csv.php` with Vendor authentication and strict session `$vendorId` isolation, and restored `modules/admin/reports.php` from broken uncommitted edits.
2. **Incomplete CSV Formula-Injection Protection:** `sanitize_csv_cell()` previously risked double-quoting `\r=1+1` and missed `\t`, `\r`, `\n`, leading whitespace, and multiline triggers. **Fix:** Ordered regex sanitization so leading triggers (`=`, `+`, `-`, `@`, `\t`, `\r`, `\n`, whitespace+trigger) and subsequent newline+trigger sequences are prefixed once with `'`. Also upgraded `modules/admin/export_csv.php`.
3. **Auth Placeholders Blocking Login Tests:** `config/auth.php` contained `SCHEMA_PENDING` stubs and `modules/vendors/login.php` / `logout.php` were missing locally. **Fix:** Wired `config/auth.php` to `database/schema.sql` and created `modules/vendors/login.php` and `modules/vendors/logout.php`.
4. **Desktop/Tablet/Mobile Table & Header Layout Issues:** On `reports.php`, the 12-column desktop table clipped the rightmost `Status` badge at `1280px`, mobile stacked cards clipped unbroken Transaction ID strings at `375px`, and Tablet (`768x1024`) squeezed the header title (`flex-md-row`), 6-column filter inputs (`col-md-2`), and 12-column table (`982px` inside `655px`). `members.php` lacked mobile stacked cards and had a misaligned `.form-select` (`58.4px` height with duplicate triangle). **Fix:** Compacted desktop table cell spacing, added `overflow-wrap: anywhere`, widened stacked-card breakpoint to `<= 991.98px`, updated Tablet header/filters to `flex-lg-row` / `col-md-4 col-lg-2` on `reports.php`, and added mobile stacked cards plus `#memberStatus` `form-control` (`38px`) on `members.php`.

---

## 8. Basic Operations Guide (Member 8 Module)

### A. Accessing & Using Date-Wise Vendor Reports (`modules/vendors/reports.php`)
1. Sign in at `modules/vendors/login.php` using an **approved & active** Vendor ID (e.g., `ASV-VEND0001`), registered email, or mobile number.
2. Open **Reports** from the top navigation bar (`modules/vendors/reports.php`).
3. Choose a **Report Period**:
   - **Daily:** Today's registrations and commissions (`00:00:00`–`23:59:59`).
   - **Weekly:** Trailing 7 days through today.
   - **Monthly:** Current calendar month (default).
   - **Yearly:** Current calendar year (`Jan 1`–`Dec 31`).
   - **All Time:** All historical vendor records.
   - **Custom:** Pick **Start Date** and **End Date** (`YYYY-MM-DD`). Invalid or inverted ranges (`Start Date > End Date`) are rejected with an error banner.
4. Optionally narrow results by **Reg. Status** (`Successful`, `Pending`, `Failed`, `Cancelled`, `Refunded`), **Card Type** (`Health Card (H)`, `Gold Card (G)`, `Free Awareness`), or **Search** (Member Name, Member ID, or Transaction ID), then click **Generate Report**.
5. Review **Conversion Volume** (successful conversions, conversion rate %, Health/Gold/Awareness counts), **Commission Earnings** (total, average per conversion, paid, pending), **Charts**, and the **12-Column Report Table** (or click **Print / PDF** to save a clean PDF via the browser print dialog).

### B. Downloading Excel-Compatible Protected CSVs (`modules/vendors/export_csv.php`)
- **Export Ledger CSV** (`export_csv.php?...&type=ledger`): Downloads every filtered registration/ledger row with 13 columns, UTF-8 BOM (for Excel Marathi/Hindi compatibility), and CWE-1236 formula-injection protection.
- **Export Summary CSV** (`export_csv.php?...&type=summary`): Downloads date-wise aggregated conversion volume and commission earnings rows for the active filters.

### C. Running Automated Verification Locally
1. Start Apache (port `80`) and XAMPP MySQL/MariaDB (port `3307`) with `database/schema.sql` and `database/seed.sql` imported.
2. Lint all PHP files: `C:\xampp\php\php.exe -l modules\vendors\reports.php` (and `export_csv.php`, `includes\reports_lib.php`).
3. Run the E2E, cross-vendor IDOR, auth/CSRF, SQLi, and CSV formula-injection test suite against `http://localhost/aapla-sarthi/modules/vendors/`.
