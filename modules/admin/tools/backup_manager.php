<?php
/**
 * CLI database backup maintenance.
 *
 * create: php modules/admin/tools/backup_manager.php create
 * cleanup: php modules/admin/tools/backup_manager.php cleanup
 * restore: php modules/admin/tools/backup_manager.php restore <backup-id>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/backup_lib.php';

$action = strtolower((string) ($argv[1] ?? ''));
$adminId = null;

try {
    if ($action === 'create') {
        $result = backup_create($pdo, $adminId, 'full', 'cli');
        if (!$result['success']) {
            fwrite(STDERR, "Backup failed: " . $result['error'] . "\n");
            exit(1);
        }
        fwrite(STDOUT, "Backup created: ID {$result['id']}.\n");
        exit(0);
    }

    if ($action === 'cleanup') {
        $result = backup_cleanup($pdo);
        fwrite(STDOUT,
            "Cleanup complete: {$result['deleted_files']} file(s), " .
            "{$result['deleted_log_rows']} completed log row(s), " .
            "{$result['deleted_failed_logs']} failed log row(s).\n");
        exit(0);
    }

    if ($action === 'restore') {
        $backupId = (int) ($argv[2] ?? 0);
        if ($backupId < 1) {
            throw new InvalidArgumentException('A completed backup ID is required.');
        }
        $result = backup_restore($pdo, $backupId, $adminId);
        fwrite(STDOUT, "Restore complete. Safety backup ID {$result['safety_id']}.\n");
        exit(0);
    }

    fwrite(STDERR, "Usage: backup_manager.php create|cleanup|restore <backup-id>\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, "Backup operation failed: " . backup_sanitized_error($e) . "\n");
    exit(1);
}
