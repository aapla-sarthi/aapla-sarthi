-- Migration 001: Fix cancelled/reversed commission pending_amount, add 'reversed' status,
-- and seed authoritative 20% Vendor / 10% Distributor commission rules.

CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(80) PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Support 'reversed' in commission_ledger.status
ALTER TABLE commission_ledger
  MODIFY COLUMN status ENUM('pending','approved','paid','cancelled','reversed') NOT NULL DEFAULT 'pending';

-- 2. Replace chk_commission_amounts so cancelled/reversed rows have pending_amount = 0.00
ALTER TABLE commission_ledger DROP CHECK chk_commission_amounts;
ALTER TABLE commission_ledger
  ADD CONSTRAINT chk_commission_amounts CHECK (
    commissionable_amount >= 0
    AND commission_amount >= 0
    AND paid_amount >= 0
    AND (
      (status IN ('cancelled','reversed') AND pending_amount = 0.00)
      OR
      (status NOT IN ('cancelled','reversed') AND pending_amount = commission_amount - paid_amount)
    )
  );

-- 3. Update triggers to keep pending_amount = 0.00 when cancelled or reversed
DROP TRIGGER IF EXISTS trg_commission_ledger_before_insert;
DROP TRIGGER IF EXISTS trg_commission_ledger_before_update;

DELIMITER //
CREATE TRIGGER trg_commission_ledger_before_insert
BEFORE INSERT ON commission_ledger
FOR EACH ROW
BEGIN
  IF NEW.status IN ('cancelled', 'reversed') THEN
    SET NEW.pending_amount = 0.00;
  ELSE
    SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;
  END IF;
  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':', COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':', COALESCE(NEW.source_registration_id, NEW.source_payment_id, NEW.source_discount_id, 0)
  );
END//

CREATE TRIGGER trg_commission_ledger_before_update
BEFORE UPDATE ON commission_ledger
FOR EACH ROW
BEGIN
  IF NEW.status IN ('cancelled', 'reversed') THEN
    SET NEW.pending_amount = 0.00;
  ELSE
    SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;
  END IF;
  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':', COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':', COALESCE(NEW.source_registration_id, NEW.source_payment_id, NEW.source_discount_id, 0)
  );
END//
DELIMITER ;

-- 4. Normalize any existing cancelled/reversed rows
UPDATE commission_ledger SET pending_amount = 0.00 WHERE status IN ('cancelled', 'reversed') AND pending_amount <> 0.00;

-- 5. Ensure authoritative active commission rules (Vendor 20%, Distributor 10%)
INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, effective_from, is_active)
SELECT 'vendor', 'member_registration', 20.00, '2026-01-01 00:00:00', 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM commission_rules WHERE recipient_type = 'vendor' AND transaction_type = 'member_registration' AND is_active = 1
);

INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, effective_from, is_active)
SELECT 'distributor', 'member_registration', 10.00, '2026-01-01 00:00:00', 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM commission_rules WHERE recipient_type = 'distributor' AND transaction_type = 'member_registration' AND is_active = 1
);

INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, effective_from, is_active)
SELECT 'distributor', 'vendor_registration', 10.00, '2026-01-01 00:00:00', 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM commission_rules WHERE recipient_type = 'distributor' AND transaction_type = 'vendor_registration' AND is_active = 1
);

INSERT IGNORE INTO schema_migrations (version) VALUES ('001_commission_cancelled_pending_and_rules');
