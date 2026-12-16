<?php
/**
 * One add / edit / activate / delete page for simple website content.
 * gallery.php, announcements.php, faqs.php and videos.php set $page and require this file:
 *
 *   table, file, active (menu key), title, one ('photo'), intro,
 *   main   => the column shown as the item's name
 *   detail => optional column shown under the name
 *   fields => column => [label, type, required, max length, hint]
 *             types: text, textarea, link, video, image, language, section
 *   dates  => true when the table has start_date and end_date
 *
 * Every table also has id, display_order and is_active.
 * The tables belong to database/schema.sql. Until one exists, its page only says so.
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/content_lib.php';
require_admin();

const VIDEO_SECTIONS = [
    'member' => 'Member Tutorials', 'asp' => 'Authorised Service Provider Tutorials', 'vendor' => 'Vendor Tutorials',
    'distributor' => 'Distributor Tutorials', 'discounts' => 'Discount & Service Entry Tutorials',
    'other' => 'Other Website Tutorials',
];

$table = $page['table'];
$file  = $page['file'];
$one   = $page['one'];
$One   = ucfirst($one);
$main  = $page['main'];
$dates = !empty($page['dates']);
$imageField = null;
foreach ($page['fields'] as $f => $def) {
    if ($def[1] === 'image') $imageField = $f;
}

$pageTitle = $page['title'];
$active = $page['active'];

$s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$s->execute([$table]);
if (!$s->fetchColumn()) {
    require __DIR__ . '/layout_top.php';
    echo '<div class="alert alert-info">This page is ready, but its database table <code>' . e($table) . '</code> has not been added yet. '
       . 'It will work as soon as the latest <code>database/schema.sql</code> with this table is imported.</div>';
    require __DIR__ . '/layout_bottom.php';
    exit;
}

$languages = $pdo->query('SELECT code, name FROM languages ORDER BY is_default DESC, id')->fetchAll(PDO::FETCH_KEY_PAIR);
$options = ['language' => ['' => 'All languages'] + $languages, 'section' => VIDEO_SECTIONS];

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$item = null;
if ($id > 0) {
    $s = $pdo->prepare("SELECT * FROM {$table} WHERE id = ?");
    $s->execute([$id]);
    $item = $s->fetch() ?: null;
    if (!$item) {
        flash('error', "{$One} not found.");
        redirect($file);
    }
}
$form = $item ?? array_fill_keys(array_keys($page['fields']), '') + ['display_order' => '10', 'start_date' => null, 'end_date' => null];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action', 'save');
    $name = $item ? mb_strimwidth((string) $item[$main], 0, 80, '…') : '';

    if ($action === 'toggle' && $item) {
        $on = !(int) $item['is_active'];
        $pdo->prepare("UPDATE {$table} SET is_active = ? WHERE id = ?")->execute([(int) $on, $id]);
        admin_audit($pdo, "toggle_{$page['audit']}", $table, $id, $name, ['Active' => $on ? 'No' : 'Yes'], ['Active' => $on ? 'Yes' : 'No']);
        flash('success', "\"{$name}\" " . ($on ? 'activated.' : 'deactivated.'));
        redirect($file);
    }
    if ($action === 'delete' && $item) {
        $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        if ($imageField) {
            delete_uploaded_file($item[$imageField]);
        }
        admin_audit($pdo, "delete_{$page['audit']}", $table, $id, $name);
        flash('success', "\"{$name}\" deleted.");
        redirect($file);
    }

    // ---- save (add or edit)
    foreach ($page['fields'] as $f => [$label, $type, $required, $max]) {
        if ($type === 'image') {
            if (!$item && empty($_FILES[$f]['name'])) $errors[] = "{$label} is required.";
            continue;
        }
        $form[$f] = $v = post($f);
        if ($required && $v === '') $errors[] = "{$label} is required.";
        if (mb_strlen($v) > $max) $errors[] = "{$label}: use {$max} characters or fewer.";
        if ($type === 'link' && !valid_link($v)) $errors[] = "{$label} must be a full http(s) address or a site path starting with /.";
        if ($type === 'video' && $v !== '' && !valid_video_url($v)) $errors[] = "{$label} must be a YouTube link or an https link to an .mp4 file.";
        if (isset($options[$type]) && !isset($options[$type][$v])) $errors[] = "{$label}: choose one from the list.";
    }
    $form['display_order'] = (string) min(100000, max(0, (int) post('display_order')));
    if ($dates) {
        try {
            $form['start_date'] = date_input_to_datetime(post('start_date'), false);
            $form['end_date']   = date_input_to_datetime(post('end_date'), true);
            if ($form['start_date'] && $form['end_date'] && $form['end_date'] < $form['start_date']) $errors[] = 'End date must be after the start date.';
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    $newImage = null;
    if (!$errors && $imageField && !empty($_FILES[$imageField]['name'])) {
        try {
            $newImage = store_uploaded_image($_FILES[$imageField], $page['upload_dir'], 3);
            $form[$imageField] = $newImage;
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $labels = array_map(fn($d) => $d[0], $page['fields']) + ['display_order' => 'Order']
                + ($dates ? ['start_date' => 'Start', 'end_date' => 'End'] : []);
        $cols = array_keys($labels);
        $vals = array_map(fn($c) => $form[$c] === '' ? null : $form[$c], $cols);
        if (!$item) {
            $pdo->prepare("INSERT INTO {$table} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                ->execute($vals);
            admin_audit($pdo, "create_{$page['audit']}", $table, (int) $pdo->lastInsertId(), mb_strimwidth($form[$main], 0, 80, '…'));
            flash('success', "{$One} added.");
        } else {
            [$before, $after] = changed_fields($item, $form, $labels);
            if (!$after) {
                flash('info', 'No changes to save.');
            } else {
                $pdo->prepare("UPDATE {$table} SET " . implode(', ', array_map(fn($c) => "{$c} = ?", $cols)) . ' WHERE id = ?')
                    ->execute([...$vals, $id]);
                if ($newImage) {
                    delete_uploaded_file($item[$imageField]);
                }
                admin_audit($pdo, "update_{$page['audit']}", $table, $id, $name, $before, $after);
                flash('success', "{$One} saved.");
            }
        }
        redirect($file);
    }
}

$rows = $pdo->query("SELECT * FROM {$table} ORDER BY display_order, id DESC")->fetchAll();
$extra = array_filter($page['fields'], fn($d) => in_array($d[1], ['language', 'section'], true));

require __DIR__ . '/layout_top.php';
$val = fn(string $k) => e((string) ($form[$k] ?? ''));
?>
<p class="hint" style="margin-top:-.5rem"><?= e($page['intro']) ?></p>

<div class="table-wrap" style="margin-bottom:1rem">
  <?php if (!$rows): ?>
    <p class="empty">Nothing here yet. Add the first <?= e($one) ?> below.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><?php if ($imageField): ?><th></th><?php endif; ?><th><?= e($page['fields'][$main][0]) ?></th>
      <?php foreach ($extra as $d): ?><th><?= e($d[0]) ?></th><?php endforeach; ?>
      <th>Order</th><?php if ($dates): ?><th>Dates</th><?php endif; ?><th>Website</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        [$k, $label] = schedule_status($r + ['start_date' => null, 'end_date' => null]);
        $short = mb_strimwidth($r[$main], 0, 80, '…'); ?>
      <tr>
        <?php if ($imageField): ?><td data-label=""><img class="thumb" style="width:80px;height:60px" src="<?= e(upload_url($r[$imageField])) ?>" alt="" loading="lazy"></td><?php endif; ?>
        <td data-label="<?= e($page['fields'][$main][0]) ?>" class="col-name"><b><?= e($r[$main]) ?></b>
          <?php if (!empty($page['detail']) && $r[$page['detail']]): ?><span class="sub"><?= e(mb_strimwidth($r[$page['detail']], 0, 110, '…')) ?></span><?php endif; ?>
          <?php if (!empty($r['video_url'])): ?><span class="sub"><a href="<?= e($r['video_url']) ?>" target="_blank" rel="noopener noreferrer">Watch video</a></span><?php endif; ?></td>
        <?php foreach ($extra as $f => $d): ?><td data-label="<?= e($d[0]) ?>"><?= e($options[$d[1]][(string) $r[$f]] ?? $r[$f]) ?></td><?php endforeach; ?>
        <td data-label="Order"><?= (int) $r['display_order'] ?></td>
        <?php if ($dates): ?><td data-label="Dates"><?= e(schedule_text($r)) ?></td><?php endif; ?>
        <td data-label="Website"><span class="badge badge-<?= e($k) ?>"><?= e($label) ?></span></td>
        <td data-label="">
          <div class="actions">
            <a class="btn btn-sm btn-light" href="<?= e($file) ?>?id=<?= (int) $r['id'] ?>#form">Edit</a>
            <form method="post" class="inline"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-sm <?= $r['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $r['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
            <form method="post" class="inline" data-confirm="Delete &quot;<?= e($short) ?>&quot;? This cannot be undone."><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="action" value="delete">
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

<form class="card" id="form" method="post" enctype="multipart/form-data" novalidate>
  <?= csrf_field() ?>
  <?php if ($item): ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>"><?php endif; ?>
  <h2><?= ($item ? 'Edit ' : 'Add ') . e($one) ?></h2>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <div class="form-grid">
    <?php foreach ($page['fields'] as $f => [$label, $type, $required, $max, $hint]): ?>
      <div<?= isset($options[$type]) ? '' : ' class="full"' ?>>
        <label for="<?= e($f) ?>"><?= e($label) ?><?= $required && !($type === 'image' && $item) ? ' <span class="req">*</span>' : '' ?></label>
        <?php if ($type === 'image'): ?>
          <input id="<?= e($f) ?>" name="<?= e($f) ?>" type="file" accept="image/jpeg,image/png,image/webp" data-preview="image-preview">
          <img id="image-preview" alt="Preview" style="max-width:100%;max-height:220px;border-radius:8px;border:1px solid var(--line);margin-top:.4rem" src="<?= e(upload_url($form[$f]) ?? '') ?>" <?= $form[$f] ? '' : 'hidden' ?>>
        <?php elseif ($type === 'textarea'): ?>
          <textarea id="<?= e($f) ?>" name="<?= e($f) ?>" rows="4" maxlength="<?= (int) $max ?>"><?= $val($f) ?></textarea>
        <?php elseif (isset($options[$type])): ?>
          <select id="<?= e($f) ?>" name="<?= e($f) ?>">
            <?php foreach ($options[$type] as $k => $text): ?><option value="<?= e((string) $k) ?>" <?= (string) $form[$f] === (string) $k ? 'selected' : '' ?>><?= e($text) ?></option><?php endforeach; ?>
          </select>
        <?php else: ?>
          <input id="<?= e($f) ?>" name="<?= e($f) ?>" type="text" maxlength="<?= (int) $max ?>" value="<?= $val($f) ?>">
        <?php endif; ?>
        <?php if ($hint): ?><p class="hint"><?= e($hint) ?></p><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($dates): ?>
      <div><label for="start_date">Start date</label>
        <input id="start_date" name="start_date" type="date" value="<?= e(datetime_to_date_input($form['start_date'])) ?>"></div>
      <div><label for="end_date">End date</label>
        <input id="end_date" name="end_date" type="date" value="<?= e(datetime_to_date_input($form['end_date'])) ?>">
        <p class="hint">Leave empty to show with no end date.</p></div>
    <?php endif; ?>
    <div><label for="display_order">Display order</label>
      <input id="display_order" name="display_order" type="number" min="0" value="<?= $val('display_order') ?>">
      <p class="hint">Lower numbers show first.</p></div>
  </div>
  <div class="actions" style="margin-top:1.25rem">
    <button class="btn btn-primary" type="submit"><?= $item ? 'Save changes' : 'Add ' . e($one) ?></button>
    <?php if ($item): ?><a class="btn btn-light" href="<?= e($file) ?>">Cancel</a><?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/layout_bottom.php';
