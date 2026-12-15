<?php
/**
 * Direct Authorised Vendor Registration by an approved Distributor.
 *
 * Client Rule:
 * - Direct Vendor Registration: YES (Distributors can register Vendors through their dashboard).
 * - Direct Member Registration: NO (Distributors cannot register Members directly).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$distributor = dist_require_distributor($pdo, $distSchema);

$errors = [];
$form = [
    'business_name'     => '',
    'business_category' => '',
    'contact_person'    => '',
    'contact_number'    => '',
    'alternate_number'  => '',
    'email'             => '',
    'address'           => '',
    'pincode'           => '',
    'terms_accepted'    => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();

    $raw = [
        'business_name'     => $_POST['business_name'] ?? '',
        'business_category' => $_POST['business_category'] ?? '',
        'contact_person'    => $_POST['contact_person'] ?? '',
        'contact_number'    => $_POST['contact_number'] ?? '',
        'alternate_number'  => $_POST['alternate_number'] ?? '',
        'email'             => $_POST['email'] ?? '',
        'address'           => $_POST['address'] ?? '',
        'pincode'           => $_POST['pincode'] ?? '',
        'terms_accepted'    => !empty($_POST['terms_accepted']),
    ];
    $form = array_merge($form, $raw);

    $validation = DistributorValidation::validateVendorRegistration($raw);
    if (!$validation['valid']) {
        $errors = $validation['errors'];
    } else {
        try {
            $actorId = dist_current_actor_user_id() ?? (int) ($distributor['user_id'] ?? 0);
            $res = dist_register_vendor_by_distributor($pdo, (int) $distributor['id'], $actorId, $validation['data'], $distSchema);
            if ($res['success']) {
                dist_flash(
                    'success',
                    'Authorised Vendor application (#' . $res['id'] . ') submitted under your Distributor ID ('
                    . ($distributor['distributor_code'] ?: '#' . $distributor['id']) . ') and is pending Admin approval.'
                );
                dist_redirect('vendor_register.php');
            }
            $errors['form'] = $res['error'] ?? 'Could not submit Vendor application.';
        } catch (Throwable $e) {
            error_log('[aapla-distributors vendor_register] ' . $e->getMessage());
            $errors['form'] = 'Unable to register Vendor right now. Please try again later.';
        }
    }
}

dist_render_public_top('Register Authorised Vendor', 'vendor_register', $pdo, $distSchema, $distributor);
?>
<div class="page-head">
  <div>
    <h1>Direct Authorised Vendor Registration</h1>
    <p class="hint">Register a new Authorised Vendor directly under Distributor <strong><?= e($distributor['distributor_code'] ?: '#' . $distributor['id']) ?></strong>.</p>
  </div>
  <a class="btn btn-light" href="index.php">← Back to Dashboard</a>
</div>

<div class="alert alert-info">
  <strong>Registration Permissions:</strong> Distributors can register <strong>Authorised Vendors</strong> directly from this dashboard.
  <strong>Member registrations</strong> cannot be submitted directly by Distributors—share your Distributor referral code with Members instead.
</div>

<section class="card">
  <h2>Vendor Application Details</h2>

  <?php if (!empty($errors['form'])): ?>
    <div class="alert alert-error" role="alert"><?= e($errors['form']) ?></div>
  <?php endif; ?>

  <form method="post" action="vendor_register.php" novalidate>
    <?= dist_csrf_field() ?>

    <div class="form-grid">
      <div>
        <label for="business_name">Business / Shop Name <span class="req">*</span></label>
        <input id="business_name" name="business_name" type="text" required maxlength="200"
               value="<?= e((string) $form['business_name']) ?>" placeholder="e.g., Sai Enterprise">
        <?php if (!empty($errors['business_name'])): ?><span class="field-err"><?= e($errors['business_name']) ?></span><?php endif; ?>
      </div>

      <div>
        <label for="business_category">Business Category</label>
        <input id="business_category" name="business_category" type="text" maxlength="150"
               value="<?= e((string) $form['business_category']) ?>" placeholder="e.g., Digital Services, Retail">
      </div>

      <div>
        <label for="contact_person">Contact Person Full Name <span class="req">*</span></label>
        <input id="contact_person" name="contact_person" type="text" required maxlength="150"
               value="<?= e((string) $form['contact_person']) ?>" placeholder="Authorized representative name">
        <?php if (!empty($errors['contact_person'])): ?><span class="field-err"><?= e($errors['contact_person']) ?></span><?php endif; ?>
      </div>

      <div>
        <label for="contact_number">Mobile Number <span class="req">*</span></label>
        <input id="contact_number" name="contact_number" type="tel" required maxlength="15"
               value="<?= e((string) $form['contact_number']) ?>" placeholder="10-digit mobile number">
        <?php if (!empty($errors['contact_number'])): ?><span class="field-err"><?= e($errors['contact_number']) ?></span><?php endif; ?>
      </div>

      <div>
        <label for="alternate_number">Alternate Contact Number</label>
        <input id="alternate_number" name="alternate_number" type="tel" maxlength="15"
               value="<?= e((string) $form['alternate_number']) ?>" placeholder="Optional 10-digit mobile">
        <?php if (!empty($errors['alternate_number'])): ?><span class="field-err"><?= e($errors['alternate_number']) ?></span><?php endif; ?>
      </div>

      <div>
        <label for="email">Email Address</label>
        <input id="email" name="email" type="email" maxlength="190"
               value="<?= e((string) $form['email']) ?>" placeholder="vendor@example.com">
        <?php if (!empty($errors['email'])): ?><span class="field-err"><?= e($errors['email']) ?></span><?php endif; ?>
      </div>

      <div>
        <label for="pincode">Pincode <span class="req">*</span></label>
        <input id="pincode" name="pincode" type="text" required maxlength="6" pattern="[1-9][0-9]{5}"
               value="<?= e((string) $form['pincode']) ?>" placeholder="6-digit pincode">
        <?php if (!empty($errors['pincode'])): ?><span class="field-err"><?= e($errors['pincode']) ?></span><?php endif; ?>
      </div>

      <div class="full">
        <label for="address">Complete Business Address <span class="req">*</span></label>
        <textarea id="address" name="address" required maxlength="400"
                  placeholder="Shop/Office No., Area, City/Taluka, District"><?= e((string) $form['address']) ?></textarea>
        <?php if (!empty($errors['address'])): ?><span class="field-err"><?= e($errors['address']) ?></span><?php endif; ?>
      </div>
    </div>

    <details class="terms-box">
      <summary>Vendor Registration &amp; Non-Refundable Policy (Expand to read)</summary>
      <p class="hint" style="margin:.5rem 0 0">
        All registration and membership amounts are strictly <strong>non-refundable</strong>. Exceptional refunds, if any, are reviewed and handled separately by Admin.
        Distributor commission applies only once on eligible first-time registrations (not on 365-day renewals or Vendor-registered Members).
      </p>
    </details>

    <label class="check-row">
      <input type="checkbox" name="terms_accepted" value="1" <?= !empty($form['terms_accepted']) ? 'checked' : '' ?> required>
      <span>I confirm the Vendor details are accurate and accept the non-refundable registration terms. <span class="req">*</span></span>
    </label>
    <?php if (!empty($errors['terms_accepted'])): ?><span class="field-err"><?= e($errors['terms_accepted']) ?></span><?php endif; ?>

    <div style="margin-top:1rem;display:flex;gap:.75rem;flex-wrap:wrap">
      <button type="submit" class="btn btn-primary">Submit Vendor Registration</button>
      <a href="index.php" class="btn btn-light">Cancel</a>
    </div>
  </form>

  <?php dist_render_section_tutorial('vendor_registration'); ?>
</section>
<?php
dist_render_public_bottom();
