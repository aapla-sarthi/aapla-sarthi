-- Aapla Sarthi safe seed data
-- Compatible with XAMPP (MariaDB 10.4+) and MySQL Workbench (MySQL 8.0+/9.x)
-- Uses INSERT IGNORE so existing production records are not overwritten.

SET NAMES utf8mb4;

-- Local setup (For cPanel/production: comment out this line and select your DB in phpMyAdmin first)
USE aapla_sarthi;

INSERT IGNORE INTO roles (name, display_name, access_scope) VALUES
('admin', 'Administrator', 'internal'),
('distributor', 'Distributor', 'internal'),
('vendor', 'Authorised Vendor', 'internal'),
('member', 'Member', 'public'),
('asp', 'Authorised Service Provider', 'hybrid');

UPDATE roles SET access_scope = 'internal' WHERE name IN ('admin', 'distributor', 'vendor');
UPDATE roles SET access_scope = 'public' WHERE name = 'member';
UPDATE roles SET access_scope = 'hybrid' WHERE name = 'asp';

INSERT IGNORE INTO permissions (code, name, access_scope) VALUES
('public.asp.search', 'Search authorised service providers', 'public'),
('public.health_card.register', 'Register for a Health Card', 'public'),
('public.gold_card.register', 'Register for a Gold Card', 'public'),
('public.health_awareness.register', 'Submit a Free Health Awareness registration', 'public'),
('public.asp.register', 'Submit Authorised Service Provider registration', 'public'),
('internal.distributor.manage', 'Manage distributor registrations', 'internal'),
('internal.vendor.manage', 'Manage vendor registrations', 'internal'),
('internal.admin.operations', 'Use all admin panel operations', 'internal'),
('internal.card.register', 'Create internal and additional card registrations', 'internal'),
('internal.management.crud', 'Use internal edit, create, update and delete operations', 'internal'),
('internal.audit.view', 'View the internal audit panel', 'internal');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.access_scope = 'public'
WHERE r.name IN ('member', 'asp');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.access_scope = 'internal'
WHERE r.name = 'admin';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code = 'internal.distributor.manage'
WHERE r.name = 'distributor';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code = 'internal.vendor.manage'
WHERE r.name = 'vendor';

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

-- Structural configuration defaults (no secrets, no fake contacts; Admin edits values in modules/admin/settings.php & card_plans.php)
INSERT IGNORE INTO website_settings (setting_key, setting_value, setting_group, value_type, is_public) VALUES
('site_name', 'Aapla Sarthi', 'company', 'string', TRUE),
('site_name_marathi', 'आपला सारथी', 'company', 'string', TRUE),
('tagline', 'One Card, Multiple Benefits', 'company', 'string', TRUE),
('tagline_secondary', 'Har Kadam Aapke Saath', 'company', 'string', TRUE),
('card_activation_days', '30', 'cards', 'integer', TRUE),
('health_card_prefix', 'H', 'cards', 'string', TRUE),
('gold_card_prefix', 'G', 'cards', 'string', TRUE),
('addon_resort_card_prefix', 'A', 'cards', 'string', FALSE),
('health_card_amount', '120.00', 'cards', 'decimal', TRUE),
('gold_card_amount', '200.00', 'cards', 'decimal', TRUE),
('maintenance_mode', '0', 'maintenance', 'boolean', TRUE),
('maintenance_message', 'Aapla Sarthi website is under maintenance. Please check back soon.', 'maintenance', 'text', TRUE),
('terms_version', '', 'legal', 'string', FALSE);

INSERT IGNORE INTO gallery_photos (title, description, image_path, category, display_order, is_active) VALUES
('Aapla Sarthi Community Event', 'Community awareness and registration event', 'assets/uploads/gallery/community-event.jpg', 'Events', 10, TRUE),
('Health Card Registration Camp', 'Health card registration camp in progress', 'assets/uploads/gallery/health-card-camp.jpg', 'Health Camps', 20, TRUE);

INSERT IGNORE INTO announcements (title, content, attachment_path, publish_at, expires_at, status) VALUES
('Welcome to Aapla Sarthi', 'Welcome to Aapla Sarthi. Explore available member, vendor and service provider facilities.', NULL, CURRENT_TIMESTAMP, NULL, 'published'),
('Health Card Registration Open', 'New health card registrations are now available. Please complete verification and submit the required details.', NULL, CURRENT_TIMESTAMP, NULL, 'published');

INSERT IGNORE INTO faqs (question, answer, category, display_order, is_active) VALUES
('How do I register for an Aapla Sarthi card?', 'Complete the member registration form and submit the required details for verification.', 'Registration', 10, TRUE),
('Who can become an authorised vendor?', 'Approved local businesses that meet the project requirements can apply as authorised vendors.', 'Vendors', 20, TRUE),
('How can I find an authorised service provider?', 'Use the authorised service provider search to view providers by category and location.', 'Service Providers', 30, TRUE);

INSERT IGNORE INTO videos (title, description, video_url, thumbnail_path, category, display_order, is_active) VALUES
('Aapla Sarthi Introduction', 'Introduction to Aapla Sarthi services and benefits.', 'https://www.youtube.com/watch?v=example', 'assets/uploads/videos/aapla-sarthi-introduction.jpg', 'Introduction', 10, TRUE),
('Member Registration Guide', 'Step-by-step guide for member registration.', 'https://www.youtube.com/watch?v=example-member-guide', 'assets/uploads/videos/member-registration-guide.jpg', 'Tutorial', 20, TRUE);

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

-- Approved client baseline commission rates (historical ledger entries are never altered)
INSERT IGNORE INTO commission_rules (recipient_type, transaction_type, commission_percent, is_active, effective_from, effective_to) VALUES
('vendor', 'member_registration', 20.00, TRUE, '2025-01-01', NULL),
('distributor', 'member_registration', 10.00, TRUE, '2025-01-01', NULL),
('distributor', 'vendor_registration', 10.00, TRUE, '2025-01-01', NULL);

-- Expandable database-driven Support Categories (Requirements 5 & 12)
INSERT IGNORE INTO support_categories (name, is_active, display_order) VALUES
('Home Diagnosis', TRUE, 10),
('Medical Store', TRUE, 20),
('Hospital', TRUE, 30),
('Doctor / Clinic', TRUE, 40),
('Diagnostic Centre', TRUE, 50),
('Resort', TRUE, 60),
('Beauty Parlour', TRUE, 70),
('Other Support Categories', TRUE, 80);
