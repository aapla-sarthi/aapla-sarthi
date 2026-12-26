<?php
/**
 * Distributor Login (§9.A, §15, §18).
 *
 * Security controls:
 * - CSRF verification
 * - Timing-safe password verification (dummy hash when account missing)
 * - Account lockout after 5 failed attempts for 15 minutes
 * - Verifies BOTH users.status === 'active' AND distributors approval status === 'approved'
 * - Session ID regeneration on successful login
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// Redirect immediately if already authenticated as an approved distributor via central auth.
dist_clear_legacy_session_keys();
if (is_logged_in() && current_user_role() === 'distributor') {
    $loggedUid = (int) (current_user_id() ?? 0);
    if ($loggedUid > 0 && dist_find_active_distributor_by_user_id($pdo, $loggedUid, $distSchema) !== null) {
        dist_redirect('index.php');
    }
    dist_logout_distributor();
    start_secure_session();
    dist_clear_legacy_session_keys();
}

$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();

    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Enter your Distributor ID or email along with your password.';
    } elseif ($distSchema->userSchemaMode() !== 'rbac_tables') {
        $error = 'Central distributor RBAC schema is unavailable.';
    } else {
        $user = null;
        $dist = null;
        $hasLockoutCols = $distSchema->hasColumn('users', 'failed_logins') && $distSchema->hasColumn('users', 'locked_until');
        $roleActiveFilter = $distSchema->hasColumn('roles', 'is_active') ? ' AND r.is_active = 1' : '';

        $stmt = $pdo->prepare(
            "SELECT u.*, d.id AS dist_id
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'distributor'{$roleActiveFilter}
             LEFT JOIN distributors d ON d.user_id = u.id
             WHERE (u.email = ? OR d.distributor_code = ?)
             LIMIT 1"
        );
        $stmt->execute([strtolower($identifier), strtoupper($identifier)]);
        $user = $stmt->fetch();

        $auditLocked = false;
        if ($distSchema->hasTable('audit_logs')) {
            $clientIp = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
            if ($clientIp !== '' || $user) {
                $failStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM audit_logs
                     WHERE action = 'distributor_login_failed'
                       AND created_at > (NOW() - INTERVAL " . DIST_LOCK_MINUTES . " MINUTE)
                       AND ((? <> '' AND ip_address = ?) OR (record_id IS NOT NULL AND record_id = ?))"
                );
                $failStmt->execute([$clientIp, $clientIp, $user ? (string) $user['id'] : '__none__']);
                $auditLocked = ((int) $failStmt->fetchColumn()) >= DIST_MAX_FAILED_LOGINS;
            }
        }

        $locked = $auditLocked || ($hasLockoutCols && $user && !empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time());

        if ($locked) {
            $error = 'Too many failed login attempts. Please try again after ' . DIST_LOCK_MINUTES . ' minutes.';
        } elseif ($user && !empty($user['password_hash']) && password_verify($password, (string) $user['password_hash'])) {
            $dist = dist_find_active_distributor_by_user_id($pdo, (int) $user['id'], $distSchema);

            if (strtolower((string) $user['status']) !== 'active' || $dist === null) {
                $error = 'Your Distributor account is pending approval, not activated yet, or suspended.';
                dist_audit($pdo, 'distributor_login_blocked', 'users', (int) $user['id'], 'Unapproved or inactive distributor login attempt', (int) $user['id']);
            } else {
                if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
                }
                if ($hasLockoutCols && $distSchema->hasColumn('users', 'last_login_at')) {
                    $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')
                        ->execute([(int) $user['id']]);
                }

                dist_establish_distributor_session($user, $dist);
                dist_audit($pdo, 'distributor_login', 'users', (int) $user['id'], 'Distributor logged in: ' . $dist['distributor_code'], (int) $user['id']);
                dist_redirect('index.php');
            }
        } else {
            if (!$user) {
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
                dist_audit($pdo, 'distributor_login_failed', 'users', null, 'Failed login attempt for unknown distributor', null);
            } elseif ($hasLockoutCols) {
                $fails = (int) ($user['failed_logins'] ?? 0) + 1;
                $lockUntil = $fails >= DIST_MAX_FAILED_LOGINS
                    ? date('Y-m-d H:i:s', time() + DIST_LOCK_MINUTES * 60)
                    : null;
                $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$lockUntil ? 0 : $fails, $lockUntil, (int) $user['id']]);
                dist_audit($pdo, 'distributor_login_failed', 'users', (int) $user['id'], $lockUntil ? 'Account locked after failed attempts' : null, (int) $user['id']);
            } else {
                dist_audit($pdo, 'distributor_login_failed', 'users', (int) $user['id'], 'Failed login attempt', (int) $user['id']);
            }
            $error = 'Invalid credentials or account not yet activated.';
        }
    }
}

dist_render_public_top('Distributor Login', 'login');
?>
<div class="auth-wrap">
  <section class="auth-card">
    <h1 style="text-align:center">Distributor Login</h1>
    <p class="hint" style="text-align:center;margin-bottom:1rem">Sign in with your Distributor ID (e.g. <code>DIS0001</code>) or registered email.</p>

    <?php if ($error !== ''): ?>
      <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="login.php" autocomplete="off">
      <?= dist_csrf_field() ?>

      <label for="identifier">Distributor ID or Email</label>
      <input id="identifier" name="identifier" type="text" required autofocus value="<?= e($identifier) ?>" placeholder="DIS0001 or name@example.com">

      <label for="password">Password</label>
      <input id="password" name="password" type="password" required autocomplete="current-password">

      <div style="margin-top:1rem">
        <button type="submit" class="btn btn-blue" style="width:100%">Log In to Dashboard</button>
      </div>
    </form>

    <div style="margin-top:1rem;display:flex;justify-content:space-between;flex-wrap:wrap;gap:.5rem;font-size:.86rem">
      <a href="forgot_password.php">Forgot / Reset Password?</a>
      <a href="register.php">New Distributor? Apply here</a>
    </div>
  </section>
</div>
<?php
dist_render_public_bottom();
