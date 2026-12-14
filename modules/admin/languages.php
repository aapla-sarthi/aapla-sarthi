<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();

/*
 * Language Management (central `languages` and `translations` tables).
 * Brief 13-I: manage website content in English, Marathi and Hindi wherever
 * multilingual content is implemented. Each piece of text has a key
 * (e.g. home.hero.title) and one value per language.
 */
const KEY_PATTERN = '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/';
const PAGE_SIZE_KEYS = 25;

$languages = $pdo->query('SELECT * FROM languages ORDER BY is_default DESC, id')->fetchAll();
$langById = array_column($languages, null, 'id');

/** Current values of one key: [language_id => value]. */
function key_values(PDO $pdo, string $key): array
{
    $s = $pdo->prepare('SELECT language_id, translation_value FROM translations WHERE translation_key = ?');
    $s->execute([$key]);
    return array_map('strval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $back = 'languages.php' . (post('return') !== '' && preg_match('/^\?[\w=&%.+-]*$/', post('return')) ? post('return') : '');

    try {
        switch ($action) {
            case 'toggle_language':
                $lang = $langById[(int) post('id')] ?? throw new RuntimeException('Language not found.');
                if ($lang['is_default'] && $lang['is_active']) {
                    throw new RuntimeException('The default language cannot be turned off. Make another language the default first.');
                }
                $pdo->prepare('UPDATE languages SET is_active = NOT is_active WHERE id = ?')->execute([$lang['id']]);
                admin_audit($pdo, 'toggle_language', 'languages', $lang['id'], $lang['name'],
                    ['Active' => $lang['is_active'] ? 'Yes' : 'No'], ['Active' => $lang['is_active'] ? 'No' : 'Yes']);
                flash('success', $lang['name'] . ($lang['is_active'] ? ' turned off.' : ' turned on.'));
                break;

            case 'default_language':
                $lang = $langById[(int) post('id')] ?? throw new RuntimeException('Language not found.');
                if (!$lang['is_active']) {
                    throw new RuntimeException('Turn ' . $lang['name'] . ' on before making it the default.');
                }
                $old = array_values(array_filter($languages, fn($l) => $l['is_default']))[0]['name'] ?? '';
                $pdo->prepare('UPDATE languages SET is_default = (id = ?)')->execute([$lang['id']]);
                admin_audit($pdo, 'default_language', 'languages', $lang['id'], null, ['Default language' => $old], ['Default language' => $lang['name']]);
                flash('success', $lang['name'] . ' is now the default language.');
                break;

            case 'save_key':
            case 'add_key':
                $key = strtolower(post('key'));
                if (!preg_match(KEY_PATTERN, $key) || strlen($key) > 150) {
                    throw new RuntimeException('Key must use lowercase letters, numbers and . _ - (for example home.hero.title).');
                }
                $old = key_values($pdo, $key);
                if ($action === 'add_key' && $old) {
                    throw new RuntimeException("The key {$key} already exists. Search for it and edit it instead.");
                }
                $new = [];
                foreach ($languages as $l) {
                    $new[$l['id']] = trim((string) ($_POST['value'][$l['id']] ?? ($old[$l['id']] ?? '')));
                }
                if (!array_filter($new, fn($v) => $v !== '')) {
                    throw new RuntimeException('Enter the text in at least one language.');
                }
                $label = fn(array $vals) => array_combine(
                    array_map(fn($id) => $langById[$id]['name'], array_keys($vals)), array_values($vals));
                [$before, $after] = changed_fields($label($old + array_fill_keys(array_keys($new), '')), $label($new),
                    array_combine(array_column($languages, 'name'), array_column($languages, 'name')));
                if (!$after) {
                    flash('info', 'No changes to save.');
                    break;
                }
                $up = $pdo->prepare('INSERT INTO translations (language_id, translation_key, translation_value) VALUES (?, ?, ?)
                                     ON DUPLICATE KEY UPDATE translation_value = VALUES(translation_value)');
                $del = $pdo->prepare('DELETE FROM translations WHERE language_id = ? AND translation_key = ?');
                $pdo->beginTransaction();
                foreach ($new as $langId => $value) {
                    $value === '' ? $del->execute([$langId, $key]) : $up->execute([$langId, $key, $value]);
                }
                admin_audit($pdo, $action === 'add_key' ? 'create_translation' : 'update_translation', 'translations', $key, null, $before, $after);
                $pdo->commit();
                flash('success', "Text {$key} saved.");
                break;

            case 'delete_key':
                $key = strtolower(post('key'));
                $old = key_values($pdo, $key);
                if (!$old) {
                    throw new RuntimeException('Key not found.');
                }
                $pdo->prepare('DELETE FROM translations WHERE translation_key = ?')->execute([$key]);
                $named = [];
                foreach ($old as $langId => $v) {
                    $named[$langById[$langId]['name'] ?? $langId] = $v;
                }
                admin_audit($pdo, 'delete_translation', 'translations', $key, null, $named, null);
                flash('success', "Text {$key} deleted.");
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (RuntimeException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $ex->getMessage());
    }
    redirect($back);
}

// ------------------------------------------------------------ list keys
$q       = get('q');
$missing = (int) get('missing');   // language id with no text
$where   = [];
$params  = [];
if ($q !== '') {
    $where[] = 'translation_key IN (SELECT translation_key FROM translations WHERE translation_key LIKE ? OR translation_value LIKE ?)';
    array_push($params, "%{$q}%", "%{$q}%");
}
if (isset($langById[$missing])) {
    $where[] = 'translation_key NOT IN (SELECT translation_key FROM translations WHERE language_id = ?)';
    $params[] = $missing;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(DISTINCT translation_key) FROM translations {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'), PAGE_SIZE_KEYS);

$k = $pdo->prepare("SELECT DISTINCT translation_key FROM translations {$whereSql} ORDER BY translation_key LIMIT " . PAGE_SIZE_KEYS . " OFFSET {$offset}");
$k->execute($params);
$keys = $k->fetchAll(PDO::FETCH_COLUMN);

$values = [];
if ($keys) {
    $in = implode(',', array_fill(0, count($keys), '?'));
    $v = $pdo->prepare("SELECT translation_key, language_id, translation_value FROM translations WHERE translation_key IN ({$in})");
    $v->execute($keys);
    foreach ($v as $row) {
        $values[$row['translation_key']][$row['language_id']] = $row['translation_value'];
    }
}
$counts = $pdo->query('SELECT language_id, COUNT(*) FROM translations GROUP BY language_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$totalKeys = (int) $pdo->query('SELECT COUNT(DISTINCT translation_key) FROM translations')->fetchColumn();
$returnQs = qs();

$pageTitle = 'Languages';
$active = 'languages';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Website languages</h2>
  <div class="table-wrap">
    <table class="stack">
      <thead><tr><th>Language</th><th>Code</th><th>Texts translated</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($languages as $l): ?>
        <tr>
          <td data-label="Language"><b><?= e($l['name']) ?></b><?= $l['is_default'] ? ' <span class="badge badge-live">Default</span>' : '' ?></td>
          <td data-label="Code"><?= e($l['code']) ?></td>
          <td data-label="Translated" class="num"><?= (int) ($counts[$l['id']] ?? 0) ?> of <?= $totalKeys ?></td>
          <td data-label="Status"><?= $l['is_active'] ? status_badge('active') : status_badge('inactive') ?></td>
          <td data-label="">
            <div class="actions">
              <?php if (!$l['is_default']): ?>
                <form method="post" class="inline"><?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle_language"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                  <button class="btn btn-sm <?= $l['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $l['is_active'] ? 'Turn off' : 'Turn on' ?></button>
                </form>
                <form method="post" class="inline"><?= csrf_field() ?>
                  <input type="hidden" name="action" value="default_language"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                  <button class="btn btn-sm btn-light" type="submit">Make default</button>
                </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="hint">A language that is turned off is hidden from the website's language selector.</p>
</section>

<section class="card">
  <h2>Add text</h2>
  <form method="post"><?= csrf_field() ?>
    <input type="hidden" name="action" value="add_key"><input type="hidden" name="return" value="<?= e($returnQs) ?>">
    <label for="new_key">Key</label>
    <input id="new_key" name="key" type="text" maxlength="150" required placeholder="for example home.hero.title" style="max-width:420px">
    <p class="hint">Lowercase letters, numbers and . _ - only. The website team uses this key to show the text.</p>
    <div class="form-grid">
      <?php foreach ($languages as $l): ?>
        <div><label for="new_<?= (int) $l['id'] ?>"><?= e($l['name']) ?></label>
          <textarea id="new_<?= (int) $l['id'] ?>" name="value[<?= (int) $l['id'] ?>]" rows="2" lang="<?= e($l['code']) ?>"></textarea></div>
      <?php endforeach; ?>
    </div>
    <div class="actions" style="margin-top:1rem"><button class="btn btn-primary" type="submit">Add text</button></div>
  </form>
</section>

<h2>Website text</h2>
<form class="filters" method="get">
  <div style="flex:1;min-width:200px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Key or text"></div>
  <div><label for="missing">Show</label>
    <select id="missing" name="missing">
      <option value="">All texts</option>
      <?php foreach ($languages as $l): ?>
        <option value="<?= (int) $l['id'] ?>" <?= $missing === (int) $l['id'] ? 'selected' : '' ?>>Missing in <?= e($l['name']) ?></option>
      <?php endforeach; ?>
    </select></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($q !== '' || $missing): ?><a class="btn btn-light" href="languages.php">Clear</a><?php endif; ?>
</form>

<div class="table-wrap">
  <?php if (!$keys): ?>
    <p class="empty"><?= $totalKeys ? 'No texts match.' : 'No website text yet. Add the first one above.' ?></p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Key</th><?php foreach ($languages as $l): ?><th><?= e($l['name']) ?></th><?php endforeach; ?><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($keys as $key): $fid = 'k' . substr(md5($key), 0, 10); ?>
      <tr>
        <td data-label="Key"><code><?= e($key) ?></code>
          <form id="<?= $fid ?>" method="post"><?= csrf_field() ?>
            <input type="hidden" name="action" value="save_key"><input type="hidden" name="key" value="<?= e($key) ?>">
            <input type="hidden" name="return" value="<?= e($returnQs) ?>">
          </form></td>
        <?php foreach ($languages as $l): $v = $values[$key][$l['id']] ?? ''; ?>
          <td data-label="<?= e($l['name']) ?>">
            <textarea form="<?= $fid ?>" name="value[<?= (int) $l['id'] ?>]" rows="2" lang="<?= e($l['code']) ?>"
              aria-label="<?= e($key . ' – ' . $l['name']) ?>" style="min-width:180px<?= $v === '' ? ';border-color:#e6c800;background:#fffbe6' : '' ?>"
              placeholder="<?= $v === '' ? 'Missing' : '' ?>"><?= e($v) ?></textarea>
          </td>
        <?php endforeach; ?>
        <td data-label="">
          <div class="actions">
            <button form="<?= $fid ?>" class="btn btn-sm btn-light" type="submit">Save</button>
            <form method="post" class="inline" data-confirm="Delete <?= e($key) ?> in all languages?"><?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_key"><input type="hidden" name="key" value="<?= e($key) ?>">
              <input type="hidden" name="return" value="<?= e($returnQs) ?>">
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

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> texts</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
