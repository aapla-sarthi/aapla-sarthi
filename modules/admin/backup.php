<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/backup_lib.php';
$me = require_admin();

/*
 * Database Backup & Restore (brief 13-K): complete backup, restore,
 * download backup file, backup history, admin-only access.
 * History: central database_backup_logs table. Files: storage/backups/ (private).
 */

/** Restore is destructive: the admin must re-enter their password and type RESTORE. */
function confirm_restore(PDO $pdo, int $adminId): void
{
    if (post('confirm_word') !== 'RESTORE') {
        throw new RuntimeException('Type RESTORE in capital letters to confirm.');
    }
    $s = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $s->execute([$adminId]);
    if (!verify_user_password((string) ($_POST['password'] ?? ''), (string) $s->fetchColumn())) {
        throw new RuntimeException('Your password is not correct.');
    }
}

/** Takes a safety backup, then restores. The current audit log and backup history are kept. */
function run_restore(PDO $pdo, int $adminId, string $path, string $sourceLabel): void
{
    if (!is_aapla_backup($path)) {
        throw new RuntimeException('This file is not an Aapla Sarthi backup made by this page.');
    }
    $safetyId = create_backup($pdo, $adminId, 'before_restore');
    $s = $pdo->prepare('SELECT backup_name FROM database_backup_logs WHERE id = ?');
    $s->execute([$safetyId]);
    $safety = $s->fetch();

    $present = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $steps = restore_backup($pdo, $path, array_values(array_intersect(BACKUP_KEEP_ON_RESTORE, $present)));
    $note = "Restored from {$sourceLabel} ({$steps} steps). Safety backup taken first: {$safety['backup_name']}";
    $u = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    $u->execute([$adminId]);
    if (!$u->fetchColumn()) {
        // The restored data does not contain this admin account.
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, module, new_values, ip_address, request_method)
                       VALUES (NULL, 'restore_database', 'database_backup_logs', ?, ?, 'POST')")
            ->execute([json_encode(['note' => $note], JSON_UNESCAPED_UNICODE), client_ip()]);
        logout_user();
        redirect('login.php?logged_out=1');
    }
    admin_audit($pdo, 'restore_database', 'database_backup_logs', null, $note);
    if (function_exists('notifications_safe_notify_admins')) {
        notifications_safe_notify_admins($pdo, 'Database Restored', $note, 'system', (string) ($safety['backup_name'] ?? 'restore'));
    }
    flash('success', "Database restored from {$sourceLabel}. A safety backup of the previous data was saved first ({$safety['backup_name']}).");
}

// ------------------------------------------------------------ download (GET)
if (get('download') !== '') {
    $s = $pdo->prepare("SELECT * FROM database_backup_logs WHERE id = ? AND status = 'completed'");
    $s->execute([(int) get('download')]);
    $log = $s->fetch();
    $file = $log ? backup_file_path($log['storage_reference']) : null;
    if (!$file) {
        flash('error', 'That backup file is no longer available.');
        redirect('backup.php');
    }
    admin_audit($pdo, 'download_backup', 'database_backup_logs', $log['id'], $log['backup_name']);
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $log['backup_name'] . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

// ------------------------------------------------------------ actions (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        switch (post('action')) {
            case 'backup':
                $id = create_backup($pdo, $me['id']);
                admin_audit($pdo, 'create_backup', 'database_backup_logs', $id);
                flash('success', 'Backup created. You can download it from the list below.');
                break;

            case 'restore':
                $s = $pdo->prepare("SELECT * FROM database_backup_logs WHERE id = ? AND status = 'completed'");
                $s->execute([(int) post('id')]);
                $log = $s->fetch();
                $file = $log ? backup_file_path($log['storage_reference']) : null;
                if (!$file) {
                    throw new RuntimeException('That backup file is no longer available.');
                }
                confirm_restore($pdo, $me['id']);
                run_restore($pdo, $me['id'], $file, $log['backup_name']);
                break;

            case 'restore_upload':
                $up = $_FILES['backup_file'] ?? null;
                if (!$up || $up['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Choose a backup file to upload.');
                }
                if (!preg_match('/\.sql(\.gz)?$/i', (string) $up['name'])) {
                    throw new RuntimeException('Upload a .sql.gz or .sql backup file made by this page.');
                }
                confirm_restore($pdo, $me['id']);
                $tmp = backup_dir() . '/upload_' . bin2hex(random_bytes(8)) . '.sql.gz';
                if (!move_uploaded_file($up['tmp_name'], $tmp)) {
                    throw new RuntimeException('Could not read the uploaded file.');
                }
                try {
                    run_restore($pdo, $me['id'], $tmp, 'uploaded file ' . basename((string) $up['name']));
                } finally {
                    @unlink($tmp);
                }
                break;

            case 'delete_file':
                $s = $pdo->prepare('SELECT * FROM database_backup_logs WHERE id = ?');
                $s->execute([(int) post('id')]);
                $log = $s->fetch();
                $file = $log ? backup_file_path($log['storage_reference']) : null;
                if (!$file) {
                    throw new RuntimeException('That backup file is already gone.');
                }
                unlink($file);
                admin_audit($pdo, 'delete_backup_file', 'database_backup_logs', $log['id'], $log['backup_name']);
                flash('success', 'Backup file deleted. It stays in the history.');
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $ex) {
        if (function_exists('notifications_safe_notify_admins') && in_array(post('action'), ['backup', 'restore', 'restore_upload'], true)) {
            notifications_safe_notify_admins($pdo, 'Backup/Restore Operation Failed', 'Action "' . post('action') . '" failed: ' . $ex->getMessage(), 'system', 'backup_error_' . date('YmdHi'));
        }
        flash('error', $ex->getMessage());
    }
    redirect('backup.php');
}

$total = (int) $pdo->query('SELECT COUNT(*) FROM database_backup_logs')->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
$rows = $pdo->query(
    'SELECT b.*, COALESCE(u.email, u.mobile) AS by_whom FROM database_backup_logs b
     LEFT JOIN users u ON u.id = b.initiated_by
     ORDER BY b.id DESC LIMIT ' . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
)->fetchAll();
$sizeText = fn($b) => $b === null ? '—' : ($b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB');
$statusKey = ['completed' => 'active', 'failed' => 'rejected', 'started' => 'pending'];

$pageTitle = 'Database Backup';
$active = 'backup';
require __DIR__ . '/includes/layout_top.php';
?>
<section class="card">
  <h2>Back up the database</h2>
  <p class="hint">Saves every table, view and trigger into a compressed file on the server. Files are private: they are never shown on the website and only admins can download them. Download important backups and keep a copy off the server too.</p>
  <form method="post" class="inline"><?= csrf_field() ?>
    <input type="hidden" name="action" value="backup">
    <button class="btn btn-primary" type="submit">Back up now</button>
  </form>
</section>

<h2>Backup history</h2>
<div class="table-wrap" style="margin-bottom:1rem">
  <?php if (!$rows): ?>
    <p class="empty">No backups yet.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Backup</th><th>Date</th><th>Size</th><th>By</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $file = $r['status'] === 'completed' ? backup_file_path($r['storage_reference']) : null; ?>
      <tr>
        <td data-label="Backup" class="col-name"><code style="font-size:.78rem"><?= e($r['backup_name']) ?></code>
          <?php if ($r['error_message']): ?><span class="sub"><?= e($r['error_message']) ?></span><?php endif; ?>
          <?php if ($r['status'] === 'completed' && !$file): ?><span class="sub">File deleted</span><?php endif; ?></td>
        <td data-label="Date"><?= e(date('d M Y, H:i', strtotime($r['started_at']))) ?></td>
        <td data-label="Size" class="num"><?= e($sizeText($r['file_size_bytes'])) ?></td>
        <td data-label="By"><?= e($r['by_whom'] ?? '—') ?></td>
        <td data-label="Status"><span class="badge badge-<?= e($statusKey[$r['status']] ?? 'hidden') ?>"><?= e(ucfirst($r['status'])) ?></span></td>
        <td data-label="">
          <?php if ($file): ?>
          <div class="actions">
            <a class="btn btn-sm btn-light" href="backup.php?download=<?= (int) $r['id'] ?>">Download</a>
            <details class="more" style="margin:0">
              <summary class="btn btn-sm btn-bad" style="list-style:none">Restore…</summary>
              <form method="post" style="margin-top:.5rem;min-width:240px" data-confirm="Replace ALL current data with this backup?"><?= csrf_field() ?>
                <input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <p class="hint" style="margin:0 0 .4rem">This replaces all current data. A safety backup is taken first.</p>
                <input name="password" type="password" placeholder="Your password" aria-label="Your password" required autocomplete="current-password">
                <input name="confirm_word" type="text" placeholder="Type RESTORE" aria-label="Type RESTORE" required style="margin-top:.4rem">
                <button class="btn btn-sm btn-bad" type="submit" style="margin-top:.4rem">Restore this backup</button>
              </form>
            </details>
            <form method="post" class="inline" data-confirm="Delete this backup file from the server? It cannot be downloaded or restored afterwards."><?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_file"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="btn btn-sm btn-light" type="submit">Delete file</button>
            </form>
          </div>
          <?php endif; ?>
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
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> backups</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>

<section class="card">
  <h2>Restore from a downloaded backup</h2>
  <p class="hint">Upload a backup file downloaded from this page (.sql.gz). This replaces <b>all</b> current data. A safety backup of the current data is taken first.</p>
  <form method="post" enctype="multipart/form-data" data-confirm="Replace ALL current data with the uploaded backup?"><?= csrf_field() ?>
    <input type="hidden" name="action" value="restore_upload">
    <div class="form-grid">
      <div class="full"><label for="backup_file">Backup file</label><input id="backup_file" name="backup_file" type="file" accept=".gz,.sql" required></div>
      <div><label for="password">Your password</label><input id="password" name="password" type="password" required autocomplete="current-password"></div>
      <div><label for="confirm_word">Type RESTORE to confirm</label><input id="confirm_word" name="confirm_word" type="text" required></div>
    </div>
    <div class="actions" style="margin-top:1rem"><button class="btn btn-bad" type="submit">Restore uploaded backup</button></div>
  </form>
</section>
<?php require __DIR__ . '/includes/layout_bottom.php';
