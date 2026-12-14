<?php
/**
 * Public Distributor Registration Form (§9.A, §15, §26).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$errors = [];
$form = [
    'full_name'      => '',
    'contact_number' => '',
    'alt_contact'    => '',
    'email'          => '',
    'address'        => '',
    'pincode'        => '',
    'terms_accepted' => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();

    $raw = [
        'full_name'      => $_POST['full_name'] ?? '',
        'contact_number' => $_POST['contact_number'] ?? '',
        'alt_contact'    => $_POST['alt_contact'] ?? '',
        'email'          => $_POST['email'] ?? '',
        'address'        => $_POST['address'] ?? '',
        'pincode'        => $_POST['pincode'] ?? '',
        'terms_accepted' => !empty($_POST['terms_accepted']),
    ];
    $form = array_merge($form, $raw);

    $validation = DistributorValidation::validateRegistration($raw);
    if (!$validation['valid']) {
        $errors = $validation['errors'];
    } else {
        try {
            $result = dist_register_application($pdo, $validation['data'], $distSchema);
            if ($result['success']) {
                dist_flash(
                    'success',
                    'Your Distributor application (#' . $result['id'] . ') has been submitted and is awaiting Admin verification. '
                    . 'After approval, your unique Distributor ID and activation link will be sent to your registered email.'
                );
                dist_redirect('register.php');
            }
            $errors['form'] = $result['error'];
        } catch (Throwable $e) {
            error_log('[aapla-distributors register] ' . $e->getMessage());
            $errors['form'] = 'Unable to save your application right now. Please try again later.';
        }
    }
}

$rates = dist_get_commission_rates($pdo, $distSchema, dist_config());

dist_render_public_top('Distributor Registration', 'register', $pdo, $distSchema);
?>
<section class="dist-hero">
  <div>
    <h1>Aapla Sarthi Distributor Registration</h1>
    <p>Partner with Aapla Sarthi to onboard Authorised Vendors and Members across Maharashtra.</p>
  </div>
  <div class="dist-hero-badges">
    <span class="dist-pill-yellow">Proposed Distributor Commission: <?= e($rates['distributor_member_registration']) ?>%</span>
  </div>
</section>

<div class="grid-2">
  <section class="card">
    <h2>Application Form</h2>
    <p class="hint">All applications are verified by Admin before a Distributor ID and login credentials are issued.</p>

    <?php if (!empty($errors['form'])): ?>
      <div class="alert alert-error" role="alert"><?= e($errors['form']) ?></div>
    <?php endif; ?>

    <form method="post" action="register.php" novalidate>
      <?= dist_csrf_field() ?>

      <div class="form-grid">
        <div class="full">
          <label for="full_name">Full Name <span class="req">*</span></label>
          <input id="full_name" name="full_name" type="text" required maxlength="150"
                 value="<?= e((string) $form['full_name']) ?>" placeholder="Enter your full legal name">
          <?php if (!empty($errors['full_name'])): ?><span class="field-err"><?= e($errors['full_name']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="contact_number">Mobile Number <span class="req">*</span></label>
          <input id="contact_number" name="contact_number" type="tel" required maxlength="15"
                 value="<?= e((string) $form['contact_number']) ?>" placeholder="10-digit mobile number">
          <?php if (!empty($errors['contact_number'])): ?><span class="field-err"><?= e($errors['contact_number']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="alt_contact">Alternate Contact Number</label>
          <input id="alt_contact" name="alt_contact" type="tel" maxlength="15"
                 value="<?= e((string) $form['alt_contact']) ?>" placeholder="Optional 10-digit mobile">
          <?php if (!empty($errors['alt_contact'])): ?><span class="field-err"><?= e($errors['alt_contact']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="email">Email Address <span class="req">*</span></label>
          <input id="email" name="email" type="email" required maxlength="190"
                 value="<?= e((string) $form['email']) ?>" placeholder="name@example.com">
          <?php if (!empty($errors['email'])): ?><span class="field-err"><?= e($errors['email']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="pincode">Pincode <span class="req">*</span></label>
          <input id="pincode" name="pincode" type="text" required maxlength="6" pattern="[1-9][0-9]{5}"
                 value="<?= e((string) $form['pincode']) ?>" placeholder="6-digit pincode">
          <?php if (!empty($errors['pincode'])): ?><span class="field-err"><?= e($errors['pincode']) ?></span><?php endif; ?>
        </div>

        <div class="full">
          <label for="address">Complete Address <span class="req">*</span></label>
          <textarea id="address" name="address" required maxlength="400"
                    placeholder="House/Shop No., Area, City/Taluka, District"><?= e((string) $form['address']) ?></textarea>
          <?php if (!empty($errors['address'])): ?><span class="field-err"><?= e($errors['address']) ?></span><?php endif; ?>
        </div>
      </div>

      <details class="terms-box">
        <summary>Terms, Conditions &amp; Privacy Notice (Expand to read)</summary>
        <p class="hint" style="margin:.5rem 0 0">
          <strong>Purpose of Collection (§26):</strong> Your name, contact numbers, email address, and location details are
          collected solely to verify your Distributor application, generate your unique Distributor ID upon Admin approval,
          track associated Vendor/Member registrations, and administer commission payouts.
        </p>
        <p class="hint" style="margin:.45rem 0 0">
          <strong>Commission &amp; Activation Terms (§21):</strong> Commissions apply only to verified successful transactions
          and follow Admin-approved rates and settlement rules (official final Terms &amp; Conditions text will be linked here
          once finalized by Aapla Sarthi).
        </p>
      </details>

      <label class="check-row">
        <input type="checkbox" name="terms_accepted" value="1" <?= !empty($form['terms_accepted']) ? 'checked' : '' ?> required>
        <span>I confirm that the submitted details are accurate and I accept the Aapla Sarthi Privacy Notice &amp; Terms and Conditions. <span class="req">*</span></span>
      </label>
      <?php if (!empty($errors['terms_accepted'])): ?><span class="field-err"><?= e($errors['terms_accepted']) ?></span><?php endif; ?>

      <div style="margin-top:1rem;display:flex;gap:.75rem;align-items:center;flex-wrap:wrap">
        <button type="submit" class="btn btn-primary">Submit Distributor Application</button>
        <a href="login.php" class="btn btn-light">Already Approved? Login</a>
      </div>
    </form>
  </section>

  <aside class="card">
    <h2>How Approval &amp; Dashboard Access Work</h2>
    <ol style="padding-left:1.15rem;margin:.5rem 0 1rem">
      <li><strong>Submit Application:</strong> Your registration is saved securely as <em>Pending</em>.</li>
      <li><strong>Admin Verification:</strong> Aapla Sarthi Admin reviews your application and approves or rejects it.</li>
      <li><strong>Unique Distributor ID:</strong> Upon approval, a unique code (e.g., <code>DIS0001</code>) and a one-time password activation link are generated.</li>
      <li><strong>Live Dashboard &amp; Ledger:</strong> Activate your password and track linked Vendors, Members, revenues, and commission settlements.</li>
    </ol>
    <div class="alert alert-info" style="margin-bottom:0">
      <strong>Note on Commission Rates (§21):</strong> Current configured rates are
      <strong><?= e($rates['distributor_vendor_registration']) ?>%</strong> for Distributor (Vendor &amp; Member registrations)
      and <strong><?= e($rates['vendor_member_registration']) ?>%</strong> for Authorised Vendors, subject to verified successful payments and final Admin rules.
    </div>
  </aside>
</div>
<?php
dist_render_public_bottom();
