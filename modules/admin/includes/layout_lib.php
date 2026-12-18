<?php
/**
 * Page layout: Team A's shared header and footer around the admin menu and content.
 *
 * The shared files set common variable names ($key, $lang, $link, $items ...), so they are
 * loaded inside functions: nothing in them can overwrite a variable the admin page uses.
 */

/** Prints includes/header.php and keeps its link map, which the footer also needs. */
function shared_header(string $pageTitle): void
{
    header('X-Robots-Tag: noindex, nofollow');   // admin pages stay out of search engines
    $basePath = '../../';
    $activeNav = '';
    require PROJECT_ROOT . '/includes/header.php';
    shared_links($asLinks ?? []);
    echo '<link rel="stylesheet" href="assets/admin.css">' . "\n";
}

/** Prints includes/footer.php, which also closes the page. */
function shared_footer(): void
{
    $basePath = '../../';
    $asLinks = shared_links();
    require PROJECT_ROOT . '/includes/footer.php';
}

/** Keeps the header's link map for the footer. */
function shared_links(?array $set = null): array
{
    static $links = [];
    return $set === null ? $links : $links = $set;
}

/** The admin menu: [link from modules/admin/, key, label]. */
function admin_nav_items(): array
{
    return [
        ['index.php',         'dashboard',     'Dashboard'],
        ['users.php',         'users',         'Users & Roles'],
        ['registrations.php', 'registrations', 'Registrations'],
        ['payments.php',      'payments',      'Payments'],
        ['cards.php',         'cards',         'Cards'],
        ['card_plans.php',    'card_plans',    'Card Plans'],
        ['discounts.php',     'discounts',     'Discounts'],
        ['commissions.php',   'commissions',   'Commissions'],
        ['reports.php',       'reports',       'Reports & Export'],
        ['partners.php',      'partners',      'Tie-ups / Partners'],
        ['tie_up_requests.php', 'tie_up_requests', 'Tie-up Requests'],
        ['../vendors/admin_vendors.php', 'vendor_approvals', 'Vendor Approvals'],
        ['../distributors/admin/approvals.php', 'distributor_approvals', 'Distributor Approvals'],
        ['categories.php',    'categories',    'Categories'],
        ['banners.php',       'banners',       'Home Banners'],
        ['ads.php',           'ads',           'Advertisements'],
        ['gallery.php',       'gallery',       'Gallery'],
        ['announcements.php', 'announcements', 'Announcements'],
        ['faqs.php',          'faqs',          'FAQs'],
        ['videos.php',        'videos',        'Videos'],
        ['social.php',        'social',        'Social Media'],
        ['settings.php',      'settings',      'Website Settings'],
        ['notifications.php', 'notifications', 'Notifications'],
        ['support.php',       'support',       'Support Requests'],
        ['support_categories.php', 'support_categories', 'Support Categories'],
        ['emails.php',        'emails',        'Email Templates'],
        ['email_logs.php',    'email_logs',    'Email Delivery Logs'],
        ['languages.php',     'languages',     'Languages'],
        ['backup.php',        'backup',        'Database Backup'],
        ['activity.php',      'activity',      'Activity Log'],
        ['system_logs.php',   'system_logs',   'System Logs'],
    ];
}

/** The menu links. $base is the path from the current page to modules/admin/. */
function admin_nav_links(string $active, string $base = ''): string
{
    $out = '';
    foreach (admin_nav_items() as [$href, $key, $label]) {
        $out .= '<a href="' . e($base . $href) . '"' . ($active === $key ? ' class="active" aria-current="page"' : '') . '>' . e($label) . "</a>\n";
    }
    return $out;
}

/**
 * Puts the admin menu beside a page that another module draws itself (Vendor and Distributor approvals).
 * Call after that page's header and close with admin_embed_end() before its footer.
 */
function admin_embed_start(string $active, string $base): void
{
    $user = function_exists('current_user') ? current_user() : null;
    ?>
<link rel="stylesheet" href="<?= e($base) ?>assets/admin.css">
<div class="admin-area" lang="en">
  <div class="admin-bar">
    <button class="btn btn-light btn-sm admin-menu-btn" type="button" aria-controls="sidebar" aria-expanded="false" data-nav-toggle>☰ Admin menu</button>
    <span class="who"><?= $user ? 'Logged in as ' . e((string) ($user['display_name'] ?? '')) : '' ?></span>
  </div>
  <div class="shell">
    <nav class="sidebar" id="sidebar" aria-label="Admin sections">
      <?= admin_nav_links($active, $base) ?>
    </nav>
    <div class="content" style="padding:0">
<?php
}

function admin_embed_end(string $base): void
{
    ?>
    </div>
  </div>
</div>
<script src="<?= e($base) ?>assets/admin.js"></script>
<?php
}

/** Opens the admin area: menu, page title and messages. layout_bottom.php closes it. */
function admin_shell_start(string $pageTitle, string $active): void
{
    ?>
<div class="admin-area" lang="en">
  <div class="admin-bar">
    <button class="btn btn-light btn-sm admin-menu-btn" type="button" aria-controls="sidebar" aria-expanded="false" data-nav-toggle>☰ Admin menu</button>
    <span class="who">Logged in as <?= e(current_admin()['name'] ?? '') ?></span>
  </div>
  <div class="shell">
    <nav class="sidebar" id="sidebar" aria-label="Admin sections">
      <?= admin_nav_links($active) ?>
    </nav>
    <div class="content">
      <h1 class="page-title"><?= e($pageTitle) ?></h1>
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['msg']) ?></div>
      <?php endforeach; ?>
<?php
}
