<?php
/**
 * Public Authorised Service Provider (ASP) Directory & Search
 * Owners: Ketaki Tagad (Public Search), Chirag Bangal (Privacy Enforcement)
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

$filters = [
    'pincode'     => preg_replace('/\D/', '', get_str('pincode')),
    'q'           => get_str('q'),
    'category'    => get_str('category'),
    'subcategory' => get_str('subcategory'),
];

$categories = asp_get_categories($pdo, true);
$subcatsByCat = asp_get_subcategories_grouped($pdo, true);

// First fetch total count cleanly via search helper
$pageNum = max(1, (int) get_str('page', '1'));
$probe = asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, 0);
$total = $probe['total'];
[$offset, $page, $pages] = asp_paginate($total, $pageNum, ASP_PAGE_SIZE);
$results = ($page === 1)
    ? $probe['rows']
    : asp_search_public_providers($pdo, $filters, ASP_PAGE_SIZE, $offset)['rows'];

$hasFilters = ($filters['pincode'] !== '' || $filters['q'] !== '' || (int) $filters['category'] > 0 || (int) $filters['subcategory'] > 0);

$pageTitle = 'Authorised Service Providers';
asp_render_public_top($pageTitle, 'search');
?>
<section class="asp-hero">
  <h1>Find Authorised Service Providers</h1>
  <p>Search verified and active Aapla Sarthi healthcare and general business partners by pincode, business name, or category.</p>
  <div class="asp-hero-actions">
    <a class="asp-btn asp-btn-primary" href="apply.php">Apply as Service Provider</a>
  </div>
</section>

<form class="asp-filters" method="get" action="index.php">
  <div class="asp-filter-item" style="max-width:160px">
    <label class="asp-label" for="pincode">Pincode</label>
    <input class="asp-input" id="pincode" name="pincode" type="text" inputmode="numeric" maxlength="6" data-digits-only value="<?= e($filters['pincode']) ?>" placeholder="e.g. 422001">
  </div>
  <div class="asp-filter-item">
    <label class="asp-label" for="q">Business Name</label>
    <input class="asp-input" id="q" name="q" type="search" maxlength="120" value="<?= e($filters['q']) ?>" placeholder="Search business name">
  </div>
  <div class="asp-filter-item">
    <label class="asp-label" for="category">Category</label>
    <select class="asp-select" id="category" name="category" data-asp-category>
      <option value="">All Categories</option>
      <?php foreach ($categories as $cat): ?>
        <option value="<?= (int) $cat['id'] ?>" <?= (int) $filters['category'] === (int) $cat['id'] ? 'selected' : '' ?>>
          <?= e($cat['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="asp-filter-item">
    <label class="asp-label" for="subcategory">Subcategory</label>
    <select class="asp-select" id="subcategory" name="subcategory" data-asp-subcategory data-selected="<?= e($filters['subcategory']) ?>" data-placeholder="All Subcategories">
      <option value="">All Subcategories</option>
    </select>
  </div>
  <div class="asp-actions">
    <button class="asp-btn asp-btn-blue" type="submit">Search</button>
    <?php if ($hasFilters): ?>
      <a class="asp-btn asp-btn-light" href="index.php">Clear</a>
    <?php endif; ?>
  </div>
</form>

<p class="asp-meta" style="margin:0 0 .85rem">
  Showing <strong><?= count($results) ?></strong> of <strong><?= $total ?></strong> approved &amp; active service provider<?= $total === 1 ? '' : 's' ?>.
</p>

<?php if (!$results): ?>
  <div class="asp-card">
    <p class="asp-empty">
      No approved and active service providers matched your search.
      <?php if ($hasFilters): ?><a href="index.php">View all active providers</a>.<?php endif; ?>
    </p>
  </div>
<?php else: ?>
  <div class="asp-grid-cards">
    <?php foreach ($results as $row): ?>
      <article class="asp-provider-card">
        <span class="asp-pill">
          <?= e($row['category_name'] ?? 'Service Provider') ?>
          <?php if (!empty($row['subcategory_name'])): ?> · <?= e($row['subcategory_name']) ?><?php endif; ?>
        </span>
        <h2><?= e($row['business_name']) ?></h2>
        <p class="asp-meta" style="margin:0"><?= e($row['address']) ?></p>
        <p class="asp-meta" style="margin:0"><strong>Pincode:</strong> <?= e($row['pincode']) ?></p>
        <div style="margin-top:auto;padding-top:.5rem">
          <a class="asp-btn asp-btn-blue asp-btn-sm" href="provider.php?id=<?= (int) $row['id'] ?>">View Details →</a>
        </div>
      </article>
    <?php endforeach; ?>
  </div>

  <?php if ($pages > 1): ?>
    <nav class="asp-pager" aria-label="Search results pages">
      <?php for ($p = 1; $p <= $pages; $p++): ?>
        <?php if ($p === $page): ?>
          <span class="current"><?= $p ?></span>
        <?php else: ?>
          <a href="index.php<?= e(asp_qs(['page' => $p])) ?>"><?= $p ?></a>
        <?php endif; ?>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<script id="asp-subcategories-json" type="application/json"><?= json_encode($subcatsByCat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php
asp_render_public_bottom();
