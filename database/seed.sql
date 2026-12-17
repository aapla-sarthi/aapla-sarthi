-- Aapla Sarthi safe seed data
-- Compatible with XAMPP (MariaDB) and MySQL Workbench (MySQL 8.0+/9.x)
-- Uses INSERT IGNORE so existing production records are not overwritten.

SET NAMES utf8mb4;

-- Local setup (For cPanel/production: comment out this line and select your DB in phpMyAdmin first)
USE aapla_sarthi;

INSERT IGNORE INTO roles (name, display_name) VALUES
('admin', 'Administrator'),
('super_admin', 'Super Administrator'),
('distributor', 'Distributor'),
('vendor', 'Authorised Vendor'),
('member', 'Member'),
('asp', 'Authorised Service Provider');

INSERT IGNORE INTO languages (code, name, is_default, is_active) VALUES
('en', 'English', TRUE, TRUE),
('mr', 'Marathi', FALSE, TRUE),
('hi', 'Hindi', FALSE, TRUE);

INSERT IGNORE INTO advertisement_locations (code, name) VALUES
('home', 'Home Page'),
('about', 'About Us Page'),
('health_card_registration', 'Health Card Registration Page'),
('gold_card_registration', 'Gold Card Registration Page'),
('vendor_registration', 'Vendor Registration Page'),
('distributor_registration', 'Distributor Registration Page'),
('asp_application', 'ASP Application Page'),
('asp_search', 'ASP Search Page'),
('member_dashboard', 'Member Dashboard'),
('vendor_dashboard', 'Vendor Dashboard'),
('distributor_dashboard', 'Distributor Dashboard'),
('asp_dashboard', 'ASP Dashboard');

INSERT IGNORE INTO website_settings (setting_key, setting_value, setting_group, value_type, is_public) VALUES
('card_activation_days', '30', 'cards', 'integer', TRUE),
('health_card_prefix', 'H', 'cards', 'string', TRUE),
('gold_card_prefix', 'G', 'cards', 'string', TRUE),
('terms_version', '', 'legal', 'string', FALSE);

INSERT IGNORE INTO business_categories (name, description, sort_order, is_active)
SELECT 'Healthcare', 'Healthcare and medical services', 10, TRUE
WHERE NOT EXISTS (SELECT 1 FROM business_categories WHERE parent_id IS NULL AND name = 'Healthcare');

INSERT IGNORE INTO business_categories (name, description, sort_order, is_active)
SELECT 'General Business', 'General approved local businesses', 20, TRUE
WHERE NOT EXISTS (SELECT 1 FROM business_categories WHERE parent_id IS NULL AND name = 'General Business');

INSERT IGNORE INTO business_categories (parent_id, name, sort_order, is_active)
SELECT p.id, c.name, c.sort_order, TRUE
FROM business_categories p
JOIN (
  SELECT 'Clinics and Doctors' AS name, 10 AS sort_order UNION ALL
  SELECT 'Medical Stores', 20 UNION ALL
  SELECT 'Diagnostic Centres', 30 UNION ALL
  SELECT 'Hospitals', 40
) c
WHERE p.name = 'Healthcare' AND p.parent_id IS NULL;

INSERT IGNORE INTO business_categories (parent_id, name, sort_order, is_active)
SELECT p.id, c.name, c.sort_order, TRUE
FROM business_categories p
JOIN (
  SELECT 'Vegetable Shops' AS name, 10 AS sort_order UNION ALL
  SELECT 'Kirana Stores', 20 UNION ALL
  SELECT 'Grocery Stores', 30 UNION ALL
  SELECT 'Beauty Parlours', 40 UNION ALL
  SELECT 'Salons', 50 UNION ALL
  SELECT 'Garages', 60 UNION ALL
  SELECT 'Restaurants', 70 UNION ALL
  SELECT 'Other approved businesses', 80
) c
WHERE p.name = 'General Business' AND p.parent_id IS NULL;

-- Commission percentages are intentionally not seeded here.
-- The Admin team must confirm commissionable bases and effective dates.