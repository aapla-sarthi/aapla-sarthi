# Authorised Service Provider (ASP) Module — Team C

Plain PHP 8.2+ + PDO (MySQL/MariaDB) module under `modules/asp/`, built on branch `team-c` and kept completely separate from `modules/vendors/` (Authorised Vendor, Team F).

## Team C Ownership & File Map

| Member | Responsibility | Primary Files |
| :--- | :--- | :--- |
| Tanmay Rane | Coordination & integration | `includes/bootstrap.php`, `includes/layout.php`, `README.md` |
| Harsh Joshi | Business application form | `apply.php`, `assets/asp.css`, `assets/asp.js` |
| Sujal Gupta | DB persistence & submission | `includes/asp_lib.php`, `sql/asp_tables.sql` |
| Ketaki Tagad | Public search & provider details | `index.php`, `provider.php` |
| Shreya Sagurle | Admin review & approve/reject | `admin/applications.php`, `admin/application_view.php`, `admin/application_action.php` |
| Yash Bhaleroa | Category & subcategory management | `admin/categories.php` |
| Tejas Damse | Support email notifications | `includes/mailer.php`, `config.local.example.php` |
| Chirag Bangal | Admin access, privacy & checklist | `admin/login.php`, `admin/logout.php`, `includes/asp_lib.php` |

## Local Setup (Before Team G Merges `main`)

1. Start **Apache** and **MySQL** in XAMPP.
2. Create database `aapla_sarthi` (`utf8mb4_unicode_ci`) and import `modules/asp/sql/asp_tables.sql` (or Team G's `database/schema.sql` once merged into `main`).
3. Ensure at least one `role = 'admin'` user exists in `users` (e.g., via Team G's `modules/admin/tools/create_admin.php` or a seeded admin account).
4. Copy `modules/asp/config.local.example.php` to `modules/asp/config.local.php` and set `mail.support_email` plus `mail.transport` (`smtp`, `mail`, or `log`).
5. Open:
   - Public Search: `modules/asp/index.php`
   - Application Form: `modules/asp/apply.php`
   - Admin Review: `modules/asp/admin/login.php`

## Acceptance Checklist (Chirag Bangal)

- [x] Application form captures business name, category (+ optional subcategory), contact person, primary phone, optional alternate phone, complete address, pincode, and email.
- [x] Submitted applications save as `status = 'pending'` and `is_published = 0` using PDO prepared statements, CSRF tokens, and PRG redirect.
- [x] Configured support email is notified immediately after saving (`includes/mailer.php`).
- [x] Admin pages require authenticated `admin` role (`require_asp_admin()`), CSRF tokens, and `noindex` headers.
- [x] Admin review workflow supports approve (generates unique `ASP0001`-style `asp_code`), reject (with note), suspend, and reactivate, with `admin_activity_logs` audit entries.
- [x] Admin can add, edit, order, activate, and deactivate categories and subcategories.
- [x] Public search filters by pincode, business name, and category (+ subcategory) and returns only approved, published, active providers.
- [x] Public responses strictly omit `contact_person`, `contact_number`, `alt_contact`, `email`, `admin_note`, and verification documents.
