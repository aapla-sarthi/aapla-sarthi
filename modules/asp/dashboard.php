<?php
/**
 * Protected Authorised Service Provider (ASP) Dashboard
 * Secured via config/auth.php require_role(['asp']).
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

require_role(['asp'], 'login.php');

$userId = (int) current_user_id();
$stmt = $pdo->prepare(
    "SELECT sp.*, bc.name AS category_name, bsc.name AS subcategory_name, u.status AS user_status
     FROM service_providers sp
     INNER JOIN users u ON u.id = sp.user_id
     LEFT JOIN business_categories bc ON bc.id = sp.category_id
     LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
     WHERE sp.user_id = ?
     LIMIT 1"
);
$stmt->execute([$userId]);
$provider = $stmt->fetch() ?: null;

if ($provider && (
    ($provider['user_status'] ?? '') !== 'active'
    || ($provider['approval_status'] ?? '') !== 'approved'
    || ($provider['activation_status'] ?? '') !== 'active'
)) {
    deny_unauthorized_access(403, 'Your Authorised Service Provider account is not approved or is currently suspended.');
}

$discountSummary = ['total_entries' => 0, 'verified_entries' => 0, 'pending_entries' => 0, 'total_discount' => 0.0];
if ($provider) {
    $ds = $pdo->prepare(
        "SELECT COUNT(*) AS total_entries,
                SUM(status = 'verified') AS verified_entries,
                SUM(status = 'pending') AS pending_entries,
                COALESCE(SUM(CASE WHEN status = 'verified' THEN discount_amount ELSE 0 END), 0) AS total_discount
         FROM discount_transactions
         WHERE entry_mode = 'ASP' AND asp_id = ?"
    );
    $ds->execute([(int) $provider['id']]);
    $discountSummary = $ds->fetch() ?: $discountSummary;
}

asp_render_public_top('Service Provider Dashboard', 'dashboard');
?>
<section class="asp-hero" style="margin-bottom:1.25rem">
  <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:1rem">
    <div>
      <h1 style="margin:0 0 .35rem"><?= e($provider['business_name'] ?? 'ASP Dashboard') ?></h1>
      <p style="margin:0">
        ASP Code: <strong><?= e($provider['asp_code'] ?? 'Pending') ?></strong>
        · Status: <?= asp_status_badge($provider ? asp_provider_status($provider) : 'pending') ?>
      </p>
    </div>
    <div class="asp-actions">

      <a class="asp-btn asp-btn-primary" href="discount-entry.php">Record Member Discount</a>
      <a class="asp-btn asp-btn-light" href="../discounts/index.php">View Discounts</a>

      <a class="asp-btn asp-btn-primary" href="../discounts/entry.php">Submit / View Discounts</a>
 main
      <?php if ($provider): ?>
        <a class="asp-btn asp-btn-light" href="provider.php?id=<?= (int) $provider['id'] ?>">Public Listing</a>
      <?php endif; ?>
      <a class="asp-btn asp-btn-light" href="../notifications/index.php">Notifications</a>
      <form method="post" action="logout.php">
        <?= csrf_field() ?>
        <button class="asp-btn asp-btn-light" type="submit">Log Out</button>
      </form>
    </div>
  </div>
</section>

<?php if (!$provider): ?>
  <section class="asp-card">
    <p>No Authorised Service Provider profile is linked to this login yet.</p>
  </section>
<?php else: ?>
  <div class="asp-grid-cards" style="margin-bottom:1.25rem">
    <article class="asp-provider-card">
      <span class="asp-pill">Discount Submissions</span>
      <h2 style="font-size:1.75rem;margin:.25rem 0"><?= (int) ($discountSummary['total_entries'] ?? 0) ?></h2>
      <p class="asp-meta">Verified: <?= (int) ($discountSummary['verified_entries'] ?? 0) ?> · Pending: <?= (int) ($discountSummary['pending_entries'] ?? 0) ?></p>
    </article>
    <article class="asp-provider-card">
      <span class="asp-pill">Verified Discounts Given</span>
      <h2 style="font-size:1.75rem;margin:.25rem 0">₹<?= e(number_format((float) ($discountSummary['total_discount'] ?? 0), 2)) ?></h2>
      <p class="asp-meta">Confirmed by Aapla Sarthi Admin</p>
    </article>
  </div>

  <section class="asp-card">
    <h2 style="margin-top:0">Business Profile</h2>
    <dl class="asp-kv">
      <dt>Category</dt>
      <dd><?= e($provider['category_name'] ?? '—') ?><?= !empty($provider['subcategory_name']) ? ' · ' . e($provider['subcategory_name']) : '' ?></dd>
      <dt>Contact Person</dt>
      <dd><?= e($provider['contact_person']) ?></dd>
      <dt>Phone</dt>
      <dd><?= e($provider['contact_number']) ?></dd>
      <dt>Email</dt>
      <dd><?= e($provider['email'] ?? '—') ?></dd>
      <dt>Address</dt>
      <dd><?= e(trim($provider['address'] . ', ' . ($provider['city'] ?? '') . ', ' . ($provider['district'] ?? '') . ' - ' . $provider['pincode'], ', ')) ?></dd>
      <dt>Offer / Discount</dt>
      <dd><?= e($provider['discount_text'] ?? ($provider['discount_percent'] ? $provider['discount_percent'] . '%' : '—')) ?></dd>
    </dl>
  </section>
<?php endif; ?>
<?php
asp_render_public_bottom();
