# Aapla Sarthi – Dynamic Web Platform

Official repository for the **Aapla Sarthi** dynamic website, multi-role management system, and PWA (PHP + MySQL + cPanel).

* **Tagline:** *One Card, Multiple Benefits — Har Kadam Aapke Saath*
* **Brand Colors:** Royal Blue (`#173A8A`) | Bright Yellow (`#FFDF00`) | White (`#FFFFFF`)
* **Languages:** English, Marathi, and Hindi
* **Reference Files:** All `.html` files inside `reference_html/` are for **reference only**. The entire website must be built from scratch with live MySQL database integration.

---

## 1. What to Install (One-Time Setup)
1. **XAMPP** (PHP 8.2 or higher)
2. **Git** (for GitHub)
3. **VS Code** (recommended code editor)
4. **MySQL Server** *(Optional if you use XAMPP's built-in MySQL/MariaDB)*
5. **MySQL Workbench** *(Optional if you prefer phpMyAdmin)*

The shared schema targets **MariaDB 10.4+** or **MySQL 8.0.16+**. It uses InnoDB,
JSON, foreign keys, enforced `CHECK` constraints, views, and triggers. Enable PHP's
`pdo_mysql` extension for web and CLI PHP.

---

## 2. Shared Integration Rules
1. Use the checked-in central schema, seed, database connector, and authentication helpers.
2. Keep local credentials in the ignored root `.env`; do not commit credentials or edit PHP source to configure a machine.
3. Keep team-specific business rules in their owning modules. Resolve cross-team rule conflicts with the project lead rather than changing them in code.
4. Do not run schema or seed scripts against production without a verified backup and database-owner approval.

---

## 3. First-Time Project Setup (Step-by-Step)

### Step A: Download the Project
1. Open your XAMPP folder: `C:\xampp\htdocs\`
2. Open a terminal/command prompt there and run:
```bash
git clone https://github.com/aapla-sarthi/aapla-sarthi.git
cd aapla-sarthi
```
3. Use only the branch authorized for your task. Do not switch branches while you have uncommitted work.

### Step B: Configure the shared database connection
1. Copy the example environment file in the project root:
   ```powershell
   Copy-Item .env.example .env
   ```
2. Edit only the local `DB_*` values in `.env` to match your local MySQL/MariaDB
   account and database. Do not put database credentials in PHP files.
3. `DB_USERNAME` and `DB_PASSWORD` are the canonical names. For backward
   compatibility, the shared connection also accepts `DB_USER` and `DB_PASS` if
   the canonical names are not set.
4. `.env` is ignored by Git. Never commit it, and do not point local schema setup
   at production.

The shared connector is `config/db.php`; it loads the project-root `.env` through
`config/app.php`. `config/db.example.php` is a reference only and is not loaded by
the application. Do not replace `config/db.php`.

### Step C: Initialize a fresh local database
1. Open **XAMPP Control Panel** and start **Apache** and **MySQL**.
   *(If you use standalone MySQL Workbench, start only Apache in XAMPP.)*
2. Open **phpMyAdmin** (`http://localhost/phpmyadmin`) or **MySQL Workbench**.
3. Use a new, empty local database. The committed SQL selects `aapla_sarthi` and
   creates it if missing; the importing DB account therefore needs database
   creation privileges. Set `DB_NAME=aapla_sarthi` to use the default.
4. Run `database/schema.sql` first, then `database/seed.sql`.
5. In phpMyAdmin/Workbench, confirm the selected database and check
   `SELECT VERSION(), DATABASE();` before using the application.

The SQL scripts hardcode `aapla_sarthi`; setting `DB_NAME` alone does not retarget
an import. For isolated validation using (for example) `aapla_sarthi_test`, create
that empty local database and use reviewed temporary copies of both SQL scripts
with only their database-creation/selection statements changed to the test name.
Do not edit the committed schema or seed for this purpose.

If your hosting provider has already created a differently named database and
does not grant `CREATE DATABASE`, do not run the committed scripts unchanged:
`schema.sql` contains both `CREATE DATABASE` and `USE aapla_sarthi`, and
`seed.sql` contains `USE aapla_sarthi`. In a reviewed deployment copy only,
comment out the schema's `CREATE DATABASE`/`USE` statements and the seed's `USE`
statement, then select the approved pre-created database before importing. Keep
the committed files unchanged and confirm `DB_NAME` matches that database.

### Step D: Upgrade an existing database safely
`database/schema.sql` is the canonical installer and includes selected conditional
upgrades for known earlier schema versions. New tables use
`CREATE TABLE IF NOT EXISTS`; that statement does **not** add missing columns to
an already-existing table. The schema contains explicit conditional `ALTER TABLE`
steps for the supported additions. The separate file in `database/migrations/`
is a narrow historical migration, not a general migration runner.

Before upgrading an existing database:

1. Take a database backup and verify that it can be restored.
2. Restore that backup to an isolated staging/test database first.
3. Review the schema diff and run `database/schema.sql`, followed by
   `database/seed.sql`, against the restored copy.
4. Inspect the database version, tables, columns, foreign keys, indexes, views,
   and triggers, then run the relevant application tests.
5. Get the database owner's approval and schedule an appropriate maintenance
   window before any production upgrade.

The scripts are not wrapped in a transaction: MySQL/MariaDB DDL may commit
implicitly. Re-running the schema can recreate same-named views/triggers and
perform the schema's explicit data backfills. Do not treat a failed partial
execution as rolled back; restore the backup or repair the staging copy before
retrying. Never use a production database for first-run or repeatability tests.

The discount schema includes durable request keys, original submission/receipt
metadata, purchase reconciliation and history, notification reservations,
card-to-plan and offer relationships, and Admin correction history. These
structures provide database support only; Team D still owns submission handlers,
receipt processing, eligibility, notifications/email execution and Admin APIs.
Team F still owns offline synchronization.

### Step E: Test it locally
In XAMPP, open **Config → PHP (php.ini)** and enable the required extensions:
`pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `curl`, and `openssl`. `curl` is used
by payment integrations; `openssl` supports TLS mail. Check the CLI runtime with
`C:\xampp\php\php.exe -m`, then restart Apache so it uses the same configuration.
Start Apache and MySQL in XAMPP and open `http://localhost/aapla-sarthi/`.

---

## 4. Git Workflow
Follow the project lead's branch and review process. Check `git status` before
working, preserve existing local changes, and do not switch branches, commit,
push, or merge without explicit authorization.

---

## 5. Team Folders (Work ONLY Inside Your Folder)
* **Shared Layout (`includes/`):** Contains `header.php` and `footer.php`. **Team A** builds the final responsive navbar (logo left, Marathi name right, language switcher, Login/Register) and footer here. All other teams must include these same files so the entire website shares one consistent design.

* **Team A (Home Page, Design & Central Advertising):** `modules/home/`, `includes/`, `assets/`
* **Team B (Health Card, Gold Card & Free Health Awareness):** `modules/cards/`
* **Team C (Authorised Service Provider – ASP Module):** `modules/asp/`
* **Team D (Discount Management System):** `modules/discounts/`
* **Team E (Distributor Module):** `modules/distributors/`
* **Team F (Authorised Vendor Module – 20% Member):** `modules/vendors/`
* **Team G (Admin Dashboard, Database, Auth, Integration, PWA):** `modules/admin/`, `database/`, `config/`

> **Important:** **Authorised Vendor (Team F)** and **Authorised Service Provider (Team C)** are two completely different roles with separate registration, approval, and login systems.

---

## 6. Database Tables Guide (To Be Finalized by Team G)
Can be changed according to planned schema by Team G's database lead : 

| Table Group | Main Team | What It Stores |
| :--- | :--- | :--- |
| `users`, `roles`, `user_roles`, `password_resets` | Team G | All 5 role accounts (Admin, Distributor, Vendor, Member, ASP) & hashed passwords. |
| `members`, `member_cards`, `registrations`, `card_renewals` | Team B | Free Health Awareness & Paid Health/Gold Card registrations, 30-day activation, QR/PDF card status, renewals. |
| `payments`, `payment_transactions` | Team B / G | Payment orders, gateway transaction IDs, server-side verification, reconciliation & refunds. |
| `service_providers`, `business_categories`, `business_subcategories` | Team C / G | ASP applications, approval status, unique ASP Codes, healthcare & general business categories. |
| `discounts` | Team D | Member & ASP discount entries, bill amount, discount %, payable amount, history. |
| `distributors` | Team E | Distributor applications, approvals, unique Distributor IDs. |
| `vendors` | Team F | Authorised Vendor applications, approvals, unique Vendor IDs. |
| `commissions`, `commission_ledger`, `commission_payouts` | Team E / F / G | 20% Vendor and 30%/10% Distributor commission records, payouts, and statuses. |
| `advertisements`, `advertisement_locations`, `social_links` | Team A / G | Central sliding ad manager, multi-page placement rules, external social links. |
| `website_settings`, `languages`, `translations` | Team G / A | Global site config, SMTP/gateway settings, English/Marathi/Hindi content. |
| `notifications`, `email_logs`, `admin_activity_logs`, `system_logs`, `database_backup_logs` | Team G | Audit trails, SMTP email delivery logs, error monitoring, and DB backup history. |

---

## 7. Special Client Requirements (From Reference Notes)

* **Free Health Awareness Registration (Public / Outside Paid Flow):**
  * Kept free and public to maximize registrations.
  * Must support **Self Registration** and **Registering for Someone Else** (tracked in backend).
  * Auto-generates an **Aapla Sarthi Health Awareness Card (PDF)** and emails it to the applicant.
  * **Accepted Document List:** Birth Certificate, Aadhaar Card, PAN Card, Election Card, Name in Ration Card, Domicile Certificate, Marriage Certificate.
* **Paid Discount Card ID Prefixes (Team B & Team D):**
  * **Aapla Suvidha Health Card** IDs start with **`H`**.
  * **Aapla Suvidha Gold Card** IDs start with **`G`**.
  * Gold Card-only entry forms must reject `H`-prefixed IDs with an error message.
* **Tutorial Videos (Add After Website Completion):**
  1. Free Health Awareness Registration
  2. Aapla Suvidha Health Card Registration
  3. Aapla Suvidha Gold Card Registration
  4. Searching Authorised Service Providers
  5. Authorised Service Provider Registration
  6. Vendor Registration
  7. Any additional key workflows identified after completion.

---

## 8. Strict Rules (DOs and DON'Ts)

### DO:
* Always use **PDO prepared statements** for every SQL query.
* Always use **CSRF tokens**, **output escaping** (XSS protection), and **PRG (Post-Redirect-Get)** on forms to prevent duplicate submissions.
* Always verify payments **on the server side** before marking a payment successful or generating a card.
* Always use **relative paths** for links and images (e.g., `../../assets/images/logo.png`).
* Always include the shared `includes/header.php` and `includes/footer.php`.
* Test your forms locally on both desktop and mobile viewports before pushing.

### DO NOT:
* **NEVER** push directly to `main` (it is locked).
* **NEVER** edit files inside another team's folder.
* **NEVER** upload or commit `config/db.php` (it is ignored by Git so your local password doesn't break teammates' setups).
* **NEVER** change, rename, or delete columns in `database/schema.sql` on your own. Request changes through Team G.
* **NEVER** hardcode `http://localhost/...` in your code—it will break on cPanel hosting.
* **NEVER** allow one user to view another user's private dashboard/records by changing an ID in the URL.

---

## 9. Login & Protecting Role-Based Pages

**DO NOT** invent your own `$_SESSION` structure. Use the shared authentication system built by Team G in `config/auth.php`.

The platform has **5 separate roles**: `admin`, `distributor`, `vendor`, `member`, and `asp`.

### How to Protect Any Role-Specific Page
Add these lines at the very top of your PHP file (replace the role as needed):
```php
require_once __DIR__ . '/../../config/auth.php';
require_role(['vendor']); // or ['admin'], ['distributor'], ['member'], ['asp']
```

### How to Log Important Actions
After approving, rejecting, or updating sensitive records, log it to the audit trail:
```php
log_audit($pdo, 'approved_vendor', 'vendors', $vendorId, 'Approved by admin');
```

---

## 10. File & Image Upload Rules

* **Public Images** (banners, ads, member photos, category icons): Save inside `assets/uploads/`.
* **Private Documents** (ID proofs, verification documents): Save inside `storage/private_docs/`.
* **Note:** Both folders are ignored by Git so your local test uploads won't cause merge conflicts for teammates.