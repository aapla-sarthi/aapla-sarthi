# Admin Dashboard (Team G)

The central admin panel for Aapla Sarthi. Plain PHP 8.2 + PDO (MySQL/MariaDB), no framework, works on XAMPP and cPanel.

## What is built (batch 1)

| Page | What the admin can do |
| --- | --- |
| `login.php` / `logout.php` | Secure admin login: hashed passwords, lock after 5 failed tries for 15 min, 30 min idle timeout, CSRF on every form |
| `index.php` | Dashboard: pending approvals, live partners, tie-ups expiring in 30 days, expired tie-ups that were auto-hidden, latest tie-ups, recent activity |
| `registrations.php` | Vendors and Distributors: approve (generates `VEN0001` / `DIS0001`), reject, suspend, activate. Members: suspend / re-activate. Search, status filter, pagination |
| `partners.php` | All tie-up partners (Authorised Service Providers): filter by status, **category**, **location** (city / district / pincode), search; quick approve / reject |
| `partner_edit.php` | Add a tie-up directly from the dashboard or edit one: name, logo/photo, category + speciality, address, city, district, pincode, **Google Map link**, contact, **member discount**, **tie-up start/end dates**. Approve, reject, suspend, cancel, re-activate, show/hide on website |
| `categories.php` | Add / edit / order / activate / deactivate categories and subcategories (doctor specialities, diagnostic types) |
| `activity.php` | Full audit trail of admin actions with filters and CSV export |

### Client tie-up rules (how they are enforced)

1. **Search by location**: `city`, `district`, `pincode` columns on `service_providers` (indexed).
2. **Search by category**: `category_id` / `subcategory_id` (both point to `business_categories`).
3. **Latest tie-ups first**: order by `approved_at DESC`.
4. **Partner details**: name, logo, address, map link, contact, discount are all stored.
5. **Admin approval**: a partner cannot be approved or published while required details are missing.
6. **Automatic removal**: the `public_partners` view only returns partners that are approved, active, published and inside their tie-up dates. An expired, cancelled or blocked tie-up disappears from the site with no manual step.

> **Team C (public ASP search / profile page):** read partners **only** from the `public_partners` view so these rules apply everywhere. Logos are stored as paths relative to the project root, e.g. `assets/uploads/partners/abc123.webp`.

## Database

Uses only the central `database/schema.sql` (no SQL files in this module):

| Admin page | Central tables |
| --- | --- |
| Login | `users`, `user_roles`, `roles` (role `admin`) |
| Registrations | `vendors`, `distributors`, `members` (`approval_status` / `activation_status`, `members.status`) |
| Tie-ups | `service_providers`, `public_partners` view |
| Categories | `business_categories` (group > category > subcategory via `parent_id`) |
| Activity log | `audit_logs` (changed fields in `previous_values` / `new_values`) |

The tie-up listing columns on `service_providers` (`city`, `district`, `map_url`, `logo_path`, `discount_text`, `discount_percent`, `tieup_start`, `tieup_end`, `is_published`) and the `public_partners` view were added to `database/schema.sql` for the client's tie-up requirements.

Distributor approval stays in the Distributor module (`modules/distributors/admin/approvals.php`) because it also creates the distributor's login; the Registrations page lists distributors and links there.

## Local setup

1. Start Apache and MySQL in XAMPP. Put the repo at `C:\xampp\htdocs\aapla-sarthi`.
2. Copy `.env.example` to `.env` in the project root and set your local MySQL password (blank on XAMPP).
3. Import `database/schema.sql`, then `database/seed.sql`.
4. Create your admin account (the password is asked at the prompt):
   ```
   C:\xampp\php\php.exe modules\admin\tools\create_admin.php you@example.com
   ```
5. Open `http://localhost/aapla-sarthi/modules/admin/` and log in with that email (or mobile).

Pages use the shared `config/auth.php`: `require_role(['admin'])`, shared sessions and CSRF tokens, and `get_db_connection()` from `config/db.php`.

## Still to build (next batches)

Shared header/footer from Team A once `includes/header.php` and `includes/footer.php` exist. Payments and reconciliation, card management, discounts, commissions and ledgers, advertising manager, social media links, website/SMTP/payment settings, language content, database backup and restore, reports export (PDF/Excel), and sending login credentials on approval (needs shared auth + SMTP).
