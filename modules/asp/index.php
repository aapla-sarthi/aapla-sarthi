<?php
/** Public ASP directory and search. */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

$allowedSorts = ['nearest', 'farthest', 'az', 'za', 'recent'];
$allowedDistances = ['1', '3', '5', '10', '20'];
$rawLat = get_str('lat');
$rawLng = get_str('lng');
$filters = [
    'pincode' => substr(preg_replace('/\D/', '', get_str('pincode')), 0, 6),
    'q' => mb_substr(get_str('q'), 0, 120),
    'group' => in_array(get_str('group'), ['healthcare', 'general'], true) ? get_str('group') : '',
    'category' => ctype_digit(get_str('category')) ? get_str('category') : '',
    'subcategory' => ctype_digit(get_str('subcategory')) ? get_str('subcategory') : '',
    'locality' => mb_substr(get_str('locality'), 0, 100),
    'lat' => $rawLat,
    'lng' => $rawLng,
    'distance' => in_array(get_str('distance'), $allowedDistances, true) ? get_str('distance') : '',
    'sort' => in_array(get_str('sort'), $allowedSorts, true) ? get_str('sort') : 'recent',
    'open_now' => get_str('open_now') === '1' ? '1' : '',
];
$validOrigin = $rawLat !== '' && $rawLng !== '' && is_numeric($rawLat) && is_numeric($rawLng)
    && (float) $rawLat >= -90 && (float) $rawLat <= 90 && (float) $rawLng >= -180 && (float) $rawLng <= 180;
if (!$validOrigin) {
    $filters['lat'] = $filters['lng'] = '';
    $filters['distance'] = '';
    if (in_array($filters['sort'], ['nearest', 'farthest'], true)) $filters['sort'] = 'recent';
}
$hasVerifiedHours = (bool) $pdo->query("SELECT EXISTS(SELECT 1 FROM service_providers WHERE approval_status='approved' AND activation_status='active' AND hours_verified=1 AND open_days IS NOT NULL AND open_time IS NOT NULL AND close_time IS NOT NULL)")->fetchColumn();
if (!$hasVerifiedHours) $filters['open_now'] = '';
$categories = asp_get_categories($pdo, true);
$subcatsByCat = asp_get_subcategories_grouped($pdo, true);
$hasProviderCoordinates = (bool) $pdo->query("SELECT EXISTS(SELECT 1 FROM service_providers WHERE approval_status='approved' AND activation_status='active' AND latitude IS NOT NULL AND longitude IS NOT NULL)")->fetchColumn();
$canCalculateDistance = $validOrigin && $hasProviderCoordinates;
if (!$canCalculateDistance) {
    $filters['distance'] = '';
    if (in_array($filters['sort'], ['nearest', 'farthest'], true)) $filters['sort'] = 'recent';
}
$pageNum = max(1, (int) get_str('page', '1'));
$probe = asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, 0);
$total = $probe['total'];
[$offset, $page, $pages] = asp_paginate($total, $pageNum, ASP_PAGE_SIZE);
$results = $page === 1 ? $probe['rows'] : asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, $offset)['rows'];
$hasFilters = (bool) array_filter($filters, static fn($v) => $v !== '' && $v !== 'recent');
$pageTitle = 'Authorised Service Providers';
asp_render_public_top($pageTitle, 'search');
?>
<section class="asp-hero">
  <h1>Find Authorised Service Providers</h1>
  <p>Search approved and active healthcare and general business partners by category, area, or distance.</p>
  <div class="asp-hero-actions"><a class="asp-btn asp-btn-primary" href="apply.php">Apply as Service Provider</a></div>
</section>

<form class="asp-filters asp-search-filters" method="get" action="index.php" data-asp-live-search data-provider-coordinates="<?= $hasProviderCoordinates ? '1' : '0' ?>">
  <div class="asp-filter-item"><label class="asp-label" for="group">Business Type</label><select class="asp-select" id="group" name="group"><option value="">Healthcare or General Business</option><option value="healthcare" <?= $filters['group']==='healthcare'?'selected':'' ?>>Healthcare</option><option value="general" <?= $filters['group']==='general'?'selected':'' ?>>General Business</option></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="category">Category</label><select class="asp-select" id="category" name="category" data-search-category><option value="">All active categories</option><?php foreach ($categories as $cat): ?><option value="<?= (int)$cat['id'] ?>" data-group="<?= e($cat['cat_group']) ?>" <?= (string)$cat['id']===$filters['category']?'selected':'' ?>><?= e($cat['name']) ?></option><?php endforeach; ?></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="subcategory">Subcategory</label><select class="asp-select" id="subcategory" name="subcategory" data-search-subcategory data-selected="<?= e($filters['subcategory']) ?>"><option value="">All active subcategories</option></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="locality">Locality or Area</label><input class="asp-input" id="locality" name="locality" maxlength="100" value="<?= e($filters['locality']) ?>" placeholder="e.g. Nashik Road"></div>
  <div class="asp-filter-item"><label class="asp-label" for="q">Business Name</label><input class="asp-input" id="q" name="q" type="search" maxlength="120" value="<?= e($filters['q']) ?>" placeholder="Search name"></div>
  <div class="asp-filter-item"><label class="asp-label" for="pincode">Pincode</label><input class="asp-input" id="pincode" name="pincode" inputmode="numeric" maxlength="6" data-digits-only value="<?= e($filters['pincode']) ?>" placeholder="e.g. 422001"></div>
  <div class="asp-filter-item"><label class="asp-label" for="lat">Search location latitude</label><input class="asp-input" id="lat" name="lat" type="number" step="any" min="-90" max="90" value="<?= e($filters['lat']) ?>" placeholder="Required for distance"></div>
  <div class="asp-filter-item"><label class="asp-label" for="lng">Search location longitude</label><input class="asp-input" id="lng" name="lng" type="number" step="any" min="-180" max="180" value="<?= e($filters['lng']) ?>" placeholder="Required for distance"></div>
  <div class="asp-filter-item"><label class="asp-label" for="distance">Within distance</label><select class="asp-select" id="distance" name="distance" <?= $canCalculateDistance?'':'disabled' ?>><option value="">Any distance</option><?php foreach ($allowedDistances as $km): ?><option value="<?= $km ?>" <?= $filters['distance']===$km?'selected':'' ?>><?= $km ?> km</option><?php endforeach; ?></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="sort">Sort by</label><select class="asp-select" id="sort" name="sort"><option value="recent" <?= $filters['sort']==='recent'?'selected':'' ?>>Recently Added</option><option value="nearest" <?= $filters['sort']==='nearest'?'selected':'' ?> <?= $canCalculateDistance?'':'disabled' ?>>Nearest First</option><option value="farthest" <?= $filters['sort']==='farthest'?'selected':'' ?> <?= $canCalculateDistance?'':'disabled' ?>>Farthest First</option><option value="az" <?= $filters['sort']==='az'?'selected':'' ?>>A–Z by business name</option><option value="za" <?= $filters['sort']==='za'?'selected':'' ?>>Z–A by business name</option></select></div>
  <?php if ($hasVerifiedHours): ?><label class="asp-filter-item asp-check-filter"><input type="checkbox" name="open_now" value="1" <?= $filters['open_now']==='1'?'checked':'' ?>> Open Now</label><?php endif; ?>
  <div class="asp-actions"><button class="asp-btn asp-btn-blue" type="submit">Search</button><?php if ($hasFilters): ?><a class="asp-btn asp-btn-light" href="index.php">Clear</a><?php endif; ?></div>
  <p class="asp-search-note" data-origin-note><?= !$validOrigin ? 'Enter a valid latitude and longitude to enable distance filtering and nearest/farthest sorting. No location is inferred.' : (!$hasProviderCoordinates ? 'Your search coordinates are valid, but no provider coordinates have been recorded, so distance filtering and sorting are unavailable.' : 'Distances use recorded provider coordinates and your entered search coordinates.') ?></p>
</form>

<div id="asp-results" aria-live="polite">
<p class="asp-meta" style="margin:0 0 .85rem">Showing <strong><?= count($results) ?></strong> of <strong><?= $total ?></strong> approved and active service providers.</p>
<?php if (!$results): ?><div class="asp-card"><p class="asp-empty">No Authorised Service Providers found in this area.</p></div><?php else: ?>
<div class="asp-grid-cards">
<?php foreach ($results as $row):
  $mapQuery = trim((string)$row['address'] . ', ' . (string)($row['locality'] ?? '') . ', ' . (string)$row['pincode'], ', ');
  $mapUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($mapQuery);
  $isOpen = false; $statusKnown = !empty($row['hours_verified']) && !empty($row['open_days']) && !empty($row['open_time']) && !empty($row['close_time']);
  if ($statusKnown) { $day = strtolower(date('D', strtotime((string)$row['server_date']))); $days = array_map('strtolower', array_map('trim', explode(',', (string)$row['open_days']))); $now = (string)$row['server_time']; $start=(string)$row['open_time']; $end=(string)$row['close_time']; $isOpen = in_array($day, $days, true) && ($start <= $end ? ($now >= $start && $now <= $end) : ($now >= $start || $now <= $end)); }
?>
<article class="asp-provider-card">
  <span class="asp-pill"><?= e($row['category_name'] ?? 'Service Provider') ?><?php if (!empty($row['subcategory_name'])): ?> · <?= e($row['subcategory_name']) ?><?php endif; ?></span>
  <h2><?= e($row['business_name']) ?></h2>
  <p class="asp-meta" style="margin:0"><strong>Complete address:</strong> <?= e($row['address']) ?><?php if (!empty($row['locality'])): ?>, <?= e($row['locality']) ?><?php endif; ?></p>
  <p class="asp-meta" style="margin:0"><strong>Pincode:</strong> <?= e($row['pincode']) ?></p>
  <?php if ($row['distance_km'] !== null): ?><p class="asp-meta" style="margin:0"><strong>Distance:</strong> <?= number_format((float)$row['distance_km'], 1) ?> km</p><?php endif; ?>
  <?php if ($statusKnown): ?><p class="asp-meta" style="margin:0"><strong>Status:</strong> <?= $isOpen?'Open now':'Closed' ?> · <?= e(substr((string)$row['open_time'],0,5)) ?>–<?= e(substr((string)$row['close_time'],0,5)) ?></p><?php endif; ?>
  <?php if (!empty($row['public_contact'])): ?><p class="asp-meta" style="margin:0"><strong>Public contact:</strong> <a href="tel:<?= e($row['public_contact']) ?>"><?= e($row['public_contact']) ?></a></p><?php endif; ?>
  <div class="asp-actions" style="margin-top:auto;padding-top:.5rem"><a class="asp-btn asp-btn-blue asp-btn-sm" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">Google Maps directions</a><a class="asp-btn asp-btn-light asp-btn-sm" href="provider.php?id=<?= (int)$row['id'] ?>">View Details</a></div>
</article>
<?php endforeach; ?></div>
<?php if ($pages > 1): ?><nav class="asp-pager" aria-label="Search results pages"><?php for ($p=1;$p<=$pages;$p++): ?><?php if($p===$page): ?><span class="current"><?= $p ?></span><?php else: ?><a href="index.php<?= e(asp_qs(['page'=>$p])) ?>"><?= $p ?></a><?php endif; ?><?php endfor; ?></nav><?php endif; ?>
<?php endif; ?></div>
<script id="asp-subcategories-json" type="application/json"><?= json_encode($subcatsByCat, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php asp_render_public_bottom();
