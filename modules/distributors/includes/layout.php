<?php
/**
 * Shared Layout & Central Advertisement Integration for Team E (§2, §4, §9).
 *
 * Uses central includes/header.php and includes/footer.php when Team A merges them,
 * and falls back to a responsive Royal Blue (#173A8A) + Bright Yellow (#FFDF00)
 * + White shell matching Aapla Sarthi specifications.
 */
declare(strict_types=1);

function dist_render_ads(PDO $pdo, SchemaAdapter $schema, string $locationCode): void
{
    if (
        !$schema->hasTable('advertisements')
        || !$schema->hasTable('advertisement_locations')
        || !$schema->hasTable('advertisement_location_map')
    ) {
        return;
    }

    try {
        $sql = 'SELECT a.id, a.title, a.description, a.image_path, a.destination_url, a.sliding_interval_seconds
                FROM advertisements a
                INNER JOIN advertisement_location_map m ON m.advertisement_id = a.id
                INNER JOIN advertisement_locations l ON l.id = m.location_id
                WHERE l.code = ?
                  AND l.is_active = 1
                  AND m.is_active = 1
                  AND a.is_active = 1
                  AND (a.start_date IS NULL OR a.start_date <= NOW())
                  AND (a.end_date IS NULL OR a.end_date >= NOW())
                ORDER BY m.display_order ASC, a.display_order ASC, a.id DESC
                LIMIT 10';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$locationCode]);
        $ads = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('[aapla-distributors ads] ' . $e->getMessage());
        return;
    }

    if (!$ads) {
        return;
    }
    $intervalMs = max(2, (int) ($ads[0]['sliding_interval_seconds'] ?? 5)) * 1000;
    $hasCentralClickTracker = is_file(DIST_PROJECT_ROOT . '/includes/ad_click.php');
    ?>
    <section class="dist-ad-strip" aria-label="Featured promotions" data-ad-slider data-ad-interval="<?= $intervalMs ?>">
      <div class="dist-ad-head">
        <span class="dist-ad-pill">Sponsored / Announcements</span>
        <?php if (count($ads) > 1): ?>
          <div class="dist-ad-controls">
            <button type="button" class="btn btn-light btn-sm" data-ad-prev aria-label="Previous promotion">‹</button>
            <button type="button" class="btn btn-light btn-sm" data-ad-next aria-label="Next promotion">›</button>
          </div>
        <?php endif; ?>
      </div>
      <div class="dist-ad-slides">
        <?php foreach ($ads as $idx => $ad): ?>
          <?php
            $url = trim((string) ($ad['destination_url'] ?? ''));
            $safeUrl = ($url !== '' && (str_starts_with($url, 'https://') || str_starts_with($url, 'http://') || (str_starts_with($url, '/') && !str_starts_with($url, '//')))) ? $url : '';
            $ctaHref = $safeUrl !== ''
                ? ($hasCentralClickTracker ? '../../includes/ad_click.php?id=' . (int) $ad['id'] : $safeUrl)
                : '';
          ?>
          <article class="dist-ad-card<?= $idx === 0 ? ' is-active' : '' ?>" data-ad-slide>
            <?php if (!empty($ad['image_path'])): ?>
              <img src="../../<?= e(ltrim((string) $ad['image_path'], '/')) ?>" alt="<?= e($ad['title']) ?>" loading="lazy">
            <?php endif; ?>
            <div class="dist-ad-copy">
              <strong><?= e($ad['title']) ?></strong>
              <?php if (!empty($ad['description'])): ?>
                <p><?= e($ad['description']) ?></p>
              <?php endif; ?>
            </div>
            <?php if ($ctaHref !== ''): ?>
              <a class="btn btn-primary btn-sm" href="<?= e($ctaHref) ?>" target="_blank" rel="noopener noreferrer">View</a>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php
}

function dist_render_nav_items(string $active, ?array $loggedInDist): void
{
    if ($loggedInDist): ?>
      <a href="index.php" class="<?= $active === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
      <a href="vendor_register.php" class="<?= $active === 'vendor_register' ? 'active' : '' ?>">Register Vendor</a>
      <a href="tutorials.php" class="<?= $active === 'tutorials' ? 'active' : '' ?>">Help &amp; Tutorials</a>
      <a href="change_password.php" class="<?= $active === 'password' ? 'active' : '' ?>">Change Password</a>
      <span class="dist-user-chip"><?= e($loggedInDist['distributor_code'] ?: 'Distributor') ?></span>
      <form method="post" action="logout.php" class="inline">
        <?= dist_csrf_field() ?>
        <button type="submit" class="btn btn-ghost btn-sm">Logout</button>
      </form>
    <?php else: ?>
      <a href="register.php" class="<?= $active === 'register' ? 'active' : '' ?>">Become a Distributor</a>
      <a href="login.php" class="<?= $active === 'login' ? 'active' : '' ?>">Distributor Login</a>
      <a href="tutorials.php" class="<?= $active === 'tutorials' ? 'active' : '' ?>">Help &amp; Tutorials</a>
    <?php endif;
}

function dist_render_section_ads(string $active, ?PDO $pdo, ?SchemaAdapter $schema): void
{
    if (!$pdo || !$schema) {
        return;
    }
    if ($active === 'register') {
        dist_render_ads($pdo, $schema, 'distributor_registration');
    } elseif ($active === 'vendor_register') {
        dist_render_ads($pdo, $schema, 'vendor_registration');
    } elseif ($active === 'dashboard') {
        dist_render_ads($pdo, $schema, 'distributor_dashboard');
    }
}

function dist_render_public_top(string $pageTitle, string $active = 'register', ?PDO $pdo = null, ?SchemaAdapter $schema = null, ?array $loggedInDist = null): void
{
    $sharedHeader = DIST_PROJECT_ROOT . '/includes/header.php';
    if (is_file($sharedHeader) && filesize($sharedHeader) > 0) {
        $title = $pageTitle . ' · Aapla Sarthi';
        $pageTitle = $title;
        $basePath = '../../';
        require $sharedHeader;
        echo '<link rel="stylesheet" href="assets/distributors.css">';
        echo '<div class="dist-wrap">';
        echo '<nav class="dist-subnav" aria-label="Distributor Navigation"><div class="dist-subnav-links">';
        dist_render_nav_items($active, $loggedInDist);
        echo '</div></nav>';
        dist_render_flashes();
        dist_render_section_ads($active, $pdo, $schema);
        return;
    }
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#173A8A">
<title><?= e($pageTitle) ?> · Aapla Sarthi</title>
<link rel="stylesheet" href="assets/distributors.css">
</head>
<body>
<header class="dist-topbar">
  <div class="dist-topbar-inner">
    <a class="dist-brand" href="../../index.php">
      <span class="dist-brand-mark" aria-hidden="true">AS</span>
      <span>
        <strong>Aapla Sarthi</strong>
        <small>One Card, Multiple Benefits</small>
      </span>
    </a>
    <button type="button" class="dist-nav-toggle" data-nav-toggle aria-label="Toggle navigation">☰</button>
    <nav class="dist-nav" id="distNav" aria-label="Distributor Navigation">
      <?php dist_render_nav_items($active, $loggedInDist); ?>
      <span class="dist-marathi-brand" lang="mr">आपला सारथी</span>
    </nav>
  </div>
</header>
<main class="dist-wrap">
<?php
    dist_render_flashes();
    dist_render_section_ads($active, $pdo, $schema);
}

function dist_render_public_bottom(): void
{
    $sharedFooter = DIST_PROJECT_ROOT . '/includes/footer.php';
    if (is_file($sharedFooter) && filesize($sharedFooter) > 0) {
        echo '</div>';
        echo '<script src="assets/distributors.js"></script>';
        require $sharedFooter;
        return;
    }
    ?>
</main>
<footer class="dist-footer">
  <div class="dist-footer-inner">
    <p><strong>Aapla Sarthi</strong> · <em>Har Kadam Aapke Saath</em></p>
    <p class="dist-footer-links">
      <a href="register.php">Distributor Registration</a> ·
      <a href="login.php">Distributor Login</a> ·
      <a href="tutorials.php">Help &amp; Tutorials</a> ·
      <a href="admin/approvals.php">Admin Approvals</a>
    </p>
  </div>
</footer>
<script src="assets/distributors.js"></script>
</body>
</html>
<?php
}

function dist_render_admin_top(string $pageTitle, string $active = 'approvals', array $admin = []): void
{
    // Same header, footer and admin menu as the rest of the admin panel (Team G admin layout).
    $adminLayout = DIST_PROJECT_ROOT . '/modules/admin/includes/layout_lib.php';
    if (is_file($adminLayout) && is_file(DIST_PROJECT_ROOT . '/includes/header.php')) {
        require_once $adminLayout;
        if (!defined('PROJECT_ROOT')) {
            define('PROJECT_ROOT', DIST_PROJECT_ROOT);
        }
        shared_header($pageTitle . ' · Aapla Sarthi Admin', '../../../', '../../admin/', '../assets/distributors.css');
        admin_embed_start('distributor_approvals', '../../admin/');
        ?>
<main class="dist-wrap">
<nav class="dist-subnav" aria-label="Distributor admin pages"><div class="dist-subnav-links">
  <a href="approvals.php" class="<?= $active === 'approvals' ? 'active' : '' ?>">Distributor Approvals</a>
  <a href="commissions.php" class="<?= $active === 'commissions' ? 'active' : '' ?>">Commissions &amp; Settlements</a>
</div></nav>
<?php
        dist_render_flashes();
        return;
    }
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · Aapla Sarthi Distributor Admin</title>
<link rel="stylesheet" href="../assets/distributors.css">
</head>
<body class="dist-admin-body">
<header class="dist-topbar">
  <div class="dist-topbar-inner">
    <a class="dist-brand" href="approvals.php">
      <span class="dist-brand-mark" aria-hidden="true">AS</span>
      <span>
        <strong>Aapla Sarthi</strong>
        <small>Team E Admin Controls</small>
      </span>
    </a>
    <nav class="dist-nav" id="distNav" aria-label="Distributor Admin Navigation">
      <a href="approvals.php" class="<?= $active === 'approvals' ? 'active' : '' ?>">Distributor Approvals</a>
      <a href="commissions.php" class="<?= $active === 'commissions' ? 'active' : '' ?>">Commissions &amp; Settlements</a>
      <?php if (is_file(DIST_PROJECT_ROOT . '/modules/admin/registrations.php')): ?>
        <a href="../../admin/registrations.php?type=distributors">Central Admin</a>
      <?php endif; ?>
      <a href="../register.php">Public Form</a>
      <span class="dist-user-chip"><?= e($admin['name'] ?? 'Admin') ?></span>
      <form method="post" action="logout.php" class="inline">
        <?= dist_csrf_field() ?>
        <button type="submit" class="btn btn-ghost btn-sm">Logout</button>
      </form>
    </nav>
  </div>
</header>
<main class="dist-wrap">
<?php
    dist_render_flashes();
}

function dist_render_admin_bottom(): void
{
    if (function_exists('admin_embed_end')) {
        echo '</main>';
        admin_embed_end('../../admin/');
        echo '<script src="../assets/distributors.js"></script>';
        shared_footer('../../../');
        return;
    }
    ?>
</main>
<footer class="dist-footer">
  <div class="dist-footer-inner">
    <p><strong>Aapla Sarthi</strong> · Distributor Module (Team E) Admin Integration View</p>
  </div>
</footer>
<script src="../assets/distributors.js"></script>
</body>
</html>
<?php
}

function dist_render_flashes(): void
{
    foreach (dist_take_flashes() as $f) {
        $type = in_array($f['type'] ?? '', ['success', 'error', 'info', 'warn'], true) ? $f['type'] : 'info';
        echo '<div class="alert alert-' . e($type) . '" role="status">' . e((string) ($f['msg'] ?? '')) . '</div>';
    }
}
