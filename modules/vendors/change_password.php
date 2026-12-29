<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

// Escaping helper fallback (some config files expose e(), others as_e()).
if (!function_exists('as_e')) {
    function as_e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

const VENDOR_CP_MAX_ATTEMPTS = 5;
const VENDOR_CP_LOCK_SECONDS = 900;

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$userId = current_user_id();
if ($userId === null || !is_numeric((string) $userId) || (int) $userId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
}
$userId = (int) $userId;

try {
    $pdo = get_db_connection();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    error_log('[Aapla Sarthi Vendor Change Password] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
}

$vendorStmt = $pdo->prepare(
    'SELECT
       v.id,
       v.user_id,
       v.vendor_code,
       v.business_name,
       v.approval_status,
       v.activation_status,
       u.password_hash,
       u.status AS user_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.user_id = :user_id
     LIMIT 1'
);
$vendorStmt->execute([':user_id' => $userId]);
$vendor = $vendorStmt->fetch();

if (!$vendor) {
    deny_unauthorized_access(403, 'Authorised Vendor profile not found for this account.');
}

if (
    $vendor['approval_status'] !== 'approved'
    || $vendor['activation_status'] !== 'active'
    || $vendor['user_status'] !== 'active'
) {
    deny_unauthorized_access(
        403,
        'Your Authorised Vendor account is currently ' . (string) $vendor['approval_status'] . ' / ' . (string) $vendor['activation_status'] . '.'
    );
}

$vendorId = (int) $vendor['id'];

function vendor_cp_redirect(string $type, string $message, array $fieldErrors = []): never
{
    $_SESSION['vendor_cp_flash'] = [
        'type' => $type,
        'message' => $message,
    ];

    if ($fieldErrors !== []) {
        $_SESSION['vendor_cp_errors'] = $fieldErrors;
    } else {
        unset($_SESSION['vendor_cp_errors']);
    }

    header('Location: change_password.php', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_valid_csrf();

    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $errors = [];

    // Persistent multi-dimensional brute-force throttle independent of session cookies (VULN-15).
    $cpIp = function_exists('auth_client_ip') ? auth_client_ip() : substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $cpBuckets = ['vendorcp_u:' . $userId];
    $cpDims = [['bucket' => 'vendorcp_u:' . $userId, 'max' => VENDOR_CP_MAX_ATTEMPTS, 'progressive' => true]];
    if ($cpIp !== '') {
        $ipB = 'vendorcp_ip:' . substr(hash('sha256', $cpIp), 0, 28);
        $cpBuckets[] = $ipB;
        $cpDims[] = ['bucket' => $ipB, 'max' => 15, 'progressive' => true];
    }
    $cpRl = function_exists('auth_rate_limit_check')
        ? auth_rate_limit_check($pdo, 'vendor_cp', $cpDims, VENDOR_CP_LOCK_SECONDS)
        : ['allowed' => true, 'reason' => ''];
    if (!$cpRl['allowed']) {
        if (function_exists('log_system_event')) {
            log_system_event($pdo, 'vendor_change_password_rate_limited', 'vendors', 'Vendor password-change throttled', $userId);
        }
        vendor_cp_redirect('danger', (string) $cpRl['reason']);
    }

    if ($currentPassword === '') {
        $errors['current_password'] = 'Please enter your current password.';
    } elseif (strlen($currentPassword) > 256) {
        $errors['current_password'] = 'Your current password is incorrect.';
        if (function_exists('auth_rate_limit_hit')) {
            auth_rate_limit_hit($pdo, 'vendor_cp', $cpBuckets, $userId);
        }
    } elseif (!verify_user_password($currentPassword, (string) $vendor['password_hash'])) {
        $errors['current_password'] = 'Your current password is incorrect.';
        if (function_exists('auth_rate_limit_hit')) {
            auth_rate_limit_hit($pdo, 'vendor_cp', $cpBuckets, $userId);
        }
        if (function_exists('log_system_event')) {
            log_system_event($pdo, 'vendor_change_password_failed', 'vendors', 'Incorrect current password on vendor change-password', $userId);
        }
    }

    if ($newPassword === '') {
        $errors['new_password'] = 'Please enter a new password.';
    } elseif (strlen($newPassword) < 8 || strlen($newPassword) > 128) {
        $errors['new_password'] = 'New password must be between 8 and 128 characters.';
    } elseif (preg_match('/[A-Za-z]/', $newPassword) !== 1 || preg_match('/[0-9]/', $newPassword) !== 1) {
        $errors['new_password'] = 'New password must include at least one letter and one number.';
    } elseif ($currentPassword !== '' && $newPassword === $currentPassword) {
        $errors['new_password'] = 'New password must be different from your current password.';
    }

    if ($confirmPassword === '') {
        $errors['confirm_password'] = 'Please confirm your new password.';
    } elseif ($newPassword !== '' && !hash_equals($newPassword, $confirmPassword)) {
        $errors['confirm_password'] = 'New password and confirmation do not match.';
    }

    if ($errors !== []) {
        vendor_cp_redirect(
            'danger',
            'Please fix the highlighted errors before updating your password.',
            $errors
        );
    }

    $newHash = hash_user_password($newPassword);

    try {
        $pdo->beginTransaction();

        $lockStmt = $pdo->prepare(
            'SELECT u.password_hash, u.status, v.approval_status, v.activation_status
             FROM users u
             INNER JOIN vendors v ON v.user_id = u.id
             WHERE u.id = :user_id AND v.id = :vendor_id
             LIMIT 1
             FOR UPDATE'
        );
        $lockStmt->execute([
            ':user_id' => $userId,
            ':vendor_id' => $vendorId,
        ]);
        $locked = $lockStmt->fetch();

        if (
            !$locked
            || $locked['status'] !== 'active'
            || $locked['approval_status'] !== 'approved'
            || $locked['activation_status'] !== 'active'
        ) {
            $pdo->rollBack();
            deny_unauthorized_access(403, 'Your Authorised Vendor account is not eligible for password updates.');
        }

        if (!verify_user_password($currentPassword, (string) $locked['password_hash'])) {
            $pdo->rollBack();
            if (function_exists('auth_rate_limit_hit')) {
                auth_rate_limit_hit($pdo, 'vendor_cp', $cpBuckets, $userId);
            }
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'vendor_change_password_failed', 'vendors', 'Incorrect current password in locked transaction', $userId);
            }
            vendor_cp_redirect(
                'danger',
                'Your current password is incorrect.',
                ['current_password' => 'Your current password is incorrect.']
            );
        }

        $updateStmt = $pdo->prepare(
            'UPDATE users SET password_hash = :password_hash WHERE id = :user_id'
        );
        $updateStmt->execute([
            ':password_hash' => $newHash,
            ':user_id' => $userId,
        ]);

        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        $requestMethod = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

        $auditStmt = $pdo->prepare(
            'INSERT INTO audit_logs
               (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
             VALUES
               (:user_id, "vendor_change_password", "vendors", :record_id, NULL, :new_values, :ip_address, :user_agent, :request_method)'
        );
        $auditStmt->execute([
            ':user_id' => $userId,
            ':record_id' => (string) $vendorId,
            ':new_values' => json_encode([
                'vendor_code' => (string) $vendor['vendor_code'],
                'password_updated' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
            ':user_agent' => $userAgent !== '' ? $userAgent : null,
            ':request_method' => $requestMethod !== '' ? $requestMethod : null,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Aapla Sarthi Vendor Change Password] ' . $e->getMessage());
        vendor_cp_redirect(
            'danger',
            'Unable to update password right now. Please try again later.'
        );
    }

    regenerate_session_safely();
    $keepInstanceId = is_string($_SESSION['auth_user']['login_instance_id'] ?? null)
        ? $_SESSION['auth_user']['login_instance_id']
        : null;
    revoke_all_user_login_instances($userId, $keepInstanceId, $pdo);
    if (function_exists('auth_rate_limit_reset')) {
        auth_rate_limit_reset($pdo, 'vendor_cp', $cpBuckets, $userId);
    }
    unset($_SESSION['vendor_cp_throttle'], $_SESSION['_csrf_token']);
    generate_csrf_token();

    vendor_cp_redirect('success', 'Your Vendor Portal password has been updated securely.');
}

$flash = $_SESSION['vendor_cp_flash'] ?? null;
$fieldErrors = $_SESSION['vendor_cp_errors'] ?? [];

unset($_SESSION['vendor_cp_flash'], $_SESSION['vendor_cp_errors']);

if (!is_array($fieldErrors)) {
    $fieldErrors = [];
}

$basePath = '../../';
$pageTitle = 'Change Password';
require_once __DIR__ . '/../../includes/header.php';
?>

<style>
  :root {
    --ref-blue: #0A3D8F;
    --ref-blue-deep: #0B3D91;
    --ref-green: #0E9F6E;
    --ref-green-deep: #0A9B4A;
    --ref-bg: #EDF1F8;
    --ref-card: #FFFFFF;
    --ref-text: #1A2540;
    --ref-muted: #68748C;
    --ref-border: #DDE4F0;
    --ref-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }
  .vd-workspace {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    min-height: 70vh;
    padding-bottom: 48px;
  }
  .vd-workspace * {
    box-sizing: border-box;
  }
  .vd-container {
    width: 100%;
    max-width: 1280px;
    margin-left: auto;
    margin-right: auto;
    padding-left: 20px;
    padding-right: 20px;
  }
  .vd-subbar {
    background-color: #FFFFFF;
    border-bottom: 1px solid #E5E7EB;
    box-shadow: 0 1px 3px rgba(11, 61, 145, 0.04);
  }
  .vd-subbar-inner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-top: 12px;
    padding-bottom: 12px;
  }
  .vd-vendor-id-group {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }
  .vd-vendor-name {
    font-weight: 700;
    font-size: 14px;
    color: var(--ref-text);
    overflow-wrap: anywhere;
  }
  .vd-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
  }
  .vd-badge-blue {
    background-color: #EEF4FF;
    color: var(--ref-blue-deep);
    border: 1px solid var(--ref-border);
  }
  .vd-portal-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
  }
  .vd-nav-link {
    font-size: 13px;
    font-weight: 600;
    color: #374151;
    text-decoration: none;
    transition: color 0.15s ease;
  }
  .vd-nav-link:hover {
    color: var(--ref-blue);
  }
  .vd-nav-link.is-active {
    color: var(--ref-blue);
    font-weight: 800;
    text-decoration: underline;
    text-underline-offset: 6px;
    text-decoration-thickness: 2px;
  }
  .vd-logout-form {
    display: inline;
    margin: 0;
  }
  .vd-logout-btn {
    border: 1px solid #FCA5A5;
    border-radius: 999px;
    padding: 6px 14px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: #DC2626;
    background-color: #FFFFFF;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .vd-logout-btn:hover {
    background-color: #FEF2F2;
    color: #B91C1C;
  }
  .vp-shell {
    max-width: 560px;
    margin: 0 auto;
    padding: 28px 20px 0;
  }
  .vp-box {
    background: #ffffff;
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    padding: 26px;
    box-shadow: var(--ref-shadow);
  }
  .vp-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 18px;
  }
  .vp-tag {
    display: inline-block;
    background: #eef4ff;
    color: #173a8a;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.05em;
    padding: 4px 10px;
    border-radius: 999px;
    margin-bottom: 8px;
  }
  .vp-heading {
    margin: 0 0 4px;
    font-size: 21px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sub {
    margin: 0;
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
  .vp-hint {
    font-size: 12.5px;
    color: #64748b;
    margin-top: 5px;
  }
  .vp-err-text {
    color: #b91c1c;
    font-size: 12.5px;
    margin-top: 4px;
  }
  .vp-actions {
    display: flex;
    gap: 10px;
    margin-top: 20px;
  }
  .vp-btn-primary {
    flex: 1;
    padding: 11px 18px;
    border: 0;
    border-radius: 10px;
    background: #173a8a;
    color: #ffffff;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
  }
  .vp-btn-sec {
    padding: 10px 15px;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    background: #ffffff;
    color: #13213f;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
  }
  .vp-alert {
    padding: 12px 15px;
    border-radius: 10px;
    font-size: 13.5px;
    margin-bottom: 18px;
  }
  .vp-alert-danger { background: #fee2e2; color: #7f1d1d; border: 1px solid #fca5a5; }
  .vp-alert-warning { background: #fef3c7; color: #78350f; border: 1px solid #fcd34d; }
  .vp-alert-success { background: #dcfce7; color: #14532d; border: 1px solid #86efac; }
  .vp-alert-info { background: #e0f2fe; color: #0c4a6e; border: 1px solid #7dd3fc; }
</style>

<div class="vd-workspace">
  <div class="vd-subbar">
    <div class="vd-container vd-subbar-inner">
      <div class="vd-vendor-id-group">
        <span class="vd-badge vd-badge-blue">Vendor Code: <?php echo as_e((string) $vendor['vendor_code']); ?></span>
        <span class="vd-vendor-name"><?php echo as_e((string) $vendor['business_name']); ?></span>
      </div>
      <nav class="vd-portal-nav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php" class="vd-nav-link">Dashboard</a>
        <a href="members.php" class="vd-nav-link">Members</a>
        <a href="ledger.php" class="vd-nav-link">Ledger</a>
        <a href="reports.php" class="vd-nav-link">Reports</a>
        <a href="profile.php" class="vd-nav-link">Profile</a>
        <form method="post" action="logout.php" class="vd-logout-form">
          <?php echo csrf_input(); ?>
          <button type="submit" class="vd-logout-btn">Logout</button>
        </form>
      </nav>
    </div>
  </div>

  <div class="vp-shell">
    <section class="vp-box">
      <div class="vp-top">
        <div>
          <span class="vp-tag">AUTHORISED VENDOR</span>
          <h1 class="vp-heading">Change Portal Password</h1>
          <p class="vp-sub">
            Account: <strong><?php echo as_e((string) $vendor['vendor_code']); ?></strong> &bull;
            <?php echo as_e((string) $vendor['business_name']); ?>
          </p>
        </div>
        <a href="profile.php" class="vp-btn-sec">&larr; Profile</a>
      </div>

      <?php if (is_array($flash) && !empty($flash['message'])): ?>
        <?php $fType = in_array((string) ($flash['type'] ?? ''), ['danger', 'warning', 'success', 'info'], true) ? (string) $flash['type'] : 'info'; ?>
        <div class="vp-alert vp-alert-<?php echo as_e($fType); ?>" role="alert">
          <div style="font-weight:700;"><?php echo as_e((string) $flash['message']); ?></div>
          <?php if ($fieldErrors !== []): ?>
            <ul style="margin:6px 0 0; padding-left:18px;">
              <?php foreach ($fieldErrors as $errMsg): ?>
                <li><?php echo as_e((string) $errMsg); ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <form method="post" action="change_password.php" novalidate autocomplete="off">
        <?php echo csrf_input(); ?>

        <div class="vp-field">
          <label for="current_password">Current Password *</label>
          <div class="vp-pw-wrap">
            <input
              type="password"
              class="vp-control"
              id="current_password"
              name="current_password"
              maxlength="256"
              required
              autocomplete="current-password"
            >
            <button type="button" class="vp-toggle-btn" data-toggle-pw="current_password">Show</button>
          </div>
          <?php if (isset($fieldErrors['current_password'])): ?>
            <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['current_password']); ?></div>
          <?php endif; ?>
        </div>

        <div class="vp-field">
          <label for="new_password">New Password *</label>
          <div class="vp-pw-wrap">
            <input
              type="password"
              class="vp-control"
              id="new_password"
              name="new_password"
              minlength="8"
              maxlength="128"
              required
              autocomplete="new-password"
            >
            <button type="button" class="vp-toggle-btn" data-toggle-pw="new_password">Show</button>
          </div>
          <div class="vp-hint">Use 8&ndash;128 characters with at least one letter and one number.</div>
          <?php if (isset($fieldErrors['new_password'])): ?>
            <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['new_password']); ?></div>
          <?php endif; ?>
        </div>

        <div class="vp-field">
          <label for="confirm_password">Confirm New Password *</label>
          <div class="vp-pw-wrap">
            <input
              type="password"
              class="vp-control"
              id="confirm_password"
              name="confirm_password"
              minlength="8"
              maxlength="128"
              required
              autocomplete="new-password"
            >
            <button type="button" class="vp-toggle-btn" data-toggle-pw="confirm_password">Show</button>
          </div>
          <?php if (isset($fieldErrors['confirm_password'])): ?>
            <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['confirm_password']); ?></div>
          <?php endif; ?>
        </div>

        <div class="vp-actions">
          <button type="submit" class="vp-btn-primary">Update Password</button>
          <a href="dashboard.php" class="vp-btn-sec">Cancel</a>
        </div>
      </form>
    </section>
  </div>
</div>

<script>
(function () {
  document.querySelectorAll('[data-toggle-pw]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-toggle-pw');
      var input = targetId ? document.getElementById(targetId) : null;
      if (!input) {
        return;
      }
      var hidden = input.type === 'password';
      input.type = hidden ? 'text' : 'password';
      btn.textContent = hidden ? 'Hide' : 'Show';
    });
  });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>