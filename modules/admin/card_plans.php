<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/card_plans_lib.php';
$me = require_admin();

/*
 * Card plans: price, renewal price, name, text and benefits in each language,
 * open or closed for new registrations. The two card types are fixed by the database.
 */
const PLAN_TEXT_FIELDS = [
    'name'        => ['Card name', 100],
    'savings'     => ['Possible savings', 100],
    'description' => ['Short description', 400],
    'benefits'    => ['Benefits (one on each line)', 3000],
];

$languages = $pdo->query('SELECT code, name FROM languages ORDER BY is_default DESC, id')->fetchAll(PDO::FETCH_KEY_PAIR);
$languages = ['en' => $languages['en'] ?? 'English'] + $languages;   // English first: it fills in for the others

$type = get('card');
$editing = isset(CARD_PLANS[$type]);
$errors = [];

if ($editing) {
    $plan = card_plan_load($pdo, $type);
    $label = CARD_PLANS[$type]['label'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $new = ['price' => post('price'), 'renewal_price' => post('renewal_price'), 'active' => isset($_POST['active']), 'text' => []];

        foreach (['price' => 'Registration price', 'renewal_price' => 'Renewal price'] as $k => $name) {
            if ($new[$k] === '' && $k === 'renewal_price') {
                continue;
            }
            if (!is_numeric($new[$k]) || $new[$k] < 1 || $new[$k] > 100000) {
                $errors[] = "{$name}: enter an amount from 1 to 1,00,000 rupees.";
            } else {
                $new[$k] = number_format((float) $new[$k], 2, '.', '');
            }
        }
        foreach ($languages as $code => $langName) {
            $in = is_array($_POST['text'][$code] ?? null) ? $_POST['text'][$code] : [];
            foreach (PLAN_TEXT_FIELDS as $f => [$fieldLabel, $max]) {
                $v = is_string($in[$f] ?? null) ? trim($in[$f]) : '';
                if (mb_strlen($v) > $max) {
                    $errors[] = "{$langName}, {$fieldLabel}: use {$max} characters or fewer.";
                }
                $new['text'][$code][$f] = $f === 'benefits'
                    ? array_values(array_filter(array_map('trim', preg_split('/\R/u', $v)), fn($l) => $l !== ''))
                    : $v;
            }
        }
        if ($new['text']['en']['name'] === '') $errors[] = 'English card name is required.';
        if (!$new['text']['en']['benefits']) $errors[] = 'Enter at least one benefit in English.';

        if (!$errors) {
            // For the activity log: every field on one level, with the language in its name.
            $flat = function (array $p) use ($languages): array {
                $out = ['Price' => $p['price'], 'Renewal price' => $p['renewal_price'], 'Open for registration' => $p['active'] ? 'Yes' : 'No'];
                foreach ($languages as $code => $langName) {
                    foreach (PLAN_TEXT_FIELDS as $f => [$fieldLabel]) {
                        $v = $p['text'][$code][$f] ?? '';
                        $out["{$langName}: {$fieldLabel}"] = is_array($v) ? implode(' | ', $v) : $v;
                    }
                }
                return $out;
            };
            $old = $flat($plan);
            [$before, $after] = changed_fields($old, $flat($new), array_combine(array_keys($old), array_keys($old)));
            if (!$after) {
                flash('info', 'No changes to save.');
            } else {
                $up = $pdo->prepare(
                    'INSERT INTO website_settings (setting_key, setting_value, setting_group, value_type, is_public, updated_by)
                     VALUES (?, ?, ?, ?, 1, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
                );
                $pdo->beginTransaction();
                $up->execute(["{$type}_card_amount", $new['price'], 'payments', 'decimal', $me['id']]);
                $up->execute(["{$type}_card_renewal_amount", $new['renewal_price'], 'payments', 'decimal', $me['id']]);
                $up->execute(["card_plan.{$type}", json_encode(['active' => $new['active'], 'text' => $new['text']], JSON_UNESCAPED_UNICODE),
                              'cards', 'json', $me['id']]);
                admin_audit($pdo, 'update_card_plan', 'website_settings', "card_plan.{$type}", $label, $before, $after);
                $pdo->commit();
                flash('success', "{$label} saved.");
            }
            redirect('card_plans.php');
        }
        $plan = $new;
    }
}

$pageTitle = $editing ? "Edit {$label}" : 'Card Plans';
$active = 'card_plans';
require __DIR__ . '/includes/layout_top.php';

if (!$editing): ?>
<p class="hint" style="margin-top:-.5rem">Prices, names and benefits of the paid cards. A new price applies to new registrations; payments already made do not change.</p>
<div class="table-wrap">
  <table class="stack">
    <thead><tr><th>Card</th><th>Price</th><th>Renewal price</th><th>Benefits</th><th>New registrations</th><th></th></tr></thead>
    <tbody>
    <?php foreach (CARD_PLANS as $t => $_): $p = card_plan_load($pdo, $t); $en = $p['text']['en']; ?>
      <tr>
        <td data-label="Card" class="col-name"><b><?= e($en['name']) ?></b><span class="sub"><?= e($en['description']) ?></span></td>
        <td data-label="Price">₹<?= e($p['price']) ?></td>
        <td data-label="Renewal price"><?= $p['renewal_price'] !== '' ? '₹' . e($p['renewal_price']) : 'Same as price' ?></td>
        <td data-label="Benefits"><?= count($en['benefits']) ?></td>
        <td data-label="New registrations"><span class="badge badge-<?= $p['active'] ? 'live' : 'hidden' ?>"><?= $p['active'] ? 'Open' : 'Closed' ?></span></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="card_plans.php?card=<?= e($t) ?>">Edit</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php else: ?>
<p><a href="card_plans.php">← All card plans</a></p>
<form method="post" novalidate>
  <?= csrf_field() ?>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <section class="card">
    <h2>Price</h2>
    <div class="form-grid">
      <div>
        <label for="price">Registration price (₹) <span class="req">*</span></label>
        <input id="price" name="price" type="number" min="1" step="0.01" required value="<?= e($plan['price']) ?>">
      </div>
      <div>
        <label for="renewal_price">Renewal price (₹)</label>
        <input id="renewal_price" name="renewal_price" type="number" min="1" step="0.01" value="<?= e($plan['renewal_price']) ?>">
        <p class="hint">Leave empty to use the registration price.</p>
      </div>
      <div class="full">
        <label class="check"><input type="checkbox" name="active" value="1" <?= $plan['active'] ? 'checked' : '' ?>> Open for new registrations</label>
      </div>
    </div>
  </section>
  <?php foreach ($languages as $code => $langName): $t = $plan['text'][$code] ?? []; ?>
  <section class="card">
    <h2><?= e($langName) ?></h2>
    <?php if ($code !== 'en'): ?><p class="hint">Anything left empty is shown in English.</p><?php endif; ?>
    <div class="form-grid">
      <?php foreach (PLAN_TEXT_FIELDS as $f => [$fieldLabel, $max]):
          $fid = "{$f}_{$code}";
          $v = $t[$f] ?? '';
          $v = is_array($v) ? implode("\n", $v) : $v;
          $long = in_array($f, ['description', 'benefits'], true);
          $req = $code === 'en' && in_array($f, ['name', 'benefits'], true); ?>
        <div<?= $long ? ' class="full"' : '' ?>>
          <label for="<?= e($fid) ?>"><?= e($fieldLabel) ?><?= $req ? ' <span class="req">*</span>' : '' ?></label>
          <?php if ($long): ?>
            <textarea id="<?= e($fid) ?>" name="text[<?= e($code) ?>][<?= e($f) ?>]" lang="<?= e($code) ?>" rows="<?= $f === 'benefits' ? 6 : 3 ?>" maxlength="<?= $max ?>"><?= e($v) ?></textarea>
          <?php else: ?>
            <input id="<?= e($fid) ?>" name="text[<?= e($code) ?>][<?= e($f) ?>]" lang="<?= e($code) ?>" type="text" maxlength="<?= $max ?>" value="<?= e($v) ?>">
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <div class="actions">
    <button class="btn btn-primary" type="submit">Save changes</button>
    <a class="btn btn-light" href="card_plans.php">Cancel</a>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
