<?php
/**
 * Shared Layout Helpers for ASP Public & Admin Pages (Team C)
 *
 * Uses central includes/header.php and includes/footer.php when Team A
 * merges them into main; otherwise renders a consistent Aapla Sarthi shell.
 */
declare(strict_types=1);

function asp_render_public_top(string $pageTitle, string $active = 'search'): void
{
    $sharedHeader = ASP_PROJECT_ROOT . '/includes/header.php';
    if (is_file($sharedHeader) && filesize($sharedHeader) > 0) {
        $title = $pageTitle . ' · Aapla Sarthi';
        require $sharedHeader;
        echo '<link rel="stylesheet" href="assets/asp.css">';
        echo '<div class="asp-wrap">';
        asp_render_flashes();
        return;
    }

    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#173A8A">
<title><?= e($pageTitle) ?> · Aapla Sarthi</title>
<link rel="stylesheet" href="assets/asp.css">
</head>
<body>
<header class="asp-topbar">
  <div class="asp-topbar-inner">
    <a class="asp-brand" href="../../index.php">
      <span class="asp-brand-mark" aria-hidden="true">AS</span>
      <span>
        <strong>Aapla Sarthi</strong>
        <small>Authorised Service Providers</small>
      </span>
    </a>
    <nav class="asp-nav" aria-label="ASP Navigation">
      <a href="index.php" class="<?= $active === 'search' ? 'active' : '' ?>">Find Providers</a>
      <a href="apply.php" class="<?= $active === 'apply' ? 'active' : '' ?>">Apply as ASP</a>
    </nav>
  </div>
</header>
<main class="asp-wrap">
<?php
    asp_render_flashes();
}

function asp_render_public_bottom(): void
{
    $sharedFooter = ASP_PROJECT_ROOT . '/includes/footer.php';
    if (is_file($sharedFooter) && filesize($sharedFooter) > 0) {
        echo '</div>';
        echo '<script src="assets/asp.js"></script>';
        require $sharedFooter;
        return;
    }
    ?>
</main>
<footer class="asp-footer">
  <div class="asp-footer-inner">
    <p><strong>Aapla Sarthi</strong> · One Card, Multiple Benefits — <em>Har Kadam Aapke Saath</em></p>
    <p class="asp-footer-links">
      <a href="index.php">Public ASP Directory</a> ·
      <a href="apply.php">ASP Business Application</a> ·
      <a href="admin/login.php">Admin Review</a>
    </p>
  </div>
</footer>
<script src="assets/asp.js"></script>
</body>
</html>
<?php
}

function asp_render_admin_top(string $pageTitle, string $active = 'applications'): void
{
    $admin = current_asp_admin();
    $nav = [
        ['applications.php', 'applications', 'ASP Applications'],
        ['categories.php',   'categories',   'Categories & Subcategories'],
    ];
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · Aapla Sarthi ASP Admin</title>
<link rel="stylesheet" href="../assets/asp.css">
</head>
<body class="asp-admin-body">
<header class="asp-topbar">
  <div class="asp-topbar-inner">
    <button class="asp-nav-toggle" type="button" aria-label="Toggle menu" data-asp-nav-toggle>☰</button>
    <a class="asp-brand" href="applications.php">
      <span class="asp-brand-mark" aria-hidden="true">AS</span>
      <span>
        <strong>Aapla Sarthi</strong>
        <small>ASP Admin</small>
      </span>
    </a>
    <div class="asp-topbar-right">
      <span class="asp-who"><?= e($admin['name'] ?? 'Admin') ?></span>
      <a class="asp-btn asp-btn-ghost asp-btn-sm" href="../index.php">Public Directory</a>
      <form method="post" action="logout.php" class="asp-inline">
        <?= csrf_field() ?>
        <button type="submit" class="asp-btn asp-btn-ghost asp-btn-sm">Logout</button>
      </form>
    </div>
  </div>
</header>
<div class="asp-admin-shell">
  <nav class="asp-sidebar" id="asp-sidebar" aria-label="ASP Admin Navigation">
    <?php foreach ($nav as [$href, $key, $label]): ?>
      <a href="<?= e($href) ?>" class="<?= $active === $key ? 'active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    <div class="asp-nav-sep">Public Pages</div>
    <a href="../index.php">Search Providers</a>
    <a href="../apply.php">Application Form</a>
  </nav>
  <main class="asp-admin-content">
    <h1 class="asp-page-title"><?= e($pageTitle) ?></h1>
<?php
    asp_render_flashes();
}

function asp_render_admin_bottom(): void
{
    ?>
  </main>
</div>
<script src="../assets/asp.js"></script>
</body>
</html>
<?php
}

function asp_render_flashes(): void
{
    foreach (take_flashes() as $f) {
        $type = in_array($f['type'], ['success', 'error', 'info', 'warn'], true) ? $f['type'] : 'info';
        echo '<div class="asp-alert asp-alert-' . e($type) . '" role="status">' . e($f['msg']) . '</div>';
    }
}

function asp_status_badge(string $status): string
{
    return '<span class="asp-badge asp-badge-' . e($status) . '">' . e(ucfirst($status)) . '</span>';
}
