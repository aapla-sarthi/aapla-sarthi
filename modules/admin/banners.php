<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/content_lib.php';
require_admin();

/*
 * Home page main banner slider (central `banners` table).
 * Brief: upload image, title, description, button + link, display order,
 * start/end dates, activate/deactivate, edit, delete.
 */
const BANNER_LABELS = [
    'title' => 'Title', 'description' => 'Description', 'button_text' => 'Button text',
    'destination_url' => 'Button link', 'display_order' => 'Order', 'start_date' => 'Start',
    'end_date' => 'End', 'image_path' => 'Image',
];

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$b = null;
if ($id > 0) {
    $s = $pdo->prepare('SELECT * FROM banners WHERE id = ?');
    $s->execute([$id]);
    $b = $s->fetch() ?: null;
    if (!$b) {
        flash('error', 'Banner not found.');
        redirect('banners.php');
    }
}
$form = $b ?? ['title' => '', 'description' => '', 'button_text' => '', 'destination_url' => '',
               'display_order' => '10', 'start_date' => null, 'end_date' => null, 'image_path' => null, 'is_active' => 1];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action', 'save');

    if ($action === 'toggle' && $b) {
        $pdo->prepare('UPDATE banners SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
        admin_audit($pdo, 'toggle_banner', 'banners', $id, $b['title'],
            ['Active' => $b['is_active'] ? 'Yes' : 'No'], ['Active' => $b['is_active'] ? 'No' : 'Yes']);
        flash('success', 'Banner "' . $b['title'] . '" ' . ($b['is_active'] ? 'deactivated.' : 'activated.'));
        redirect('banners.php');
    }
    if ($action === 'delete' && $b) {
        $pdo->prepare('DELETE FROM banners WHERE id = ?')->execute([$id]);
        delete_uploaded_file($b['image_path']);
        admin_audit($pdo, 'delete_banner', 'banners', $id, $b['title']);
        flash('success', 'Banner "' . $b['title'] . '" deleted.');
        redirect('banners.php');
    }

    // ---- save (add or edit)
    $form['title']           = mb_substr(post('title'), 0, 200);
    $form['description']     = post('description');
    $form['button_text']     = mb_substr(post('button_text'), 0, 100);
    $form['destination_url'] = mb_substr(post('destination_url'), 0, 500);
    $form['display_order']   = (string) max(0, (int) post('display_order'));
    try {
        $form['start_date'] = date_input_to_datetime(post('start_date'), false);
        $form['end_date']   = date_input_to_datetime(post('end_date'), true);
    } catch (RuntimeException $ex) {
        $errors[] = $ex->getMessage();
    }

    if ($form['title'] === '') $errors[] = 'Title is required.';
    if (!valid_link($form['destination_url'])) $errors[] = 'Button link must be a full http(s) address or a site path starting with /.';
    if ($form['button_text'] !== '' && $form['destination_url'] === '') $errors[] = 'Add a link for the button.';
    if ($form['start_date'] && $form['end_date'] && $form['end_date'] < $form['start_date']) $errors[] = 'End date must be after the start date.';
    if (!$b && empty($_FILES['image']['name'])) $errors[] = 'Upload the banner image.';

    $newImage = null;
    if (!$errors && !empty($_FILES['image']['name'])) {
        try {
            $newImage = store_uploaded_image($_FILES['image'], 'banners', 3);
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $image = $newImage ?? $b['image_path'];
        $vals = [$form['title'], $form['description'] ?: null, $form['button_text'] ?: null, $form['destination_url'] ?: null,
                 (int) $form['display_order'], $form['start_date'], $form['end_date'], $image];
        if (!$b) {
            $pdo->prepare('INSERT INTO banners (title, description, button_text, destination_url, display_order, start_date, end_date, image_path)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute($vals);
            $id = (int) $pdo->lastInsertId();
            admin_audit($pdo, 'create_banner', 'banners', $id, $form['title']);
            flash('success', 'Banner added.');
        } else {
            [$before, $after] = changed_fields($b, ['image_path' => $image] + $form, BANNER_LABELS);
            if (!$after) {
                flash('info', 'No changes to save.');
            } else {
                $vals[] = $id;
                $pdo->prepare('UPDATE banners SET title = ?, description = ?, button_text = ?, destination_url = ?, display_order = ?,
                               start_date = ?, end_date = ?, image_path = ? WHERE id = ?')->execute($vals);
                if ($newImage) {
                    delete_uploaded_file($b['image_path']);
                }
                admin_audit($pdo, 'update_banner', 'banners', $id, $b['title'], $before, $after);
                flash('success', 'Banner saved.');
            }
        }
        redirect('banners.php');
    }
}

$rows = $pdo->query('SELECT * FROM banners ORDER BY display_order, id DESC')->fetchAll();

$pageTitle = 'Home Banners';
$active = 'banners';
require __DIR__ . '/includes/layout_top.php';
$val = fn(string $k) => e((string) ($form[$k] ?? ''));
?>
<p class="hint" style="margin-top:-.5rem">Banners rotate in the main slider on the home page. A banner shows only when it is active and inside its dates.</p>

<div class="table-wrap" style="margin-bottom:1rem">
  <?php if (!$rows): ?>
    <p class="empty">No banners yet. Add the first one below.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th></th><th>Banner</th><th>Button</th><th>Order</th><th>Dates</th><th>Website</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$k, $label] = schedule_status($r); ?>
      <tr>
        <td data-label=""><img class="thumb" style="width:96px;height:48px" src="<?= e(upload_url($r['image_path'])) ?>" alt=""></td>
        <td data-label="Banner" class="col-name"><b><?= e($r['title']) ?></b><?php if ($r['description']): ?><span class="sub"><?= e(mb_strimwidth($r['description'], 0, 90, '…')) ?></span><?php endif; ?></td>
        <td data-label="Button"><?= $r['button_text'] ? e($r['button_text']) . '<span class="sub">' . e($r['destination_url']) . '</span>' : '—' ?></td>
        <td data-label="Order" class="num"><?= (int) $r['display_order'] ?></td>
        <td data-label="Dates"><?= e(schedule_text($r)) ?></td>
        <td data-label="Website"><span class="badge badge-<?= e($k) ?>"><?= e($label) ?></span></td>
        <td data-label="">
          <div class="actions">
            <a class="btn btn-sm btn-light" href="banners.php?id=<?= (int) $r['id'] ?>#form">Edit</a>
            <form method="post" class="inline"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-sm <?= $r['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $r['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
            <form method="post" class="inline" data-confirm="Delete banner &quot;<?= e($r['title']) ?>&quot;? This cannot be undone."><?= csrf_field() ?>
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
  <?php if ($b): ?><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><?php endif; ?>
  <h2><?= $b ? 'Edit banner' : 'Add banner' ?></h2>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <div class="form-grid">
    <div class="full">
      <label for="image">Banner image <?= $b ? '' : '<span class="req">*</span>' ?></label>
      <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" data-preview="image-preview">
      <p class="hint">JPG, PNG or WEBP, up to 3 MB. A wide image works best (for example 1600 × 600).</p>
      <img id="image-preview" alt="Banner preview" style="max-width:100%;max-height:220px;border-radius:8px;border:1px solid var(--line)" src="<?= e(upload_url($form['image_path']) ?? '') ?>" <?= $form['image_path'] ? '' : 'hidden' ?>>
    </div>
    <div class="full">
      <label for="title">Title <span class="req">*</span></label>
      <input id="title" name="title" type="text" maxlength="200" required value="<?= $val('title') ?>">
    </div>
    <div class="full">
      <label for="description">Description</label>
      <textarea id="description" name="description"><?= $val('description') ?></textarea>
    </div>
    <div>
      <label for="button_text">Button text</label>
      <input id="button_text" name="button_text" type="text" maxlength="100" value="<?= $val('button_text') ?>" placeholder="e.g. Register now">
    </div>
    <div>
      <label for="destination_url">Button link</label>
      <input id="destination_url" name="destination_url" type="text" maxlength="500" value="<?= $val('destination_url') ?>" placeholder="https://... or /modules/cards/">
    </div>
    <div>
      <label for="start_date">Start date</label>
      <input id="start_date" name="start_date" type="date" value="<?= e(datetime_to_date_input($form['start_date'])) ?>">
    </div>
    <div>
      <label for="end_date">End date</label>
      <input id="end_date" name="end_date" type="date" value="<?= e(datetime_to_date_input($form['end_date'])) ?>">
      <p class="hint">Leave empty to show with no end date.</p>
    </div>
    <div>
      <label for="display_order">Display order</label>
      <input id="display_order" name="display_order" type="number" min="0" value="<?= $val('display_order') ?>">
      <p class="hint">Lower numbers show first.</p>
    </div>
  </div>
  <div class="actions" style="margin-top:1.25rem">
    <button class="btn btn-primary" type="submit"><?= $b ? 'Save changes' : 'Add banner' ?></button>
    <?php if ($b): ?><a class="btn btn-light" href="banners.php">Cancel</a><?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/includes/layout_bottom.php';
