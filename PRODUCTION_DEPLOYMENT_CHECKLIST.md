# Aapla Sarthi — Production Deployment Checklist

**Target Environment:** Apache / Hostinger / cPanel (`https://aaplasarthi.in`)
**Remediation Branch:** `security/comprehensive-security-remediation`

> [!CAUTION]
> **DO NOT DEPLOY DIRECTLY FROM THIS CHECKLIST WITHOUT:**
> 1. Project-owner approval on open business-logic rules (`FUNC-02` commission entitlement, `NEW-SEC-02` Vendor cash verification policy).
> 2. Final review of all local changes on `security/comprehensive-security-remediation` (currently at `1371c90`).
> 3. Verified pre-deployment database backup and post-assessment credential rotation.

---

## Phase 1: Owner Governance & Operational Pre-Work (Owner / Admin Required)

- [ ] **Owner Decision — `FUNC-02` Commission Conflict:** Confirm whether registrations involving both `vendor_id` and `distributor_id` award Distributor commission (`card_payments.php` behavior) or Vendor-only (`CommissionCalculator.php` behavior). *(Requires: Project Owner)*
- [ ] **Owner Decision — `NEW-SEC-02` Vendor Cash Policy:** Confirm whether `modules/vendors/register_customer.php` `payment_mode = 'cash'` (`vendor_cash`) remains immediately verified by approved Vendors or must be routed through Admin reconciliation (`Cash-Vendor`). *(Requires: Project Owner)*
- [ ] **Credential Rotation (Section 3.3):** Rotate production Admin, Vendor, Distributor, and any test/service passwords exposed during the 26 Dec 2026 security assessment using the portal's approved password management UI. Invalidate active sessions (`login_instances`), review `audit_logs` / `system_logs` for anomalies, and never store credentials in Git or `.env` history. *(Requires: Project Owner / Primary Admin)*
- [ ] **Synthetic Test Data & Photo Cleanup Inventory (Section 3.4):** *(Requires: Project Owner approval + DBA execution)*
  - Export and owner-review any assessment-era rows in `users`, `members`, `vendors`, `distributors`, `service_providers`, `member_registrations`, `member_cards`, `payments`, and `audit_logs` / photo files under `assets/uploads/members/` and `storage/vendor_member_photos/`.
  - Confirm records are not real customers, verify full DB backup exists, then remove only owner-approved synthetic records.

## Phase 2: Database Migration Sequence & Storage Preparation (DBA / Hosting Panel)

- [ ] **1. Full Production Backup:** Take a `mysqldump --single-transaction --routines --triggers` snapshot of production MySQL/MariaDB into a timestamped private backup location outside `public_html` (`chmod 600`) before any change. *(Requires: DBA / Hosting Admin)*
- [ ] **2. Backup Integrity Verification:** Verify the dump restores cleanly onto a disposable `*_test` / staging database before touching production, and retain encrypted backups per policy (`>= 30`–`365` days depending on audit/financial retention). *(Requires: DBA / Hosting Admin)*
- [ ] **3. Database User Privileges & Maintenance Window:** Confirm the production DB user configured in `.env` (`DB_USERNAME`) holds only required DML privileges (`SELECT, INSERT, UPDATE, DELETE`) on application tables (avoid granting `SUPER`, `DROP`, `FILE`, or `GRANT OPTION` in daily runtime), and schedule a brief maintenance window before DDL alterations. *(Requires: DBA / Hosting Admin)*
- [ ] **4. Apply Idempotent Migration:** Run `database/migrations/20261228_security_and_functional_remediation.sql`. *(Requires: DBA / Hosting Admin)*
- [ ] **5. Migration Verification:** Verify `'diagnostic'` exists in `member_registrations.card_type` and `member_cards.chk_card_prefix`, index `idx_audit_module_action_record_created` exists on `audit_logs`, and row counts on existing tables match pre-migration counts. *(Requires: DBA / Hosting Admin)*
- [ ] **6 & 7. Application Smoke Tests & Rollback Readiness:** Keep `pre_remediation_backup_*.sql` ready for restoration if an outage occurs (see `DATABASE_MIGRATION_REPORT.md` Section 4), and immediately run Phase 4 read-only/synthetic smoke checks.
- [ ] **Manual Upload of All 5 Excluded / Git-Ignored Protection Files (`VULN-08` / `VULN-09` / `VULN-10` / `VULN-11`):** *(Requires: Hosting File Manager / SSH Admin)*
  - **CRITICAL:** `assets/uploads/members/.htaccess` is ignored by `.gitignore` (`assets/uploads/*`) AND excluded by `.github/workflows/deploy.yml` (`--exclude='/assets/uploads/'`), so **neither Git nor CI will deploy it**. Additionally, `.github/workflows/deploy.yml` excludes root `/.htaccess`, `/.user.ini`, `/storage/private_docs/`, and `/storage/vendor_member_photos/`.
  - Manually upload all 5 protection files to their exact paths on Hostinger via File Manager / SCP / SFTP:
    1. Root `.htaccess`
    2. Root `.user.ini`
    3. `assets/uploads/members/.htaccess`
    4. `storage/vendor_member_photos/.htaccess`
    5. `storage/private_docs/.htaccess`
  - Confirm `storage/private_docs/members/` exists outside public web routes or under `Require all denied`, and verify HTTP `403` on direct image requests.
- [ ] **Local / Staging Workspace Synthetic Test Photo Hygiene (Pre-Deploy Review):** *(Requires: Owner review)*
  - Eight 94-byte gitignored synthetic test PNGs (`test_mem_a_59fa91.png`, `test_mem_a_8aaa78.png`, `test_mem_a_ba219a.png`, `test_mem_a_e0f9d2.png` in `storage/private_docs/members/` and `cust_1_test_59fa91.png`, `cust_1_test_8aaa78.png`, `cust_1_test_ba219a.png`, `cust_1_test_e0f9d2.png` in `storage/vendor_member_photos/`) plus local `modules/distributors/mail_dev.log` exist locally from test execution. Confirm local-only review/removal without touching real production/staging photos.

## Phase 3: Production Environment & Server Configuration (Hosting Admin / Owner)

- [ ] **Verify `.env` Settings on Production Server:**
  - `APP_ENV=production`
  - `APP_DEBUG=false`
  - `APP_URL=https://aaplasarthi.in` *(required by `VULN-12` canonical reset/referral links and QR verification)*
  - `APP_ALLOWED_HOSTS=aaplasarthi.in,www.aaplasarthi.in`
  - `SESSION_SECURE_COOKIE=true`
  - `TRUSTED_PROXY_IPS=` *(set ONLY if behind Cloudflare / reverse proxy; leave empty otherwise so `X-Forwarded-*` cannot be spoofed)*
  - `MAIL_MAILER=smtp`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_ENCRYPTION=tls`, `SMTP_FROM_EMAIL`, plus `SUPPORT_SMTP_*` if configured *(required for password resets and security alerts; never commit secrets)*
  - `SECURITY_ALERT_EMAIL=<monitored-security-inbox>` and `SECURITY_ALERT_THRESHOLD=5`
- [ ] **Verify PHP Error Reporting & HTTPS Enforcement:**
  - Confirm in Hostinger PHP Configuration (`cPanel` / `hPanel`) that `display_errors = Off`, `log_errors = On`, and `expose_php = Off` match `.user.ini`.
  - Confirm HTTPS redirect is active at Hostinger/cPanel or web-server edge so plain HTTP redirects to `https://aaplasarthi.in` without redirect loops.
- [ ] **Verify Server `.htaccess` & `.user.ini` (`VULN-10` / `VULN-11`):**
  - Deploy `.user.ini` and update Hostinger root `.htaccess` manually (`/.htaccess` is excluded from rsync) to enforce `Options -Indexes`, deny `*.sql|bak|log|ini|lock|sh`, block `.before-*` backup files, unset `X-Powered-By`, and emit security headers.
  - **HSTS Verification (`VULN-11`):** Verify valid HTTPS certificates on `https://aaplasarthi.in` before enabling `Strict-Transport-Security: max-age=31536000`. Do **NOT** add `includeSubDomains` or `preload` until every subdomain serves valid HTTPS.
- [ ] **Remove Legacy Public Artifacts on Hostinger:** Ensure no `/database/`, `*.sql`, `*.bak`, `**/tests/`, or `**/tools/` directories remain on `public_html` from earlier deploys.

## Phase 4: Post-Deployment Verification (Staging/Live Smoke Checks)

- [ ] `curl -I https://aaplasarthi.in/` -> Confirm `Strict-Transport-Security: max-age=31536000`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, and **absence** of `X-Powered-By`.
- [ ] `curl -I https://aaplasarthi.in/database/schema.sql` -> Confirm HTTP `403` / `404` (never `200`).
- [ ] `curl -I https://aaplasarthi.in/modules/distributors/tests/run_tests.php` -> Confirm HTTP `403` / `404`.
- [ ] Direct unauthenticated photo URLs under `/assets/uploads/members/...` and `/storage/vendor_member_photos/...` -> Confirm HTTP `403`.
- [ ] Spoofed `Host: evil.example` request on password reset -> Confirm reset links point strictly to `https://aaplasarthi.in`.
- [ ] Admin discount comparison page (`/modules/discounts/comparison.php`) -> Confirm HTTP `200`.
- [ ] Member suspension + active session revocation -> Confirm suspended Member loses active dashboard/receipt access immediately.
- [ ] SMTP & Security Alert Verification (`MON-06`) -> Send a synthetic test password reset / trigger redacted security alert threshold against the configured `SECURITY_ALERT_EMAIL` and confirm delivery, `email_logs.status='sent'`, and zero secrets/PII in email body or `system_logs`.
