<?php
/**
 * Shared Site Header (Team A)
 *
 * Every module page includes this file so the whole website shares one design.
 *
 * Before including, a page may set:
 *   $basePath   (optional) relative path to the project root – worked out automatically if not set
 *   $pageTitle  text for the <title> tag
 *   $activeNav  key of the current menu item: home | about | vision | cards | providers | partner | help
 *
 * Example (inside modules/cards/index.php):
 *   $basePath = '../../'; $pageTitle = 'Health Card'; $activeNav = 'cards';
 *   require_once __DIR__ . '/../../includes/header.php';
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/../config/auth.php';

if (!function_exists('as_asset')) {
    /**
     * Link to a file in assets/ with ?v=<last change time>, so browsers load the new
     * file after every update instead of an old cached copy (22 Dec: people kept seeing
     * the old logo and old header styles after deploys).
     */
    function as_asset(string $basePath, string $file): string
    {
        $full = __DIR__ . '/../' . $file;
        $ver = is_file($full) ? (string) filemtime($full) : '1';
        return $basePath . $file . '?v=' . $ver;
    }
}

$basePath = isset($basePath) ? (string) $basePath : as_base_path();
if ($basePath !== '' && substr($basePath, -1) !== '/') {
    $basePath .= '/';
}

// Use Team G's central session, while recognizing the legacy Team E admin
// and distributor session keys used by the existing module login flows.
$headerCentralLogin = is_logged_in();
$headerLegacyAdmin = !empty($_SESSION['admin']['id']);
$headerLegacyDistributor = !empty($_SESSION['dist_user']['id']);
$headerIsLoggedIn = $headerCentralLogin || $headerLegacyAdmin || $headerLegacyDistributor;

/*
 * Vendor referral link (Team F, 18 Dec – sir's requirement).
 * A vendor shares modules/home/index.php?ref=ASV-XXXXXXXX from their dashboard.
 * When someone opens that link, the vendor code is kept in the session, so the
 * card registration can give the commission to that vendor.
 * Only a valid vendor code format is accepted (same format Team F generates).
 */
if (isset($_GET['ref']) && is_string($_GET['ref']) && session_status() === PHP_SESSION_ACTIVE) {
    $refCode = strtoupper(trim($_GET['ref']));
    if (preg_match('/^ASV-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/', $refCode) === 1) {
        $_SESSION['referral_vendor_code'] = $refCode;
    }
}
$headerUserRole = $headerCentralLogin ? current_user_role() : null;

// Enforce Admin-configured maintenance mode for non-admin public routes.
$headerSiteSettings = [];
try {
    if (function_exists('is_database_configured') && is_database_configured() && function_exists('get_db_connection')) {
        $headerPdo = get_db_connection();
        $headerSiteSettings = function_exists('website_settings_map') ? website_settings_map($headerPdo) : [];
        $isMaintenanceOn = !empty($headerSiteSettings['maintenance_mode']) && $headerSiteSettings['maintenance_mode'] !== '0';
        $scriptRel = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $isAdminRoute = str_contains($scriptRel, '/modules/admin/');
        if ($isMaintenanceOn && $headerUserRole !== 'admin' && !$isAdminRoute && PHP_SAPI !== 'cli') {
            http_response_code(503);
            header('Retry-After: 300');
            $maintMsg = trim((string) ($headerSiteSettings['maintenance_message'] ?? 'Aapla Sarthi website is under maintenance. Please check back soon.'));
            $siteTitle = trim((string) ($headerSiteSettings['site_name'] ?? 'Aapla Sarthi'));
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
               . '<title>Maintenance | ' . as_e($siteTitle) . '</title>'
               . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,sans-serif;background:#173A8A;color:#fff;padding:24px;}'
               . '.box{max-width:560px;background:#fff;color:#173A8A;border-radius:16px;padding:32px;border-top:6px solid #FFDF00;box-shadow:0 16px 40px rgba(0,0,0,.22);}'
               . 'h1{margin:0 0 12px;font-size:1.6rem;}p{margin:0 0 16px;line-height:1.6;color:#334155;}a{color:#173A8A;font-weight:700;}</style></head><body>'
               . '<div class="box"><h1>Scheduled Maintenance</h1><p>' . nl2br(as_e($maintMsg)) . '</p>'
               . '<a href="' . as_e($basePath) . 'modules/admin/login.php">Administrator Login</a></div></body></html>';
            exit;
        }
    }
} catch (Throwable $ignored) {
    $headerSiteSettings = [];
}

// Keep the existing role-specific logout handlers wherever they exist.
if ($headerUserRole === 'admin') {
    $headerLogoutPath = $basePath . 'modules/admin/logout.php';
} elseif ($headerUserRole === 'distributor' || $headerLegacyDistributor) {
    $headerLogoutPath = $basePath . 'modules/distributors/logout.php';
} elseif ($headerLegacyAdmin) {
    $headerLogoutPath = $basePath . 'modules/distributors/admin/logout.php';
} elseif ($headerUserRole === 'vendor' && is_file(__DIR__ . '/../modules/vendors/logout.php')) {
    $headerLogoutPath = $basePath . 'modules/vendors/logout.php';
} else {
    $headerLogoutPath = $basePath . 'modules/home/logout.php';
}

/*
 * "My Dashboard" button for logged-in users, so they can get back to their
 * dashboard after visiting Home or any other page. Each role goes to its own
 * dashboard. A dashboard file that does not exist yet (e.g. ASP) gets no button.
 */
$headerDashboardFile = null;
if ($headerUserRole === 'admin') {
    $headerDashboardFile = 'modules/admin/index.php';
} elseif ($headerUserRole === 'distributor' || $headerLegacyDistributor) {
    $headerDashboardFile = 'modules/distributors/index.php';
} elseif ($headerUserRole === 'vendor') {
    $headerDashboardFile = 'modules/vendors/dashboard.php';
} elseif ($headerUserRole === 'member') {
    $headerDashboardFile = 'modules/cards/dashboard.php';
} elseif ($headerUserRole === 'asp') {
    $headerDashboardFile = 'modules/asp/dashboard.php';
} elseif ($headerLegacyAdmin) {
    $headerDashboardFile = 'modules/distributors/admin/approvals.php';
}
$headerDashboardPath = ($headerDashboardFile !== null && is_file(__DIR__ . '/../' . $headerDashboardFile))
    ? $basePath . $headerDashboardFile
    : null;
$headerDashboardLabel = $headerUserRole === 'admin' ? t('admin_dashboard') : t('my_dashboard');

$headerUnreadNotifications = 0;
if ($headerCentralLogin && is_file(__DIR__ . '/../modules/notifications/index.php')) {
    try {
        if (function_exists('is_database_configured') && is_database_configured() && function_exists('get_db_connection')) {
            $headerUid = (int) current_user_id();
            if ($headerUid > 0) {
                $nStmt = get_db_connection()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
                $nStmt->execute([$headerUid]);
                $headerUnreadNotifications = (int) $nStmt->fetchColumn();
            }
        }
    } catch (Throwable $ignored) {
        $headerUnreadNotifications = 0;
    }
}

$pageTitle = isset($pageTitle) ? (string) $pageTitle : (isset($title) ? (string) $title : t('brand'));
$activeNav = isset($activeNav) ? (string) $activeNav : '';
$lang      = as_lang();

/*
 * Central link map – change a destination here and it updates in the header
 * and footer of every page. Paths point at each team's module folder.
 */
$asLinks = [
    'home'        => $basePath . 'modules/home/index.php',
    'about'       => $basePath . 'modules/home/about.php',
    'vision'      => $basePath . 'modules/home/vision.php',
    'cards'       => $basePath . 'modules/cards/index.php',
    'health_card' => $basePath . 'modules/cards/index.php?card=health',
    'gold_card'   => $basePath . 'modules/cards/index.php?card=gold',
    'free_reg'    => $basePath . 'modules/cards/index.php?card=free',
    'providers'   => $basePath . 'modules/asp/index.php',
    'asp_apply'   => $basePath . 'modules/asp/apply.php',
    'vendor_reg'  => $basePath . 'modules/vendors/register.php',
    'dist_reg'    => $basePath . 'modules/distributors/register.php',
    'partner'     => $basePath . 'modules/home/index.php#partner',
    'help'        => $basePath . 'modules/home/help.php',
    'contact'     => $basePath . 'modules/home/index.php#contact',
    /*
     * Request New Tie-up: points to the public tie-up request form page.
     */
    'tie_up'      => $basePath . 'modules/home/tie_up.php',
    'login'             => $basePath . 'modules/admin/login.php',
    'login_member'      => $basePath . 'modules/cards/login.php',
    'login_vendor'      => $basePath . 'modules/vendors/login.php',
    'login_distributor' => $basePath . 'modules/distributors/login.php',
    'login_asp'         => $basePath . 'modules/asp/login.php',
    'register'    => $basePath . 'modules/home/index.php#cards',
    'support'     => $basePath . 'modules/home/support.php',
];

/*
 * Support dropdown (sir's 18 Dec requirement). Categories come from Team G's
 * support_categories table, so Admin can add or switch off a category from
 * modules/admin/support_categories.php without changing this file.
 * Each item opens the Support form with that category already selected.
 * If the database is not available, the button simply opens the Support form.
 */
$headerSupportCategories = [];
try {
    if (function_exists('is_database_configured') && is_database_configured() && function_exists('get_db_connection')) {
        $supStmt = get_db_connection()->prepare(
            'SELECT id, name FROM support_categories WHERE is_active = 1 ORDER BY display_order ASC, name ASC, id ASC'
        );
        $supStmt->execute();
        $headerSupportCategories = $supStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
} catch (Throwable $ignored) {
    $headerSupportCategories = [];
}

if (!function_exists('as_support_category_label')) {
    /** Category names are stored in English; show the Marathi/Hindi name when we have one. */
    function as_support_category_label(string $name): string
    {
        $key = 'supcat_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
        $label = t($key);
        return $label === $key ? $name : $label;
    }
}

/*
 * Header Login dropdown (Shubham). Each role has its own login page.
 * A page that does not exist yet is shown greyed out as "coming soon",
 * and becomes a link automatically once that team adds the file.
 * Service Provider: until Team C adds a provider login, it links to their
 * "Apply as Service Provider" form (agreed with Tanmay, Team C, 17 Dec).
 */
$loginOptions = [
    ['login_member',      'modules/cards/login.php'],
    ['login_vendor',      'modules/vendors/login.php'],
    ['login_distributor', 'modules/distributors/login.php'],
    ['login_asp',         'modules/asp/login.php', 'modules/asp/apply.php'],
    ['login_admin',       'modules/admin/login.php'],
];

$navItems = [
    'home'      => 'nav_home',
    'about'     => 'nav_about',
    'vision'    => 'nav_vision',
    'cards'     => 'nav_cards',
    'providers' => 'nav_providers',
    'partner'   => 'nav_partner',
    'help'      => 'nav_help',
];
?>
<!DOCTYPE html>
<html lang="<?php echo as_e($lang); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo as_e(stripos($pageTitle, 'Aapla Sarthi') !== false ? $pageTitle : $pageTitle . ' | ' . t('brand')); ?></title>
    <meta name="description" content="<?php echo as_e(t('tagline_1') . ' – ' . t('tagline_2')); ?>">
    <meta name="theme-color" content="#173A8A">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="<?php echo as_e($basePath); ?>manifest.webmanifest">
    <link rel="apple-touch-icon" href="<?php echo as_e($basePath); ?>assets/images/icons/icon-192.png">
    <link rel="icon" type="image/png" href="<?php echo as_e(as_asset($basePath, 'assets/images/favicon.png')); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans:wght@400;600;700;800&family=Noto+Sans+Devanagari:wght@400;600;700;800&display=swap">
    <link rel="stylesheet" href="<?php echo as_e(as_asset($basePath, 'assets/css/style.css')); ?>">
</head>
<body class="lang-<?php echo as_e($lang); ?>">
<a class="skip-link" href="#main"><?php echo as_e(t('skip')); ?></a>

<header class="site-header" id="siteHeader">
    <div class="container header-inner">
        <!-- Left: Logo + brand -->
        <a href="<?php echo as_e($asLinks['home']); ?>" class="brand" aria-label="<?php echo as_e(t('brand')); ?> – <?php echo as_e(t('nav_home')); ?>">
            <img src="<?php echo as_e(as_asset($basePath, 'assets/images/aapla-sarthi-header-logo.webp')); ?>"
                 alt="आपला सारथी (Aapla Sarthi) – We Believe in Humanity" class="brand-logo" width="760" height="236">
        </a>

        <!-- Mobile menu toggle -->
        <button type="button" id="navToggle" class="nav-toggle" aria-expanded="false" aria-controls="mainNav">
            <span class="nav-toggle-bars" aria-hidden="true"><span></span><span></span><span></span></span>
            <span class="sr-only"><?php echo as_e(t('menu')); ?></span>
        </button>

        <div id="mainNav" class="nav-collapse">
            <nav class="main-nav" aria-label="Primary">
                <?php foreach ($navItems as $key => $label): ?>
                    <a href="<?php echo as_e($asLinks[$key]); ?>"
                       class="nav-link<?php echo $activeNav === $key ? ' is-active' : ''; ?>"
                       <?php echo $activeNav === $key ? 'aria-current="page"' : ''; ?>>
                        <?php echo as_e(t($label)); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <!-- Right: Marathi name, language switch, Support, Login / Register -->
            <div class="header-right">
                <span class="brand-marathi" lang="mr">आपला सारथी</span>

                <div class="lang-switcher" role="group" aria-label="<?php echo as_e(t('language')); ?>">
                    <?php foreach (as_supported_langs() as $code => $label): ?>
                        <a href="<?php echo as_e(as_lang_url($code)); ?>"
                           class="lang-btn<?php echo $lang === $code ? ' is-active' : ''; ?>"
                           lang="<?php echo as_e($code); ?>"
                           hreflang="<?php echo as_e($code); ?>"
                           <?php echo $lang === $code ? 'aria-current="true"' : ''; ?>><?php echo as_e($label); ?></a>
                    <?php endforeach; ?>
                </div>

                <?php if ($headerSupportCategories): ?>
                    <details class="login-dropdown support-dropdown">
                        <summary class="btn btn-outline header-support-btn"><?php echo as_e(t('support')); ?> ▾</summary>
                        <div class="login-dropdown-menu support-dropdown-menu">
                            <span class="support-dropdown-title"><?php echo as_e(t('support_pick')); ?></span>
                            <?php foreach ($headerSupportCategories as $supCat): ?>
                                <a href="<?php echo as_e($asLinks['support'] . '?category=' . (int) $supCat['id']); ?>"><?php echo as_e(as_support_category_label((string) $supCat['name'])); ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php else: ?>
                    <a href="<?php echo as_e($asLinks['support']); ?>" class="btn btn-outline header-support-btn"><?php echo as_e(t('support')); ?></a>
                <?php endif; ?>

                <div class="auth-actions">
                    <?php if ($headerIsLoggedIn): ?>
                        <?php if ($headerCentralLogin && is_file(__DIR__ . '/../modules/notifications/index.php')): ?>
                            <a href="<?php echo as_e($basePath); ?>modules/notifications/index.php"
                               class="btn btn-outline header-notif-btn"
                               title="<?php echo as_e(t('notifications')); ?>"
                               aria-label="<?php echo as_e(t('notifications')); ?><?php echo $headerUnreadNotifications > 0 ? ' (' . (int) $headerUnreadNotifications . ' unread)' : ''; ?>">
                                <svg viewBox="0 0 24 24" width="17" height="17" fill="currentColor" aria-hidden="true"><path d="M12 22a2 2 0 0 0 2-2h-4a2 2 0 0 0 2 2zm6-6V11a6 6 0 1 0-12 0v5l-2 2v1h16v-1l-2-2z"/></svg>
                                <span class="notif-label"><?php echo as_e(t('notifications')); ?></span>
                                <?php if ($headerUnreadNotifications > 0): ?>
                                    <span class="notif-count"><?php echo (int) $headerUnreadNotifications; ?></span>
                                <?php endif; ?>
                            </a>
                        <?php endif; ?>
                        <?php if ($headerDashboardPath !== null): ?>
                            <a href="<?php echo as_e($headerDashboardPath); ?>" class="btn btn-primary header-dashboard-btn" title="<?php echo as_e($headerDashboardLabel); ?>"><span class="dash-full"><?php echo as_e($headerDashboardLabel); ?></span><span class="dash-short"><?php echo as_e(t('dashboard_short')); ?></span></a>
                        <?php endif; ?>
                        <form method="post" action="<?php echo as_e($headerLogoutPath); ?>" class="header-logout-form">
                            <?php echo csrf_input(); ?>
                            <button type="submit" class="btn btn-outline"><?php echo as_e(t('logout')); ?></button>
                        </form>
                    <?php else: ?>
<details class="login-dropdown">
                            <summary class="btn btn-outline"><?php echo as_e(t('login')); ?> ▾</summary>
                            <div class="login-dropdown-menu">
                                <?php foreach ($loginOptions as $option): ?>
                                    <?php [$labelKey, $file] = $option; $fallback = $option[2] ?? null; ?>
                                    <?php if (is_file(__DIR__ . '/../' . $file)): ?>
                                        <a href="<?php echo as_e($basePath . $file); ?>"><?php echo as_e(t($labelKey)); ?></a>
                                    <?php elseif ($fallback && is_file(__DIR__ . '/../' . $fallback)): ?>
                                        <a href="<?php echo as_e($basePath . $fallback); ?>"><?php echo as_e(t($labelKey)); ?> · <?php echo as_e(t('login_apply')); ?></a>
                                    <?php else: ?>
                                        <span class="login-unavailable"><?php echo as_e(t($labelKey)); ?> · <?php echo as_e(t('login_soon')); ?></span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <a href="<?php echo as_e($asLinks['register']); ?>" class="btn btn-accent"><?php echo as_e(t('register')); ?></a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</header>
<script>
/* If the header does not fit on one line (small laptop, Windows scaling, many buttons when
   logged in, or a long Marathi/Hindi menu), first put the menu on a second row; only if that
   still does not fit, switch to the ☰ menu instead of running off the screen. */
(function () {
    var h = document.getElementById('siteHeader');
    var inner = h && h.querySelector('.header-inner');
    if (!inner) { return; }
    var over = function () { return inner.scrollWidth > inner.clientWidth + 1; };
    var fit = function () {
        h.classList.remove('header-compact', 'header-tworow');
        if (window.innerWidth <= 900 || !over()) { return; }
        h.classList.add('header-tworow');          // 1st fallback: menu on a second row (laptops)
        if (over()) {                               // still too wide: use the ☰ menu
            h.classList.remove('header-tworow');
            h.classList.add('header-compact');
        }
    };
    var fitAll = function () {
        fit();
        // Links to a section (#partner, #help) should land below the header, whatever its height
        document.documentElement.style.scrollPaddingTop = (h.offsetHeight + 12) + 'px';
    };
    fitAll();
    var t;
    window.addEventListener('resize', function () { clearTimeout(t); t = setTimeout(fitAll, 120); });
    window.addEventListener('load', fitAll);
    if (document.fonts && document.fonts.ready) { document.fonts.ready.then(fitAll); }
})();
</script>
<main class="site-main" id="main">
