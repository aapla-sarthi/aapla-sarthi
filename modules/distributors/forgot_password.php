<?php
/**
 * Anti-enumeration Distributor Password Reset Request (§18).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$submitted = false;
$devLink = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $submitted = true;

    $hasDistTokens = $distSchema->hasTable('distributor_tokens');
    $hasCentralResets = $distSchema->hasTable('password_resets');

    if (
        $email !== ''
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && in_array($distSchema->userSchemaMode(), ['admin_draft', 'rbac_tables'], true)
        && ($hasDistTokens || $hasCentralResets)
    ) {
        if ($distSchema->userSchemaMode() === 'rbac_tables') {
            $stmt = $pdo->prepare(
                "SELECT u.id AS user_id, d.id AS dist_id, d.distributor_code
                 FROM users u
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'distributor'
                 INNER JOIN distributors d ON d.user_id = u.id
                 WHERE u.email = ?
                 LIMIT 1"
            );
        } else {
            $stmt = $pdo->prepare(
                "SELECT u.id AS user_id, d.id AS dist_id, d.distributor_code
                 FROM users u
                 INNER JOIN distributors d ON d.user_id = u.id
                 WHERE u.email = ? AND u.role = 'distributor'
                 LIMIT 1"
            );
        }
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        if ($row) {
            if ($hasDistTokens) {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = date('Y-m-d H:i:s', time() + 3600);

                $pdo->prepare("UPDATE distributor_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = 'password_reset' AND used_at IS NULL")
                    ->execute([(int) $row['user_id']]);
                $pdo->prepare(
                    "INSERT INTO distributor_tokens (user_id, distributor_id, purpose, token_hash, expires_at)
                     VALUES (?, ?, 'password_reset', ?, ?)"
                )->execute([(int) $row['user_id'], (int) $row['dist_id'], $tokenHash, $expiresAt]);
            } elseif (function_exists('create_password_reset_token')) {
                $rawToken = create_password_reset_token($pdo, (int) $row['user_id'], 3600, 'password_reset');
            } else {
                $rawToken = '';
            }

            if ($rawToken !== '') {
                dist_send_notification(
                    $email,
                    'Aapla Sarthi Distributor Password Reset',
                    "A password reset was requested for Distributor {$row['distributor_code']}.\n"
                    . "Reset link (valid 60 minutes): activate.php?token={$rawToken}",
                    'distributor_password_reset',
                    (int) $row['user_id']
                );
                dist_audit($pdo, 'distributor_password_reset_requested', 'users', (int) $row['user_id'], 'Reset token issued', (int) $row['user_id']);

                if (dist_is_dev()) {
                    $devLink = 'activate.php?token=' . $rawToken;
                }
            }
        }
    }
}

dist_render_public_top('Forgot Password', 'login');
?>
<div class="auth-wrap">
  <section class="auth-card">
    <h1>Reset Distributor Password</h1>
    <p class="hint">Enter your registered Distributor email address to receive a single-use password reset link.</p>

    <?php if ($submitted): ?>
      <div class="alert alert-info" role="status">
        If an approved Distributor account matches that email, password reset instructions have been sent.
      </div>
      <?php if ($devLink !== null): ?>
        <div class="alert alert-warn">
          <strong>Development mode helper:</strong> <a href="<?= e($devLink) ?>"><?= e($devLink) ?></a>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <form method="post" action="forgot_password.php">
      <?= dist_csrf_field() ?>
      <label for="email">Registered Email</label>
      <input id="email" name="email" type="email" required placeholder="name@example.com">
      <div style="margin-top:1rem">
        <button type="submit" class="btn btn-blue" style="width:100%">Send Reset Instructions</button>
      </div>
    </form>

    <p style="margin-top:1rem;font-size:.86rem"><a href="login.php">← Back to Distributor Login</a></p>
  </section>
</div>
<?php
dist_render_public_bottom();
