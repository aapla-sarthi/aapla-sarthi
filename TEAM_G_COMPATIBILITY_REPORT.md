# Team G Compatibility Report

This report records static compatibility findings. It does not claim that
database-backed or HTTP flows passed.

| Area | Shared integration found | Remaining compatibility work |
|---|---|---|
| Database connection | Central connector is `config/db.php`. A source search now finds the only `new PDO()` in that connector. Distributor legacy local settings are bridged into the shared connector; canonical `DB_USERNAME` / `DB_PASSWORD` and legacy `DB_USER` / `DB_PASS` remain accepted. | Verify connection and all module queries on an authorized isolated database. |
| Admin | Admin bootstrap uses central PDO, shared auth/session/CSRF helpers, and the shared `admin` role. Admin login uses the central users/roles tables and establishes the shared session. | Runtime login/dashboard/access tests are blocked. Seeded granular permissions are not enforced by runtime code. |
| Member / cards | Member login uses shared `attempt_login`, role, session, and CSRF helpers. Card/payment PHP uses the shared DB connector. | Registration, card activation, payments, renewals, and regression tests are blocked. Team B does not currently populate or read the schema's `member_cards.plan_id`. |
| ASP | ASP uses central DB/auth helpers; ASP login calls shared `attempt_login`. The duplicate `e()` declaration is guarded, and a CSRF-protected shared-session logout endpoint was added. | ASP application, approval, dashboard, and logout flows are not runtime-tested. |
| Distributor | Distributor portal uses central DB connection, central session identity, shared role guards, and preserves its role-specific verification/lockout workflow. Optional local configuration is retained only as a compatibility source and is passed through the central connector. | Login, approval, admin, commission, payout, and IDOR tests are blocked. Distributor role verification remains a module-owned workflow rather than a call to the shared `attempt_login` helper. |
| Vendor | Vendor pages use the shared connector, central session identity, role guards, CSRF, and shared logout. Vendor login retains its module-specific profile/lockout checks and establishes the central authenticated session. | Vendor registration, login, offline sync, commission, export, and logout flows are not runtime-tested. |
| Discounts | Member/ASP handler uses shared authentication and DB connection. Source schema includes durable request keys, evidence, reconciliation state/history, notification reservations, correction history, card/plan and offer relationships. Transaction triggers create evidence snapshots and maintain reconciliation. | PHP currently does not reference request events, notification reservations, correction history, offer relationships, `member_cards.plan_id`, or `discount_purchases.card_id`. Receipt upload/evidence processing and idempotent notification/retry workflows remain Team D work. Admin correction currently logs to `audit_logs` but does not insert `discount_correction_history`. |
| Notifications / mail | Shared `config/mail.php` reads root environment configuration; the example leaves SMTP values blank. Distributor environment resolution now reads through the shared dotenv helper and honors `MAIL_MAILER`. | SMTP was not configured or tested. No external email was sent. |
| Home / website / PWA | Root entry, shared header/footer, content modules, manifest, and service worker are present in the checkout. | Navigation, service-worker behavior, forms, and browser flows were not executed. |

## Business-rule dependencies

The repository's Distributor documentation and Team G implementation notes contain
conflicting commission attribution rules for Vendor-referred Members. Runtime
commission behavior must be confirmed by the project lead; this task did not
alter commission percentages, attribution, or historical data.

The `permissions` / `role_permissions` tables and seed grants exist, but no
runtime permission-check helper or permission-code use was found. The intended
route/action matrix must be supplied before granular checks can be safely
introduced.

Team F owns offline synchronization. Team D owns discount eligibility, receipt
upload processing, request-event/reservation use, email execution, and Admin
correction-history persistence. No such business rules were added here.
