<?php
/**
 * Database backup and restore in plain PHP (no mysqldump / exec, which
 * shared cPanel hosting often blocks).
 *
 * Backups are gzip-compressed .sql files in storage/backups/, a private
 * folder: it is git-ignored and blocked from the web by its own .htaccess.
 * Every backup is recorded in the central database_backup_logs table.
 */

const BACKUP_HEADER = '-- Aapla Sarthi database backup';
const BACKUP_ROWS_PER_INSERT = 100;
// System logs: saved in every backup, but a restore keeps the current ones, so the
// audit trail and backup history are never rolled back.
const BACKUP_KEEP_ON_RESTORE = ['audit_logs', 'database_backup_logs'];

/** Absolute path of the private backup folder (created and locked down on first use). */
function backup_dir(): string
{
    $dir = PROJECT_ROOT . '/storage/backups';
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        throw new RuntimeException('Could not create the backup folder.');
    }
    // Never served by the web server, never committed to Git.
    if (!is_file("{$dir}/.htaccess")) {
        file_put_contents("{$dir}/.htaccess", "Require all denied\nDeny from all\n");
    }
    if (!is_file("{$dir}/.gitignore")) {
        file_put_contents("{$dir}/.gitignore", "*\n");
    }
    return $dir;
}

/** Absolute path for a stored backup, only if it is really inside the backup folder. */
function backup_file_path(string $storageReference): ?string
{
    $base = realpath(backup_dir());
    $file = realpath(PROJECT_ROOT . '/' . $storageReference);
    return ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) ? $file : null;
}

/** Removes DEFINER=`user`@`host` so the dump restores under a different cPanel user. */
function strip_definer(string $sql): string
{
    return preg_replace('/\sDEFINER\s*=\s*`[^`]*`@`[^`]*`/i', '', $sql);
}

/**
 * Writes a complete backup (all tables with data, views and triggers).
 * Returns the database_backup_logs id. Throws RuntimeException on failure
 * (the log row is then marked failed).
 */
function create_backup(PDO $pdo, ?int $adminId, string $label = 'backup'): int
{
    @set_time_limit(0);
    $name = 'aapla_sarthi_' . preg_replace('/[^a-z_]/', '', $label) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql.gz';
    $ref  = 'storage/backups/' . $name;
    $path = backup_dir() . '/' . $name;

    $pdo->prepare("INSERT INTO database_backup_logs (backup_name, storage_reference, backup_type, status, initiated_by)
                   VALUES (?, ?, 'full', 'started', ?)")->execute([$name, $ref, $adminId]);
    $logId = (int) $pdo->lastInsertId();

    $gz = null;
    try {
        $gz = gzopen($path, 'wb6');
        if (!$gz) {
            throw new RuntimeException('Could not write the backup file.');
        }
        $w = function (string $s) use ($gz): void {
            if (gzwrite($gz, $s) === false) {
                throw new RuntimeException('Could not write the backup file.');
            }
        };

        $db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $all = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        $tables = array_values(array_map(fn($r) => $r[0], array_filter($all, fn($r) => $r[1] === 'BASE TABLE')));
        $views  = array_values(array_map(fn($r) => $r[0], array_filter($all, fn($r) => $r[1] === 'VIEW')));
        $q = fn(string $id) => '`' . str_replace('`', '``', $id) . '`';

        $w(BACKUP_HEADER . "\n-- Database: {$db}\n-- Created: " . date('Y-m-d H:i:s') . "\n-- Tables: " . count($tables) . ", views: " . count($views) . "\n\n");
        $w("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n\n");

        foreach ($views as $v) {
            $w('DROP VIEW IF EXISTS ' . $q($v) . ";\n");
        }
        foreach ($tables as $t) {
            $w('DROP TABLE IF EXISTS ' . $q($t) . ";\n");
        }
        $w("\n");

        foreach ($tables as $t) {
            $create = $pdo->query('SHOW CREATE TABLE ' . $q($t))->fetch(PDO::FETCH_NUM)[1];
            $w("-- Table {$t}\n{$create};\n");
            $rows = $pdo->query('SELECT * FROM ' . $q($t), PDO::FETCH_ASSOC);
            $batch = [];
            foreach ($rows as $row) {
                if ($t === 'database_backup_logs' && (int) $row['id'] === $logId) {
                    // This backup's own entry is still being written; store it as completed.
                    $row['status'] = 'completed';
                    $row['completed_at'] = date('Y-m-d H:i:s');
                }
                $row = array_values($row);
                $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
                if (count($batch) === BACKUP_ROWS_PER_INSERT) {
                    $w('INSERT INTO ' . $q($t) . ' VALUES ' . implode(',', $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $w('INSERT INTO ' . $q($t) . ' VALUES ' . implode(',', $batch) . ";\n");
            }
            $w("\n");
        }

        foreach ($views as $v) {
            $create = strip_definer($pdo->query('SHOW CREATE VIEW ' . $q($v))->fetch(PDO::FETCH_NUM)[1]);
            $w("-- View {$v}\n{$create};\n\n");
        }

        $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll();
        if ($triggers) {
            $w("DELIMITER //\n");
            foreach ($triggers as $tr) {
                $create = strip_definer($pdo->query('SHOW CREATE TRIGGER ' . $q($tr['Trigger']))->fetch(PDO::FETCH_ASSOC)['SQL Original Statement']);
                $w('DROP TRIGGER IF EXISTS ' . $q($tr['Trigger']) . "//\n{$create}//\n");
            }
            $w("DELIMITER ;\n\n");
        }

        $w("SET UNIQUE_CHECKS = 1;\nSET FOREIGN_KEY_CHECKS = 1;\n-- End of backup\n");
        gzclose($gz);
        $gz = null;

        $pdo->prepare("UPDATE database_backup_logs SET status = 'completed', completed_at = NOW(), file_size_bytes = ? WHERE id = ?")
            ->execute([filesize($path), $logId]);
        return $logId;
    } catch (Throwable $ex) {
        if ($gz) {
            gzclose($gz);
        }
        @unlink($path);
        error_log('[aapla-admin] backup failed: ' . $ex);
        $pdo->prepare("UPDATE database_backup_logs SET status = 'failed', completed_at = NOW(), error_message = ? WHERE id = ?")
            ->execute([mb_substr($ex instanceof RuntimeException ? $ex->getMessage() : 'Database error while reading tables.', 0, 500), $logId]);
        throw new RuntimeException('Backup failed. The error has been logged.');
    }
}

/** True when the file starts with this tool's backup header (plain or gzip). */
function is_aapla_backup(string $path): bool
{
    $fp = @gzopen($path, 'rb');
    if (!$fp) {
        return false;
    }
    $first = (string) gzgets($fp, 200);
    gzclose($fp);
    return str_starts_with($first, BACKUP_HEADER);
}

/**
 * Returns true if SQL contains an unquoted semicolon outside string/identifier literals.
 */
function backup_has_unquoted_semicolon(string $sql): bool
{
    $len = strlen($sql);
    $quote = null;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($quote !== null) {
            if ($ch === '\\' && $quote !== '`') {
                $i++;
                continue;
            }
            if ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $i++;
                    continue;
                }
                $quote = null;
            }
            continue;
        }
        if ($ch === '\'' || $ch === '"' || $ch === '`') {
            $quote = $ch;
        } elseif ($ch === ';') {
            return true;
        }
    }
    return false;
}

/**
 * Validates one parsed backup SQL statement against the exact backup grammar.
 * Returns false if the statement targets a preserved table and must be skipped,
 * true if it is allowed to run, and throws RuntimeException on disallowed SQL.
 */
function backup_validate_statement(string $stmt, array $keepTables, string $delimiter = ';'): bool
{
    $clean = preg_replace('/\A(?:[ \t\r\n]+|--[^\r\n]*(?:\r?\n|$))+/', '', ltrim($stmt)) ?? ltrim($stmt);
    if ($clean === '') {
        return false;
    }

    if (preg_match('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b|\bLOAD\s+DATA\b|\bLOAD_FILE\s*\(/i', $clean)) {
        throw new RuntimeException('Disallowed file-access SQL construct inside backup file.');
    }

    $isTriggerDelimiter = ($delimiter !== ';');

    if (!$isTriggerDelimiter && preg_match('/^DROP TABLE IF EXISTS\s+`((?:[^`]|``)+)`$/i', $clean, $m)) {
        $tableName = str_replace('``', '`', $m[1]);
        return !in_array($tableName, $keepTables, true);
    }

    if (!$isTriggerDelimiter && preg_match('/^(?:CREATE TABLE|INSERT INTO)\s+`((?:[^`]|``)+)`/i', $clean, $m)) {
        if (backup_has_unquoted_semicolon($clean)) {
            throw new RuntimeException('Disallowed multi-statement SQL construct inside backup file.');
        }
        $tableName = str_replace('``', '`', $m[1]);
        return !in_array($tableName, $keepTables, true);
    }

    if (!$isTriggerDelimiter && preg_match('/^DROP VIEW IF EXISTS\s+`((?:[^`]|``)+)`$/i', $clean)) {
        return true;
    }
    if (!$isTriggerDelimiter && preg_match('/^CREATE(?:\s+(?:ALGORITHM\s*=\s*\w+|SQL SECURITY\s+(?:DEFINER|INVOKER)))*\s+VIEW\s+`((?:[^`]|``)+)`/i', $clean)) {
        if (backup_has_unquoted_semicolon($clean)) {
            throw new RuntimeException('Disallowed multi-statement SQL construct inside backup view.');
        }
        return true;
    }
    if (preg_match('/^DROP TRIGGER IF EXISTS\s+`((?:[^`]|``)+)`$/i', $clean)) {
        return true;
    }
    if (preg_match('/^CREATE(?:\s+DEFINER\s*=\s*\S+)?\s+TRIGGER\s+`((?:[^`]|``)+)`\s+(?:BEFORE|AFTER)\s+(?:INSERT|UPDATE|DELETE)\s+ON\s+`((?:[^`]|``)+)`/is', $clean, $tm)) {
        $triggerTable = str_replace('``', '`', $tm[2]);
        if (in_array($triggerTable, $keepTables, true)) {
            return false;
        }
        foreach ($keepTables as $kt) {
            if (preg_match('/\b' . preg_quote($kt, '/') . '\b/i', $clean)) {
                throw new RuntimeException('Disallowed trigger reference to preserved system table.');
            }
        }
        return true;
    }
    if (!$isTriggerDelimiter && preg_match('/^SET\s+(?:NAMES\s+utf8mb4|FOREIGN_KEY_CHECKS\s*=\s*[01]|UNIQUE_CHECKS\s*=\s*[01])$/i', $clean)) {
        return true;
    }

    throw new RuntimeException('Disallowed or unexpected SQL statement detected inside backup file.');
}

/**
 * Restores a backup made by create_backup(). Replaces every table, view and
 * trigger in the backup, except $keepTables (left as they are now).
 * Returns the number of statements run.
 */
function restore_backup(PDO $pdo, string $path, array $keepTables = []): int
{
    @set_time_limit(0);
    if (!is_aapla_backup($path)) {
        throw new RuntimeException('This file is not an Aapla Sarthi backup made by this page.');
    }
    $fp = gzopen($path, 'rb');
    $delimiter = ';';
    $buffer = '';
    $count = 0;
    try {
        while (($line = gzgets($fp)) !== false) {
            $trimmed = trim($line);
            if ($buffer === '') {
                if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                    continue;
                }
                if (preg_match('/^DELIMITER\s+(;|\/\/)$/i', $trimmed, $m)) {
                    $delimiter = $m[1];
                    continue;
                }
            }
            $buffer .= $line;
            // Values are escaped onto one line, so a statement ends where a line ends with the delimiter.
            if (str_ends_with($trimmed, $delimiter)) {
                $stmt = substr(rtrim($buffer), 0, -strlen($delimiter));
                $buffer = '';
                if (!backup_validate_statement($stmt, $keepTables, $delimiter)) {
                    continue;
                }
                $pdo->exec($stmt);
                $count++;
            }
        }
    } catch (PDOException $ex) {
        error_log('[aapla-admin] restore failed after ' . $count . ' statements: ' . $ex->getMessage());
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        throw new RuntimeException("Restore stopped after {$count} steps because of a database error. Use the safety backup to go back.");
    } finally {
        gzclose($fp);
    }
    if (trim($buffer) !== '') {
        throw new RuntimeException('The backup file is incomplete.');
    }
    return $count;
}
