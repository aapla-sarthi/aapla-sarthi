<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

if (!function_exists('as_e')) {
    function as_e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}

const VENDOR_LOGIN_MAX_ATTEMPTS = 5;
const VENDOR_LOGIN_LOCK_SECONDS = 900;
const VENDOR_LOGIN_DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

if (is_logged_in()) {
    if (current_user_role() === 'vendor') {
        header('Location: dashboard.php', true, 302);
        exit;
    }

    deny_unauthorized_access(
        403,
        'Access denied. Your current account role does not have permission to access the Authorised Vendor Portal.'
    );
}

function vendor_login_redirect_with_flash(string $type, string $message, string $oldIdentifier = ''): never
{
    $_SESSION['vendor_auth_flash'] = [
        'type' => $type,
        'message' => $message,
    ];

    if ($oldIdentifier !== '') {
        $_SESSION['vendor_login_old_identifier'] = mb_substr($oldIdentifier, 0, 190);
    } else {
        unset($_SESSION['vendor_login_old_identifier']);
    }

    header('Location: login.php', true, 303);
    exit;
}

function vendor_request_meta(): array
{
    return [
        'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        'method' => substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10),
    ];
}

function vendor_login_record_audit(
    PDO $pdo,
    ?int $userId,
    string $action,
    string $recordId,
    array $details
): void {
    try {
        $meta = vendor_request_meta();
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs
               (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
             VALUES
               (:user_id, :action, "vendors", :record_id, NULL, :new_values, :ip_address, :user_agent, :request_method)'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':action' => mb_substr($action, 0, 100),
            ':record_id' => mb_substr($recordId, 0, 100),
            ':new_values' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip_address' => $meta['ip'] !== '' ? $meta['ip'] : null,
            ':user_agent' => $meta['user_agent'] !== '' ? $meta['user_agent'] : null,
            ':request_method' => $meta['method'] !== '' ? $meta['method'] : null,
        ]);
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Vendor Login Audit] ' . $e->getMessage());
    }
}

function vendor_login_remaining_lock_seconds(PDO $pdo, string $rateKey): int
{
    $now = time();
    $rl = $_SESSION['vendor_login_rl'] ?? null;
    $sessionRemaining = 0;

    if (is_array($rl)) {
        $lockedUntil = (int) ($rl['locked_until'] ?? 0);
        if ($lockedUntil > $now) {
            $sessionRemaining = $lockedUntil - $now;
        }
    }

    $dbRemaining = 0;
    try {
        $meta = vendor_request_meta();
        $ip = $meta['ip'];

        if ($ip !== '') {
            $lastOkStmt = $pdo->prepare(
                'SELECT COALESCE(MAX(id), 0)
                 FROM audit_logs
                 WHERE module = "vendors"
                   AND action = "vendor_login_rl_reset"
                   AND record_id = :rate_ok
                   AND ip_address = :ip_ok
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 900 SECOND)'
            );
            $lastOkStmt->bindValue(':ip_ok', $ip, PDO::PARAM_STR);
            $lastOkStmt->bindValue(':rate_ok', $rateKey, PDO::PARAM_STR);
            $lastOkStmt->execute();
            $lastSuccessId = (int) $lastOkStmt->fetchColumn();

            $failStmt = $pdo->prepare(
                'SELECT
                   COUNT(*) AS fail_count,
                   TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MAX(created_at), INTERVAL 900 SECOND)) AS remaining_seconds
                 FROM audit_logs
                 WHERE module = "vendors"
                   AND action = "vendor_login_failed"
                   AND record_id = :rate_key
                   AND ip_address = :ip_fail
                   AND id > :last_ok_id
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 900 SECOND)'
            );
            $failStmt->bindValue(':rate_key', $rateKey, PDO::PARAM_STR);
            $failStmt->bindValue(':ip_fail', $ip, PDO::PARAM_STR);
            $failStmt->bindValue(':last_ok_id', $lastSuccessId, PDO::PARAM_INT);
            $failStmt->execute();
            $row = $failStmt->fetch();

            $failCount = (int) ($row['fail_count'] ?? 0);
            $remainingDb = (int) ($row['remaining_seconds'] ?? 0);
            if ($failCount >= VENDOR_LOGIN_MAX_ATTEMPTS && $remainingDb > 0) {
                $dbRemaining = $remainingDb;
            }
        }
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Vendor Rate Limit] ' . $e->getMessage());
    }

    return max($sessionRemaining, $dbRemaining);
}

function vendor_login_register_failure(): int
{
    $now = time();
    $rl = $_SESSION['vendor_login_rl'] ?? null;

    if (
        !is_array($rl)
        || ($now - (int) ($rl['window_start'] ?? 0)) > VENDOR_LOGIN_LOCK_SECONDS
        || ((int) ($rl['locked_until'] ?? 0) > 0 && (int) $rl['locked_until'] <= $now)
    ) {
        $rl = [
            'attempts' => 0,
            'window_start' => $now,
            'locked_until' => 0,
        ];
    }

    $rl['attempts'] = (int) $rl['attempts'] + 1;
    if ($rl['attempts'] >= VENDOR_LOGIN_MAX_ATTEMPTS) {
        $rl['locked_until'] = $now + VENDOR_LOGIN_LOCK_SECONDS;
    }

    $_SESSION['vendor_login_rl'] = $rl;
    return max(0, (int) $rl['locked_until'] - $now);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_valid_csrf();

    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        vendor_login_redirect_with_flash(
            'danger',
            'Please enter your Vendor ID, email, or mobile number along with your password.',
            $identifier
        );
    }

    if (mb_strlen($identifier) > 190 || strlen($password) > 256) {
        vendor_login_redirect_with_flash(
            'danger',
            'Invalid login input length.',
            mb_substr($identifier, 0, 190)
        );
    }

    try {
        $pdo = get_db_connection();
    } catch (RuntimeException $e) {
        error_log('[Aapla Sarthi Vendor Login DB] ' . $e->getMessage());
        vendor_login_redirect_with_flash(
            'danger',
            'Authentication service is temporarily unavailable. Please try again shortly.',
            $identifier
        );
    }

    $normalizedIdentifier = strtolower($identifier);
    $rateKey = 'rl:' . substr(hash('sha256', $normalizedIdentifier), 0, 40);

    $lockedSeconds = vendor_login_remaining_lock_seconds($pdo, $rateKey);
    if ($lockedSeconds > 0) {
        $waitMinutes = max(1, (int) ceil($lockedSeconds / 60));
        vendor_login_redirect_with_flash(
            'danger',
            'Too many failed login attempts. Please wait ' . $waitMinutes . ' minute(s) before trying again.',
            $identifier
        );
    }

    $identCode = strtoupper($identifier);
    $identEmail = strtolower($identifier);
    $digitsOnly = preg_replace('/\D+/', '', $identifier) ?? '';
    $identMobile = (strlen($digitsOnly) === 10) ? $digitsOnly : $identifier;

    $stmt = $pdo->prepare(
        'SELECT
           v.id AS vendor_id,
           v.user_id,
           v.vendor_code,
           v.business_name,
           v.contact_person,
           v.contact_number,
           v.email AS vendor_email,
           v.approval_status,
           v.activation_status,
           u.email AS user_email,
           u.mobile AS user_mobile,
           u.password_hash,
           u.status AS user_status
         FROM vendors v
         LEFT JOIN users u ON u.id = v.user_id
         WHERE v.vendor_code = :v_code
            OR LOWER(v.email) = :v_email
            OR v.contact_number = :v_mobile
            OR LOWER(u.email) = :u_email
            OR u.mobile = :u_mobile
         ORDER BY (v.vendor_code = :o_code) DESC,
                  (LOWER(u.email) = :o_email OR u.mobile = :o_mobile) DESC,
                  (v.approval_status = "approved") DESC, (v.activation_status = "active") DESC, v.id DESC
         LIMIT 1'
    );
    // vendors.contact_number / vendors.email are not unique in the schema; unique identifiers
    // (vendor code, users.email, users.mobile) are ranked first so a shared contact number
    // can never resolve a login to the wrong vendor.
    $stmt->execute([
        ':v_code' => $identCode,
        ':v_email' => $identEmail,
        ':v_mobile' => $identMobile,
        ':u_email' => $identEmail,
        ':u_mobile' => $identMobile,
        ':o_code' => $identCode,
        ':o_email' => $identEmail,
        ':o_mobile' => $identMobile,
    ]);
    $account = $stmt->fetch();

    if (!$account) {
        $otherUserStmt = $pdo->prepare(
            'SELECT id, password_hash, status
             FROM users
             WHERE LOWER(email) = :other_email OR mobile = :other_mobile
             LIMIT 1'
        );
        $otherUserStmt->execute([
            ':other_email' => $identEmail,
            ':other_mobile' => $identMobile,
        ]);
        $otherUser = $otherUserStmt->fetch();

        $hashToCheck = ($otherUser && !empty($otherUser['password_hash']))
            ? (string) $otherUser['password_hash']
            : VENDOR_LOGIN_DUMMY_HASH;
        $passwordOk = verify_user_password($password, $hashToCheck);

        if ($otherUser && $passwordOk) {
            vendor_login_record_audit($pdo, (int) $otherUser['id'], 'vendor_login_blocked', $rateKey, [
                'reason' => 'non_vendor_role_or_no_vendor_profile',
            ]);
            vendor_login_redirect_with_flash(
                'danger',
                'Access denied. This portal is restricted to Authorised Vendors only.',
                $identifier
            );
        }

        $lockNow = vendor_login_register_failure();
        vendor_login_record_audit(
            $pdo,
            $otherUser ? (int) $otherUser['id'] : null,
            'vendor_login_failed',
            $rateKey,
            ['reason' => 'invalid_credentials']
        );

        $msg = $lockNow > 0
            ? 'Too many failed login attempts. Login is temporarily locked for ' . max(1, (int) ceil($lockNow / 60)) . ' minute(s).'
            : 'Invalid login credentials.';
        vendor_login_redirect_with_flash('danger', $msg, $identifier);
    }

    if ($account['user_id'] === null || empty($account['password_hash'])) {
        verify_user_password($password, VENDOR_LOGIN_DUMMY_HASH);
        $lockNow = vendor_login_register_failure();
        vendor_login_record_audit($pdo, null, 'vendor_login_failed', $rateKey, [
            'vendor_id' => (int) $account['vendor_id'],
            'reason' => 'unprovisioned_vendor_account',
            'approval_status' => (string) $account['approval_status'],
        ]);

        if ($lockNow > 0) {
            vendor_login_redirect_with_flash(
                'danger',
                'Too many failed login attempts. Login is temporarily locked for ' . max(1, (int) ceil($lockNow / 60)) . ' minute(s).',
                $identifier
            );
        }

        if ($account['approval_status'] === 'pending') {
            vendor_login_redirect_with_flash(
                'warning',
                'Your Authorised Vendor application is still pending Admin approval. Login credentials are issued after approval.',
                $identifier
            );
        }

        vendor_login_redirect_with_flash(
            'danger',
            'Your Authorised Vendor account is not active or has not been approved yet.',
            $identifier
        );
    }

    $userId = (int) $account['user_id'];
    $vendorId = (int) $account['vendor_id'];

    if (!verify_user_password($password, (string) $account['password_hash'])) {
        $lockNow = vendor_login_register_failure();
        vendor_login_record_audit($pdo, $userId, 'vendor_login_failed', $rateKey, [
            'vendor_id' => $vendorId,
            'reason' => 'wrong_password',
        ]);

        $msg = $lockNow > 0
            ? 'Too many failed login attempts. Login is temporarily locked for ' . max(1, (int) ceil($lockNow / 60)) . ' minute(s).'
            : 'Invalid login credentials.';
        vendor_login_redirect_with_flash('danger', $msg, $identifier);
    }

    $rolesStmt = $pdo->prepare(
        'SELECT r.name
         FROM user_roles ur
         INNER JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = :user_id
           AND r.is_active = 1'
    );
    $rolesStmt->execute([':user_id' => $userId]);
    $activeRoles = array_map(
        static fn ($roleName): string => strtolower(trim((string) $roleName)),
        $rolesStmt->fetchAll(PDO::FETCH_COLUMN)
    );

    if (!in_array('vendor', $activeRoles, true)) {
        vendor_login_record_audit($pdo, $userId, 'vendor_login_blocked', (string) $vendorId, [
            'reason' => 'missing_active_vendor_role',
            'roles' => $activeRoles,
        ]);
        vendor_login_redirect_with_flash(
            'danger',
            'Access denied. Your account does not hold an active Authorised Vendor role.',
            $identifier
        );
    }

    $approvalStatus = (string) $account['approval_status'];
    $activationStatus = (string) $account['activation_status'];
    $userStatus = (string) $account['user_status'];

    if ($approvalStatus === 'pending') {
        vendor_login_record_audit($pdo, $userId, 'vendor_login_blocked', (string) $vendorId, ['reason' => 'vendor_pending']);
        vendor_login_redirect_with_flash(
            'warning',
            'Your Authorised Vendor application is pending Admin review.',
            $identifier
        );
    }

    if ($approvalStatus === 'rejected' || $userStatus === 'rejected') {
        vendor_login_record_audit($pdo, $userId, 'vendor_login_blocked', (string) $vendorId, ['reason' => 'vendor_rejected']);
        vendor_login_redirect_with_flash(
            'danger',
            'Your Authorised Vendor application has been rejected. Contact Admin support for assistance.',
            $identifier
        );
    }

    if ($activationStatus === 'blocked' || $userStatus === 'blocked') {
        vendor_login_record_audit($pdo, $userId, 'vendor_login_blocked', (string) $vendorId, ['reason' => 'vendor_suspended']);
        vendor_login_redirect_with_flash(
            'danger',
            'Your Authorised Vendor account is currently suspended. Please contact Admin support.',
            $identifier
        );
    }

    if ($approvalStatus !== 'approved' || $activationStatus !== 'active' || $userStatus !== 'active') {
        vendor_login_record_audit($pdo, $userId, 'vendor_login_blocked', (string) $vendorId, [
            'reason' => 'account_inactive',
            'approval_status' => $approvalStatus,
            'activation_status' => $activationStatus,
            'user_status' => $userStatus,
        ]);
        vendor_login_redirect_with_flash(
            'danger',
            'Your Authorised Vendor account is currently inactive. Please contact Admin support.',
            $identifier
        );
    }

    if (password_needs_rehash((string) $account['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = hash_user_password($password);
        $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id')
            ->execute([':password_hash' => $newHash, ':id' => $userId]);
    }

    unset($_SESSION['vendor_login_rl'], $_SESSION['vendor_login_old_identifier'], $_SESSION['_security_timed_out']);

    establish_authenticated_session([
        'id' => $userId,
        'role' => 'vendor',
        'display_name' => (string) $account['business_name'],
        'status' => 'active',
    ]);

    vendor_login_record_audit($pdo, $userId, 'vendor_login', (string) $vendorId, [
        'vendor_code' => (string) $account['vendor_code'],
        'event' => 'login_success',
    ]);
    vendor_login_record_audit($pdo, $userId, 'vendor_login_rl_reset', $rateKey, ['event' => 'rate_limit_reset']);

    header('Location: dashboard.php', true, 303);
    exit;
}

$flash = $_SESSION['vendor_auth_flash'] ?? null;
$oldIdentifier = (string) ($_SESSION['vendor_login_old_identifier'] ?? '');
$sessionTimedOut = !empty($_SESSION['_security_timed_out']);

unset(
    $_SESSION['vendor_auth_flash'],
    $_SESSION['vendor_login_old_identifier'],
    $_SESSION['_security_timed_out']
);

if (!is_array($flash) && $sessionTimedOut) {
    $flash = [
        'type' => 'warning',
        'message' => 'Your session expired due to inactivity. Please log in again.',
    ];
}

$basePath = '../../';
$pageTitle = 'Authorised Vendor Login';
require_once __DIR__ . '/../../includes/header.php';
?>

<style>
  .vp-shell {
    max-width: 500px;
    margin: 36px auto;
    padding: 0 16px;
  }
  .vp-box {
    background: #ffffff;
    border: 1px solid #dce3f0;
    border-radius: 14px;
    padding: 28px;
    box-shadow: 0 8px 24px rgba(15, 42, 107, 0.07);
  }
  .vp-tag {
    display: inline-block;
    background: #eef4ff;
    color: #173a8a;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.06em;
    padding: 4px 10px;
    border-radius: 999px;
    margin-bottom: 10px;
  }
  .vp-heading {
    margin: 0 0 6px;
    font-size: 22px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sub {
    margin: 0 0 20px;
    font-size: 13.5px;
    color: #5a6478;
  }
  .vp-field {
    margin-bottom: 16px;
  }
  .vp-field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #334155;
    margin-bottom: 6px;
  }
  .vp-control {
    width: 100%;
    box-sizing: border-box;
    padding: 10px 12px;
    font-size: 14px;
    color: #13213f;
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
  }
  .vp-control:focus {
    outline: none;
    border-color: #173a8a;
    box-shadow: 0 0 0 3px rgba(23, 58, 138, 0.14);
  }
  .vp-pw-wrap {
    display: flex;
    gap: 8px;
    align-items: stretch;
  }
  .vp-pw-wrap .vp-control {
    flex: 1;
    min-width: 0;
  }
  .vp-toggle-btn {
    padding: 0 14px;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    background: #f8fafc;
    color: #173a8a;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    white-space: nowrap;
  }
  .vp-submit {
    width: 100%;
    padding: 12px 18px;
    border: 0;
    border-radius: 10px;
    background: #173a8a;
    color: #ffffff;
    font-size: 14.5px;
    font-weight: 700;
    cursor: pointer;
  }
  .vp-submit:hover {
    background: #0f2a6b;
  }
  .vp-alert {
    padding: 11px 14px;
    border-radius: 10px;
    font-size: 13.5px;
    margin-bottom: 16px;
  }
  .vp-alert-danger { background: #fee2e2; color: #7f1d1d; border: 1px solid #fca5a5; }
  .vp-alert-warning { background: #fef3c7; color: #78350f; border: 1px solid #fcd34d; }
  .vp-alert-success { background: #dcfce7; color: #14532d; border: 1px solid #86efac; }
  .vp-alert-info { background: #e0f2fe; color: #0c4a6e; border: 1px solid #7dd3fc; }
  .vp-help {
    margin-top: 18px;
    padding: 12px 14px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    font-size: 13px;
    color: #475569;
  }
  .vp-foot-row {
    margin-top: 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    font-size: 13px;
  }
  .vp-foot-row a {
    color: #173a8a;
    font-weight: 700;
    text-decoration: none;
  }
</style>

<div class="vp-shell">
  <section class="vp-box">
    <span class="vp-tag">AUTHORISED VENDOR</span>
    <h1 class="vp-heading">Vendor Portal Login</h1>
    <p class="vp-sub">Sign in with your approved Vendor ID, registered email, or mobile number.</p>

    <?php if (is_array($flash) && !empty($flash['message'])): ?>
      <?php $fType = in_array((string) ($flash['type'] ?? ''), ['danger', 'warning', 'success', 'info'], true) ? (string) $flash['type'] : 'info'; ?>
      <div class="vp-alert vp-alert-<?php echo as_e($fType); ?>" role="alert">
        <?php echo as_e((string) $flash['message']); ?>
      </div>
    <?php endif; ?>

    <form method="post" action="login.php" novalidate autocomplete="on">
      <?php echo csrf_input(); ?>

      <div class="vp-field">
        <label for="vendorIdentifier">Vendor ID / Email / Mobile</label>
        <input
          type="text"
          class="vp-control"
          id="vendorIdentifier"
          name="identifier"
          maxlength="190"
          required
          autofocus
          autocomplete="username"
          placeholder="e.g. ASV-XXXXXXXX or 98XXXXXXXX"
          value="<?php echo as_e($oldIdentifier); ?>"
        >
      </div>

      <div class="vp-field">
        <label for="vendorPassword">Password</label>
        <div class="vp-pw-wrap">
          <input
            type="password"
            class="vp-control"
            id="vendorPassword"
            name="password"
            maxlength="256"
            required
            autocomplete="current-password"
            placeholder="Enter your password"
          >
          <button type="button" class="vp-toggle-btn" id="toggleVendorPassword">Show</button>
        </div>
      </div>

      <button type="submit" class="vp-submit">Sign In to Vendor Dashboard</button>
    </form>

    <details class="vp-help">
      <summary style="font-weight:700; color:#173a8a; cursor:pointer;">Forgot Password or Account Recovery?</summary>
      <div style="margin-top:8px; line-height:1.5;">
        Self-service email reset is not enabled yet. Confirm your application is approved by Admin, or contact Admin support with your <strong>Vendor ID (ASV-...)</strong> and registered mobile number.
      </div>
    </details>

    <div class="vp-foot-row">
      <span style="color:#64748b;">New business partner?</span>
      <a href="register.php">Apply as Authorised Vendor &rarr;</a>
    </div>
  </section>
</div>

<script>
(function () {
  var pwdInput = document.getElementById('vendorPassword');
  var toggleBtn = document.getElementById('toggleVendorPassword');
  if (pwdInput && toggleBtn) {
    toggleBtn.addEventListener('click', function () {
      var hidden = pwdInput.type === 'password';
      pwdInput.type = hidden ? 'text' : 'password';
      toggleBtn.textContent = hidden ? 'Hide' : 'Show';
    });
  }
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>