# Admin Dashboard (Team G)

The central admin panel for Aapla Sarthi. Plain PHP 8.2 + PDO (MySQL/MariaDB), no framework, works on XAMPP and cPanel.

## What is built

| Page | What the admin can do |
| --- | --- |
| `login.php` / `logout.php` | Secure admin login: hashed passwords, lock after 5 failed tries for 15 min, 30 min idle timeout, CSRF on every form |
| `index.php` | Dashboard: pending approvals, live partners, tie-ups expiring in 30 days, expired tie-ups that were auto-hidden, latest tie-ups, recent activity |
| `registrations.php` | Vendors and distributors: full application details, search, status filter; approve / reject / suspend / activate is done in their own modules (links on the page). Members: Health Card / Gold Card filter, approve / reject pending applications, and suspend / re-activate approved or active members. Member approval does not bypass verified payment or card activation rules. Tie-up / ASP applications open on `partners.php` |
| `payments.php` | Payment management: all payments with status, gateway verification, refund status, order and transaction IDs; filters, search, details with refunds, CSV export. Reconciliation checks (paid but unverified, missing transaction ID, paid but registration not done, amount mismatch, duplicate payment, refund mismatch, pending over 24 h, registration successful without payment). Revenue by day / month / year for Health and Gold Cards, refunds subtracted, CSV export. Read-only for money: no payment can be marked paid by hand |
| `cards.php` | Card management: all Health/Gold cards with member, registration, payment, activation and expiry dates and status; filters (upcoming activation, expiring in 30 days, expired, suspended), search, CSV. Verify a card by number (same result as the QR code). Card details with PDF and QR (opened through an admin-only link), payments and renewal history. Suspend / remove suspension / cancel (reason required), correct the activation date (reason required); the expiry date is then set automatically, except on a renewed card, which keeps its renewal expiry. Status changes automatically by the dates when the page opens: Upcoming Activation → Active → Expired |
| `card_plans.php` | Card plans: add, edit, close (no new sign-ups) and delete paid membership plans. Each plan has a name, description, possible savings and benefits in each language, a card series (card number letter; a new series can be added), price, renewal price, days until the card starts, validity in months, the partner categories where it gives discounts (or all categories), display order. Tables `card_plans`, `card_plan_categories` |
| `discounts.php` | Discount management: every purchase with the member's entry and the ASP's entry side by side (matched / amounts differ / waiting for one side); filters, search, CSV. Verify (only when both entries are in and the amounts match), reject (reason required), correct an entry (reason required, old -> new in the audit trail, the corrected entry goes back to pending). Member-wise and business-wise totals and day / week / month / year reports from verified purchases, each purchase counted once, CSV export |
| `commissions.php` | Commission management: ledger of distributor and vendor commissions with the calculation (commissionable amount, rate, rule), paid / pending and payment status; filters, search, CSV. Approve, cancel (reason required, only before any payout), record payouts with payout date and payment reference (never more than the pending amount; the same reference cannot be recorded twice for one entry), cancel a wrong payout (reason required), adjust the commission amount (reason required, old -> new in the history). Entries whose source payment is not verified or was refunded are flagged. Distributor-wise and vendor-wise totals, day / week / month / year reports and a payouts export. **Commission rates** tab: the Admin sets the rates in `commission_rules` (by start date); a rate already used by ledger entries keeps its % and start date |
| `partners.php` | All tie-up partners (Authorised Service Providers): filter by status, **category**, **location** (city / district / pincode), search; quick approve / reject |
| `partner_edit.php` | Add a tie-up directly from the dashboard or edit one: name, logo/photo, category + speciality, address, city, district, pincode, **Google Map link**, contact, **member discount**, **tie-up start/end dates**. Approve, reject, suspend, cancel, re-activate, show/hide on website. Delete a partner added by mistake (not while approved, and never when it has a login or discount entries) |
| `categories.php` | Add / edit / order / activate / deactivate categories and subcategories (doctor specialities, diagnostic types) |
| `reports.php` | Reports & Export: registrations, payments, members, vendors, distributors, Authorised Service Providers, discounts, commissions and advertising performance. Filter by date and status, see totals, download CSV (opens in Excel) or open a print view and save it as PDF. Every download and print is in the activity log |
| `activity.php` | Full audit trail of admin actions with filters and CSV export |
| `banners.php` | Home page banner slider: image, title, description, button + link, order, start/end dates, activate/deactivate, edit, delete |
| `ads.php` | Central advertising: image, title, description, link, one or more display locations, order, slide interval, start/end dates, preview before publishing (new ads start inactive), click count, activate/deactivate, edit, delete |
| `gallery.php`, `announcements.php`, `faqs.php`, `videos.php` | Gallery photos, announcements (with start / end dates), FAQs and tutorial videos (YouTube or .mp4 link): add, edit, activate / deactivate, delete; all except announcements also have a category and an order. All four use `includes/content_page.php`. A page shows a notice until its table is in `database/schema.sql` |
| `settings.php` | Website settings: company name (English + Marathi), taglines, logo, contact details, notification emails, payment gateway name and mode, footer, Terms version, maintenance mode. SMTP status shown read-only |
| `emails.php` | Email templates: change the subject and text of 13 emails (registration, payment, card ready, applications, approval, rejection, discount entry, admin alert, password reset, renewal, expiry), switch one off, or restore the standard text. Password reset is always on and must keep its link |
| `languages.php` | Languages: turn English / Marathi / Hindi on or off, choose the default; add, edit, search and delete website text per language, with a "missing in" filter |
| `backup.php` | Database backup and restore: back up now (all tables, views, triggers, compressed), backup history, download, delete file, restore from history or an uploaded backup (needs your password + typing RESTORE; a safety backup is taken first; the audit log and backup history are kept) |
| `social.php` | Social media links: platform, original https link, icon, display location (footer / header / contact), order, activate/deactivate, edit, delete |

### Client tie-up rules (how they are enforced)

1. **Search by location**: `city`, `district`, `pincode` columns on `service_providers` (indexed).
2. **Search by category**: `category_id` / `subcategory_id` (both point to `business_categories`).
3. **Latest tie-ups first**: order by `approved_at DESC`.
4. **Partner details**: name, logo, address, map link, contact, discount are all stored.
5. **Admin approval**: a partner cannot be approved or published while required details are missing.
6. **Automatic removal**: the `public_partners` view only returns partners that are approved, active, published and inside their tie-up dates. An expired, cancelled or blocked tie-up disappears from the site with no manual step.

> **Team A (home page / ad slider / footer):** show banners where `is_active = 1` and the current time is between `start_date` and `end_date` (NULL = no limit), ordered by `display_order`. Show an ad on a page when it is mapped to that page's `advertisement_locations.code` in `advertisement_location_map`, with the same active/date rules; slide every `sliding_interval_seconds`. Increase `click_count` when an ad is clicked. Social icons: `social_links` where `is_active = 1` for the `display_location`, opened with `target="_blank" rel="noopener"`. Images are paths from the project root (`assets/uploads/banners/`, `assets/uploads/ads/`).

> **Team A (gallery, announcements, FAQs, videos):** show `gallery_photos`, `faqs` and `videos` where `is_active = 1`, ordered by `display_order, id DESC`. Show `announcements` where `status = 'published'` and the current time is between `publish_at` and `expires_at` (NULL = no limit), newest first. Columns: `gallery_photos` (`title`, `description`, `image_path`, `category`), `announcements` (`title`, `content`), `faqs` (`question`, `answer`, `category`), `videos` (`title`, `description`, `video_url`, `category`). Everything is plain text, so escape it.

> **Teams A and B (public pages, card registration):** read settings from `website_settings` (`is_public = 1`). Keys: `site_name`, `site_name_marathi`, `tagline`, `tagline_secondary`, `logo_path`, `contact_phone`, `contact_whatsapp`, `contact_email`, `contact_address`, `footer_text`, `copyright_text`, `maintenance_mode` (`1` = show `maintenance_message` instead of public pages).

> **Teams A, B, D and F (card plans):** list, sell and check cards only through `modules/admin/includes/card_plans_lib.php`, never with fixed names or prices in your own code. `card_plan_list($pdo, $lang)` gives the open plans in the Admin's order with `plan_key`, `name`, `description`, `savings`, `benefits`, `price`, `renewal_price`, `card_type` / `card_prefix` (card number series), `activation_days`, `validity_months`. `card_plan_get($pdo, $planKey)` gives one plan (also a closed one, for existing members). `card_plan_dates($plan, $registrationDate)` gives `[activation, expiry]`. `card_plan_covers($pdo, $planKey, $categoryId)` says whether a card gives discounts at a partner category. Store the `plan_key` with each registration. The starting plans in `seed.sql` use the same keys as Team B's plan list (`basic_health`, `standard_health`, `silver_health`, `premium_health`, `gold`). Until `member_cards.card_type` accepts more than `health` / `gold`, a plan in a new series can be set up but not sold.

> **All teams that send email:** take the subject and text from the Admin's templates: `require_once` `modules/admin/includes/email_templates_lib.php`, then `$mail = email_template($pdo, 'application_approved', ['name' => ..., 'role' => ..., 'code' => ..., 'login_link' => ...]);`. It returns `subject` and plain-text `body` with the details filled in, or `null` when the Admin has switched that email off. The event names and the details each one needs are listed in `EMAIL_TEMPLATES` in that file. If you send HTML, escape the body first with `nl2br(e($mail['body']))`.

> **Team A (language selector and page text):** list languages where `is_active = 1` (the one with `is_default = 1` first). Show a text by its key from `translations` for the chosen language, falling back to the default language when it is missing. Keys use lowercase letters, numbers and `. _ -` (for example `home.hero.title`); add new keys from the Languages page.

> **Team B (payments):** the admin Payments page reads `payments` exactly as the schema defines it. Set `status = 'successful'` and `verification_status = 'verified'` only after the server has verified the payment with the gateway, fill `gateway_order_id`, `gateway_transaction_id`, `payment_date`, `verification_date`, and keep `refunded_amount` equal to the completed rows in `payment_refunds`. Revenue counts only verified payments.

> **Team B (cards):** the admin Cards page reads `member_cards` as the schema defines it: `status` `inactive` = paid, shown as "Upcoming Activation", `active`, `expired`, `blocked` = suspended by admin, `cancelled`. Store `pdf_path` / `qr_code_path` relative to the project root under `storage/` (private) or `assets/uploads/`. Public QR verification should treat only `active` cards as valid. Paid card dates: activation = registration + 30 days, expiry = activation + 1 year − 1 day (registered 15-12-2026 → valid 14-01-2027 to 13-01-2028); the card is valid on both days.

> **Team D (discount entry):** the admin Discounts page reads `discount_purchases` and `discount_transactions` as the schema defines them: one purchase, at most one `member` entry and one `ASP` entry. Leave new entries `pending`; the admin verifies them. Totals use the ASP entry when both exist, so a purchase is never counted twice.

> **Teams E and F (commission calculation):** keep calculating commissions into `commission_ledger` with the rate from `commission_rules` and `commission_rule_id` filled, only for verified successful payments, and leave new entries `pending`. The Admin approves, pays (`commission_payouts`) and adjusts them. The central schema's `commission_ledger.status` has `pending`, `approved`, `paid`, `cancelled`; the brief also lists `payable` and `reversed`. The Commissions page shows those two automatically if they are added to `database/schema.sql`.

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
| Banners | `banners` |
| Advertisements | `advertisements`, `advertisement_locations`, `advertisement_location_map` |
| Social media | `social_links` |
| Gallery, announcements, FAQs, videos | `gallery_photos`, `announcements`, `faqs`, `videos` |
| Card plans | `card_plans`, `card_plan_categories` |
| Website settings, email templates | `website_settings` |
| Languages | `languages`, `translations` |
| Database backup | `database_backup_logs` (files in `storage/backups/`) |
| Payments | `payments`, `payment_refunds`, `member_registrations`, `members` |
| Cards | `member_cards`, `card_renewals` |
| Discounts | `discount_purchases`, `discount_transactions` |
| Commissions | `commission_rules`, `commission_ledger`, `commission_payouts` |

The tie-up listing columns on `service_providers` (`city`, `district`, `map_url`, `logo_path`, `discount_text`, `discount_percent`, `tieup_start`, `tieup_end`, `is_published`) and the `public_partners` view were added to `database/schema.sql` for the client's tie-up requirements.

Distributor approval stays in the Distributor module (`modules/distributors/admin/approvals.php`) and vendor approval in the Vendor module (`modules/vendors/admin_vendors.php`), because approving also creates the login and sends the credentials. The Registrations page lists both and links there.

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

## Backups on the server

Backups are written in plain PHP (no `mysqldump`, which cPanel often blocks) to `storage/backups/`. The folder creates its own `.htaccess` (blocks web access) and `.gitignore` (never committed). Download important backups and keep a copy off the server.

## Layout

Every admin page and the login page sit inside Team A's shared `includes/header.php` and `includes/footer.php`, with the admin menu and content between them (`includes/layout_lib.php`). The shared files are loaded inside functions, so their variables cannot overwrite a page's own. Every rule in `assets/admin.css` is limited to `.admin-area`, so it never changes the shared header or footer. The report print / PDF view has no header or menu on purpose. Logging out goes to the home page.
