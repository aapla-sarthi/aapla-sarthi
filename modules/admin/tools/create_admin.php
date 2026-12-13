<?php
/**
 * Create (or reset the password of) an admin account. Command line only.
 *
 *   php modules/admin/tools/create_admin.php <username> "<Full Name>" [email]
 *
 * The password is typed at the prompt (not passed as an argument, so it
 * does not end up in shell history).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$script, $username, $name, $email] = array_pad($argv, 4, null);
if (!$username || !$name) {
    fwrite(STDERR, "Usage: php {$script} <username> \"<Full Name>\" [email]\n");
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9_.-]{3,60}$/', $username)) {
    fwrite(STDERR, "Username must be 3-60 characters: letters, digits, _ . -\n");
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

$existing = $pdo->prepare('SELECT role FROM users WHERE username = ?');
$existing->execute([$username]);
$role = $existing->fetchColumn();
if ($role !== false && $role !== 'admin') {
    fwrite(STDERR, "Username '{$username}' already belongs to a {$role} account. Pick another.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $pdo->prepare(
    "INSERT INTO users (role, username, name, email, password_hash, status)
     VALUES ('admin', ?, ?, ?, ?, 'active')
     ON DUPLICATE KEY UPDATE name = VALUES(name), email = VALUES(email),
       password_hash = VALUES(password_hash), status = 'active', failed_logins = 0, locked_until = NULL"
);
$stmt->execute([$username, $name, $email, $hash]);
fwrite(STDOUT, "Admin '{$username}' is ready.\n");
