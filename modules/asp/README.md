# Authorised Service Provider (ASP) Module — Team C

Plain PHP 8.2+ + PDO (MySQL/MariaDB) module under `modules/asp/`. It uses Team G's shared `service_providers`, `business_categories`, `users`, and authentication schema. It remains separate from `modules/vendors/` (Authorised Vendor, Team F).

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

## Local Setup

1. Start **Apache** and **MySQL** in XAMPP.
2. Import Team G's `database/schema.sql` and `database/seed.sql` into `aapla_sarthi`.
3. Import `modules/asp/sql/asp_search_migration.sql` once to add locality, coordinates, explicit public-phone approval, and verified-hours fields. It is safe to rerun. Do not enter guessed coordinates or operating hours.
4. Use Team G's authentication and admin account setup. Do not add a second ASP-specific users or categories schema. `modules/asp/sql/asp_tables.sql` is retained only as a pointer to this setup.
5. Copy `modules/asp/config.local.example.php` to `modules/asp/config.local.php` and set `mail.support_email` plus `mail.transport` (`smtp`, `mail`, or `log`).
6. Open:
   - Public Search: `modules/asp/index.php`
   - Application Form: `modules/asp/apply.php`
   - Admin Review: `modules/asp/admin/login.php`

## Public Search Metadata

The directory supports business type, active categories and subcategories from Team G's category hierarchy, locality, pincode, business name, distance radii, Open Now, and validated sorting. It returns providers only when `approval_status = 'approved'` and `activation_status = 'active'`. Distance features require visitors to enter both latitude and longitude; the module does not geocode or infer a location. Admins maintain optional provider coordinates, locality, verified operating days/times, and a separate public phone through the ASP application review page. A public phone is shown only when the admin explicitly approves display. Store operating days as lowercase comma-separated English abbreviations (`mon,tue,wed,thu,fri,sat,sun`) and mark hours verified only after confirmation. Google Maps directions use the provider address and require no API key.

## Acceptance Checklist (Chirag Bangal)

- [x] Application form captures business name, category (+ optional subcategory), contact person, primary phone, optional alternate phone, complete address, pincode, and email.
- [x] Submitted applications save as `approval_status = 'pending'` and `activation_status = 'inactive'` using PDO prepared statements, CSRF tokens, and PRG redirect.
- [x] Configured support email is notified immediately after saving (`includes/mailer.php`).
- [x] Admin pages require authenticated `admin` role (`require_asp_admin()`), CSRF tokens, and `noindex` headers.
- [x] Admin review workflow maps approval to Team G's `approval_status` and `activation_status`, generates a unique ASP code, records rejection reasons, and supports blocking/reactivating approved providers.
- [x] Admin can add, edit, order, activate, and deactivate categories and subcategories in Team G's parent-linked `business_categories` hierarchy.
- [x] Public search filters by business type, active category/subcategory, pincode, locality, distance and hours, and returns only approved, active providers.
- [x] Public responses strictly omit `contact_person`, `contact_number`, `alt_contact`, `email`, `admin_note`, and verification documents.
