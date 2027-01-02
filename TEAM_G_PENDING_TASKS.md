# Team G Pending Tasks

## Required before declaring local integration complete

1. Provide/enable the intended local PHP 8.2+ runtime and required extensions:
   `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `curl`, and `openssl`.
2. Provide an authorized, isolated test database and credentials with the
   privileges needed for tables, indexes, foreign keys, views, and triggers.
   Do not use production or shared live data.
3. Retarget reviewed temporary copies of the schema and seed to that test
   database. The committed SQL selects `aapla_sarthi`; changing `.env` alone does
   not retarget SQL imports.
4. Execute and record fresh install, seed, repeat initialization, upgrade on a
   restored copy, trigger, FK/index/unique, and database connection tests.
5. Run PHP lint and the existing Team B/E tests, then role-based and browser
   flows for Admin, Member, ASP, Distributor, Vendor, and modules A–F.
6. Confirm the permission-to-route/action matrix before adding granular
   permission enforcement. Current code uses role checks; permission tables are
   not consumed at runtime.
7. Resolve conflicting commission attribution rules with the project lead
   without changing historical commission data.

## Team dependencies

- **Team B:** new paid-card registrations now save `member_cards.plan_id` when
  the exact active plan row exists. Existing cards with a NULL plan remain
  unassigned until an administrator supplies the authoritative mapping.
- **Team D:** the online entry workflow now reads current verified membership,
  explicit plan/category permissions, partner approval, and active linked
  offers; it binds purchases to `discount_purchases.card_id` and uses the
  existing request-event and submission-evidence tables. Missing or ambiguous
  mappings remain ineligible. Notification delivery/retries, receipt uploads,
  and `discount_correction_history` writes remain pending; Admin review audit
  records continue to use the shared `audit_logs` table.
- **Team D / Team B:** the selected-card association is now explicit for new
  secure-flow purchases. Historical purchases with no card association are
  preserved but cannot be joined into the secure submission flow without a
  verified mapping.
- **Team F:** test offline synchronization and its interaction with discount
  submissions against the isolated database.
- **Database owner:** approve any production change only after a verified backup
  and successful restore/upgrade rehearsal. No live provisioning or SQL
  execution was performed.

## Migration support

There is no general migration runner or migration ledger. The existing
`login_instances` migration is narrow and overlaps the table's
`CREATE TABLE IF NOT EXISTS` in the canonical schema. Before adding a migration
framework, the project owner must choose versioning/order and authorize a test
database; an untested generic runner would not safely upgrade existing schemas.
