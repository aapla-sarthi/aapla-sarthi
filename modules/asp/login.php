<?php
/**
 * Authorised Service Provider (ASP) Login (Team C).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';

start_secure_session();

if (is_logged_in() && current_user_role() === 'asp') {
    header('Location: dashboard.php', true, 302);
    exit;
}

$error = null;
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Enter your registered email/mobile and password.';
    } else {
        $res = attempt_login($identifier, $password, 'asp');
        if (!empty($res['success'])) {
            $pdo = get_db_connection();
            $uid = (int) ($res['user']['id'] ?? current_user_id() ?? 0);
            $spStmt = $pdo->prepare(
                "SELECT id, approval_status, activation_status
                   FROM service_providers
                  WHERE user_id = ? LIMIT 1"
            );
            $spStmt->execute([$uid]);
            $sp = $spStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sp || $sp['approval_status'] !== 'approved' || $sp['activation_status'] !== 'active') {
                logout_user();
                $error = 'Your Service Provider account is not currently approved and active.';
            } else {
                header('Location: dashboard.php', true, 302);
                exit;
            }
        } else {
            $error = (string) ($res['message'] ?? 'Invalid login credentials.');
        }
    }
}

$basePath = '../../';
$pageTitle = 'Service Provider Login';
$activeNav = 'providers';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:2.5rem 0">
  <div class="container" style="max-width:460px">
    <div style="background:#fff;border:1px solid #d9e1f0;border-top:5px solid #FFDF00;border-radius:12px;padding:1.75rem;box-shadow:0 8px 24px rgba(23,58,138,.08)">
      <h1 style="margin:0 0 .35rem;color:#173A8A;font-size:1.55rem">Authorised Service Provider Login</h1>
      <p style="margin:0 0 1.25rem;color:#475569">Sign in to verify memberships and manage discount entries.</p>

      <?php if ($error): ?>
        <div role="alert" style="background:#fbe3e1;border:1px solid #efb8b3;color:#7d1a14;padding:.75rem 1rem;border-radius:8px;margin-bottom:1rem">
          <?php echo as_e($error); ?>
        </div>
      <?php endif; ?>

      <form method="post" action="login.php" novalidate>
        <?php echo csrf_input(); ?>
        <div style="margin-bottom:1rem">
          <label for="identifier" style="display:block;font-weight:700;margin-bottom:.35rem">Registered Email or Mobile</label>
          <input id="identifier" name="identifier" type="text" required value="<?php echo as_e($identifier); ?>"
                 style="width:100%;padding:.65rem .8rem;border:1px solid #cbd5e1;border-radius:8px">
        </div>
        <div style="margin-bottom:1.25rem">
          <label for="password" style="display:block;font-weight:700;margin-bottom:.35rem">Password</label>
          <input id="password" name="password" type="password" required
                 style="width:100%;padding:.65rem .8rem;border:1px solid #cbd5e1;border-radius:8px">
        </div>
        <button type="submit" class="btn btn-primary" style="width:100%;background:#173A8A;color:#fff;padding:.7rem;border:0;border-radius:8px;font-weight:700;cursor:pointer">
          Log In to ASP Dashboard
        </button>
      </form>
      <p style="margin:1rem 0 0;font-size:.9rem;text-align:center">
        <a href="../../forgot_password.php">Forgot Password?</a> · <a href="apply.php">Apply as Service Provider</a>
      </p>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
