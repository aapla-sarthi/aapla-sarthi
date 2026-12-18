-- Card plans (Admin -> Card Plans). Every paid membership plan: name and texts per language,
-- price, renewal price, activation and validity, and which partner categories it covers.
-- card_type is the card series used for card numbers (health = H, gold = G).
CREATE TABLE IF NOT EXISTS card_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_key VARCHAR(50) NOT NULL UNIQUE,
  card_type VARCHAR(20) NOT NULL,
  card_prefix VARCHAR(5) NOT NULL,
  name VARCHAR(150) NOT NULL,
  texts JSON NULL,
  price DECIMAL(10,2) NOT NULL,
  renewal_price DECIMAL(10,2) NULL,
  activation_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  validity_months SMALLINT UNSIGNED NOT NULL DEFAULT 12,
  all_categories BOOLEAN NOT NULL DEFAULT FALSE,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_card_plans_active_order (is_active, display_order),
  INDEX idx_card_plans_type (card_type),
  CONSTRAINT chk_card_plan_price CHECK (
    price >= 0 AND (renewal_price IS NULL OR renewal_price >= 0)
  ),
  CONSTRAINT chk_card_plan_validity CHECK (validity_months > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS card_plan_categories (
  plan_id BIGINT UNSIGNED NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (plan_id, category_id),
  INDEX idx_card_plan_categories_category (category_id),
  CONSTRAINT fk_card_plan_categories_plan
    FOREIGN KEY (plan_id) REFERENCES card_plans(id)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_card_plan_categories_category
    FOREIGN KEY (category_id) REFERENCES business_categories(id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //

DROP TRIGGER IF EXISTS trg_discount_purchases_before_update//

CREATE TRIGGER trg_discount_purchases_before_update
BEFORE UPDATE ON discount_purchases
FOR EACH ROW
BEGIN
  IF (
    (OLD.member_id IS NOT NULL AND NOT (OLD.member_id <=> NEW.member_id))
    OR
    (OLD.asp_id IS NOT NULL AND NOT (OLD.asp_id <=> NEW.asp_id))
  )
  AND EXISTS (
    SELECT 1
    FROM discount_transactions
    WHERE purchase_id = OLD.purchase_id
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Purchase participants cannot change after a submission exists';
  END IF;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_before_insert//

CREATE TRIGGER trg_discount_transactions_before_insert
BEFORE INSERT ON discount_transactions
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM discount_purchases dp
    WHERE dp.purchase_id = NEW.purchase_id
      AND (
        (
          NEW.entry_mode = 'member'
          AND dp.member_id = NEW.member_id
          AND NEW.member_id IS NOT NULL
          AND NEW.asp_id IS NULL
        )
        OR
        (
          NEW.entry_mode = 'ASP'
          AND dp.asp_id = NEW.asp_id
          AND NEW.asp_id IS NOT NULL
          AND NEW.member_id IS NULL
        )
      )
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Submission party must match the purchase participant';
  END IF;

  IF NEW.bill_amount > 0 THEN
    SET NEW.payable_amount = NEW.bill_amount - NEW.discount_amount;
    SET NEW.discount_percent =
      ROUND(NEW.discount_amount * 100 / NEW.bill_amount, 2);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_before_update//

CREATE TRIGGER trg_discount_transactions_before_update
BEFORE UPDATE ON discount_transactions
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM discount_purchases dp
    WHERE dp.purchase_id = NEW.purchase_id
      AND (
        (
          NEW.entry_mode = 'member'
          AND dp.member_id = NEW.member_id
          AND NEW.member_id IS NOT NULL
          AND NEW.asp_id IS NULL
        )
        OR
        (
          NEW.entry_mode = 'ASP'
          AND dp.asp_id = NEW.asp_id
          AND NEW.asp_id IS NOT NULL
          AND NEW.member_id IS NULL
        )
      )
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Submission party must match the purchase participant';
  END IF;

  IF NEW.bill_amount > 0 THEN
    SET NEW.payable_amount = NEW.bill_amount - NEW.discount_amount;
    SET NEW.discount_percent =
      ROUND(NEW.discount_amount * 100 / NEW.bill_amount, 2);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_commission_ledger_before_insert//

CREATE TRIGGER trg_commission_ledger_before_insert
BEFORE INSERT ON commission_ledger
FOR EACH ROW
BEGIN
  SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;

  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':',
    COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':',
    COALESCE(
      NEW.source_registration_id,
      NEW.source_payment_id,
      NEW.source_discount_id,
      0
    )
  );
END//

DROP TRIGGER IF EXISTS trg_commission_ledger_before_update//

CREATE TRIGGER trg_commission_ledger_before_update
BEFORE UPDATE ON commission_ledger
FOR EACH ROW
BEGIN
  SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;

  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':',
    COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':',
    COALESCE(
      NEW.source_registration_id,
      NEW.source_payment_id,
      NEW.source_discount_id,
      0
    )
  );
END//

DROP TRIGGER IF EXISTS trg_member_cards_before_insert//

CREATE TRIGGER trg_member_cards_before_insert
BEFORE INSERT ON member_cards
FOR EACH ROW
BEGIN
  IF NEW.activation_date IS NULL THEN
    SET NEW.activation_date =
      DATE_ADD(NEW.registration_date, INTERVAL 30 DAY);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_member_cards_before_update//

CREATE TRIGGER trg_member_cards_before_update
BEFORE UPDATE ON member_cards
FOR EACH ROW
BEGIN
  IF NEW.activation_date IS NULL THEN
    SET NEW.activation_date =
      DATE_ADD(NEW.registration_date, INTERVAL 30 DAY);
  END IF;
END//

DELIMITER ;

CREATE OR REPLACE VIEW discount_purchase_submission_status AS
SELECT
  dp.purchase_id,
  dp.purchase_reference,
  dp.member_id,
  dp.asp_id,

  CASE
    WHEN COALESCE(ds.member_submitted, 0) = 1
    THEN 'submitted'
    ELSE 'pending'
  END AS member_submission_status,

  CASE
    WHEN COALESCE(ds.asp_submitted, 0) = 1
    THEN 'submitted'
    ELSE 'pending'
  END AS asp_submission_status,

  CASE
    WHEN COALESCE(ds.member_submitted, 0) = 1
      AND COALESCE(ds.asp_submitted, 0) = 1
      THEN 'both_submitted'

    WHEN COALESCE(ds.member_submitted, 0) = 1
      THEN 'asp_pending'

    WHEN COALESCE(ds.asp_submitted, 0) = 1
      THEN 'member_pending'

    ELSE 'neither_submitted'
  END AS submission_status

FROM discount_purchases dp

LEFT JOIN (
  SELECT
    purchase_id,
    MAX(entry_mode = 'member') AS member_submitted,
    MAX(entry_mode = 'ASP') AS asp_submitted
  FROM discount_transactions
  GROUP BY purchase_id
) ds
  ON ds.purchase_id = dp.purchase_id;