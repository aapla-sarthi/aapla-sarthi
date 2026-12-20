# Team G Integration Audit

## Status

The working branch is `team-g` at `c2e3625`. The repository already contained
uncommitted database-environment edits when this audit began; those edits were
preserved and extended. No branch, schema, seed, database, or Git history changes
were made.

This audit combines targeted source inspection and static searches. It is not a
runtime certification: PHP is unavailable in the current environment and the
local MySQL endpoint rejects the available credential-free connection.

## Findings

| Severity | Finding | Status / disposition |
|---|---|---|
| CRITICAL | ASP bootstrap declared a second unguarded global `e()` after loading shared `config/auth.php`, which loads `config/security.php` and defines `e()`. This prevents ASP requests from bootstrapping. | Fixed by guarding the module fallback helper. PHP execution is unavailable, so the fix was not runtime-tested. |
| HIGH | ASP dashboard had no public ASP logout endpoint, although the shared admin layout already offered logout. | Added POST + CSRF logout via shared `require_role`, `logout_user`, session restart, and audit helpers. Not runtime-tested. |
| HIGH | Distributor bootstrap could bypass the shared PDO connector and silently use module defaults/direct PDO. Its environment reads also bypassed the root `.env` loader. | Fixed to route module-local compatibility values through `config/db.php`, remove local DB defaults, and use the shared dotenv helper for relevant settings. |
| HIGH | `schema.sql` and `seed.sql` hardcode `USE aapla_sarthi`; setting `DB_NAME` alone does not target a test database. | Documented isolated temporary SQL copies; committed schema and seed were not changed. |
| HIGH | No migration ledger/runner was found. There is one narrow `login_instances` migration, while `schema.sql` contains selected conditional alterations, backfills, and trigger/view replacement. | Documented as a manual, backup-and-restore-tested upgrade process. Production upgrade safety remains unverified. |
| HIGH | The Team D database structures are present, but PHP does not reference `discount_request_events`, `discount_notification_reservations`, or `discount_correction_history`; offer relationship tables are also not referenced. Existing Admin corrections write central audit entries but not the domain correction-history table. | Remains Team D integration work; no Team D backend was rewritten. |
| HIGH | `member_cards.plan_id` and `discount_purchases.card_id` exist in the schema, but card/discount module PHP contains no matching `plan_id`/`card_id` usage. Existing cards cannot be assumed to have a plan assigned. | Remains a Team B / Team D compatibility dependency. No plan is guessed or backfilled. |
| HIGH | `permissions` and `role_permissions` are seeded, but no runtime `has_permission` / `require_permission` checks were found. Current guards enforce roles. | Permission-to-route policy is unspecified; no business rule was invented. |
| MEDIUM | The README contained obsolete Team G merge/Team F branch instructions and commit/push guidance. | Replaced with current shared setup and authorization-safe guidance. |
| MEDIUM | Root ignore rules did not cover all local `.env.*`, Team module `config.local.php`, or generated mail logs. | Added ignore rules. Existing module-specific ignore rules remain intact. |
| MEDIUM | Existing documentation describes conflicting Distributor/Vendor commission attribution rules. | No commission rules were changed; project-lead clarification is required. |

## Database source inspection

Static inspection found 56 `CREATE TABLE` definitions, no duplicate table
definitions, 26 distinct foreign-key target table names with no missing target
definition, 15 distinct seed insert targets all defined by the schema, 11 trigger
definitions, and two views. No stored procedures were found. These are source
checks only; MySQL did not execute the files.

The schema includes the discount request/evidence/reconciliation/notification/
correction tables, offer relationships, purchased-card-to-plan column, foreign
keys, unique keys, and triggers. This confirms source presence, not successful
creation or behavior on the local server.

## Environment discovered

- `.env` was absent; no DB environment-variable names were present in the process.
- The MySQL client/server executable reports MySQL Community Server 8.0.46. This
  does not establish the version of the process listening on port 3306.
- A read-only connection attempt to `127.0.0.1:3306` was denied for the
  credential-free `root` attempt. Port 3307 refused the connection.
- PHP/XAMPP PHP was not available at the checked paths; `pdo_mysql` and other
  PHP extensions could not be inspected.

## Files changed

See `TEAM_G_TEST_REPORT.md` for the exact changed-file list and validation
results. No `database/schema.sql` or `database/seed.sql` edits were made.
