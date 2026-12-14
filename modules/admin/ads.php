<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/content_lib.php';
require_admin();

/*
 * Central Advertising Management (advertisements, advertisement_locations,
 * advertisement_location_map). Brief: upload image, title, description, link,
 * choose one or more display locations, order, sliding interval, start/end
 * dates, activate/deactivate, edit, delete, preview before publishing, clicks.
 */
const AD_LABELS = [
    'title' => 'Title', 'description' => 'Description', 'destination_url' => 'Link',
    'display_order' => 'Order', 'sliding_interval_seconds' => 'Slide interval (s)',
    'start_date' => 'Start', 'end_date' => 'End', 'image_path' => 'Image', 'locations' => 'Shown on',
];

$locations = $pdo->query('SELECT id, code, name FROM advertisement_locations WHERE is_active = 1 ORDER BY id')->fetchAll();
$locationNames = array_column($locations, 'name', 'id');

/** Location IDs an ad is shown on. */
function ad_location_ids(PDO $pdo, int $adId): array
{
    $s = $pdo->prepare('SELECT location_id FROM advertisement_location_map WHERE advertisement_id = ? AND is_active = 1');
    $s->execute([$adId]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$ad = null;
if ($id > 0) {
    $s = $pdo->prepare('SELECT * FROM advertisements WHERE id = ?');
    $s->execute([$id]);
    $ad = $s->fetch() ?: null;
    if (!$ad) {
        flash('error', 'Advertisement not found.');
        redirect('ads.php');
    }
}
$form = $ad ?? ['title' => '', 'description' => '', 'destination_url' => '', 'display_order' => '10',
                'sliding_interval_seconds' => '5', 'start_date' => null, 'end_date' => null, 'image_path' => null, 'is_active' => 0];
$selected = $ad ? ad_location_ids($pdo, $id) : [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action', 'save');

    if ($action === 'toggle' && $ad) {
        if (!$ad['is_active'] && !ad_location_ids($pdo, $id)) {
            flash('error', 'Choose at least one display location before activating.');
            redirect('ads.php?id=' . $id . '#form');
        }
        $pdo->prepare('UPDATE advertisements SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
        admin_audit($pdo, 'toggle_advertisement', 'advertisements', $id, $ad['title'],
            ['Active' => $ad['is_active'] ? 'Yes' : 'No'], ['Active' => $ad['is_active'] ? 'No' : 'Yes']);
        flash('success', 'Advertisement "' . $ad['title'] . '" ' . ($ad['is_active'] ? 'deactivated.' : 'activated.'));
        redirect(post('return') === 'edit' ? 'ads.php?id=' . $id . '#form' : 'ads.php');
    }
    if ($action === 'delete' && $ad) {
        // advertisement_location_map rows are removed by ON DELETE CASCADE.
        $pdo->prepare('DELETE FROM advertisements WHERE id = ?')->execute([$id]);
        delete_uploaded_file($ad['image_path']);
        admin_audit($pdo, 'delete_advertisement', 'advertisements', $id, $ad['title']);
        flash('success', 'Advertisement "' . $ad['title'] . '" deleted.');
        redirect('ads.php');
    }

    // ---- save (add or edit)
    $form['title']                    = mb_substr(post('title'), 0, 200);
    $form['description']              = post('description');
    $form['destination_url']          = mb_substr(post('destination_url'), 0, 500);
    $form['display_order']            = (string) max(0, (int) post('display_order'));
    $form['sliding_interval_seconds'] = (string) (int) post('sliding_interval_seconds');
    $picked = array_map('intval', (array) ($_POST['locations'] ?? []));
    $selected = array_values(array_intersect($picked, array_map('intval', array_keys($locationNames))));
    try {
        $form['start_date'] = date_input_to_datetime(post('start_date'), false);
        $form['end_date']   = date_input_to_datetime(post('end_date'), true);
    } catch (RuntimeException $ex) {
        $errors[] = $ex->getMessage();
    }

    if ($form['title'] === '') $errors[] = 'Title is required.';
    if (!valid_link($form['destination_url'])) $errors[] = 'Link must be a full http(s) address or a site path starting with /.';
    if ((int) $form['sliding_interval_seconds'] < 1 || (int) $form['sliding_interval_seconds'] > 60) $errors[] = 'Slide interval must be 1 to 60 seconds.';
    if (!$selected) $errors[] = 'Choose at least one display location.';
    if ($form['start_date'] && $form['end_date'] && $form['end_date'] < $form['start_date']) $errors[] = 'End date must be after the start date.';
    if (!$ad && empty($_FILES['image']['name'])) $errors[] = 'Upload the advertisement image.';

    $newImage = null;
    if (!$errors && !empty($_FILES['image']['name'])) {
        try {
            $newImage = store_uploaded_image($_FILES['image'], 'ads', 3);
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $image = $newImage ?? $ad['image_path'];
        $vals = [$form['title'], $form['description'] ?: null, $form['destination_url'] ?: null, (int) $form['display_order'],
                 (int) $form['sliding_interval_seconds'], $form['start_date'], $form['end_date'], $image];
        $names = fn(array $ids) => implode(', ', array_map(fn($i) => $locationNames[$i] ?? "#{$i}", $ids));

        $pdo->beginTransaction();
        if (!$ad) {
            // New ads start inactive so they can be previewed before publishing.
            $pdo->prepare('INSERT INTO advertisements (title, description, destination_url, display_order, sliding_interval_seconds,
                           start_date, end_date, image_path, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)')->execute($vals);
            $id = (int) $pdo->lastInsertId();
            $changed = true;
            admin_audit($pdo, 'create_advertisement', 'advertisements', $id, $form['title'] . ' — shown on: ' . $names($selected));
        } else {
            $oldIds = ad_location_ids($pdo, $id);
            sort($oldIds);
            sort($selected);
            [$before, $after] = changed_fields(
                $ad + ['locations' => $names($oldIds)],
                ['image_path' => $image, 'locations' => $names($selected)] + $form,
                AD_LABELS
            );
            $changed = (bool) $after;
            if ($changed) {
                $vals[] = $id;
                $pdo->prepare('UPDATE advertisements SET title = ?, description = ?, destination_url = ?, display_order = ?,
                               sliding_interval_seconds = ?, start_date = ?, end_date = ?, image_path = ? WHERE id = ?')->execute($vals);
                admin_audit($pdo, 'update_advertisement', 'advertisements', $id, $ad['title'], $before, $after);
            }
        }
        if ($changed) {
            $pdo->prepare('DELETE FROM advertisement_location_map WHERE advertisement_id = ?')->execute([$id]);
            $ins = $pdo->prepare('INSERT INTO advertisement_location_map (advertisement_id, location_id, display_order) VALUES (?, ?, ?)');
            foreach ($selected as $locId) {
                $ins->execute([$id, $locId, (int) $form['display_order']]);
            }
        }
        $pdo->commit();
        if ($newImage && $ad) {
            delete_uploaded_file($ad['image_path']);
        }
        flash($changed ? 'success' : 'info', !$ad ? 'Advertisement saved as inactive. Check the preview, then activate it.'
                                                 : ($changed ? 'Advertisement saved.' : 'No changes to save.'));
        redirect('ads.php?id=' . $id . '#form');
    }
}

$rows = $pdo->query(
    'SELECT a.*, (SELECT GROUP_CONCAT(l.name ORDER BY l.id SEPARATOR ", ")
                  FROM advertisement_location_map m JOIN advertisement_locations l ON l.id = m.location_id
                  WHERE m.advertisement_id = a.id AND m.is_active = 1) AS location_names
     FROM advertisements a ORDER BY a.display_order, a.id DESC'
)->fetchAll();

$pageTitle = 'Advertisements';
$active = 'ads';
require __DIR__ . '/includes/layout_top.php';
$val = fn(string $k) => e((string) ($form[$k] ?? ''));
?>
<p class="hint" style="margin-top:-.5rem">One advertisement can show on several pages. It appears automatically on every location you choose, while it is active and inside its dates. Ads never replace form fields or payment buttons; Team A places the slider on each page.</p>

<div class="actions" style="margin-bottom:.75rem"><a class="btn btn-primary" href="ads.php#form">+ Add advertisement</a></div>

<div class="table-wrap" style="margin-bottom:1rem">
  <?php if (!$rows): ?>
    <p class="empty">No advertisements yet.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th></th><th>Advertisement</th><th>Shown on</th><th>Order</th><th>Dates</th><th>Clicks</th><th>Website</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$k, $label] = schedule_status($r); ?>
      <tr>
        <td data-label=""><img class="thumb" style="width:80px;height:48px" src="<?= e(upload_url($r['image_path'])) ?>" alt=""></td>
        <td data-label="Advertisement" class="col-name"><b><?= e($r['title']) ?></b>
          <?php if ($r['destination_url']): ?><span class="sub"><?= e($r['destination_url']) ?></span><?php endif; ?>
          <span class="sub">Slides every <?= (int) $r['sliding_interval_seconds'] ?> s</span></td>
        <td data-label="Shown on"><?= e($r['location_names'] ?? '—') ?></td>
        <td data-label="Order" class="num"><?= (int) $r['display_order'] ?></td>
        <td data-label="Dates"><?= e(schedule_text($r)) ?></td>
        <td data-label="Clicks" class="num"><?= (int) $r['click_count'] ?></td>
        <td data-label="Website"><span class="badge badge-<?= e($k) ?>"><?= e($label) ?></span></td>
        <td data-label="">
          <div class="actions">
            <a class="btn btn-sm btn-light" href="ads.php?id=<?= (int) $r['id'] ?>#form">Edit</a>
            <form method="post" class="inline"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-sm <?= $r['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $r['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
            <form method="post" class="inline" data-confirm="Delete advertisement &quot;<?= e($r['title']) ?>&quot;? This cannot be undone."><?= csrf_field() ?>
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

<?php if ($ad): [$k, $label] = schedule_status($ad); ?>
<section class="card" id="preview">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap">
    <h2 style="margin:0">Preview</h2>
    <div class="actions">
      <span class="badge badge-<?= e($k) ?>"><?= e($label) ?></span>
      <form method="post" class="inline"><?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $ad['id'] ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="return" value="edit">
        <button class="btn btn-sm <?= $ad['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $ad['is_active'] ? 'Deactivate' : 'Activate (publish)' ?></button>
      </form>
    </div>
  </div>
  <div class="ad-preview">
    <img src="<?= e(upload_url($ad['image_path'])) ?>" alt="<?= e($ad['title']) ?>">
    <div class="ad-preview-text">
      <b><?= e($ad['title']) ?></b>
      <?php if ($ad['description']): ?><p><?= nl2br(e($ad['description'])) ?></p><?php endif; ?>
      <?php if ($ad['destination_url']): ?><span class="sub">Opens: <?= e($ad['destination_url']) ?></span><?php endif; ?>
    </div>
  </div>
  <p class="hint">Shown on: <?= e(implode(', ', array_map(fn($i) => $locationNames[$i] ?? "#{$i}", ad_location_ids($pdo, (int) $ad['id']))) ?: '—') ?> · slides every <?= (int) $ad['sliding_interval_seconds'] ?> s · <?= e(schedule_text($ad)) ?></p>
</section>
<?php endif; ?>

<form class="card" id="form" method="post" enctype="multipart/form-data" novalidate>
  <?= csrf_field() ?>
  <?php if ($ad): ?><input type="hidden" name="id" value="<?= (int) $ad['id'] ?>"><?php endif; ?>
  <h2><?= $ad ? 'Edit advertisement' : 'Add advertisement' ?></h2>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <div class="form-grid">
    <div class="full">
      <label for="image">Advertisement image <?= $ad ? '' : '<span class="req">*</span>' ?></label>
      <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" data-preview="image-preview">
      <p class="hint">JPG, PNG or WEBP, up to 3 MB.</p>
      <img id="image-preview" alt="Advertisement image" style="max-width:100%;max-height:200px;border-radius:8px;border:1px solid var(--line)" src="<?= e(upload_url($form['image_path']) ?? '') ?>" <?= $form['image_path'] ? '' : 'hidden' ?>>
    </div>
    <div class="full">
      <label for="title">Title <span class="req">*</span></label>
      <input id="title" name="title" type="text" maxlength="200" required value="<?= $val('title') ?>">
    </div>
    <div class="full">
      <label for="description">Description</label>
      <textarea id="description" name="description"><?= $val('description') ?></textarea>
    </div>
    <div class="full">
      <label for="destination_url">Link (opens when the ad is clicked)</label>
      <input id="destination_url" name="destination_url" type="text" maxlength="500" value="<?= $val('destination_url') ?>" placeholder="https://... or /modules/cards/">
    </div>
    <fieldset class="full" style="border:1px solid var(--line);border-radius:8px;margin-top:.7rem">
      <legend style="font-weight:600;font-size:.85rem;padding:0 .3rem">Show on these pages <span class="req">*</span></legend>
      <div class="check-grid">
        <?php foreach ($locations as $l): ?>
          <label class="check"><input type="checkbox" name="locations[]" value="<?= (int) $l['id'] ?>" <?= in_array((int) $l['id'], $selected, true) ? 'checked' : '' ?>> <?= e($l['name']) ?></label>
        <?php endforeach; ?>
      </div>
    </fieldset>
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
    <div>
      <label for="sliding_interval_seconds">Slide interval (seconds)</label>
      <input id="sliding_interval_seconds" name="sliding_interval_seconds" type="number" min="1" max="60" value="<?= $val('sliding_interval_seconds') ?>">
    </div>
  </div>
  <div class="actions" style="margin-top:1.25rem">
    <button class="btn btn-primary" type="submit"><?= $ad ? 'Save changes' : 'Save and preview' ?></button>
    <?php if ($ad): ?><a class="btn btn-light" href="ads.php">Cancel</a><?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/includes/layout_bottom.php';
