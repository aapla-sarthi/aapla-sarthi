-- Non-destructive migration for Tie-up Requests (Task 1)
-- Compatible with XAMPP (MariaDB) and MySQL 8.0+
-- Safe to run on an existing database: uses CREATE TABLE IF NOT EXISTS and preserves all existing data.

SET NAMES utf8mb4;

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
