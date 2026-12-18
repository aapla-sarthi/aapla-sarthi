<?php
/**
 * Authorised Vendor Profile & Password Settings (Team F + config/auth.php)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/ledger_query.php';

require_role(['vendor'], 'login.php');

$pdo = get_db_connection();
$vendor = get_authenticated_vendor_record($pdo);
$userId = (int) current_user_id();
$msg = '';
$err = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_valid_csrf();
    $currentPw = (string) ($_POST['current_password'] ?? '');
    $newPw     = (string) ($_POST['new_password'] ?? '');
    $confirmPw = (string) ($_POST['confirm_password'] ?? '');

    if ($currentPw === '' || strlen($newPw) < 8 || $newPw !== $confirmPw) {
        $err = 'Enter your current password and a matching new password (minimum 8 characters).';
    } else {
        $uStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $hash = (string) $uStmt->fetchColumn();
        if (!verify_user_password($currentPw, $hash)) {
            $err = 'Current password is incorrect.';
        } else {
            $newHash = hash_user_password($newPw);
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$newHash, $userId]);
            regenerate_session_safely();
            log_audit($pdo, 'vendor_password_changed', 'users', $userId, 'Vendor updated password from profile');
            $msg = 'Your password has been updated.';
        }
    }
}

$distCode = '';
if (!empty($vendor['distributor_id'])) {
    $ds = $pdo->prepare('SELECT distributor_code FROM distributors WHERE id = ? LIMIT 1');
    $ds->execute([(int) $vendor['distributor_id']]);
    $distCode = (string) ($ds->fetchColumn() ?: '');
}

$basePath = '../../';
$pageTitle = 'Vendor Profile | Aapla Sarthi';
$activeNav = '';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:28px 0;background:#EDF1F8;min-height:70vh;">
  <div class="container" style="max-width:860px;">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;">
      <div>
        <h1 style="margin:0;color:#173A8A;font-size:1.55rem;">Vendor Profile</h1>
        <p style="margin:4px 0 0;color:#5A6478;">Vendor Code: <strong><?php echo e($vendor['vendor_code']); ?></strong></p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="dashboard.php" class="btn btn-outline">Dashboard</a>
        <a href="members.php" class="btn btn-outline">Members</a>
        <a href="ledger.php" class="btn btn-outline">Ledger</a>
        <a href="reports.php" class="btn btn-outline">Reports</a>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;">
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:22px;">
        <h2 style="margin:0 0 12px;color:#173A8A;font-size:1.15rem;">Business Information</h2>
        <dl style="display:grid;grid-template-columns:130px 1fr;gap:8px 12px;margin:0;font-size:.92rem;">
          <dt style="color:#5A6478;font-weight:700;">Business Name</dt><dd style="margin:0;"><?php echo e($vendor['business_name']); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Category</dt><dd style="margin:0;"><?php echo e($vendor['business_category'] ?? '—'); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Contact Person</dt><dd style="margin:0;"><?php echo e($vendor['contact_person']); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Contact No.</dt><dd style="margin:0;"><?php echo e($vendor['contact_number']); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Email</dt><dd style="margin:0;"><?php echo e($vendor['email'] ?? '—'); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Pincode</dt><dd style="margin:0;"><?php echo e($vendor['pincode']); ?></dd>
          <dt style="color:#5A6478;font-weight:700;">Address</dt><dd style="margin:0;"><?php echo e($vendor['address']); ?></dd>
          <?php if ($distCode !== ''): ?>
            <dt style="color:#5A6478;font-weight:700;">Distributor</dt><dd style="margin:0;"><code><?php echo e($distCode); ?></code></dd>
          <?php endif; ?>
        </dl>
      </div>

      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:22px;">
        <h2 style="margin:0 0 12px;color:#173A8A;font-size:1.15rem;">Change Password</h2>
        <?php if ($msg !== ''): ?>
          <div style="background:#e2f4e8;border:1px solid #b6e0c4;color:#0e5a2a;padding:10px 12px;border-radius:8px;margin-bottom:12px;font-weight:600;"><?php echo e($msg); ?></div>
        <?php endif; ?>
        <?php if ($err !== ''): ?>
          <div style="background:#fbe3e1;border:1px solid #efb9b4;color:#7d1a14;padding:10px 12px;border-radius:8px;margin-bottom:12px;font-weight:600;"><?php echo e($err); ?></div>
        <?php endif; ?>
        <form method="post" action="profile.php" autocomplete="off">
          <?php echo csrf_input(); ?>
          <div style="margin-bottom:10px;">
            <label for="current_password" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:4px;">Current Password</label>
            <input id="current_password" name="current_password" type="password" required style="width:100%;padding:9px 10px;border:1px solid #cbd5e1;border-radius:8px;">
          </div>
          <div style="margin-bottom:10px;">
            <label for="new_password" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:4px;">New Password (min 8 chars)</label>
            <input id="new_password" name="new_password" type="password" minlength="8" required style="width:100%;padding:9px 10px;border:1px solid #cbd5e1;border-radius:8px;">
          </div>
          <div style="margin-bottom:14px;">
            <label for="confirm_password" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:4px;">Confirm Password</label>
            <input id="confirm_password" name="confirm_password" type="password" minlength="8" required style="width:100%;padding:9px 10px;border:1px solid #cbd5e1;border-radius:8px;">
          </div>
          <button type="submit" class="btn btn-primary btn-block">Update Password</button>
        </form>
      </div>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php';
