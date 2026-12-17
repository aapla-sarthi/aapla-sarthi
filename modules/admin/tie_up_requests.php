<?php
/**
 * Admin Tie-up Request Management
 *
 * Allows authenticated Admins to view, search, filter, approve, and reject
 * visitor/member "Request New Tie-up" submissions stored in tie_up_requests.
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_once PROJECT_ROOT . '/includes/tie_up_lib.php';

$me = require_admin();

$pageTitle = 'Tie-up Requests';
$active = 'tie_up_requests';

if (!tie_up_table_exists($pdo)) {
    require __DIR__ . '/includes/layout_top.php';
    echo '<div class="alert alert-info">The <code>tie_up_requests</code> database table has not been imported yet. '
       . 'Import <code>database/tie_up_requests_migration.sql</code> or the latest <code>database/schema.sql</code> to enable Tie-up Request Management.</div>';
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ POST: approve / reject
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $id     = (int) post('id');
    $action = post('action');
    $reason = post('rejection_reason');
    $back   = post('return', 'tie_up_requests.php');

    if (!preg_match('#^tie_up_requests\.php(\?[\w=&%.+-]*)?$#', $back)) {
        $back = 'tie_up_requests.php';
    }

    try {
        $result = tie_up_apply_review_action($pdo, (int) $me['id'], $id, $action, $reason);
        flash(
            'success',
            sprintf('Tie-up request %s has been %s.', $result['request_reference'], $result['status'])
        );
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }

    redirect($back);
}

// ------------------------------------------------------------ GET: individual detail view
if (get('id') !== '') {
    $reqId = (int) get('id');
    $req = tie_up_find_request($pdo, $reqId);
    if (!$req) {
        flash('error', 'Tie-up request not found.');
        redirect('tie_up_requests.php');
    }

    $returnUrl = 'tie_up_requests.php?id=' . (int) $req['id'];
    $pageTitle = 'Tie-up Request ' . $req['request_reference'];
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="tie_up_requests.php">← Back to Tie-up Requests</a></p>

    <section class="card">
      <div style="display:flex;flex-wrap:wrap;gap:1rem;align-items:center;justify-content:space-between;margin-bottom:.75rem">
        <div>
          <h2 style="margin:0"><?= e($req['request_reference']) ?></h2>
          <span class="sub">Submitted on <?= e(date('d M Y, H:i', strtotime((string) $req['submitted_at']))) ?></span>
        </div>
        <?= status_badge((string) $req['status']) ?>
      </div>

      <dl class="kv">
        <dt>Request Reference</dt>
        <dd><b><?= e($req['request_reference']) ?></b></dd>

        <dt>Requester Name</dt>
        <dd><?= e($req['requester_name']) ?></dd>

        <dt>Mobile Number</dt>
        <dd><a href="tel:<?= e($req['mobile']) ?>"><?= e($req['mobile']) ?></a></dd>

        <dt>Area / PIN code</dt>
        <dd><?= e($req['area_pincode']) ?></dd>

        <dt>Business Category Needed</dt>
        <dd><?= e($req['business_category']) ?></dd>

        <dt>Business Name</dt>
        <dd><?= $req['business_name'] !== null && $req['business_name'] !== '' ? e($req['business_name']) : '—' ?></dd>

        <dt>Suggestions</dt>
        <dd><?= $req['suggestions'] !== null && $req['suggestions'] !== '' ? nl2br(e($req['suggestions'])) : '—' ?></dd>

        <dt>Current Status</dt>
        <dd><?= status_badge((string) $req['status']) ?></dd>

        <?php if ($req['reviewed_at'] !== null): ?>
          <dt>Reviewed On</dt>
          <dd><?= e(date('d M Y, H:i', strtotime((string) $req['reviewed_at']))) ?></dd>
        <?php endif; ?>

        <?php if ($req['reviewed_by'] !== null): ?>
          <dt>Reviewed By</dt>
          <dd><?= e($req['reviewed_by_name'] ?: ('Admin #' . (int) $req['reviewed_by'])) ?></dd>
        <?php endif; ?>

        <?php if ($req['status'] === 'rejected' && $req['rejection_reason'] !== null && $req['rejection_reason'] !== ''): ?>
          <dt>Rejection Reason</dt>
          <dd><?= nl2br(e($req['rejection_reason'])) ?></dd>
        <?php endif; ?>
      </dl>
    </section>

    <section class="card" id="review-actions">
      <h2>Admin Review</h2>
      <?php if ($req['status'] === 'pending'): ?>
        <div class="actions" style="margin-bottom:1rem">
          <form method="post" action="tie_up_requests.php" class="inline"
                data-confirm="Approve tie-up request <?= e($req['request_reference']) ?>?">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $req['id'] ?>">
            <input type="hidden" name="action" value="approve">
            <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
            <button class="btn btn-ok" type="submit">Approve Request</button>
          </form>
        </div>

        <form method="post" action="tie_up_requests.php"
              data-confirm="Reject tie-up request <?= e($req['request_reference']) ?>?"
              style="border-top:1px solid var(--line);padding-top:.9rem">
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int) $req['id'] ?>">
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="return" value="<?= e($returnUrl) ?>">

          <label for="rejection_reason">Rejection Reason <span class="req">*</span></label>
          <textarea id="rejection_reason" name="rejection_reason" maxlength="500" required
                    placeholder="Enter the reason for rejecting this tie-up request"></textarea>
          <p class="hint">A rejection reason is required and will be saved in the request record and audit log.</p>

          <div class="actions" style="margin-top:.75rem">
            <button class="btn btn-bad" type="submit">Reject Request</button>
          </div>
        </form>
      <?php else: ?>
        <p class="hint" style="margin:0">
          This request is already <b><?= e(ucfirst((string) $req['status'])) ?></b> and cannot be reviewed again.
        </p>
      <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ GET: listing, filter & search
$status = strtolower(get('status'));
if (!in_array($status, tie_up_allowed_statuses(), true)) {
    $status = '';
}
$q = get('q');

[$whereSql, $params] = tie_up_build_admin_filter($status, $q);

$cnt = $pdo->prepare("SELECT COUNT(*) FROM tie_up_requests tr {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$stmt = $pdo->prepare(
    "SELECT tr.*, COALESCE(u.email, u.mobile) AS reviewed_by_name
     FROM tie_up_requests tr
     LEFT JOIN users u ON u.id = tr.reviewed_by
     {$whereSql}
     ORDER BY (tr.status = 'pending') DESC, tr.submitted_at DESC, tr.id DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$countRows = $pdo->query('SELECT status, COUNT(*) AS total FROM tie_up_requests GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$counts = [
    'all'      => array_sum(array_map('intval', $countRows ?: [])),
    'pending'  => (int) ($countRows['pending'] ?? 0),
    'approved' => (int) ($countRows['approved'] ?? 0),
    'rejected' => (int) ($countRows['rejected'] ?? 0),
];
$returnUrl = 'tie_up_requests.php' . qs();

require __DIR__ . '/includes/layout_top.php';
?>
<nav class="tabs" aria-label="Tie-up request status">
  <a href="tie_up_requests.php" class="<?= $status === '' ? 'active' : '' ?>">All Requests
    <span class="count"><?= $counts['all'] ?></span></a>
  <?php foreach (tie_up_allowed_statuses() as $s): ?>
    <a href="tie_up_requests.php?status=<?= e($s) ?>" class="<?= $status === $s ? 'active' : '' ?>"><?= e(ucfirst($s)) ?>
      <span class="count"><?= $counts[$s] ?></span></a>
  <?php endforeach; ?>
</nav>

<form class="filters" method="get" action="tie_up_requests.php">
  <div>
    <label for="status">Status</label>
    <select id="status" name="status">
      <option value="" <?= $status === '' ? 'selected' : '' ?>>All Requests</option>
      <?php foreach (tie_up_allowed_statuses() as $s): ?>
        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="flex:1;min-width:220px">
    <label for="q">Search</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Reference, business name, requester, mobile or area/PIN">
  </div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($status !== '' || $q !== ''): ?>
    <a class="btn btn-light" href="tie_up_requests.php">Clear</a>
  <?php endif; ?>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No tie-up requests found.</p>
  <?php else: ?>
    <table class="stack">
      <thead>
        <tr>
          <th>Reference</th>
          <th>Business &amp; Category</th>
          <th>Requester &amp; Mobile</th>
          <th>Area / PIN code</th>
          <th>Submitted</th>
          <th>Status</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td data-label="Reference">
              <a href="tie_up_requests.php?id=<?= (int) $r['id'] ?>"><b><?= e($r['request_reference']) ?></b></a>
            </td>
            <td class="col-name" data-label="Business">
              <?= $r['business_name'] !== null && $r['business_name'] !== '' ? e($r['business_name']) : '—' ?>
              <span class="sub"><?= e($r['business_category']) ?></span>
            </td>
            <td data-label="Contact">
              <?= e($r['requester_name']) ?>
              <span class="sub"><a href="tel:<?= e($r['mobile']) ?>"><?= e($r['mobile']) ?></a></span>
            </td>
            <td data-label="Area / PIN"><?= e($r['area_pincode']) ?></td>
            <td data-label="Submitted" style="white-space:nowrap"><?= e(date('d M Y, H:i', strtotime((string) $r['submitted_at']))) ?></td>
            <td data-label="Status">
              <?= status_badge((string) $r['status']) ?>
              <?php if ($r['status'] === 'rejected' && !empty($r['rejection_reason'])): ?>
                <span class="sub"><?= e(mb_strimwidth((string) $r['rejection_reason'], 0, 60, '…')) ?></span>
              <?php endif; ?>
            </td>
            <td data-label="">
              <div class="actions">
                <a class="btn btn-sm btn-light" href="tie_up_requests.php?id=<?= (int) $r['id'] ?>">View</a>
                <?php if ($r['status'] === 'pending'): ?>
                  <form method="post" action="tie_up_requests.php" class="inline"
                        data-confirm="Approve tie-up request <?= e($r['request_reference']) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
                    <button class="btn btn-sm btn-ok" type="submit">Approve</button>
                  </form>
                  <a class="btn btn-sm btn-bad" href="tie_up_requests.php?id=<?= (int) $r['id'] ?>#review-actions">Reject</a>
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
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> requests</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout_bottom.php';
