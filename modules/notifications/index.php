<?php
/**
 * Aapla Sarthi - User Notifications Inbox & History (Team G)
 *
 * Protected by config/auth.php (require_login).
 * Every query and update is strictly scoped to current_user_id() so one user
 * can never view or mark another user's notifications.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/notifications_lib.php';

$loginFallback = app_url('modules/home/index.php');
require_login($loginFallback);

$userId = (int) current_user_id();
if ($userId <= 0) {
    deny_unauthorized_access(401, 'Authentication required.');
}

$pdo = get_db_connection();

$setFlash = static function (string $type, string $msg): void {
    $_SESSION['notifications_flash'][] = ['type' => $type, 'msg' => $msg];
};
$takeFlashes = static function (): array {
    $list = $_SESSION['notifications_flash'] ?? [];
    unset($_SESSION['notifications_flash']);
    return is_array($list) ? $list : [];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = trim((string) ($_POST['action'] ?? ''));
    $returnFilter = in_array((string) ($_POST['filter'] ?? ''), ['all', 'unread', 'read'], true)
        ? (string) $_POST['filter']
        : 'all';

    if ($action === 'mark_read') {
        $nid = (int) ($_POST['id'] ?? 0);
        if (notifications_mark_read($pdo, $nid, $userId)) {
            $setFlash('success', 'Notification marked as read.');
        } else {
            $setFlash('error', 'Notification not found or already read.');
        }
        $target = isset($_POST['detail']) ? 'index.php?id=' . $nid : 'index.php?filter=' . urlencode($returnFilter);
        header('Location: ' . $target, true, 303);
        exit;
    }

    if ($action === 'mark_all_read') {
        $updated = notifications_mark_all_read($pdo, $userId);
        $setFlash('success', $updated > 0
            ? sprintf('%d notification%s marked as read.', $updated, $updated === 1 ? '' : 's')
            : 'All notifications are already read.');
        header('Location: index.php?filter=' . urlencode($returnFilter), true, 303);
        exit;
    }

    header('Location: index.php', true, 303);
    exit;
}

$viewId = (int) ($_GET['id'] ?? 0);
$selectedNotification = null;
$accessError = '';

if ($viewId > 0) {
    $selectedNotification = notifications_find_for_user($pdo, $viewId, $userId);
    if ($selectedNotification === null) {
        http_response_code(404);
        $accessError = 'Notification not found.';
    } elseif (!(int) $selectedNotification['is_read']) {
        notifications_mark_read($pdo, $viewId, $userId);
        $selectedNotification['is_read'] = 1;
        $selectedNotification['read_at'] = date('Y-m-d H:i:s');
    }
}

$rawFilter = (string) ($_GET['filter'] ?? 'all');
$filter = in_array($rawFilter, ['all', 'unread', 'read'], true)
    ? $rawFilter
    : 'all';

$allowedTypes = notifications_allowed_types();
$typeFilter = trim((string) ($_GET['type'] ?? ''));
if ($typeFilter !== '' && !isset($allowedTypes[$typeFilter])) {
    $typeFilter = '';
}

$perPage = 15;
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = notifications_count_for_user($pdo, $userId, $filter, $typeFilter);
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$rows = notifications_list_for_user($pdo, $userId, $filter, $typeFilter, $perPage, $offset);
$unreadCount = notifications_unread_count($pdo, $userId);
$totalAll = notifications_count_for_user($pdo, $userId, 'all');
$flashes = $takeFlashes();

$basePath = '../../';
$pageTitle = 'Notifications';
$activeNav = '';
require_once __DIR__ . '/../../includes/header.php';
?>
<style>
.notif-page { padding: 28px 0 48px; background: #f5f7fb; min-height: 68vh; }
.notif-shell { max-width: 920px; margin: 0 auto; }
.notif-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 18px; }
.notif-head h1 { margin: 0; color: #173A8A; font-size: 1.6rem; }
.notif-sub { margin: 4px 0 0; color: #5d6779; font-size: 0.92rem; }
.notif-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; align-items: center; }
.notif-tab { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 999px; border: 1px solid #c5ccd8; background: #fff; color: #1b2333; text-decoration: none; font-weight: 600; font-size: 0.88rem; }
.notif-tab.is-active { background: #173A8A; border-color: #173A8A; color: #fff; }
.notif-pill { background: #FFDF00; color: #1b2333; border-radius: 999px; padding: 1px 7px; font-size: 0.76rem; font-weight: 700; }
.notif-card { background: #fff; border: 1px solid #dde2ec; border-radius: 12px; padding: 18px; margin-bottom: 14px; box-shadow: 0 2px 8px rgba(15, 40, 98, 0.04); }
.notif-card.is-unread { border-left: 5px solid #FFDF00; background: #fffef6; }
.notif-item-top { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 10px; }
.notif-title { margin: 0; font-size: 1.05rem; color: #173A8A; }
.notif-title a { color: inherit; text-decoration: none; }
.notif-title a:hover { text-decoration: underline; }
.notif-meta { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 0.82rem; color: #5d6779; margin-top: 4px; }
.notif-badge { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 0.75rem; font-weight: 700; }
.notif-badge-unread { background: #fff6cc; color: #8c5000; }
.notif-badge-read { background: #e8edf8; color: #173A8A; }
.notif-badge-type { background: #eef2f7; color: #364152; }
.notif-msg { margin: 10px 0 0; color: #1b2333; line-height: 1.55; }
.notif-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 12px; }
.notif-alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 14px; border: 1px solid; font-weight: 600; }
.notif-alert-success { background: #e2f4e8; border-color: #b6e0c4; color: #0e5a2a; }
.notif-alert-error { background: #fbe3e1; border-color: #efb9b4; color: #7d1a14; }
.notif-pager { display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-top: 16px; font-size: 0.9rem; }
</style>

<section class="notif-page">
  <div class="container notif-shell">
    <div class="notif-head">
      <div>
        <h1>Notifications</h1>
        <p class="notif-sub">
          <?= (int) $unreadCount ?> unread of <?= (int) $totalAll ?> total notifications for your account.
        </p>
      </div>
      <?php if ($unreadCount > 0): ?>
        <form method="post" action="index.php">
          <?= csrf_input() ?>
          <input type="hidden" name="action" value="mark_all_read">
          <input type="hidden" name="filter" value="<?= e($filter) ?>">
          <button type="submit" class="btn btn-primary">Mark All as Read</button>
        </form>
      <?php endif; ?>
    </div>

    <?php foreach ($flashes as $f): ?>
      <div class="notif-alert notif-alert-<?= e($f['type'] === 'error' ? 'error' : 'success') ?>" role="status">
        <?= e($f['msg']) ?>
      </div>
    <?php endforeach; ?>

    <?php if ($accessError !== ''): ?>
      <div class="notif-alert notif-alert-error" role="alert"><?= e($accessError) ?></div>
    <?php endif; ?>

    <?php if ($selectedNotification !== null): ?>
      <article class="notif-card">
        <p style="margin:0 0 10px;"><a href="index.php?filter=<?= e($filter) ?>">&larr; Back to all notifications</a></p>
        <div class="notif-item-top">
          <h2 class="notif-title"><?= e($selectedNotification['title']) ?></h2>
          <span class="notif-badge notif-badge-read">Read</span>
        </div>
        <div class="notif-meta">
          <span class="notif-badge notif-badge-type"><?= e($allowedTypes[$selectedNotification['notification_type']] ?? ucfirst((string) $selectedNotification['notification_type'])) ?></span>
          <span>Received: <?= e(date('d M Y, h:i A', strtotime((string) $selectedNotification['created_at']))) ?></span>
          <?php if (!empty($selectedNotification['related_reference'])): ?>
            <span>Ref: <code><?= e($selectedNotification['related_reference']) ?></code></span>
          <?php endif; ?>
        </div>
        <div class="notif-msg"><?= nl2br(e($selectedNotification['message'])) ?></div>
      </article>
    <?php endif; ?>

    <div class="notif-tabs" role="navigation" aria-label="Notification filters">
      <a href="index.php?filter=all<?= $typeFilter !== '' ? '&type=' . e($typeFilter) : '' ?>"
         class="notif-tab<?= $filter === 'all' ? ' is-active' : '' ?>">
        All <span class="notif-pill"><?= (int) $totalAll ?></span>
      </a>
      <a href="index.php?filter=unread<?= $typeFilter !== '' ? '&type=' . e($typeFilter) : '' ?>"
         class="notif-tab<?= $filter === 'unread' ? ' is-active' : '' ?>">
        Unread <span class="notif-pill"><?= (int) $unreadCount ?></span>
      </a>
      <a href="index.php?filter=read<?= $typeFilter !== '' ? '&type=' . e($typeFilter) : '' ?>"
         class="notif-tab<?= $filter === 'read' ? ' is-active' : '' ?>">
        Read
      </a>

      <form method="get" action="index.php" style="margin-left:auto;display:flex;gap:8px;align-items:center;">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <label for="notifType" class="sr-only">Type</label>
        <select id="notifType" name="type" onchange="this.form.submit()" style="padding:6px 10px;border-radius:8px;border:1px solid #c5ccd8;background:#fff;">
          <option value="">All types</option>
          <?php foreach ($allowedTypes as $tKey => $tLabel): ?>
            <option value="<?= e($tKey) ?>" <?= $typeFilter === $tKey ? 'selected' : '' ?>><?= e($tLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>

    <?php if (!$rows): ?>
      <div class="notif-card" style="text-align:center;color:#5d6779;padding:28px;">
        No notifications found for the selected filter.
      </div>
    <?php else: ?>
      <?php foreach ($rows as $n): ?>
        <?php $isUnread = !(int) $n['is_read']; ?>
        <article class="notif-card<?= $isUnread ? ' is-unread' : '' ?>">
          <div class="notif-item-top">
            <h2 class="notif-title">
              <a href="index.php?id=<?= (int) $n['id'] ?>&filter=<?= e($filter) ?>"><?= e($n['title']) ?></a>
            </h2>
            <span class="notif-badge <?= $isUnread ? 'notif-badge-unread' : 'notif-badge-read' ?>">
              <?= $isUnread ? 'Unread' : 'Read' ?>
            </span>
          </div>
          <div class="notif-meta">
            <span class="notif-badge notif-badge-type"><?= e($allowedTypes[$n['notification_type']] ?? ucfirst((string) $n['notification_type'])) ?></span>
            <span><?= e(date('d M Y, h:i A', strtotime((string) $n['created_at']))) ?></span>
            <?php if (!empty($n['related_reference'])): ?>
              <span>Ref: <code><?= e($n['related_reference']) ?></code></span>
            <?php endif; ?>
          </div>
          <p class="notif-msg"><?= e(mb_strimwidth((string) $n['message'], 0, 260, '…')) ?></p>
          <div class="notif-actions">
            <a class="btn btn-outline" href="index.php?id=<?= (int) $n['id'] ?>&filter=<?= e($filter) ?>">View Details</a>
            <?php if ($isUnread): ?>
              <form method="post" action="index.php" style="margin:0;">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="mark_read">
                <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                <input type="hidden" name="filter" value="<?= e($filter) ?>">
                <button type="submit" class="btn btn-primary">Mark as Read</button>
              </form>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>

      <?php if ($pages > 1): ?>
        <div class="notif-pager">
          <?php if ($page > 1): ?>
            <a class="btn btn-outline" href="index.php?filter=<?= e($filter) ?><?= $typeFilter !== '' ? '&type=' . e($typeFilter) : '' ?>&page=<?= $page - 1 ?>">&larr; Prev</a>
          <?php endif; ?>
          <span>Page <?= $page ?> of <?= $pages ?></span>
          <?php if ($page < $pages): ?>
            <a class="btn btn-outline" href="index.php?filter=<?= e($filter) ?><?= $typeFilter !== '' ? '&type=' . e($typeFilter) : '' ?>&page=<?= $page + 1 ?>">Next &rarr;</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
