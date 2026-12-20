<?php
/**
 * Public Distributor Registration Form (§9.A, §15, §26).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$errors = [];
$form = [
    'full_name'           => '',
    'contact_number'      => '',
    'alt_contact'         => '',
    'email'               => '',
    'address'             => '',
    'pincode'             => '',
    'aadhaar_number'      => '',
    'bank_account_name'   => '',
    'bank_account_number' => '',
    'bank_ifsc'           => '',
    'upi_id'              => '',
    'terms_accepted'      => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();

    $raw = [
        'full_name'           => $_POST['full_name'] ?? '',
        'contact_number'      => $_POST['contact_number'] ?? '',
        'alt_contact'         => $_POST['alt_contact'] ?? '',
        'email'               => $_POST['email'] ?? '',
        'address'             => $_POST['address'] ?? '',
        'pincode'             => $_POST['pincode'] ?? '',
        'aadhaar_number'      => $_POST['aadhaar_number'] ?? '',
        'bank_account_name'   => $_POST['bank_account_name'] ?? '',
        'bank_account_number' => $_POST['bank_account_number'] ?? '',
        'bank_ifsc'           => $_POST['bank_ifsc'] ?? '',
        'upi_id'              => $_POST['upi_id'] ?? '',
        'terms_accepted'      => !empty($_POST['terms_accepted']),
    ];
    $form = array_merge($form, $raw);

    $validation = DistributorValidation::validateRegistration($raw);
    $kycValidation = DistributorValidation::validateKycAndPayout($raw, $_FILES['aadhaar_doc'] ?? null);
    $errors = array_merge($validation['errors'], $kycValidation['errors']);

    if ($errors === []) {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $result = dist_register_application($pdo, $validation['data'], $distSchema, true);
            if ($result['success']) {
                dist_store_kyc_record($pdo, (int) $result['id'], $kycValidation['data'], $_FILES['aadhaar_doc'] ?? null, $distSchema);
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                if (!empty($result['notification']) && is_array($result['notification'])) {
                    $notif = $result['notification'];
                    dist_send_templated_notification(
                        $pdo,
                        $distSchema,
                        (string) $notif['admin_email'],
                        (string) $notif['template_event'],
                        (array) $notif['values'],
                        (string) $notif['subject'],
                        (string) $notif['body']
                    );
                    if (!empty($notif['in_app']) && function_exists('notifications_safe_notify_admins')) {
                        notifications_safe_notify_admins(
                            $pdo,
                            (string) $notif['in_app']['title'],
                            (string) $notif['in_app']['message'],
                            (string) $notif['in_app']['type'],
                            (string) $notif['in_app']['reference']
                        );
                    }
                }
                dist_flash(
                    'success',
                    'Your Distributor application (#' . $result['id'] . ') has been submitted and is awaiting Admin verification. '
                    . 'After approval, your unique Distributor ID and activation link will be sent to your registered email.'
                );
                dist_redirect('register.php');
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors['form'] = $result['error'];
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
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

    <form method="post" action="register.php" enctype="multipart/form-data" novalidate>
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

        <div class="full" style="margin-top:.35rem">
          <h3 style="margin:0 0 .25rem;color:var(--as-blue-dark);font-size:1rem">KYC &amp; Payout Information</h3>
          <p class="hint" style="margin:0">Only <strong>Aadhaar Card</strong> is required for KYC (PAN Card is not required). Provide Bank Account or UPI details for commission payouts.</p>
        </div>

        <div>
          <label for="aadhaar_number">Aadhaar Number (12 digits) <span class="req">*</span></label>
          <input id="aadhaar_number" name="aadhaar_number" type="text" required maxlength="14"
                 value="<?= e((string) $form['aadhaar_number']) ?>" placeholder="12-digit Aadhaar number">
          <?php if (!empty($errors['aadhaar_number'])): ?><span class="field-err"><?= e($errors['aadhaar_number']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="aadhaar_doc">Upload Aadhaar Card (JPG/PNG/PDF, max 5MB) <span class="req">*</span></label>
          <input id="aadhaar_doc" name="aadhaar_doc" type="file" accept=".jpg,.jpeg,.png,.pdf" required>
          <?php if (!empty($errors['aadhaar_doc'])): ?><span class="field-err"><?= e($errors['aadhaar_doc']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="bank_account_name">Bank Account Holder Name</label>
          <input id="bank_account_name" name="bank_account_name" type="text" maxlength="120"
                 value="<?= e((string) $form['bank_account_name']) ?>" placeholder="As per bank passbook">
          <?php if (!empty($errors['bank_account_name'])): ?><span class="field-err"><?= e($errors['bank_account_name']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="bank_account_number">Bank Account Number</label>
          <input id="bank_account_number" name="bank_account_number" type="text" maxlength="18"
                 value="<?= e((string) $form['bank_account_number']) ?>" placeholder="9 to 18 digits">
          <?php if (!empty($errors['bank_account_number'])): ?><span class="field-err"><?= e($errors['bank_account_number']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="bank_ifsc">Bank IFSC Code</label>
          <input id="bank_ifsc" name="bank_ifsc" type="text" maxlength="11"
                 value="<?= e((string) $form['bank_ifsc']) ?>" placeholder="e.g., SBIN0001234">
          <?php if (!empty($errors['bank_ifsc'])): ?><span class="field-err"><?= e($errors['bank_ifsc']) ?></span><?php endif; ?>
        </div>

        <div>
          <label for="upi_id">UPI ID (for Payouts)</label>
          <input id="upi_id" name="upi_id" type="text" maxlength="120"
                 value="<?= e((string) $form['upi_id']) ?>" placeholder="e.g., name@okaxis">
          <?php if (!empty($errors['upi_id'])): ?><span class="field-err"><?= e($errors['upi_id']) ?></span><?php endif; ?>
        </div>
      </div>

      <details class="terms-box">
        <summary>Terms, Conditions &amp; Privacy Notice (Expand to read)</summary>
        <p class="hint" style="margin:.5rem 0 0">
          <strong>Purpose of Collection (§26):</strong> Your name, contact numbers, email, location, Aadhaar KYC, and Bank/UPI payout details are
          collected solely to verify your Distributor application, generate your unique Distributor ID upon Admin approval,
          track direct Vendor/Member referrals, and administer commission payouts. PAN Card is not required.
        </p>
        <p class="hint" style="margin:.45rem 0 0">
          <strong>Non-Refundable Policy &amp; Commission Rules (§21):</strong> All registration and membership amounts are strictly
          <strong>non-refundable</strong>; any exceptional refund, if approved by Admin, is handled separately by Admin.
          Distributor commission is paid <strong>only once on eligible first-time direct registrations</strong> (no commission on 365-day renewals,
          and Member registrations done by a Vendor pay commission directly to that Vendor).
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

    <?php dist_render_section_tutorial('distributor_registration'); ?>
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
