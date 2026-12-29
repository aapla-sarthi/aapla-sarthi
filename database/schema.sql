-- Aapla Sarthi central database schema
-- Compatible with XAMPP (MariaDB) and MySQL Workbench (MySQL 8.0+/9.x)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;

-- Local setup (For cPanel/production: comment out these 3 lines and select your DB in phpMyAdmin first)
CREATE DATABASE IF NOT EXISTS aapla_sarthi
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE aapla_sarthi;

CREATE TABLE IF NOT EXISTS roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(30) NOT NULL UNIQUE,
  display_name VARCHAR(60) NOT NULL,
  access_scope ENUM('public','internal','hybrid') NOT NULL DEFAULT 'internal',
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_roles_access_scope (access_scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'roles'
    AND COLUMN_NAME = 'access_scope'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE roles ADD COLUMN access_scope ENUM(''public'',''internal'',''hybrid'') NOT NULL DEFAULT ''internal'' AFTER display_name',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'roles'
    AND INDEX_NAME = 'idx_roles_access_scope'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE roles ADD INDEX idx_roles_access_scope (access_scope)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NULL,
  mobile VARCHAR(20) NULL,
  password_hash VARCHAR(255) NOT NULL,
  status ENUM('pending','active','inactive','rejected','blocked') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_users_email (email),
  UNIQUE KEY uk_users_mobile (mobile)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_roles (
  user_id BIGINT UNSIGNED NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, role_id),
  INDEX idx_user_roles_role (role_id),
  CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(100) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  access_scope ENUM('public','internal') NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_permissions_scope_active (access_scope, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, permission_id),
  INDEX idx_role_permissions_permission (permission_id),
  CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS distributors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL UNIQUE,
  distributor_code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  mobile VARCHAR(20) NOT NULL,
  email VARCHAR(190) NULL,
  address TEXT NULL,
  pincode VARCHAR(10) NULL,
  approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  activation_status ENUM('inactive','active','blocked') NOT NULL DEFAULT 'inactive',
  registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at DATETIME NULL,
  approved_by BIGINT UNSIGNED NULL,
  rejection_reason TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_distributors_mobile (mobile),
  INDEX idx_distributors_email (email),
  INDEX idx_distributors_status (approval_status, activation_status),
  CONSTRAINT fk_distributors_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_distributors_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vendors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL UNIQUE,
  distributor_id BIGINT UNSIGNED NULL,
  vendor_code VARCHAR(30) NOT NULL UNIQUE,
  business_name VARCHAR(200) NOT NULL,
  business_category VARCHAR(150) NULL,
  contact_person VARCHAR(150) NOT NULL,
  contact_number VARCHAR(20) NOT NULL,
  alternate_number VARCHAR(20) NULL,
  address TEXT NOT NULL,
  pincode VARCHAR(10) NOT NULL,
  email VARCHAR(190) NULL,
  application_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  activation_status ENUM('inactive','active','blocked') NOT NULL DEFAULT 'inactive',
  approved_at DATETIME NULL,
  approved_by BIGINT UNSIGNED NULL,
  rejection_reason TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_vendors_distributor (distributor_id),
  INDEX idx_vendors_contact (contact_number),
  INDEX idx_vendors_email (email),
  INDEX idx_vendors_search (business_name, pincode),
  INDEX idx_vendors_status (approval_status, activation_status),
  CONSTRAINT fk_vendors_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_vendors_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_vendors_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id BIGINT UNSIGNED NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_categories_parent_name (parent_id, name),
  INDEX idx_categories_active_sort (is_active, sort_order),
  CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES business_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_providers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL UNIQUE,
  asp_code VARCHAR(30) NULL UNIQUE,
  business_name VARCHAR(200) NOT NULL,
  category_id BIGINT UNSIGNED NULL,
  subcategory_id BIGINT UNSIGNED NULL,
  contact_person VARCHAR(150) NOT NULL,
  contact_number VARCHAR(20) NOT NULL,
  alternate_number VARCHAR(20) NULL,
  address TEXT NOT NULL,
  pincode VARCHAR(10) NOT NULL,
  email VARCHAR(190) NULL,
  -- Tie-up listing details (Admin Dashboard: client tie-up requirements)
  city VARCHAR(100) NULL,
  district VARCHAR(100) NULL,
  map_url VARCHAR(500) NULL,
  logo_path VARCHAR(500) NULL,
  discount_text VARCHAR(255) NULL,
  discount_percent DECIMAL(5,2) NULL,
  tieup_start DATE NULL,
  tieup_end DATE NULL,
  is_published BOOLEAN NOT NULL DEFAULT FALSE,
  application_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  activation_status ENUM('inactive','active','blocked') NOT NULL DEFAULT 'inactive',
  approved_at DATETIME NULL,
  approved_by BIGINT UNSIGNED NULL,
  rejection_reason TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_asp_search (approval_status, activation_status, pincode, business_name),
  INDEX idx_asp_public (approval_status, activation_status, is_published, tieup_start, tieup_end),
  INDEX idx_asp_contact (contact_number),
  INDEX idx_asp_category (category_id, subcategory_id),
  INDEX idx_asp_location (city, district),
  INDEX idx_asp_tieup_end (tieup_end),
  CONSTRAINT fk_asp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_asp_category FOREIGN KEY (category_id) REFERENCES business_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_asp_subcategory FOREIGN KEY (subcategory_id) REFERENCES business_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_asp_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public tie-up listing (Admin Dashboard: client tie-up requirements).
-- Only approved, active, published partners inside their tie-up dates appear,
-- so expired, cancelled or blocked tie-ups are hidden automatically.
-- Public ASP search / partner profile pages should read from this view.
CREATE OR REPLACE VIEW public_partners AS
SELECT sp.id, sp.asp_code, sp.business_name,
       sp.category_id, c.name AS category_name,
       sp.subcategory_id, sc.name AS subcategory_name,
       sp.contact_number, sp.address, sp.city, sp.district, sp.pincode,
       sp.map_url, sp.logo_path, sp.discount_text, sp.discount_percent,
       sp.tieup_start, sp.tieup_end, sp.approved_at
FROM service_providers sp
LEFT JOIN business_categories c  ON c.id  = sp.category_id
LEFT JOIN business_categories sc ON sc.id = sp.subcategory_id
WHERE sp.approval_status = 'approved'
  AND sp.activation_status = 'active'
  AND sp.is_published = TRUE
  AND (sp.tieup_start IS NULL OR sp.tieup_start <= CURDATE())
  AND (sp.tieup_end IS NULL OR sp.tieup_end >= CURDATE());

CREATE TABLE IF NOT EXISTS members (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL UNIQUE,
  member_code VARCHAR(40) NOT NULL UNIQUE,
  vendor_id BIGINT UNSIGNED NULL,
  distributor_id BIGINT UNSIGNED NULL,
  full_name VARCHAR(200) NOT NULL,
  date_of_birth DATE NULL,
  gender ENUM('male','female','other','prefer_not_to_say') NULL,
  mobile VARCHAR(20) NOT NULL,
  alternate_mobile VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  address TEXT NOT NULL,
  landmark VARCHAR(150) NULL,
  district VARCHAR(100) NULL,
  district_code VARCHAR(10) NULL,
  pincode VARCHAR(10) NOT NULL,
  photograph_path VARCHAR(500) NULL,
  registration_type ENUM('self','vendor','health_awareness') NOT NULL DEFAULT 'self',
  status ENUM('pending','approved','active','inactive','rejected','blocked') NOT NULL DEFAULT 'pending',
  terms_accepted BOOLEAN NOT NULL DEFAULT FALSE,
  terms_accepted_at DATETIME NULL,
  registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_members_mobile (mobile),
  INDEX idx_members_vendor (vendor_id),
  INDEX idx_members_distributor (distributor_id),
  INDEX idx_members_pincode (pincode),
  INDEX idx_members_district_code (district_code),
  INDEX idx_members_status (status),
  CONSTRAINT fk_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_members_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_members_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_identification_documents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id BIGINT UNSIGNED NOT NULL,
  document_type ENUM('birth_certificate','aadhaar','pan','election_card','ration_card','domicile','marriage_certificate','other') NOT NULL,
  document_reference VARCHAR(255) NULL,
  file_path VARCHAR(500) NULL,
  verified_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  verified_at DATETIME NULL,
  verified_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_member_documents_member (member_id),
  INDEX idx_member_documents_status (verified_status),
  CONSTRAINT fk_member_documents_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_member_documents_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_registrations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id BIGINT UNSIGNED NOT NULL,
  vendor_id BIGINT UNSIGNED NULL,
  distributor_id BIGINT UNSIGNED NULL,
  registration_type ENUM('self','vendor','health_awareness') NOT NULL,
  card_type ENUM('none','health','gold','diagnostic','addon_resort') NOT NULL,
  process_scope ENUM('public','internal') NOT NULL DEFAULT 'public',
  created_by BIGINT UNSIGNED NULL,
  status ENUM('pending','successful','failed','cancelled','refunded') NOT NULL DEFAULT 'pending',
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  registration_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  activation_date DATETIME NULL,
  expiry_date DATE NULL,
  terms_accepted BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_registrations_member (member_id),
  INDEX idx_registrations_vendor (vendor_id),
  INDEX idx_registrations_distributor (distributor_id),
  INDEX idx_registrations_status_date (status, registration_date),
  INDEX idx_registrations_scope_status (process_scope, status),
  CONSTRAINT chk_registration_amount CHECK (amount >= 0),
  CONSTRAINT fk_registrations_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_registrations_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_registrations_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_registrations_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_registrations'
    AND COLUMN_NAME = 'process_scope'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE member_registrations ADD COLUMN process_scope ENUM(''public'',''internal'') NOT NULL DEFAULT ''public'' AFTER card_type',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_registrations'
    AND COLUMN_NAME = 'created_by'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE member_registrations ADD COLUMN created_by BIGINT UNSIGNED NULL AFTER process_scope',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE member_registrations
  MODIFY COLUMN card_type ENUM('none','health','gold','diagnostic','addon_resort') NOT NULL,
  MODIFY COLUMN process_scope ENUM('public','internal') NOT NULL DEFAULT 'public';

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_registrations'
    AND INDEX_NAME = 'idx_registrations_scope_status'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE member_registrations ADD INDEX idx_registrations_scope_status (process_scope, status)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @constraint_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_registrations'
    AND CONSTRAINT_NAME = 'fk_registrations_created_by'
);
SET @sql = IF(@constraint_exists = 0,
  'ALTER TABLE member_registrations ADD CONSTRAINT fk_registrations_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS member_cards (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id BIGINT UNSIGNED NOT NULL UNIQUE,
  member_id BIGINT UNSIGNED NOT NULL,
  card_type ENUM('health','gold','diagnostic','addon_resort') NOT NULL,
  card_number VARCHAR(40) NOT NULL UNIQUE,
  verification_token VARCHAR(128) NOT NULL UNIQUE,
  qr_code_path VARCHAR(500) NULL,
  pdf_path VARCHAR(500) NULL,
  generation_status ENUM('pending','generated','failed') NOT NULL DEFAULT 'pending',
  status ENUM('pending','inactive','active','expired','blocked','cancelled') NOT NULL DEFAULT 'pending',
  registration_date DATETIME NOT NULL,
  payment_date DATETIME NULL,
  activation_date DATETIME NULL,
  expiry_date DATE NULL,
  generated_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_member_card_type (member_id, card_type),
  INDEX idx_cards_status_activation (status, activation_date),
  INDEX idx_cards_expiry (expiry_date),
  CONSTRAINT chk_card_prefix CHECK (
    (card_type = 'health' AND card_number LIKE 'H%')
    OR
    (card_type = 'gold' AND card_number LIKE 'G%')
    OR
    (card_type = 'diagnostic' AND card_number LIKE 'D%')
    OR
    (card_type = 'addon_resort' AND card_number LIKE 'A%')
  ),
  CONSTRAINT fk_member_cards_registration FOREIGN KEY (registration_id) REFERENCES member_registrations(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_member_cards_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE member_cards
  MODIFY COLUMN card_type ENUM('health','gold','diagnostic','addon_resort') NOT NULL;

SET @constraint_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_cards'
    AND CONSTRAINT_NAME = 'chk_card_prefix'
);
SET @sql = IF(@constraint_exists > 0,
  'ALTER TABLE member_cards DROP  CONSTRAINT chk_card_prefix',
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

CREATE TABLE IF NOT EXISTS card_renewals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  card_id BIGINT UNSIGNED NOT NULL,
  registration_id BIGINT UNSIGNED NULL,
  old_expiry_date DATE NULL,
  new_expiry_date DATE NULL,
  renewal_status ENUM('pending','successful','failed','cancelled') NOT NULL DEFAULT 'pending',
  renewed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_card_renewals_card (card_id),
  INDEX idx_card_renewals_card_status (card_id, renewal_status, renewed_at),
  INDEX idx_card_renewals_status (renewal_status),
  CONSTRAINT fk_card_renewals_card FOREIGN KEY (card_id) REFERENCES member_cards(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_card_renewals_registration FOREIGN KEY (registration_id) REFERENCES member_registrations(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS health_awareness_registrations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id BIGINT UNSIGNED NULL,
  survey_code VARCHAR(40) NOT NULL UNIQUE,
  registration_for ENUM('self','other') NOT NULL DEFAULT 'self',
  executive_code VARCHAR(40) NULL,
  registration_category VARCHAR(100) NULL,
  full_name VARCHAR(200) NOT NULL,
  date_of_birth DATE NULL,
  is_minor BOOLEAN NOT NULL DEFAULT FALSE,
  guardian_details JSON NULL,
  mobile VARCHAR(20) NOT NULL,
  alternate_mobile VARCHAR(20) NULL,
  short_address TEXT NULL,
  district_code VARCHAR(10) NULL,
  qualification VARCHAR(100) NULL,
  employment_status VARCHAR(100) NULL,
  vehicle VARCHAR(100) NULL,
  submitted_details JSON NULL,
  card_pdf_path VARCHAR(500) NULL,
  status ENUM('submitted','processed','cancelled') NOT NULL DEFAULT 'submitted',
  registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_awareness_mobile (mobile),
  INDEX idx_awareness_status_date (status, registered_at),
  CONSTRAINT fk_awareness_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  gateway VARCHAR(50) NULL,
  gateway_order_id VARCHAR(100) NULL,
  gateway_transaction_id VARCHAR(100) NULL UNIQUE,
  amount DECIMAL(12,2) NOT NULL,
  payment_method VARCHAR(50) NULL,
  status ENUM('pending','successful','failed','cancelled','refunded','partially_refunded') NOT NULL DEFAULT 'pending',
  verification_status ENUM('unverified','verified','failed') NOT NULL DEFAULT 'unverified',
  payment_date DATETIME NULL,
  verification_date DATETIME NULL,
  refund_status ENUM('none','requested','pending','completed','failed') NOT NULL DEFAULT 'none',
  refunded_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_payments_registration (registration_id),
  INDEX idx_payments_gateway_order (gateway_order_id),
  INDEX idx_payments_member_status (member_id, status),
  INDEX idx_payments_date_status (payment_date, status),
  CONSTRAINT chk_payments_amount CHECK (amount >= 0),
  CONSTRAINT chk_payments_refunded_amount CHECK (refunded_amount >= 0 AND refunded_amount <= amount),
  CONSTRAINT fk_payments_registration FOREIGN KEY (registration_id) REFERENCES member_registrations(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_payments_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_refunds (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT UNSIGNED NOT NULL,
  gateway_refund_id VARCHAR(100) NULL UNIQUE,
  amount DECIMAL(12,2) NOT NULL,
  status ENUM('pending','completed','failed','cancelled') NOT NULL DEFAULT 'pending',
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  reason TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_payment_refunds_payment_status (payment_id, status),
  CONSTRAINT chk_payment_refunds_amount CHECK (amount > 0),
  CONSTRAINT fk_payment_refunds_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_purchases (
  purchase_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_reference VARCHAR(100) NOT NULL UNIQUE,
  member_id BIGINT UNSIGNED NULL,
  asp_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_discount_purchases_member (member_id),
  INDEX idx_discount_purchases_asp (asp_id),
  CONSTRAINT chk_discount_purchase_party CHECK (member_id IS NOT NULL OR asp_id IS NOT NULL),
  CONSTRAINT fk_discount_purchases_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_discount_purchases_asp FOREIGN KEY (asp_id) REFERENCES service_providers(id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT UNSIGNED NOT NULL,
  reference_id VARCHAR(100) NOT NULL UNIQUE,
  form_token VARCHAR(128) NOT NULL UNIQUE,
  invoice_number VARCHAR(100) NULL,
  entry_mode ENUM('member','ASP') NOT NULL,
  entered_by BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  asp_id BIGINT UNSIGNED NULL,
  bill_amount DECIMAL(12,2) NOT NULL,
  discount_amount DECIMAL(12,2) NOT NULL,
  payable_amount DECIMAL(12,2) NOT NULL,
  discount_percent DECIMAL(7,2) NOT NULL,
  status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  verified_by BIGINT UNSIGNED NULL,
  verified_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_discount_purchase_entry_mode (purchase_id, entry_mode),
  INDEX idx_discounts_member_status (member_id, status),
  INDEX idx_discounts_asp_status (asp_id, status),
  INDEX idx_discounts_entered_by (entered_by),
  INDEX idx_discounts_created (created_at),
  CONSTRAINT chk_discount_bill CHECK (bill_amount > 0),
  CONSTRAINT chk_discount_amount CHECK (discount_amount >= 0 AND discount_amount <= bill_amount),
  CONSTRAINT chk_discount_payable CHECK (payable_amount = bill_amount - discount_amount),
  CONSTRAINT chk_discount_percent CHECK (discount_percent = ROUND(discount_amount * 100 / bill_amount, 2)),
  CONSTRAINT chk_discount_entry CHECK (
    (entry_mode = 'member' AND member_id IS NOT NULL AND asp_id IS NULL)
    OR
    (entry_mode = 'ASP' AND asp_id IS NOT NULL AND member_id IS NULL)
  ),
  CONSTRAINT fk_discounts_entered_by FOREIGN KEY (entered_by) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discounts_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_discounts_asp FOREIGN KEY (asp_id) REFERENCES service_providers(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_discounts_verified_by FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_discounts_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_submission_reminders (
  reminder_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT UNSIGNED NOT NULL,
  recipient_type ENUM('member','ASP') NOT NULL,
  reminder_status ENUM('pending','sent','failed','paused') NOT NULL DEFAULT 'pending',
  reminder_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_reminder_sent_at DATETIME NULL,
  next_reminder_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_discount_reminder_purchase_recipient (purchase_id, recipient_type),
  INDEX idx_discount_reminders_due (reminder_status, next_reminder_at),
  CONSTRAINT fk_discount_reminders_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_submission_reminder_attempts (
  attempt_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reminder_id BIGINT UNSIGNED NOT NULL,
  attempt_number INT UNSIGNED NOT NULL,
  attempt_status ENUM('sent','failed') NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_discount_reminder_attempt_number (reminder_id, attempt_number),
  INDEX idx_discount_reminder_attempts_date (reminder_id, attempted_at),
  CONSTRAINT fk_discount_reminder_attempts_reminder FOREIGN KEY (reminder_id) REFERENCES discount_submission_reminders(reminder_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_rules (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_type ENUM('distributor','vendor') NOT NULL,
  transaction_type ENUM('vendor_registration','member_registration','discount') NOT NULL,
  commission_percent DECIMAL(5,2) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_commission_rule (recipient_type, transaction_type, effective_from),
  CONSTRAINT chk_commission_percent CHECK (commission_percent >= 0 AND commission_percent <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_type ENUM('distributor','vendor') NOT NULL,
  distributor_id BIGINT UNSIGNED NULL,
  vendor_id BIGINT UNSIGNED NULL,
  source_type ENUM('vendor_registration','member_registration','discount','payment') NOT NULL,
  source_registration_id BIGINT UNSIGNED NULL,
  source_payment_id BIGINT UNSIGNED NULL,
  source_discount_id BIGINT UNSIGNED NULL,
  commission_rule_id BIGINT UNSIGNED NULL,
  commission_key VARCHAR(255) NULL UNIQUE,
  commission_percent DECIMAL(5,2) NOT NULL,
  commissionable_amount DECIMAL(12,2) NOT NULL,
  commission_amount DECIMAL(12,2) NOT NULL,
  status ENUM('pending','approved','paid','cancelled') NOT NULL DEFAULT 'pending',
  payment_status ENUM('pending','paid','partially_paid','cancelled') NOT NULL DEFAULT 'pending',
  calculation_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  pending_amount DECIMAL(12,2) NOT NULL,
  payment_reference VARCHAR(100) NULL,
  calculated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_commissions_recipient_status (recipient_type, status),
  INDEX idx_commissions_source (source_type, source_payment_id, source_registration_id),
  INDEX idx_commissions_distributor (distributor_id),
  INDEX idx_commissions_vendor (vendor_id),
  INDEX idx_commissions_date_status (calculation_date, payment_status),
  CONSTRAINT chk_commission_recipient CHECK (
    (recipient_type = 'distributor' AND distributor_id IS NOT NULL AND vendor_id IS NULL)
    OR
    (recipient_type = 'vendor' AND vendor_id IS NOT NULL AND distributor_id IS NULL)
  ),
  CONSTRAINT chk_commission_amounts CHECK (
    commissionable_amount >= 0
    AND commission_amount >= 0
    AND paid_amount >= 0
    AND pending_amount = commission_amount - paid_amount
  ),
  CONSTRAINT fk_commissions_distributor FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_commissions_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_commissions_registration FOREIGN KEY (source_registration_id) REFERENCES member_registrations(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_commissions_payment FOREIGN KEY (source_payment_id) REFERENCES payments(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_commissions_discount FOREIGN KEY (source_discount_id) REFERENCES discount_transactions(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_commissions_rule FOREIGN KEY (commission_rule_id) REFERENCES commission_rules(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_commissions_calculated_by FOREIGN KEY (calculated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_payouts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commission_id BIGINT UNSIGNED NOT NULL,
  payout_amount DECIMAL(12,2) NOT NULL,
  payout_status ENUM('pending','processing','paid','failed','cancelled') NOT NULL DEFAULT 'pending',
  payout_reference VARCHAR(100) NULL,
  payout_date DATETIME NULL,
  processed_by BIGINT UNSIGNED NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_payouts_commission_status (commission_id, payout_status),
  CONSTRAINT chk_payout_amount CHECK (payout_amount > 0),
  CONSTRAINT fk_payouts_commission FOREIGN KEY (commission_id) REFERENCES commission_ledger(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_payouts_processor FOREIGN KEY (processed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS banners (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  image_path VARCHAR(500) NOT NULL,
  button_text VARCHAR(100) NULL,
  destination_url VARCHAR(500) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  start_date DATETIME NULL,
  end_date DATETIME NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_banners_schedule (is_active, start_date, end_date, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS advertisements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  image_path VARCHAR(500) NOT NULL,
  destination_url VARCHAR(500) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  start_date DATETIME NULL,
  end_date DATETIME NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  sliding_interval_seconds INT UNSIGNED NOT NULL DEFAULT 5,
  click_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_advertisements_schedule (is_active, start_date, end_date, display_order),
  CONSTRAINT chk_ad_interval CHECK (sliding_interval_seconds > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS advertisement_locations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS advertisement_location_map (
  advertisement_id BIGINT UNSIGNED NOT NULL,
  location_id BIGINT UNSIGNED NOT NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (advertisement_id, location_id),
  INDEX idx_ad_location_order (location_id, is_active, display_order),
  CONSTRAINT fk_ad_map_ad FOREIGN KEY (advertisement_id) REFERENCES advertisements(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_ad_map_location FOREIGN KEY (location_id) REFERENCES advertisement_locations(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS social_links (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  platform VARCHAR(50) NOT NULL,
  url VARCHAR(500) NOT NULL,
  icon_identifier VARCHAR(100) NULL,
  display_location VARCHAR(100) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_social_location_platform (platform, display_location),
  INDEX idx_social_active_order (is_active, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS languages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(10) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  is_default BOOLEAN NOT NULL DEFAULT FALSE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS translations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  language_id BIGINT UNSIGNED NOT NULL,
  translation_key VARCHAR(150) NOT NULL,
  translation_value TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_translation (language_id, translation_key),
  CONSTRAINT fk_translations_language FOREIGN KEY (language_id) REFERENCES languages(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS website_settings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  setting_key VARCHAR(150) NOT NULL UNIQUE,
  setting_value TEXT NULL,
  setting_group VARCHAR(100) NULL,
  value_type ENUM('string','text','integer','decimal','boolean','json') NOT NULL DEFAULT 'string',
  is_public BOOLEAN NOT NULL DEFAULT FALSE,
  updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_settings_group (setting_group),
  INDEX idx_settings_public (is_public, setting_group),
  CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  purpose ENUM('password_reset','activation') NOT NULL DEFAULT 'password_reset',
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_password_reset_token_hash (token_hash),
  INDEX idx_password_reset_user_expiry (user_id, expires_at),
  INDEX idx_password_reset_purpose_expiry (user_id, purpose, used_at, expires_at),
  INDEX idx_password_reset_expiry (expires_at),
  CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gallery_photos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  image_path VARCHAR(500) NOT NULL,
  category VARCHAR(100) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_gallery_title (title),
  INDEX idx_gallery_active_category_order (is_active, category, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  content TEXT NOT NULL,
  attachment_path VARCHAR(500) NULL,
  publish_at DATETIME NULL,
  expires_at DATETIME NULL,
  status ENUM('draft','published','inactive') NOT NULL DEFAULT 'draft',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_announcement_title (title),
  INDEX idx_announcements_status_schedule (status, publish_at, expires_at),
  CONSTRAINT fk_announcement_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faqs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  question VARCHAR(255) NOT NULL,
  answer TEXT NOT NULL,
  category VARCHAR(100) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_faq_question (question),
  INDEX idx_faqs_active_category_order (is_active, category, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS videos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  video_url VARCHAR(500) NOT NULL,
  thumbnail_path VARCHAR(500) NULL,
  category VARCHAR(100) NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_video_url (video_url),
  INDEX idx_videos_active_category_order (is_active, category, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL,
  message TEXT NOT NULL,
  notification_type VARCHAR(50) NOT NULL DEFAULT 'general',
  is_read BOOLEAN NOT NULL DEFAULT FALSE,
  read_at DATETIME NULL,
  related_reference VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notifications_user_unread_created (user_id, is_read, created_at),
  INDEX idx_notifications_user_created (user_id, created_at),
  CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_email VARCHAR(190) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  subject VARCHAR(255) NOT NULL,
  email_type VARCHAR(100) NOT NULL DEFAULT 'general',
  status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  error_message TEXT NULL,
  sent_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_email_logs_user_created (user_id, created_at),
  INDEX idx_email_logs_status_created (status, created_at),
  INDEX idx_email_logs_type_created (email_type, created_at),
  INDEX idx_email_logs_recipient (recipient_email),
  CONSTRAINT fk_email_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  description TEXT NULL,
  module VARCHAR(100) NOT NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_system_logs_user_created (user_id, created_at),
  INDEX idx_system_logs_module_created (module, created_at),
  INDEX idx_system_logs_action_created (action, created_at),
  CONSTRAINT fk_system_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  module VARCHAR(100) NOT NULL,
  access_scope ENUM('public','internal') NOT NULL DEFAULT 'internal',
  record_id VARCHAR(100) NULL,
  previous_values JSON NULL,
  new_values JSON NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  request_method VARCHAR(10) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_module_record (module, record_id),
  INDEX idx_audit_user_date (user_id, created_at),
  INDEX idx_audit_action_date (action, created_at),
  INDEX idx_audit_scope_action_date (access_scope, action, created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Team G authentication: one database record per PHP login session.
CREATE TABLE IF NOT EXISTS login_instances (
  login_instance_id CHAR(64) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  role VARCHAR(30) NOT NULL,
  session_id_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  INDEX idx_login_instances_user_revoked (user_id, revoked_at),
  INDEX idx_login_instances_role_revoked (role, revoked_at),
  INDEX idx_login_instances_activity (last_activity_at),
  CONSTRAINT fk_login_instances_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'audit_logs'
    AND COLUMN_NAME = 'access_scope'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE audit_logs ADD COLUMN access_scope ENUM(''public'',''internal'') NOT NULL DEFAULT ''internal'' AFTER module',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE audit_logs
  MODIFY COLUMN access_scope ENUM('public','internal') NOT NULL DEFAULT 'internal';

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'audit_logs'
    AND INDEX_NAME = 'idx_audit_scope_action_date'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE audit_logs ADD INDEX idx_audit_scope_action_date (access_scope, action, created_at)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Durable idempotency/replay evidence. The unique key prevents concurrent
-- duplicate processing; application code remains responsible for locking and
-- interpreting the stored result.
CREATE TABLE IF NOT EXISTS discount_request_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_key VARCHAR(128) NOT NULL,
  purchase_id BIGINT UNSIGNED NULL,
  transaction_id BIGINT UNSIGNED NULL,
  request_source VARCHAR(50) NOT NULL DEFAULT 'web',
  request_status ENUM('received','processed','duplicate','failed','cancelled') NOT NULL DEFAULT 'received',
  result_reference VARCHAR(100) NULL,
  processing_result JSON NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_discount_request_key (request_key),
  INDEX idx_discount_request_purchase (purchase_id),
  INDEX idx_discount_request_transaction (transaction_id),
  INDEX idx_discount_request_status_created (request_status, created_at),
  CONSTRAINT fk_discount_request_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_discount_request_transaction FOREIGN KEY (transaction_id) REFERENCES discount_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Immutable original submission and receipt metadata. Receipt files are never
-- stored in SQL; only application storage references and file metadata live here.
CREATE TABLE IF NOT EXISTS discount_submission_evidence (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  transaction_id BIGINT UNSIGNED NOT NULL UNIQUE,
  purchase_id BIGINT UNSIGNED NOT NULL,
  submitted_by BIGINT UNSIGNED NOT NULL,
  submitted_as ENUM('member','ASP') NOT NULL,
  original_invoice_number VARCHAR(100) NULL,
  original_bill_amount DECIMAL(12,2) NOT NULL,
  original_discount_amount DECIMAL(12,2) NOT NULL,
  original_payable_amount DECIMAL(12,2) NOT NULL,
  original_discount_percent DECIMAL(7,2) NOT NULL,
  original_payload JSON NULL,
  receipt_filename VARCHAR(255) NULL,
  receipt_storage_reference VARCHAR(500) NULL,
  receipt_mime_type VARCHAR(100) NULL,
  receipt_file_size_bytes BIGINT UNSIGNED NULL,
  receipt_status ENUM('none','pending','received','verified','rejected') NOT NULL DEFAULT 'none',
  evidence_status ENUM('submitted','corrected','verified','rejected') NOT NULL DEFAULT 'submitted',
  submitted_at DATETIME NOT NULL,
  verified_by BIGINT UNSIGNED NULL,
  verified_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_discount_evidence_purchase (purchase_id),
  INDEX idx_discount_evidence_submitter_status (submitted_by, evidence_status),
  INDEX idx_discount_evidence_receipt_status (receipt_status),
  CONSTRAINT chk_discount_evidence_bill CHECK (original_bill_amount > 0),
  CONSTRAINT chk_discount_evidence_discount CHECK (original_discount_amount >= 0 AND original_discount_amount <= original_bill_amount),
  CONSTRAINT chk_discount_evidence_payable CHECK (original_payable_amount = original_bill_amount - original_discount_amount),
  CONSTRAINT chk_discount_evidence_percent CHECK (original_discount_percent = ROUND(original_discount_amount * 100 / original_bill_amount, 2)),
  CONSTRAINT fk_discount_evidence_transaction FOREIGN KEY (transaction_id) REFERENCES discount_transactions(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_evidence_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_evidence_submitter FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_evidence_verified_by FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve the original values of existing transaction rows once, without
-- replacing or inventing evidence. Receipt metadata remains NULL until an
-- application upload is associated with the same transaction.
INSERT IGNORE INTO discount_submission_evidence (
  transaction_id, purchase_id, submitted_by, submitted_as,
  original_invoice_number, original_bill_amount, original_discount_amount,
  original_payable_amount, original_discount_percent, original_payload,
  receipt_status, evidence_status, submitted_at, verified_by, verified_at
)
SELECT
  dt.id, dt.purchase_id, dt.entered_by, dt.entry_mode,
  dt.invoice_number, dt.bill_amount, dt.discount_amount,
  dt.payable_amount, dt.discount_percent,
  JSON_OBJECT(
    'invoice_number', dt.invoice_number,
    'bill_amount', dt.bill_amount,
    'discount_amount', dt.discount_amount,
    'payable_amount', dt.payable_amount,
    'discount_percent', dt.discount_percent,
    'entry_mode', dt.entry_mode,
    'status', dt.status,
    'submitted_at', dt.created_at
  ),
  'none',
  CASE dt.status
    WHEN 'verified' THEN 'verified'
    WHEN 'rejected' THEN 'rejected'
    ELSE 'submitted'
  END,
  dt.created_at,
  dt.verified_by,
  dt.verified_at
FROM discount_transactions dt
WHERE NOT EXISTS (
  SELECT 1 FROM discount_submission_evidence e
  WHERE e.transaction_id = dt.id
);

-- Domain-specific Admin correction history, linked to the central audit log.
CREATE TABLE IF NOT EXISTS discount_correction_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT UNSIGNED NOT NULL,
  transaction_id BIGINT UNSIGNED NULL,
  evidence_id BIGINT UNSIGNED NULL,
  admin_user_id BIGINT UNSIGNED NOT NULL,
  previous_values JSON NULL,
  corrected_values JSON NULL,
  correction_reason TEXT NOT NULL,
  previous_reconciliation_status VARCHAR(30) NULL,
  updated_reconciliation_status VARCHAR(30) NULL,
  previous_verification_status VARCHAR(30) NULL,
  updated_verification_status VARCHAR(30) NULL,
  audit_log_id BIGINT UNSIGNED NULL,
  corrected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_discount_correction_purchase (purchase_id, corrected_at),
  INDEX idx_discount_correction_transaction (transaction_id),
  INDEX idx_discount_correction_admin (admin_user_id, corrected_at),
  CONSTRAINT fk_discount_correction_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_correction_transaction FOREIGN KEY (transaction_id) REFERENCES discount_transactions(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_correction_evidence FOREIGN KEY (evidence_id) REFERENCES discount_submission_evidence(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_correction_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_correction_audit FOREIGN KEY (audit_log_id) REFERENCES audit_logs(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_reconciliation_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT UNSIGNED NOT NULL,
  member_submission_received BOOLEAN NOT NULL,
  asp_submission_received BOOLEAN NOT NULL,
  previous_status VARCHAR(30) NULL,
  updated_status VARCHAR(30) NOT NULL,
  reconciliation_details JSON NULL,
  reconciled_by BIGINT UNSIGNED NULL,
  reconciled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_discount_reconciliation_purchase (purchase_id, reconciled_at),
  INDEX idx_discount_reconciliation_status (updated_status, reconciled_at),
  CONSTRAINT fk_discount_reconciliation_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_reconciliation_user FOREIGN KEY (reconciled_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reserve notifications once, with a unique event/recipient key, before any
-- worker or repeated request attempts to send it. This table complements rather
-- than replaces notifications and email_logs.
CREATE TABLE IF NOT EXISTS discount_notification_reservations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reservation_key VARCHAR(255) NOT NULL,
  event_type VARCHAR(100) NOT NULL,
  recipient_user_id BIGINT UNSIGNED NULL,
  recipient_email VARCHAR(190) NULL,
  purchase_id BIGINT UNSIGNED NULL,
  transaction_id BIGINT UNSIGNED NULL,
  evidence_id BIGINT UNSIGNED NULL,
  notification_id BIGINT UNSIGNED NULL,
  email_log_id BIGINT UNSIGNED NULL,
  scheduled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reservation_status ENUM('reserved','claimed','completed','cancelled','failed') NOT NULL DEFAULT 'reserved',
  sending_status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  retry_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_attempt_at DATETIME NULL,
  sent_at DATETIME NULL,
  failure_details TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_discount_notification_reservation (reservation_key),
  INDEX idx_discount_notification_due (reservation_status, sending_status, scheduled_at),
  INDEX idx_discount_notification_purchase (purchase_id),
  INDEX idx_discount_notification_recipient (recipient_user_id, recipient_email),
  CONSTRAINT fk_discount_notification_user FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_discount_notification_purchase FOREIGN KEY (purchase_id) REFERENCES discount_purchases(purchase_id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_discount_notification_transaction FOREIGN KEY (transaction_id) REFERENCES discount_transactions(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_discount_notification_evidence FOREIGN KEY (evidence_id) REFERENCES discount_submission_evidence(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_discount_notification_notification FOREIGN KEY (notification_id) REFERENCES notifications(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_discount_notification_email FOREIGN KEY (email_log_id) REFERENCES email_logs(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS database_backup_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  backup_name VARCHAR(255) NOT NULL,
  storage_reference VARCHAR(500) NOT NULL,
  backup_type ENUM('full','schema','data','partial') NOT NULL DEFAULT 'full',
  status ENUM('started','completed','failed') NOT NULL DEFAULT 'started',
  file_size_bytes BIGINT UNSIGNED NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL,
  initiated_by BIGINT UNSIGNED NULL,
  error_message TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_backup_status_started (status, started_at),
  CONSTRAINT fk_backup_initiated_by FOREIGN KEY (initiated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tie_up_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_reference VARCHAR(40) NOT NULL UNIQUE,
  submission_token VARCHAR(64) NOT NULL UNIQUE,
  requester_name VARCHAR(150) NOT NULL,
  mobile VARCHAR(20) NOT NULL,
  area_pincode VARCHAR(150) NOT NULL,
  business_category VARCHAR(150) NOT NULL,
  business_name VARCHAR(200) NULL,
  suggestions TEXT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  rejection_reason TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_tie_up_requests_status_submitted (status, submitted_at),
  INDEX idx_tie_up_requests_mobile (mobile),
  INDEX idx_tie_up_requests_area_pincode (area_pincode),
  INDEX idx_tie_up_requests_business_name (business_name),
  CONSTRAINT fk_tie_up_requests_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  display_order INT UNSIGNED NOT NULL DEFAULT 100,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_support_cat_active_order (is_active, display_order, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_reference VARCHAR(40) NOT NULL UNIQUE,
  id_card_number VARCHAR(50) NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  category_name_snapshot VARCHAR(120) NOT NULL,
  member_card_id BIGINT UNSIGNED NULL,
  card_verification_state ENUM('verified_active','verified_inactive','unverified_public') NOT NULL DEFAULT 'unverified_public',
  status ENUM('pending','in_progress','resolved','rejected') NOT NULL DEFAULT 'pending',
  email_status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  email_log_id BIGINT UNSIGNED NULL,
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status_updated_at DATETIME NULL,
  status_updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_support_req_card (id_card_number),
  INDEX idx_support_req_cat (category_id),
  INDEX idx_support_req_status_date (status, submitted_at),
  INDEX idx_support_req_email_status (email_status),
  CONSTRAINT fk_support_req_category FOREIGN KEY (category_id) REFERENCES support_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_support_req_card FOREIGN KEY (member_card_id) REFERENCES member_cards(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_support_req_email_log FOREIGN KEY (email_log_id) REFERENCES email_logs(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_support_req_updated_by FOREIGN KEY (status_updated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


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
  CONSTRAINT chk_card_plan_price CHECK (price >= 0 AND (renewal_price IS NULL OR renewal_price >= 0)),
  CONSTRAINT chk_card_plan_validity CHECK (validity_months > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS card_plan_categories (
  plan_id BIGINT UNSIGNED NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (plan_id, category_id),
  INDEX idx_card_plan_categories_category (category_id),
  CONSTRAINT fk_card_plan_categories_plan FOREIGN KEY (plan_id) REFERENCES card_plans(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_card_plan_categories_category FOREIGN KEY (category_id) REFERENCES business_categories(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Purchased cards preserve the selected card plan. Existing cards remain NULL
-- until Team B/Admin supplies the authoritative plan; no plan is guessed.
SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_cards'
    AND COLUMN_NAME = 'plan_id'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE member_cards ADD COLUMN plan_id BIGINT UNSIGNED NULL AFTER card_type',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_cards'
    AND INDEX_NAME = 'idx_member_cards_plan'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE member_cards ADD INDEX idx_member_cards_plan (plan_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @constraint_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'member_cards'
    AND CONSTRAINT_NAME = 'fk_member_cards_plan'
);
SET @sql = IF(@constraint_exists = 0,
  'ALTER TABLE member_cards ADD CONSTRAINT fk_member_cards_plan FOREIGN KEY (plan_id) REFERENCES card_plans(id) ON DELETE RESTRICT ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Purchase evidence can link a discount purchase to the exact purchased card.
SET @column_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'discount_purchases'
    AND COLUMN_NAME = 'card_id'
);
SET @sql = IF(@column_exists = 0,
  'ALTER TABLE discount_purchases ADD COLUMN card_id BIGINT UNSIGNED NULL AFTER asp_id',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'discount_purchases'
    AND INDEX_NAME = 'idx_discount_purchases_card'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE discount_purchases ADD INDEX idx_discount_purchases_card (card_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @constraint_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'discount_purchases'
    AND CONSTRAINT_NAME = 'fk_discount_purchases_card'
);
SET @sql = IF(@constraint_exists = 0,
  'ALTER TABLE discount_purchases ADD CONSTRAINT fk_discount_purchases_card FOREIGN KEY (card_id) REFERENCES member_cards(id) ON DELETE RESTRICT ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Reconciliation state is denormalized for reliable list/report queries.
-- The source of truth remains discount_transactions.
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discount_purchases' AND COLUMN_NAME = 'member_submission_received') = 0,
  'ALTER TABLE discount_purchases ADD COLUMN member_submission_received BOOLEAN NOT NULL DEFAULT FALSE AFTER card_id',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discount_purchases' AND COLUMN_NAME = 'asp_submission_received') = 0,
  'ALTER TABLE discount_purchases ADD COLUMN asp_submission_received BOOLEAN NOT NULL DEFAULT FALSE AFTER member_submission_received',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discount_purchases' AND COLUMN_NAME = 'reconciliation_status') = 0,
  'ALTER TABLE discount_purchases ADD COLUMN reconciliation_status ENUM(''pending'',''matched'',''mismatch'',''missing_member'',''missing_asp'',''neither_submitted'') NOT NULL DEFAULT ''pending'' AFTER asp_submission_received',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discount_purchases' AND COLUMN_NAME = 'reconciliation_at') = 0,
  'ALTER TABLE discount_purchases ADD COLUMN reconciliation_at DATETIME NULL AFTER reconciliation_status',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discount_purchases' AND COLUMN_NAME = 'reconciled_by') = 0,
  'ALTER TABLE discount_purchases ADD COLUMN reconciled_by BIGINT UNSIGNED NULL AFTER reconciliation_at',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @index_exists = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'discount_purchases'
    AND INDEX_NAME = 'idx_discount_purchases_reconciliation'
);
SET @sql = IF(@index_exists = 0,
  'ALTER TABLE discount_purchases ADD INDEX idx_discount_purchases_reconciliation (reconciliation_status, reconciliation_at)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @constraint_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'discount_purchases'
    AND CONSTRAINT_NAME = 'fk_discount_purchases_reconciled_by'
);
SET @sql = IF(@constraint_exists = 0,
  'ALTER TABLE discount_purchases ADD CONSTRAINT fk_discount_purchases_reconciled_by FOREIGN KEY (reconciled_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Backfill purchase reconciliation flags and status from existing transactions.
-- This is a migration calculation only; later application/Admin changes should
-- maintain the history table and the flags.
UPDATE discount_purchases dp
SET
  member_submission_received = EXISTS (
    SELECT 1 FROM discount_transactions dt
    WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member'
  ),
  asp_submission_received = EXISTS (
    SELECT 1 FROM discount_transactions dt
    WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP'
  ),
  reconciliation_status = CASE
    WHEN NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id)
      THEN 'neither_submitted'
    WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
      AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
      THEN 'missing_asp'
    WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
      AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
      THEN 'missing_member'
    WHEN EXISTS (
      SELECT 1
      FROM discount_transactions m
      JOIN discount_transactions a ON a.purchase_id = m.purchase_id AND a.entry_mode = 'ASP'
      WHERE m.purchase_id = dp.purchase_id
        AND m.entry_mode = 'member'
        AND (m.bill_amount <> a.bill_amount
          OR m.discount_amount <> a.discount_amount)
    ) THEN 'mismatch'
    ELSE 'matched'
  END,
  reconciliation_at = COALESCE(reconciliation_at, CURRENT_TIMESTAMP);

-- Neutral relationship structures for Team D offers. No eligibility or offer
-- amounts are seeded here; Team D/other teams supply authoritative rules.
CREATE TABLE IF NOT EXISTS discount_offers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  offer_code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(200) NOT NULL,
  description TEXT NULL,
  discount_percent DECIMAL(7,2) NULL,
  category_id BIGINT UNSIGNED NULL,
  asp_id BIGINT UNSIGNED NULL,
  valid_from DATETIME NULL,
  valid_until DATETIME NULL,
  status ENUM('draft','active','inactive','expired') NOT NULL DEFAULT 'draft',
  is_active BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_discount_offers_status_active (status, is_active, valid_from, valid_until),
  INDEX idx_discount_offers_category (category_id),
  INDEX idx_discount_offers_asp (asp_id),
  CONSTRAINT chk_discount_offer_percent CHECK (discount_percent IS NULL OR (discount_percent >= 0 AND discount_percent <= 100)),
  CONSTRAINT chk_discount_offer_dates CHECK (valid_until IS NULL OR valid_from IS NULL OR valid_until >= valid_from),
  CONSTRAINT fk_discount_offers_category FOREIGN KEY (category_id) REFERENCES business_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_discount_offers_asp FOREIGN KEY (asp_id) REFERENCES service_providers(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_offer_card_plans (
  offer_id BIGINT UNSIGNED NOT NULL,
  plan_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (offer_id, plan_id),
  INDEX idx_discount_offer_card_plan (plan_id),
  CONSTRAINT fk_discount_offer_card_plans_offer FOREIGN KEY (offer_id) REFERENCES discount_offers(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_discount_offer_card_plans_plan FOREIGN KEY (plan_id) REFERENCES card_plans(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_offer_asp_services (
  offer_id BIGINT UNSIGNED NOT NULL,
  asp_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (offer_id, asp_id),
  INDEX idx_discount_offer_asp_services_asp (asp_id),
  CONSTRAINT fk_discount_offer_asp_services_offer FOREIGN KEY (offer_id) REFERENCES discount_offers(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_discount_offer_asp_services_asp FOREIGN KEY (asp_id) REFERENCES service_providers(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



DELIMITER //

DROP TRIGGER IF EXISTS trg_discount_purchases_before_update//
CREATE TRIGGER trg_discount_purchases_before_update
BEFORE UPDATE ON discount_purchases
FOR EACH ROW
BEGIN
  IF ((OLD.member_id IS NOT NULL AND NOT (OLD.member_id <=> NEW.member_id))
      OR (OLD.asp_id IS NOT NULL AND NOT (OLD.asp_id <=> NEW.asp_id)))
    AND EXISTS (SELECT 1 FROM discount_transactions WHERE purchase_id = OLD.purchase_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase participants cannot change after a submission exists';
  END IF;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_before_insert//
CREATE TRIGGER trg_discount_transactions_before_insert
BEFORE INSERT ON discount_transactions
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM discount_purchases dp
    WHERE dp.purchase_id = NEW.purchase_id
      AND (
        (NEW.entry_mode = 'member' AND dp.member_id = NEW.member_id AND NEW.member_id IS NOT NULL AND NEW.asp_id IS NULL)
        OR
        (NEW.entry_mode = 'ASP' AND dp.asp_id = NEW.asp_id AND NEW.asp_id IS NOT NULL AND NEW.member_id IS NULL)
      )
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submission party must match the purchase participant';
  END IF;

  IF NEW.bill_amount > 0 THEN
    SET NEW.payable_amount = NEW.bill_amount - NEW.discount_amount;
    SET NEW.discount_percent = ROUND(NEW.discount_amount * 100 / NEW.bill_amount, 2);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_before_update//
CREATE TRIGGER trg_discount_transactions_before_update
BEFORE UPDATE ON discount_transactions
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM discount_purchases dp
    WHERE dp.purchase_id = NEW.purchase_id
      AND (
        (NEW.entry_mode = 'member' AND dp.member_id = NEW.member_id AND NEW.member_id IS NOT NULL AND NEW.asp_id IS NULL)
        OR
        (NEW.entry_mode = 'ASP' AND dp.asp_id = NEW.asp_id AND NEW.asp_id IS NOT NULL AND NEW.member_id IS NULL)
      )
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submission party must match the purchase participant';
  END IF;

  IF NEW.bill_amount > 0 THEN
    SET NEW.payable_amount = NEW.bill_amount - NEW.discount_amount;
    SET NEW.discount_percent = ROUND(NEW.discount_amount * 100 / NEW.bill_amount, 2);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_after_insert_evidence//
CREATE TRIGGER trg_discount_transactions_after_insert_evidence
AFTER INSERT ON discount_transactions
FOR EACH ROW
BEGIN
  INSERT IGNORE INTO discount_submission_evidence (
    transaction_id, purchase_id, submitted_by, submitted_as,
    original_invoice_number, original_bill_amount, original_discount_amount,
    original_payable_amount, original_discount_percent, original_payload,
    receipt_status, evidence_status, submitted_at, verified_by, verified_at
  ) VALUES (
    NEW.id, NEW.purchase_id, NEW.entered_by, NEW.entry_mode,
    NEW.invoice_number, NEW.bill_amount, NEW.discount_amount,
    NEW.payable_amount, NEW.discount_percent,
    JSON_OBJECT(
      'invoice_number', NEW.invoice_number,
      'bill_amount', NEW.bill_amount,
      'discount_amount', NEW.discount_amount,
      'payable_amount', NEW.payable_amount,
      'discount_percent', NEW.discount_percent,
      'entry_mode', NEW.entry_mode,
      'status', NEW.status,
      'submitted_at', NEW.created_at
    ),
    'none',
    CASE NEW.status
      WHEN 'verified' THEN 'verified'
      WHEN 'rejected' THEN 'rejected'
      ELSE 'submitted'
    END,
    NEW.created_at,
    NEW.verified_by,
    NEW.verified_at
  );

  UPDATE discount_purchases dp
  SET dp.member_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt
        WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member'
      ),
      dp.asp_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt
        WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP'
      ),
      dp.reconciliation_status = CASE
        WHEN NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id)
          THEN 'neither_submitted'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          THEN 'missing_asp'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          THEN 'missing_member'
        WHEN EXISTS (
          SELECT 1
          FROM discount_transactions m
          JOIN discount_transactions a ON a.purchase_id = m.purchase_id AND a.entry_mode = 'ASP'
          WHERE m.purchase_id = dp.purchase_id
            AND m.entry_mode = 'member'
            AND (m.bill_amount <> a.bill_amount OR m.discount_amount <> a.discount_amount)
        ) THEN 'mismatch'
        ELSE 'matched'
      END,
      dp.reconciliation_at = CURRENT_TIMESTAMP
  WHERE dp.purchase_id = NEW.purchase_id;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_after_update_reconciliation//
CREATE TRIGGER trg_discount_transactions_after_update_reconciliation
AFTER UPDATE ON discount_transactions
FOR EACH ROW
BEGIN
  UPDATE discount_submission_evidence e
  SET e.evidence_status = CASE NEW.status
        WHEN 'verified' THEN 'verified'
        WHEN 'rejected' THEN 'rejected'
        ELSE e.evidence_status
      END,
      e.verified_by = NEW.verified_by,
      e.verified_at = NEW.verified_at
  WHERE e.transaction_id = NEW.id;

  IF OLD.purchase_id <> NEW.purchase_id THEN
    UPDATE discount_purchases dp
    SET dp.member_submission_received = EXISTS (
          SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member'
        ),
        dp.asp_submission_received = EXISTS (
          SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP'
        ),
        dp.reconciliation_status = 'pending',
        dp.reconciliation_at = CURRENT_TIMESTAMP
    WHERE dp.purchase_id = OLD.purchase_id;
  END IF;

  UPDATE discount_purchases dp
  SET dp.member_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member'
      ),
      dp.asp_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP'
      ),
      dp.reconciliation_status = CASE
        WHEN NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id)
          THEN 'neither_submitted'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          THEN 'missing_asp'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          THEN 'missing_member'
        WHEN EXISTS (
          SELECT 1
          FROM discount_transactions m
          JOIN discount_transactions a ON a.purchase_id = m.purchase_id AND a.entry_mode = 'ASP'
          WHERE m.purchase_id = dp.purchase_id
            AND m.entry_mode = 'member'
            AND (m.bill_amount <> a.bill_amount OR m.discount_amount <> a.discount_amount)
        ) THEN 'mismatch'
        ELSE 'matched'
      END,
      dp.reconciliation_at = CURRENT_TIMESTAMP
  WHERE dp.purchase_id = NEW.purchase_id;
END//

DROP TRIGGER IF EXISTS trg_discount_transactions_after_delete_reconciliation//
CREATE TRIGGER trg_discount_transactions_after_delete_reconciliation
AFTER DELETE ON discount_transactions
FOR EACH ROW
BEGIN
  UPDATE discount_purchases dp
  SET dp.member_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member'
      ),
      dp.asp_submission_received = EXISTS (
        SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP'
      ),
      dp.reconciliation_status = CASE
        WHEN NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id)
          THEN 'neither_submitted'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          THEN 'missing_asp'
        WHEN EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'ASP')
          AND NOT EXISTS (SELECT 1 FROM discount_transactions dt WHERE dt.purchase_id = dp.purchase_id AND dt.entry_mode = 'member')
          THEN 'missing_member'
        WHEN EXISTS (
          SELECT 1
          FROM discount_transactions m
          JOIN discount_transactions a ON a.purchase_id = m.purchase_id AND a.entry_mode = 'ASP'
          WHERE m.purchase_id = dp.purchase_id
            AND m.entry_mode = 'member'
            AND (m.bill_amount <> a.bill_amount OR m.discount_amount <> a.discount_amount)
        ) THEN 'mismatch'
        ELSE 'matched'
      END,
      dp.reconciliation_at = CURRENT_TIMESTAMP
  WHERE dp.purchase_id = OLD.purchase_id;
END//

DROP TRIGGER IF EXISTS trg_discount_purchases_after_update_reconciliation//
CREATE TRIGGER trg_discount_purchases_after_update_reconciliation
AFTER UPDATE ON discount_purchases
FOR EACH ROW
BEGIN
  IF OLD.member_submission_received <> NEW.member_submission_received
     OR OLD.asp_submission_received <> NEW.asp_submission_received
     OR OLD.reconciliation_status <> NEW.reconciliation_status THEN
    INSERT INTO discount_reconciliation_history (
      purchase_id,
      member_submission_received,
      asp_submission_received,
      previous_status,
      updated_status,
      reconciliation_details,
      reconciled_by,
      reconciled_at
    ) VALUES (
      NEW.purchase_id,
      NEW.member_submission_received,
      NEW.asp_submission_received,
      OLD.reconciliation_status,
      NEW.reconciliation_status,
      JSON_OBJECT(
        'member_submission_received', NEW.member_submission_received,
        'asp_submission_received', NEW.asp_submission_received
      ),
      NEW.reconciled_by,
      COALESCE(NEW.reconciliation_at, CURRENT_TIMESTAMP)
    );
  END IF;
END//

DROP TRIGGER IF EXISTS trg_commission_ledger_before_insert//
CREATE TRIGGER trg_commission_ledger_before_insert
BEFORE INSERT ON commission_ledger
FOR EACH ROW
BEGIN
  SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;
  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':', COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':', COALESCE(NEW.source_registration_id, NEW.source_payment_id, NEW.source_discount_id, 0)
  );
END//

DROP TRIGGER IF EXISTS trg_commission_ledger_before_update//
CREATE TRIGGER trg_commission_ledger_before_update
BEFORE UPDATE ON commission_ledger
FOR EACH ROW
BEGIN
  SET NEW.pending_amount = NEW.commission_amount - NEW.paid_amount;
  SET NEW.commission_key = CONCAT(
    NEW.recipient_type, ':', COALESCE(NEW.distributor_id, NEW.vendor_id, 0), ':',
    NEW.source_type, ':', COALESCE(NEW.source_registration_id, NEW.source_payment_id, NEW.source_discount_id, 0)
  );
END//

DROP TRIGGER IF EXISTS trg_member_cards_before_insert//
CREATE TRIGGER trg_member_cards_before_insert
BEFORE INSERT ON member_cards
FOR EACH ROW
BEGIN
  IF NEW.activation_date IS NULL THEN
    SET NEW.activation_date = DATE_ADD(NEW.registration_date, INTERVAL 30 DAY);
  END IF;
END//

DROP TRIGGER IF EXISTS trg_member_cards_before_update//
CREATE TRIGGER trg_member_cards_before_update
BEFORE UPDATE ON member_cards
FOR EACH ROW
BEGIN
  IF NEW.activation_date IS NULL THEN
    SET NEW.activation_date = DATE_ADD(NEW.registration_date, INTERVAL 30 DAY);
  END IF;
END//

DELIMITER ;

CREATE OR REPLACE VIEW discount_purchase_submission_status AS
SELECT
  dp.purchase_id,
  dp.purchase_reference,
  dp.member_id,
  dp.asp_id,
  dp.card_id,
  dp.member_submission_received,
  dp.asp_submission_received,
  dp.reconciliation_status,
  dp.reconciliation_at,
  CASE WHEN COALESCE(ds.member_submitted, 0) = 1 THEN 'submitted' ELSE 'pending' END AS member_submission_status,
  CASE WHEN COALESCE(ds.asp_submitted, 0) = 1 THEN 'submitted' ELSE 'pending' END AS asp_submission_status,
  CASE
    WHEN COALESCE(ds.member_submitted, 0) = 1 AND COALESCE(ds.asp_submitted, 0) = 1 THEN 'both_submitted'
    WHEN COALESCE(ds.member_submitted, 0) = 1 THEN 'asp_pending'
    WHEN COALESCE(ds.asp_submitted, 0) = 1 THEN 'member_pending'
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
) ds ON ds.purchase_id = dp.purchase_id;