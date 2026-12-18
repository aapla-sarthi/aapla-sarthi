<?php
/**
 * Admin Support Category Management (Team G – Requirement 12)
 * Uses central `support_categories` table; preserves historical request categories via activation/deactivation.
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $catId = (int) post('id');

    try {
        if ($action === 'add') {
            $name = mb_substr(trim(post('name')), 0, 120);
            $order = max(0, min(9999, (int) post('display_order', '100')));
            if ($name === '') {
                throw new RuntimeException('Category name is required.');
            }
            $dup = $pdo->prepare('SELECT id FROM support_categories WHERE LOWER(name) = LOWER(?) LIMIT 1');
            $dup->execute([$name]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException("Category '{$name}' already exists.");
            }
            $pdo->prepare('INSERT INTO support_categories (name, is_active, display_order) VALUES (?, 1, ?)')
                ->execute([$name, $order]);
            $newId = (int) $pdo->lastInsertId();
            admin_audit($pdo, 'create_support_category', 'support_categories', $newId, $name, null, ['Name' => $name, 'Active' => 'Yes']);
            flash('success', "Support category '{$name}' added.");
        } elseif ($action === 'toggle') {
            $s = $pdo->prepare('SELECT * FROM support_categories WHERE id = ? LIMIT 1');
            $s->execute([$catId]);
            $cat = $s->fetch() ?: throw new RuntimeException('Support category not found.');
            $newState = ((int) $cat['is_active'] === 1) ? 0 : 1;
            $pdo->prepare('UPDATE support_categories SET is_active = ? WHERE id = ?')->execute([$newState, $catId]);
            admin_audit(
                $pdo,
                $newState ? 'activate_support_category' : 'deactivate_support_category',
                'support_categories',
                $catId,
                $cat['name'],
                ['Active' => ((int) $cat['is_active'] ? 'Yes' : 'No')],
                ['Active' => ($newState ? 'Yes' : 'No')]
            );
            flash('success', "Category '{$cat['name']}' " . ($newState ? 'activated.' : 'deactivated (existing requests remain intact).'));
        } elseif ($action === 'update') {
            $s = $pdo->prepare('SELECT * FROM support_categories WHERE id = ? LIMIT 1');
            $s->execute([$catId]);
            $cat = $s->fetch() ?: throw new RuntimeException('Support category not found.');
            $name = mb_substr(trim(post('name')), 0, 120);
            $order = max(0, min(9999, (int) post('display_order', '100')));
            if ($name === '') {
                throw new RuntimeException('Category name is required.');
            }
            $dup = $pdo->prepare('SELECT id FROM support_categories WHERE LOWER(name) = LOWER(?) AND id <> ? LIMIT 1');
            $dup->execute([$name, $catId]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException("Another category already uses the name '{$name}'.");
            }
            $pdo->prepare('UPDATE support_categories SET name = ?, display_order = ? WHERE id = ?')->execute([$name, $order, $catId]);
            admin_audit(
                $pdo,
                'update_support_category',
                'support_categories',
                $catId,
                $name,
                ['Name' => $cat['name'], 'Order' => (string) $cat['display_order']],
                ['Name' => $name, 'Order' => (string) $order]
            );
            flash('success', "Support category '{$name}' updated.");
        } else {
            throw new RuntimeException('Unknown category action.');
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('support_categories.php');
}

$categories = $pdo->query(
    'SELECT sc.*, COUNT(sr.id) AS request_count
     FROM support_categories sc
     LEFT JOIN support_requests sr ON sr.category_id = sc.id
     GROUP BY sc.id
     ORDER BY sc.display_order ASC, sc.name ASC, sc.id ASC'
)->fetchAll();

$pageTitle = 'Support Categories';
$active = 'support_categories';
require __DIR__ . '/includes/layout_top.php';
?>
<p><a href="support.php">← Back to Support Requests</a></p>

<section class="card" style="margin-bottom:1.25rem">
  <h2>Add New Support Category</h2>
  <p class="hint">Active categories automatically appear in the public &amp; member Support form. To preserve historical support records, deactivate old categories instead of deleting them.</p>
  <form method="post" class="filters" style="margin-top:.75rem">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div style="flex:2 1 240px">
      <label for="catName">Category Name <span class="req">*</span></label>
      <input id="catName" name="name" maxlength="120" required placeholder="e.g. Ambulance Support">
    </div>
    <div>
      <label for="catOrder">Display Order</label>
      <input id="catOrder" name="display_order" type="number" min="0" max="9999" value="90">
    </div>
    <div style="align-self:end">
      <button type="submit" class="btn btn-primary">Add Category</button>
    </div>
  </form>
</section>

<div class="table-wrap">
  <table class="stack">
    <thead>
      <tr><th>Category Name</th><th>Order</th><th>Status</th><th>Linked Requests</th><th>Created</th><th>Actions</th></tr>
    </thead>
    <tbody>
      <?php foreach ($categories as $c): ?>
        <tr>
          <td data-label="Category Name">
            <form method="post" class="inline" style="gap:.4rem">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="update">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <input name="name" value="<?= e($c['name']) ?>" maxlength="120" required aria-label="Category name" style="max-width:210px">
              <input name="display_order" type="number" min="0" max="9999" value="<?= (int) $c['display_order'] ?>" aria-label="Display order" style="width:78px">
              <button type="submit" class="btn btn-sm btn-light">Save</button>
            </form>
          </td>
          <td data-label="Order"><?= (int) $c['display_order'] ?></td>
          <td data-label="Status"><?= (int) $c['is_active'] === 1 ? '<span class="badge badge-active">Active</span>' : '<span class="badge badge-hidden">Inactive</span>' ?></td>
          <td data-label="Linked Requests"><?= (int) $c['request_count'] ?></td>
          <td data-label="Created"><?= e(date('d M Y', strtotime((string) $c['created_at']))) ?></td>
          <td data-label="Actions">
            <form method="post" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button type="submit" class="btn btn-sm <?= (int) $c['is_active'] === 1 ? 'btn-danger' : 'btn-primary' ?>">
                <?= (int) $c['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
              </button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
