<?php
/**
 * Distributor notification inbox.
 *
 * Notifications are always scoped to the authenticated user's ID.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$distributor = dist_require_distributor($pdo, $distSchema);
$userId = (int) (($distributor['user_id'] ?? null) ?: dist_current_actor_user_id());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $notificationId = (int) ($_POST['notification_id'] ?? 0);

    if (isset($_POST['mark_all'])) {
        mark_all_notifications_read($pdo, $userId);
        dist_flash('success', 'All notifications marked as read.');
    } elseif ($notificationId > 0 && mark_notification_read($pdo, $userId, $notificationId)) {
        dist_flash('success', 'Notification marked as read.');
    } elseif ($notificationId > 0) {
        dist_flash('error', 'Notification not found or access denied.');
    }

    dist_redirect('notifications.php');
}

$unreadOnly = dist_get('view', '') === 'unread';
$notifications = get_user_notifications($pdo, $userId, 200, $unreadOnly);

dist_render_public_top('Notifications', 'notifications', $pdo, $distSchema, $distributor);
?>
<section class="auth-card" style="max-width:760px;width:100%">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap">
    <h1 style="margin:0">Notifications</h1>
    <?php if ($notifications): ?>
      <form method="post">
        <?= dist_csrf_field() ?>
        <input type="hidden" name="mark_all" value="1">
        <button type="submit" class="btn btn-light btn-sm">Mark all as read</button>
      </form>
    <?php endif; ?>
  </div>

  <div style="margin:1rem 0">
    <a class="btn <?= !$unreadOnly ? 'btn-blue' : 'btn-light' ?> btn-sm" href="notifications.php">All</a>
    <a class="btn <?= $unreadOnly ? 'btn-blue' : 'btn-light' ?> btn-sm" href="notifications.php?view=unread">Unread</a>
  </div>

  <?php if (!$notifications): ?>
    <p class="hint">No notifications found.</p>
  <?php else: ?>
    <div style="display:grid;gap:.75rem">
      <?php foreach ($notifications as $notification): ?>
        <article style="border:1px solid #dde2ec;border-radius:10px;padding:1rem;background:#fff">
          <div style="display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap">
            <strong><?= e($notification['title']) ?></strong>
            <small><?= e(date('d M Y, H:i', strtotime((string) $notification['created_at']))) ?></small>
          </div>
          <p style="margin:.65rem 0"><?= nl2br(e($notification['message'])) ?></p>
          <?php if (!(bool) $notification['is_read']): ?>
            <form method="post">
              <?= dist_csrf_field() ?>
              <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
              <button type="submit" class="btn btn-light btn-sm">Mark as read</button>
            </form>
          <?php else: ?>
            <small>Read<?= !empty($notification['read_at']) ? ' ' . e(date('d M Y, H:i', strtotime((string) $notification['read_at']))) : '' ?></small>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php
dist_render_public_bottom();
