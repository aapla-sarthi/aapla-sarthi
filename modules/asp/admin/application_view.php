<?php
/**
 * Admin ASP Application Full Review Page
 * Owners: Shreya Sagurle (Approve/Reject Workflow), Chirag Bangal (Admin Access)
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/asp_lib.php';
require dirname(__DIR__) . '/includes/layout.php';

require_asp_admin();

$id = (int) get_str('id', '0');
$stmt = $pdo->prepare(
    'SELECT sp.*, ' . asp_status_sql() . ' AS status,
            sp.alternate_number AS alt_contact, sp.rejection_reason AS admin_note,
            bc.name AS category_name, bsc.name AS subcategory_name, u.email AS approved_by_email
     FROM service_providers sp
     LEFT JOIN business_categories bc ON bc.id = sp.category_id
     LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
     LEFT JOIN users u ON u.id = sp.approved_by
     WHERE sp.id = ?
     LIMIT 1'
);
$stmt->execute([$id]);
$app = $stmt->fetch();

if (!$app) {
    flash('error', 'ASP application not found.');
    redirect('applications.php');
}

$returnUrl = 'application_view.php?id=' . (int) $app['id'];
asp_render_admin_top('Review ASP Application #' . (int) $app['id'], 'applications');
?>
<p style="margin:0 0 1rem"><a href="applications.php">← Back to Applications</a></p>

<section class="asp-card">
  <div class="asp-actions" style="justify-content:space-between;margin-bottom:.75rem">
    <div>
      <h2 style="margin:0"><?= e($app['business_name']) ?></h2>
      <span class="asp-sub">
        <?= $app['asp_code'] ? 'ASP Code: <strong>' . e($app['asp_code']) . '</strong> · ' : '' ?>
        Submitted <?= e(date('d M Y, H:i', strtotime((string) $app['created_at']))) ?>
      </span>
    </div>
    <?= asp_status_badge((string) $app['status']) ?>
  </div>

  <dl class="asp-kv" style="margin-top:1rem">
    <dt>Category</dt>
    <dd>
      <?= e($app['category_name'] ?? '—') ?>
      <?php if (!empty($app['subcategory_name'])): ?> / <?= e($app['subcategory_name']) ?><?php endif; ?>
    </dd>

    <dt>Contact Person</dt>
    <dd><?= e($app['contact_person']) ?></dd>

    <dt>Primary Phone</dt>
    <dd><?= e($app['contact_number']) ?></dd>

    <dt>Alternate Phone</dt>
    <dd><?= $app['alt_contact'] ? e($app['alt_contact']) : '—' ?></dd>

    <dt>Email</dt>
    <dd><?= $app['email'] ? e($app['email']) : '—' ?></dd>

    <dt>Complete Address</dt>
    <dd><?= e($app['address']) ?></dd>

    <dt>Pincode</dt>
    <dd><?= e($app['pincode']) ?></dd>

    <dt>Rejection Reason</dt>
    <dd><?= $app['admin_note'] ? e($app['admin_note']) : '—' ?></dd>

    <?php if (!empty($app['approved_at'])): ?>
      <dt>Approved On</dt>
      <dd>
        <?= e(date('d M Y, H:i', strtotime((string) $app['approved_at']))) ?>
        <?php if (!empty($app['approved_by_email'])): ?> by <?= e($app['approved_by_email']) ?><?php endif; ?>
      </dd>
    <?php endif; ?>
  </dl>
</section>

<section class="asp-card">
  <h2 style="margin-top:0">Decision &amp; Review Actions</h2>
  <form method="post" action="application_action.php">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
    <input type="hidden" name="return" value="<?= e($returnUrl) ?>">

    <label class="asp-label" for="note">Admin Note / Rejection Reason</label>
    <textarea class="asp-textarea" id="note" name="note" maxlength="500" placeholder="Required when rejecting; optional for approval or suspension."><?= e((string) ($app['admin_note'] ?? '')) ?></textarea>

    <div class="asp-actions" style="margin-top:1rem">
      <?php if (in_array($app['status'], ['pending', 'rejected'], true)): ?>
        <button class="asp-btn asp-btn-ok" type="submit" name="action" value="approve">
          Approve &amp; Generate ASP Code
        </button>
      <?php endif; ?>

      <?php if ($app['status'] === 'pending'): ?>
        <button class="asp-btn asp-btn-bad" type="submit" name="action" value="reject">
          Reject Application
        </button>
      <?php endif; ?>

      <?php if ($app['status'] === 'approved'): ?>
        <button class="asp-btn asp-btn-bad" type="submit" name="action" value="suspend">
          Suspend Provider
        </button>
      <?php endif; ?>

      <?php if (in_array($app['status'], ['suspended', 'cancelled'], true)): ?>
        <button class="asp-btn asp-btn-ok" type="submit" name="action" value="reactivate">
          Reactivate Provider
        </button>
      <?php endif; ?>
    </div>
  </form>
</section>

<section class="asp-card">
  <h2 style="margin-top:0">Public Search Details</h2>
  <p class="asp-hint">These fields are maintained by an admin. Coordinates and hours must be verified before entry. The private application phone is never copied to the public directory.</p>
  <form method="post" action="application_action.php">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$app['id'] ?>">
    <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
    <input type="hidden" name="action" value="save_public_metadata">
    <div class="asp-form-grid">
      <div><label class="asp-label" for="locality">Locality / Area</label><input class="asp-input" id="locality" name="locality" maxlength="100" value="<?= e((string)($app['locality'] ?? '')) ?>"></div>
      <div><label class="asp-label" for="public_contact">Public phone (optional)</label><input class="asp-input" id="public_contact" name="public_contact" inputmode="tel" maxlength="15" value="<?= e((string)($app['public_contact'] ?? '')) ?>"></div>
      <div class="full"><label><input type="checkbox" name="public_contact_approved" value="1" <?= !empty($app['public_contact_approved'])?'checked':'' ?>> Explicitly approve the entered phone for public display</label></div>
      <div><label class="asp-label" for="latitude">Verified latitude</label><input class="asp-input" id="latitude" name="latitude" type="number" step="any" min="-90" max="90" value="<?= e((string)($app['latitude'] ?? '')) ?>"></div>
      <div><label class="asp-label" for="longitude">Verified longitude</label><input class="asp-input" id="longitude" name="longitude" type="number" step="any" min="-180" max="180" value="<?= e((string)($app['longitude'] ?? '')) ?>"></div>
      <div class="full"><label class="asp-label" for="open_days">Operating days (verified; comma separated: mon,tue,wed,thu,fri,sat,sun)</label><input class="asp-input" id="open_days" name="open_days" maxlength="32" value="<?= e((string)($app['open_days'] ?? '')) ?>"></div>
      <div><label class="asp-label" for="open_time">Opening time</label><input class="asp-input" id="open_time" name="open_time" type="time" value="<?= e(substr((string)($app['open_time'] ?? ''),0,5)) ?>"></div>
      <div><label class="asp-label" for="close_time">Closing time</label><input class="asp-input" id="close_time" name="close_time" type="time" value="<?= e(substr((string)($app['close_time'] ?? ''),0,5)) ?>"></div>
      <div class="full"><label><input type="checkbox" name="hours_verified" value="1" <?= !empty($app['hours_verified'])?'checked':'' ?>> Mark operating hours as verified</label></div>
    </div>
    <div class="asp-actions" style="margin-top:1rem"><button class="asp-btn asp-btn-blue" type="submit">Save Public Details</button></div>
  </form>
</section>
<?php
asp_render_admin_bottom();
