<?php
/**
 * ASP Admin Login (Chirag Bangal)
 * Authenticates against Team G's shared users, user_roles, and roles tables.
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

if (current_asp_admin()) {
    redirect('applications.php');
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(post_str('email'));
    $password = (string) ($_POST['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $error = 'Enter your email address and password.';
    } else {
        $rateKey = hash('sha256', $email . '|' . client_ip());
        $attempt = $_SESSION['asp_login_attempts'][$rateKey] ?? ['count' => 0, 'locked_until' => 0];
        if ((int) ($attempt['locked_until'] ?? 0) > time()) {
            $error = 'Account is temporarily locked due to failed attempts. Please try again later.';
        } else {
            $stmt = $pdo->prepare(
                "SELECT u.id, u.email, u.password_hash, u.status
                 FROM users u
                 JOIN user_roles ur ON ur.user_id = u.id
                 JOIN roles r ON r.id = ur.role_id
                 WHERE LOWER(u.email) = ? AND r.name = 'admin' AND r.is_active = 1
                 LIMIT 1"
            );
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || $user['status'] !== 'active' || !password_verify($password, (string) $user['password_hash'])) {
                $attempt['count'] = (int) ($attempt['count'] ?? 0) + 1;
                if ($attempt['count'] >= ASP_MAX_FAILED_LOGINS) {
                    $attempt['count'] = 0;
                    $attempt['locked_until'] = time() + ASP_LOCK_MINUTES * 60;
                }
                $_SESSION['asp_login_attempts'][$rateKey] = $attempt;
                $error = 'Invalid admin credentials or inactive account.';
            } else {
                unset($_SESSION['asp_login_attempts'][$rateKey]);
                if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
                }
                $identity = [
                    'id' => (int) $user['id'],
                    'role' => 'admin',
                    'display_name' => $email,
                    'status' => (string) $user['status'],
                ];
                if (function_exists('establish_authenticated_session')) {
                    establish_authenticated_session($identity);
                } else {
                    session_regenerate_id(true);
                    $_SESSION['auth_user'] = $identity;
                }
                $adminData = [
                    'id'       => (int) $user['id'],
                    'role'     => 'admin',
                    'name'     => $email,
                    'email'    => $email,
                ];
                $_SESSION['admin'] = $adminData;
                $_SESSION['user']  = $adminData;
                $_SESSION['admin_last_seen'] = time();

                asp_audit($pdo, 'asp_admin_login', 'users', (int) $user['id'], 'Signed into ASP admin');
                redirect('applications.php');
            }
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
      <label class="asp-label" for="email">Email</label>
      <input class="asp-input" id="email" name="email" type="email" autocomplete="username" required value="<?= e($email) ?>">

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
