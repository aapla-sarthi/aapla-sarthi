<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/content_lib.php';
require_admin();

/*
 * Social media links (central `social_links` table).
 * Brief: add platform, original URL, select icon, edit, delete,
 * activate/deactivate, display location, display order.
 * Links open the real social media page directly (no iframe).
 */
const SOCIAL_PLATFORMS = [
    'youtube' => 'YouTube', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn',
    'x' => 'X (Twitter)', 'whatsapp' => 'WhatsApp', 'telegram' => 'Telegram', 'other' => 'Other',
];
const SOCIAL_LOCATIONS = ['footer' => 'Footer', 'header' => 'Header', 'contact' => 'Contact Us page'];
const SOCIAL_LABELS = [
    'platform' => 'Platform', 'url' => 'Link', 'icon_identifier' => 'Icon',
    'display_location' => 'Shown in', 'display_order' => 'Order',
];

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$link = null;
if ($id > 0) {
    $s = $pdo->prepare('SELECT * FROM social_links WHERE id = ?');
    $s->execute([$id]);
    $link = $s->fetch() ?: null;
    if (!$link) {
        flash('error', 'Link not found.');
        redirect('social.php');
    }
}
$form = $link ?? ['platform' => '', 'url' => '', 'icon_identifier' => 'youtube', 'display_location' => 'footer', 'display_order' => '10'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action', 'save');

    if ($action === 'toggle' && $link) {
        $pdo->prepare('UPDATE social_links SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
        admin_audit($pdo, 'toggle_social_link', 'social_links', $id, $link['platform'],
            ['Active' => $link['is_active'] ? 'Yes' : 'No'], ['Active' => $link['is_active'] ? 'No' : 'Yes']);
        flash('success', $link['platform'] . ' link ' . ($link['is_active'] ? 'deactivated.' : 'activated.'));
        redirect('social.php');
    }
    if ($action === 'delete' && $link) {
        $pdo->prepare('DELETE FROM social_links WHERE id = ?')->execute([$id]);
        admin_audit($pdo, 'delete_social_link', 'social_links', $id, $link['platform'] . ' ' . $link['url']);
        flash('success', $link['platform'] . ' link deleted.');
        redirect('social.php');
    }

    // ---- save (add or edit)
    $icon = post('icon_identifier');
    $form['icon_identifier']  = isset(SOCIAL_PLATFORMS[$icon]) ? $icon : 'other';
    $form['platform']         = mb_substr(post('platform'), 0, 50);
    if ($form['platform'] === '' && $form['icon_identifier'] !== 'other') {
        $form['platform'] = SOCIAL_PLATFORMS[$form['icon_identifier']];
    }
    $form['url']              = mb_substr(post('url'), 0, 500);
    $loc = post('display_location');
    $form['display_location'] = isset(SOCIAL_LOCATIONS[$loc]) ? $loc : 'footer';
    $form['display_order']    = (string) max(0, (int) post('display_order'));

    if ($form['platform'] === '') $errors[] = 'Platform name is required.';
    if (!valid_https_url($form['url'])) $errors[] = 'Link must be the full https:// address of the social media page.';

    if (!$errors) {
        $vals = [$form['platform'], $form['url'], $form['icon_identifier'], $form['display_location'], (int) $form['display_order']];
        try {
            if (!$link) {
                $pdo->prepare('INSERT INTO social_links (platform, url, icon_identifier, display_location, display_order) VALUES (?, ?, ?, ?, ?)')
                    ->execute($vals);
                $id = (int) $pdo->lastInsertId();
                admin_audit($pdo, 'create_social_link', 'social_links', $id, $form['platform'] . ' ' . $form['url']);
                flash('success', $form['platform'] . ' link added.');
            } else {
                [$before, $after] = changed_fields($link, $form, SOCIAL_LABELS);
                if (!$after) {
                    flash('info', 'No changes to save.');
                } else {
                    $vals[] = $id;
                    $pdo->prepare('UPDATE social_links SET platform = ?, url = ?, icon_identifier = ?, display_location = ?, display_order = ? WHERE id = ?')
                        ->execute($vals);
                    admin_audit($pdo, 'update_social_link', 'social_links', $id, $link['platform'], $before, $after);
                    flash('success', $form['platform'] . ' link saved.');
                }
            }
            redirect('social.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors[] = 'There is already a ' . $form['platform'] . ' link in the ' . strtolower(SOCIAL_LOCATIONS[$form['display_location']]) . '. Edit that one instead.';
        }
    }
}

$rows = $pdo->query('SELECT * FROM social_links ORDER BY display_location, display_order, platform')->fetchAll();

$pageTitle = 'Social Media Links';
$active = 'social';
require __DIR__ . '/includes/layout_top.php';
$val = fn(string $k) => e((string) ($form[$k] ?? ''));
?>
<p class="hint" style="margin-top:-.5rem">Visitors who click an icon go straight to the real social media page in a new tab.</p>

<div class="table-wrap" style="margin-bottom:1rem">
  <?php if (!$rows): ?>
    <p class="empty">No social media links yet. Add the first one below.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Platform</th><th>Link</th><th>Shown in</th><th>Order</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td data-label="Platform"><b><?= e($r['platform']) ?></b><span class="sub">Icon: <?= e(SOCIAL_PLATFORMS[$r['icon_identifier']] ?? $r['icon_identifier']) ?></span></td>
        <td data-label="Link"><a href="<?= e($r['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($r['url']) ?></a></td>
        <td data-label="Shown in"><?= e(SOCIAL_LOCATIONS[$r['display_location']] ?? (string) $r['display_location']) ?></td>
        <td data-label="Order" class="num"><?= (int) $r['display_order'] ?></td>
        <td data-label="Status"><?= $r['is_active'] ? status_badge('active') : status_badge('inactive') ?></td>
        <td data-label="">
          <div class="actions">
            <a class="btn btn-sm btn-light" href="social.php?id=<?= (int) $r['id'] ?>#form">Edit</a>
            <form method="post" class="inline"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-sm <?= $r['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $r['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
            <form method="post" class="inline" data-confirm="Delete the <?= e($r['platform']) ?> link?"><?= csrf_field() ?>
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

<form class="card" id="form" method="post" novalidate>
  <?= csrf_field() ?>
  <?php if ($link): ?><input type="hidden" name="id" value="<?= (int) $link['id'] ?>"><?php endif; ?>
  <h2><?= $link ? 'Edit link' : 'Add link' ?></h2>
  <?php if ($errors): ?>
    <div class="alert alert-error" role="alert"><ul style="margin:0 0 0 1.1rem;padding:0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <div class="form-grid">
    <div>
      <label for="icon_identifier">Icon</label>
      <select id="icon_identifier" name="icon_identifier">
        <?php foreach (SOCIAL_PLATFORMS as $k => $label): ?>
          <option value="<?= e($k) ?>" <?= $form['icon_identifier'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="platform">Platform name</label>
      <input id="platform" name="platform" type="text" maxlength="50" value="<?= $val('platform') ?>" placeholder="Leave empty to use the icon's name">
    </div>
    <div class="full">
      <label for="url">Link to the page <span class="req">*</span></label>
      <input id="url" name="url" type="url" maxlength="500" required value="<?= $val('url') ?>" placeholder="https://www.youtube.com/@aaplasarthi">
    </div>
    <div>
      <label for="display_location">Shown in</label>
      <select id="display_location" name="display_location">
        <?php foreach (SOCIAL_LOCATIONS as $k => $label): ?>
          <option value="<?= e($k) ?>" <?= $form['display_location'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="display_order">Display order</label>
      <input id="display_order" name="display_order" type="number" min="0" value="<?= $val('display_order') ?>">
    </div>
  </div>
  <div class="actions" style="margin-top:1.25rem">
    <button class="btn btn-primary" type="submit"><?= $link ? 'Save changes' : 'Add link' ?></button>
    <?php if ($link): ?><a class="btn btn-light" href="social.php">Cancel</a><?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/includes/layout_bottom.php';
