<?php
/** @var string $pageTitle  @var string $active  (set by the including page) */
$admin = current_admin();
$nav = [
    ['index.php',         'dashboard',     'Dashboard'],
    ['registrations.php', 'registrations', 'Registrations'],
    ['payments.php',      'payments',      'Payments'],
    ['cards.php',         'cards',         'Cards'],
    ['discounts.php',     'discounts',     'Discounts'],
    ['commissions.php',   'commissions',   'Commissions'],
    ['partners.php',      'partners',      'Tie-ups / Partners'],
    ['categories.php',    'categories',    'Categories'],
    ['banners.php',       'banners',       'Home Banners'],
    ['ads.php',           'ads',           'Advertisements'],
    ['social.php',        'social',        'Social Media'],
    ['settings.php',      'settings',      'Website Settings'],
    ['languages.php',     'languages',     'Languages'],
    ['backup.php',        'backup',        'Database Backup'],
    ['activity.php',      'activity',      'Activity Log'],
];
// Sections still to be built (shown so the roadmap is visible).
$soon = ['Reports'];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · Aapla Sarthi Admin</title>
<link rel="icon" href="assets/logo.jpg">
<link rel="stylesheet" href="assets/admin.css">
</head>
<body>
<header class="topbar">
  <button class="nav-toggle" type="button" aria-label="Open menu" data-nav-toggle>☰</button>
  <a class="brand" href="index.php">
    <img src="assets/logo.jpg" alt="Aapla Sarthi logo" width="36" height="36">
    <span>Aapla Sarthi <small>Admin</small></span>
  </a>
  <div class="topbar-right">
    <span class="who"><?= e($admin['name'] ?? '') ?></span>
    <form method="post" action="logout.php" class="inline">
      <?= csrf_field() ?>
      <button type="submit" class="btn btn-ghost btn-sm">Logout</button>
    </form>
  </div>
</header>
<div class="shell">
  <nav class="sidebar" id="sidebar" aria-label="Admin sections">
    <?php foreach ($nav as [$href, $key, $label]): ?>
      <a href="<?= e($href) ?>" class="<?= $active === $key ? 'active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    <div class="nav-sep">Coming next</div>
    <?php foreach ($soon as $label): ?>
      <span class="nav-soon"><?= e($label) ?></span>
    <?php endforeach; ?>
  </nav>
  <main class="content">
    <h1 class="page-title"><?= e($pageTitle) ?></h1>
    <?php foreach (take_flashes() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>
