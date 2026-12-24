<?php
/**
 * Page layout: Team A's shared header and footer around the admin menu and content.
 *
 * The shared files set common variable names ($key, $lang, $link, $items ...), so they are
 * loaded inside functions: nothing in them can overwrite a variable the admin page uses.
 */

/**
 * Prints includes/header.php and keeps its link map, which the footer also needs.
 * $base is the path to the site root and $adminDir the path to modules/admin/, both from the page's folder.
 */
function shared_header(string $pageTitle, string $base = '../../', string $adminDir = '', string $moduleCss = ''): void
{
    header('X-Robots-Tag: noindex, nofollow');   // admin pages stay out of search engines
    $basePath = $base;
    $activeNav = '';
    define('ADMIN_CSS_IN_HEAD', true);
    // The whole admin page is held back and sent in one go, with the admin styles in <head>,
    // so the browser draws it once. Sent in pieces, the site header showed alone for a moment.
    // A module's own stylesheet ($moduleCss) goes before the site styles, so the shared header and footer keep their look.
    ob_start(static function (string $html) use ($adminDir, $moduleCss): string {
        $css = '<link rel="stylesheet" href="' . $adminDir . 'assets/admin.css">' . "\n";
        $at = stripos($html, '</head>');
        if ($at === false) {
            return $html;
        }
        $html = substr_replace($html, $css, $at, 0);
        $first = stripos($html, '<link rel="stylesheet"');
        if ($moduleCss !== '' && $first !== false) {
            $html = substr_replace($html, '<link rel="stylesheet" href="' . $moduleCss . '">' . "\n    ", $first, 0);
        }
        return $html;
    });
    require PROJECT_ROOT . '/includes/header.php';
    shared_links($asLinks ?? []);
}

/** Prints includes/footer.php, which also closes the page. */
function shared_footer(string $base = '../../'): void
{
    $basePath = $base;
    $asLinks = shared_links();
    require PROJECT_ROOT . '/includes/footer.php';
}

/** Keeps the header's link map for the footer. */
function shared_links(?array $set = null): array
{
    static $links = [];
    return $set === null ? $links : $links = $set;
}

/**
 * The admin menu in groups: group => [[link from modules/admin/, key, label, what the page is for], ...].
 */
function admin_nav_groups(): array
{
    return [
        '' => [
            ['index.php', 'dashboard', 'Dashboard', 'What needs your attention today'],
        ],
        'Members & cards' => [
            ['registrations.php', 'registrations', 'Registrations', 'Members, vendors and distributors who signed up'],
            ['cards.php', 'cards', 'Cards', 'Every member card: check, suspend, dates'],
            ['card_plans.php', 'card_plans', 'Card Plans', 'Add or change card plans, prices and benefits'],
            ['users.php', 'users', 'Users & Roles', 'Login accounts and their roles'],
        ],
        'Money' => [
            ['payments.php', 'payments', 'Payments', 'Card payments, refunds and revenue'],
            ['discounts.php', 'discounts', 'Discounts', 'Check and verify discount entries'],
            ['commissions.php', 'commissions', 'Commissions', 'Vendor and distributor earnings and payouts'],
            ['reports.php', 'reports', 'Reports & Export', 'Download reports for Excel or PDF'],
        ],
        'Partners' => [
            ['partners.php', 'partners', 'Partners (Tie-ups)', 'Hospitals and shops that give discounts'],
            ['tie_up_requests.php', 'tie_up_requests', 'Partner Requests', 'People asking for a partner in their area'],
            ['../vendors/admin_vendors.php', 'vendor_approvals', 'Vendor Approvals', 'Approve new vendors'],
            ['../distributors/admin/approvals.php', 'distributor_approvals', 'Distributor Approvals', 'Approve new distributors'],
            ['categories.php', 'categories', 'Categories', 'Partner types, like Hospitals or Salons'],
        ],
        'Website content' => [
            ['banners.php', 'banners', 'Home Banners', 'Big pictures at the top of the home page'],
            ['ads.php', 'ads', 'Advertisements', 'Ads on chosen pages'],
            ['announcements.php', 'announcements', 'Announcements', 'Short notices with dates'],
            ['gallery.php', 'gallery', 'Gallery', 'Photos for the website'],
            ['videos.php', 'videos', 'Videos', 'Help and tutorial videos'],
            ['tutorials.php', 'tutorials', 'Admin Tutorials', 'Internal admin & partner walkthrough videos'],
            ['faqs.php', 'faqs', 'FAQs', 'Questions and answers'],
            ['social.php', 'social', 'Social Media', 'Links in the website footer'],
            ['languages.php', 'languages', 'Languages', 'Website text in English, Marathi and Hindi'],
            ['settings.php', 'settings', 'Website Settings', 'Name, logo, contact details, maintenance'],
        ],
        'Messages & support' => [
            ['support.php', 'support', 'Support Requests', 'Help requests from members'],
            ['notifications.php', 'notifications', 'Notifications', 'Send messages to users'],
            ['emails.php', 'emails', 'Email Templates', 'Wording of automatic emails'],
            ['email_logs.php', 'email_logs', 'Email Delivery', 'Which emails were sent or failed'],
            ['support_categories.php', 'support_categories', 'Support Categories', 'Types of help request'],
        ],
        'System' => [
            ['backup.php', 'backup', 'Database Backup', 'Back up and restore all data'],
            ['activity.php', 'activity', 'Activity Log', 'Who changed what, and when'],
            ['system_logs.php', 'system_logs', 'System Logs', 'Technical errors, for developers'],
        ],
    ];
}

/** The admin menu as one list: [link, key, label, description]. */
function admin_nav_items(): array
{
    return array_merge(...array_values(admin_nav_groups()));
}

/**
 * How many things wait for the admin, per menu key. Shown as a number in the menu and on the dashboard.
 * A count whose table is missing is left out.
 */
function admin_attention_counts(?PDO $pdo): array
{
    static $counts = null;
    if ($counts !== null || !$pdo) {
        return $counts ?? [];
    }
    $q = [
        'vendor_approvals'      => "SELECT COUNT(*) FROM vendors WHERE approval_status = 'pending'",
        'distributor_approvals' => "SELECT COUNT(*) FROM distributors WHERE approval_status = 'pending'",
        'partners'              => "SELECT COUNT(*) FROM service_providers WHERE approval_status = 'pending'",
        'tie_up_requests'       => "SELECT COUNT(*) FROM tie_up_requests WHERE status = 'pending'",
        'commissions'           => "SELECT COUNT(*) FROM commission_ledger WHERE status = 'pending'",
        'support'               => "SELECT COUNT(*) FROM support_requests WHERE status IN ('pending', 'in_progress')",
    ];
    $counts = [];
    foreach ($q as $key => $sql) {
        try {
            $counts[$key] = (int) $pdo->query($sql)->fetchColumn();
        } catch (Throwable $e) {
            // Table not imported yet: no count.
        }
    }
    try {
        require_once __DIR__ . '/discounts_lib.php';
        $counts['discounts'] = (int) $pdo->query('SELECT COUNT(*) FROM ' . DISCOUNT_PURCHASES_SQL
            . " WHERE d.overall_status = 'pending' AND d.match_state IN ('matched', 'mismatch')")->fetchColumn();
    } catch (Throwable $e) {
    }
    try {
        require_once __DIR__ . '/payments_lib.php';
        $n = 0;
        foreach (reconciliation_checks() as [, , $cond]) {
            $n += (int) $pdo->query('SELECT COUNT(*) ' . PAYMENT_FROM . " WHERE {$cond}")->fetchColumn();
        }
        $counts['payments'] = $n + count($pdo->query(REGISTRATION_WITHOUT_PAYMENT_SQL)->fetchAll());
    } catch (Throwable $e) {
    }
    return $counts;
}

/** The menu links, in groups. $base is the path from the current page to modules/admin/. */
function admin_nav_links(string $active, string $base = ''): string
{
    $counts = admin_attention_counts($GLOBALS['pdo'] ?? null);
    $out = '';
    foreach (admin_nav_groups() as $group => $items) {
        if ($group !== '') {
            $out .= '<div class="nav-group">' . e($group) . "</div>\n";
        }
        foreach ($items as [$href, $key, $label, $desc]) {
            $n = $counts[$key] ?? 0;
            $out .= '<a href="' . e($base . $href) . '" title="' . e($desc) . '"'
                . ($active === $key ? ' class="active" aria-current="page"' : '') . '><span>' . e($label) . '</span>'
                . ($n > 0 ? '<span class="nav-count" aria-label="' . $n . ' waiting">' . $n . '</span>' : '') . "</a>\n";
        }
    }
    return $out;
}

/**
 * Keeps the admin menu scrolled where it was when you open another page.
 * Runs straight after the menu, before the page is drawn, so the menu does not jump.
 */
function admin_nav_keep_scroll(): string
{
    return <<<'HTML'
<script>(function () {
  var s = document.getElementById('sidebar'), k = 'adminNavScroll', y = null;
  if (!s) return;
  try { y = sessionStorage.getItem(k); } catch (e) {}
  if (y !== null) { s.scrollTop = +y; }
  // No saved place, or the open page is out of sight: show the open page in the menu.
  var a = s.querySelector('a.active');
  if (a && (a.offsetTop < s.scrollTop || a.offsetTop + a.offsetHeight > s.scrollTop + s.clientHeight)) {
    s.scrollTop = a.offsetTop - s.clientHeight / 3;
  }
  var save = function () { try { sessionStorage.setItem(k, s.scrollTop); } catch (e) {} };
  s.addEventListener('click', save);
  window.addEventListener('pagehide', save);
})();</script>
HTML;
}

/**
 * Puts the admin menu beside a page that another module draws itself (Vendor and Distributor approvals).
 * Call after that page's header and close with admin_embed_end() before its footer.
 */
function admin_embed_start(string $active, string $base): void
{
    $user = function_exists('current_user') ? current_user() : null;
    ?>
<?php if (!defined('ADMIN_CSS_IN_HEAD')): ?><link rel="stylesheet" href="<?= e($base) ?>assets/admin.css"><?php endif; ?>
<div class="admin-area" lang="en">
  <div class="admin-bar">
    <button class="btn btn-light btn-sm admin-menu-btn" type="button" aria-controls="sidebar" aria-expanded="false" data-nav-toggle>☰ Admin menu</button>
    <span class="who"><?= $user ? 'Logged in as ' . e((string) ($user['display_name'] ?? '')) : '' ?></span>
  </div>
  <div class="shell">
    <nav class="sidebar" id="sidebar" aria-label="Admin sections">
      <?= admin_nav_links($active, $base) ?>
    </nav>
    <?= admin_nav_keep_scroll() ?>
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
    <?= admin_nav_keep_scroll() ?>
    <div class="content">
      <h1 class="page-title"><?= e($pageTitle) ?></h1>
      <?php foreach (admin_nav_items() as [, $key, , $desc]): if ($key === $active && $active !== 'dashboard'): ?>
        <p class="page-purpose"><?= e($desc) ?></p>
      <?php endif; endforeach; ?>
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['msg']) ?></div>
      <?php endforeach; ?>
<?php
}
