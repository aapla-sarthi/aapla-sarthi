<?php
/**
 * Admin Category & Subcategory Management
 * Owners: Yash Bhaleroa (Category & Subcategory Management), Chirag Bangal (Admin Access)
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/asp_lib.php';
require dirname(__DIR__) . '/includes/layout.php';

require_asp_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post_str('action');
    $openId = (int) post_str('open', '0');

    try {
        switch ($action) {
            case 'add_category':
                $name  = post_str('name');
                $group = post_str('cat_group') === 'healthcare' ? 'healthcare' : 'general';
                $order = (int) post_str('sort_order', '50');
                if ($name === '' || mb_strlen($name) > 100) {
                    throw new RuntimeException('Category name is required (up to 100 characters).');
                }
                $parentId = asp_category_group_parent_id($pdo, $group);
                $pdo->prepare('INSERT INTO business_categories (parent_id, name, sort_order) VALUES (?, ?, ?)')
                    ->execute([$parentId, $name, $order]);
                $newId = (int) $pdo->lastInsertId();
                asp_audit($pdo, 'asp_add_category', 'business_categories', $newId, "{$name} ({$group})");
                flash('success', "Category '{$name}' added.");
                break;

            case 'edit_category':
                $id    = (int) post_str('id', '0');
                $name  = post_str('name');
                $group = post_str('cat_group') === 'healthcare' ? 'healthcare' : 'general';
                $order = (int) post_str('sort_order', '50');
                if ($id <= 0 || $name === '' || mb_strlen($name) > 100) {
                    throw new RuntimeException('Valid category ID and name are required.');
                }
                $parentId = asp_category_group_parent_id($pdo, $group);
                $categoryCheck = $pdo->prepare(
                    'SELECT c.id FROM business_categories c
                     JOIN business_categories old_parent ON old_parent.id = c.parent_id
                     WHERE c.id = ? AND old_parent.parent_id IS NULL
                       AND LOWER(old_parent.name) IN (\'healthcare\', \'general business\')'
                );
                $categoryCheck->execute([$id]);
                if (!$categoryCheck->fetchColumn()) {
                    throw new RuntimeException('Category not found.');
                }
                $pdo->prepare(
                    'UPDATE business_categories c
                     JOIN business_categories old_parent ON old_parent.id = c.parent_id
                     SET c.parent_id = ?, c.name = ?, c.sort_order = ?
                     WHERE c.id = ? AND old_parent.parent_id IS NULL'
                )->execute([$parentId, $name, $order, $id]);
                asp_audit($pdo, 'asp_edit_category', 'business_categories', $id, "{$name} ({$group}, order {$order})");
                flash('success', "Category '{$name}' updated.");
                break;

            case 'toggle_category':
                $id = (int) post_str('id', '0');
                $cur = $pdo->prepare(
                    'SELECT c.name, c.is_active
                     FROM business_categories c
                     JOIN business_categories parent ON parent.id = c.parent_id
                     WHERE c.id = ? AND parent.parent_id IS NULL
                       AND LOWER(parent.name) IN (\'healthcare\', \'general business\')'
                );
                $cur->execute([$id]);
                $cat = $cur->fetch();
                if (!$cat) {
                    throw new RuntimeException('Category not found.');
                }
                $next = $cat['is_active'] ? 0 : 1;
                $pdo->prepare('UPDATE business_categories SET is_active = ? WHERE id = ?')->execute([$next, $id]);
                asp_audit($pdo, 'asp_toggle_category', 'business_categories', $id, $cat['name'] . ' -> ' . ($next ? 'active' : 'inactive'));
                flash('success', $cat['name'] . ' is now ' . ($next ? 'active' : 'inactive') . '.');
                break;

            case 'add_sub':
                $catId = (int) post_str('category_id', '0');
                $name  = post_str('name');
                $order = (int) post_str('sort_order', '50');
                if ($catId <= 0 || $name === '' || mb_strlen($name) > 100) {
                    throw new RuntimeException('Parent category and subcategory name are required.');
                }
                $parentCheck = $pdo->prepare(
                    'SELECT c.id
                     FROM business_categories c
                     JOIN business_categories root ON root.id = c.parent_id
                     WHERE c.id = ? AND root.parent_id IS NULL
                       AND LOWER(root.name) IN (\'healthcare\', \'general business\')'
                );
                $parentCheck->execute([$catId]);
                if (!$parentCheck->fetchColumn()) {
                    throw new RuntimeException('Select a category managed under Healthcare or General Business.');
                }
                $pdo->prepare('INSERT INTO business_categories (parent_id, name, sort_order) VALUES (?, ?, ?)')
                    ->execute([$catId, $name, $order]);
                $newSubId = (int) $pdo->lastInsertId();
                asp_audit($pdo, 'asp_add_subcategory', 'business_categories', $newSubId, "Category #{$catId}: {$name}");
                flash('success', "Subcategory '{$name}' added.");
                $openId = $catId;
                break;

            case 'edit_sub':
                $id    = (int) post_str('id', '0');
                $name  = post_str('name');
                $order = (int) post_str('sort_order', '50');
                if ($id <= 0 || $name === '' || mb_strlen($name) > 100) {
                    throw new RuntimeException('Valid subcategory ID and name are required.');
                }
                $pdo->prepare(
                    'UPDATE business_categories sub
                     JOIN business_categories category ON category.id = sub.parent_id
                     JOIN business_categories root ON root.id = category.parent_id
                     SET sub.name = ?, sub.sort_order = ?
                     WHERE sub.id = ? AND root.parent_id IS NULL
                       AND LOWER(root.name) IN (\'healthcare\', \'general business\')'
                )->execute([$name, $order, $id]);
                asp_audit($pdo, 'asp_edit_subcategory', 'business_categories', $id, "{$name} (order {$order})");
                flash('success', "Subcategory '{$name}' updated.");
                break;

            case 'toggle_sub':
                $id = (int) post_str('id', '0');
                $cur = $pdo->prepare(
                    'SELECT sub.parent_id AS category_id, sub.name, sub.is_active
                     FROM business_categories sub
                     JOIN business_categories category ON category.id = sub.parent_id
                     JOIN business_categories root ON root.id = category.parent_id
                     WHERE sub.id = ? AND root.parent_id IS NULL
                       AND LOWER(root.name) IN (\'healthcare\', \'general business\')'
                );
                $cur->execute([$id]);
                $sub = $cur->fetch();
                if (!$sub) {
                    throw new RuntimeException('Subcategory not found.');
                }
                $next = $sub['is_active'] ? 0 : 1;
                $pdo->prepare('UPDATE business_categories SET is_active = ? WHERE id = ?')->execute([$next, $id]);
                asp_audit($pdo, 'asp_toggle_subcategory', 'business_categories', $id, $sub['name'] . ' -> ' . ($next ? 'active' : 'inactive'));
                flash('success', $sub['name'] . ' is now ' . ($next ? 'active' : 'inactive') . '.');
                $openId = (int) $sub['category_id'];
                break;

            default:
                throw new RuntimeException('Unknown category action.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            flash('error', 'That category or subcategory name already exists.');
        } else {
            throw $e;
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }

    redirect('categories.php' . ($openId > 0 ? '#cat-' . $openId : ''));
}

$cats = $pdo->query(
    "SELECT c.id, c.parent_id, c.name, c.sort_order, c.is_active,
            CASE WHEN LOWER(root.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
            COUNT(sp.id) AS provider_count
     FROM business_categories c
     JOIN business_categories root ON root.id = c.parent_id
     LEFT JOIN service_providers sp ON sp.category_id = c.id
     WHERE root.parent_id IS NULL AND LOWER(root.name) IN ('healthcare', 'general business')
     GROUP BY c.id, c.parent_id, c.name, c.sort_order, c.is_active, root.name
     ORDER BY cat_group ASC, c.sort_order ASC, c.name ASC"
)->fetchAll();

$subsByCat = asp_get_subcategories_grouped($pdo, false);

asp_render_admin_top('ASP Categories & Subcategories', 'categories');
?>
<section class="asp-card">
  <h2 style="margin-top:0">Add Category</h2>
  <form method="post" action="categories.php" class="asp-filters" style="padding:0;border:0;margin:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_category">
    <div class="asp-filter-item">
      <label class="asp-label" for="new_cat_name">Category Name</label>
      <input class="asp-input" id="new_cat_name" name="name" type="text" maxlength="100" required placeholder="e.g. Physiotherapy Clinics">
    </div>
    <div class="asp-filter-item" style="max-width:190px">
      <label class="asp-label" for="new_cat_group">Group</label>
      <select class="asp-select" id="new_cat_group" name="cat_group">
        <option value="healthcare">Healthcare</option>
        <option value="general">General Business</option>
      </select>
    </div>
    <div class="asp-filter-item" style="max-width:110px">
      <label class="asp-label" for="new_cat_order">Order</label>
      <input class="asp-input" id="new_cat_order" name="sort_order" type="number" value="50">
    </div>
    <button class="asp-btn asp-btn-primary" type="submit">Add Category</button>
  </form>
</section>

<?php foreach (['healthcare' => 'Healthcare Categories', 'general' => 'General Business Categories'] as $groupKey => $groupLabel): ?>
  <h2><?= e($groupLabel) ?></h2>
  <div class="asp-table-wrap" style="margin-bottom:1.5rem">
    <table class="asp-table stack">
      <thead>
        <tr>
          <th>Category</th>
          <th style="width:110px">Order</th>
          <th style="width:150px">Group</th>
          <th>Providers</th>
          <th>Status</th>
          <th>Subcategories</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($cats as $c): if ($c['cat_group'] !== $groupKey) continue; $fid = 'cat_form_' . (int) $c['id']; ?>
          <tr id="cat-<?= (int) $c['id'] ?>">
            <td data-label="Category">
              <form id="<?= $fid ?>" method="post" action="categories.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_category">
                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              </form>
              <input class="asp-input" form="<?= $fid ?>" name="name" type="text" maxlength="100" value="<?= e($c['name']) ?>" required>
            </td>
            <td data-label="Order">
              <input class="asp-input" form="<?= $fid ?>" name="sort_order" type="number" value="<?= (int) $c['sort_order'] ?>">
            </td>
            <td data-label="Group">
              <select class="asp-select" form="<?= $fid ?>" name="cat_group">
                <option value="healthcare" <?= $groupKey === 'healthcare' ? 'selected' : '' ?>>Healthcare</option>
                <option value="general" <?= $groupKey === 'general' ? 'selected' : '' ?>>General</option>
              </select>
            </td>
            <td data-label="Providers"><?= (int) $c['provider_count'] ?></td>
            <td data-label="Status"><?= $c['is_active'] ? asp_status_badge('active') : asp_status_badge('hidden') ?></td>
            <td data-label="Subcategories">
              <?php $subList = $subsByCat[$c['id']] ?? []; ?>
              <details>
                <summary style="cursor:pointer;font-weight:600;color:var(--asp-blue)">
                  <?= count($subList) ?> subcategor<?= count($subList) === 1 ? 'y' : 'ies' ?>
                </summary>
                <div style="margin-top:.65rem;display:grid;gap:.5rem;min-width:260px">
                  <?php foreach ($subList as $sub): ?>
                    <div class="asp-actions">
                      <form method="post" action="categories.php" class="asp-actions" style="flex:1">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="edit_sub">
                        <input type="hidden" name="id" value="<?= (int) $sub['id'] ?>">
                        <input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                        <input class="asp-input" name="name" type="text" maxlength="100" value="<?= e($sub['name']) ?>" required style="flex:1;min-width:120px">
                        <input class="asp-input" name="sort_order" type="number" value="<?= (int) $sub['sort_order'] ?>" style="width:72px">
                        <button class="asp-btn asp-btn-light asp-btn-sm" type="submit">Save</button>
                      </form>
                      <form method="post" action="categories.php" class="asp-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle_sub">
                        <input type="hidden" name="id" value="<?= (int) $sub['id'] ?>">
                        <input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                        <button class="asp-btn asp-btn-sm <?= $sub['is_active'] ? 'asp-btn-bad' : 'asp-btn-ok' ?>" type="submit">
                          <?= $sub['is_active'] ? 'Hide' : 'Show' ?>
                        </button>
                      </form>
                    </div>
                  <?php endforeach; ?>
                  <form method="post" action="categories.php" class="asp-actions" style="padding-top:.35rem;border-top:1px dashed var(--asp-line)">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_sub">
                    <input type="hidden" name="category_id" value="<?= (int) $c['id'] ?>">
                    <input type="hidden" name="open" value="<?= (int) $c['id'] ?>">
                    <input class="asp-input" name="name" type="text" maxlength="100" placeholder="New subcategory" required style="flex:1;min-width:130px">
                    <input class="asp-input" name="sort_order" type="number" value="50" style="width:72px">
                    <button class="asp-btn asp-btn-blue asp-btn-sm" type="submit">Add</button>
                  </form>
                </div>
              </details>
            </td>
            <td data-label="Actions">
              <div class="asp-actions">
                <button class="asp-btn asp-btn-light asp-btn-sm" form="<?= $fid ?>" type="submit">Save</button>
                <form method="post" action="categories.php" class="asp-inline"<?= $c['is_active'] && (int) $c['provider_count'] > 0 ? ' data-confirm="' . e($c['name'] . ' has ' . $c['provider_count'] . ' provider(s). Deactivate it from public forms and search?') . '"' : '' ?>>
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle_category">
                  <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                  <button class="asp-btn asp-btn-sm <?= $c['is_active'] ? 'asp-btn-bad' : 'asp-btn-ok' ?>" type="submit">
                    <?= $c['is_active'] ? 'Deactivate' : 'Activate' ?>
                  </button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endforeach; ?>
<?php
asp_render_admin_bottom();
