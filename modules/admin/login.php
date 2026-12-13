<?php
require __DIR__ . '/includes/bootstrap.php';

if (current_admin()) {
    redirect('index.php');
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = post('username');
    $password = (string) ($_POST['password'] ?? '');

    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND role = 'admin' LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    $locked = $user && $user['locked_until'] && strtotime($user['locked_until']) > time();

    if ($locked) {
        $error = 'Too many failed attempts. Try again after ' . ADMIN_LOCK_MINUTES . ' minutes.';
    } elseif ($user && $user['status'] === 'active' && password_verify($password, $user['password_hash'])) {
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')
            ->execute([$user['id']]);

        session_regenerate_id(true);
        $_SESSION['admin'] = ['id' => (int) $user['id'], 'name' => $user['name'], 'username' => $user['username']];
        $_SESSION['admin_last_seen'] = time();
        unset($_SESSION['csrf']);
        admin_audit($pdo, 'admin_login', 'users', $user['id']);
        redirect('index.php');
    } else {
        if (!$user) {
            // Keep timing similar whether or not the username exists.
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        } else {
            $fails = (int) $user['failed_logins'] + 1;
            $lockUntil = $fails >= ADMIN_MAX_FAILED_LOGINS
                ? date('Y-m-d H:i:s', time() + ADMIN_LOCK_MINUTES * 60) : null;
            $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                ->execute([$lockUntil ? 0 : $fails, $lockUntil, $user['id']]);
            admin_audit($pdo, 'admin_login_failed', 'users', $user['id'], $lockUntil ? 'Account locked' : null);
        }
        $error = 'Wrong username or password.';
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Admin Login · Aapla Sarthi</title>
<link rel="icon" href="assets/logo.jpg">
<link rel="stylesheet" href="assets/admin.css">
</head>
<body>
<div class="login-page">
  <form class="login-box" method="post" autocomplete="off">
    <img class="logo" src="assets/logo.jpg" alt="Aapla Sarthi logo" width="72" height="72">
    <h1>Aapla Sarthi Admin</h1>
    <p class="tag">One Card, Multiple Benefits</p>
    <?php foreach (take_flashes() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <label for="username">Username</label>
    <input id="username" name="username" type="text" required autofocus value="<?= e($username) ?>">
    <label for="password">Password</label>
    <input id="password" name="password" type="password" required autocomplete="current-password">
    <button class="btn btn-blue" type="submit">Log in</button>
  </form>
</div>
</body>
</html>
