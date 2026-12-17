<?php
/**
 * Team G secure database backup helpers.
 *
 * Backup encryption uses BACKUP_ENCRYPTION_KEY from the environment.
 * Backup files are stored outside the public web root in storage/backups.
 */
declare(strict_types=1);

function backup_storage_root(): string
{
    $root = PROJECT_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($root)) {
        if (!mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Could not create private backup storage.');
        }
    }
    return rtrim($root, DIRECTORY_SEPARATOR);
}

function backup_encryption_key(): string
{
    $key = (string) (getenv('BACKUP_ENCRYPTION_KEY') ?: '');
    if (strlen($key) < 32) {
        throw new RuntimeException('BACKUP_ENCRYPTION_KEY must contain at least 32 characters.');
    }
    return hash('sha256', $key, true);
}

function backup_find_executable(string $name): ?string
{
    $override = getenv($name === 'mysqldump' ? 'MYSQLDUMP_BINARY' : 'MYSQL_BINARY');
    if (is_string($override) && $override !== '' && is_file($override)) {
        return $override;
    }

    $xamppRoot = 'C:\\xampp\\mysql\\bin';
    $candidate = $xamppRoot . '\\' . $name . '.exe';
    if (is_file($candidate)) {
        return $candidate;
    }

    $paths = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
    foreach ($paths as $path) {
        $candidate = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name . '.exe';
        if (is_file($candidate)) {
            return $candidate;
        }
        $candidate = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function backup_sanitized_error(Throwable $e): string
{
    $message = preg_replace('/(?i)(password|passwd|secret|token|smtp)[^\\n]{0,80}/', '$1=[REDACTED]', $e->getMessage())
        ?? 'Backup operation failed';
    return substr(preg_replace('/\\s+/', ' ', $message) ?: 'Backup operation failed', 0, 4000);
}

function backup_private_path(string $storageReference): string
{
    $name = basename(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storageReference));
    if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]+$/', $name)) {
        throw new RuntimeException('Invalid backup storage reference.');
    }
    return backup_storage_root() . DIRECTORY_SEPARATOR . $name;
}

function backup_write_log_started(PDO $pdo, string $name, string $storageReference, ?int $initiatedBy, string $backupType = 'full'): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO database_backup_logs
         (backup_name, storage_reference, backup_type, status, initiated_by, started_at, created_at)
         VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $stmt->execute([$name, $storageReference, $backupType, 'started', $initiatedBy]);
    return (int) $pdo->lastInsertId();
}

function backup_update_log(PDO $pdo, int $logId, string $status, ?int $fileSize = null, ?string $error = null): void
{
    $stmt = $pdo->prepare(
        'UPDATE database_backup_logs
         SET status = ?, file_size_bytes = ?, completed_at = ?, error_message = ?
         WHERE id = ?'
    );
    $stmt->execute([
        $status,
        $fileSize,
        $status === 'started' ? null : date('Y-m-d H:i:s'),
        $error,
        $logId,
    ]);
}

function backup_create(PDO $pdo, ?int $initiatedBy, string $backupType = 'full', string $label = ''): array
{
    $root = backup_storage_root();
    $name = ($label !== '' ? preg_replace('/[^A-Za-z0-9_.-]+/', '-', trim($label)) . '-' : '') .
        gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.sql.enc';
    $storageReference = 'backups/' . $name;
    $encryptedPath = $root . DIRECTORY_SEPARATOR . $name;
    $plainPath = $root . DIRECTORY_SEPARATOR . str_replace('.enc', '.tmp.sql', $name);

    $logId = backup_write_log_started($pdo, $name, $storageReference, $initiatedBy, $backupType);

    try {
        $mysqldump = backup_find_executable('mysqldump');
        if ($mysqldump === null) {
            throw new RuntimeException('mysqldump executable is not configured or available.');
        }

        $cfg = db_config();
        $command = [
            $mysqldump,
            '--host=' . $cfg['host'],
            '--port=' . $cfg['port'],
            '--user=' . $cfg['username'],
            '--single-transaction',
            '--routines',
            '--events',
            '--triggers',
            '--result-file=' . $plainPath,
            $cfg['database'],
        ];

        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, array_merge($_ENV, [
            'MYSQL_PWD' => $cfg['password'],
        ]));
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start mysqldump.');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('mysqldump failed: ' . substr(trim($stderr), 0, 400));
        }
        if (!is_file($plainPath) || filesize($plainPath) < 1) {
            throw new RuntimeException('mysqldump did not create a valid backup file.');
        }

        $plain = file_get_contents($plainPath);
        if ($plain === false) {
            throw new RuntimeException('Could not read the generated SQL backup.');
        }

        $key = backup_encryption_key();
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('Could not encrypt the backup.');
        }
        $encrypted = $iv . $ciphertext;
        if (file_put_contents($encryptedPath, $encrypted, LOCK_EX) === false) {
            throw new RuntimeException('Could not write encrypted backup storage.');
        }
        chmod($encryptedPath, 0600);

        $meta = [
            'sha256_plain' => hash('sha256', $plain),
            'sha256_cipher' => hash('sha256', $encrypted),
            'hmac' => hash_hmac('sha256', hash('sha256', $plain) . ':' . hash('sha256', $encrypted), $key),
            'created_at' => gmdate('c'),
        ];
        $metaPath = $encryptedPath . '.meta.json';
        if (file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('Could not write backup integrity metadata.');
        }
        chmod($metaPath, 0600);

        @unlink($plainPath);
        clearstatcache(true, $encryptedPath);
        $size = filesize($encryptedPath);
        backup_update_log($pdo, $logId, 'completed', is_int($size) ? $size : null);

        if (function_exists('log_audit')) {
            log_audit($pdo, 'database_backup_created', 'database_backup_logs', $logId,
                'Encrypted database backup created: ' . $name);
        }

        return ['success' => true, 'id' => $logId, 'name' => $name, 'size' => $size ?: 0];
    } catch (Throwable $e) {
        @unlink($plainPath);
        @unlink($encryptedPath);
        @unlink($encryptedPath . '.meta.json');
        backup_update_log($pdo, $logId, 'failed', null, backup_sanitized_error($e));
        if (function_exists('log_audit')) {
            log_audit($pdo, 'database_backup_failed', 'database_backup_logs', $logId,
                'Encrypted database backup creation failed');
        }
        return ['success' => false, 'id' => $logId, 'error' => backup_sanitized_error($e)];
    }
}

function backup_validate_file(PDO $pdo, int $backupId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, backup_name, storage_reference, status
         FROM database_backup_logs WHERE id = ? AND status = ?'
    );
    $stmt->execute([$backupId, 'completed']);
    $log = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($log)) {
        throw new RuntimeException('Backup was not found or is not completed.');
    }

    $encryptedPath = backup_private_path((string) $log['storage_reference']);
    $metaPath = $encryptedPath . '.meta.json';
    if (!is_file($encryptedPath) || !is_file($metaPath)) {
        throw new RuntimeException('Backup file or integrity metadata is missing.');
    }

    $meta = json_decode((string) file_get_contents($metaPath), true);
    $encrypted = file_get_contents($encryptedPath);
    if (!is_array($meta) || $encrypted === false) {
        throw new RuntimeException('Backup integrity metadata is invalid.');
    }

    $key = backup_encryption_key();
    $expectedPlain = (string) ($meta['sha256_plain'] ?? '');
    $cipherHash = hash('sha256', $encrypted);
    $expectedCipher = (string) ($meta['sha256_cipher'] ?? '');
    $expectedHmac = (string) ($meta['hmac'] ?? '');
    $actualHmac = hash_hmac('sha256', $expectedPlain . ':' . $cipherHash, $key);

    if (!hash_equals($expectedCipher, $cipherHash) || !hash_equals($expectedHmac, $actualHmac)) {
        throw new RuntimeException('Backup integrity validation failed.');
    }

    $iv = substr($encrypted, 0, 16);
    $ciphertext = substr($encrypted, 16);
    $plain = openssl_decrypt($ciphertext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($plain === false || !hash_equals($expectedPlain, hash('sha256', $plain))) {
        throw new RuntimeException('Backup decryption or plaintext validation failed.');
    }

    return ['log' => $log, 'encrypted_path' => $encryptedPath, 'plain' => $plain];
}

function backup_restore(PDO $pdo, int $backupId, ?int $initiatedBy): array
{
    $safety = backup_create($pdo, $initiatedBy, 'full', 'pre-restore-safety');
    if (!$safety['success']) {
        throw new RuntimeException('Restore aborted because the safety backup could not be created.');
    }

    $validated = backup_validate_file($pdo, $backupId);
    $plainPath = tempnam(backup_storage_root(), 'restore-');
    if ($plainPath === false) {
        throw new RuntimeException('Could not create a temporary restore file.');
    }
    chmod($plainPath, 0600);
    if (file_put_contents($plainPath, $validated['plain'], LOCK_EX) === false) {
        @unlink($plainPath);
        throw new RuntimeException('Could not prepare the restore file.');
    }

    $mysql = backup_find_executable('mysql');
    if ($mysql === null) {
        @unlink($plainPath);
        throw new RuntimeException('mysql executable is not configured or available.');
    }

    $cfg = db_config();
    $command = [
        $mysql,
        '--host=' . $cfg['host'],
        '--port=' . $cfg['port'],
        '--user=' . $cfg['username'],
        '--database=' . $cfg['database'],
    ];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, null, array_merge($_ENV, [
        'MYSQL_PWD' => $cfg['password'],
    ]));
    if (!is_resource($process)) {
        @unlink($plainPath);
        throw new RuntimeException('Could not start mysql restore.');
    }

    $plainHandle = fopen($plainPath, 'rb');
    if ($plainHandle === false) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        @unlink($plainPath);
        throw new RuntimeException('Could not read the validated restore file.');
    }
    stream_copy_to_stream($plainHandle, $pipes[0]);
    fclose($plainHandle);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    @unlink($plainPath);

    if ($exitCode !== 0) {
        throw new RuntimeException('Database restore failed: ' . substr(trim($stderr), 0, 400));
    }

    if (function_exists('log_audit')) {
        log_audit($pdo, 'database_restore_completed', 'database_backup_logs',
            (int) $validated['log']['id'],
            'Validated database backup restored; safety backup ID ' . (int) $safety['id']);
    }
    return ['success' => true, 'restored_id' => (int) $validated['log']['id'], 'safety_id' => (int) $safety['id']];
}

function backup_cleanup(PDO $pdo, int $retentionDays = 365, int $minimumKeep = 7): array
{
    $retentionDays = max(30, $retentionDays);
    $minimumKeep = max(1, $minimumKeep);

    $completed = $pdo->query(
        'SELECT id, backup_name, storage_reference, started_at
         FROM database_backup_logs
         WHERE status = "completed"
         ORDER BY started_at DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $protectedIds = [];
    foreach (array_slice($completed, 0, $minimumKeep) as $row) {
        $protectedIds[(int) $row['id']] = true;
    }

    $byMonth = [];
    foreach ($completed as $row) {
        $month = substr((string) $row['started_at'], 0, 7);
        if (!isset($byMonth[$month])) {
            $byMonth[$month] = (int) $row['id'];
        }
    }
    foreach ($byMonth as $id) {
        $protectedIds[$id] = true;
    }

    $deletedFiles = 0;
    $deletedLogRows = 0;
    $cutoff = date('Y-m-d H:i:s', time() - $retentionDays * 86400);

    foreach ($completed as $row) {
        $id = (int) $row['id'];
        if ((string) $row['started_at'] >= $cutoff || isset($protectedIds[$id])) {
            continue;
        }

        try {
            $path = backup_private_path((string) $row['storage_reference']);
            $fileExisted = is_file($path);
            $fileRemoved = !$fileExisted;
            if ($fileExisted) {
                $fileRemoved = @unlink($path);
            }
            if ($fileRemoved) {
                if (is_file($path . '.meta.json')) {
                    @unlink($path . '.meta.json');
                }
                $deletedFiles += $fileExisted ? 1 : 0;
                $stmt = $pdo->prepare('DELETE FROM database_backup_logs WHERE id = ?');
                $stmt->execute([$id]);
                $deletedLogRows += $stmt->rowCount();
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Backup] A protected or invalid backup record was skipped during cleanup.');
        }
    }

    $stmt = $pdo->prepare(
        'DELETE FROM database_backup_logs
         WHERE status = "failed" AND started_at < ?'
    );
    $stmt->execute([$cutoff]);
    $deletedFailedLogs = $stmt->rowCount();

    if (function_exists('log_audit')) {
        log_audit($pdo, 'database_backup_cleanup', 'database_backup_logs', null,
            "Recovery-aware cleanup removed {$deletedFiles} backup file(s) and {$deletedLogRows} completed log row(s)");
    }

    return [
        'deleted_files' => $deletedFiles,
        'deleted_log_rows' => $deletedLogRows,
        'deleted_failed_logs' => $deletedFailedLogs,
    ];
}
