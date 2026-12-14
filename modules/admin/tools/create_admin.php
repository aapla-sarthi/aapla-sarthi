<?php
/**
 * Create an admin account (or reset its password). Command line only.
 *
 *   php modules/admin/tools/create_admin.php <email> [mobile]
 *
 * The password is typed at the prompt (not passed as an argument, so it
 * does not end up in shell history). Uses the central users / roles /
 * user_roles tables; run database/schema.sql and database/seed.sql first.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$script, $email, $mobile] = array_pad($argv, 3, null);
$email = strtolower(trim((string) $email));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php {$script} <email> [mobile]\n");
    exit(1);
}
if ($mobile !== null && !preg_match('/^[6-9]\d{9}$/', $mobile)) {
    fwrite(STDERR, "Mobile must be a 10-digit number.\n");
    exit(1);
}

$roleId = $pdo->query("SELECT id FROM roles WHERE name = 'admin'")->fetchColumn();
if (!$roleId) {
    fwrite(STDERR, "The 'admin' role is missing. Import database/seed.sql first.\n");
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

$s = $pdo->prepare(
    "SELECT u.id, GROUP_CONCAT(r.name) AS roles FROM users u
     LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id
     WHERE u.email = ? GROUP BY u.id"
);
$s->execute([$email]);
$existing = $s->fetch();
if ($existing && $existing['roles'] && !in_array('admin', explode(',', $existing['roles']), true)) {
    fwrite(STDERR, "{$email} already belongs to a {$existing['roles']} account. Use another email.\n");
    exit(1);
}

$pdo->beginTransaction();
if ($existing) {
    $pdo->prepare("UPDATE users SET password_hash = ?, status = 'active' WHERE id = ?")
        ->execute([hash_user_password($password), $existing['id']]);
    $userId = (int) $existing['id'];
} else {
    $pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, 'active')")
        ->execute([$email, $mobile, hash_user_password($password)]);
    $userId = (int) $pdo->lastInsertId();
}
$pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$userId, $roleId]);
$pdo->commit();

fwrite(STDOUT, "Admin '{$email}' is ready.\n");
