<?php
/**
 * Admin-only Distributor Application Review, Approval, ID Generation & Status Control (§9.A, §13.A, §18).
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$admin = dist_require_admin();
$map   = $distSchema->distributorMap();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $action = dist_post('action');
    $distId = (int) dist_post('id', '0');
    $note   = dist_post('note');

    try {
        if ($distId <= 0) {
            throw new RuntimeException('Invalid distributor ID.');
        }

        if ($action === 'approve') {
            $res = dist_admin_approve($pdo, $distId, (int) $admin['id'], $note, $distSchema);
            $msg = "Distributor #{$distId} approved with ID {$res['code']}.";
            if (!empty($res['activation_token']) && dist_is_dev()) {
                $msg .= ' Dev activation link: ../activate.php?token=' . $res['activation_token'];
            }
            dist_flash('success', $msg);
        } elseif (in_array($action, ['reject', 'suspend', 'activate'], true)) {
            $newStatus = dist_admin_transition($pdo, $distId, $action, (int) $admin['id'], $note, $distSchema);
            dist_flash('success', "Distributor #{$distId} status updated to {$newStatus}.");
        } else {
            dist_flash('error', 'Unsupported action.');
        }
    } catch (Throwable $e) {
        dist_flash('error', $e->getMessage());
    }
    dist_redirect('approvals.php' . (dist_get('status') !== '' ? '?status=' . urlencode(dist_get('status')) : ''));
}

$filterStatus = strtolower(dist_get('status', ''));
$search       = dist_get('q', '');

$rows = [];
if ($map['exists']) {
    $where  = [];
    $params = [];
    if ($filterStatus !== '' && in_array($filterStatus, ['pending', 'approved', 'rejected', 'suspended'], true)) {
        if ($map['has_status']) {
            $where[]  = 'status = ?';
            $params[] = $filterStatus;
        } elseif ($filterStatus === 'suspended' && $map['has_activation_status']) {
            $where[]  = 'activation_status = ?';
            $params[] = 'blocked';
        } else {
            $where[]  = 'approval_status = ?';
            $params[] = $filterStatus;
        }
    }
    if ($search !== '') {
        $like     = '%' . $search . '%';
        $where[]  = "(distributor_code LIKE ? OR {$map['name_col']} LIKE ? OR {$map['phone_col']} LIKE ? OR email LIKE ? OR pincode LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderStatus = $map['has_status'] ? "FIELD(status, 'pending') DESC," : "FIELD(approval_status, 'pending') DESC,";
    $stmt = $pdo->prepare("SELECT * FROM distributors {$whereSql} ORDER BY {$orderStatus} id DESC LIMIT 100");
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = dist_normalize_row($r, $map);
    }
}

dist_render_admin_top('Distributor Approvals', 'approvals', $admin);
?>
<section class="card">
  <h1>Distributor Applications &amp; Approvals (§9.A, §13.A)</h1>
  <form method="get" action="approvals.php" class="filter-bar">
    <div>
      <label for="status">Status</label>
      <select id="status" name="status">
        <option value="">All</option>
        <?php foreach (['pending', 'approved', 'rejected', 'suspended'] as $st): ?>
          <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="flex:1;min-width:220px">
      <label for="q">Search</label>
      <input id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="ID, name, mobile, email or pincode">
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-blue">Filter</button>
      <a href="approvals.php" class="btn btn-light">Reset</a>
    </div>
  </form>
</section>

<section class="card">
  <div class="table-wrap">
    <?php if (!$rows): ?>
      <p class="empty">No distributor applications match the current filter.</p>
    <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>Distributor ID</th>
            <th>Applicant</th>
            <th>Contact</th>
            <th>Address / Pincode</th>
            <th>KYC &amp; Payout</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r): ?>
            <?php
              $st = $r['status'];
              $kyc = dist_read_kyc_summary((int) $r['id']);
            ?>
            <tr>
              <td><?= !empty($r['distributor_code']) && !str_starts_with((string) $r['distributor_code'], 'PEND-') ? '<code>' . e($r['distributor_code']) . '</code>' : '#' . (int) $r['id'] ?></td>
              <td>
                <strong><?= e($r['full_name']) ?></strong>
                <span class="sub">Applied: <?= e(date('d M Y', strtotime((string) $r['created_at']))) ?></span>
                <?php if ($r['admin_note'] !== ''): ?><span class="sub">Note: <?= e($r['admin_note']) ?></span><?php endif; ?>
              </td>
              <td>
                <?= e($r['contact_number']) ?>
                <?php if (!empty($r['email'])): ?><span class="sub"><?= e($r['email']) ?></span><?php endif; ?>
              </td>
              <td>
                <?= e((string) ($r['address'] ?? '')) ?>
                <span class="sub">Pincode: <?= e((string) ($r['pincode'] ?? '')) ?></span>
              </td>
              <td>
                <?php if ($kyc): ?>
                  <span class="sub">Aadhaar: <code><?= e((string) ($kyc['aadhaar_masked'] ?? 'Submitted')) ?></code></span>
                  <?php if (!empty($kyc['upi_id'])): ?>
                    <span class="sub">UPI: <code><?= e((string) $kyc['upi_id']) ?></code></span>
                  <?php endif; ?>
                  <?php if (!empty($kyc['bank_account_masked'])): ?>
                    <span class="sub">Bank: <?= e((string) ($kyc['bank_account_masked'])) ?> (<?= e((string) ($kyc['bank_ifsc'] ?? '')) ?>)</span>
                  <?php endif; ?>
                  <?php if (!empty($kyc['aadhaar_doc_path'])): ?>
                    <a class="btn btn-light btn-sm" style="margin-top:.25rem" href="kyc_doc.php?id=<?= (int) $r['id'] ?>" target="_blank" rel="noopener noreferrer">View Aadhaar</a>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="hint" style="margin:0">No KYC uploaded</span>
                <?php endif; ?>
              </td>
              <td><span class="badge badge-<?= e($st) ?>"><?= e(ucfirst($st)) ?></span></td>
              <td>
                <div class="actions">
                  <?php if (in_array($st, ['pending', 'rejected'], true)): ?>
                    <form method="post" action="approvals.php" class="inline">
                      <?= dist_csrf_field() ?>
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <input type="hidden" name="action" value="approve">
                      <button type="submit" class="btn btn-ok btn-sm">Approve &amp; Issue ID</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($st === 'pending'): ?>
                    <form method="post" action="approvals.php" class="inline">
                      <?= dist_csrf_field() ?>
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <input type="hidden" name="action" value="reject">
                      <input type="hidden" name="note" value="Rejected after review">
                      <button type="submit" class="btn btn-bad btn-sm">Reject</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($st === 'approved'): ?>
                    <form method="post" action="approvals.php" class="inline">
                      <?= dist_csrf_field() ?>
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <input type="hidden" name="action" value="suspend">
                      <input type="hidden" name="note" value="Suspended by admin">
                      <button type="submit" class="btn btn-bad btn-sm">Suspend</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($st === 'suspended'): ?>
                    <form method="post" action="approvals.php" class="inline">
                      <?= dist_csrf_field() ?>
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <input type="hidden" name="action" value="activate">
                      <button type="submit" class="btn btn-blue btn-sm">Reactivate</button>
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
</section>
<?php
dist_render_admin_bottom();
