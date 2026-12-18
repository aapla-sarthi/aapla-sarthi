<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/payments_lib.php'; // send_csv()
require_admin();

/*
 * Email Delivery Logs (central `email_logs` table).
 * Monitors SMTP delivery status (pending / sent / failed), recipient, email type, and errors.
 */
$status = get('status');
$emailType = get('type');
$from = get('from');
$to = get('to');
$q = get('q');

$where = [];
$params = [];
if (in_array($status, ['pending', 'sent', 'failed'], true)) {
    $where[] = 'l.status = ?';
    $params[] = $status;
}
if ($emailType !== '') {
    $where[] = 'l.email_type = ?';
    $params[] = $emailType;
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
    $where[] = '(l.recipient_email LIKE ? OR l.subject LIKE ? OR l.error_message LIKE ? OR u.email LIKE ? OR u.mobile LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$base = "FROM email_logs l LEFT JOIN users u ON u.id = l.user_id {$whereSql}";

if (get('export') === 'csv') {
    $s = $pdo->prepare(
        "SELECT l.created_at, l.recipient_email, l.email_type, l.subject, l.status, l.sent_at, l.error_message {$base} ORDER BY l.id DESC"
    );
    $s->execute($params);
    admin_audit($pdo, 'export_email_logs', 'email_logs', null, $whereSql ? 'Filtered export' : 'Full export');
    send_csv('aapla-sarthi-email-logs-' . date('Y-m-d') . '.csv',
        ['Created', 'Recipient', 'Email type', 'Subject', 'Status', 'Sent at', 'Error'], $s);
}

$cnt = $pdo->prepare("SELECT COUNT(*) {$base}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'), 30);

$stmt = $pdo->prepare("SELECT l.*, COALESCE(u.email, u.mobile) AS user_label {$base} ORDER BY l.id DESC LIMIT 30 OFFSET {$offset}");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$types = $pdo->query('SELECT DISTINCT email_type FROM email_logs ORDER BY email_type')->fetchAll(PDO::FETCH_COLUMN);
$counts = $pdo->query('SELECT status, COUNT(*) FROM email_logs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

$pageTitle = 'Email Delivery Logs';
$active = 'email_logs';
require __DIR__ . '/includes/layout_top.php';
?>
<p class="hint" style="margin-top:-.5rem">Delivery history for outgoing emails. Edit email content on <a href="emails.php">Email Templates</a> and SMTP server details in <a href="settings.php#email">Website Settings</a>.</p>

<div class="stats">
  <a class="stat" href="email_logs.php?status=sent"><b><?= (int) ($counts['sent'] ?? 0) ?></b><span>Sent</span></a>
  <a class="stat<?= !empty($counts['failed']) ? ' attn' : '' ?>" href="email_logs.php?status=failed"><b><?= (int) ($counts['failed'] ?? 0) ?></b><span>Failed</span></a>
  <a class="stat" href="email_logs.php?status=pending"><b><?= (int) ($counts['pending'] ?? 0) ?></b><span>Pending</span></a>
</div>

<form class="filters" method="get">
  <div>
    <label for="status">Status</label>
    <select id="status" name="status">
      <option value="">All</option>
      <?php foreach (['sent', 'failed', 'pending'] as $st): ?>
        <option value="<?= e($st) ?>" <?= $status === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label for="type">Email type</label>
    <select id="type" name="type">
      <option value="">All types</option>
      <?php foreach ($types as $t): ?>
        <option value="<?= e($t) ?>" <?= $emailType === $t ? 'selected' : '' ?>><?= e(str_replace('_', ' ', $t)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e($from) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e($to) ?>"></div>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Recipient, subject or error"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($whereSql): ?><a class="btn btn-light" href="email_logs.php">Clear</a><?php endif; ?>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No email logs recorded yet.</p>
  <?php else: ?>
    <table class="stack">
      <thead><tr><th>Date &amp; time</th><th>Recipient</th><th>Type</th><th>Subject</th><th>Status</th><th>Details</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
          $badge = ['sent' => 'active', 'failed' => 'rejected', 'pending' => 'pending'][$r['status']] ?? 'hidden'; ?>
        <tr>
          <td data-label="When" style="white-space:nowrap"><?= e(date('d M Y, H:i', strtotime((string) ($r['sent_at'] ?: $r['created_at'])))) ?></td>
          <td data-label="Recipient"><?= e($r['recipient_email']) ?><?php if ($r['user_label']): ?><span class="sub"><?= e($r['user_label']) ?></span><?php endif; ?></td>
          <td data-label="Type"><code><?= e($r['email_type']) ?></code></td>
          <td data-label="Subject" class="col-name"><?= e($r['subject']) ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($badge) ?>"><?= e(ucfirst((string) $r['status'])) ?></span></td>
          <td data-label="Details"><?= $r['error_message'] ? '<span style="color:var(--bad)">' . e($r['error_message']) . '</span>' : '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> logs</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
