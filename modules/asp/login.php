<?php
/**
 * Authorised Service Provider (ASP) Portal Login
 * Uses central config/auth.php (attempt_login with 'asp' role).
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

$recordDiscount = get_str('next') === 'discount';
if (function_exists('is_logged_in') && is_logged_in() && function_exists('current_user_role') && current_user_role() === 'asp') {
    redirect($recordDiscount ? 'discount-entry.php' : 'dashboard.php');
}

$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $identifier = post_str('identifier');
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Enter your registered email/mobile number (or ASP code) and password.';
    } else {
        // Resolve ASP code -> linked user email/mobile if an ASP code was typed.
        $lookup = $identifier;
        if (preg_match('/^ASP[A-Z0-9-]+$/i', $identifier)) {
            $cStmt = $pdo->prepare(
                'SELECT COALESCE(NULLIF(u.email, \'\'), u.mobile) AS login_id
                 FROM service_providers sp
                 INNER JOIN users u ON u.id = sp.user_id
                 WHERE UPPER(sp.asp_code) = UPPER(?)
                 LIMIT 1'
            );
            $cStmt->execute([$identifier]);
            $mapped = $cStmt->fetchColumn();
            if ($mapped) {
                $lookup = (string) $mapped;
            }
        }

        $res = attempt_login($lookup, $password, 'asp');
        if ($res['success']) {
            redirect($recordDiscount ? 'discount-entry.php' : 'dashboard.php');
        }
        $error = (string) ($res['message'] ?? 'Invalid ASP credentials or unapproved account.');
    }
}

asp_render_public_top('Service Provider Login', 'login');
?>
<section class="asp-card asp-card-narrow" style="max-width:460px;margin:2rem auto">
  <h1 style="margin-top:0">Authorised Service Provider Login</h1>
  <p class="asp-hint" style="margin-bottom:1rem"><?= $recordDiscount ? 'Sign in to record a member discount.' : 'Sign in with your approved ASP email, mobile number, or ASP Code.' ?></p>

  <?php if ($error !== ''): ?>
    <div class="asp-alert asp-alert-error" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" action="login.php<?= $recordDiscount ? '?next=discount' : '' ?>" novalidate>
    <?= csrf_field() ?>
    <div style="margin-bottom:.9rem">
      <label class="asp-label" for="identifier">Email / Mobile / ASP Code</label>
      <input class="asp-input" id="identifier" name="identifier" type="text" required autocomplete="username" value="<?= e($identifier) ?>">
    </div>
    <div style="margin-bottom:1rem">
      <label class="asp-label" for="password">Password</label>
      <input class="asp-input" id="password" name="password" type="password" required autocomplete="current-password">
    </div>
    <div class="asp-actions" style="justify-content:space-between;align-items:center">
      <button class="asp-btn asp-btn-blue" type="submit">Sign In</button>
      <a href="../../forgot_password.php">Forgot password?</a>
    </div>
  </form>

  <hr style="border:0;border-top:1px solid #e2e8f0;margin:1.25rem 0">
  <p class="asp-meta" style="margin:0">New clinic or business? <a href="apply.php">Apply as an Authorised Service Provider</a></p>
</section>
<?php
asp_render_public_bottom();
