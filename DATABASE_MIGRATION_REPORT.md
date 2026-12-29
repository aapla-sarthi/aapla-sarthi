# Aapla Sarthi — Database Migration Report

**Date:** 2026-12-28
**Target Engine Tested:** `10.4.32-MariaDB` (`utf8mb4_unicode_ci`)
**Migration Script:** `database/migrations/20261228_security_and_functional_remediation.sql`
**Updated Baseline Schema:** `database/schema.sql`

---

## 1. Summary of Database Changes

| Change | Table / Constraint | Purpose | Safe for Existing Data? |
|---|---|---|---|
| Restore `'diagnostic'` in `member_registrations.card_type` | `member_registrations` | Fixes `FUNC-01` where a later `ALTER TABLE` in `schema.sql` narrowed `card_type` to `ENUM('none','health','gold','addon_resort')`, dropping `'diagnostic'` | Yes (`ENUM` expansion preserves all existing rows) |
| Restore `'diagnostic'` in `member_cards.card_type` & `chk_card_prefix` | `member_cards` | Ensures `chk_card_prefix` permits `(card_type = 'diagnostic' AND card_number LIKE 'D%')` | Yes (drops & re-adds check constraint conditionally via `information_schema`) |
| Add composite index `idx_audit_module_action_record_created` | `audit_logs` | Accelerates persistent multi-dimensional rate-limit lookups (`VULN-02`, `VULN-03`, `VULN-15`, `POT-01`) | Yes (conditional `STATISTICS` check before `ADD INDEX`) |

---

## 2. Schema Version & Migration Inventory

Existing migrations in repository:
- `database/migrations/20261218_team_g_login_instances.sql`
- `database/migrations/20261228_security_and_functional_remediation.sql` *(added in this remediation)*

Note: `modules/admin/users.php` (`FUNC-04`), `modules/vendors/register_customer.php` (`FUNC-02`), and `modules/admin/registrations.php` (`NEW-SEC-01`) require no breaking column removals or table drops.

---

## 3. Isolated Verification Results

Tested on disposable database `aapla_sarthi_sec_test` (`127.0.0.1:3307`, `10.4.32-MariaDB`):
1. **Fresh install:** Executed `database/schema.sql` + `database/seed.sql` -> `rc=0`.
2. **Repeat schema execution:** Executed `database/schema.sql` a second time -> `rc=0` (idempotent).
3. **Simulated pre-fix upgrade:** Narrowed `member_registrations.card_type` to exclude `'diagnostic'`, then executed `database/migrations/20261228_security_and_functional_remediation.sql` twice (`UPGRADE_MIGRATION_1: rc=0`, `UPGRADE_MIGRATION_2_IDEMPOTENT: rc=0`).
4. **Constraint verification:**
   - `member_registrations.card_type`: `enum('none','health','gold','diagnostic','addon_resort')`
   - `member_cards.chk_card_prefix`: allows `H%`, `G%`, `D%`, `A%`
5. **Transaction test (`FUNC-01`):** Inserted synthetic `'diagnostic'` registration + `'D-...'` card cleanly inside transaction (`live_db_security_suite.php`: PASS).

---

## 4. Backup, Restore & Rollback Procedure (Production / Staging)

Before applying migration on any non-test database:
1. Create compressed backup with routines, triggers, and single-transaction consistency:
   ```bash
   mysqldump --single-transaction --routines --triggers -h <DB_HOST> -P <DB_PORT> -u <DB_USER> -p <DB_NAME> > pre_remediation_backup_20261228.sql
   ```
2. Verify backup readability on a staging/disposable DB before touching production:
   ```bash
   mysql -h 127.0.0.1 -P <PORT> -u <USER> -p <DISPOSABLE_TEST_DB> < pre_remediation_backup_20261228.sql
   ```
3. Apply migration safely:
   ```bash
   mysql -h <DB_HOST> -P <DB_PORT> -u <DB_USER> -p <DB_NAME> < database/migrations/20261228_security_and_functional_remediation.sql
   ```
4. **Rollback Strategy:** Because no tables or columns are dropped, rollback only requires dropping index `idx_audit_module_action_record_created` if needed (not recommended due to rate-limit performance) or restoring `pre_remediation_backup_20261228.sql` in an outage scenario. Do NOT drop `diagnostic` ENUM values if any `'diagnostic'` rows exist in `member_registrations` / `member_cards`.
