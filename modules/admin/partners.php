<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/partners_lib.php';
require_admin();

$status = get('status');
$catId  = (int) get('category');
$loc    = get('loc');
$q      = get('q');

$where  = [];
$params = [];
if (in_array($status, PARTNER_STATUSES, true)) {
    $where[] = 'sp.status = ?';
    $params[] = $status;
} elseif ($status === 'live') {
    $where[] = "sp.status = 'approved' AND sp.is_published = 1
                AND (sp.tieup_start IS NULL OR sp.tieup_start <= CURDATE())
                AND (sp.tieup_end IS NULL OR sp.tieup_end >= CURDATE())";
} elseif ($status === 'expired') {
    $where[] = "sp.status = 'approved' AND sp.tieup_end < CURDATE()";
}
if ($catId > 0) {
    $where[] = 'sp.category_id = ?';
    $params[] = $catId;
}
if ($loc !== '') {
    $where[] = '(sp.city LIKE ? OR sp.district LIKE ? OR sp.pincode LIKE ?)';
    array_push($params, "%{$loc}%", "%{$loc}%", "{$loc}%");
}
if ($q !== '') {
    $where[] = '(sp.business_name LIKE ? OR sp.asp_code LIKE ? OR sp.contact_person LIKE ? OR sp.contact_number LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM service_providers sp {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$stmt = $pdo->prepare(
    "SELECT sp.*, bc.name AS category_name, bsc.name AS subcategory_name
     FROM service_providers sp
     LEFT JOIN business_categories bc ON bc.id = sp.category_id
     LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
     {$whereSql}
     ORDER BY (sp.status = 'pending') DESC, COALESCE(sp.approved_at, sp.created_at) DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$categories = $pdo->query('SELECT id, name FROM business_categories ORDER BY cat_group, sort_order, name')->fetchAll();
$returnUrl = 'partners.php' . qs();

$pageTitle = 'Tie-ups / Partners';
$active = 'partners';
require __DIR__ . '/includes/layout_top.php';
?>
<p class="hint" style="margin-top:-.5rem">Partners appear on the website only when they are <b>approved</b>, <b>published</b> and inside their tie-up dates. Expired, suspended or cancelled tie-ups are hidden automatically.</p>

<div class="filters">
  <form class="filters" method="get" style="margin:0;flex:1">
    <div>
      <label for="status">Status</label>
      <select id="status" name="status">
        <option value="">All</option>
        <option value="live" <?= $status === 'live' ? 'selected' : '' ?>>Live on website</option>
        <option value="expired" <?= $status === 'expired' ? 'selected' : '' ?>>Expired tie-up</option>
        <?php foreach (PARTNER_STATUSES as $s): ?>
          <option value="<?= e($s) ?>" <?= $s === $status ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="category">Category</label>
      <select id="category" name="category">
        <option value="">All</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= (int) $c['id'] ?>" <?= $catId === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="loc">Location</label>
      <input id="loc" name="loc" type="search" value="<?= e($loc) ?>" placeholder="City, district or pincode">
    </div>
    <div style="flex:1;min-width:180px">
      <label for="q">Search</label>
      <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Name, ASP code, contact">
    </div>
    <button class="btn btn-blue" type="submit">Filter</button>
    <?php if ($status !== '' || $catId > 0 || $loc !== '' || $q !== ''): ?><a class="btn btn-light" href="partners.php">Clear</a><?php endif; ?>
  </form>
  <a class="btn btn-primary" href="partner_edit.php">+ Add tie-up</a>
</div>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No partners found. <a href="partner_edit.php">Add a tie-up</a>.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr>
      <th></th><th>Partner</th><th>Category</th><th>Location</th><th>Member discount</th>
      <th>Tie-up period</th><th>Status</th><th>Website</th><th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $p):
        [$visKey, $visLabel, $visReason] = partner_visibility($p); ?>
      <tr>
        <td data-label=""><?php if ($p['logo_path']): ?><img class="thumb" src="<?= e(partner_logo_url($p['logo_path'])) ?>" alt=""><?php endif; ?></td>
        <td class="col-name" data-label="Partner"><a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><b><?= e($p['business_name']) ?></b></a>
          <span class="sub"><?= $p['asp_code'] ? e($p['asp_code']) . ' · ' : '' ?><?= e($p['contact_person']) ?> · <?= e($p['contact_number']) ?></span>
          <?php if ($p['source'] === 'application'): ?><span class="sub">Applied online</span><?php endif; ?></td>
        <td data-label="Category"><?= e($p['category_name'] ?? '—') ?><?php if ($p['subcategory_name']): ?><span class="sub"><?= e($p['subcategory_name']) ?></span><?php endif; ?></td>
        <td data-label="Location"><?= e($p['city'] ?? '') ?><span class="sub"><?= e(trim(($p['district'] ? $p['district'] . ' · ' : '') . $p['pincode'])) ?></span></td>
        <td data-label="Discount"><?= e($p['discount_text'] ?? '—') ?></td>
        <td data-label="Tie-up"><?= $p['tieup_start'] ? e(date('d M Y', strtotime($p['tieup_start']))) : '—' ?>
          <span class="sub">to <?= $p['tieup_end'] ? e(date('d M Y', strtotime($p['tieup_end']))) : 'no end date' ?></span></td>
        <td data-label="Status"><?= status_badge($p['status']) ?></td>
        <td data-label="Website"><span class="badge badge-<?= e($visKey) ?>" title="<?= e($visReason) ?>"><?= e($visLabel) ?></span>
          <?php if ($visReason): ?><span class="sub"><?= e($visReason) ?></span><?php endif; ?></td>
        <td data-label="">
          <div class="actions">
            <?php foreach (['approve' => 'btn-ok', 'reject' => 'btn-bad'] as $act => $cls):
                if (!in_array($p['status'], PARTNER_TRANSITIONS[$act][0], true)) continue; ?>
              <form method="post" action="partner_action.php" class="inline"<?= $act === 'reject' ? ' data-confirm="Reject ' . e($p['business_name']) . '?"' : '' ?>>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="action" value="<?= e($act) ?>">
                <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
                <button class="btn btn-sm <?= $cls ?>" type="submit"><?= e(ucfirst($act)) ?></button>
              </form>
            <?php endforeach; ?>
            <a class="btn btn-sm btn-light" href="partner_edit.php?id=<?= (int) $p['id'] ?>">Edit</a>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> partners</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
