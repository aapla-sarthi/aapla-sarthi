<?php
/**
 * Aapla Sarthi - Shared Password Reset Confirmation (All 5 Roles)
 *
 * Verifies and consumes a single-use SHA-256 token in password_resets.
 */
declare(strict_types=1);

require_once __DIR__ . '/config/auth.php';

start_secure_session();

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$done = false;
$tokenValid = false;

try {
    $pdo = get_db_connection();
    if ($token !== '') {
        $tokenRow = verify_password_reset_token($pdo, $token);
        $tokenValid = $tokenRow !== null;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_valid_csrf();
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['confirm_password'] ?? '');

        if ($password !== $confirm) {
            $error = 'New password and confirmation do not match.';
        } elseif (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } else {
            $res = consume_password_reset_token($pdo, $token, $password);
            if ($res['success']) {
                $done = true;
                $tokenValid = false;
            } else {
                $error = (string) ($res['error'] ?? 'Unable to reset password.');
            }
        }
    }
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Reset Password] ' . $e->getMessage());
    $error = 'Password reset service is temporarily unavailable.';
}

$basePath = '';
$pageTitle = 'Set New Password';
$activeNav = '';
require_once __DIR__ . '/includes/header.php';
?>
<section class="section section-tint" style="padding:40px 0;min-height:65vh;">
  <div class="container" style="max-width:480px;">
    <div class="info-card" style="padding:28px;border-top:5px solid var(--yellow);background:#fff;border-radius:12px;">
      <h1 style="margin:0 0 8px;color:var(--blue);font-size:1.5rem;">Set New Password</h1>

      <?php if ($done): ?>
        <div style="padding:12px 14px;border-radius:8px;background:#e2f4e8;color:#0e5a2a;border:1px solid #b6e0c4;margin-bottom:16px;" role="status">
          Your password has been updated successfully. You can now log in with your new password.
        </div>
        <a href="modules/home/index.php" class="btn btn-primary" style="width:100%;">Go to Home &amp; Login</a>
      <?php else: ?>
        <?php if ($error !== ''): ?>
          <div style="padding:12px 14px;border-radius:8px;background:#fbe3e1;color:#7d1a14;border:1px solid #efb9b4;margin-bottom:14px;" role="alert">
            <?= e($error) ?>
          </div>
        <?php endif; ?>

        <?php if (!$tokenValid): ?>
          <div style="padding:12px 14px;border-radius:8px;background:#fff6cc;color:#6b4400;border:1px solid #e6c800;margin-bottom:16px;">
            This password reset link is missing, invalid, or expired.
          </div>
          <a href="forgot_password.php" class="btn btn-primary" style="width:100%;">Request a New Reset Link</a>
        <?php else: ?>
          <p style="margin:0 0 18px;color:var(--muted);font-size:.92rem;">
            Choose a strong password (minimum 8 characters).
          </p>
          <form method="post" action="reset_password.php">
            <?= csrf_input() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">

            <label for="password" style="display:block;font-weight:700;margin-bottom:6px;">New Password</label>
            <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password"
                   style="width:100%;padding:10px 12px;border:1px solid #c5ccd8;border-radius:8px;margin-bottom:12px;">

            <label for="confirm_password" style="display:block;font-weight:700;margin-bottom:6px;">Confirm New Password</label>
            <input id="confirm_password" name="confirm_password" type="password" required minlength="8" autocomplete="new-password"
                   style="width:100%;padding:10px 12px;border:1px solid #c5ccd8;border-radius:8px;margin-bottom:16px;">

            <button type="submit" class="btn btn-primary" style="width:100%;">Update Password</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php
require_once __DIR__ . '/includes/footer.php';
