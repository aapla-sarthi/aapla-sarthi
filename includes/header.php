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
$headerUserRole = $headerCentralLogin ? current_user_role() : null;

// Keep the existing role-specific logout handlers wherever they exist.
if ($headerUserRole === 'admin') {
    $headerLogoutPath = $basePath . 'modules/admin/logout.php';
} elseif ($headerUserRole === 'vendor') {
    $headerLogoutPath = $basePath . 'modules/vendors/logout.php';
} elseif ($headerUserRole === 'distributor' || $headerLegacyDistributor) {
    $headerLogoutPath = $basePath . 'modules/distributors/logout.php';
} elseif ($headerLegacyAdmin) {
    $headerLogoutPath = $basePath . 'modules/distributors/admin/logout.php';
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
    'asp_apply'   => $basePath . 'modules/asp/index.php#apply',
    'vendor_reg'   => $basePath . 'modules/vendors/register.php',
    'dist_reg'     => $basePath . 'modules/distributors/register.php',
    'dist_dash'    => $basePath . 'modules/distributors/index.php',
    'partner'      => $basePath . 'modules/home/index.php#partner',
    'help'         => $basePath . 'modules/home/index.php#help',
    'support'      => $basePath . 'modules/support/index.php',
    'contact'      => $basePath . 'modules/home/index.php#contact',
    /*
     * Request New Tie-up: points to the public tie-up request form page.
     */
    'tie_up'       => $basePath . 'modules/home/tie_up.php',
    'login'        => $basePath . 'modules/admin/login.php',
    'member_login' => $basePath . 'modules/cards/login.php',
    'vendor_login' => $basePath . 'modules/vendors/login.php',
    'dist_login'   => $basePath . 'modules/distributors/login.php',
    'asp_login'    => is_file(__DIR__ . '/../modules/asp/login.php')
        ? $basePath . 'modules/asp/login.php'
        : $basePath . 'modules/asp/admin/login.php',
    'register'     => $basePath . 'modules/home/index.php#cards',
];
$GLOBALS['asLinks'] = $asLinks;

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
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="<?php echo as_e($basePath); ?>manifest.webmanifest">
    <link rel="apple-touch-icon" href="<?php echo as_e($basePath); ?>assets/images/icons/icon-192.png">
    <link rel="icon" type="image/png" href="<?php echo as_e($basePath); ?>assets/images/favicon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans:wght@400;600;700;800&family=Noto+Sans+Devanagari:wght@400;600;700;800&display=swap">
    <link rel="stylesheet" href="<?php echo as_e($basePath); ?>assets/css/style.css">
</head>
<body class="lang-<?php echo as_e($lang); ?>">
<a class="skip-link" href="#main"><?php echo as_e(t('skip')); ?></a>

<header class="site-header" id="siteHeader">
    <div class="container header-inner">
        <!-- Left: Logo + brand -->
        <a href="<?php echo as_e($asLinks['home']); ?>" class="brand" aria-label="<?php echo as_e(t('brand')); ?> – <?php echo as_e(t('nav_home')); ?>">
            <img src="<?php echo as_e($basePath); ?>assets/images/aapla-sarthi-header-logo.webp"
                 alt="Aapla Sarthi – We Believe in Humanity" class="brand-logo" width="376" height="105">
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

            <!-- Right: Marathi name, language switch, Login / Register -->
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

                <div class="auth-actions">
                    <?php if ($headerIsLoggedIn): ?>
                        <?php if ($headerCentralLogin && is_file(__DIR__ . '/../modules/notifications/index.php')): ?>
                            <a href="<?php echo as_e($basePath); ?>modules/notifications/index.php" class="btn btn-outline header-notif-btn" aria-label="<?php echo as_e(t('notifications')); ?>">
                                <?php echo as_e(t('notifications')); ?><?php if ($headerUnreadNotifications > 0): ?> (<?php echo (int) $headerUnreadNotifications; ?>)<?php endif; ?>
                            </a>
                        <?php endif; ?>
                        <?php if ($headerDashboardPath !== null): ?>
                            <a href="<?php echo as_e($headerDashboardPath); ?>" class="btn btn-primary header-dashboard-btn"><?php echo as_e($headerDashboardLabel); ?></a>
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
<main class="site-main" id="main">
