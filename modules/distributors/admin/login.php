<?php
/**
 * Admin Login Fallback for Team E local testing (compatible with Team G users table).
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (
    !empty($_SESSION['admin']['id'])
    || (function_exists('current_user_role') && current_user_role() === 'admin')
) {
    dist_redirect('approvals.php');
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $username = dist_post('username');
    $password = (string) ($_POST['password'] ?? '');

    if ($distSchema->userSchemaMode() !== 'admin_draft') {
        $error = 'Admin users table requires password_hash and role columns.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND role = 'admin' LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        $locked = $user && !empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time();
        if ($locked) {
            $error = 'Too many failed attempts. Try again after ' . DIST_LOCK_MINUTES . ' minutes.';
        } elseif ($user && strtolower((string) $user['status']) === 'active' && password_verify($password, (string) $user['password_hash'])) {
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')
                ->execute([(int) $user['id']]);
            session_regenerate_id(true);
            $_SESSION['admin'] = [
                'id'       => (int) $user['id'],
                'name'     => (string) $user['name'],
                'username' => (string) $user['username'],
            ];
            $_SESSION['admin_last_seen'] = time();
            unset($_SESSION['_dist_csrf']);
            dist_audit($pdo, 'admin_login', 'users', (int) $user['id'], 'Admin logged into Team E controls', (int) $user['id']);
            dist_redirect('approvals.php');
        } else {
            if (!$user) {
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            } else {
                $fails = (int) ($user['failed_logins'] ?? 0) + 1;
                $lockUntil = $fails >= DIST_MAX_FAILED_LOGINS
                    ? date('Y-m-d H:i:s', time() + DIST_LOCK_MINUTES * 60)
                    : null;
                $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$lockUntil ? 0 : $fails, $lockUntil, (int) $user['id']]);
            }
            $error = 'Invalid admin username or password.';
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Admin Login · Team E Distributor Module</title>
<link rel="stylesheet" href="../assets/distributors.css">
</head>
<body>
<div class="auth-wrap">
  <section class="auth-card">
    <h1 style="text-align:center">Aapla Sarthi Admin</h1>
    <p class="hint" style="text-align:center">Distributor Approvals &amp; Commission Settlement</p>
    <?php dist_render_flashes(); ?>
    <?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="login.php" autocomplete="off">
      <?= dist_csrf_field() ?>
      <label for="username">Admin Username</label>
      <input id="username" name="username" type="text" required autofocus value="<?= e($username) ?>">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" required autocomplete="current-password">
      <div style="margin-top:1rem">
        <button type="submit" class="btn btn-blue" style="width:100%">Log In</button>
      </div>
    </form>
  </section>
</div>
</body>
</html>
