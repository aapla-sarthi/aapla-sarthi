<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();

$action = get('action');
$from   = get('from');
$to     = get('to');
$q      = get('q');

$where  = [];
$params = [];
if ($action !== '') {
    $where[] = 'l.action = ?';
    $params[] = $action;
}
if ($from !== '' && DateTime::createFromFormat('!Y-m-d', $from)) {
    $where[] = 'l.created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '' && DateTime::createFromFormat('!Y-m-d', $to)) {
    $where[] = 'l.created_at <= ?';
    $params[] = $to . ' 23:59:59';
}
if ($q !== '') {
    $where[] = '(l.new_values LIKE ? OR l.previous_values LIKE ? OR l.record_id = ? OR u.email LIKE ? OR u.mobile LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%", $q, "%{$q}%", "%{$q}%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
// Central audit_logs table (all modules), with the user who did it.
$base = "FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id {$whereSql}";

// ---------------------------------------------------------------- CSV export
if (get('export') === 'csv') {
    $stmt = $pdo->prepare("SELECT l.created_at, COALESCE(u.email, u.mobile) AS who, l.action, l.module, l.record_id,
                                  l.previous_values, l.new_values, l.ip_address {$base} ORDER BY l.id DESC");
    $stmt->execute($params);
    admin_audit($pdo, 'export_activity_log', 'audit_logs', null, $whereSql ? 'Filtered export' : 'Full export');

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="aapla-sarthi-activity-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Marathi/Hindi correctly
    fputcsv($out, ['Date & time', 'User', 'Action', 'Record type', 'Record ID', 'Details', 'IP']);
    while ($r = $stmt->fetch()) {
        $line = [$r['created_at'], $r['who'], $r['action'], $r['module'], $r['record_id'],
                 describe_audit($r['previous_values'], $r['new_values']), $r['ip_address']];
        // Neutralise spreadsheet formulas (CSV injection).
        fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $line));
    }
    exit;
}

$cnt = $pdo->prepare("SELECT COUNT(*) {$base}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'), 50);

$stmt = $pdo->prepare("SELECT l.*, COALESCE(u.email, u.mobile) AS admin_name {$base} ORDER BY l.id DESC LIMIT 50 OFFSET {$offset}");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$actions = $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Activity Log';
$active = 'activity';
require __DIR__ . '/includes/layout_top.php';
?>
<form class="filters" method="get">
  <div>
    <label for="action">Action</label>
    <select id="action" name="action">
      <option value="">All actions</option>
      <?php foreach ($actions as $a): ?>
        <option value="<?= e($a) ?>" <?= $a === $action ? 'selected' : '' ?>><?= e(str_replace('_', ' ', $a)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e($from) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e($to) ?>"></div>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Details, record ID or admin"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No activity found.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Date &amp; time</th><th>User</th><th>Action</th><th>Record</th><th>Details</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td data-label="When" style="white-space:nowrap"><?= e(date('d M Y, H:i', strtotime($r['created_at']))) ?></td>
        <td data-label="User"><?= e($r['admin_name'] ?? '—') ?></td>
        <td data-label="Action"><?= e(str_replace('_', ' ', $r['action'])) ?></td>
        <td data-label="Record"><?= e($r['module']) ?><?= $r['record_id'] !== null ? ' #' . e($r['record_id']) : '' ?></td>
        <td data-label="Details"><?= e(describe_audit($r['previous_values'], $r['new_values'])) ?></td>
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
