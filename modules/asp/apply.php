<?php
/**
 * Public Authorised Service Provider (ASP) Business Application Form
 * Owners: Harsh Joshi (Form UI), Sujal Gupta (Submission), Tejas Damse (Support Notification)
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/mailer.php';
require __DIR__ . '/includes/layout.php';

$categories = asp_get_categories($pdo, true);
$subcatsByCat = asp_get_subcategories_grouped($pdo, true);

$form = [
    'business_name'  => '',
    'category_id'    => '',
    'subcategory_id' => '',
    'contact_person' => '',
    'contact_number' => '',
    'alt_contact'    => '',
    'email'          => '',
    'address'        => '',
    'city'           => '',
    'district'       => '',
    'pincode'        => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    foreach (array_keys($form) as $key) {
        $form[$key] = post_str($key);
    }

    [$clean, $errors] = asp_validate_application($pdo, $form);

    if (!$errors) {
        $dup = asp_find_existing_application(
            $pdo,
            $clean['business_name'],
            $clean['pincode'],
            $clean['contact_number']
        );
        if ($dup) {
            $errors['general'] = sprintf(
                'An application for "%s" with this phone number or business + pincode already exists (status: %s). Please contact support if you need updates.',
                $dup['business_name'],
                $dup['status']
            );
        }
    }

    if (!$errors) {
        $newId = asp_create_application($pdo, $clean);
        asp_notify_support_new_application($pdo, $clean, $newId);

        $_SESSION['asp_submitted'] = [
            'id'            => $newId,
            'business_name' => $clean['business_name'],
        ];
        redirect('apply.php?submitted=1');
    }
}

$submitted = null;
if (get_str('submitted') === '1' && !empty($_SESSION['asp_submitted']) && is_array($_SESSION['asp_submitted'])) {
    $submitted = $_SESSION['asp_submitted'];
    unset($_SESSION['asp_submitted']);
}

$pageTitle = 'Apply as Authorised Service Provider';
asp_render_public_top($pageTitle, 'apply');
?>
<section class="asp-hero">
  <h1>Apply as an Authorised Service Provider (ASP)</h1>
  <p>Submit your business details to join the Aapla Sarthi partner network. Every application is reviewed by our admin team before appearing in the public directory.</p>
</section>

<?php if ($submitted): ?>
  <div class="asp-alert asp-alert-success asp-card-narrow" role="status">
    <strong>Application submitted!</strong><br>
    Your application for <strong><?= e($submitted['business_name']) ?></strong> (Reference #<?= (int) $submitted['id'] ?>) has been saved as <strong>Pending</strong>. Our support team has been notified and will review it shortly.
  </div>
<?php endif; ?>

<?php if (!empty($errors['general'])): ?>
  <div class="asp-alert asp-alert-error asp-card-narrow" role="alert"><?= e($errors['general']) ?></div>
<?php endif; ?>

<section class="asp-card asp-card-narrow">
  <h2 style="margin-top:0">Business Application Form</h2>
  <p class="asp-hint" style="margin-bottom:1rem">Fields marked with <span class="req">*</span> are required. Your personal contact details are used only for admin verification and are never exposed on the public search page.</p>

  <form method="post" action="apply.php" novalidate>
    <?= csrf_field() ?>
    <div class="asp-form-grid">
      <div class="full">
        <label class="asp-label" for="business_name">Business Name <span class="req">*</span></label>
        <input class="asp-input" id="business_name" name="business_name" type="text" maxlength="150" required value="<?= e($form['business_name']) ?>" placeholder="e.g. Shree Sai Diagnostic Centre">
        <?php if (!empty($errors['business_name'])): ?><p class="asp-field-err"><?= e($errors['business_name']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="category_id">Category <span class="req">*</span></label>
        <select class="asp-select" id="category_id" name="category_id" required data-asp-category>
          <option value="">-- Select Category --</option>
          <?php
          $groups = ['healthcare' => 'Healthcare', 'general' => 'General Business'];
          foreach ($groups as $gKey => $gLabel):
              $groupCats = array_filter($categories, static fn(array $c): bool => $c['cat_group'] === $gKey);
              if (!$groupCats) continue;
          ?>
            <optgroup label="<?= e($gLabel) ?>">
              <?php foreach ($groupCats as $cat): ?>
                <option value="<?= (int) $cat['id'] ?>" <?= (int) $form['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>>
                  <?= e($cat['name']) ?>
                </option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>
        <?php if (!empty($errors['category_id'])): ?><p class="asp-field-err"><?= e($errors['category_id']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="subcategory_id">Subcategory / Speciality</label>
        <select class="asp-select" id="subcategory_id" name="subcategory_id" data-asp-subcategory data-selected="<?= e($form['subcategory_id']) ?>" data-placeholder="Optional subcategory">
          <option value="">Optional subcategory</option>
        </select>
        <?php if (!empty($errors['subcategory_id'])): ?><p class="asp-field-err"><?= e($errors['subcategory_id']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="contact_person">Contact Person <span class="req">*</span></label>
        <input class="asp-input" id="contact_person" name="contact_person" type="text" maxlength="120" required value="<?= e($form['contact_person']) ?>" placeholder="Owner or manager name">
        <?php if (!empty($errors['contact_person'])): ?><p class="asp-field-err"><?= e($errors['contact_person']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="email">Email <span class="req">*</span></label>
        <input class="asp-input" id="email" name="email" type="email" maxlength="150" required value="<?= e($form['email']) ?>" placeholder="business@example.com">
        <?php if (!empty($errors['email'])): ?><p class="asp-field-err"><?= e($errors['email']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="contact_number">Primary Phone <span class="req">*</span></label>
        <input class="asp-input" id="contact_number" name="contact_number" type="tel" inputmode="numeric" maxlength="10" required data-digits-only value="<?= e($form['contact_number']) ?>" placeholder="10-digit mobile number">
        <?php if (!empty($errors['contact_number'])): ?><p class="asp-field-err"><?= e($errors['contact_number']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="alt_contact">Alternate Phone (Optional)</label>
        <input class="asp-input" id="alt_contact" name="alt_contact" type="tel" inputmode="numeric" maxlength="10" data-digits-only value="<?= e($form['alt_contact']) ?>" placeholder="10-digit alternate number">
        <?php if (!empty($errors['alt_contact'])): ?><p class="asp-field-err"><?= e($errors['alt_contact']) ?></p><?php endif; ?>
      </div>

      <div class="full">
        <label class="asp-label" for="address">Complete Address <span class="req">*</span></label>
        <textarea class="asp-textarea" id="address" name="address" maxlength="400" required placeholder="Shop/Clinic No, Building, Street, Area, Landmark"><?= e($form['address']) ?></textarea>
        <?php if (!empty($errors['address'])): ?><p class="asp-field-err"><?= e($errors['address']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="city">City / Town (Optional)</label>
        <input class="asp-input" id="city" name="city" type="text" maxlength="100" value="<?= e($form['city']) ?>">
        <?php if (!empty($errors['city'])): ?><p class="asp-field-err"><?= e($errors['city']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="district">District (Optional)</label>
        <input class="asp-input" id="district" name="district" type="text" maxlength="100" value="<?= e($form['district']) ?>">
        <?php if (!empty($errors['district'])): ?><p class="asp-field-err"><?= e($errors['district']) ?></p><?php endif; ?>
      </div>

      <div>
        <label class="asp-label" for="pincode">Pincode <span class="req">*</span></label>
        <input class="asp-input" id="pincode" name="pincode" type="text" inputmode="numeric" maxlength="6" required data-digits-only value="<?= e($form['pincode']) ?>" placeholder="6-digit pincode">
        <?php if (!empty($errors['pincode'])): ?><p class="asp-field-err"><?= e($errors['pincode']) ?></p><?php endif; ?>
      </div>
    </div>

    <div class="asp-actions" style="margin-top:1.25rem">
      <button class="asp-btn asp-btn-blue" type="submit">Submit Application</button>
      <a class="asp-btn asp-btn-light" href="index.php">Back to Provider Search</a>
    </div>
  </form>
</section>

<script id="asp-subcategories-json" type="application/json"><?= json_encode($subcatsByCat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php
asp_render_public_bottom();
