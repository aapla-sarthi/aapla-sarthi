<?php
/**
 * Aapla Sarthi - Shared Password Reset Request (All 5 Roles)
 *
 * Uses central password_resets table, email_templates_lib ('password_reset'),
 * and send_logged_email() (email_logs). Anti-enumeration & CSRF protected.
 */
declare(strict_types=1);

require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/modules/admin/includes/email_templates_lib.php';
require_once __DIR__ . '/modules/notifications/includes/notifications_lib.php';

start_secure_session();

$submitted = !empty($_SESSION['pw_reset_submitted']);
unset($_SESSION['pw_reset_submitted']);

$devLink = $_SESSION['pw_reset_dev_link'] ?? null;
unset($_SESSION['pw_reset_dev_link']);

$error = (string) ($_SESSION['pw_reset_error'] ?? '');
unset($_SESSION['pw_reset_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $_SESSION['pw_reset_error'] = 'Please enter a valid registered email address.';
        header('Location: forgot_password.php', true, 303);
        exit;
    }

    // Server-side DB + session throttle: max 5 reset requests per 15 minutes per IP / target.
    $clientIp = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $now = time();
    $attempts = array_values(array_filter(
        is_array($_SESSION['pw_reset_attempts'] ?? null) ? $_SESSION['pw_reset_attempts'] : [],
        static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) <= 900
    ));
    $dbLimited = false;
    try {
        $pdo = get_db_connection();
        $rlKey = 'pwreset:' . substr(hash('sha256', $email), 0, 24);
        if ($clientIp !== '') {
            $rlStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE module = 'auth_rate_limit'
                   AND action = 'password_reset_attempt'
                   AND created_at > (NOW() - INTERVAL 15 MINUTE)
                   AND (record_id = ? OR ip_address = ?)"
            );
            $rlStmt->execute([$rlKey, $clientIp]);
        } else {
            $rlStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs
                 WHERE module = 'auth_rate_limit'
                   AND action = 'password_reset_attempt'
                   AND created_at > (NOW() - INTERVAL 15 MINUTE)
                   AND record_id = ?"
            );
            $rlStmt->execute([$rlKey]);
        }
        $dbLimited = ((int) $rlStmt->fetchColumn()) >= 5;
        if (!$dbLimited) {
            log_audit($pdo, 'password_reset_attempt', 'auth_rate_limit', $rlKey, 'Password reset attempt');
        }
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Password Reset] Rate check warning: ' . $e->getMessage());
    }
    if (count($attempts) >= 5 || $dbLimited) {
        $_SESSION['pw_reset_error'] = 'Too many reset requests. Please wait a few minutes and try again.';
        header('Location: forgot_password.php', true, 303);
        exit;
    }
    $attempts[] = $now;
    $_SESSION['pw_reset_attempts'] = $attempts;

    try {
        $pdo = get_db_connection();
        $stmt = $pdo->prepare(
            "SELECT id, email, status
             FROM users
             WHERE LOWER(email) = :email
               AND status NOT IN ('blocked', 'rejected')
             LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if ($user) {
            $uid = (int) $user['id'];
            $rawToken = create_password_reset_token($pdo, $uid, 3600);

            $baseUrl = app_config('url');
            $relUrl = app_url('reset_password.php?token=' . urlencode($rawToken));
            $resetUrl = (is_string($baseUrl) && $baseUrl !== '')
                ? rtrim($baseUrl, '/') . '/reset_password.php?token=' . urlencode($rawToken)
                : $relUrl;

            $mail = email_template($pdo, 'password_reset', [
                'name'       => (string) $user['email'],
                'reset_link' => $resetUrl,
                'expires_in' => '60 minutes',
            ]);
            if ($mail !== null) {
                send_logged_email($pdo, (string) $user['email'], (string) $user['email'], $mail['subject'], $mail['body'], 'password_reset', $uid);
            }

            log_audit($pdo, 'password_reset_requested', 'password_resets', $uid, 'Reset link issued');

            if (app_config('is_development')) {
                $_SESSION['pw_reset_dev_link'] = 'reset_password.php?token=' . urlencode($rawToken);
            }
        }
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Password Reset] ' . $e->getMessage());
    }

    $_SESSION['pw_reset_submitted'] = true;
    header('Location: forgot_password.php', true, 303);
    exit;
}

$basePath = '';
$pageTitle = 'Forgot Password';
$activeNav = '';
require_once __DIR__ . '/includes/header.php';
?>
<section class="section section-tint" style="padding:40px 0;min-height:65vh;">
  <div class="container" style="max-width:480px;">
    <div class="info-card" style="padding:28px;border-top:5px solid var(--yellow);background:#fff;border-radius:12px;">
      <h1 style="margin:0 0 8px;color:var(--blue);font-size:1.5rem;">Reset Your Password</h1>
      <p style="margin:0 0 18px;color:var(--muted);font-size:.92rem;">
        Enter your registered email address. If an eligible account exists, we will send a single-use password reset link.
      </p>

      <?php if ($error !== ''): ?>
        <div style="padding:12px 14px;border-radius:8px;background:#fbe3e1;color:#7d1a14;border:1px solid #efb9b4;margin-bottom:14px;" role="alert">
          <?= e($error) ?>
        </div>
      <?php endif; ?>

      <?php if ($submitted): ?>
        <div style="padding:12px 14px;border-radius:8px;background:#e2f4e8;color:#0e5a2a;border:1px solid #b6e0c4;margin-bottom:14px;" role="status">
          If an eligible account matches that email address, password reset instructions have been sent.
        </div>
        <?php if (is_string($devLink) && $devLink !== ''): ?>
          <div style="padding:12px 14px;border-radius:8px;background:#fff6cc;color:#6b4400;border:1px solid #e6c800;margin-bottom:14px;word-break:break-all;">
            <strong>Development mode link:</strong> <a href="<?= e($devLink) ?>"><?= e($devLink) ?></a>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <form method="post" action="forgot_password.php">
        <?= csrf_input() ?>
        <label for="email" style="display:block;font-weight:700;margin-bottom:6px;">Registered Email Address</label>
        <input id="email" name="email" type="email" required autocomplete="email" placeholder="you@example.com"
               style="width:100%;padding:10px 12px;border:1px solid #c5ccd8;border-radius:8px;margin-bottom:14px;">
        <button type="submit" class="btn btn-primary" style="width:100%;">Send Reset Link</button>
      </form>

      <p style="margin:16px 0 0;font-size:.88rem;text-align:center;">
        <a href="modules/home/index.php">&larr; Back to Home</a>
      </p>
    </div>
  </div>
</section>
<?php
require_once __DIR__ . '/includes/footer.php';
