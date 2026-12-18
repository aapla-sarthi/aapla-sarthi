-- Migration 002: Public Support System (support_categories & support_requests)

CREATE TABLE IF NOT EXISTS support_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_code VARCHAR(60) NOT NULL UNIQUE,
  name_en VARCHAR(120) NOT NULL,
  name_mr VARCHAR(120) NOT NULL,
  name_hi VARCHAR(120) NOT NULL,
  display_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_support_cat_active (is_active, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_reference VARCHAR(30) NOT NULL UNIQUE,
  member_card_id BIGINT UNSIGNED NULL,
  submitted_card_number VARCHAR(40) NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  status ENUM('new','in_progress','resolved','closed') NOT NULL DEFAULT 'new',
  email_status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  resolved_at DATETIME NULL,
  assigned_admin_id BIGINT UNSIGNED NULL,
  internal_notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_support_req_status (status, submitted_at),
  INDEX idx_support_req_cat (category_id),
  INDEX idx_support_req_card (member_card_id),
  CONSTRAINT fk_support_req_card FOREIGN KEY (member_card_id) REFERENCES member_cards(id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_support_req_cat FOREIGN KEY (category_id) REFERENCES support_categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_support_req_admin FOREIGN KEY (assigned_admin_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO support_categories (category_code, name_en, name_mr, name_hi, display_order, is_active) VALUES
  ('home_diagnosis',    'Home Diagnosis',    'घरपोच निदान',           'होम डायग्नोसिस',     1, 1),
  ('medical_store',     'Medical Store',     'मेडिकल स्टोअर',         'मेडिकल स्टोर',       2, 1),
  ('hospital',          'Hospital',          'हॉस्पिटल',               'अस्पताल',            3, 1),
  ('doctor_clinic',     'Doctor / Clinic',   'डॉक्टर / क्लिनिक',       'डॉक्टर / क्लिनिक',   4, 1),
  ('diagnostic_centre', 'Diagnostic Centre', 'डायग्नोस्टिक सेंटर',     'डायग्नोस्टिक सेंटर', 5, 1),
  ('resort',            'Resort',            'रिसॉर्ट',                'रिसॉर्ट',            6, 1),
  ('beauty_parlour',    'Beauty Parlour',    'ब्युटी पार्लर',          'ब्यूटी पार्लर',      7, 1);

INSERT IGNORE INTO schema_migrations (version) VALUES ('002_public_support_system');
