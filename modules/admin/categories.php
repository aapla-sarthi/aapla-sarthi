<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();

/*
 * Business categories (central business_categories table, a tree via parent_id):
 *   group (Healthcare / General Business)  >  category  >  subcategory / speciality
 * Categories are deactivated rather than deleted so existing partners keep their category.
 */

/** Loads one business_categories row with its depth (1 = group, 2 = category, 3 = subcategory). */
function fetch_category(PDO $pdo, int $id): array
{
    $s = $pdo->prepare(
        'SELECT c.*, CASE WHEN c.parent_id IS NULL THEN 1 WHEN p.parent_id IS NULL THEN 2 ELSE 3 END AS depth
         FROM business_categories c LEFT JOIN business_categories p ON p.id = c.parent_id
         WHERE c.id = ?'
    );
    $s->execute([$id]);
    $row = $s->fetch();
    if (!$row) {
        throw new RuntimeException('Category not found.');
    }
    return $row;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $name   = mb_substr(post('name'), 0, 150);
    $sort   = max(0, (int) post('sort_order'));
    $id     = (int) post('id');

    try {
        switch ($action) {
            case 'add_category':
            case 'add_sub':
                if ($name === '') throw new RuntimeException('Name is required.');
                $parent = fetch_category($pdo, (int) post('parent_id'));
                $wantDepth = $action === 'add_category' ? 1 : 2;
                if ((int) $parent['depth'] !== $wantDepth) throw new RuntimeException('Choose a valid parent.');
                $pdo->prepare('INSERT INTO business_categories (parent_id, name, sort_order) VALUES (?, ?, ?)')
                    ->execute([$parent['id'], $name, $sort]);
                admin_audit($pdo, $action === 'add_category' ? 'create_category' : 'create_subcategory',
                    'business_categories', $pdo->lastInsertId(), "{$name} (under {$parent['name']})");
                flash('success', "\"{$name}\" added under {$parent['name']}.");
                break;

            case 'edit':
                if ($name === '') throw new RuntimeException('Name is required.');
                $old = fetch_category($pdo, $id);
                $parentId = (int) $old['parent_id'];
                if ((int) $old['depth'] === 2 && post('parent_id') !== '') {
                    // A category may be moved to the other group.
                    $parent = fetch_category($pdo, (int) post('parent_id'));
                    if ((int) $parent['depth'] !== 1) throw new RuntimeException('Choose a valid group.');
                    $parentId = (int) $parent['id'];
                }
                $groupName = fn($pid) => $pid ? fetch_category($pdo, (int) $pid)['name'] : '';
                [$before, $after] = changed_fields(
                    ['name' => $old['name'], 'sort_order' => $old['sort_order'], 'group' => $groupName($old['parent_id'])],
                    ['name' => $name, 'sort_order' => $sort, 'group' => $groupName($parentId)],
                    ['name' => 'Name', 'sort_order' => 'Order', 'group' => 'Group']
                );
                if (!$after) {
                    flash('info', 'No changes to save.');
                    break;
                }
                $pdo->prepare('UPDATE business_categories SET name = ?, sort_order = ?, parent_id = ? WHERE id = ?')
                    ->execute([$name, $sort, $parentId ?: null, $id]);
                admin_audit($pdo, 'update_category', 'business_categories', $id, $old['name'], $before, $after);
                flash('success', "\"{$name}\" saved.");
                break;

            case 'toggle':
                $old = fetch_category($pdo, $id);
                $pdo->prepare('UPDATE business_categories SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
                admin_audit($pdo, 'toggle_category', 'business_categories', $id, $old['name'],
                    ['Active' => $old['is_active'] ? 'Yes' : 'No'], ['Active' => $old['is_active'] ? 'No' : 'Yes']);
                flash('success', "\"{$old['name']}\" " . ($old['is_active'] ? 'deactivated.' : 'activated.'));
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            flash('error', 'That name already exists in this group.');
        } else {
            throw $ex;
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('categories.php' . (post('open') ? '#cat-' . (int) post('open') : ''));
}

$all = $pdo->query(
    'SELECT c.*,
       (SELECT COUNT(*) FROM service_providers sp WHERE sp.category_id = c.id OR sp.subcategory_id = c.id) AS partner_count
     FROM business_categories c ORDER BY c.sort_order, c.name'
)->fetchAll();
$children = [];
$groups = [];
foreach ($all as $c) {
    if ($c['parent_id'] === null) {
        $groups[] = $c;
    } else {
        $children[$c['parent_id']][] = $c;
    }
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
    <div style="flex:1;min-width:200px"><label for="new_name">Name</label><input id="new_name" name="name" type="text" maxlength="150" required></div>
    <div><label for="new_group">Group</label>
      <select id="new_group" name="parent_id">
        <?php foreach ($groups as $g): ?><option value="<?= (int) $g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div style="min-width:90px;width:90px"><label for="new_sort">Order</label><input id="new_sort" name="sort_order" type="number" min="0" value="50"></div>
    <button class="btn btn-primary" type="submit">Add</button>
  </form>
</section>

<?php foreach ($groups as $g): ?>
<h2><?= e($g['name']) ?></h2>
<div class="table-wrap" style="margin-bottom:1.25rem">
  <table>
    <thead><tr><th>Category</th><th style="width:120px">Order</th><th style="width:150px">Group</th><th>Partners</th><th>Status</th><th>Subcategories</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($children[$g['id']] ?? [] as $c): $fid = 'cf' . (int) $c['id']; $subs = $children[$c['id']] ?? []; ?>
      <tr id="cat-<?= (int) $c['id'] ?>">
        <td>
          <form id="<?= $fid ?>" method="post"><?= csrf_field() ?>
            <input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
          </form>
          <input form="<?= $fid ?>" name="name" type="text" maxlength="150" value="<?= e($c['name']) ?>" aria-label="Category name" required>
        </td>
        <td><input form="<?= $fid ?>" name="sort_order" type="number" min="0" value="<?= (int) $c['sort_order'] ?>" aria-label="Order"></td>
        <td><select form="<?= $fid ?>" name="parent_id" aria-label="Group">
              <?php foreach ($groups as $g2): ?>
                <option value="<?= (int) $g2['id'] ?>" <?= (int) $g2['id'] === (int) $c['parent_id'] ? 'selected' : '' ?>><?= e($g2['name']) ?></option>
              <?php endforeach; ?></select></td>
        <td class="num"><?= (int) $c['partner_count'] ?></td>
        <td><?= $c['is_active'] ? status_badge('active') : status_badge('hidden') ?></td>
        <td>
          <details>
            <summary><?= count($subs) ?> subcategories</summary>
            <ul class="list-plain" style="min-width:320px">
              <?php foreach ($subs as $s): ?>
                <li>
                  <form method="post" class="actions" style="flex:1">
                    <?= csrf_field() ?><input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                    <input name="name" type="text" maxlength="150" value="<?= e($s['name']) ?>" aria-label="Subcategory name" style="flex:1;min-width:120px" required>
                    <input name="sort_order" type="number" min="0" value="<?= (int) $s['sort_order'] ?>" aria-label="Order" style="width:70px">
                    <button class="btn btn-sm btn-light" type="submit">Save</button>
                  </form>
                  <form method="post" class="inline"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                    <button class="btn btn-sm <?= $s['is_active'] ? 'btn-bad' : 'btn-ok' ?>" type="submit"><?= $s['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                  </form>
                </li>
              <?php endforeach; ?>
              <li>
                <form method="post" class="actions" style="flex:1"><?= csrf_field() ?>
                  <input type="hidden" name="action" value="add_sub"><input type="hidden" name="parent_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                  <input name="name" type="text" maxlength="150" placeholder="New subcategory" aria-label="New subcategory" style="flex:1;min-width:120px" required>
                  <input name="sort_order" type="number" min="0" value="50" aria-label="Order" style="width:70px">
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
              <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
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
