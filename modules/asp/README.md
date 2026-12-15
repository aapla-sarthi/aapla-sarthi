# Authorised Service Provider (ASP) Module — Team C

Plain PHP 8.2+ and PDO module under `modules/asp/`. ASP uses Team G's shared database connection, `service_providers`, `business_categories`, `users`, and authentication tables. It remains separate from `modules/vendors/` (Authorised Vendor, Team F).

## Team C Ownership & File Map

| Member | Responsibility | Primary Files |
| :--- | :--- | :--- |
| Tanmay Rane | Coordination & integration | `includes/bootstrap.php`, `includes/layout.php`, `README.md` |
| Harsh Joshi | Business application form | `apply.php`, `assets/asp.css`, `assets/asp.js` |
| Sujal Gupta | DB persistence & submission | `includes/asp_lib.php` |
| Ketaki Tagad | Public search & provider details | `index.php`, `provider.php` |
| Shreya Sagurle | Admin review & approve/reject | `admin/applications.php`, `admin/application_view.php`, `admin/application_action.php` |
| Yash Bhaleroa | Category & subcategory management | `admin/categories.php` |
| Tejas Damse | Support email notifications | `includes/mailer.php`, `config.local.example.php` |
| Chirag Bangal | Admin access, privacy & checklist | `admin/login.php`, `admin/logout.php`, `includes/asp_lib.php` |

## Setup

1. Configure the project's `.env` from the root `.env.example`; ASP uses Team G's shared `config/db.php` connection.
2. Import only the shared `database/schema.sql` and `database/seed.sql` into the configured project database.
3. Use Team G's authentication and admin account setup. ASP does not create or use a separate database, user table, or category table.
4. Configure mail delivery through Team G's root `.env` and shared mail configuration. Optionally use `modules/asp/config.local.php` to override the ASP support recipient; it does not contain database or SMTP settings.
5. Open:
   - Public Search: `modules/asp/index.php`
   - Application Form: `modules/asp/apply.php`
   - Admin Review: `modules/asp/admin/login.php`

## Shared-schema behavior and limits

ASP reads active categories and subcategories from Team G's parent-linked `business_categories` table. Public search reads provider rows from Team G's `public_partners` view, which limits results to approved, active, published providers whose tie-up dates are current. Search supports Healthcare or General Business, category, subcategory, pincode, business name, and area matching against shared `city`, `district`, and `address` fields. Sorting supports Recently Added, A–Z, and Z–A.

Team G's shared `service_providers` table has no provider coordinates or operating-hours fields. Distance filters, distance display, and Nearest/Farthest sorting are therefore unavailable. Open Now and Open/Closed status are unavailable because verified hours cannot be stored in the shared schema. The shared table has an application contact number but no separate public phone consent field, so public pages never show a phone number. These fields and features were removed from ASP's admin and public flows; no ASP migration is needed or provided.

Search results and provider details build a Google Maps directions URL from the encoded complete address. The application contact details remain visible to admins for review and are omitted from all public queries and pages.

## Acceptance Checklist (Chirag Bangal)

- [x] Application form captures business name, category and optional subcategory, contact person, private contact numbers, email, complete address, city, district, and pincode.
- [x] Applications use prepared statements and save to shared `service_providers` as pending and inactive.
- [x] Configured support email is notified after saving (`includes/mailer.php`).
- [x] Admin pages require Team G authenticated `admin` role, CSRF tokens, and `noindex` headers.
- [x] Admin review uses shared approval, activation, publication, and rejection fields; it generates a unique ASP code and supports blocking/reactivating providers.
- [x] Admin category management uses Team G's shared `business_categories` hierarchy.
- [x] Public search and details only expose approved, active, published providers within current tie-up dates.
- [x] Public projections omit applicant names, phone numbers, email, admin notes, and verification documents.
- [x] Search filters use shared category, pincode, business name, city, district, and address fields, with Recent, A–Z, and Z–A sorting.
