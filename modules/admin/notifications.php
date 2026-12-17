<?php
require __DIR__ . '/includes/bootstrap.php';
require_once PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
$me = require_admin();

/*
 * Notification Management (central `notifications` table).
 * Allows admins to send notifications to individual users or broadcast by role,
 * optionally dispatch email via send_logged_email(), and monitor delivery/read status.
 */
$types = notifications_allowed_types();
$roles = auth_allowed_roles();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    try {
        if ($action === 'send') {
            $targetMode = post('target_mode', 'role');
            $targetRole = strtolower(post('target_role', 'all'));
            $recipientLookup = post('recipient_lookup');
            $type = post('notification_type', 'general');
            $title = post('title');
            $message = post('message');
            $reference = post('related_reference');
            $alsoEmail = isset($_POST['also_email']);

            if (!isset($types[$type])) {
                $type = 'general';
            }
            if ($title === '' || $message === '') {
                throw new RuntimeException('Title and message are required.');
            }

            if ($targetMode === 'user') {
                $s = $pdo->prepare(
                    'SELECT id, email, mobile FROM users
                     WHERE LOWER(email) = LOWER(?) OR mobile = ? OR CAST(id AS CHAR) = ?
                     LIMIT 1'
                );
                $s->execute([strtolower($recipientLookup), $recipientLookup, $recipientLookup]);
                $user = $s->fetch();
                if (!$user) {
                    throw new RuntimeException('No user found matching that email, mobile number, or user ID.');
                }
                $targetUid = (int) $user['id'];
                $nid = notifications_create($pdo, $targetUid, $title, $message, $type, $reference ?: null);

                $emailNote = '';
                if ($alsoEmail && !empty($user['email'])) {
                    $sent = send_logged_email($pdo, (string) $user['email'], (string) $user['email'], $title, $message, 'admin_notification', $targetUid);
                    $emailNote = $sent ? ' Email sent.' : ' Email could not be sent (see Email Logs).';
                }

                admin_audit($pdo, 'send_notification', 'notifications', $nid, 'To user #' . $targetUid . ': ' . mb_strimwidth($title, 0, 80, '…'));
                flash('success', 'Notification sent to user #' . $targetUid . '.' . $emailNote);
            } else {
                if ($targetRole !== 'all' && !isset($roles[$targetRole])) {
                    throw new RuntimeException('Choose a valid target role.');
                }
                $count = notifications_broadcast_role($pdo, $targetRole, $title, $message, $type, $reference ?: null);

                $emailSent = 0;
                if ($alsoEmail && $count > 0) {
                    $sql = $targetRole === 'all'
                        ? "SELECT id, email FROM users WHERE status = 'active' AND email IS NOT NULL AND email <> ''"
                        : "SELECT DISTINCT u.id, u.email FROM users u
                           JOIN user_roles ur ON ur.user_id = u.id
                           JOIN roles r ON r.id = ur.role_id
                           WHERE u.status = 'active' AND r.name = ? AND r.is_active = 1 AND u.email IS NOT NULL AND u.email <> ''";
                    $us = $pdo->prepare($sql);
                    $us->execute($targetRole === 'all' ? [] : [$targetRole]);
                    foreach ($us->fetchAll() as $uRow) {
                        if (send_logged_email($pdo, (string) $uRow['email'], (string) $uRow['email'], $title, $message, 'admin_notification', (int) $uRow['id'])) {
                            $emailSent++;
                        }
                    }
                }

                admin_audit($pdo, 'broadcast_notification', 'notifications', null,
                    "Role: {$targetRole} ({$count} users) — " . mb_strimwidth($title, 0, 80, '…'));
                flash('success', "Notification sent to {$count} user(s)." . ($alsoEmail ? " Emails sent: {$emailSent}." : ''));
            }
        } elseif ($action === 'delete') {
            $nid = (int) post('id');
            $s = $pdo->prepare('SELECT id, user_id, title FROM notifications WHERE id = ?');
            $s->execute([$nid]);
            $row = $s->fetch() ?: throw new RuntimeException('Notification not found.');
            $pdo->prepare('DELETE FROM notifications WHERE id = ?')->execute([$nid]);
            admin_audit($pdo, 'delete_notification', 'notifications', $nid, 'User #' . $row['user_id'] . ': ' . mb_strimwidth((string) $row['title'], 0, 80, '…'));
            flash('success', 'Notification deleted.');
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('notifications.php');
}

$readFilter = get('read');
$typeFilter = get('type');
$q = get('q');
$where = [];
$params = [];
if ($readFilter === 'unread') {
    $where[] = 'n.is_read = 0';
} elseif ($readFilter === 'read') {
    $where[] = 'n.is_read = 1';
}
if ($typeFilter !== '' && isset($types[$typeFilter])) {
    $where[] = 'n.notification_type = ?';
    $params[] = $typeFilter;
}
if ($q !== '') {
    $where[] = '(n.title LIKE ? OR n.message LIKE ? OR n.related_reference LIKE ? OR u.email LIKE ? OR u.mobile LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM notifications n LEFT JOIN users u ON u.id = n.user_id {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$stmt = $pdo->prepare(
    "SELECT n.*, COALESCE(u.email, u.mobile) AS recipient_label
     FROM notifications n
     LEFT JOIN users u ON u.id = n.user_id
     {$whereSql}
     ORDER BY n.id DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$stats = $pdo->query('SELECT COUNT(*) AS total, SUM(is_read = 0) AS unread, SUM(is_read = 1) AS read_cnt FROM notifications')->fetch();

$pageTitle = 'Notifications';
$active = 'notifications';
require __DIR__ . '/includes/layout_top.php';
?>
<div class="stats">
  <a class="stat" href="notifications.php"><b><?= (int) ($stats['total'] ?? 0) ?></b><span>Total sent</span></a>
  <a class="stat<?= !empty($stats['unread']) ? ' attn' : '' ?>" href="notifications.php?read=unread"><b><?= (int) ($stats['unread'] ?? 0) ?></b><span>Unread</span></a>
  <a class="stat" href="notifications.php?read=read"><b><?= (int) ($stats['read_cnt'] ?? 0) ?></b><span>Read</span></a>
</div>

<section class="card">
  <h2>Send Notification</h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="send">
    <div class="form-grid">
      <div>
        <label for="target_mode">Send to</label>
        <select id="target_mode" name="target_mode">
          <option value="role">All active users in a role</option>
          <option value="user">Single user (by email, mobile or ID)</option>
        </select>
      </div>
      <div>
        <label for="target_role">Target role (for role broadcast)</label>
        <select id="target_role" name="target_role">
          <option value="all">All active users</option>
          <?php foreach ($roles as $rKey => $rLabel): ?>
            <option value="<?= e($rKey) ?>"><?= e($rLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="recipient_lookup">Single user email / mobile / ID</label>
        <input id="recipient_lookup" name="recipient_lookup" type="text" placeholder="Only needed when Send to = Single user">
      </div>
      <div>
        <label for="notification_type">Category</label>
        <select id="notification_type" name="notification_type">
          <?php foreach ($types as $tKey => $tLabel): ?>
            <option value="<?= e($tKey) ?>"><?= e($tLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="full">
        <label for="title">Title <span class="req">*</span></label>
        <input id="title" name="title" type="text" maxlength="200" required placeholder="Short notification heading">
      </div>
      <div class="full">
        <label for="message">Message <span class="req">*</span></label>
        <textarea id="message" name="message" rows="3" maxlength="5000" required placeholder="Notification details"></textarea>
      </div>
      <div>
        <label for="related_reference">Related reference (optional)</label>
        <input id="related_reference" name="related_reference" type="text" maxlength="255" placeholder="e.g. ASP0001 or Card #H-2026-...">
      </div>
      <div style="display:flex;align-items:flex-end">
        <label class="check"><input type="checkbox" name="also_email" value="1"> Also send by email (logged in Email Logs)</label>
      </div>
    </div>
    <div class="actions" style="margin-top:1rem">
      <button type="submit" class="btn btn-primary">Send notification</button>
    </div>
  </form>
</section>

<form class="filters" method="get">
  <div>
    <label for="read">Status</label>
    <select id="read" name="read">
      <option value="">All</option>
      <option value="unread" <?= $readFilter === 'unread' ? 'selected' : '' ?>>Unread</option>
      <option value="read" <?= $readFilter === 'read' ? 'selected' : '' ?>>Read</option>
    </select>
  </div>
  <div>
    <label for="type">Category</label>
    <select id="type" name="type">
      <option value="">All types</option>
      <?php foreach ($types as $tKey => $tLabel): ?>
        <option value="<?= e($tKey) ?>" <?= $typeFilter === $tKey ? 'selected' : '' ?>><?= e($tLabel) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="flex:1;min-width:200px">
    <label for="q">Search</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Title, message, reference or user">
  </div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($whereSql): ?><a class="btn btn-light" href="notifications.php">Clear</a><?php endif; ?>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No notifications found.</p>
  <?php else: ?>
    <table class="stack">
      <thead><tr><th>When</th><th>Recipient</th><th>Type</th><th>Notification</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td data-label="When" style="white-space:nowrap"><?= e(date('d M Y, H:i', strtotime((string) $r['created_at']))) ?></td>
          <td data-label="Recipient"><?= e($r['recipient_label'] ?: ('User #' . (int) $r['user_id'])) ?></td>
          <td data-label="Type"><?= e($types[$r['notification_type']] ?? ucfirst((string) $r['notification_type'])) ?></td>
          <td data-label="Notification" class="col-name">
            <b><?= e($r['title']) ?></b>
            <span class="sub"><?= e(mb_strimwidth((string) $r['message'], 0, 120, '…')) ?></span>
            <?php if (!empty($r['related_reference'])): ?><span class="sub">Ref: <?= e($r['related_reference']) ?></span><?php endif; ?>
          </td>
          <td data-label="Status">
            <span class="badge badge-<?= $r['is_read'] ? 'active' : 'pending' ?>"><?= $r['is_read'] ? 'Read' : 'Unread' ?></span>
          </td>
          <td data-label="">
            <form method="post" class="inline" data-confirm="Delete this notification?">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button type="submit" class="btn btn-sm btn-bad">Delete</button>
            </form>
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
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> notifications</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
