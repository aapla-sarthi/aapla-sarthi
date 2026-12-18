# Aapla Sarthi Database & Migrations Guide

## Fresh Installation
1. Create the database (`utf8mb4_unicode_ci`):
   ```sql
   CREATE DATABASE aapla_sarthi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
2. Import `database/schema.sql`, then `database/seed.sql`.
3. Apply any versioned migrations in `database/migrations/` in numeric order (`001_...`, `002_...`, `003_...`).

## Upgrading Existing Databases
Run migrations in order (`001` → `002` → `003`). Every migration is tracked in `schema_migrations`.
* `001_commission_cancelled_pending_and_rules.sql`: Adds `'reversed'` status, sets `pending_amount = 0.00` for cancelled/reversed rows, updates `chk_commission_amounts` & triggers, and seeds active 20% Vendor / 10% Distributor rules.
* `002_public_support_system.sql`: Adds `support_categories` (7 default categories) and `support_requests`.
* `003_central_email_outbox_and_indexes.sql`: Adds `email_outbox` for cPanel-compatible background email delivery & retry.

## Rollback Scripts
Corresponding rollback scripts live in `database/rollback/` (`001_rollback.sql`, `002_rollback.sql`, `003_rollback.sql`). Always take a backup (`modules/admin/backup.php` or `mysqldump`) before rolling back.
