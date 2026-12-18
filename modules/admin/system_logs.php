<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/payments_lib.php'; // send_csv()
require_admin();

/*
 * System & Error Logs (central `system_logs` table + runtime health checks).
 */
$module = get('module');
$action = get('action');
$from = get('from');
$to = get('to');
$q = get('q');

$where = [];
$params = [];
if ($module !== '') {
    $where[] = 's.module = ?';
    $params[] = $module;
}
if ($action !== '') {
    $where[] = 's.action = ?';
    $params[] = $action;
}
if ($from !== '' && DateTime::createFromFormat('!Y-m-d', $from)) {
    $where[] = 's.created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '' && DateTime::createFromFormat('!Y-m-d', $to)) {
    $where[] = 's.created_at <= ?';
    $params[] = $to . ' 23:59:59';
}
if ($q !== '') {
    $where[] = '(s.description LIKE ? OR s.module LIKE ? OR s.action LIKE ? OR u.email LIKE ? OR u.mobile LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$base = "FROM system_logs s LEFT JOIN users u ON u.id = s.user_id {$whereSql}";

if (get('export') === 'csv') {
    $st = $pdo->prepare("SELECT s.created_at, COALESCE(u.email, u.mobile) AS who, s.module, s.action, s.description, s.ip_address {$base} ORDER BY s.id DESC");
    $st->execute($params);
    admin_audit($pdo, 'export_system_logs', 'system_logs', null, $whereSql ? 'Filtered export' : 'Full export');
    send_csv('aapla-sarthi-system-logs-' . date('Y-m-d') . '.csv',
        ['Date & time', 'User', 'Module', 'Action', 'Description', 'IP'], $st);
}

$cnt = $pdo->prepare("SELECT COUNT(*) {$base}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'), 30);

$stmt = $pdo->prepare("SELECT s.*, COALESCE(u.email, u.mobile) AS user_label {$base} ORDER BY s.id DESC LIMIT 30 OFFSET {$offset}");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$modules = $pdo->query('SELECT DISTINCT module FROM system_logs ORDER BY module')->fetchAll(PDO::FETCH_COLUMN);
$actions = $pdo->query('SELECT DISTINCT action FROM system_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);

$checks = [
    'PHP Version'    => [version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION],
    'PDO MySQL'      => [extension_loaded('pdo_mysql'), extension_loaded('pdo_mysql') ? 'Loaded' : 'Missing'],
    'cURL'           => [extension_loaded('curl'), extension_loaded('curl') ? 'Loaded' : 'Missing'],
    'OpenSSL'        => [extension_loaded('openssl'), extension_loaded('openssl') ? 'Loaded' : 'Missing'],
    'Fileinfo'       => [extension_loaded('fileinfo'), extension_loaded('fileinfo') ? 'Loaded' : 'Missing'],
    'GD'             => [extension_loaded('gd'), extension_loaded('gd') ? 'Loaded' : 'Missing'],
    'Uploads folder' => [is_dir(PROJECT_ROOT . '/assets/uploads') && is_writable(PROJECT_ROOT . '/assets/uploads'), is_writable(PROJECT_ROOT . '/assets/uploads') ? 'Writable' : 'Check permissions'],
    'Storage folder' => [is_dir(PROJECT_ROOT . '/storage') && is_writable(PROJECT_ROOT . '/storage'), is_writable(PROJECT_ROOT . '/storage') ? 'Writable' : 'Check permissions'],
];

$pageTitle = 'System & Error Logs';
$active = 'system_logs';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Environment Health</h2>
  <div class="stats" style="margin-bottom:0">
    <?php foreach ($checks as $label => [$ok, $val]): ?>
      <div class="stat<?= $ok ? '' : ' attn' ?>">
        <b style="font-size:1.1rem"><?= e($val) ?></b>
        <span><?= e($label) ?></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<form class="filters" method="get">
  <div>
    <label for="module">Module</label>
    <select id="module" name="module">
      <option value="">All modules</option>
      <?php foreach ($modules as $m): ?>
        <option value="<?= e($m) ?>" <?= $module === $m ? 'selected' : '' ?>><?= e($m) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label for="action">Action</label>
    <select id="action" name="action">
      <option value="">All actions</option>
      <?php foreach ($actions as $a): ?>
        <option value="<?= e($a) ?>" <?= $action === $a ? 'selected' : '' ?>><?= e($a) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e($from) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e($to) ?>"></div>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Description, module or user"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($whereSql): ?><a class="btn btn-light" href="system_logs.php">Clear</a><?php endif; ?>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No system events or errors recorded yet.</p>
  <?php else: ?>
    <table class="stack">
      <thead><tr><th>Date &amp; time</th><th>Module</th><th>Action</th><th>Description</th><th>User</th><th>IP</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td data-label="When" style="white-space:nowrap"><?= e(date('d M Y, H:i', strtotime((string) $r['created_at']))) ?></td>
          <td data-label="Module"><code><?= e($r['module']) ?></code></td>
          <td data-label="Action"><?= e($r['action']) ?></td>
          <td data-label="Description" class="col-name"><?= e($r['description'] ?? '—') ?></td>
          <td data-label="User"><?= e($r['user_label'] ?? 'System') ?></td>
          <td data-label="IP"><?= e($r['ip_address'] ?? '') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> entries</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
