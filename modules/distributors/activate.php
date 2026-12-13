<?php
/**
 * Account Activation & Password Reset via single-use hashed token (§9.A, §18).
 * Replaces unsafe plaintext password generation or emailing.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['confirm_password'] ?? '');

    $pwErr = DistributorValidation::validatePassword($password, $confirm);
    if ($pwErr !== null) {
        $error = $pwErr;
    } else {
        $res = dist_consume_token_and_set_password($pdo, $token, $password, $distSchema);
        if ($res['success']) {
            dist_flash('success', 'Your Distributor password has been set. You can now log in.');
            dist_redirect('login.php');
        }
        $error = $res['error'];
    }
}

dist_render_public_top('Activate Account / Set Password', 'login');
?>
<div class="auth-wrap">
  <section class="auth-card">
    <h1>Set Distributor Password</h1>
    <p class="hint">Choose a strong password (minimum 8 characters, including at least one letter and one number).</p>

    <?php if ($error !== ''): ?>
      <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($token === ''): ?>
      <div class="alert alert-warn">No activation token was provided. Request a new reset link if needed.</div>
      <a href="forgot_password.php" class="btn btn-blue">Request Reset Link</a>
    <?php else: ?>
      <form method="post" action="activate.php">
        <?= dist_csrf_field() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">

        <label for="password">New Password</label>
        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password">

        <label for="confirm_password">Confirm Password</label>
        <input id="confirm_password" name="confirm_password" type="password" required minlength="8" autocomplete="new-password">

        <div style="margin-top:1rem">
          <button type="submit" class="btn btn-primary" style="width:100%">Activate &amp; Save Password</button>
        </div>
      </form>
    <?php endif; ?>
  </section>
</div>
<?php
dist_render_public_bottom();
