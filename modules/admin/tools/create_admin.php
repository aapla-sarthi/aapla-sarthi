<?php
/**
 * Create (or reset the password of) an admin account. Command line only.
 *
 *   php modules/admin/tools/create_admin.php <email-or-mobile> [super_admin|admin]
 *
 * The password is typed at the prompt (not passed as an argument, so it
 * does not end up in shell history).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$script, $identifier, $requestedRole] = array_pad($argv, 3, null);
if (!$identifier) {
    fwrite(STDERR, "Usage: php {$script} <email-or-mobile> [super_admin|admin]\n");
    exit(1);
}
$requestedRole = strtolower((string) ($requestedRole ?: 'admin'));
if (!in_array($requestedRole, ['admin', 'super_admin'], true)) {
    fwrite(STDERR, "Role must be admin or super_admin.\n");
    exit(1);
}

$password = getenv('ADMIN_PASSWORD') ?: null;   // for scripted setups
if (!$password) {
    fwrite(STDOUT, 'Password (min 10 chars): ');
    if (DIRECTORY_SEPARATOR === '/') { shell_exec('stty -echo'); }
    $password = trim((string) fgets(STDIN));
    if (DIRECTORY_SEPARATOR === '/') { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
}
if (strlen($password) < 10) {
    fwrite(STDERR, "Password must be at least 10 characters.\n");
    exit(1);
}

$normalizedIdentifier = strtolower(trim($identifier));
$isEmail = filter_var($normalizedIdentifier, FILTER_VALIDATE_EMAIL) !== false;

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $pdo->prepare(
    'SELECT id FROM users WHERE email = ? OR mobile = ? LIMIT 1'
);
$stmt->execute([$isEmail ? $normalizedIdentifier : null, $isEmail ? null : trim($identifier)]);
$existingId = $stmt->fetchColumn();

if ($existingId !== false) {
    $userId = (int) $existingId;
    $pdo->prepare(
        'UPDATE users SET password_hash = ?, status = ?, failed_logins = 0, locked_until = NULL
         WHERE id = ?'
    )->execute([$hash, 'active', $userId]);
} else {
    $pdo->prepare(
        'INSERT INTO users (email, mobile, password_hash, status, failed_logins)
         VALUES (?, ?, ?, ?, 0)'
    )->execute([
        $isEmail ? $normalizedIdentifier : null,
        $isEmail ? null : trim($identifier),
        $hash,
        'active',
    ]);
    $userId = (int) $pdo->lastInsertId();
}

$pdo->beginTransaction();
try {
    $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE name = ? AND is_active = TRUE LIMIT 1');
    $roleStmt->execute([$requestedRole]);
    $roleId = $roleStmt->fetchColumn();
    if ($roleId === false) {
        throw new RuntimeException("Role '{$requestedRole}' is missing. Import database/seed.sql first.");
    }
    $assignStmt = $pdo->prepare(
        'INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)'
    );
    $assignStmt->execute([$userId, (int) $roleId]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

fwrite(STDOUT, "{$requestedRole} '{$identifier}' is ready.\n");
