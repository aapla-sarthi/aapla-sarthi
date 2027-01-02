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
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'asp_duplicate_application_attempt', 'asp', 'Blocked duplicate ASP application check for pincode ' . ($clean['pincode'] ?? ''), null);
            }
            $errors['general'] = 'An application using these details may already exist. Please contact support if you need assistance.';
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

$fieldErrClass = static fn(string $field): string => !empty($errors[$field]) ? ' is-invalid' : '';
$fieldAria = static function (string $field, ?string $hintId = null) use ($errors): string {
    $describedBy = [];
    if ($hintId !== null) {
        $describedBy[] = $hintId;
    }
    $hasErr = !empty($errors[$field]);
    if ($hasErr) {
        $describedBy[] = 'err-' . $field;
    }
    $out = $describedBy ? ' aria-describedby="' . e(implode(' ', $describedBy)) . '"' : '';
    if ($hasErr) {
        $out .= ' aria-invalid="true"';
    }
    return $out;
};
?>
<div class="asp-apply-shell">
  <section class="asp-hero">
    <h1>Apply as an Authorised Service Provider (ASP)</h1>
    <p>Submit your business details to join Aapla Sarthi as an Authorised Service Provider. Every application is reviewed by our admin team before appearing in the public directory.</p>
    <p><a class="asp-btn asp-btn-light" href="discount-entry.php">Already registered? Record Member Discount</a></p>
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

  <section class="asp-card asp-card-narrow asp-apply-card">
    <h2 style="margin-top:0">Business Application Form</h2>
    <p class="asp-hint" style="margin-bottom:1rem">Fields marked with <span class="req">*</span> are required. Your personal contact details are used only for admin verification and are never exposed on the public search page.</p>

    <form method="post" action="apply.php" novalidate data-asp-apply-form>
      <?= csrf_field() ?>

      <div id="asp-error-summary" class="asp-alert asp-alert-error asp-error-summary" role="region" aria-labelledby="asp-error-summary-title" aria-live="polite" tabindex="-1" hidden></div>

      <fieldset class="asp-form-section">
        <legend class="asp-section-title">
          <span class="asp-section-num" aria-hidden="true">1</span>
          Business &amp; Category Information
        </legend>
        <p class="asp-hint asp-section-subtitle">Tell us your registered business name and the service category your establishment operates under.</p>

        <div class="asp-form-grid">
          <div class="full">
            <label class="asp-label" for="business_name">Business Name <span class="req" aria-hidden="true">*</span></label>
            <input class="asp-input<?= $fieldErrClass('business_name') ?>" id="business_name" name="business_name" type="text" maxlength="150" autocomplete="organization" required value="<?= e($form['business_name']) ?>" placeholder="e.g. Shree Sai Diagnostic Centre"<?= $fieldAria('business_name') ?>>
            <?php if (!empty($errors['business_name'])): ?><p class="asp-field-err" id="err-business_name"><?= e($errors['business_name']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="category_id">Category <span class="req" aria-hidden="true">*</span></label>
            <select class="asp-select<?= $fieldErrClass('category_id') ?>" id="category_id" name="category_id" required data-asp-category<?= $fieldAria('category_id') ?>>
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
            <?php if (!empty($errors['category_id'])): ?><p class="asp-field-err" id="err-category_id"><?= e($errors['category_id']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="subcategory_id">Subcategory / Speciality</label>
            <select class="asp-select<?= $fieldErrClass('subcategory_id') ?>" id="subcategory_id" name="subcategory_id" data-asp-subcategory data-selected="<?= e($form['subcategory_id']) ?>" data-placeholder="Optional subcategory"<?= $fieldAria('subcategory_id', 'hint-subcategory_id') ?>>
              <option value="">Optional subcategory</option>
            </select>
            <p class="asp-hint" id="hint-subcategory_id" aria-live="polite">Select a category first to check if subcategories are available.</p>
            <?php if (!empty($errors['subcategory_id'])): ?><p class="asp-field-err" id="err-subcategory_id"><?= e($errors['subcategory_id']) ?></p><?php endif; ?>
          </div>
        </div>
      </fieldset>

      <fieldset class="asp-form-section">
        <legend class="asp-section-title">
          <span class="asp-section-num" aria-hidden="true">2</span>
          Contact Details
        </legend>
        <p class="asp-hint asp-section-subtitle">Provide the authorised person our verification team can contact regarding this application.</p>

        <div class="asp-form-grid">
          <div>
            <label class="asp-label" for="contact_person">Contact Person <span class="req" aria-hidden="true">*</span></label>
            <input class="asp-input<?= $fieldErrClass('contact_person') ?>" id="contact_person" name="contact_person" type="text" maxlength="120" autocomplete="name" required value="<?= e($form['contact_person']) ?>" placeholder="Owner or manager name"<?= $fieldAria('contact_person') ?>>
            <?php if (!empty($errors['contact_person'])): ?><p class="asp-field-err" id="err-contact_person"><?= e($errors['contact_person']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="email">Email <span class="req" aria-hidden="true">*</span></label>
            <input class="asp-input<?= $fieldErrClass('email') ?>" id="email" name="email" type="email" maxlength="150" autocomplete="email" required value="<?= e($form['email']) ?>" placeholder="business@example.com"<?= $fieldAria('email') ?>>
            <?php if (!empty($errors['email'])): ?><p class="asp-field-err" id="err-email"><?= e($errors['email']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="contact_number">Primary Phone <span class="req" aria-hidden="true">*</span></label>
            <input class="asp-input<?= $fieldErrClass('contact_number') ?>" id="contact_number" name="contact_number" type="tel" inputmode="numeric" maxlength="10" autocomplete="tel-national" required data-digits-only value="<?= e($form['contact_number']) ?>" placeholder="10-digit mobile number"<?= $fieldAria('contact_number', 'hint-contact_number') ?>>
            <p class="asp-hint" id="hint-contact_number">10-digit Indian mobile number starting with 6–9.</p>
            <?php if (!empty($errors['contact_number'])): ?><p class="asp-field-err" id="err-contact_number"><?= e($errors['contact_number']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="alt_contact">Alternate Phone (Optional)</label>
            <input class="asp-input<?= $fieldErrClass('alt_contact') ?>" id="alt_contact" name="alt_contact" type="tel" inputmode="numeric" maxlength="10" autocomplete="off" data-digits-only value="<?= e($form['alt_contact']) ?>" placeholder="10-digit alternate number"<?= $fieldAria('alt_contact', 'hint-alt_contact') ?>>
            <p class="asp-hint" id="hint-alt_contact">Must be a 10-digit number different from primary phone.</p>
            <?php if (!empty($errors['alt_contact'])): ?><p class="asp-field-err" id="err-alt_contact"><?= e($errors['alt_contact']) ?></p><?php endif; ?>
          </div>
        </div>
      </fieldset>

      <fieldset class="asp-form-section">
        <legend class="asp-section-title">
          <span class="asp-section-num" aria-hidden="true">3</span>
          Business Address &amp; Location
        </legend>
        <p class="asp-hint asp-section-subtitle">Enter the exact establishment address and pincode shown to members in the public directory.</p>

        <div class="asp-form-grid">
          <div class="full">
            <label class="asp-label" for="address">Complete Address <span class="req" aria-hidden="true">*</span></label>
            <textarea class="asp-textarea<?= $fieldErrClass('address') ?>" id="address" name="address" maxlength="400" autocomplete="street-address" required placeholder="Shop/Clinic No, Building, Street, Area, Landmark, City"<?= $fieldAria('address', 'hint-address') ?>><?= e($form['address']) ?></textarea>
            <p class="asp-hint" id="hint-address">Maximum 400 characters. Include landmark and city for easier discovery.</p>
            <?php if (!empty($errors['address'])): ?><p class="asp-field-err" id="err-address"><?= e($errors['address']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="pincode">Pincode <span class="req" aria-hidden="true">*</span></label>
            <input class="asp-input<?= $fieldErrClass('pincode') ?>" id="pincode" name="pincode" type="text" inputmode="numeric" maxlength="6" autocomplete="postal-code" required data-digits-only value="<?= e($form['pincode']) ?>" placeholder="6-digit pincode"<?= $fieldAria('pincode', 'hint-pincode') ?>>
            <p class="asp-hint" id="hint-pincode">6-digit postal code (cannot start with 0).</p>
            <?php if (!empty($errors['pincode'])): ?><p class="asp-field-err" id="err-pincode"><?= e($errors['pincode']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="city">City / Town (Optional)</label>
            <input class="asp-input<?= $fieldErrClass('city') ?>" id="city" name="city" type="text" maxlength="100" autocomplete="address-level2" value="<?= e($form['city']) ?>"<?= $fieldAria('city', 'hint-city') ?>>
            <p class="asp-hint" id="hint-city">Used to help members find providers by area.</p>
            <?php if (!empty($errors['city'])): ?><p class="asp-field-err" id="err-city"><?= e($errors['city']) ?></p><?php endif; ?>
          </div>

          <div>
            <label class="asp-label" for="district">District (Optional)</label>
            <input class="asp-input<?= $fieldErrClass('district') ?>" id="district" name="district" type="text" maxlength="100" autocomplete="address-level3" value="<?= e($form['district']) ?>"<?= $fieldAria('district', 'hint-district') ?>>
            <p class="asp-hint" id="hint-district">Enter the district containing the business.</p>
            <?php if (!empty($errors['district'])): ?><p class="asp-field-err" id="err-district"><?= e($errors['district']) ?></p><?php endif; ?>
          </div>
        </div>
      </fieldset>

      <p id="asp-submit-status" class="asp-sr-only" role="status" aria-live="polite"></p>

      <div class="asp-actions" style="margin-top:1.25rem">
        <button class="asp-btn asp-btn-blue" type="submit">Submit Application</button>
        <a class="asp-btn asp-btn-light" href="index.php">Back to Provider Search</a>
      </div>
    </form>
  </section>
</div>

<script id="asp-subcategories-json" type="application/json"><?= json_encode($subcatsByCat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php
asp_render_public_bottom();
