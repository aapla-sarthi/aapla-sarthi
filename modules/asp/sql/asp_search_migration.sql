-- =====================================================================
-- AAPLA SARTHI - ASP PUBLIC SEARCH METADATA MIGRATION (Team C)
-- ---------------------------------------------------------------------
-- Run after Team G's database/schema.sql and database/seed.sql.
-- Adds only ASP-specific search metadata absent from Team G's provider table.
-- Idempotent for MySQL 8.0 / MariaDB and safe to run more than once.
-- =====================================================================

SET NAMES utf8mb4;

-- Helper procedure-free idempotent column additions (works on MySQL 8.0 & MariaDB)
SET @db := DATABASE();

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN public_contact VARCHAR(20) NULL AFTER email',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'public_contact');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN public_contact_approved TINYINT(1) NOT NULL DEFAULT 0 AFTER public_contact',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'public_contact_approved');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN locality VARCHAR(100) NULL AFTER address',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'locality');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN latitude DECIMAL(10,7) NULL AFTER pincode',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'latitude');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'longitude');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN open_days VARCHAR(32) NULL AFTER longitude',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'open_days');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN open_time TIME NULL AFTER open_days',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'open_time');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN close_time TIME NULL AFTER open_time',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'close_time');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD COLUMN hours_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER close_time',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND COLUMN_NAME = 'hours_verified');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD KEY idx_sp_locality (locality)',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND INDEX_NAME = 'idx_sp_locality');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE service_providers ADD KEY idx_sp_coords (latitude, longitude)',
  'SELECT 1')
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'service_providers' AND INDEX_NAME = 'idx_sp_coords');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
