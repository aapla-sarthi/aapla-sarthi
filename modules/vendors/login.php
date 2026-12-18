<?php
/**
 * Authorised Vendor Login (Team F + central config/auth.php)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

if (is_logged_in() && current_user_role() === 'vendor') {
    header('Location: dashboard.php', true, 303);
    exit;
}

$error = '';
$identifier = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_valid_csrf();
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Enter your registered email, mobile number, or Vendor Code and password.';
    } else {
        $pdo = get_db_connection();
        $lookup = $identifier;

        // Allow login by Vendor Code (e.g., VEN0001) mapped to linked user account.
        if (preg_match('/^VEN[A-Z0-9-]+$/i', $identifier)) {
            $stmt = $pdo->prepare(
                "SELECT COALESCE(NULLIF(u.email, ''), u.mobile) AS login_id
                 FROM vendors v
                 INNER JOIN users u ON u.id = v.user_id
                 WHERE UPPER(v.vendor_code) = UPPER(?)
                 LIMIT 1"
            );
            $stmt->execute([$identifier]);
            $mapped = $stmt->fetchColumn();
            if ($mapped) {
                $lookup = (string) $mapped;
            }
        }

        $res = attempt_login($lookup, $password, 'vendor');
        if ($res['success']) {
            header('Location: dashboard.php', true, 303);
            exit;
        }
        $error = (string) ($res['message'] ?? 'Invalid vendor credentials or account not approved.');
    }
}

$basePath = '../../';
$pageTitle = 'Authorised Vendor Login | Aapla Sarthi';
$activeNav = '';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:36px 0;background:#EDF1F8;min-height:68vh;">
  <div class="container" style="max-width:460px;">
    <div style="background:#fff;border:1px solid #DDE4F0;border-top:5px solid #173A8A;border-radius:14px;padding:28px;box-shadow:0 8px 24px rgba(15,42,107,.08);">
      <h1 style="margin:0 0 6px;color:#173A8A;font-size:1.5rem;">Authorised Vendor Login</h1>
      <p style="margin:0 0 18px;color:#5A6478;font-size:.92rem;">Sign in with your approved Vendor email, mobile number, or Vendor Code.</p>

      <?php if ($error !== ''): ?>
        <div role="alert" style="background:#fbe3e1;border:1px solid #efb9b4;color:#7d1a14;padding:10px 14px;border-radius:8px;margin-bottom:14px;font-weight:600;">
          <?php echo e($error); ?>
        </div>
      <?php endif; ?>

      <form method="post" action="login.php" novalidate>
        <?php echo csrf_input(); ?>
        <div style="margin-bottom:14px;">
          <label for="identifier" style="display:block;font-weight:700;margin-bottom:6px;color:#1A2540;">Email / Mobile / Vendor Code</label>
          <input id="identifier" name="identifier" type="text" required autocomplete="username"
                 value="<?php echo e($identifier); ?>"
                 style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:15px;">
        </div>
        <div style="margin-bottom:16px;">
          <label for="password" style="display:block;font-weight:700;margin-bottom:6px;color:#1A2540;">Password</label>
          <input id="password" name="password" type="password" required autocomplete="current-password"
                 style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:15px;">
        </div>
        <button type="submit" class="btn btn-primary btn-block" style="margin-bottom:12px;">Sign In</button>
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;font-size:.88rem;">
          <a href="../../forgot_password.php">Forgot password?</a>
          <a href="register.php">New Vendor Registration</a>
        </div>
      </form>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php';
