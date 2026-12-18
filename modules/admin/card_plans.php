<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/card_plans_lib.php';
$me = require_admin();

/*
 * Card Plans: add, edit, close (no new sign-ups) and delete the paid membership plans.
 * Each plan has a name and texts per language, a card series (card number letter), price,
 * renewal price, activation and validity, and the partner categories where it gives discounts.
 */
const PLAN_TEXT_FIELDS = [
    'name'        => ['Plan name', 100],
    'savings'     => ['Possible savings', 100],
    'description' => ['Short description', 400],
    'benefits'    => ['Benefits (one on each line)', 3000],
];

$pageTitle = 'Card Plans';
$active = 'card_plans';

if (!card_plans_ready($pdo)) {
    require __DIR__ . '/includes/layout_top.php';
    echo '<div class="alert alert-info">This page is ready, but its database tables <code>card_plans</code> and <code>card_plan_categories</code> '
       . 'have not been added yet. It will work as soon as the latest <code>database/schema.sql</code> and <code>seed.sql</code> are imported.</div>';
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

$languages = $pdo->query('SELECT code, name FROM languages ORDER BY is_default DESC, id')->fetchAll(PDO::FETCH_KEY_PAIR);
$languages = ['en' => $languages['en'] ?? 'English'] + $languages;   // English first: it fills in for the others
$categories = $pdo->query(
    "SELECT c.id, c.name, g.name AS group_name, c.is_active
     FROM business_categories c JOIN business_categories g ON g.id = c.parent_id AND g.parent_id IS NULL
     ORDER BY g.sort_order, c.sort_order, c.name"
)->fetchAll();
$series = $pdo->query('SELECT card_type, MIN(card_prefix) FROM card_plans GROUP BY card_type ORDER BY MIN(display_order)')->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($pdo->query('SELECT DISTINCT card_type FROM member_cards')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $series[$t] ??= strtoupper($t[0]);
}

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$plan = null;
if ($id > 0) {
    $s = $pdo->prepare(CARD_PLAN_SELECT . ' WHERE p.id = ?');
    $s->execute([$id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        flash('error', 'Plan not found.');
        redirect('card_plans.php');
    }
    $plan = card_plan_from_row($row, 'en');
}
$editing = $plan !== null || get('new') === '1' || $_SERVER['REQUEST_METHOD'] === 'POST';

/** Every field on one level, for the activity log. */
$flat = function (array $p) use ($languages, $categories): array {
    $catNames = array_column($categories, 'name', 'id');
    $out = [
        'Series' => $p['card_type'] . ' (' . $p['card_prefix'] . ')', 'Price' => $p['price'], 'Renewal price' => $p['renewal_raw'] ?? '',
        'Activation days' => (string) $p['activation_days'], 'Validity months' => (string) $p['validity_months'],
        'Categories' => $p['all_categories'] ? 'All' : implode(', ', array_map(fn($c) => $catNames[$c] ?? "#{$c}", $p['category_ids'])),
        'Order' => (string) $p['display_order'], 'Open for registration' => $p['active'] ? 'Yes' : 'No',
    ];
    foreach ($languages as $code => $langName) {
        foreach (PLAN_TEXT_FIELDS as $f => [$label]) {
            $v = $p['texts'][$code][$f] ?? '';
            $out["{$langName}: {$label}"] = is_array($v) ? implode(' | ', $v) : (string) $v;
        }
    }
    return $out;
};

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action', 'save');

    if (in_array($action, ['toggle', 'delete'], true) && $plan) {
        if ($action === 'toggle') {
            $pdo->prepare('UPDATE card_plans SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
            admin_audit($pdo, 'toggle_card_plan', 'card_plans', $id, $plan['name'],
                ['Open for registration' => $plan['active'] ? 'Yes' : 'No'], ['Open for registration' => $plan['active'] ? 'No' : 'Yes']);
            flash('success', $plan['name'] . ($plan['active'] ? ' is closed for new registrations.' : ' is open for registrations.'));
        } else {
            $pdo->prepare('DELETE FROM card_plans WHERE id = ?')->execute([$id]);
            admin_audit($pdo, 'delete_card_plan', 'card_plans', $id, "{$plan['name']} ({$plan['plan_key']}), price {$plan['price']}");
            flash('success', $plan['name'] . ' deleted. Members who already have this card keep it.');
        }
        redirect('card_plans.php');
    }

    // ---- save (add or edit)
    $new = [
        'texts' => [], 'price' => post('price'), 'renewal_raw' => post('renewal_price'),
        'activation_days' => post('activation_days', '30'), 'validity_months' => post('validity_months', '12'),
        'display_order' => (string) min(100000, max(0, (int) post('display_order'))), 'active' => isset($_POST['active']),
        'all_categories' => isset($_POST['all_categories']),
        'category_ids' => array_values(array_intersect(array_map('intval', (array) ($_POST['categories'] ?? [])), array_map('intval', array_column($categories, 'id')))),
    ];
    foreach ($languages as $code => $langName) {
        $in = is_array($_POST['text'][$code] ?? null) ? $_POST['text'][$code] : [];
        foreach (PLAN_TEXT_FIELDS as $f => [$label, $max]) {
            $v = is_string($in[$f] ?? null) ? trim($in[$f]) : '';
            if (mb_strlen($v) > $max) $errors[] = "{$langName}, {$label}: use {$max} characters or fewer.";
            $new['texts'][$code][$f] = $f === 'benefits'
                ? array_values(array_filter(array_map('trim', preg_split('/\R/u', $v)), fn($l) => $l !== ''))
                : $v;
        }
    }
    $name = $new['texts']['en']['name'];
    if ($name === '') $errors[] = 'English plan name is required.';
    if (!$new['texts']['en']['benefits']) $errors[] = 'Enter at least one benefit in English.';
    if (!is_numeric($new['price']) || $new['price'] < 1 || $new['price'] > 100000) {
        $errors[] = 'Price: enter an amount from 1 to 1,00,000 rupees.';
    } else {
        $new['price'] = number_format((float) $new['price'], 2, '.', '');
    }
    if ($new['renewal_raw'] !== '') {
        if (!is_numeric($new['renewal_raw']) || $new['renewal_raw'] < 1 || $new['renewal_raw'] > 100000) {
            $errors[] = 'Renewal price: enter an amount from 1 to 1,00,000 rupees, or leave it empty.';
        } else {
            $new['renewal_raw'] = number_format((float) $new['renewal_raw'], 2, '.', '');
        }
    }
    if (!ctype_digit($new['activation_days']) || $new['activation_days'] > 365) $errors[] = 'Activation: enter 0 to 365 days.';
    if (!ctype_digit($new['validity_months']) || $new['validity_months'] < 1 || $new['validity_months'] > 120) $errors[] = 'Validity: enter 1 to 120 months.';
    if (!$new['all_categories'] && !$new['category_ids']) $errors[] = 'Choose the partner categories where this card gives discounts, or tick "All categories".';

    // Card series: an existing one, or a new one with its own letter.
    $seriesChoice = post('series');
    if ($seriesChoice === '__new') {
        $new['card_type'] = strtolower(post('new_series'));
        $new['card_prefix'] = strtoupper(post('new_prefix'));
        if (!preg_match('/^[a-z][a-z0-9_]{1,19}$/', $new['card_type'])) $errors[] = 'New series name: 2 to 20 small letters, numbers or _, starting with a letter (for example platinum).';
        if (!preg_match('/^[A-Z]{1,5}$/', $new['card_prefix'])) $errors[] = 'New series letter: 1 to 5 capital letters (for example P).';
        if (isset($series[$new['card_type']])) $errors[] = 'That series already exists. Choose it from the list.';
        if (in_array($new['card_prefix'], $series, true)) $errors[] = 'That card number letter is already used by another series.';
    } elseif (isset($series[$seriesChoice])) {
        $new['card_type'] = $seriesChoice;
        $new['card_prefix'] = $series[$seriesChoice];
    } else {
        $errors[] = 'Choose the card series.';
        $new['card_type'] = $plan['card_type'] ?? '';
        $new['card_prefix'] = $plan['card_prefix'] ?? '';
    }

    if (!$errors) {
        $texts = json_encode($new['texts'], JSON_UNESCAPED_UNICODE);
        $vals = [$new['card_type'], $new['card_prefix'], $name, $texts, $new['price'], $new['renewal_raw'] ?: null,
                 (int) $new['activation_days'], (int) $new['validity_months'], (int) $new['all_categories'], (int) $new['display_order'], (int) $new['active']];
        $pdo->beginTransaction();
        if (!$plan) {
            // The key other modules store with a registration: made from the name, never changed afterwards.
            $base = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_') ?: 'plan';
            $key = substr($base, 0, 40);
            for ($n = 2; $pdo->query('SELECT COUNT(*) FROM card_plans WHERE plan_key = ' . $pdo->quote($key))->fetchColumn(); $n++) {
                $key = substr($base, 0, 40) . '_' . $n;
            }
            $pdo->prepare('INSERT INTO card_plans (card_type, card_prefix, name, texts, price, renewal_price, activation_days, validity_months,
                           all_categories, display_order, is_active, plan_key) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$vals, $key]);
            $id = (int) $pdo->lastInsertId();
            $before = []; $after = ['Plan' => "{$name} ({$key})"];
        } else {
            $pdo->prepare('UPDATE card_plans SET card_type = ?, card_prefix = ?, name = ?, texts = ?, price = ?, renewal_price = ?, activation_days = ?,
                           validity_months = ?, all_categories = ?, display_order = ?, is_active = ? WHERE id = ?')->execute([...$vals, $id]);
            $old = $plan + ['renewal_raw' => (string) ($row['renewal_price'] ?? '')];
            $o = $flat($old); $n2 = $flat($new);
            [$before, $after] = changed_fields($o, $n2, array_combine(array_keys($o), array_keys($o)));
        }
        $pdo->prepare('DELETE FROM card_plan_categories WHERE plan_id = ?')->execute([$id]);
        if (!$new['all_categories']) {
            $ins = $pdo->prepare('INSERT INTO card_plan_categories (plan_id, category_id) VALUES (?, ?)');
            foreach ($new['category_ids'] as $c) {
                $ins->execute([$id, $c]);
            }
        }
        if ($plan && !$after) {
            $pdo->commit();
            flash('info', 'No changes to save.');
        } else {
            admin_audit($pdo, $plan ? 'update_card_plan' : 'create_card_plan', 'card_plans', $id, $name, $before ?: null, $after);
            $pdo->commit();
            flash('success', $plan ? "{$name} saved." : "{$name} added.");
        }
        redirect('card_plans.php');
    }
    $plan = ($plan ?? []) + $new;
    $plan = array_replace($plan, $new);
}

$rows = card_plan_list($pdo, 'en', true);
$pageTitle = $editing ? ($id ? 'Edit ' . ($plan['name'] ?? 'plan') : 'Add a card plan') : 'Card Plans';
require __DIR__ . '/includes/layout_top.php';

if (!$editing): ?>
<p class="hint" style="margin-top:-.5rem">The paid membership cards. A new price applies to new registrations; payments already made do not change.
  Closing a plan stops new registrations; members who have it keep their card.</p>
<p><a class="btn btn-primary" href="card_plans.php?new=1">+ Add a card plan</a></p>
<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No card plans yet.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Plan</th><th>Series</th><th>Price</th><th>Renewal</th><th>Valid for</th><th>Partner categories</th><th>Order</th><th>Registration</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $p): ?>
      <tr>
        <td data-label="Plan" class="col-name"><b><?= e($p['name']) ?></b><span class="sub"><?= e($p['description']) ?></span></td>
        <td data-label="Series"><?= e(ucfirst($p['card_type'])) ?> (<?= e($p['card_prefix']) ?>…)</td>
        <td data-label="Price">₹<?= e($p['price']) ?></td>
        <td data-label="Renewal">₹<?= e($p['renewal_price']) ?></td>
        <td data-label="Valid for"><?= (int) $p['validity_months'] ?> months, from <?= (int) $p['activation_days'] ?> days after registration</td>
        <td data-label="Partner categories"><?= $p['all_categories'] ? 'All' : e(implode(', ', $p['category_names']) ?: '—') ?></td>
        <td data-label="Order"><?= (int) $p['display_order'] ?></td>
        <td data-label="Registration"><span class="badge badge-<?= $p['active'] ? 'live' : 'hidden' ?>"><?= $p['active'] ? 'Open' : 'Closed' ?></span></td>
        <td data-label="">
          <div class="actions">
            <a class="btn btn-sm btn-light" href="card_plans.php?id=<?= (int) $p['id'] ?>">Edit</a>
            <form method="post" class="inline"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-sm <?= $p['active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $p['active'] ? 'Close' : 'Open' ?></button>
            </form>
            <form method="post" class="inline" data-confirm="Delete <?= e($p['name']) ?>? Members who already have it keep their card, but it cannot be bought again. Closing it is usually better."><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="action" value="delete">
              <button class="btn btn-sm btn-bad" type="submit">Delete</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php else:
    $p = $plan ?? [];
    $val = fn(string $k, string $d = '') => e((string) ($p[$k] ?? $d));
    $chosenSeries = post('series') ?: ($p['card_type'] ?? array_key_first($series));
    $catSet = $p['category_ids'] ?? [];
?>
<p><a href="card_plans.php">← All card plans</a></p>
<form method="post" novalidate>
  <?= csrf_field() ?>
  <?php if ($id): ?><input type="hidden" name="id" value="<?= (int) $id ?>"><?php endif; ?>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <section class="card">
    <h2>Price and validity</h2>
    <div class="form-grid">
      <div><label for="price">Price (₹) <span class="req">*</span></label>
        <input id="price" name="price" type="number" min="1" step="0.01" required value="<?= $val('price') ?>"></div>
      <div><label for="renewal_price">Renewal price (₹)</label>
        <input id="renewal_price" name="renewal_price" type="number" min="1" step="0.01" value="<?= e((string) ($p['renewal_raw'] ?? (isset($row) ? ($row['renewal_price'] ?? '') : ''))) ?>">
        <p class="hint">Leave empty to use the price.</p></div>
      <div><label for="activation_days">Card starts after (days)</label>
        <input id="activation_days" name="activation_days" type="number" min="0" max="365" value="<?= $val('activation_days', '30') ?>"></div>
      <div><label for="validity_months">Valid for (months)</label>
        <input id="validity_months" name="validity_months" type="number" min="1" max="120" value="<?= $val('validity_months', '12') ?>">
        <p class="hint">Expiry = start date + these months − 1 day.</p></div>
      <div><label for="display_order">Display order</label>
        <input id="display_order" name="display_order" type="number" min="0" value="<?= $val('display_order', '10') ?>">
        <p class="hint">Lower numbers show first.</p></div>
      <div><label class="check" style="margin-top:1.9rem"><input type="checkbox" name="active" value="1" <?= ($p['active'] ?? true) ? 'checked' : '' ?>> Open for new registrations</label></div>
    </div>
  </section>

  <section class="card">
    <h2>Card series</h2>
    <p class="hint">Every card number starts with its series letter, for example H for Health. Plans of the same series share it.</p>
    <div class="form-grid">
      <div><label for="series">Series</label>
        <select id="series" name="series" data-new-series-toggle>
          <?php foreach ($series as $t => $prefix): ?>
            <option value="<?= e($t) ?>" <?= $chosenSeries === $t ? 'selected' : '' ?>><?= e(ucfirst($t)) ?> – card numbers start with <?= e($prefix) ?></option>
          <?php endforeach; ?>
          <option value="__new" <?= $chosenSeries === '__new' ? 'selected' : '' ?>>+ New series…</option>
        </select></div>
    </div>
    <div data-new-series <?= $chosenSeries === '__new' ? '' : 'hidden' ?>>
      <div class="form-grid">
        <div><label for="new_series">New series name</label>
          <input id="new_series" name="new_series" type="text" maxlength="20" value="<?= e(post('new_series')) ?>" placeholder="for example platinum"></div>
        <div><label for="new_prefix">Card number letter</label>
          <input id="new_prefix" name="new_prefix" type="text" maxlength="5" value="<?= e(post('new_prefix')) ?>" placeholder="for example P"></div>
      </div>
      <p class="hint">Cards of a new series can be sold once the registration module supports it.</p>
    </div>
  </section>

  <section class="card">
    <h2>Where the card gives discounts</h2>
    <label class="check"><input type="checkbox" name="all_categories" value="1" <?= !empty($p['all_categories']) ? 'checked' : '' ?>> All categories, including ones added later</label>
    <?php $grp = null; foreach ($categories as $c):
        if ($grp !== $c['group_name']): if ($grp !== null) echo '</div>'; $grp = $c['group_name']; ?>
          <h3 style="margin:1rem 0 .4rem;font-size:1rem"><?= e($grp) ?></h3><div class="form-grid">
        <?php endif; ?>
        <label class="check"><input type="checkbox" name="categories[]" value="<?= (int) $c['id'] ?>" <?= in_array((int) $c['id'], $catSet, true) ? 'checked' : '' ?>>
          <?= e($c['name']) ?><?= $c['is_active'] ? '' : ' (inactive)' ?></label>
    <?php endforeach; if ($grp !== null) echo '</div>'; ?>
    <p class="hint">Categories are managed on the <a href="categories.php">Categories</a> page.</p>
  </section>

  <?php foreach ($languages as $code => $langName): $t = $p['texts'][$code] ?? []; ?>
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
            <textarea id="<?= e($fid) ?>" name="text[<?= e($code) ?>][<?= e($f) ?>]" lang="<?= e($code) ?>" rows="<?= $f === 'benefits' ? 5 : 3 ?>" maxlength="<?= $max ?>"><?= e($v) ?></textarea>
          <?php else: ?>
            <input id="<?= e($fid) ?>" name="text[<?= e($code) ?>][<?= e($f) ?>]" lang="<?= e($code) ?>" type="text" maxlength="<?= $max ?>" value="<?= e($v) ?>">
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>

  <div class="actions">
    <button class="btn btn-primary" type="submit"><?= $id ? 'Save changes' : 'Add plan' ?></button>
    <a class="btn btn-light" href="card_plans.php">Cancel</a>
    <?php if ($id): ?><span class="hint" style="margin:0">Plan code: <code><?= $val('plan_key') ?></code> (used by other modules, does not change)</span><?php endif; ?>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
