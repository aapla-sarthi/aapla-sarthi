<?php
/**
 * Anti-enumeration Distributor Password Reset Request (§18).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$submitted = false;
$rateLimited = false;
$devLink = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $submitted = true;

    $clientIp = function_exists('auth_client_ip') ? auth_client_ip() : substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ipBucket = $clientIp !== '' ? ('distfp_ip:' . substr(hash('sha256', $clientIp), 0, 28)) : 'distfp_ip:unknown';
    $emailBucket = $email !== '' ? ('distfp_id:' . substr(hash('sha256', $email), 0, 28)) : '';
    $globalBucket = 'distfp_global';
    $rlAllowed = true;

    if (function_exists('auth_rate_limit_check')) {
        $dims = [
            ['bucket' => $ipBucket, 'max' => 5, 'progressive' => false],
            ['bucket' => $globalBucket, 'max' => 50, 'progressive' => false],
        ];
        if ($emailBucket !== '') {
            $dims[] = ['bucket' => $emailBucket, 'max' => 5, 'progressive' => false];
        }
        $rl = auth_rate_limit_check($pdo, 'dist_fp', $dims, 900);
        if (!$rl['allowed']) {
            $rlAllowed = false;
            $rateLimited = true;
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'distributor_pwreset_rate_limited', 'distributors', 'Distributor forgot-password rate limit reached', null);
            }
        }
    }

    if (
        $rlAllowed
        && $email !== ''
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && in_array($distSchema->userSchemaMode(), ['admin_draft', 'rbac_tables'], true)
        && ($distSchema->hasTable('distributor_tokens') || $distSchema->hasTable('password_resets'))
    ) {
        if (function_exists('auth_rate_limit_hit')) {
            auth_rate_limit_hit($pdo, 'dist_fp', array_filter([$ipBucket, $emailBucket, $globalBucket]), null);
        }

        if ($distSchema->userSchemaMode() === 'rbac_tables') {
            $distMap = $distSchema->distributorMap();
            $distNameCol = $distMap['name_col'];
            $roleActiveFilter = $distSchema->hasColumn('roles', 'is_active') ? ' AND r.is_active = 1' : '';
            $stmt = $pdo->prepare(
                "SELECT u.id AS user_id, d.id AS dist_id, d.distributor_code, d.{$distNameCol} AS dist_name
                 FROM users u
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'distributor'{$roleActiveFilter}
                 INNER JOIN distributors d ON d.user_id = u.id
                 WHERE u.email = ?
                   AND u.status = 'active'
                   AND d.approval_status = 'approved'
                   AND d.activation_status = 'active'
                 LIMIT 1"
            );
        } else {
            $stmt = $pdo->prepare(
                "SELECT u.id AS user_id, d.id AS dist_id, d.distributor_code, COALESCE(d.full_name, u.name, 'Distributor') AS dist_name
                 FROM users u
                 INNER JOIN distributors d ON d.user_id = u.id
                 WHERE u.email = ? AND u.role = 'distributor'
                 LIMIT 1"
            );
        }
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        if ($row) {
            $rawToken = dist_issue_user_token(
                $pdo,
                (int) $row['user_id'],
                (int) $row['dist_id'],
                'password_reset',
                3600,
                $distSchema
            );

            if ($rawToken !== null) {
                $resetRel = 'activate.php?token=' . $rawToken;
                $canonicalResetUrl = function_exists('app_canonical_url')
                    ? app_canonical_url('modules/distributors/' . $resetRel)
                    : ('modules/distributors/' . $resetRel);
                dist_send_templated_notification(
                    $pdo,
                    $distSchema,
                    $email,
                    'password_reset',
                    [
                        'name'       => (string) ($row['dist_name'] ?? 'Distributor'),
                        'reset_link' => $canonicalResetUrl,
                        'expires_in' => '60 minutes',
                    ],
                    'Aapla Sarthi Distributor Password Reset',
                    "A password reset was requested for Distributor {$row['distributor_code']}.\n"
                    . "Reset link (valid 60 minutes): {$canonicalResetUrl}",
                    (int) $row['user_id']
                );
                dist_audit($pdo, 'distributor_password_reset_requested', 'users', (int) $row['user_id'], 'Reset token issued', (int) $row['user_id']);

                if (dist_is_dev()) {
                    $devLink = $resetRel;
                }
            }
        }
    } elseif ($rlAllowed && function_exists('auth_rate_limit_hit')) {
        auth_rate_limit_hit($pdo, 'dist_fp', [$ipBucket, $globalBucket], null);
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
        <?= $rateLimited
            ? 'Too many reset requests were submitted recently. Please wait a few minutes before trying again.'
            : 'If an approved Distributor account matches that email, password reset instructions have been sent.' ?>
      </div>
      <?php if ($devLink !== null): ?>
        <div class="alert alert-warn" style="overflow-wrap:anywhere;word-break:break-all;">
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
