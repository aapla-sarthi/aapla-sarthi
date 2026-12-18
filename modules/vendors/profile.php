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
    error_log('[Aapla Sarthi Vendor Profile] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
}

$vendorStmt = $pdo->prepare(
    'SELECT
       v.id,
       v.user_id,
       v.distributor_id,
       v.vendor_code,
       v.business_name,
       v.business_category,
       v.contact_person,
       v.contact_number,
       v.alternate_number,
       v.address,
       v.pincode,
       v.email,
       v.application_date,
       v.approval_status,
       v.activation_status,
       v.approved_at,
       u.email AS user_email,
       u.mobile AS user_mobile,
       u.status AS user_status,
       d.distributor_code,
       d.name AS distributor_name
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     LEFT JOIN distributors d ON d.id = v.distributor_id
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

function vendor_profile_redirect(
    string $type,
    string $message,
    array $fieldErrors = [],
    array $oldInput = []
): never {
    $_SESSION['vendor_profile_flash'] = [
        'type' => $type,
        'message' => $message,
    ];

    if ($fieldErrors !== []) {
        $_SESSION['vendor_profile_errors'] = $fieldErrors;
    } else {
        unset($_SESSION['vendor_profile_errors']);
    }

    if ($oldInput !== []) {
        $_SESSION['vendor_profile_old'] = $oldInput;
    } else {
        unset($_SESSION['vendor_profile_old']);
    }

    header('Location: profile.php', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_valid_csrf();

    $contactPerson = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['contact_person'] ?? '')));
    $contactNumber = trim((string) ($_POST['contact_number'] ?? ''));
    $alternateNumberRaw = trim((string) ($_POST['alternate_number'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $pincode = trim((string) ($_POST['pincode'] ?? ''));
    $emailRaw = strtolower(trim((string) ($_POST['email'] ?? '')));
    // Never trimmed and never stored in the session with the other old input.
    $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';

    $oldInput = [
        'contact_person' => $contactPerson,
        'contact_number' => $contactNumber,
        'alternate_number' => $alternateNumberRaw,
        'address' => $address,
        'pincode' => $pincode,
        'email' => $emailRaw,
    ];

    $errors = [];

    if ($contactPerson === '' || mb_strlen($contactPerson) < 2 || mb_strlen($contactPerson) > 150) {
        $errors['contact_person'] = 'Contact person name must be between 2 and 150 characters.';
    }

    if (preg_match('/^[6-9][0-9]{9}$/', $contactNumber) !== 1) {
        $errors['contact_number'] = 'Contact number must be a valid 10-digit mobile number starting with 6-9.';
    }

    $alternateNumber = null;
    if ($alternateNumberRaw !== '') {
        if (preg_match('/^[6-9][0-9]{9}$/', $alternateNumberRaw) !== 1) {
            $errors['alternate_number'] = 'Alternate number must be a valid 10-digit mobile number starting with 6-9.';
        } else {
            $alternateNumber = $alternateNumberRaw;
        }
    }

    if ($address === '' || mb_strlen($address) < 5 || mb_strlen($address) > 1000) {
        $errors['address'] = 'Business address must be between 5 and 1000 characters.';
    }

    if (preg_match('/^[1-9][0-9]{5}$/', $pincode) !== 1) {
        $errors['pincode'] = 'Pincode must be a valid 6-digit Indian PIN code.';
    }

    $email = null;
    if ($emailRaw !== '') {
        if (mb_strlen($emailRaw) > 190 || filter_var($emailRaw, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address (max 190 characters).';
        } else {
            $email = $emailRaw;
        }
    }

    if ($errors !== []) {
        vendor_profile_redirect(
            'danger',
            'Please fix the highlighted validation errors and try again.',
            $errors,
            $oldInput
        );
    }

    try {
        $pdo->beginTransaction();

        $lockVendorStmt = $pdo->prepare(
            'SELECT id, user_id, contact_person, contact_number, alternate_number, address, pincode, email, approval_status, activation_status
             FROM vendors
             WHERE id = :vendor_id AND user_id = :user_id
             LIMIT 1
             FOR UPDATE'
        );
        $lockVendorStmt->execute([
            ':vendor_id' => $vendorId,
            ':user_id' => $userId,
        ]);
        $lockedVendor = $lockVendorStmt->fetch();

        if (
            !$lockedVendor
            || $lockedVendor['approval_status'] !== 'approved'
            || $lockedVendor['activation_status'] !== 'active'
        ) {
            $pdo->rollBack();
            deny_unauthorized_access(403, 'Your Authorised Vendor account is not eligible for profile updates.');
        }

        $lockUserStmt = $pdo->prepare(
            'SELECT id, email, mobile, status, password_hash FROM users WHERE id = :user_id LIMIT 1 FOR UPDATE'
        );
        $lockUserStmt->execute([':user_id' => $userId]);
        $lockedUser = $lockUserStmt->fetch();

        if (!$lockedUser || $lockedUser['status'] !== 'active') {
            $pdo->rollBack();
            deny_unauthorized_access(403, 'Your user login account is not active.');
        }

        // Login identifiers change only when the vendor actually edits them,
        // and only after the current password is confirmed.
        $mobileChanged = $contactNumber !== (string) $lockedVendor['contact_number'];
        $emailChanged = $email !== ($lockedVendor['email'] !== null ? strtolower((string) $lockedVendor['email']) : null);

        if (($mobileChanged || $emailChanged)
            && !password_verify($currentPassword, (string) $lockedUser['password_hash'])
        ) {
            $pdo->rollBack();
            // Slow down password guessing from a hijacked session.
            sleep(1);
            vendor_profile_redirect(
                'danger',
                'Confirm your password to change your login contact details.',
                ['current_password' => 'Enter your current password to change your contact number or email.'],
                $oldInput
            );
        }

        $dupUserMobileStmt = $pdo->prepare(
            'SELECT id FROM users WHERE mobile = :mobile AND id <> :user_id LIMIT 1'
        );
        $dupUserMobileStmt->execute([
            ':mobile' => $contactNumber,
            ':user_id' => $userId,
        ]);
        if ($dupUserMobileStmt->fetchColumn() !== false) {
            $errors['contact_number'] = 'This contact number is already linked to another account.';
        }

        if ($email !== null) {
            $dupUserEmailStmt = $pdo->prepare(
                'SELECT id FROM users WHERE LOWER(email) = :email AND id <> :user_id LIMIT 1'
            );
            $dupUserEmailStmt->execute([
                ':email' => $email,
                ':user_id' => $userId,
            ]);
            if ($dupUserEmailStmt->fetchColumn() !== false) {
                $errors['email'] = 'This email address is already linked to another account.';
            }
        }

        $dupVendorMobileStmt = $pdo->prepare(
            'SELECT id FROM vendors
             WHERE contact_number = :contact_number
               AND id <> :vendor_id
               AND approval_status IN ("pending", "approved")
             LIMIT 1'
        );
        $dupVendorMobileStmt->execute([
            ':contact_number' => $contactNumber,
            ':vendor_id' => $vendorId,
        ]);
        if ($dupVendorMobileStmt->fetchColumn() !== false) {
            $errors['contact_number'] = 'Another pending or approved vendor already uses this contact number.';
        }

        if ($email !== null) {
            $dupVendorEmailStmt = $pdo->prepare(
                'SELECT id FROM vendors
                 WHERE LOWER(email) = :email
                   AND id <> :vendor_id
                   AND approval_status IN ("pending", "approved")
                 LIMIT 1'
            );
            $dupVendorEmailStmt->execute([
                ':email' => $email,
                ':vendor_id' => $vendorId,
            ]);
            if ($dupVendorEmailStmt->fetchColumn() !== false) {
                $errors['email'] = 'Another pending or approved vendor already uses this email address.';
            }
        }

        if ($errors !== []) {
            $pdo->rollBack();
            vendor_profile_redirect(
                'danger',
                'Some contact details conflict with existing records.',
                $errors,
                $oldInput
            );
        }

        $previousValues = [
            'contact_person' => (string) $lockedVendor['contact_person'],
            'contact_number' => (string) $lockedVendor['contact_number'],
            'alternate_number' => $lockedVendor['alternate_number'] !== null ? (string) $lockedVendor['alternate_number'] : null,
            'address' => (string) $lockedVendor['address'],
            'pincode' => (string) $lockedVendor['pincode'],
            'email' => $lockedVendor['email'] !== null ? strtolower((string) $lockedVendor['email']) : null,
        ];

        $newValues = [
            'contact_person' => $contactPerson,
            'contact_number' => $contactNumber,
            'alternate_number' => $alternateNumber,
            'address' => $address,
            'pincode' => $pincode,
            'email' => $email,
        ];

        if ($previousValues === $newValues) {
            $pdo->rollBack();
            vendor_profile_redirect('info', 'No changes were detected in your profile.');
        }

        $updateVendorStmt = $pdo->prepare(
            'UPDATE vendors
             SET contact_person = :contact_person,
                 contact_number = :contact_number,
                 alternate_number = :alternate_number,
                 address = :address,
                 pincode = :pincode,
                 email = :email
             WHERE id = :vendor_id AND user_id = :user_id'
        );
        $updateVendorStmt->execute([
            ':contact_person' => $contactPerson,
            ':contact_number' => $contactNumber,
            ':alternate_number' => $alternateNumber,
            ':address' => $address,
            ':pincode' => $pincode,
            ':email' => $email,
            ':vendor_id' => $vendorId,
            ':user_id' => $userId,
        ]);

        if ($mobileChanged || $emailChanged) {
            // Clearing the vendor email keeps the existing login email.
            $updateUserStmt = $pdo->prepare(
                'UPDATE users
                 SET mobile = :mobile,
                     email = :email
                 WHERE id = :user_id'
            );
            $updateUserStmt->execute([
                ':mobile' => $mobileChanged ? $contactNumber : $lockedUser['mobile'],
                ':email' => ($emailChanged && $email !== null) ? $email : $lockedUser['email'],
                ':user_id' => $userId,
            ]);
        }

        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        $requestMethod = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

        $auditStmt = $pdo->prepare(
            'INSERT INTO audit_logs
               (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
             VALUES
               (:user_id, "vendor_profile_update", "vendors", :record_id, :previous_values, :new_values, :ip_address, :user_agent, :request_method)'
        );
        $auditStmt->execute([
            ':user_id' => $userId,
            ':record_id' => (string) $vendorId,
            ':previous_values' => json_encode($previousValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':new_values' => json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
            ':user_agent' => $userAgent !== '' ? $userAgent : null,
            ':request_method' => $requestMethod !== '' ? $requestMethod : null,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Aapla Sarthi Vendor Profile Update] ' . $e->getMessage());
        vendor_profile_redirect(
            'danger',
            'Unable to save profile changes right now. Please try again later.',
            [],
            $oldInput
        );
    }

    vendor_profile_redirect('success', 'Your contact and address details have been updated.');
}

$flash = $_SESSION['vendor_profile_flash'] ?? null;
$fieldErrors = $_SESSION['vendor_profile_errors'] ?? [];
$oldInput = $_SESSION['vendor_profile_old'] ?? [];

unset(
    $_SESSION['vendor_profile_flash'],
    $_SESSION['vendor_profile_errors'],
    $_SESSION['vendor_profile_old']
);

if (!is_array($fieldErrors)) {
    $fieldErrors = [];
}
if (!is_array($oldInput)) {
    $oldInput = [];
}

$formValues = [
    'contact_person' => (string) ($oldInput['contact_person'] ?? $vendor['contact_person'] ?? ''),
    'contact_number' => (string) ($oldInput['contact_number'] ?? $vendor['contact_number'] ?? ''),
    'alternate_number' => (string) ($oldInput['alternate_number'] ?? $vendor['alternate_number'] ?? ''),
    'address' => (string) ($oldInput['address'] ?? $vendor['address'] ?? ''),
    'pincode' => (string) ($oldInput['pincode'] ?? $vendor['pincode'] ?? ''),
    'email' => (string) ($oldInput['email'] ?? $vendor['email'] ?? ''),
];

$basePath = '../../';
$pageTitle = 'Vendor Profile';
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
    max-width: 1160px;
    margin: 0 auto;
    padding: 24px 20px 0;
  }
  .vp-box {
    background: #ffffff;
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    padding: 22px 24px;
    box-shadow: var(--ref-shadow);
    margin-bottom: 20px;
  }
  .vp-top-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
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
    margin-right: 6px;
  }
  .vp-pill-ok {
    display: inline-block;
    background: #dcfce7;
    color: #166534;
    font-size: 11px;
    font-weight: 800;
    padding: 4px 10px;
    border-radius: 999px;
  }
  .vp-heading {
    margin: 6px 0 4px;
    font-size: 22px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sub {
    margin: 0;
    font-size: 13.5px;
    color: #5a6478;
  }
  .vp-cols {
    display: grid;
    grid-template-columns: 380px 1fr;
    gap: 20px;
    align-items: start;
  }
  .vp-sec-title {
    margin: 0 0 14px;
    font-size: 17px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-info-card {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 10px;
  }
  .vp-info-label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #64748b;
    margin-bottom: 3px;
  }
  .vp-info-val {
    font-size: 14px;
    font-weight: 700;
    color: #13213f;
    word-break: break-word;
  }
  .vp-two-col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }
  .vp-form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px 16px;
  }
  .vp-span-2 {
    grid-column: 1 / -1;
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
  .vp-err-text {
    color: #b91c1c;
    font-size: 12.5px;
    margin-top: 4px;
  }
  .vp-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 18px;
  }
  .vp-btn-primary {
    padding: 10px 18px;
    border: 0;
    border-radius: 10px;
    background: #173a8a;
    color: #ffffff;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
    cursor: pointer;
  }
  .vp-btn-sec {
    padding: 9px 15px;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    background: #ffffff;
    color: #13213f;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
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
  @media (max-width: 860px) {
    .vp-cols { grid-template-columns: 1fr; }
    .vp-form-grid { grid-template-columns: 1fr; }
  }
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
        <a href="profile.php" class="vd-nav-link is-active">Profile</a>
        <form method="post" action="logout.php" class="vd-logout-form">
          <?php echo csrf_input(); ?>
          <button type="submit" class="vd-logout-btn">Logout</button>
        </form>
      </nav>
    </div>
  </div>

  <div class="vp-shell">
    <div class="vp-box">
      <div class="vp-top-bar">
        <div>
          <span class="vp-tag">AUTHORISED VENDOR</span>
          <span class="vp-pill-ok">Approved &amp; Active</span>
          <h1 class="vp-heading">Vendor Profile &amp; Contact Settings</h1>
          <p class="vp-sub">Review your registered business identity and keep your contact details up to date.</p>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <a href="change_password.php" class="vp-btn-primary">Change Password</a>
          <a href="dashboard.php" class="vp-btn-sec">&larr; Dashboard</a>
        </div>
      </div>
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

    <div class="vp-cols">
      <div>
        <section class="vp-box">
          <h2 class="vp-sec-title">Business &amp; Assignment Details</h2>

          <div class="vp-info-card">
            <div class="vp-info-label">Unique Vendor ID</div>
            <div class="vp-info-val" style="color:#173a8a;"><?php echo as_e((string) $vendor['vendor_code']); ?></div>
          </div>

          <div class="vp-info-card">
            <div class="vp-info-label">Registered Business Name</div>
            <div class="vp-info-val"><?php echo as_e((string) $vendor['business_name']); ?></div>
          </div>

          <div class="vp-info-card">
            <div class="vp-info-label">Business Category / Subject</div>
            <div class="vp-info-val"><?php echo as_e((string) ($vendor['business_category'] ?: 'Not specified')); ?></div>
          </div>

          <div class="vp-two-col">
            <div class="vp-info-card">
              <div class="vp-info-label">Approval Status</div>
              <div class="vp-info-val"><?php echo as_e(ucfirst((string) $vendor['approval_status'])); ?></div>
            </div>
            <div class="vp-info-card">
              <div class="vp-info-label">Account Status</div>
              <div class="vp-info-val"><?php echo as_e(ucfirst((string) $vendor['activation_status'])); ?></div>
            </div>
          </div>

          <div class="vp-two-col">
            <div class="vp-info-card">
              <div class="vp-info-label">Applied On</div>
              <div class="vp-info-val"><?php echo as_e(date('d M Y', strtotime((string) $vendor['application_date']))); ?></div>
            </div>
            <div class="vp-info-card">
              <div class="vp-info-label">Approved On</div>
              <div class="vp-info-val">
                <?php echo !empty($vendor['approved_at']) ? as_e(date('d M Y', strtotime((string) $vendor['approved_at']))) : 'N/A'; ?>
              </div>
            </div>
          </div>

          <div class="vp-info-card" style="margin-bottom:0;">
            <div class="vp-info-label">Assigned Distributor</div>
            <div class="vp-info-val">
              <?php if (!empty($vendor['distributor_code'])): ?>
                <?php echo as_e((string) $vendor['distributor_code']); ?>
                <?php if (!empty($vendor['distributor_name'])): ?>
                  &mdash; <?php echo as_e((string) $vendor['distributor_name']); ?>
                <?php endif; ?>
              <?php else: ?>
                Direct / Unassigned
              <?php endif; ?>
            </div>
          </div>
        </section>

        <section class="vp-box">
          <h2 class="vp-sec-title">Password Management</h2>
          <p class="vp-sub" style="margin-bottom:14px;">Update your Vendor Portal password anytime to keep your account secure.</p>
          <a href="change_password.php" class="vp-btn-sec" style="display:block; text-align:center;">Update Portal Password &rarr;</a>
        </section>
      </div>

      <section class="vp-box">
        <h2 class="vp-sec-title" style="margin-bottom:4px;">Contact &amp; Address Information</h2>
        <p class="vp-sub" style="margin-bottom:18px;">Updating your primary contact number or email also updates your login identifier.</p>

        <form method="post" action="profile.php" novalidate>
          <?php echo csrf_input(); ?>

          <div class="vp-form-grid">
            <div class="vp-field">
              <label for="contact_person">Contact Person Name *</label>
              <input
                type="text"
                class="vp-control"
                id="contact_person"
                name="contact_person"
                maxlength="150"
                required
                value="<?php echo as_e($formValues['contact_person']); ?>"
              >
              <?php if (isset($fieldErrors['contact_person'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['contact_person']); ?></div>
              <?php endif; ?>
            </div>

            <div class="vp-field">
              <label for="contact_number">Contact Number (10 Digits) *</label>
              <input
                type="tel"
                class="vp-control"
                id="contact_number"
                name="contact_number"
                inputmode="numeric"
                pattern="[0-9]{10}"
                maxlength="10"
                required
                value="<?php echo as_e($formValues['contact_number']); ?>"
              >
              <?php if (isset($fieldErrors['contact_number'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['contact_number']); ?></div>
              <?php endif; ?>
            </div>

            <div class="vp-field">
              <label for="alternate_number">Alternate Contact Number (Optional)</label>
              <input
                type="tel"
                class="vp-control"
                id="alternate_number"
                name="alternate_number"
                inputmode="numeric"
                pattern="[0-9]{10}"
                maxlength="10"
                placeholder="10-digit alternate number"
                value="<?php echo as_e($formValues['alternate_number']); ?>"
              >
              <?php if (isset($fieldErrors['alternate_number'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['alternate_number']); ?></div>
              <?php endif; ?>
            </div>

            <div class="vp-field">
              <label for="email">Email Address (Optional)</label>
              <input
                type="email"
                class="vp-control"
                id="email"
                name="email"
                maxlength="190"
                placeholder="vendor@example.com"
                value="<?php echo as_e($formValues['email']); ?>"
              >
              <?php if (isset($fieldErrors['email'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['email']); ?></div>
              <?php endif; ?>
            </div>

            <div class="vp-field vp-span-2">
              <label for="address">Complete Business Address *</label>
              <textarea
                class="vp-control"
                id="address"
                name="address"
                rows="3"
                maxlength="1000"
                required
              ><?php echo as_e($formValues['address']); ?></textarea>
              <?php if (isset($fieldErrors['address'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['address']); ?></div>
              <?php endif; ?>
            </div>

            <div class="vp-field">
              <label for="pincode">Pincode (6 Digits) *</label>
              <input
                type="text"
                class="vp-control"
                id="pincode"
                name="pincode"
                inputmode="numeric"
                pattern="[1-9][0-9]{5}"
                maxlength="6"
                required
                value="<?php echo as_e($formValues['pincode']); ?>"
              >
              <?php if (isset($fieldErrors['pincode'])): ?>
                <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['pincode']); ?></div>
              <?php endif; ?>
            </div>
          </div>

          <div class="vp-field" style="margin-top:14px;">
            <label for="current_password">Current Password (needed to change contact number or email)</label>
            <input type="password" class="vp-control" id="current_password" name="current_password" autocomplete="current-password">
            <?php if (isset($fieldErrors['current_password'])): ?>
              <div class="vp-err-text"><?php echo as_e((string) $fieldErrors['current_password']); ?></div>
            <?php endif; ?>
          </div>

          <div class="vp-actions">
            <button type="submit" class="vp-btn-primary">Save Profile Changes</button>
            <a href="profile.php" class="vp-btn-sec">Reset</a>
          </div>
        </form>
      </section>
    </div>
  </div>
</div>

<script>
(function () {
  ['contact_number', 'alternate_number', 'pincode'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) {
      el.addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '');
      });
    }
  });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>