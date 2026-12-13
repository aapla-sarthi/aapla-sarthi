-- =====================================================================
-- AAPLA SARTHI - DISTRIBUTOR MODULE (Team E) LOCAL TESTING SCHEMA DRAFT
-- ---------------------------------------------------------------------
-- IMPORTANT:
--   This is a Team E local development & testing draft inside modules/distributors/sql/.
--   It does NOT modify the central database/schema.sql (owned by Team G).
--   Compatible with Team G's draft tables (modules/admin/sql/admin_draft_tables.sql)
--   while adding the foreign-key, token, and commission ledger columns required
--   by Team E (Spec §§9, 18, 21, 26) and updated rates:
--     * Distributor commission: 10%
--     * Authorised Vendor commission: 20%
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Central user accounts (mirrors Team G admin_draft_tables.sql + mobile field)
CREATE TABLE IF NOT EXISTS users (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role            ENUM('admin','distributor','vendor','member','asp') NOT NULL,
  username        VARCHAR(80)  NOT NULL,
  name            VARCHAR(150) NOT NULL,
  email           VARCHAR(190) NULL,
  mobile          VARCHAR(20)  NULL,
  password_hash   VARCHAR(255) NOT NULL,
  status          ENUM('pending','active','suspended','inactive','rejected','blocked') NOT NULL DEFAULT 'pending',
  failed_logins   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME NULL,
  last_login_at   DATETIME NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Distributors (Team E core entity; distributor_code stays NULL until Admin approves)
CREATE TABLE IF NOT EXISTS distributors (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           BIGINT UNSIGNED NULL UNIQUE,
  distributor_code  VARCHAR(30)  NULL,
  full_name         VARCHAR(150) NOT NULL,
  contact_number    VARCHAR(20)  NOT NULL,
  alt_contact       VARCHAR(20)  NULL,
  email             VARCHAR(190) NOT NULL,
  address           TEXT         NOT NULL,
  pincode           CHAR(6)      NOT NULL,
  terms_accepted    TINYINT(1)   NOT NULL DEFAULT 0,
  terms_accepted_at DATETIME     NULL,
  status            ENUM('pending','approved','rejected','suspended') NOT NULL DEFAULT 'pending',
  admin_note        VARCHAR(500) NULL,
  registered_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at       DATETIME     NULL,
  approved_by       BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_distributor_code (distributor_code),
  KEY idx_distributor_status (status),
  KEY idx_distributor_mobile (contact_number),
  KEY idx_distributor_email (email),
  CONSTRAINT fk_distributors_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_distributors_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Single-use hashed tokens for secure Distributor activation & password reset (§18)
CREATE TABLE IF NOT EXISTS distributor_tokens (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        BIGINT UNSIGNED NOT NULL,
  distributor_id BIGINT UNSIGNED NULL,
  purpose        ENUM('activate','password_reset') NOT NULL,
  token_hash     CHAR(64) NOT NULL,
  expires_at     DATETIME NOT NULL,
  used_at        DATETIME NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dist_token_hash (token_hash),
  KEY idx_dist_token_user (user_id, purpose, expires_at),
  CONSTRAINT fk_dist_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_dist_tokens_dist FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Vendors (includes nullable distributor_id FK so Team E can link vendors)
CREATE TABLE IF NOT EXISTS vendors (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           BIGINT UNSIGNED NULL UNIQUE,
  distributor_id    BIGINT UNSIGNED NULL,
  vendor_code       VARCHAR(30)  NULL,
  business_name     VARCHAR(200) NOT NULL,
  business_category VARCHAR(150) NULL,
  contact_person    VARCHAR(150) NOT NULL,
  contact_number    VARCHAR(20)  NOT NULL,
  alt_contact       VARCHAR(20)  NULL,
  email             VARCHAR(190) NULL,
  address           TEXT         NOT NULL,
  pincode           CHAR(6)      NOT NULL,
  status            ENUM('pending','approved','rejected','suspended') NOT NULL DEFAULT 'pending',
  admin_note        VARCHAR(500) NULL,
  approved_at       DATETIME     NULL,
  approved_by       BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_vendor_code (vendor_code),
  KEY idx_vendors_distributor (distributor_id),
  KEY idx_vendor_status (status),
  CONSTRAINT fk_vendors_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_vendors_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Members (includes nullable vendor_id and distributor_id FKs)
CREATE TABLE IF NOT EXISTS members (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NULL UNIQUE,
  member_code     VARCHAR(40)  NULL,
  vendor_id       BIGINT UNSIGNED NULL,
  distributor_id  BIGINT UNSIGNED NULL,
  card_type       ENUM('health','gold') NOT NULL DEFAULT 'health',
  full_name       VARCHAR(200) NOT NULL,
  mobile          VARCHAR(20)  NOT NULL,
  email           VARCHAR(190) NULL,
  pincode         CHAR(6)      NULL,
  registration_type ENUM('self','vendor','health_awareness') NOT NULL DEFAULT 'self',
  status          ENUM('pending','active','suspended','expired') NOT NULL DEFAULT 'pending',
  registered_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  activation_date DATE         NULL,
  expiry_date     DATE         NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member_code (member_code),
  KEY idx_members_vendor (vendor_id),
  KEY idx_members_distributor (distributor_id),
  KEY idx_members_status (status),
  CONSTRAINT fk_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_members_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_members_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Payments (supports BOTH member and vendor registrations for §9.B/D/E revenue & commission)
CREATE TABLE IF NOT EXISTS payments (
  id                     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_type      ENUM('member_registration','vendor_registration','renewal') NOT NULL DEFAULT 'member_registration',
  member_id              BIGINT UNSIGNED NULL,
  vendor_id              BIGINT UNSIGNED NULL,
  distributor_id         BIGINT UNSIGNED NULL,
  gateway                VARCHAR(50)  NULL,
  gateway_order_id       VARCHAR(100) NULL,
  gateway_transaction_id VARCHAR(100) NULL UNIQUE,
  amount                 DECIMAL(12,2) NOT NULL,
  commissionable_amount  DECIMAL(12,2) NULL,
  payment_method         VARCHAR(50)  NULL,
  status                 ENUM('pending','successful','failed','cancelled','refunded','partially_refunded') NOT NULL DEFAULT 'pending',
  verification_status    ENUM('unverified','verified','failed') NOT NULL DEFAULT 'unverified',
  payment_date           DATETIME     NULL,
  verification_date      DATETIME     NULL,
  refund_status          ENUM('none','requested','pending','completed','failed') NOT NULL DEFAULT 'none',
  refunded_amount        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_payments_dist_date (distributor_id, payment_date),
  KEY idx_payments_status (status, verification_status),
  CONSTRAINT chk_payments_amount CHECK (amount >= 0),
  CONSTRAINT fk_payments_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_payments_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_payments_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Commission Rules (Admin-configurable; seeded with Distributor 10% and Vendor 20%)
CREATE TABLE IF NOT EXISTS commission_rules (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_type     ENUM('distributor','vendor') NOT NULL,
  transaction_type   ENUM('vendor_registration','member_registration','discount') NOT NULL,
  commission_percent DECIMAL(5,2) NOT NULL,
  is_active          TINYINT(1)   NOT NULL DEFAULT 1,
  effective_from     DATE         NOT NULL,
  effective_to       DATE         NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_commission_rule (recipient_type, transaction_type, effective_from),
  CONSTRAINT chk_commission_percent CHECK (commission_percent >= 0 AND commission_percent <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Commission Ledger (includes all 6 Spec §21 statuses & idempotent commission_key)
CREATE TABLE IF NOT EXISTS commission_ledger (
  id                     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_type         ENUM('distributor','vendor') NOT NULL,
  distributor_id         BIGINT UNSIGNED NULL,
  vendor_id              BIGINT UNSIGNED NULL,
  member_id              BIGINT UNSIGNED NULL,
  source_type            ENUM('vendor_registration','member_registration','discount','payment') NOT NULL,
  source_payment_id      BIGINT UNSIGNED NULL,
  commission_rule_id     BIGINT UNSIGNED NULL,
  commission_key         VARCHAR(255) NOT NULL UNIQUE,
  commission_percent     DECIMAL(5,2)  NOT NULL,
  commissionable_amount  DECIMAL(12,2) NOT NULL,
  commission_amount      DECIMAL(12,2) NOT NULL,
  status                 ENUM('pending','approved','payable','paid','reversed','cancelled') NOT NULL DEFAULT 'pending',
  payment_status         ENUM('pending','paid','partially_paid','reversed','cancelled') NOT NULL DEFAULT 'pending',
  calculation_date       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_amount            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  pending_amount         DECIMAL(12,2) NOT NULL,
  payment_reference      VARCHAR(100)  NULL,
  payout_date            DATETIME      NULL,
  calculated_by          BIGINT UNSIGNED NULL,
  notes                  TEXT          NULL,
  created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_cl_dist_date (distributor_id, calculation_date),
  KEY idx_cl_vendor_date (vendor_id, calculation_date),
  KEY idx_cl_status (status, payment_status),
  CONSTRAINT fk_cl_dist FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_cl_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_cl_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_cl_payment FOREIGN KEY (source_payment_id) REFERENCES payments(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_cl_rule FOREIGN KEY (commission_rule_id) REFERENCES commission_rules(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Commission Payouts (§21 settlement history)
CREATE TABLE IF NOT EXISTS commission_payouts (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commission_id    BIGINT UNSIGNED NOT NULL,
  payout_amount    DECIMAL(12,2) NOT NULL,
  payout_status    ENUM('pending','processing','paid','failed','cancelled') NOT NULL DEFAULT 'pending',
  payout_reference VARCHAR(100) NULL,
  payout_date      DATETIME     NULL,
  processed_by     BIGINT UNSIGNED NULL,
  notes            TEXT         NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_payouts_commission (commission_id, payout_status),
  CONSTRAINT chk_payout_amount CHECK (payout_amount > 0),
  CONSTRAINT fk_payouts_commission FOREIGN KEY (commission_id) REFERENCES commission_ledger(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_payouts_processor FOREIGN KEY (processed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Audit Log (compatible with Team G admin_activity_logs)
CREATE TABLE IF NOT EXISTS admin_activity_logs (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_user_id BIGINT UNSIGNED NULL,
  action        VARCHAR(80)  NOT NULL,
  entity_type   VARCHAR(60)  NULL,
  entity_id     VARCHAR(40)  NULL,
  details       TEXT NULL,
  ip_address    VARCHAR(45)  NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aal_created (created_at),
  KEY idx_aal_entity (entity_type, entity_id),
  CONSTRAINT fk_dist_aal_user FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default configurable commission rules (Distributor 10%, Vendor 20%)
INSERT IGNORE INTO commission_rules (recipient_type, transaction_type, commission_percent, is_active, effective_from) VALUES
  ('distributor', 'vendor_registration', 10.00, 1, '2026-01-01'),
  ('distributor', 'member_registration', 10.00, 1, '2026-01-01'),
  ('vendor',      'member_registration', 20.00, 1, '2026-01-01');
