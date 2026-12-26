<?php
require __DIR__ . '/includes/bootstrap.php';

if (current_admin()) {
    redirect('index.php');
}

$error = '';
$identifier = '';

/** Failed admin logins in the lock window, from this IP or for this account. */
function recent_failed_logins(PDO $pdo, ?int $userId): int
{
    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_logs
         WHERE action = 'admin_login_failed'
           AND created_at > (NOW() - INTERVAL " . ADMIN_LOCK_MINUTES . " MINUTE)
           AND (ip_address = ? OR (record_id IS NOT NULL AND record_id = ?))"
    );
    $s->execute([client_ip(), $userId === null ? null : (string) $userId]);
    return (int) $s->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $identifier = post('identifier');
    $password   = (string) ($_POST['password'] ?? '');

    // Admin accounts: users linked to the active 'admin' role, found by email or mobile.
    $stmt = $pdo->prepare(
        "SELECT u.* FROM users u
         JOIN user_roles ur ON ur.user_id = u.id
         JOIN roles r ON r.id = ur.role_id AND r.name = 'admin' AND r.is_active = 1
         WHERE u.email = ? OR u.mobile = ?
         LIMIT 1"
    );
    $stmt->execute([strtolower($identifier), $identifier]);
    $user = $stmt->fetch();
    $userId = $user ? (int) $user['id'] : null;

    if (recent_failed_logins($pdo, $userId) >= ADMIN_MAX_FAILED_LOGINS) {
        $error = 'Too many failed attempts. Try again after ' . ADMIN_LOCK_MINUTES . ' minutes.';
    } elseif ($user && $user['status'] === 'active' && verify_user_password($password, (string) $user['password_hash'])) {
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([hash_user_password($password), $userId]);
        }
        establish_authenticated_session([
            'id'           => $userId,
            'role'         => 'admin',
            'display_name' => (string) ($user['email'] ?: $user['mobile']),
            'status'       => 'active',
        ]);
        admin_audit($pdo, 'admin_login', 'users', $userId);
        redirect('index.php');
    } else {
        if (!$user) {
            // Keep timing similar whether or not the account exists.
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        }
        admin_audit($pdo, 'admin_login_failed', 'users', $userId, 'Login attempt: ' . mb_substr($identifier, 0, 100));
        $error = 'Wrong email/mobile or password.';
    }
}
$loggedOut = get('logged_out') === '1';
shared_header('Admin Login · Aapla Sarthi');
?>
<div class="admin-area login-page" lang="en">
  <form class="login-box" method="post" autocomplete="off">
    <img class="logo" src="assets/logo.jpg" alt="Aapla Sarthi logo" width="72" height="72">
    <h1>Aapla Sarthi Admin</h1>
    <p class="tag">One Card, Multiple Benefits</p>
    <?php if ($loggedOut): ?><div class="alert alert-info">You have been logged out.</div><?php endif; ?>
    <?php if (!empty($_SESSION['_security_timed_out'])): unset($_SESSION['_security_timed_out']); ?>
      <div class="alert alert-info">Your session expired. Please log in again.</div>
    <?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <label for="identifier">Email or mobile number</label>
    <input id="identifier" name="identifier" type="text" required autofocus value="<?= e($identifier) ?>">
    <label for="password">Password</label>
    <input id="password" name="password" type="password" required autocomplete="current-password">
    <button class="btn btn-blue" type="submit">Log in</button>
    <p style="text-align:center;margin:.85rem 0 0;font-size:.85rem">
      <a href="../../forgot_password.php">Forgot your password?</a>
    </p>
  </form>
</div>
<?php shared_footer();
