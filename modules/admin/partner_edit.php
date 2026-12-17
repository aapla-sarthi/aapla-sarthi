<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/partners_lib.php';
$me = require_admin();

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$p = null;
if ($id > 0) {
    $s = $pdo->prepare('SELECT * FROM service_providers WHERE id = ?');
    $s->execute([$id]);
    $p = $s->fetch();
    if (!$p) {
        flash('error', 'Partner not found.');
        redirect('partners.php');
    }
}
$isNew = $p === null;

$fields = ['business_name', 'category_id', 'subcategory_id', 'contact_person', 'contact_number', 'alternate_number',
           'email', 'address', 'city', 'district', 'pincode', 'map_url', 'discount_text', 'discount_percent',
           'tieup_start', 'tieup_end'];
$form = $p ?? array_fill_keys($fields, '');
if ($isNew) {
    $form['tieup_start'] = date('Y-m-d');
}
$errors = [];
$dups = [];

// ------------------------------------------------------------ POST: save
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($fields as $f) {
        $form[$f] = post($f);
    }
    $form['contact_number'] = preg_replace('/\D/', '', $form['contact_number']);
    $form['alternate_number'] = preg_replace('/\D/', '', $form['alternate_number']);
    $publishNow = $isNew && isset($_POST['publish_now']);

    if ($form['business_name'] === '')  $errors[] = 'Business name is required.';
    if ($form['contact_person'] === '') $errors[] = 'Contact person is required.';
    if (!preg_match('/^[6-9]\d{9}$/', $form['contact_number'])) $errors[] = 'Contact number must be a 10-digit mobile number.';
    if ($form['alternate_number'] !== '' && !preg_match('/^\d{10}$/', $form['alternate_number'])) $errors[] = 'Alternate number must be 10 digits.';
    if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Email address is not valid.';
    if ($form['address'] === '') $errors[] = 'Address is required.';
    if (!preg_match('/^[1-9]\d{5}$/', $form['pincode'])) $errors[] = 'Pincode must be 6 digits.';
    if ($form['map_url'] !== '' && !valid_map_url($form['map_url'])) $errors[] = 'Google Map link must be an https Google Maps link (google.com/maps or maps.app.goo.gl).';
    if ($form['discount_percent'] !== '' && (!is_numeric($form['discount_percent']) || $form['discount_percent'] < 0 || $form['discount_percent'] > 100)) {
        $errors[] = 'Discount % must be between 0 and 100.';
    }
    foreach (['tieup_start', 'tieup_end'] as $d) {
        if ($form[$d] !== '' && !DateTime::createFromFormat('!Y-m-d', $form[$d])) $errors[] = 'Tie-up dates are not valid.';
    }
    if ($form['tieup_start'] !== '' && $form['tieup_end'] !== '' && $form['tieup_end'] < $form['tieup_start']) {
        $errors[] = 'Tie-up end date must be after the start date.';
    }

    // Category / subcategory must exist and belong together.
    $catId = (int) $form['category_id'] ?: null;
    $subId = (int) $form['subcategory_id'] ?: null;
    if ($catId) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM business_categories WHERE id = ?');
        $c->execute([$catId]);
        if (!$c->fetchColumn()) $errors[] = 'Choose a valid category.';
    }
    if ($subId) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM business_categories WHERE id = ? AND parent_id = ?');
        $c->execute([$subId, $catId]);
        if (!$c->fetchColumn()) $errors[] = 'Subcategory does not belong to the chosen category.';
    }

    // Anything that is (or will be) public must be complete.
    $goingPublic = $publishNow || (!$isNew && partner_state($p) === 'approved' && (int) $p['is_published']);
    if (!$errors && $goingPublic && ($missing = partner_missing_fields($form))) {
        $errors[] = 'To show this partner on the website, fill in: ' . implode(', ', $missing) . '.'
                  . ($isNew ? ' Or untick "Approve and publish now" to save it as pending.' : '');
    }

    // Duplicate protection: checked when adding, or when the name, pincode
    // or contact number of an existing partner is changed.
    $keyChanged = $isNew
        || $form['contact_number'] !== $p['contact_number']
        || $form['pincode'] !== $p['pincode']
        || mb_strtolower($form['business_name']) !== mb_strtolower($p['business_name']);
    if (!$errors && $keyChanged) {
        $dups = find_duplicate_partners($pdo, $id, $form['business_name'], $form['pincode'], $form['contact_number']);
        if ($dups && !isset($_POST['not_duplicate'])) {
            $errors[] = 'This tie-up may already exist (same contact number, or same name at the same pincode). '
                      . 'Check the existing record below before saving.';
        }
    }
    $dupNote = !empty($dups) ? ' Saved although similar to #' . implode(', #', array_column($dups, 'id')) . '.' : '';

    $logoPath = $p['logo_path'] ?? null;
    if (!$errors && !empty($_FILES['logo']['name'])) {
        try {
            $logoPath = store_partner_logo($_FILES['logo']);
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }
    if (!$errors && isset($_POST['remove_logo'])) {
        $logoPath = null;
    }

    if (!$errors) {
        $vals = [
            $form['business_name'], $catId, $subId, $form['contact_person'], $form['contact_number'],
            $form['alternate_number'] ?: null, $form['email'] ?: null, $form['address'], $form['city'] ?: null,
            $form['district'] ?: null, $form['pincode'], $form['map_url'] ?: null, $logoPath,
            $form['discount_text'] ?: null, $form['discount_percent'] === '' ? null : $form['discount_percent'],
            $form['tieup_start'] ?: null, $form['tieup_end'] ?: null,
        ];
        $cols = 'business_name, category_id, subcategory_id, contact_person, contact_number, alternate_number, email,
                 address, city, district, pincode, map_url, logo_path, discount_text, discount_percent,
                 tieup_start, tieup_end';

        if ($isNew) {
            $pdo->prepare("INSERT INTO service_providers ({$cols}) VALUES (" . implode(', ', array_fill(0, count($vals), '?')) . ')')
                ->execute($vals);
            $id = (int) $pdo->lastInsertId();
            admin_audit($pdo, 'create_partner', 'service_providers', $id, 'Added by admin: ' . $form['business_name'] . '.' . $dupNote);
            $msg = 'Tie-up saved as pending.';
            if ($publishNow) {
                try {
                    $msg = apply_partner_action($pdo, $me['id'], $id, 'approve');
                } catch (RuntimeException $ex) {
                    $msg = 'Saved, but could not publish: ' . $ex->getMessage();
                }
            }
            flash('success', $msg);
        } else {
            $colList = array_map('trim', explode(',', $cols));
            // Audit trail: record each changed field as old → new.
            $oldRow  = $p + category_names($pdo, $p['category_id'], $p['subcategory_id']);
            $newRow  = array_combine($colList, $vals) + category_names($pdo, $catId, $subId);
            [$before, $after] = changed_fields($oldRow, $newRow, PARTNER_FIELD_LABELS);

            if (!$after) {
                flash('info', 'No changes to save.');
            } else {
                $vals[] = $id;
                $pdo->prepare('UPDATE service_providers SET ' . implode(' = ?, ', $colList) . ' = ? WHERE id = ?')
                    ->execute($vals);
                admin_audit($pdo, 'update_partner', 'service_providers', $id,
                    $p['business_name'] . '.' . $dupNote, $before, $after);
                flash('success', 'Changes saved.');
            }
        }
        redirect('partner_edit.php?id=' . $id);
    }
}

// business_categories tree: group (Healthcare / General Business) > category > subcategory.
$categories = $pdo->query(
    'SELECT c.id, c.name, c.is_active, g.name AS group_name FROM business_categories c
     JOIN business_categories g ON g.id = c.parent_id AND g.parent_id IS NULL
     ORDER BY g.sort_order, c.sort_order, c.name'
)->fetchAll();
$subcats = $pdo->query(
    'SELECT s.id, s.parent_id, s.name, s.is_active FROM business_categories s
     JOIN business_categories c ON c.id = s.parent_id
     JOIN business_categories g ON g.id = c.parent_id AND g.parent_id IS NULL
     ORDER BY s.sort_order, s.name'
)->fetchAll();

$pageTitle = $isNew ? 'Add tie-up partner' : 'Edit: ' . $p['business_name'];
$active = 'partners';
require __DIR__ . '/includes/layout_top.php';

$val = fn(string $k) => e((string) ($form[$k] ?? ''));
?>
<p><a href="partners.php">← All partners</a></p>

<?php if ($errors): ?>
  <div class="alert alert-error" role="alert"><b>Please fix the following:</b>
    <ul style="margin:.4rem 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<?php if ($dups): ?>
  <div class="alert alert-info">
    <b>Existing tie-ups that look similar:</b>
    <ul style="margin:.4rem 0 0 1.1rem;padding:0">
      <?php foreach ($dups as $d): ?>
        <li><a href="partner_edit.php?id=<?= (int) $d['id'] ?>" target="_blank" rel="noopener"><?= e(($d['asp_code'] ?: '#' . $d['id']) . ' – ' . $d['business_name']) ?></a>
          · <?= e(trim(($d['city'] ?? '') . ' ' . $d['pincode'])) ?> · <?= e($d['contact_number']) ?> · <?= e(ucfirst(partner_state($d))) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if (!$isNew):
    $state = partner_state($p);
    [$visKey, $visLabel, $visReason] = partner_visibility($p);
    $returnUrl = 'partner_edit.php?id=' . (int) $p['id']; ?>
<section class="card">
  <div style="display:flex;flex-wrap:wrap;gap:1rem;align-items:center;justify-content:space-between">
    <div>
      <?= $p['asp_code'] ? '<b>' . e($p['asp_code']) . '</b> · ' : '' ?>Status <?= status_badge($state) ?>
      · Website <span class="badge badge-<?= e($visKey) ?>"><?= e($visLabel) ?></span>
      <?php if ($visReason): ?><span class="sub"><?= e($visReason) ?></span><?php endif; ?>
      <span class="sub">Added on <?= e(date('d M Y', strtotime($p['application_date']))) ?></span>
      <?php if ($state === 'rejected' && $p['rejection_reason']): ?><span class="sub">Reason: <?= e($p['rejection_reason']) ?></span><?php endif; ?>
    </div>
    <div class="actions">
      <?php
      $buttons = [];
      foreach (PARTNER_TRANSITIONS as $act => [$from, $sets]) {
          if (in_array($state, $from, true)) $buttons[] = $act;
      }
      if ($state === 'approved') $buttons[] = (int) $p['is_published'] ? 'unpublish' : 'publish';
      $cls = ['approve' => 'btn-ok', 'reactivate' => 'btn-ok', 'publish' => 'btn-ok', 'reject' => 'btn-bad',
              'suspend' => 'btn-bad', 'cancel' => 'btn-bad', 'unpublish' => 'btn-light'];
      $labels = ['cancel' => 'Cancel tie-up', 'unpublish' => 'Hide from website', 'publish' => 'Show on website'];
      foreach ($buttons as $act):
          $danger = in_array($act, ['reject', 'suspend', 'cancel'], true); ?>
        <form method="post" action="partner_action.php" class="inline"<?= $danger ? ' data-confirm="' . e(($labels[$act] ?? ucfirst($act)) . ' – ' . $p['business_name'] . '?') . '"' : '' ?>>
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <input type="hidden" name="action" value="<?= e($act) ?>">
          <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
          <button class="btn btn-sm <?= $cls[$act] ?>" type="submit"><?= e($labels[$act] ?? ucfirst($act)) ?></button>
        </form>
      <?php endforeach; ?>
      <?php if (!in_array($state, ['approved', 'suspended'], true)): ?>
        <form method="post" action="partner_action.php" class="inline" data-confirm="Delete <?= e($p['business_name']) ?>? This cannot be undone.">
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="action" value="delete">
          <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
          <button class="btn btn-sm btn-bad" type="submit">Delete</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<form class="card" method="post" enctype="multipart/form-data" novalidate>
  <?= csrf_field() ?>
  <?php if (!$isNew): ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><?php endif; ?>

  <h2>Business</h2>
  <div class="form-grid">
    <div class="full">
      <label for="business_name">Business name <span class="req">*</span></label>
      <input id="business_name" name="business_name" type="text" maxlength="150" required value="<?= $val('business_name') ?>">
    </div>
    <div>
      <label for="category_id">Category</label>
      <select id="category_id" name="category_id">
        <option value="">— Choose —</option>
        <?php $grp = null; foreach ($categories as $c):
            if ($grp !== $c['group_name']) { if ($grp) echo '</optgroup>'; $grp = $c['group_name']; echo '<optgroup label="' . e($grp) . '">'; } ?>
          <option value="<?= (int) $c['id'] ?>" <?= (int) $form['category_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['is_active'] ? '' : ' (inactive)' ?></option>
        <?php endforeach; if ($grp) echo '</optgroup>'; ?>
      </select>
    </div>
    <div>
      <label for="subcategory_id">Subcategory / speciality</label>
      <select id="subcategory_id" name="subcategory_id">
        <option value="">— None —</option>
        <?php foreach ($subcats as $s): ?>
          <option value="<?= (int) $s['id'] ?>" data-cat="<?= (int) $s['parent_id'] ?>" <?= (int) $form['subcategory_id'] === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['is_active'] ? '' : ' (inactive)' ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="full">
      <label for="logo">Photo / logo</label>
      <input id="logo" name="logo" type="file" accept="image/jpeg,image/png,image/webp" data-preview="logo-preview">
      <p class="hint">JPG, PNG or WEBP, up to 2 MB.</p>
      <?php $logoUrl = partner_logo_url($p['logo_path'] ?? null); ?>
      <img id="logo-preview" class="thumb" style="width:96px;height:96px" alt="Logo preview" src="<?= e($logoUrl ?? '') ?>" <?= $logoUrl ? '' : 'hidden' ?>>
      <?php if ($logoUrl): ?><label class="check"><input type="checkbox" name="remove_logo" value="1"> Remove current logo</label><?php endif; ?>
    </div>
  </div>

  <h2 style="margin-top:1.5rem">Member discount</h2>
  <div class="form-grid">
    <div>
      <label for="discount_text">Discount shown to members</label>
      <input id="discount_text" name="discount_text" type="text" maxlength="255" value="<?= $val('discount_text') ?>" placeholder="e.g. 10% off on consultation">
    </div>
    <div>
      <label for="discount_percent">Discount % (for search and sorting)</label>
      <input id="discount_percent" name="discount_percent" type="number" min="0" max="100" step="0.5" value="<?= $val('discount_percent') ?>">
    </div>
    <div>
      <label for="tieup_start">Tie-up start date</label>
      <input id="tieup_start" name="tieup_start" type="date" value="<?= $val('tieup_start') ?>">
    </div>
    <div>
      <label for="tieup_end">Tie-up end date</label>
      <input id="tieup_end" name="tieup_end" type="date" value="<?= $val('tieup_end') ?>">
      <p class="hint">The listing is hidden from the website automatically after this date.</p>
    </div>
  </div>

  <h2 style="margin-top:1.5rem">Contact</h2>
  <div class="form-grid">
    <div>
      <label for="contact_person">Contact person <span class="req">*</span></label>
      <input id="contact_person" name="contact_person" type="text" maxlength="120" required value="<?= $val('contact_person') ?>">
    </div>
    <div>
      <label for="contact_number">Contact number <span class="req">*</span></label>
      <input id="contact_number" name="contact_number" type="tel" inputmode="numeric" maxlength="10" required value="<?= $val('contact_number') ?>">
    </div>
    <div>
      <label for="alternate_number">Alternate number</label>
      <input id="alternate_number" name="alternate_number" type="tel" inputmode="numeric" maxlength="10" value="<?= $val('alternate_number') ?>">
    </div>
    <div>
      <label for="email">Email</label>
      <input id="email" name="email" type="email" maxlength="150" value="<?= $val('email') ?>">
    </div>
  </div>

  <h2 style="margin-top:1.5rem">Location</h2>
  <div class="form-grid">
    <div class="full">
      <label for="address">Full address <span class="req">*</span></label>
      <textarea id="address" name="address" maxlength="400" required><?= $val('address') ?></textarea>
    </div>
    <div>
      <label for="city">City / area</label>
      <input id="city" name="city" type="text" maxlength="80" value="<?= $val('city') ?>">
    </div>
    <div>
      <label for="district">District</label>
      <input id="district" name="district" type="text" maxlength="80" value="<?= $val('district') ?>">
    </div>
    <div>
      <label for="pincode">Pincode <span class="req">*</span></label>
      <input id="pincode" name="pincode" type="text" inputmode="numeric" maxlength="6" required value="<?= $val('pincode') ?>">
    </div>
    <div>
      <label for="map_url">Google Map link</label>
      <input id="map_url" name="map_url" type="url" maxlength="500" value="<?= $val('map_url') ?>" placeholder="https://maps.app.goo.gl/...">
      <?php if (!empty($form['map_url']) && valid_map_url((string) $form['map_url'])): ?>
        <p class="hint"><a href="<?= $val('map_url') ?>" target="_blank" rel="noopener noreferrer">Open map ↗</a></p>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($isNew): ?>
    <label class="check" style="margin-top:1rem"><input type="checkbox" name="publish_now" value="1" <?= ($_SERVER['REQUEST_METHOD'] !== 'POST' || isset($_POST['publish_now'])) ? 'checked' : '' ?>> Approve and publish on the website now</label>
  <?php endif; ?>

  <?php if ($dups): ?>
    <label class="check" style="margin-top:1rem"><input type="checkbox" name="not_duplicate" value="1" <?= isset($_POST['not_duplicate']) ? 'checked' : '' ?>> This is a different business (for example, another branch). Save anyway.</label>
  <?php endif; ?>

  <div class="actions" style="margin-top:1.25rem">
    <button class="btn btn-primary" type="submit"><?= $isNew ? 'Save tie-up' : 'Save changes' ?></button>
    <a class="btn btn-light" href="partners.php">Cancel</a>
  </div>
</form>
<?php require __DIR__ . '/includes/layout_bottom.php';
