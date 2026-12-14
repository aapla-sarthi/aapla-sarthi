<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();
require __DIR__ . '/includes/partners_lib.php';

$count = fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();

$stats = [
    'pending_vendors'      => $count("SELECT COUNT(*) FROM vendors WHERE approval_status = 'pending'"),
    'pending_distributors' => $count("SELECT COUNT(*) FROM distributors WHERE approval_status = 'pending'"),
    'pending_asp'          => $count("SELECT COUNT(*) FROM service_providers WHERE approval_status = 'pending'"),
    'pending_members'      => $count("SELECT COUNT(*) FROM members WHERE status = 'pending'"),
    'live_partners'        => $count('SELECT COUNT(*) FROM public_partners'),
    'active_members'       => $count("SELECT COUNT(*) FROM members WHERE status = 'active'"),
    'approved_vendors'     => $count("SELECT COUNT(*) FROM vendors WHERE approval_status = 'approved' AND activation_status <> 'blocked'"),
    'approved_distributors'=> $count("SELECT COUNT(*) FROM distributors WHERE approval_status = 'approved' AND activation_status <> 'blocked'"),
];

$expiring = $pdo->query(
    "SELECT id, asp_code, business_name, tieup_end, DATEDIFF(tieup_end, CURDATE()) AS days_left
     FROM service_providers sp
     WHERE " . PARTNER_STATE_SQL['approved'] . " AND is_published = 1
       AND tieup_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
     ORDER BY tieup_end LIMIT 10"
)->fetchAll();

$autoHidden = $pdo->query(
    "SELECT id, asp_code, business_name, tieup_end
     FROM service_providers sp
     WHERE " . PARTNER_STATE_SQL['approved'] . " AND is_published = 1 AND tieup_end < CURDATE()
     ORDER BY tieup_end DESC LIMIT 10"
)->fetchAll();

$latest = $pdo->query(
    'SELECT id, asp_code, business_name, category_name, city, pincode, approved_at
     FROM public_partners ORDER BY approved_at DESC LIMIT 5'
)->fetchAll();

$activity = $pdo->query(
    'SELECT l.action, l.module, l.record_id, l.created_at, COALESCE(u.email, u.mobile) AS admin_name
     FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id
     ORDER BY l.id DESC LIMIT 8'
)->fetchAll();

$pageTitle = 'Dashboard';
$active = 'dashboard';
require __DIR__ . '/includes/layout_top.php';
?>
<h2>Waiting for your approval</h2>
<div class="stats">
  <a class="stat<?= $stats['pending_vendors'] ? ' attn' : '' ?>" href="registrations.php?type=vendors&status=pending"><b><?= $stats['pending_vendors'] ?></b><span>Vendor applications</span></a>
  <a class="stat<?= $stats['pending_distributors'] ? ' attn' : '' ?>" href="registrations.php?type=distributors&status=pending"><b><?= $stats['pending_distributors'] ?></b><span>Distributor applications</span></a>
  <a class="stat<?= $stats['pending_asp'] ? ' attn' : '' ?>" href="partners.php?status=pending"><b><?= $stats['pending_asp'] ?></b><span>Tie-up / ASP applications</span></a>
  <a class="stat<?= $stats['pending_members'] ? ' attn' : '' ?>" href="registrations.php?type=members&status=pending"><b><?= $stats['pending_members'] ?></b><span>Members pending</span></a>
</div>

<h2>Live on the website</h2>
<div class="stats">
  <a class="stat" href="partners.php?status=live"><b><?= $stats['live_partners'] ?></b><span>Tie-up partners shown publicly</span></a>
  <a class="stat" href="registrations.php?type=members&status=active"><b><?= $stats['active_members'] ?></b><span>Active members</span></a>
  <a class="stat" href="registrations.php?type=vendors&status=approved"><b><?= $stats['approved_vendors'] ?></b><span>Approved vendors</span></a>
  <a class="stat" href="registrations.php?type=distributors&status=approved"><b><?= $stats['approved_distributors'] ?></b><span>Approved distributors</span></a>
</div>

<div class="grid-2">
  <section class="card">
    <h2>Tie-ups expiring in the next 30 days</h2>
    <?php if (!$expiring): ?>
      <p class="empty">No tie-ups are expiring soon.</p>
    <?php else: ?>
      <ul class="list-plain">
        <?php foreach ($expiring as $p): ?>
          <li>
            <a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><?= e($p['business_name']) ?></a>
            <span><?= e(date('d M Y', strtotime($p['tieup_end']))) ?> · <?= (int) $p['days_left'] ?> days left</span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Automatically hidden (tie-up expired)</h2>
    <?php if (!$autoHidden): ?>
      <p class="empty">No expired tie-ups.</p>
    <?php else: ?>
      <p class="hint">These are no longer shown on the website. Extend the end date to show them again.</p>
      <ul class="list-plain">
        <?php foreach ($autoHidden as $p): ?>
          <li>
            <a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><?= e($p['business_name']) ?></a>
            <span>Ended <?= e(date('d M Y', strtotime($p['tieup_end']))) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Latest tie-ups on the website</h2>
    <?php if (!$latest): ?>
      <p class="empty">No partners are live yet. <a href="partner_edit.php">Add the first tie-up</a>.</p>
    <?php else: ?>
      <ul class="list-plain">
        <?php foreach ($latest as $p): ?>
          <li>
            <span><a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><?= e($p['business_name']) ?></a>
              <span class="sub"><?= e($p['category_name'] ?? '—') ?> · <?= e(trim(($p['city'] ?? '') . ' ' . $p['pincode'])) ?></span></span>
            <span><?= $p['approved_at'] ? e(date('d M Y', strtotime($p['approved_at']))) : '' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Recent admin activity</h2>
    <?php if (!$activity): ?>
      <p class="empty">No activity yet.</p>
    <?php else: ?>
      <ul class="list-plain">
        <?php foreach ($activity as $a): ?>
          <li>
            <span><?= e(str_replace('_', ' ', $a['action'])) ?>
              <span class="sub"><?= e($a['admin_name'] ?? 'System') ?> · <?= e($a['module']) ?><?= $a['record_id'] !== null ? ' #' . e($a['record_id']) : '' ?></span></span>
            <span><?= e(date('d M, H:i', strtotime($a['created_at']))) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <p><a href="activity.php">See full activity log →</a></p>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/includes/layout_bottom.php';
