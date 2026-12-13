<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();

/*
 * Business categories and subcategories (doctor specialities, diagnostic
 * types...). Categories are deactivated rather than deleted so existing
 * partners keep their category.
 */

/** Loads a category/subcategory row (table name is always one of ours). */
function fetch_row(PDO $pdo, string $table, int $id): array
{
    $s = $pdo->prepare("SELECT * FROM {$table} WHERE id = ?");
    $s->execute([$id]);
    $row = $s->fetch();
    if (!$row) {
        throw new RuntimeException('Record not found.');
    }
    return $row;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $name   = mb_substr(post('name'), 0, 100);
    $sort   = (int) post('sort_order');
    $group  = post('cat_group') === 'healthcare' ? 'healthcare' : 'general';
    $id     = (int) post('id');

    try {
        switch ($action) {
            case 'add_category':
                if ($name === '') throw new RuntimeException('Category name is required.');
                $pdo->prepare('INSERT INTO business_categories (name, cat_group, sort_order) VALUES (?, ?, ?)')
                    ->execute([$name, $group, $sort]);
                admin_audit($pdo, 'create_category', 'business_categories', $pdo->lastInsertId(), $name);
                flash('success', "Category \"{$name}\" added.");
                break;

            case 'edit_category':
                if ($name === '') throw new RuntimeException('Category name is required.');
                $old = fetch_row($pdo, 'business_categories', $id);
                $changes = describe_changes($old, ['name' => $name, 'cat_group' => $group, 'sort_order' => $sort],
                    ['name' => 'Name', 'cat_group' => 'Group', 'sort_order' => 'Order']);
                if ($changes === '') {
                    flash('info', 'No changes to save.');
                    break;
                }
                $pdo->prepare('UPDATE business_categories SET name = ?, cat_group = ?, sort_order = ? WHERE id = ?')
                    ->execute([$name, $group, $sort, $id]);
                admin_audit($pdo, 'update_category', 'business_categories', $id, "{$old['name']} — {$changes}.");
                flash('success', "Category \"{$name}\" saved.");
                break;

            case 'toggle_category':
                $old = fetch_row($pdo, 'business_categories', $id);
                $pdo->prepare('UPDATE business_categories SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
                admin_audit($pdo, 'toggle_category', 'business_categories', $id,
                    $old['name'] . ($old['is_active'] ? ': Active → Inactive' : ': Inactive → Active'));
                flash('success', 'Category "' . $old['name'] . '" ' . ($old['is_active'] ? 'deactivated.' : 'activated.'));
                break;

            case 'add_sub':
                $catId = (int) post('category_id');
                if ($name === '') throw new RuntimeException('Subcategory name is required.');
                $pdo->prepare('INSERT INTO business_subcategories (category_id, name, sort_order) VALUES (?, ?, ?)')
                    ->execute([$catId, $name, $sort]);
                admin_audit($pdo, 'create_subcategory', 'business_subcategories', $pdo->lastInsertId(), $name);
                flash('success', "Subcategory \"{$name}\" added.");
                break;

            case 'edit_sub':
                if ($name === '') throw new RuntimeException('Subcategory name is required.');
                $old = fetch_row($pdo, 'business_subcategories', $id);
                $changes = describe_changes($old, ['name' => $name, 'sort_order' => $sort],
                    ['name' => 'Name', 'sort_order' => 'Order']);
                if ($changes === '') {
                    flash('info', 'No changes to save.');
                    break;
                }
                $pdo->prepare('UPDATE business_subcategories SET name = ?, sort_order = ? WHERE id = ?')
                    ->execute([$name, $sort, $id]);
                admin_audit($pdo, 'update_subcategory', 'business_subcategories', $id, "{$old['name']} — {$changes}.");
                flash('success', "Subcategory \"{$name}\" saved.");
                break;

            case 'toggle_sub':
                $old = fetch_row($pdo, 'business_subcategories', $id);
                $pdo->prepare('UPDATE business_subcategories SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
                admin_audit($pdo, 'toggle_subcategory', 'business_subcategories', $id,
                    $old['name'] . ($old['is_active'] ? ': Active → Inactive' : ': Inactive → Active'));
                flash('success', 'Subcategory "' . $old['name'] . '" ' . ($old['is_active'] ? 'deactivated.' : 'activated.'));
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            flash('error', 'That name already exists.');
        } else {
            throw $ex;
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('categories.php' . (post('open') ? '#cat-' . (int) post('open') : ''));
}

$cats = $pdo->query(
    'SELECT c.*, (SELECT COUNT(*) FROM service_providers sp WHERE sp.category_id = c.id) AS partner_count
     FROM business_categories c ORDER BY c.cat_group, c.sort_order, c.name'
)->fetchAll();
$subs = [];
foreach ($pdo->query('SELECT * FROM business_subcategories ORDER BY sort_order, name') as $s) {
    $subs[$s['category_id']][] = $s;
}

$pageTitle = 'Business Categories';
$active = 'categories';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Add category</h2>
  <form method="post" class="filters" style="margin:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_category">
    <div style="flex:1;min-width:200px"><label for="new_name">Name</label><input id="new_name" name="name" type="text" maxlength="100" required></div>
    <div><label for="new_group">Group</label>
      <select id="new_group" name="cat_group"><option value="healthcare">Healthcare</option><option value="general" selected>General business</option></select></div>
    <div style="min-width:90px;width:90px"><label for="new_sort">Order</label><input id="new_sort" name="sort_order" type="number" value="50"></div>
    <button class="btn btn-primary" type="submit">Add</button>
  </form>
</section>

<?php foreach (['healthcare' => 'Healthcare', 'general' => 'General business'] as $g => $gLabel): ?>
<h2><?= e($gLabel) ?></h2>
<div class="table-wrap" style="margin-bottom:1.25rem">
  <table>
    <thead><tr><th>Category</th><th style="width:120px">Order</th><th style="width:110px">Group</th><th>Partners</th><th>Status</th><th>Subcategories</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($cats as $c): if ($c['cat_group'] !== $g) continue; $fid = 'cf' . (int) $c['id']; ?>
      <tr id="cat-<?= (int) $c['id'] ?>">
        <td>
          <form id="<?= $fid ?>" method="post"><?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_category"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
          </form>
          <input form="<?= $fid ?>" name="name" type="text" maxlength="100" value="<?= e($c['name']) ?>" aria-label="Category name" required>
        </td>
        <td><input form="<?= $fid ?>" name="sort_order" type="number" value="<?= (int) $c['sort_order'] ?>" aria-label="Order"></td>
        <td><select form="<?= $fid ?>" name="cat_group" aria-label="Group">
              <option value="healthcare" <?= $g === 'healthcare' ? 'selected' : '' ?>>Healthcare</option>
              <option value="general" <?= $g === 'general' ? 'selected' : '' ?>>General</option></select></td>
        <td class="num"><?= (int) $c['partner_count'] ?></td>
        <td><?= $c['is_active'] ? status_badge('active') : status_badge('hidden') ?></td>
        <td>
          <details>
            <summary><?= count($subs[$c['id']] ?? []) ?> subcategories</summary>
            <ul class="list-plain" style="min-width:320px">
              <?php foreach ($subs[$c['id']] ?? [] as $s): $sid = 'sf' . (int) $s['id']; ?>
                <li>
                  <form id="<?= $sid ?>" method="post" class="actions" style="flex:1">
                    <?= csrf_field() ?><input type="hidden" name="action" value="edit_sub">
                    <input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                    <input name="name" type="text" maxlength="100" value="<?= e($s['name']) ?>" aria-label="Subcategory name" style="flex:1;min-width:120px" required>
                    <input name="sort_order" type="number" value="<?= (int) $s['sort_order'] ?>" aria-label="Order" style="width:70px">
                    <button class="btn btn-sm btn-light" type="submit">Save</button>
                  </form>
                  <form method="post" class="inline"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_sub"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                    <button class="btn btn-sm <?= $s['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $s['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                  </form>
                </li>
              <?php endforeach; ?>
              <li>
                <form method="post" class="actions" style="flex:1"><?= csrf_field() ?>
                  <input type="hidden" name="action" value="add_sub"><input type="hidden" name="category_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                  <input name="name" type="text" maxlength="100" placeholder="New subcategory" aria-label="New subcategory" style="flex:1;min-width:120px" required>
                  <input name="sort_order" type="number" value="50" aria-label="Order" style="width:70px">
                  <button class="btn btn-sm btn-primary" type="submit">Add</button>
                </form>
              </li>
            </ul>
          </details>
        </td>
        <td>
          <div class="actions">
            <button form="<?= $fid ?>" class="btn btn-sm btn-light" type="submit">Save</button>
            <form method="post" class="inline"<?= $c['is_active'] && $c['partner_count'] ? ' data-confirm="' . e($c['name'] . ' has ' . $c['partner_count'] . ' partners. Hide this category from forms and search?') . '"' : '' ?>><?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_category"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button class="btn btn-sm <?= $c['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $c['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endforeach; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
