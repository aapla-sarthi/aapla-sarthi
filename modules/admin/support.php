<?php
/**
 * Admin Support Queue & Expandable Category Management (Team G).
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/email/EmailService.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    try {
        if ($action === 'update_request') {
            $reqId = (int) post('request_id');
            $nextStatus = post('status');
            $notes = trim(post('internal_notes'));
            if (!in_array($nextStatus, ['new', 'in_progress', 'resolved', 'closed'], true)) {
                throw new RuntimeException('Invalid support status.');
            }
            $pdo->prepare(
                "UPDATE support_requests
                    SET status = ?,
                        internal_notes = ?,
                        assigned_admin_id = COALESCE(assigned_admin_id, ?),
                        processed_at = IF(? IN ('in_progress','resolved','closed') AND processed_at IS NULL, NOW(), processed_at),
                        resolved_at  = IF(? IN ('resolved','closed') AND resolved_at IS NULL, NOW(), resolved_at)
                  WHERE id = ?"
            )->execute([$nextStatus, $notes, (int) $me['id'], $nextStatus, $nextStatus, $reqId]);
            admin_audit($pdo, 'support_request_update', 'support_requests', $reqId, "Status={$nextStatus}");
            flash('success', "Support request #{$reqId} updated.");
        } elseif ($action === 'retry_email') {
            $reqId = (int) post('request_id');
            $r = $pdo->prepare(
                'SELECT sr.*, sc.name_en FROM support_requests sr
                   JOIN support_categories sc ON sc.id = sr.category_id
                  WHERE sr.id = ? LIMIT 1'
            );
            $r->execute([$reqId]);
            $row = $r->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $res = \AaplaSarthi\Email\EmailService::queueSupportNotification(
                    $pdo,
                    (string) $row['request_reference'],
                    (string) $row['submitted_card_number'],
                    (string) $row['name_en'],
                    (string) $row['submitted_at']
                );
                $pdo->prepare('UPDATE support_requests SET email_status = ? WHERE id = ?')
                    ->execute([$res['email_status'], $reqId]);
                flash('info', 'Email retry queued (status: ' . $res['email_status'] . ').');
            }
        } elseif ($action === 'save_category') {
            $code = strtolower(preg_replace('/[^a-z0-9_]+/', '_', trim(post('category_code'))));
            $en = trim(post('name_en'));
            $mr = trim(post('name_mr')) ?: $en;
            $hi = trim(post('name_hi')) ?: $en;
            $ord = (int) post('display_order', '10');
            if ($code === '' || $en === '') {
                throw new RuntimeException('Category code and English name are required.');
            }
            $pdo->prepare(
                'INSERT INTO support_categories (category_code, name_en, name_mr, name_hi, display_order, is_active)
                 VALUES (?, ?, ?, ?, ?, 1)'
            )->execute([$code, $en, $mr, $hi, $ord]);
            admin_audit($pdo, 'support_category_add', 'support_categories', (int) $pdo->lastInsertId(), $en);
            flash('success', "Support category '{$en}' added.");
        } elseif ($action === 'toggle_category') {
            $cid = (int) post('category_id');
            $pdo->prepare('UPDATE support_categories SET is_active = NOT is_active WHERE id = ?')->execute([$cid]);
            admin_audit($pdo, 'support_category_toggle', 'support_categories', $cid, 'Toggled active state');
            flash('success', 'Support category updated.');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('support.php');
}

$statusFilter = get('status');
$where = [];
$params = [];
if (in_array($statusFilter, ['new', 'in_progress', 'resolved', 'closed'], true)) {
    $where[] = 'sr.status = ?';
    $params[] = $statusFilter;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmt = $pdo->prepare(
    "SELECT sr.*, sc.name_en AS category_name, mc.card_type, mc.status AS card_status
       FROM support_requests sr
       JOIN support_categories sc ON sc.id = sr.category_id
       LEFT JOIN member_cards mc ON mc.id = sr.member_card_id
       {$whereSql}
      ORDER BY sr.submitted_at DESC, sr.id DESC
      LIMIT 100"
);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$categories = $pdo->query('SELECT * FROM support_categories ORDER BY display_order ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Support Requests';
$active = 'support';
require __DIR__ . '/includes/layout_top.php';
?>
<h1>Support Requests &amp; Categories</h1>

<div class="card">
  <h2>Support Categories (Admin-Expandable)</h2>
  <form method="post" class="filters" style="margin-bottom:1rem">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_category">
    <input name="category_code" placeholder="code (e.g., ambulance)" required>
    <input name="name_en" placeholder="English Name" required>
    <input name="name_mr" placeholder="Marathi Name">
    <input name="name_hi" placeholder="Hindi Name">
    <input name="display_order" type="number" value="10" style="width:90px">
    <button class="btn btn-primary" type="submit">Add Category</button>
  </form>
  <table>
    <thead><tr><th>Order</th><th>Code</th><th>English</th><th>Marathi</th><th>Hindi</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
      <?php foreach ($categories as $c): ?>
        <tr>
          <td><?= (int) $c['display_order'] ?></td>
          <td><code><?= e($c['category_code']) ?></code></td>
          <td><?= e($c['name_en']) ?></td>
          <td><?= e($c['name_mr']) ?></td>
          <td><?= e($c['name_hi']) ?></td>
          <td><?= $c['is_active'] ? 'Active' : 'Disabled' ?></td>
          <td>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_category">
              <input type="hidden" name="category_id" value="<?= (int) $c['id'] ?>">
              <button class="btn btn-light btn-sm" type="submit"><?= $c['is_active'] ? 'Disable' : 'Enable' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card" style="margin-top:1.25rem">
  <h2>Submitted Support Requests (<?= count($requests) ?>)</h2>
  <table>
    <thead><tr><th>Reference</th><th>Card Number</th><th>Category</th><th>Status</th><th>Email</th><th>Submitted</th><th>Manage</th></tr></thead>
    <tbody>
      <?php foreach ($requests as $r): ?>
        <tr>
          <td><code><?= e($r['request_reference']) ?></code></td>
          <td><code><?= e($r['submitted_card_number']) ?></code></td>
          <td><?= e($r['category_name']) ?></td>
          <td><?= e($r['status']) ?></td>
          <td><?= e($r['email_status']) ?></td>
          <td><?= e($r['submitted_at']) ?></td>
          <td>
            <form method="post" style="display:flex;gap:.35rem;flex-wrap:wrap">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="update_request">
              <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
              <select name="status">
                <?php foreach (['new', 'in_progress', 'resolved', 'closed'] as $st): ?>
                  <option value="<?= $st ?>" <?= $r['status'] === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
                <?php endforeach; ?>
              </select>
              <input name="internal_notes" value="<?= e((string) ($r['internal_notes'] ?? '')) ?>" placeholder="Notes">
              <button class="btn btn-primary btn-sm" type="submit">Save</button>
            </form>
            <?php if ($r['email_status'] !== 'sent'): ?>
              <form method="post" style="margin-top:.25rem">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="retry_email">
                <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                <button class="btn btn-light btn-sm" type="submit">Retry Email</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
