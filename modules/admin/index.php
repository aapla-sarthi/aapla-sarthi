<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();
require __DIR__ . '/includes/partners_lib.php';
require_once __DIR__ . '/includes/payments_lib.php';

/*
 * Dashboard: what needs the admin today, then the main numbers, quick actions and recent changes.
 */
$count = function (string $sql) use ($pdo): ?int {
    try {
        return (int) $pdo->query($sql)->fetchColumn();
    } catch (Throwable $e) {
        return null;   // table not imported yet
    }
};
$waiting = admin_attention_counts($pdo);

// What needs the admin: [count, title, explanation, link, button]
$todo = [
    [$waiting['vendor_approvals'] ?? 0, 'Vendor applications', 'Approve or reject new vendors.', '../vendors/admin_vendors.php?status=pending', 'Review'],
    [$waiting['distributor_approvals'] ?? 0, 'Distributor applications', 'Approve or reject new distributors.', '../distributors/admin/approvals.php', 'Review'],
    [$waiting['partners'] ?? 0, 'Partner applications', 'Hospitals and shops that want to give discounts.', 'partners.php?status=pending', 'Review'],
    [$waiting['tie_up_requests'] ?? 0, 'Partner requests', 'People asking for a partner in their area.', 'tie_up_requests.php?status=pending', 'Review'],
    [$waiting['discounts'] ?? 0, 'Discounts to verify', 'Both entries are in; check and verify them.', 'discounts.php?status=pending', 'Check'],
    [$waiting['payments'] ?? 0, 'Payments to check', 'Payments that do not match the gateway or the registration.', 'payments.php?tab=reconcile', 'Check'],
    [$waiting['commissions'] ?? 0, 'Commissions to approve', 'New vendor and distributor earnings.', 'commissions.php?status=pending', 'Approve'],
    [$waiting['support'] ?? 0, 'Open support requests', 'Members waiting for help.', 'support.php', 'Answer'],
];
$expiring = $pdo->query(
    "SELECT id, business_name, tieup_end, DATEDIFF(tieup_end, CURDATE()) AS days_left
     FROM service_providers sp
     WHERE " . PARTNER_STATE_SQL['approved'] . " AND is_published = 1
       AND tieup_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
     ORDER BY tieup_end LIMIT 10"
)->fetchAll();
$todo[] = [count($expiring), 'Partner tie-ups ending in 30 days', 'Renew them, or they disappear from the website.', '#expiring', 'See list'];
$todo = array_filter($todo, fn($t) => $t[0] > 0);

$autoHidden = $pdo->query(
    "SELECT id, business_name, tieup_end FROM service_providers sp
     WHERE " . PARTNER_STATE_SQL['approved'] . " AND is_published = 1 AND tieup_end < CURDATE()
     ORDER BY tieup_end DESC LIMIT 10"
)->fetchAll();

$monthStart = date('Y-m-01 00:00:00');
$glance = [
    ['Active members', $count("SELECT COUNT(*) FROM members WHERE status = 'active'"), 'registrations.php?type=members&status=active'],
    ['Partners on the website', $count('SELECT COUNT(*) FROM public_partners'), 'partners.php?status=live'],
    ['Approved vendors', $count("SELECT COUNT(*) FROM vendors WHERE approval_status = 'approved' AND activation_status <> 'blocked'"), 'registrations.php?type=vendors&status=approved'],
    ['Approved distributors', $count("SELECT COUNT(*) FROM distributors WHERE approval_status = 'approved' AND activation_status <> 'blocked'"), 'registrations.php?type=distributors&status=approved'],
    ['Cards ending in 30 days', $count("SELECT COUNT(*) FROM member_cards WHERE status = 'active' AND expiry_date BETWEEN CURDATE() AND (CURDATE() + INTERVAL 30 DAY)"), 'cards.php?view=expiring'],
];
$revenue = $pdo->prepare('SELECT COALESCE(SUM(p.amount - p.refunded_amount), 0) ' . PAYMENT_FROM . ' WHERE ' . PAYMENT_COUNTED_SQL
    . ' AND COALESCE(p.payment_date, p.created_at) >= ?');
$revenue->execute([$monthStart]);
$monthRevenue = (float) $revenue->fetchColumn();

$latest = $pdo->query(
    'SELECT id, business_name, category_name, city, pincode, approved_at
     FROM public_partners ORDER BY approved_at DESC LIMIT 5'
)->fetchAll();

// Recent changes, without logins.
$activity = $pdo->query(
    "SELECT l.action, l.module, l.created_at, COALESCE(u.email, u.mobile) AS admin_name
     FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id
     WHERE l.action NOT IN ('admin_login', 'admin_logout', 'login', 'logout', 'login_success', 'login_failed', 'admin_login_failed')
     ORDER BY l.id DESC LIMIT 8"
)->fetchAll();
$areaNames = [
    'service_providers' => 'Partners', 'website_settings' => 'Settings', 'member_cards' => 'Cards', 'payments' => 'Payments',
    'discount_purchases' => 'Discounts', 'discount_transactions' => 'Discounts', 'commission_ledger' => 'Commissions',
    'commission_rules' => 'Commission rates', 'commission_payouts' => 'Commissions', 'card_plans' => 'Card plans',
    'banners' => 'Banners', 'advertisements' => 'Advertisements', 'social_links' => 'Social media', 'translations' => 'Languages',
    'languages' => 'Languages', 'business_categories' => 'Categories', 'gallery_photos' => 'Gallery', 'announcements' => 'Announcements',
    'faqs' => 'FAQs', 'videos' => 'Videos', 'members' => 'Members', 'vendors' => 'Vendors', 'distributors' => 'Distributors',
    'database_backup_logs' => 'Backup', 'users' => 'Users',
];

$pageTitle = 'Dashboard';
$active = 'dashboard';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Needs your attention</h2>
  <?php if (!$todo): ?>
    <p class="all-clear">✓ All caught up. Nothing is waiting for you.</p>
  <?php else: ?>
    <ul class="todo">
      <?php foreach ($todo as [$n, $title, $why, $href, $btn]): ?>
        <li><a href="<?= e($href) ?>">
          <span class="n"><?= (int) $n ?></span>
          <span class="t"><b><?= e($title) ?></b><span><?= e($why) ?></span></span>
          <span class="go"><?= e($btn) ?> →</span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<h2>At a glance</h2>
<div class="stats">
  <?php foreach ($glance as [$label, $n, $href]): if ($n === null) continue; ?>
    <a class="stat" href="<?= e($href) ?>"><b><?= (int) $n ?></b><span><?= e($label) ?></span></a>
  <?php endforeach; ?>
  <a class="stat" href="payments.php?tab=revenue"><b><?= e(rupees($monthRevenue)) ?></b><span>Revenue this month (verified, after refunds)</span></a>
</div>

<h2>Quick actions</h2>
<div class="quick">
  <a class="btn btn-light" href="partner_edit.php">+ Add partner</a>
  <a class="btn btn-light" href="banners.php#form">+ Add banner</a>
  <a class="btn btn-light" href="announcements.php#form">+ Add announcement</a>
  <a class="btn btn-light" href="card_plans.php?new=1">+ Add card plan</a>
  <a class="btn btn-light" href="cards.php">Check a card number</a>
  <a class="btn btn-light" href="reports.php">Download a report</a>
  <a class="btn btn-light" href="backup.php">Back up the database</a>
</div>

<div class="grid-2">
  <?php if ($expiring): ?>
  <section class="card" id="expiring">
    <h2>Partner tie-ups ending soon</h2>
    <ul class="list-plain">
      <?php foreach ($expiring as $p): ?>
        <li><a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><?= e($p['business_name']) ?></a>
          <span><?= e(date('d M Y', strtotime($p['tieup_end']))) ?> · <?= (int) $p['days_left'] ?> days left</span></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <?php if ($autoHidden): ?>
  <section class="card">
    <h2>Hidden because the tie-up ended</h2>
    <p class="hint">No longer shown on the website. Extend the end date to show them again.</p>
    <ul class="list-plain">
      <?php foreach ($autoHidden as $p): ?>
        <li><a href="partner_edit.php?id=<?= (int) $p['id'] ?>"><?= e($p['business_name']) ?></a>
          <span>Ended <?= e(date('d M Y', strtotime($p['tieup_end']))) ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <section class="card">
    <h2>Newest partners on the website</h2>
    <?php if (!$latest): ?>
      <p class="empty">No partners are live yet. <a href="partner_edit.php">Add the first one</a>.</p>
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
    <h2>Recent changes</h2>
    <?php if (!$activity): ?>
      <p class="empty">No changes yet.</p>
    <?php else: ?>
      <ul class="list-plain">
        <?php foreach ($activity as $a): ?>
          <li>
            <span><?= e(ucfirst(str_replace('_', ' ', $a['action']))) ?>
              <span class="sub"><?= e($areaNames[$a['module']] ?? ucfirst(str_replace('_', ' ', (string) $a['module']))) ?> · <?= e($a['admin_name'] ?? 'System') ?></span></span>
            <span><?= e(date('d M, H:i', strtotime($a['created_at']))) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <p><a href="activity.php">See the full activity log →</a></p>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/includes/layout_bottom.php';
