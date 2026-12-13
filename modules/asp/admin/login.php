<?php
/**
 * ASP Admin Login (Chirag Bangal)
 * Authenticates against the shared `users` table (`role = 'admin'`).
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

if (current_asp_admin()) {
    redirect('applications.php');
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = post_str('username');
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        $stmt = $pdo->prepare(
            "SELECT id, role, username, name, email, password_hash, status, failed_logins, locked_until
             FROM users
             WHERE username = ? AND role = 'admin'
             LIMIT 1"
        );
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && $user['locked_until'] && strtotime((string) $user['locked_until']) > time()) {
            $error = 'Account is temporarily locked due to failed attempts. Please try again later.';
        } elseif (!$user || $user['status'] !== 'active' || !password_verify($password, (string) $user['password_hash'])) {
            if ($user) {
                $fails = (int) $user['failed_logins'] + 1;
                $lockUntil = $fails >= ASP_MAX_FAILED_LOGINS
                    ? date('Y-m-d H:i:s', time() + ASP_LOCK_MINUTES * 60)
                    : null;
                $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$fails, $lockUntil, (int) $user['id']]);
            }
            $error = 'Invalid admin credentials or inactive account.';
        } else {
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')
                ->execute([(int) $user['id']]);

            session_regenerate_id(true);
            $adminData = [
                'id'       => (int) $user['id'],
                'role'     => 'admin',
                'username' => $user['username'],
                'name'     => $user['name'],
                'email'    => $user['email'],
            ];
            $_SESSION['admin'] = $adminData;
            $_SESSION['user']  = $adminData;
            $_SESSION['admin_last_seen'] = time();

            asp_audit($pdo, 'asp_admin_login', 'users', (int) $user['id'], 'Signed into ASP admin');
            redirect('applications.php');
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Admin Login · Aapla Sarthi ASP</title>
<link rel="stylesheet" href="../assets/asp.css">
</head>
<body class="asp-admin-body">
<header class="asp-topbar">
  <div class="asp-topbar-inner">
    <a class="asp-brand" href="../index.php">
      <span class="asp-brand-mark" aria-hidden="true">AS</span>
      <span><strong>Aapla Sarthi</strong><small>ASP Admin Access</small></span>
    </a>
  </div>
</header>
<main class="asp-wrap">
  <section class="asp-card" style="max-width:420px;margin:2.5rem auto">
    <h1 style="margin-top:0;font-size:1.35rem">Admin Sign In</h1>
    <p class="asp-hint" style="margin-bottom:1rem">Restricted to authorised Aapla Sarthi administrators.</p>
    <?php foreach (take_flashes() as $f): ?>
      <div class="asp-alert asp-alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>
    <?php if ($error !== ''): ?>
      <div class="asp-alert asp-alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="login.php">
      <?= csrf_field() ?>
      <label class="asp-label" for="username">Username</label>
      <input class="asp-input" id="username" name="username" type="text" autocomplete="username" required value="<?= e($username) ?>">

      <label class="asp-label" for="password" style="margin-top:.8rem">Password</label>
      <input class="asp-input" id="password" name="password" type="password" autocomplete="current-password" required>

      <div class="asp-actions" style="margin-top:1.1rem">
        <button class="asp-btn asp-btn-blue" type="submit" style="width:100%">Sign In</button>
      </div>
    </form>
  </section>
</main>
</body>
</html>
