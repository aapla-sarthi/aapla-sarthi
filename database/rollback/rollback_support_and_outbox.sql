-- Rollback 002 & 003 (non-destructive if tables are empty)
DROP TABLE IF EXISTS email_outbox;
DELETE FROM schema_migrations WHERE version = '003_central_email_outbox_and_indexes';

DROP TABLE IF EXISTS support_requests;
DROP TABLE IF EXISTS support_categories;
DELETE FROM schema_migrations WHERE version = '002_public_support_system';
