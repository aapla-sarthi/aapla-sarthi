<?php
/**
 * Authenticated Distributor Change Password Page (§18).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$distributor = dist_require_distributor($pdo, $distSchema);
$userId      = (int) ($distributor['user_id'] ?? 0);
$error       = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword     = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $pwErr = DistributorValidation::validatePassword($newPassword, $confirmPassword);
    if ($pwErr !== null) {
        $error = $pwErr;
    } else {
        $currentInstanceId = is_array($_SESSION['auth_user'] ?? null)
            ? trim((string) ($_SESSION['auth_user']['login_instance_id'] ?? ''))
            : '';
        $res = dist_change_password(
            $pdo,
            $userId,
            $currentPassword,
            $newPassword,
            $distSchema,
            $currentInstanceId !== '' ? $currentInstanceId : null
        );
        if ($res['success']) {
            regenerate_session_safely();
            dist_sync_login_instance_session_hash($pdo, $distSchema, true);
            unset($_SESSION['_csrf_token'], $_SESSION['_dist_csrf']);
            generate_csrf_token();
            dist_flash('success', 'Your password has been updated securely.');
            dist_redirect('change_password.php');
        }
        $error = (string) ($res['error'] ?? 'Could not update password.');
    }
}

dist_render_public_top('Change Password', 'password', $pdo, $distSchema, $distributor);
?>
<div class="auth-wrap">
  <section class="auth-card">
    <h1>Change Password</h1>
    <p class="hint">
      Account: <strong><?= e($distributor['distributor_code']) ?></strong> (<?= e($distributor['full_name']) ?>).
      Use at least 8 characters with letters and numbers.
    </p>

    <?php if ($error !== ''): ?>
      <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="change_password.php" autocomplete="off">
      <?= dist_csrf_field() ?>

      <label for="current_password">Current Password</label>
      <input id="current_password" name="current_password" type="password" required autocomplete="current-password">

      <label for="new_password">New Password</label>
      <input id="new_password" name="new_password" type="password" required minlength="8" autocomplete="new-password">

      <label for="confirm_password">Confirm New Password</label>
      <input id="confirm_password" name="confirm_password" type="password" required minlength="8" autocomplete="new-password">

      <div style="margin-top:1rem;display:flex;gap:.6rem;flex-wrap:wrap">
        <button type="submit" class="btn btn-primary">Update Password</button>
        <a href="index.php" class="btn btn-light">Back to Dashboard</a>
      </div>
    </form>
  </section>
</div>
<?php
dist_render_public_bottom();
