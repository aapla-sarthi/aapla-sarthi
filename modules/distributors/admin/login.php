<?php
/**
 * Admin Login for Team E controls (uses central RBAC + login_instances session tracking).
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

dist_clear_legacy_session_keys();
if (is_logged_in() && current_user_role() === 'admin') {
    $currentAdminId = (int) (current_user_id() ?? 0);
    if (dist_user_has_active_role($pdo, $distSchema, $currentAdminId, 'admin')) {
        dist_redirect('approvals.php');
    }
    dist_logout_distributor();
    start_secure_session();
    dist_clear_legacy_session_keys();
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $username = dist_post('username');
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Enter your admin email or mobile number and password.';
    } elseif ($distSchema->userSchemaMode() !== 'rbac_tables') {
        $error = 'Central admin RBAC schema is unavailable.';
    } else {
        $hasLockoutCols = $distSchema->hasColumn('users', 'failed_logins') && $distSchema->hasColumn('users', 'locked_until');
        $roleActiveFilter = $distSchema->hasColumn('roles', 'is_active') ? ' AND r.is_active = 1' : '';
        $stmt = $pdo->prepare(
            "SELECT u.*
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'admin'{$roleActiveFilter}
             WHERE (u.email = ? OR u.mobile = ?)
             LIMIT 1"
        );
        $stmt->execute([strtolower($username), $username]);
        $user = $stmt->fetch();

        $auditLocked = false;
        if (!$hasLockoutCols && $distSchema->auditTable() === 'audit_logs') {
            $failStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE action = 'admin_login_failed'
                   AND created_at > (NOW() - INTERVAL " . DIST_LOCK_MINUTES . " MINUTE)
                   AND (ip_address = ? OR (record_id IS NOT NULL AND record_id = ?))"
            );
            $failStmt->execute([dist_client_ip(), $user ? (string) $user['id'] : null]);
            $auditLocked = ((int) $failStmt->fetchColumn()) >= DIST_MAX_FAILED_LOGINS;
        }

        $locked = $auditLocked || ($hasLockoutCols && $user && !empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time());
        if ($locked) {
            $error = 'Too many failed attempts. Try again after ' . DIST_LOCK_MINUTES . ' minutes.';
        } elseif ($user && strtolower((string) $user['status']) === 'active' && !empty($user['password_hash']) && password_verify($password, (string) $user['password_hash'])) {
            $updSets = [];
            if ($hasLockoutCols) {
                $updSets[] = 'failed_logins = 0';
                $updSets[] = 'locked_until = NULL';
            }
            if ($distSchema->hasColumn('users', 'last_login_at')) {
                $updSets[] = 'last_login_at = NOW()';
            }
            if ($updSets !== []) {
                $pdo->prepare('UPDATE users SET ' . implode(', ', $updSets) . ' WHERE id = ?')
                    ->execute([(int) $user['id']]);
            }

            $displayName = (string) ($user['name'] ?? $user['email'] ?? $user['mobile'] ?? 'Admin');
            establish_authenticated_session([
                'id'           => (int) $user['id'],
                'role'         => 'admin',
                'display_name' => $displayName,
                'status'       => 'active',
            ]);
            dist_clear_legacy_session_keys();
            unset($_SESSION['admin_last_seen'], $_SESSION['_csrf_token']);
            generate_csrf_token();
            dist_audit($pdo, 'admin_login', 'users', (int) $user['id'], 'Admin logged into Team E controls', (int) $user['id']);
            dist_redirect('approvals.php');
        } else {
            if (!$user) {
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            } elseif ($hasLockoutCols) {
                $fails = (int) ($user['failed_logins'] ?? 0) + 1;
                $lockUntil = $fails >= DIST_MAX_FAILED_LOGINS
                    ? date('Y-m-d H:i:s', time() + DIST_LOCK_MINUTES * 60)
                    : null;
                $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$lockUntil ? 0 : $fails, $lockUntil, (int) $user['id']]);
            }
            dist_audit(
                $pdo,
                'admin_login_failed',
                'users',
                $user ? (int) $user['id'] : null,
                'Failed Team E admin login attempt'
            );
            $error = 'Invalid admin username/email or password.';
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
      <label for="username">Admin Username or Email</label>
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
