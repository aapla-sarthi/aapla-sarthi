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

- **Team B:** populate and use `member_cards.plan_id` for plan-aware cards.
  The column and FK exist, but current card PHP has no `plan_id` usage.
- **Team D:** integrate durable request-event/idempotency records, notification
  reservations/retries, receipt upload/evidence handling, offer relationships,
  and `discount_correction_history` writes. Current Admin corrections write
  central audit logs but not the domain correction table. Confirm eligibility
  rules with Team D; none were invented here.
- **Team D / Team B:** confirm how the selected card is associated with a
  discount purchase through `discount_purchases.card_id`.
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
