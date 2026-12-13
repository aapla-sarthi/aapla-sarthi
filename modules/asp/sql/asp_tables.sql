-- =====================================================================
-- AAPLA SARTHI - AUTHORISED SERVICE PROVIDER (ASP) MODULE TABLES (Team C)
-- ---------------------------------------------------------------------
-- Compatible with Team G's draft schema (modules/admin/sql/admin_draft_tables.sql).
-- Use this for local testing on branch team-c until Team G merges the
-- central database/schema.sql into main.
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role            ENUM('admin','distributor','vendor','member','asp') NOT NULL,
  username        VARCHAR(60)  NOT NULL,
  name            VARCHAR(120) NOT NULL,
  email           VARCHAR(150) NULL,
  password_hash   VARCHAR(255) NOT NULL,
  status          ENUM('active','suspended') NOT NULL DEFAULT 'active',
  failed_logins   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME NULL,
  last_login_at   DATETIME NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_activity_logs (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_user_id INT UNSIGNED NULL,
  action        VARCHAR(80)  NOT NULL,
  entity_type   VARCHAR(60)  NULL,
  entity_id     VARCHAR(40)  NULL,
  details       TEXT NULL,
  ip_address    VARCHAR(45)  NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aal_created (created_at),
  KEY idx_aal_action (action),
  KEY idx_aal_entity (entity_type, entity_id),
  CONSTRAINT fk_asp_aal_user FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_categories (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  cat_group   ENUM('healthcare','general') NOT NULL DEFAULT 'general',
  sort_order  INT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bc_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_subcategories (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id INT UNSIGNED NOT NULL,
  name        VARCHAR(100) NOT NULL,
  sort_order  INT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bsc_cat_name (category_id, name),
  CONSTRAINT fk_bsc_cat FOREIGN KEY (category_id) REFERENCES business_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_providers (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asp_code         VARCHAR(20)  NULL,
  business_name    VARCHAR(150) NOT NULL,
  category_id      INT UNSIGNED NULL,
  subcategory_id   INT UNSIGNED NULL,
  contact_person   VARCHAR(120) NOT NULL,
  contact_number   CHAR(10)     NOT NULL,
  alt_contact      CHAR(10)     NULL,
  email            VARCHAR(150) NULL,
  address          VARCHAR(400) NOT NULL,
  city             VARCHAR(80)  NULL,
  district         VARCHAR(80)  NULL,
  pincode          CHAR(6)      NOT NULL,
  map_url          VARCHAR(500) NULL,
  logo_path        VARCHAR(255) NULL,
  discount_text    VARCHAR(255) NULL,
  discount_percent DECIMAL(5,2) NULL,
  tieup_start      DATE NULL,
  tieup_end        DATE NULL,
  status           ENUM('pending','approved','rejected','suspended','cancelled') NOT NULL DEFAULT 'pending',
  is_published     TINYINT(1) NOT NULL DEFAULT 0,
  source           ENUM('application','admin') NOT NULL DEFAULT 'application',
  admin_note       VARCHAR(500) NULL,
  approved_at      DATETIME NULL,
  approved_by      INT UNSIGNED NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sp_code (asp_code),
  KEY idx_sp_status (status, is_published),
  KEY idx_sp_pincode (pincode),
  KEY idx_sp_city (city),
  KEY idx_sp_cat (category_id),
  CONSTRAINT fk_sp_cat    FOREIGN KEY (category_id)    REFERENCES business_categories(id)    ON DELETE SET NULL,
  CONSTRAINT fk_sp_subcat FOREIGN KEY (subcategory_id) REFERENCES business_subcategories(id) ON DELETE SET NULL,
  CONSTRAINT fk_sp_admin  FOREIGN KEY (approved_by)    REFERENCES users(id)                  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE OR REPLACE VIEW public_partners AS
SELECT sp.id, sp.asp_code, sp.business_name,
       sp.category_id, bc.name AS category_name, bc.cat_group,
       sp.subcategory_id, bsc.name AS subcategory_name,
       sp.contact_number, sp.address, sp.city, sp.district, sp.pincode,
       sp.map_url, sp.logo_path, sp.discount_text, sp.discount_percent,
       sp.tieup_start, sp.tieup_end, sp.approved_at
FROM service_providers sp
LEFT JOIN business_categories    bc  ON bc.id  = sp.category_id
LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
WHERE sp.status = 'approved'
  AND sp.is_published = 1
  AND (sp.tieup_start IS NULL OR sp.tieup_start <= CURDATE())
  AND (sp.tieup_end   IS NULL OR sp.tieup_end   >= CURDATE());

INSERT IGNORE INTO business_categories (name, cat_group, sort_order) VALUES
 ('Clinics and Doctors','healthcare',1),
 ('Medical Stores','healthcare',2),
 ('Diagnostic Centres','healthcare',3),
 ('Hospitals','healthcare',4),
 ('Vegetable Shops','general',10),
 ('Kirana Stores','general',11),
 ('Grocery Stores','general',12),
 ('Beauty Parlours','general',13),
 ('Salons','general',14),
 ('Garages','general',15),
 ('Restaurants','general',16),
 ('Other Approved Businesses','general',99);

INSERT IGNORE INTO business_subcategories (category_id, name, sort_order)
SELECT id, s.name, s.ord FROM business_categories c
JOIN (
  SELECT 'General Physician' name, 1 ord UNION ALL SELECT 'Cardiologist',2 UNION ALL
  SELECT 'Oncologist',3 UNION ALL SELECT 'Pulmonologist',4 UNION ALL
  SELECT 'Paediatrician',5 UNION ALL SELECT 'Gynaecologist',6 UNION ALL
  SELECT 'Orthopaedic',7 UNION ALL SELECT 'Dermatologist',8 UNION ALL
  SELECT 'Neurologist',9 UNION ALL SELECT 'Dentist',10 UNION ALL
  SELECT 'Eye Specialist',11
) s
WHERE c.name = 'Clinics and Doctors';

INSERT IGNORE INTO business_subcategories (category_id, name, sort_order)
SELECT id, s.name, s.ord FROM business_categories c
JOIN (
  SELECT 'Pathology' name, 1 ord UNION ALL SELECT 'MRI',2 UNION ALL
  SELECT 'CT Scan',3 UNION ALL SELECT 'X-Ray',4 UNION ALL SELECT 'Sonography',5
) s
WHERE c.name = 'Diagnostic Centres';
