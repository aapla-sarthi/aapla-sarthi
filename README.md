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

---

## 2. CRITICAL: Read Before Coding (Database-First Rule)
1. **Team G** will first design and create the central database schema in **`database/schema.sql`** and **`seed.sql`** (along with `config/db.example.php` and shared `config/auth.php`).
2. Team G will push these files to the **`team-g`** branch and merge them into **`main`**.
3. **All other teams (A–F) MUST WAIT** until Team G announces that `database/schema.sql` is merged into `main`.
4. Once merged, every student must run `git pull origin main` on their team branch, import `database/schema.sql`, and begin coding inside their assigned folder.

---

## 3. First-Time Project Setup (Step-by-Step)

### Step A: Download the Project
1. Open your XAMPP folder: `C:\xampp\htdocs\`
2. Open a terminal/command prompt there and run:
```bash
git clone https://github.com/aapla-sarthi/aapla-sarthi.git
cd aapla-sarthi
```
3. Switch to **your own team's branch** (replace `team-f` with your team):
```bash
git checkout team-f
```

### Step B: Set Up the Database (After Team G Merges Schema)
1. Open **XAMPP Control Panel** and start **Apache** and **MySQL**.
   *(If you use standalone MySQL Workbench, start only Apache in XAMPP.)*
2. Open **phpMyAdmin** (`http://localhost/phpmyadmin`) or **MySQL Workbench**.
3. Import and run **`database/schema.sql`** first.
4. Import and run **`database/seed.sql`** second (if provided by Team G for test logins).

### Step C: Connect PHP to Your Database
1. Go to the `config/` folder.
2. Copy `db.example.php` and rename the copy to **`db.php`**.
3. Open `config/db.php` and enter your local MySQL password (usually blank `""` in XAMPP).

### Step D: Test It
Open your browser and go to: `http://localhost/aapla-sarthi/`

---

## 4. Daily Git Workflow
Before you start coding every day, get the latest updates from `main`:
```bash
git pull origin main
```

When you finish a feature, push it to **your team's branch**:
```bash
git add .
git commit -m "Short description of what you built"
git push origin team-f
```
Then go to GitHub and open a **Pull Request (PR)** from your branch (`team-x`) into `main` so Team G / your Team Leader can review and merge it.

---

## 5. Team Folders (Work ONLY Inside Your Folder)
* **Shared Layout (`includes/`):** Contains `header.php` and `footer.php`. **Team A** builds the final responsive navbar (logo left, Marathi name right, language switcher, Login/Register) and footer here. All other teams must include these same files so the entire website shares one consistent design.

* **Team A (Home Page, Design & Central Advertising):** `modules/home/`, `includes/`, `assets/`
* **Team B (Health Card, Gold Card & Free Health Awareness):** `modules/cards/`
* **Team C (Authorised Service Provider – ASP Module):** `modules/asp/`
* **Team D (Discount Management System):** `modules/discounts/`
* **Team E (Distributor Module – 30% Vendor / 10% Member):** `modules/distributors/`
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