<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/backup_lib.php';

if (($_GET['download'] ?? '') !== '') {
    $id = (int) $_GET['download'];
    if ($id < 1) {
        http_response_code(400);
        exit('Invalid backup ID.');
    }
    $stmt = $pdo->prepare(
        'SELECT id, backup_name, storage_reference, status
         FROM database_backup_logs WHERE id = ? AND status = "completed"'
    );
    $stmt->execute([$id]);
    $log = $stmt->fetch();
    if (!is_array($log)) {
        http_response_code(404);
        exit('Backup not found.');
    }
    $path = backup_private_path((string) $log['storage_reference']);
    if (!is_file($path)) {
        http_response_code(404);
        exit('Backup file is unavailable.');
    }
    if (function_exists('log_audit')) {
        log_audit($pdo, 'database_backup_downloaded', 'database_backup_logs', $id, 'Encrypted backup downloaded');
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '-', (string) $log['backup_name']) . '"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['create'])) {
        $result = backup_create($pdo, (int) current_admin()['id'], 'full', 'manual');
        if ($result['success']) {
            flash('success', 'Encrypted database backup created.');
        } else {
            $error = (string) ($result['error'] ?? 'Backup creation failed.');
        }
    } elseif (isset($_POST['cleanup'])) {
        try {
            $result = backup_cleanup($pdo);
            flash('success',
                'Recovery-aware cleanup removed ' . (int) $result['deleted_files'] .
                ' expired backup file(s); ' . (int) $result['deleted_log_rows'] .
                ' expired log row(s) removed.');
        } catch (Throwable $e) {
            $error = 'Backup cleanup could not be completed.';
        }
    } elseif (isset($_POST['restore'])) {
        $id = (int) ($_POST['backup_id'] ?? 0);
        $confirmation = trim((string) ($_POST['confirmation'] ?? ''));
        if ($confirmation !== 'RESTORE') {
            $error = 'Type RESTORE to confirm restoration.';
        } else {
            try {
                $validated = backup_validate_file($pdo, $id);
                $result = backup_restore($pdo, $id, (int) current_admin()['id']);
                flash('success',
                    'Restore completed. Safety backup ID: ' . (int) $result['safety_id'] . '.');
            } catch (Throwable $e) {
                $error = 'Restore aborted: ' . backup_sanitized_error($e);
            }
        }
    }
}

$rows = $pdo->query(
    'SELECT id, backup_name, backup_type, status, file_size_bytes,
            started_at, completed_at, initiated_by, error_message
     FROM database_backup_logs
     ORDER BY id DESC
     LIMIT 100'
)->fetchAll();

$pageTitle = 'Database Backups';
$active = 'backups';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Create encrypted backup</h2>
  <p>Requires <code>BACKUP_ENCRYPTION_KEY</code> to contain at least 32 characters.</p>
  <?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <button type="submit" name="create" value="1" class="btn btn-blue">Create Backup</button>
  </form>
</section>

<section class="card">
  <h2>Recovery-aware cleanup</h2>
  <p>Only expired backups outside the newest seven and monthly recovery points are eligible for deletion.</p>
  <form method="post" data-confirm="Run recovery-aware backup cleanup?">
    <?= csrf_field() ?>
    <button type="submit" name="cleanup" value="1" class="btn btn-light">Run Cleanup</button>
  </form>
</section>

<section class="card">
  <h2>Restore database</h2>
  <p>A safety backup is created automatically before restoration. Existing database data may be replaced.</p>
  <form method="post" data-confirm="Restore this database? A safety backup will be created first.">
    <?= csrf_field() ?>
    <label for="backup_id">Completed backup</label>
    <select id="backup_id" name="backup_id" required>
      <option value="">Select backup</option>
      <?php foreach ($rows as $row): ?>
        <?php if ($row['status'] === 'completed'): ?>
          <option value="<?= (int) $row['id'] ?>"><?= e($row['backup_name']) ?> · <?= e(date('d M Y H:i', strtotime((string) $row['started_at']))) ?></option>
        <?php endif; ?>
      <?php endforeach; ?>
    </select>
    <label for="confirmation">Type RESTORE</label>
    <input id="confirmation" name="confirmation" type="text" autocomplete="off" required>
    <button type="submit" name="restore" value="1" class="btn btn-light">Restore Selected Backup</button>
  </form>
</section>

<section class="card">
  <h2>Backup history</h2>
  <?php if (!$rows): ?>
    <p class="empty">No backup history found.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="stack">
        <thead><tr><th>Backup</th><th>Status</th><th>Size</th><th>Started</th><th>Completed</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
          <tr>
            <td><?= e($row['backup_name']) ?></td>
            <td><?= e($row['status']) ?></td>
            <td><?= $row['file_size_bytes'] !== null ? e((string) $row['file_size_bytes']) . ' bytes' : '—' ?></td>
            <td><?= e(date('d M Y H:i', strtotime((string) $row['started_at']))) ?></td>
            <td><?= $row['completed_at'] ? e(date('d M Y H:i', strtotime((string) $row['completed_at']))) : '—' ?></td>
            <td>
              <?php if ($row['status'] === 'completed'): ?>
                <a class="btn btn-light btn-sm" href="?download=<?= (int) $row['id'] ?>">Download</a>
              <?php endif; ?>
              <?php if ($row['status'] === 'failed' && !empty($row['error_message'])): ?>
                <span>Failed</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php
require __DIR__ . '/includes/layout_bottom.php';
