# Aapla Sarthi — Security Monitoring Policy (`MON-01` through `MON-06`)

**Effective Date:** 2026-12-28
**Central Implementation:** `config/auth.php` (`security_log_event()`, `security_correlation_id()`, `security_maybe_send_alert()`, `log_system_event()`, `log_audit()`)
**Storage Tables:** `system_logs` (security/system events & error monitoring) and `audit_logs` (immutable business/admin/sensitive-read audit trail)

---

## 1. Event Classification & Alerting Matrix (`MON-01`–`MON-05`)

| Category | Event Types (`action`) | Storage Table | Alerting Policy |
|---|---|---|---|
| **Authorization & CSRF (`MON-01`)** | `authorization_access_denied`, `authentication_required_denied`, `csrf_validation_failed`, `member_photo_idor_denied`, `vendor_photo_idor_denied`, `discount_evidence_access_denied` | `system_logs` | **Immediate threshold alert** (`>= 5` events in 15 min) via configured SMTP (`SECURITY_ALERT_EMAIL`) |
| **Session & Eligibility (`NEW-SEC-01` / `MON-05`)** | `suspend_member`, `activate_member`, `admin_user_status_revoked_sessions`, `session_revoked_access_denied`, `session_ineligible_terminated` | `audit_logs` + `system_logs` | Privileged account suspensions reviewed daily; unexpected mass revocations trigger alert |
| **Payment & Webhook Integrity (`MON-04`)** | `webhook_signature_invalid`, `webhook_secret_unavailable`, `webhook_reconciliation_conflict`, `webhook_processing_error`, `payment_verification_rejected`, `vendor_payment_signature_failed`, `vendor_cash_payment_recorded` | `system_logs` (+ `audit_logs`) | **Immediate threshold alert** on signature failures, reconciliation conflicts, or HTTP 500 exceptions |
| **Authentication Edge Cases (`MON-05`)** | `auth_rate_limited`, `auth_user_rate_limited`, `vendor_login_rate_limited`, `vendor_login_unprovisioned_or_pending`, `distributor_pwreset_rate_limited`, `invalid_reset_token_format`, `invalid_or_expired_reset_token`, `expired_or_reused_reset_token`, `vendor_change_password_failed`, `distributor_change_password_failed`, `verify_otp_failed` | `system_logs` + `audit_logs` (`auth_rate_limit`) | Aggregated every 15 min; rate-limit spikes or repeated OTP/reset failures reviewed daily |
| **Sensitive Reads & Exports (`MON-03`)** | `view_member_photo`, `view_vendor_customer_photo`, `view_receipt`, `download_receipt_pdf`, `view_member_card`, `download_member_card_pdf`, `download_awareness_card_pdf`, `view_discount_evidence`, `export_payments`, `export_activity_log`, `export_cards`, `export_distributor_ledger_csv`, `export_discount_reports_csv`, `vendor_report_export`, `export_vendor_offline_register_csv` | `audit_logs` | Reviewed daily / weekly for bulk exfiltration or anomalous off-hours download volume |

---

## 2. Data Redaction & Privacy Standards

All monitoring hooks strictly enforce:
- **NEVER log** plaintext passwords, password hashes, `csrf_token` values, raw `password_resets` tokens, 6-digit OTPs, session IDs (`PHPSESSID` / `aapla_sarthi_session`), `X-Razorpay-Signature`, `RAZORPAY_KEY_SECRET`, or SMTP credentials.
- `security_log_event()` automatically strips any `$meta` key matching `/password|secret|token|otp|signature|cookie|authorization/i`.
- Request correlation IDs (`[cid=<16-hex>]`) are server-generated via CSPRNG per request and stored alongside trusted IP (`trusted_client_ip()`), route path (query string stripped), HTTP method, actor user ID, and actor role.

---

## 3. Alert Configuration (`MON-06`)

Configure in `.env` (never hardcode credentials in source):
- `SECURITY_ALERT_EMAIL` (falls back to `MAIL_ADMIN_ADDRESS`): Destination inbox for redacted operational alerts.
- `SECURITY_ALERT_THRESHOLD` (default `5`): Minimum matching events within a 15-minute window before alerting (with 15-minute alert-flood deduplication recorded as `module='security_alert'`).

Alert emails contain ONLY: Event type, module, severity, correlation ID, UTC timestamp, and an instruction to inspect Admin -> System Logs (zero PII, tokens, or payloads).

---

## 4. Retention, Rotation, Access Control & Backup

1. **Retention:**
   - `audit_logs` (financial, admin actions, sensitive reads): Retain **minimum 365 days** in primary DB (archive older records quarterly to encrypted offline storage per compliance needs).
   - `audit_logs` (`module = 'auth_rate_limit'`): Ephemeral throttling markers pruned probabilistically after **14 days** to prevent unbounded table growth (`VULN-02`).
   - `system_logs`: Retain **minimum 180 days** online; archive older logs monthly.
   - PHP/Apache web server error logs: Rotate daily/weekly via `logrotate` / cPanel retention (`>= 30 days` compressed).
2. **Access Control & Auditing of Log Access:**
   - Access to `modules/admin/system_logs.php`, `modules/admin/activity.php`, and `modules/admin/backup.php` is restricted strictly to authenticated `admin` accounts (`require_admin()`).
   - Activity log exports (`export_activity_log`) are themselves logged in `audit_logs`.
   - Web root access to raw log files is blocked via root `.htaccess` (`*.log` denied).
3. **Backup Protection:**
   - Daily encrypted database backups include `audit_logs` and `system_logs` via `database_backup_logs` workflow (`storage/private_docs/`), excluded from public deployment.

---

## 5. Incident Response & Investigation Procedure

1. Capture `[cid=<CID>]`, `user_id`, and `ip_address` from the alert or `system_logs` entry.
2. Correlate across `audit_logs`, `login_instances`, and `payments` using timestamp +/- 15 minutes and `user_id` / `ip_address`.
3. If active compromise or unauthorized role/account activity is suspected:
   - Suspend the affected account immediately via `modules/admin/registrations.php` or `modules/admin/users.php` (`NEW-SEC-01` immediately revokes all `login_instances`).
   - Rotate compromised secrets (`RAZORPAY_WEBHOOK_SECRET`, `SMTP_PASSWORD`, affected user passwords) if credential exposure is indicated.
   - Preserve `audit_logs` / `system_logs` exports before remediation cleanup.
