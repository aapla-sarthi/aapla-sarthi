# Team G Test Report

## Test results

| Test | Result | Evidence / limitation |
|---|---|---|
| Branch/worktree preservation | PASSED | Branch verified as `team-g`, HEAD `c2e3625`; existing modifications were preserved. |
| `git diff --check` | PASSED | Executed after the code/documentation changes; final result recorded below. |
| Schema/seed source structure | PASSED (static only) | 56 table definitions, zero duplicate table definitions, 26 distinct FK target names all defined, 15 seed insert targets all defined, 11 triggers, two views. This is not SQL execution. |
| Shared PDO source search | PASSED (static only) | Only `config/db.php` contains a `new PDO()` after distributor integration changes. |
| Secret ignore rules | PASSED (static only) | `.env`, module `config.local.php` files, ASP/distributor generated mail logs are ignored; `.env.example` is not ignored. |
| PHP syntax and runtime extension checks | BLOCKED | No PHP CLI/XAMPP PHP executable was available at checked paths. No PHP lint or test suite was run. |
| MySQL connection/server version | BLOCKED | MySQL 8.0.46 executable is installed, but the port-3306 read-only query was rejected without credentials; port 3307 is unavailable. Actual server version is unknown. |
| Fresh schema installation / seed | NOT TESTED | No authorized test DB connection. No SQL was executed. |
| Repeat initialization / existing DB upgrade | NOT TESTED | No isolated database or verified restore was available. No schema/seed/migration was executed. |
| FK/index/unique enforcement and trigger execution | NOT TESTED | Static source presence does not verify server behavior. |
| Authentication/session/role flows | NOT TESTED | No PHP runtime or DB login; no roles were created or impersonated. |
| Admin, member, ASP, distributor, vendor, discount, notification, or PWA E2E | NOT TESTED | No local application runtime was available. No fake records or email traffic were used. |

## Required validation matrix

### Environment

- PHP executable: **BLOCKED** — no PHP CLI/XAMPP PHP found at checked paths.
- Required PHP extensions: **BLOCKED** — no PHP runtime to inspect.
- MySQL availability: **BLOCKED** — MySQL 8.0.46 binary exists; port 3306 rejects
  the credential-free connection and port 3307 is unavailable.
- Server-side MySQL/MariaDB version: **BLOCKED** — binary version is not proof of
  the connected server's version.
- `.env` runtime parsing: **NOT TESTED** — source wiring inspected; PHP execution
  was unavailable.
- Secret-file exclusion: **PASSED (static)** — ignore rules checked; no local
  `.env` or module local secret config was found.

### Database

- Fresh schema install: **NOT TESTED**.
- Seed insertion: **NOT TESTED**.
- Repeat initialization: **NOT TESTED**.
- Existing database upgrade/restore rehearsal: **NOT TESTED**.
- Migration execution: **NOT TESTED**.
- Foreign-key, index, unique constraint enforcement: **NOT TESTED**.
- Trigger creation/execution and view creation: **NOT TESTED**.
- Static table/seed/FK target consistency: **PASSED (static only)**, as detailed
  above; this does not replace execution.

### Application and regression

- PHP syntax validation: **BLOCKED** — no PHP executable.
- Login/password/session/logout for all five roles: **NOT TESTED**.
- Role/permission and protected-page access: **NOT TESTED**.
- Admin dashboard/reports: **NOT TESTED**.
- Member/ASP registration: **NOT TESTED**.
- Distributor/Vendor flows and offline sync: **NOT TESTED**.
- Discount submission, reconciliation, evidence, and Admin correction: **NOT TESTED**.
- Navigation/forms/PWA and Team A–F regressions: **NOT TESTED**.

No behavior test is marked FAILED because none could be executed. This is not a
passing application test result.

## PHP and database availability

- XAMPP PHP and expected PHP executable paths were absent; required extensions
  (`pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `curl`, `openssl`) were not checked.
- The local MySQL client/server binary reports 8.0.46. A server accepted a TCP
  connection on port 3306 but denied the no-password user; a server did not
  accept connections on port 3307.
- No production or existing database was modified.

## Final worktree checks

Executed after the final edits:

- Branch: `team-g`
- HEAD: `c2e3625`
- `git diff --check`: **PASSED**
- `git diff --name-only`:

```powershell
.env.example
.gitignore
README.md
config/db.example.php
config/db.php
modules/asp/dashboard.php
modules/asp/includes/bootstrap.php
modules/distributors/README.md
modules/distributors/config.local.example.php
modules/distributors/includes/bootstrap.php
```

`git status --short` also lists the following new, untracked deliverables:

```text
TEAM_G_COMPATIBILITY_REPORT.md
TEAM_G_INTEGRATION_AUDIT.md
TEAM_G_PENDING_TASKS.md
TEAM_G_TEST_REPORT.md
modules/asp/logout.php
```

These are repository-state checks, not application tests. Nothing was committed
or pushed.
