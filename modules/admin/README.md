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

1. **Search by location**: `city`, `district`, `pincode` columns (indexed).
2. **Search by category**: `category_id` / `subcategory_id`.
3. **Latest tie-ups first**: order by `approved_at DESC`.
4. **Partner details**: name, logo, address, map link, contact, discount are all stored.
5. **Admin approval**: a partner cannot be approved or published while required details are missing.
6. **Automatic removal**: the `public_partners` SQL view only returns partners that are approved, published, and inside their tie-up dates. An expired, suspended or cancelled tie-up disappears from the site with no manual step.

> **Team C (public ASP search / profile page):** read partners **only** from the `public_partners` view so these rules apply everywhere. Logos are stored as paths relative to the project root, e.g. `assets/uploads/partners/abc123.webp`.

## Local setup

1. Start Apache and MySQL in XAMPP. Put the repo at `C:\xampp\htdocs\aapla-sarthi`.
2. In phpMyAdmin create the database `aapla_sarthi` (utf8mb4_unicode_ci), then import
   `modules/admin/sql/admin_draft_tables.sql`.
3. Create your admin account (the password is asked at the prompt):
   ```
   C:\xampp\php\php.exe modules\admin\tools\create_admin.php admin "Your Name"
   ```
4. Open `http://localhost/aapla-sarthi/modules/admin/`.

DB connection: the module uses `config/db.php` (`$pdo`) when it exists. Until then it uses `modules/admin/config.local.php` (copy the `.example` file, git-ignored) or the XAMPP defaults.

## Notes for the schema owner

`sql/admin_draft_tables.sql` holds the tables these pages need: `users`, `admin_activity_logs`, `business_categories`, `business_subcategories`, `service_providers`, the `public_partners` view, and minimal `vendors`, `distributors`, `members`. Please merge them into `database/schema.sql`. If you rename a column, tell Team G admin so the pages are updated in the same PR.

`admin_audit($pdo, $action, $entityType, $entityId, $details)` has the same signature as the README's `log_audit()`, so it can be pointed at the shared one once `config/auth.php` lands.

## Still to build (next batches)

Payments and reconciliation, card management, discounts, commissions and ledgers, advertising manager, social media links, website/SMTP/payment settings, language content, database backup and restore, reports export (PDF/Excel), and sending login credentials on approval (needs shared auth + SMTP).
