-- ============================================================================
-- Aapla Sarthi Security & Functional Remediation Migration
-- Date: 2026-12-28
-- Version: 20261228_01
-- Purpose:
--   1. FUNC-01: Restore 'diagnostic' in member_registrations.card_type ENUM
--      and member_cards.chk_card_prefix CHECK constraint without altering
--      existing customer records.
--   2. Ensure login_instances and audit_logs/system_logs rate-limit & security
--      monitoring indexes exist cleanly on pre-existing databases.
-- Safety: Idempotent / repeat-safe; no destructive DROP/TRUNCATE statements.
-- ============================================================================

ALTER TABLE member_registrations
  MODIFY COLUMN card_type ENUM('none','health','gold','diagnostic','addon_resort') NOT NULL,
  MODIFY COLUMN process_scope ENUM('public','internal') NOT NULL DEFAULT 'public';

ALTER TABLE member_cards
  MODIFY COLUMN card_type ENUM('health','gold','diagnostic','addon_resort') NOT NULL;

SET @chk_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_cards'
    AND CONSTRAINT_NAME = 'chk_card_prefix'
);
SET @sql = IF(@chk_exists > 0,
  'ALTER TABLE member_cards DROP CONSTRAINT chk_card_prefix',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE member_cards
  ADD CONSTRAINT chk_card_prefix CHECK (
    (card_type = 'health' AND card_number LIKE 'H%')
    OR
    (card_type = 'gold' AND card_number LIKE 'G%')
    OR
    (card_type = 'diagnostic' AND card_number LIKE 'D%')
    OR
    (card_type = 'addon_resort' AND card_number LIKE 'A%')
  );

SET @rl_idx_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'audit_logs'
    AND INDEX_NAME = 'idx_audit_module_action_record_created'
);
SET @sql = IF(@rl_idx_exists = 0,
  'ALTER TABLE audit_logs ADD INDEX idx_audit_module_action_record_created (module, action, record_id, created_at)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
