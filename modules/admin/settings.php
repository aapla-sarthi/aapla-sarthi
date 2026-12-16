<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/content_lib.php';
require_once PROJECT_ROOT . '/config/mail.php';
$me = require_admin();

/*
 * Website Settings (central `website_settings` table).
 * Brief 13-J: company information, logo, contact details, email settings,
 * SMTP and payment gateway configuration, footer, maintenance settings.
 * Passwords and secret keys (SMTP password, gateway keys) are NOT stored here:
 * they stay in the server's .env file (see config/mail.php).
 */

// key => [group, label, input type, value_type, is_public, default, hint]
const SETTINGS = [
    'site_name'          => ['company', 'Company name', 'text', 'string', true, 'Aapla Sarthi', ''],
    'site_name_marathi'  => ['company', 'Company name in Marathi', 'text', 'string', true, 'आपला सारथी', 'Shown on the right of the header.'],
    'tagline'            => ['company', 'Tagline', 'text', 'string', true, 'One Card, Multiple Benefits', ''],
    'tagline_secondary'  => ['company', 'Second tagline', 'text', 'string', true, 'Har Kadam Aapke Saath', ''],
    'logo_path'          => ['company', 'Logo', 'image', 'string', true, '', 'JPG, PNG or WEBP, up to 2 MB.'],

    'contact_phone'      => ['contact', 'Phone number', 'tel', 'string', true, '', ''],
    'contact_whatsapp'   => ['contact', 'WhatsApp number', 'tel', 'string', true, '', ''],
    'contact_email'      => ['contact', 'Public email', 'email', 'string', true, '', ''],
    'contact_address'    => ['contact', 'Office address', 'textarea', 'text', true, '', ''],

    'notify_member_email'=> ['email', 'Member registration & card notifications go to', 'email', 'string', false, 'aaplasarthi@gmail.com', ''],
    'asp_support_email'  => ['email', 'Authorised Service Provider applications go to', 'email', 'string', false, 'support.aaplasarthi@gmail.com', ''],
    'admin_email'        => ['email', 'Vendor applications and important admin alerts go to', 'email', 'string', false, 'aaplasarthi@gmail.com', ''],

    'payment_gateway_name' => ['payments', 'Payment gateway', 'text', 'string', false, '', 'For example Razorpay. Its keys are kept in the server .env file.'],
    'payment_mode'         => ['payments', 'Payment mode', 'mode', 'string', false, 'test', 'Use Test until the gateway is verified.'],
    'health_card_amount'   => ['payments', 'Health Card registration amount (₹)', 'money', 'decimal', true, '120.00', ''],
    'gold_card_amount'     => ['payments', 'Gold Card registration amount (₹)', 'money', 'decimal', true, '200.00', ''],
    'health_card_renewal_amount' => ['payments', 'Health Card renewal amount (₹)', 'money', 'decimal', true, '', ''],
    'gold_card_renewal_amount'   => ['payments', 'Gold Card renewal amount (₹)', 'money', 'decimal', true, '', ''],

    'footer_text'        => ['footer', 'Footer text', 'textarea', 'text', true, '', ''],
    'copyright_text'     => ['footer', 'Copyright line', 'text', 'string', true, '© Aapla Sarthi. All rights reserved.', ''],
    'terms_version'      => ['footer', 'Terms & Conditions version', 'text', 'string', false, '', 'Change this when the client publishes new Terms & Conditions.'],

    'maintenance_mode'    => ['maintenance', 'Maintenance mode', 'boolean', 'boolean', true, '0', 'When on, the public website shows the message below instead of its pages.'],
    'maintenance_message' => ['maintenance', 'Maintenance message', 'textarea', 'text', true, 'Aapla Sarthi website is under maintenance. Please check back soon.', ''],
];
const SETTING_GROUPS = [
    'company' => 'Company information', 'contact' => 'Contact details', 'email' => 'Email notifications',
    'payments' => 'Payments & card amounts', 'footer' => 'Footer & legal', 'maintenance' => 'Maintenance',
];
// Fixed by the database (CHECK constraint / trigger), shown read-only.
const SETTINGS_READ_ONLY = [
    'card_activation_days' => 'Card activation after registration (days)',
    'health_card_prefix'   => 'Health Card ID prefix',
    'gold_card_prefix'     => 'Gold Card ID prefix',
];

$stored = $pdo->query('SELECT setting_key, setting_value FROM website_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$values = [];
foreach (SETTINGS as $key => $def) {
    $values[$key] = array_key_exists($key, $stored) ? (string) $stored[$key] : $def[5];
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $new = $values;
    foreach (SETTINGS as $key => [$group, $label, $type]) {
        if ($type === 'image') {
            continue;
        }
        $v = $type === 'boolean' ? (isset($_POST[$key]) ? '1' : '0') : post($key);
        switch ($type) {
            case 'email':
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $errors[] = "{$label}: not a valid email address.";
                break;
            case 'tel':
                $v = preg_replace('/[^\d+]/', '', $v);
                if ($v !== '' && !preg_match('/^(\+91)?[6-9]\d{9}$/', $v)) $errors[] = "{$label}: enter a 10-digit mobile number.";
                break;
            case 'money':
                if ($v !== '' && (!is_numeric($v) || $v < 0 || $v > 1000000)) $errors[] = "{$label}: enter an amount in rupees.";
                if ($v !== '' && is_numeric($v)) $v = number_format((float) $v, 2, '.', '');
                break;
            case 'mode':
                if (!in_array($v, ['test', 'live'], true)) $v = 'test';
                break;
        }
        $new[$key] = mb_substr($v, 0, 2000);
    }
    foreach (['site_name', 'notify_member_email', 'asp_support_email', 'admin_email'] as $required) {
        if ($new[$required] === '') $errors[] = SETTINGS[$required][1] . ' is required.';
    }

    $newLogo = null;
    if (!$errors && !empty($_FILES['logo_path']['name'])) {
        try {
            $newLogo = store_uploaded_image($_FILES['logo_path'], 'site');
            $new['logo_path'] = $newLogo;
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }
    if (!$errors && isset($_POST['remove_logo']) && !$newLogo) {
        $new['logo_path'] = '';
    }

    if (!$errors) {
        $labels = array_map(fn($d) => $d[1], SETTINGS);
        [$before, $after] = changed_fields($values, $new, $labels);
        // Defaults not yet in the table are saved too, so the public site can read them.
        $notStored = array_diff_key(SETTINGS, $stored);
        if (!$after && !$notStored) {
            flash('info', 'No changes to save.');
        } else {
            $up = $pdo->prepare(
                'INSERT INTO website_settings (setting_key, setting_value, setting_group, value_type, is_public, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = VALUES(setting_group),
                   value_type = VALUES(value_type), is_public = VALUES(is_public), updated_by = VALUES(updated_by)'
            );
            $pdo->beginTransaction();
            foreach (SETTINGS as $key => [$group, , , $valueType, $isPublic]) {
                if ($new[$key] !== $values[$key] || !array_key_exists($key, $stored)) {
                    $up->execute([$key, $new[$key], $group, $valueType, $isPublic ? 1 : 0, $me['id']]);
                }
            }
            if ($after) {
                admin_audit($pdo, 'update_settings', 'website_settings', null, null, $before, $after);
            }
            $pdo->commit();
            if ($values['logo_path'] !== $new['logo_path']) {
                delete_uploaded_file($values['logo_path']);
            }
            flash('success', 'Settings saved.');
        }
        redirect('settings.php');
    }
    $values = $new;
}

$mail = mail_config();

$pageTitle = 'Website Settings';
$active = 'settings';
require __DIR__ . '/includes/layout_top.php';
?>
<?php if ($errors): ?>
  <div class="alert alert-error" role="alert"><b>Please fix the following:</b>
    <ul style="margin:.4rem 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" novalidate>
  <?= csrf_field() ?>
  <?php foreach (SETTING_GROUPS as $group => $groupLabel): ?>
  <section class="card" id="<?= e($group) ?>">
    <h2><?= e($groupLabel) ?></h2>
    <div class="form-grid">
    <?php foreach (SETTINGS as $key => [$g, $label, $type, , , , $hint]):
        if ($g !== $group) continue;
        $v = $values[$key];
        $full = in_array($type, ['textarea', 'image', 'boolean'], true) ? ' class="full"' : ''; ?>
      <div<?= $full ?>>
        <?php if ($type === 'boolean'): ?>
          <label class="check" style="margin-top:.7rem"><input type="checkbox" id="<?= e($key) ?>" name="<?= e($key) ?>" value="1" <?= $v === '1' ? 'checked' : '' ?>> <?= e($label) ?></label>
        <?php else: ?>
          <label for="<?= e($key) ?>"><?= e($label) ?></label>
          <?php if ($type === 'textarea'): ?>
            <textarea id="<?= e($key) ?>" name="<?= e($key) ?>" maxlength="2000"><?= e($v) ?></textarea>
          <?php elseif ($type === 'image'): ?>
            <input id="<?= e($key) ?>" name="<?= e($key) ?>" type="file" accept="image/jpeg,image/png,image/webp" data-preview="<?= e($key) ?>-preview">
            <img id="<?= e($key) ?>-preview" class="thumb" style="width:96px;height:96px;object-fit:contain;margin-top:.4rem" alt="Logo" src="<?= e(upload_url($v) ?? '') ?>" <?= $v ? '' : 'hidden' ?>>
            <?php if ($v): ?><label class="check"><input type="checkbox" name="remove_logo" value="1"> Remove current logo</label><?php endif; ?>
          <?php elseif ($type === 'mode'): ?>
            <select id="<?= e($key) ?>" name="<?= e($key) ?>">
              <option value="test" <?= $v === 'test' ? 'selected' : '' ?>>Test</option>
              <option value="live" <?= $v === 'live' ? 'selected' : '' ?>>Live</option>
            </select>
          <?php else: ?>
            <input id="<?= e($key) ?>" name="<?= e($key) ?>" maxlength="2000" value="<?= e($v) ?>"
              type="<?= $type === 'money' ? 'number' : ($type === 'tel' ? 'tel' : ($type === 'email' ? 'email' : 'text')) ?>"
              <?= $type === 'money' ? 'min="0" step="0.01"' : '' ?>>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($hint): ?><p class="hint"><?= e($hint) ?></p><?php endif; ?>
      </div>
    <?php endforeach; ?>
    </div>

    <?php if ($group === 'email'): ?>
      <p class="hint">To change what the emails say, open <a href="emails.php">Email Templates</a>.</p>
      <h3 style="margin:1.25rem 0 .25rem;font-size:1rem">Email server (SMTP)</h3>
      <p class="hint">Set in the server's <code>.env</code> file (MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS). The password is never shown or saved here.</p>
      <dl class="kv">
        <dt>Status</dt><dd><?= is_mail_configured() ? status_badge('active') : '<span class="badge badge-pending">Not set up</span>' ?></dd>
        <dt>Server</dt><dd><?= e($mail['host'] ?: '—') ?><?= $mail['port'] ? ':' . (int) $mail['port'] : '' ?> (<?= e($mail['encryption']) ?>)</dd>
        <dt>Sends from</dt><dd><?= e($mail['from']['address'] ?: '—') ?> <?= $mail['from']['name'] ? '(' . e($mail['from']['name']) . ')' : '' ?></dd>
        <dt>Password</dt><dd><?= $mail['password'] !== '' ? 'Set' : 'Not set' ?></dd>
      </dl>
    <?php endif; ?>

    <?php if ($group === 'payments'): ?>
      <h3 style="margin:1.25rem 0 .25rem;font-size:1rem">Fixed by the database</h3>
      <dl class="kv">
        <?php foreach (SETTINGS_READ_ONLY as $key => $label): ?>
          <dt><?= e($label) ?></dt><dd><?= e($stored[$key] ?? '—') ?></dd>
        <?php endforeach; ?>
      </dl>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

  <div class="actions" style="position:sticky;bottom:0;background:var(--bg);padding:.75rem 0">
    <button class="btn btn-primary" type="submit">Save settings</button>
  </div>
</form>
<?php require __DIR__ . '/includes/layout_bottom.php';
