<?php
/**
 * Admin ASP Applications Review Queue
 * Owners: Shreya Sagurle (Review & Approve/Reject), Chirag Bangal (Admin Access)
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/asp_lib.php';
require dirname(__DIR__) . '/includes/layout.php';

$admin = require_asp_admin();

$status = get_str('status', 'pending');
$catId  = (int) get_str('category', '0');
$q      = get_str('q');

$where = [];
$params = [];

if ($status !== 'all' && in_array($status, ASP_ALLOWED_STATUSES, true)) {
    $where[] = 'sp.status = ?';
    $params[] = $status;
}
if ($catId > 0) {
    $where[] = 'sp.category_id = ?';
    $params[] = $catId;
}
if ($q !== '') {
    $where[] = '(sp.business_name LIKE ? OR sp.asp_code LIKE ? OR sp.pincode LIKE ? OR sp.contact_person LIKE ? OR sp.contact_number LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $q . '%', $like, $like);
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM service_providers sp {$whereSql}");
$cntStmt->execute($params);
$total = (int) $cntStmt->fetchColumn();
[$offset, $page, $pages] = asp_paginate($total, max(1, (int) get_str('page', '1')), 20);

$listStmt = $pdo->prepare(
    "SELECT sp.*, bc.name AS category_name, bsc.name AS subcategory_name
     FROM service_providers sp
     LEFT JOIN business_categories bc ON bc.id = sp.category_id
     LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
     {$whereSql}
     ORDER BY (sp.status = 'pending') DESC, sp.created_at DESC, sp.id DESC
     LIMIT 20 OFFSET ?"
);
foreach ($params as $i => $val) {
    $listStmt->bindValue($i + 1, $val);
}
$listStmt->bindValue(count($params) + 1, $offset, PDO::PARAM_INT);
$listStmt->execute();
$rows = $listStmt->fetchAll();

$categories = asp_get_categories($pdo, false);
$returnUrl = 'applications.php' . asp_qs();

asp_render_admin_top('ASP Applications Review', 'applications');
?>
<form class="asp-filters" method="get" action="applications.php">
  <div class="asp-filter-item" style="max-width:170px">
    <label class="asp-label" for="status">Status</label>
    <select class="asp-select" id="status" name="status">
      <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All Statuses</option>
      <?php foreach (ASP_ALLOWED_STATUSES as $st): ?>
        <option value="<?= e($st) ?>" <?= $status === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="asp-filter-item" style="max-width:220px">
    <label class="asp-label" for="category">Category</label>
    <select class="asp-select" id="category" name="category">
      <option value="">All Categories</option>
      <?php foreach ($categories as $cat): ?>
        <option value="<?= (int) $cat['id'] ?>" <?= $catId === (int) $cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="asp-filter-item">
    <label class="asp-label" for="q">Search</label>
    <input class="asp-input" id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Business name, ASP code, pincode, phone">
  </div>
  <div class="asp-actions">
    <button class="asp-btn asp-btn-blue" type="submit">Filter</button>
    <?php if ($status !== 'pending' || $catId > 0 || $q !== ''): ?>
      <a class="asp-btn asp-btn-light" href="applications.php">Reset</a>
    <?php endif; ?>
  </div>
</form>

<div class="asp-table-wrap">
  <?php if (!$rows): ?>
    <p class="asp-empty">No ASP applications found for this filter.</p>
  <?php else: ?>
    <table class="asp-table stack">
      <thead>
        <tr>
          <th>Business</th>
          <th>Category</th>
          <th>Contact (Admin Only)</th>
          <th>Location</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td data-label="Business">
              <a href="application_view.php?id=<?= (int) $r['id'] ?>"><strong><?= e($r['business_name']) ?></strong></a>
              <span class="asp-sub">
                <?= $r['asp_code'] ? 'Code: ' . e($r['asp_code']) : 'App #' . (int) $r['id'] ?>
                · Applied <?= e(date('d M Y', strtotime((string) $r['created_at']))) ?>
              </span>
            </td>
            <td data-label="Category">
              <?= e($r['category_name'] ?? '—') ?>
              <?php if (!empty($r['subcategory_name'])): ?>
                <span class="asp-sub"><?= e($r['subcategory_name']) ?></span>
              <?php endif; ?>
            </td>
            <td data-label="Contact">
              <?= e($r['contact_person']) ?>
              <span class="asp-sub"><?= e($r['contact_number']) ?><?= $r['email'] ? ' · ' . e($r['email']) : '' ?></span>
            </td>
            <td data-label="Location">
              <?= e($r['pincode']) ?>
              <span class="asp-sub"><?= e(mb_strimwidth((string) $r['address'], 0, 70, '...')) ?></span>
            </td>
            <td data-label="Status">
              <?= asp_status_badge((string) $r['status']) ?>
              <?php if ($r['status'] === 'approved' && !(int) $r['is_published']): ?>
                <span class="asp-sub">Unpublished</span>
              <?php endif; ?>
            </td>
            <td data-label="Actions">
              <div class="asp-actions">
                <a class="asp-btn asp-btn-light asp-btn-sm" href="application_view.php?id=<?= (int) $r['id'] ?>">Review</a>
                <?php if (in_array($r['status'], ['pending', 'rejected'], true)): ?>
                  <form method="post" action="application_action.php" class="asp-inline" data-confirm="Approve <?= e($r['business_name']) ?> and generate an ASP code?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
                    <button class="asp-btn asp-btn-ok asp-btn-sm" type="submit">Approve</button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
  <nav class="asp-pager" aria-label="Applications pages">
    <?php for ($p = 1; $p <= $pages; $p++): ?>
      <?php if ($p === $page): ?>
        <span class="current"><?= $p ?></span>
      <?php else: ?>
        <a href="applications.php<?= e(asp_qs(['page' => $p])) ?>"><?= $p ?></a>
      <?php endif; ?>
    <?php endfor; ?>
  </nav>
<?php endif; ?>
<?php
asp_render_admin_bottom();
