<?php
/**
 * Admin Support Request Management (Team G – Requirement 11)
 * Uses central support_requests + support_categories tables and shared Admin auth/layout.
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_once PROJECT_ROOT . '/modules/support/includes/support_lib.php';
$me = require_admin();

$statuses = support_allowed_statuses();
$allowedTransitions = [
    'pending'     => ['in_progress', 'resolved', 'rejected'],
    'in_progress' => ['resolved', 'rejected', 'pending'],
    'resolved'    => ['in_progress'],
    'rejected'    => ['in_progress', 'pending'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $reqId = (int) post('id');
    $back = 'support.php' . ($reqId > 0 && get('id') !== '' ? '?id=' . $reqId : '');

    try {
        $s = $pdo->prepare('SELECT * FROM support_requests WHERE id = ? LIMIT 1');
        $s->execute([$reqId]);
        $req = $s->fetch() ?: throw new RuntimeException('Support request not found.');

        if ($action === 'set_status') {
            $to = post('to');
            if (!isset($statuses[$to])) {
                throw new RuntimeException('Unsupported support status selected.');
            }
            if (!in_array($to, $allowedTransitions[$req['status']] ?? [], true)) {
                throw new RuntimeException('Status cannot change from ' . ($statuses[$req['status']] ?? $req['status']) . ' to ' . $statuses[$to] . '.');
            }
            $pdo->prepare(
                'UPDATE support_requests
                 SET status = ?, status_updated_at = NOW(), status_updated_by = ?
                 WHERE id = ?'
            )->execute([$to, $me['id'], $reqId]);

            admin_audit(
                $pdo,
                'support_request_status',
                'support_requests',
                $reqId,
                $req['request_reference'],
                ['Status' => $statuses[$req['status']] ?? $req['status']],
                ['Status' => $statuses[$to]]
            );
            flash('success', "Request {$req['request_reference']} marked as {$statuses[$to]}.");
        } else {
            throw new RuntimeException('Unknown support action.');
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect($back);
}

$statusBadge = static function (string $s): string {
    $map = [
        'pending'     => 'pending',
        'in_progress' => 'approved',
        'resolved'    => 'active',
        'rejected'    => 'rejected',
    ];
    $key = $map[$s] ?? 'hidden';
    $label = support_allowed_statuses()[$s] ?? ucfirst($s);
    return '<span class="badge badge-' . $key . '">' . e($label) . '</span>';
};

$verifyBadge = static function (string $state): string {
    return match ($state) {
        'verified_active'   => '<span class="badge badge-active">Verified Active Card</span>',
        'verified_inactive' => '<span class="badge badge-pending">Matched (Inactive / Expired)</span>',
        default             => '<span class="badge badge-hidden">Public / Unverified Card</span>',
    };
};

$emailBadge = static function (string $emailStatus): string {
    $cls = $emailStatus === 'sent' ? 'active' : ($emailStatus === 'failed' ? 'rejected' : 'pending');
    return '<span class="badge badge-' . $cls . '">' . e(ucfirst($emailStatus)) . '</span>';
};

// Detail view
if (get('id') !== '') {
    $s = $pdo->prepare(
        'SELECT sr.*, sc.name AS current_category_name, COALESCE(u.email, u.mobile) AS updated_by_user
         FROM support_requests sr
         LEFT JOIN support_categories sc ON sc.id = sr.category_id
         LEFT JOIN users u ON u.id = sr.status_updated_by
         WHERE sr.id = ?
         LIMIT 1'
    );
    $s->execute([(int) get('id')]);
    $req = $s->fetch();
    if (!$req) {
        flash('error', 'Support request not found.');
        redirect('support.php');
    }

    $emailLog = null;
    if (!empty($req['email_log_id'])) {
        $el = $pdo->prepare('SELECT id, recipient_email, subject, status, error_message, sent_at, created_at FROM email_logs WHERE id = ? LIMIT 1');
        $el->execute([(int) $req['email_log_id']]);
        $emailLog = $el->fetch() ?: null;
    }

    $nextStates = $allowedTransitions[$req['status']] ?? [];
    $pageTitle = 'Support Request ' . $req['request_reference'];
    $active = 'support';
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="support.php">← All support requests</a></p>
    <div class="grid-2">
      <section class="card">
        <h2>Request Details</h2>
        <dl class="kv">
          <dt>Reference</dt><dd><code><?= e($req['request_reference']) ?></code></dd>
          <dt>ID Card Number</dt><dd><b><?= e($req['id_card_number']) ?></b></dd>
          <dt>Card Check</dt><dd><?= $verifyBadge($req['card_verification_state']) ?></dd>
          <dt>Category</dt><dd><?= e($req['category_name_snapshot']) ?></dd>
          <dt>Submitted</dt><dd><?= e(date('d M Y, H:i', strtotime((string) $req['submitted_at']))) ?></dd>
          <dt>Status</dt><dd><?= $statusBadge($req['status']) ?></dd>
          <dt>Last Updated</dt><dd><?= $req['status_updated_at'] ? e(date('d M Y, H:i', strtotime((string) $req['status_updated_at']))) . ($req['updated_by_user'] ? ' by ' . e($req['updated_by_user']) : '') : '—' ?></dd>
        </dl>
      </section>

      <section class="card">
        <h2>Email Notification Status</h2>
        <dl class="kv">
          <dt>Delivery Status</dt><dd><?= $emailBadge($req['email_status']) ?></dd>
          <dt>Target Address</dt><dd><code><?= e($emailLog['recipient_email'] ?? mail_recipient_for_purpose('support')) ?></code></dd>
          <?php if ($emailLog): ?>
            <dt>Logged Subject</dt><dd><?= e($emailLog['subject']) ?></dd>
            <dt>Email Log ID</dt><dd><a href="email_logs.php?q=<?= urlencode((string) $emailLog['recipient_email']) ?>">#<?= (int) $emailLog['id'] ?></a></dd>
            <?php if (!empty($emailLog['error_message'])): ?>
              <dt>Failure Note</dt><dd><?= e($emailLog['error_message']) ?></dd>
            <?php endif; ?>
          <?php endif; ?>
        </dl>

        <h3 style="margin-top:1.25rem">Update Request Status</h3>
        <div style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.5rem">
          <?php foreach ($nextStates as $target): ?>
            <form method="post" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="set_status">
              <input type="hidden" name="id" value="<?= (int) $req['id'] ?>">
              <input type="hidden" name="to" value="<?= e($target) ?>">
              <button type="submit" class="btn btn-sm <?= $target === 'resolved' ? 'btn-primary' : ($target === 'rejected' ? 'btn-danger' : 'btn-light') ?>">
                Mark <?= e($statuses[$target]) ?>
              </button>
            </form>
          <?php endforeach; ?>
        </div>
      </section>
    </div>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// Filters & List View
$q = get('q');
$fCat = (int) get('category_id');
$fStatus = get('status');
$fEmail = get('email_status');

$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(sr.request_reference LIKE ? OR sr.id_card_number LIKE ?)';
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}
if ($fCat > 0) {
    $where[] = 'sr.category_id = ?';
    $params[] = $fCat;
}
if (isset($statuses[$fStatus])) {
    $where[] = 'sr.status = ?';
    $params[] = $fStatus;
}
if (in_array($fEmail, ['pending', 'sent', 'failed'], true)) {
    $where[] = 'sr.email_status = ?';
    $params[] = $fEmail;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$counts = $pdo->query(
    "SELECT
       COUNT(*) AS total_all,
       SUM(status = 'pending') AS cnt_pending,
       SUM(status = 'in_progress') AS cnt_in_progress,
       SUM(status = 'resolved') AS cnt_resolved,
       SUM(status = 'rejected') AS cnt_rejected,
       SUM(email_status = 'failed') AS cnt_email_failed
     FROM support_requests"
)->fetch();

$categories = $pdo->query('SELECT id, name, is_active FROM support_categories ORDER BY display_order ASC, name ASC')->fetchAll();

$cStmt = $pdo->prepare("SELECT COUNT(*) FROM support_requests sr {$whereSql}");
$cStmt->execute($params);
$total = (int) $cStmt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$lStmt = $pdo->prepare(
    "SELECT sr.*
     FROM support_requests sr
     {$whereSql}
     ORDER BY sr.id DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$lStmt->execute($params);
$rows = $lStmt->fetchAll();

$pageTitle = 'Support Requests';
$active = 'support';
require __DIR__ . '/includes/layout_top.php';
?>
<div class="stats" style="margin-bottom:1rem">
  <div class="stat"><div class="stat-k">Pending</div><div class="stat-v"><?= (int) ($counts['cnt_pending'] ?? 0) ?></div></div>
  <div class="stat"><div class="stat-k">In Progress</div><div class="stat-v"><?= (int) ($counts['cnt_in_progress'] ?? 0) ?></div></div>
  <div class="stat"><div class="stat-k">Resolved</div><div class="stat-v"><?= (int) ($counts['cnt_resolved'] ?? 0) ?></div></div>
  <div class="stat"><div class="stat-k">Rejected</div><div class="stat-v"><?= (int) ($counts['cnt_rejected'] ?? 0) ?></div></div>
  <div class="stat"><div class="stat-k">Email Failed</div><div class="stat-v"><?= (int) ($counts['cnt_email_failed'] ?? 0) ?></div></div>
</div>

<section class="card" style="margin-bottom:1rem">
  <form method="get" class="filters">
    <div><label for="q">Reference / Card ID</label><input id="q" name="q" value="<?= e($q) ?>" placeholder="SUP-... or H-..."></div>
    <div><label for="category_id">Category</label>
      <select id="category_id" name="category_id">
        <option value="">All categories</option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= (int) $cat['id'] ?>" <?= $fCat === (int) $cat['id'] ? 'selected' : '' ?>>
            <?= e($cat['name']) ?><?= !$cat['is_active'] ? ' (Inactive)' : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label for="status">Status</label>
      <select id="status" name="status">
        <option value="">All statuses</option>
        <?php foreach ($statuses as $k => $lbl): ?>
          <option value="<?= e($k) ?>" <?= $fStatus === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label for="email_status">Email Notification</label>
      <select id="email_status" name="email_status">
        <option value="">All</option>
        <option value="sent" <?= $fEmail === 'sent' ? 'selected' : '' ?>>Sent</option>
        <option value="failed" <?= $fEmail === 'failed' ? 'selected' : '' ?>>Failed</option>
        <option value="pending" <?= $fEmail === 'pending' ? 'selected' : '' ?>>Pending</option>
      </select>
    </div>
    <div style="align-self:end;display:flex;gap:.5rem">
      <button class="btn btn-primary" type="submit">Filter</button>
      <a class="btn btn-light" href="support.php">Reset</a>
      <a class="btn btn-light" href="support_categories.php">Manage Categories</a>
    </div>
  </form>
</section>

<div class="table-wrap">
  <table class="stack">
    <thead>
      <tr><th>Reference</th><th>ID Card Number</th><th>Support Category</th><th>Submitted</th><th>Status</th><th>Email Status</th><th>Actions</th></tr>
    </thead>
    <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="empty">No support requests match the current filter.</td></tr>
      <?php else: ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td data-label="Reference"><code><?= e($r['request_reference']) ?></code></td>
            <td data-label="ID Card Number"><b><?= e($r['id_card_number']) ?></b><span class="sub"><?= $verifyBadge($r['card_verification_state']) ?></span></td>
            <td data-label="Support Category"><?= e($r['category_name_snapshot']) ?></td>
            <td data-label="Submitted"><?= e(date('d M Y, H:i', strtotime((string) $r['submitted_at']))) ?></td>
            <td data-label="Status"><?= $statusBadge($r['status']) ?></td>
            <td data-label="Email Status"><?= $emailBadge($r['email_status']) ?></td>
            <td data-label="Actions">
              <a class="btn btn-sm btn-light" href="support.php?id=<?= (int) $r['id'] ?>">View</a>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php if ($pages > 1):
    $baseQs = array_filter(['q' => $q, 'category_id' => $fCat ?: null, 'status' => $fStatus, 'email_status' => $fEmail]);
?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="support.php?<?= e(http_build_query($baseQs + ['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> requests</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="support.php?<?= e(http_build_query($baseQs + ['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
