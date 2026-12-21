<?php
/** Public ASP directory and search. */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

$allowedSorts = ['recent', 'az', 'za'];
$sortInput = get_str('sort', 'recent');
$filters = [
    'pincode' => substr(preg_replace('/\D/', '', get_str('pincode')), 0, 6),
    'q' => mb_substr(get_str('q'), 0, 120),
    'group' => in_array(get_str('group'), ['healthcare', 'general'], true) ? get_str('group') : '',
    'category' => ctype_digit(get_str('category')) ? get_str('category') : '',
    'subcategory' => ctype_digit(get_str('subcategory')) ? get_str('subcategory') : '',
    'area' => mb_substr(get_str('area'), 0, 100),
    'sort' => in_array($sortInput, $allowedSorts, true) ? $sortInput : 'recent',
];

$categories = asp_get_categories($pdo, true);
$subcatsByCat = asp_get_subcategories_grouped($pdo, true);
$pageNum = max(1, (int) get_str('page', '1'));
$probe = asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, 0);
$total = $probe['total'];
[$offset, $page, $pages] = asp_paginate($total, $pageNum, ASP_PAGE_SIZE);
$results = $page === 1 ? $probe['rows'] : asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, $offset)['rows'];
$pageTitle = 'Authorised Service Providers';
asp_render_public_top($pageTitle, 'search');
?>
<section class="asp-hero">
  <h1>Find Authorised Service Providers</h1>
  <p>Search admin-approved and active Authorised Service Providers across healthcare and general business categories by PIN code or area.</p>
  <div class="asp-hero-actions"><a class="asp-btn asp-btn-primary" href="apply.php">Apply as an Authorised Service Provider</a></div>
</section>

<form class="asp-filters asp-search-filters" method="get" action="index.php" data-asp-live-search>
  <div class="asp-filter-item"><label class="asp-label" for="group">Business Type</label><select class="asp-select" id="group" name="group"><option value="">Healthcare or General Business</option><option value="healthcare" <?= $filters['group']==='healthcare'?'selected':'' ?>>Healthcare</option><option value="general" <?= $filters['group']==='general'?'selected':'' ?>>General Business</option></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="category">Category</label><select class="asp-select" id="category" name="category" data-search-category><option value="">All active categories</option><?php foreach ($categories as $cat): ?><option value="<?= (int)$cat['id'] ?>" data-group="<?= e($cat['cat_group']) ?>" <?= (string)$cat['id']===$filters['category']?'selected':'' ?>><?= e($cat['name']) ?></option><?php endforeach; ?></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="subcategory">Subcategory</label><select class="asp-select" id="subcategory" name="subcategory" data-search-subcategory data-selected="<?= e($filters['subcategory']) ?>"><option value="">All active subcategories</option></select></div>
  <div class="asp-filter-item"><label class="asp-label" for="area">Location / Area</label><input class="asp-input" id="area" name="area" maxlength="100" value="<?= e($filters['area']) ?>" placeholder="City, district, or locality"></div>
  <div class="asp-filter-item"><label class="asp-label" for="q">Business Name</label><input class="asp-input" id="q" name="q" type="search" maxlength="120" value="<?= e($filters['q']) ?>" placeholder="Search name"></div>
  <div class="asp-filter-item"><label class="asp-label" for="pincode">Pincode</label><input class="asp-input" id="pincode" name="pincode" inputmode="numeric" maxlength="6" data-digits-only value="<?= e($filters['pincode']) ?>" placeholder="e.g. 422001"></div>
  <div class="asp-filter-item"><label class="asp-label" for="sort">Sort by</label><select class="asp-select" id="sort" name="sort"><option value="recent" <?= $filters['sort']==='recent'?'selected':'' ?>>Recently Added</option><option value="az" <?= $filters['sort']==='az'?'selected':'' ?>>A–Z by business name</option><option value="za" <?= $filters['sort']==='za'?'selected':'' ?>>Z–A by business name</option></select></div>
  <div class="asp-actions"><button class="asp-btn asp-btn-blue" type="submit">Search</button><a class="asp-btn asp-btn-light" href="index.php">Clear</a></div>
  <p class="asp-search-note">Distance and nearest/farthest sorting require provider coordinates; Open Now requires verified hours; public phone display requires an explicit approval field. Team G’s shared ASP schema does not include these fields, so these features are unavailable.</p>
</form>

<div id="asp-results" aria-live="polite">
<p class="asp-meta" style="margin:0 0 .85rem">Showing <strong><?= count($results) ?></strong> of <strong><?= $total ?></strong> approved and active Authorised Service Providers.</p>
<?php if (!$results): ?><div class="asp-card"><p class="asp-empty">No Authorised Service Providers found in this area.</p></div><?php else: ?>
<div class="asp-grid-cards">
<?php foreach ($results as $row):
  $addressParts = array_filter([
      trim((string) ($row['address'] ?? '')),
      trim((string) ($row['city'] ?? '')),
      trim((string) ($row['district'] ?? '')),
      trim((string) ($row['pincode'] ?? '')),
  ], static fn($part) => $part !== '');
  $completeAddress = implode(', ', $addressParts);
  $mapUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($completeAddress);
?>
<article class="asp-provider-card">
  <span class="asp-pill"><?= e($row['category_name'] ?? 'Authorised Service Provider') ?><?php if (!empty($row['subcategory_name'])): ?> · <?= e($row['subcategory_name']) ?><?php endif; ?></span>
  <h2><?= e($row['business_name']) ?></h2>
  <p class="asp-meta" style="margin:0"><strong>Complete address:</strong> <?= e($completeAddress ?: 'Address unavailable') ?></p>
  <p class="asp-meta" style="margin:0"><strong>Pincode:</strong> <?= e($row['pincode']) ?></p>
  <div class="asp-actions" style="margin-top:auto;padding-top:.5rem"><a class="asp-btn asp-btn-blue asp-btn-sm" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">Google Maps directions</a><a class="asp-btn asp-btn-light asp-btn-sm" href="provider.php?id=<?= (int)$row['id'] ?>">View Details</a></div>
</article>
<?php endforeach; ?></div>
<?php if ($pages > 1): ?><nav class="asp-pager" aria-label="Search results pages"><?php for ($p=1;$p<=$pages;$p++): ?><?php if($p===$page): ?><span class="current"><?= $p ?></span><?php else: ?><a href="index.php<?= e(asp_qs(['page'=>$p])) ?>"><?= $p ?></a><?php endif; ?><?php endfor; ?></nav><?php endif; ?>
<?php endif; ?></div>
<script id="asp-subcategories-json" type="application/json"><?= json_encode($subcatsByCat, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php asp_render_public_bottom();
