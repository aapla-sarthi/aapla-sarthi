<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : 'dev_vendor_login.php';
require_role(['vendor'], $loginTarget);

$vendorUserId = (int) (current_user_id() ?? 0);
if ($vendorUserId <= 0) {
    deny_unauthorized_access(401, 'Invalid session.', $loginTarget);
}

$pdo = get_db_connection();

$vStmt = $pdo->prepare(
    'SELECT id, vendor_code, business_name, approval_status, activation_status
     FROM vendors WHERE user_id = :uid LIMIT 1'
);
$vStmt->execute([':uid' => $vendorUserId]);
$vendor = $vStmt->fetch();

if (!$vendor || $vendor['approval_status'] !== 'approved' || $vendor['activation_status'] !== 'active') {
    deny_unauthorized_access(403, 'Active approved vendor account required.');
}
$vendorId = (int) $vendor['id'];

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function make_code(string $prefix, int $len = 8): string
{
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $max = strlen($chars) - 1;
    $out = $prefix;
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

function make_member_code(PDO $pdo): string
{
    for ($i = 0; $i < 20; $i++) {
        $code = make_code('ASM-', 8);
        $chk = $pdo->prepare('SELECT 1 FROM members WHERE member_code = :c LIMIT 1');
        $chk->execute([':c' => $code]);
        if ($chk->fetchColumn() === false) {
            return $code;
        }
    }
    throw new RuntimeException('Could not generate unique member code.');
}

function make_pay_ref(PDO $pdo): string
{
    for ($i = 0; $i < 20; $i++) {
        $ref = 'PAY_' . make_code('', 10);
        $chk = $pdo->prepare('SELECT 1 FROM payments WHERE gateway_transaction_id = :t LIMIT 1');
        $chk->execute([':t' => $ref]);
        if ($chk->fetchColumn() === false) {
            return $ref;
        }
    }
    throw new RuntimeException('Could not generate unique payment reference.');
}

function write_single_audit(PDO $pdo, int $userId, string $action, string $recordId, string $note): void
{
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, module, record_id, new_values, ip_address, user_agent, request_method)
         VALUES (:uid, :act, "vendors", :rid, :val, :ip, :ua, :m)'
    )->execute([
        ':uid' => $userId,
        ':act' => $action,
        ':rid' => $recordId,
        ':val' => json_encode(['note' => $note], JSON_UNESCAPED_UNICODE),
        ':ip'  => $ip !== '' ? $ip : null,
        ':ua'  => $ua !== '' ? $ua : null,
        ':m'   => $method !== '' ? $method : null,
    ]);
}

function paid_card_schedule(string $regDateStr, string $cardType, float $amount): ?array
{
    $type = strtolower(trim($cardType));
    if ($type === 'free' || $type === 'none' || $amount <= 0) {
        return null;
    }
    $tz = new DateTimeZone('Asia/Kolkata');
    $reg = (new DateTimeImmutable($regDateStr, $tz))->setTime(0, 0, 0);
    $act = $reg->modify('+30 days');
    $exp = $act->modify('+1 year')->modify('-1 day');
    $today = (new DateTimeImmutable('now', $tz))->setTime(0, 0, 0);

    if ($today < $act) {
        $autoStatus = 'Upcoming Activation';
    } elseif ($today > $exp) {
        $autoStatus = 'Expired';
    } else {
        $autoStatus = 'Active';
    }

    return [
        'act_ymd'     => $act->format('Y-m-d'),
        'exp_ymd'     => $exp->format('Y-m-d'),
        'reg_dmy'     => $reg->format('d-m-Y'),
        'act_dmy'     => $act->format('d-m-Y'),
        'exp_dmy'     => $exp->format('d-m-Y'),
        'auto_status' => $autoStatus,
    ];
}

/**
 * Single place where payment status settles a registration.
 * When live Razorpay verification/webhook is ready, validate Razorpay payment/signature
 * first and call this function with the verified gateway order/payment IDs.
 */
function vp_settle_registration_payment(
    PDO $pdo,
    int $vendorId,
    int $vendorUserId,
    int $regId,
    string $nextStatus,
    ?string $gatewayOrderId = null,
    ?string $gatewayPaymentId = null
): string {
    if (!in_array($nextStatus, ['successful', 'failed', 'cancelled'], true)) {
        throw new RuntimeException('Invalid payment status selected.');
    }

    $pdo->beginTransaction();
    try {
        $rStmt = $pdo->prepare(
            'SELECT mr.id, mr.member_id, mr.vendor_id, mr.card_type, mr.amount, mr.status AS reg_status,
                    mr.registration_date, m.full_name, m.member_code
             FROM member_registrations mr
             INNER JOIN members m ON m.id = mr.member_id
             WHERE mr.id = :rid AND mr.vendor_id = :vid
             LIMIT 1 FOR UPDATE'
        );
        $rStmt->execute([':rid' => $regId, ':vid' => $vendorId]);
        $regRow = $rStmt->fetch();

        if (!$regRow) {
            throw new RuntimeException('Registration not found for your vendor account.');
        }
        if ($regRow['reg_status'] === 'successful') {
            throw new RuntimeException('Registration is already paid/successful. Duplicate payment is blocked.');
        }
        if ($regRow['reg_status'] !== 'pending') {
            throw new RuntimeException('Only pending registrations can be updated.');
        }

        $pStmt = $pdo->prepare(
            'SELECT id, gateway_order_id, gateway_transaction_id, status
             FROM payments
             WHERE registration_id = :rid
             ORDER BY id DESC
             LIMIT 1 FOR UPDATE'
        );
        $pStmt->execute([':rid' => $regId]);
        $payRow = $pStmt->fetch();

        if ($payRow && $payRow['status'] === 'successful') {
            throw new RuntimeException('Payment is already marked successful. Duplicate payment is blocked.');
        }

        $txId = $gatewayPaymentId ?: (string) ($payRow['gateway_transaction_id'] ?? make_pay_ref($pdo));
        $ordId = $gatewayOrderId ?: (string) ($payRow['gateway_order_id'] ?? ('ORD-' . $regId));

        if ($nextStatus === 'successful') {
            $sched = paid_card_schedule((string) $regRow['registration_date'], (string) $regRow['card_type'], (float) $regRow['amount']);

            $pdo->prepare(
                'UPDATE member_registrations
                 SET status = "successful",
                     activation_date = COALESCE(activation_date, :act),
                     expiry_date = COALESCE(expiry_date, :exp)
                 WHERE id = :rid'
            )->execute([
                ':act' => $sched ? $sched['act_ymd'] : null,
                ':exp' => $sched ? $sched['exp_ymd'] : null,
                ':rid' => $regId,
            ]);

            $pdo->prepare('UPDATE members SET status = "active" WHERE id = :mid')
                ->execute([':mid' => (int) $regRow['member_id']]);

            if ($payRow) {
                $pdo->prepare(
                    'UPDATE payments
                     SET gateway = "razorpay_test",
                         gateway_order_id = :ord,
                         gateway_transaction_id = :txid,
                         status = "successful",
                         verification_status = "verified",
                         payment_date = COALESCE(payment_date, NOW()),
                         verification_date = NOW()
                     WHERE id = :pid'
                )->execute([
                    ':ord'  => $ordId,
                    ':txid' => $txId,
                    ':pid'  => (int) $payRow['id'],
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO payments
                       (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status, payment_date, verification_date)
                     VALUES (:rid, :mid, "razorpay_test", :ord, :txid, :amt, "razorpay", "successful", "verified", NOW(), NOW())'
                )->execute([
                    ':rid'  => $regId,
                    ':mid'  => (int) $regRow['member_id'],
                    ':ord'  => $ordId,
                    ':txid' => $txId,
                    ':amt'  => (float) $regRow['amount'],
                ]);
            }

            write_single_audit($pdo, $vendorUserId, 'vendor_payment_verified', (string) $regId, 'Verified ' . $txId . ' for ' . $regRow['member_code']);
            $pdo->commit();
            return 'Payment confirmed (' . $txId . ') for ' . $regRow['member_code'] . ' — ' . $regRow['full_name'] . '.';
        }

        $pdo->prepare('UPDATE member_registrations SET status = :st WHERE id = :rid')
            ->execute([':st' => $nextStatus, ':rid' => $regId]);

        if ($payRow) {
            $pdo->prepare('UPDATE payments SET status = :st WHERE id = :pid')
                ->execute([':st' => $nextStatus, ':pid' => (int) $payRow['id']]);
        }

        write_single_audit($pdo, $vendorUserId, 'vendor_payment_' . $nextStatus, (string) $regId, 'Updated ' . $txId . ' to ' . $nextStatus);
        $pdo->commit();
        return 'Registration #' . $regId . ' (' . $txId . ') marked as ' . $nextStatus . '.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$plans = [
    ['key' => 'health_basic',    'card_type' => 'health', 'name' => 'Basic Health (₹50) — Diagnostic Centres', 'amount' => 50.00],
    ['key' => 'health_standard', 'card_type' => 'health', 'name' => 'Standard Health (₹100) — Diagnostic + Medical Stores', 'amount' => 100.00],
    ['key' => 'health_silver',   'card_type' => 'health', 'name' => 'Silver Health (₹150) — Diagnostic + Medical + Hospitals', 'amount' => 150.00],
    ['key' => 'health_premium',  'card_type' => 'health', 'name' => 'Premium Health (₹200) — Diagnostic + Medical + Hospitals + Clinics', 'amount' => 200.00],
    ['key' => 'gold_365',        'card_type' => 'gold',   'name' => 'Gold Card (₹299) — All Health + Additional Partner Categories', 'amount' => 299.00],
];

$errors = [];
$old = [
    'pincode'   => substr((string) preg_replace('/\D/', '', (string) ($_GET['pin'] ?? '')), 0, 6),
    'plan_key'  => '',
    'full_name' => '',
    'mobile'    => '',
    'email'     => '',
    'address'   => '',
];

$savedMsg = $_SESSION['vcr_saved'] ?? '';
unset($_SESSION['vcr_saved']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    if (isset($_POST['update_payment_status'])) {
        $regId = (int) ($_POST['reg_id'] ?? 0);
        $nextStatus = (string) ($_POST['next_status'] ?? '');

        try {
            $_SESSION['vcr_saved'] = vp_settle_registration_payment($pdo, $vendorId, $vendorUserId, $regId, $nextStatus);
            header('Location: register_customer.php', true, 303);
            exit;
        } catch (Throwable $e) {
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not update payment status.';
        }
    } elseif (isset($_POST['submit_customer_reg'])) {
        $old['pincode']   = substr((string) preg_replace('/\D/', '', (string) ($_POST['pincode'] ?? '')), 0, 6);
        $old['plan_key']  = trim((string) ($_POST['plan_key'] ?? ''));
        $old['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
        $old['mobile']    = (string) preg_replace('/\D/', '', (string) ($_POST['mobile'] ?? ''));
        $old['email']     = trim((string) ($_POST['email'] ?? ''));
        $old['address']   = trim((string) ($_POST['address'] ?? ''));
        $agreed           = !empty($_POST['terms_accepted']);

        $chosen = null;
        foreach ($plans as $p) {
            if ($p['key'] === $old['plan_key']) {
                $chosen = $p;
                break;
            }
        }

        if ($chosen === null) $errors[] = 'Select a plan.';
        if (strlen($old['pincode']) !== 6) $errors[] = 'Enter a 6-digit PIN code.';
        if ($old['full_name'] === '') $errors[] = 'Enter customer full name.';
        if (!preg_match('/^[0-9]{10}$/', $old['mobile'])) $errors[] = 'Enter a 10-digit mobile number.';
        if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email.';
        if ($old['address'] === '') $errors[] = 'Enter customer address.';
        if (!$agreed) $errors[] = 'Accept terms & conditions.';

        $photoPath = null;
        $file = $_FILES['photo'] ?? null;
        if (!$file || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Upload a customer photograph.';
        } elseif ((int) $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] > 2 * 1024 * 1024) {
            $errors[] = 'Photo must be under 2 MB and upload cleanly.';
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
            $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($extMap[(string) $mime])) {
                $errors[] = 'Only JPG, PNG, or WEBP photos allowed.';
            } else {
                $dir = __DIR__ . '/../../storage/vendor_member_photos';
                if (!is_dir($dir)) mkdir($dir, 0755, true);
                $name = 'cust_' . $vendorId . '_' . bin2hex(random_bytes(6)) . '.' . $extMap[(string) $mime];
                if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
                    $errors[] = 'Failed to save photo.';
                } else {
                    $photoPath = 'storage/vendor_member_photos/' . $name;
                }
            }
        }

        if ($errors === [] && $chosen !== null) {
            try {
                $pdo->beginTransaction();

                $dup = $pdo->prepare(
                    'SELECT 1 FROM members m
                     INNER JOIN member_registrations mr ON mr.member_id = m.id
                     WHERE m.mobile = :mob AND mr.card_type = :ct AND mr.status IN ("pending","successful")
                     LIMIT 1 FOR UPDATE'
                );
                $dup->execute([':mob' => $old['mobile'], ':ct' => $chosen['card_type']]);
                if ($dup->fetchColumn() !== false) {
                    throw new RuntimeException('Duplicate pending/active registration for this mobile and card type.');
                }

                $memberCode = make_member_code($pdo);
                $payRef = make_pay_ref($pdo);
                $dates = paid_card_schedule(date('Y-m-d'), (string) $chosen['card_type'], (float) $chosen['amount']);

                $pdo->prepare(
                    'INSERT INTO members
                       (member_code, vendor_id, full_name, mobile, email, address, pincode, photograph_path, registration_type, status, terms_accepted, terms_accepted_at, registered_at)
                     VALUES
                       (:code, :vid, :name, :mob, :email, :addr, :pin, :photo, "vendor", "pending", 1, NOW(), NOW())'
                )->execute([
                    ':code'  => $memberCode,
                    ':vid'   => $vendorId,
                    ':name'  => $old['full_name'],
                    ':mob'   => $old['mobile'],
                    ':email' => $old['email'] !== '' ? strtolower($old['email']) : null,
                    ':addr'  => $old['address'],
                    ':pin'   => $old['pincode'],
                    ':photo' => $photoPath,
                ]);
                $memberId = (int) $pdo->lastInsertId();

                $pdo->prepare(
                    'INSERT INTO member_registrations
                       (member_id, vendor_id, registration_type, card_type, status, amount, registration_date, activation_date, expiry_date, terms_accepted)
                     VALUES
                       (:mid, :vid, "vendor", :ct, "pending", :amt, NOW(), :act, :exp, 1)'
                )->execute([
                    ':mid'  => $memberId,
                    ':vid'  => $vendorId,
                    ':ct'   => $chosen['card_type'],
                    ':amt'  => $chosen['amount'],
                    ':act'  => $dates ? $dates['act_ymd'] : null,
                    ':exp'  => $dates ? $dates['exp_ymd'] : null,
                ]);
                $regId = (int) $pdo->lastInsertId();

                $pdo->prepare(
                    'INSERT INTO payments
                       (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status)
                     VALUES
                       (:rid, :mid, "razorpay_test", :ord, :txid, :amt, "razorpay", "pending", "unverified")'
                )->execute([
                    ':rid'  => $regId,
                    ':mid'  => $memberId,
                    ':ord'  => 'ORD_' . $regId . '_' . substr($payRef, -6),
                    ':txid' => $payRef,
                    ':amt'  => $chosen['amount'],
                ]);

                write_single_audit($pdo, $vendorUserId, 'vendor_customer_reg_created', (string) $regId, 'Created ' . $memberCode . ' / ' . $payRef);

                $pdo->commit();
                $_SESSION['vcr_saved'] = 'Saved ' . $memberCode . ' for ' . $old['full_name'] . ' | Payment Ref: ' . $payRef . ' | Payable: ₹' . number_format((float) $chosen['amount'], 2);
                header('Location: register_customer.php', true, 303);
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Database error while saving.';
            }
        }
    }
}

$partnerCounts = [];
if (strlen($old['pincode']) === 6) {
    $pcStmt = $pdo->prepare(
        'SELECT COALESCE(bc.name, "Other Partner") AS cat_name, COUNT(*) AS cnt
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         WHERE sp.pincode = :pin
           AND sp.approval_status = "approved"
           AND sp.activation_status = "active"
           AND sp.is_published = 1
         GROUP BY cat_name
         ORDER BY cnt DESC, cat_name ASC'
    );
    $pcStmt->execute([':pin' => $old['pincode']]);
    $partnerCounts = $pcStmt->fetchAll();
}

// Fetch latest payment per registration using a subquery so rows never duplicate
$recentRegsStmt = $pdo->prepare(
    'SELECT mr.id AS reg_id, mr.card_type, mr.amount, mr.status AS reg_status, mr.registration_date,
            m.member_code, m.full_name, m.mobile, m.pincode,
            p.gateway_order_id, p.gateway_transaction_id, p.status AS pay_status, p.verification_status
     FROM member_registrations mr
     INNER JOIN members m ON m.id = mr.member_id
     LEFT JOIN payments p ON p.id = (
         SELECT p2.id FROM payments p2 WHERE p2.registration_id = mr.id ORDER BY p2.id DESC LIMIT 1
     )
     WHERE mr.vendor_id = :vid
     ORDER BY mr.id DESC
     LIMIT 15'
);
$recentRegsStmt->execute([':vid' => $vendorId]);
$recentRegs = $recentRegsStmt->fetchAll();

$pageTitle = 'Register Customer | Aapla Sarthi';
$header = __DIR__ . '/../../includes/header.php';
$footer = __DIR__ . '/../../includes/footer.php';
if (is_file($header)) require_once $header;
?>
<style>
  .site-header .brand-logo { width: 238px; height: auto; max-height: 68px; object-fit: contain; }
  .vcr-box { max-width: 1020px; margin: 32px auto; padding: 24px; background: #fff; border: 1px solid #dce3f0; border-radius: 12px; font-family: sans-serif; }
  .vcr-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 14px; }
  .vcr-full { grid-column: 1 / -1; }
  .vcr-box label { display: block; font-weight: 700; margin-bottom: 5px; font-size: 14px; }
  .vcr-box input[type="text"], .vcr-box input[type="tel"], .vcr-box input[type="email"], .vcr-box input[type="file"], .vcr-box select, .vcr-box textarea {
    width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box;
  }
  .vcr-pay { background: #f4f7fc; padding: 14px; border-radius: 8px; margin: 16px 0; font-weight: 700; }
  .vcr-btn { background: #173a8a; color: #fff; border: 0; padding: 11px 22px; border-radius: 8px; font-weight: 700; cursor: pointer; }
  .vcr-btn-ok { background: #15803d; color: #fff; border: 0; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
  .vcr-btn-fail { background: #b91c1c; color: #fff; border: 0; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
  .vcr-ok { background: #dcfce7; color: #14532d; padding: 12px; border-radius: 8px; margin-bottom: 14px; }
  .vcr-err { background: #fee2e2; color: #7f1d1d; padding: 12px; border-radius: 8px; margin-bottom: 14px; }
  .vcr-pin-box { background: #f8fafc; border: 1px solid #dce3f0; border-radius: 8px; padding: 12px; margin-bottom: 14px; font-size: 13.5px; }
  .vcr-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 12px; }
  .vcr-table th, .vcr-table td { border-bottom: 1px solid #e2e8f0; padding: 9px 8px; text-align: left; vertical-align: top; }
  .vcr-table th { background: #f8fafc; font-size: 11.5px; text-transform: uppercase; color: #475569; }
  @media (max-width: 700px) { .vcr-row { grid-template-columns: 1fr; } }
</style>

<div class="vcr-box">
  <h2>Register New Customer (Vendor: <?= h((string) $vendor['business_name']) ?>)</h2>

  <?php if ($savedMsg !== ''): ?>
    <div class="vcr-ok"><?= h($savedMsg) ?></div>
  <?php endif; ?>

  <?php if ($errors !== []): ?>
    <div class="vcr-err">
      <?php foreach ($errors as $err): ?><div><?= h($err) ?></div><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="get" action="register_customer.php" style="display:flex; gap:10px; align-items:end; margin-bottom:16px; flex-wrap:wrap;">
    <div>
      <label for="check_pin">Check Area Partners by PIN Code</label>
      <input type="text" id="check_pin" name="pin" maxlength="6" value="<?= h($old['pincode']) ?>" placeholder="e.g. 400706" style="width:180px;">
    </div>
    <button type="submit" class="vcr-btn" style="padding:9px 16px;">Check PIN</button>
  </form>

  <?php if (strlen($old['pincode']) === 6): ?>
    <div class="vcr-pin-box">
      <strong>Active Partners in PIN <?= h($old['pincode']) ?>:</strong>
      <?php if ($partnerCounts === []): ?>
        <span>No published active partners found for this PIN code yet.</span>
      <?php else: ?>
        <?php
        $items = [];
        foreach ($partnerCounts as $pc) {
            $items[] = h((string) $pc['cat_name']) . ': <strong>' . (int) $pc['cnt'] . '</strong>';
        }
        echo implode(' &bull; ', $items);
        ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data">
    <?= csrf_input() ?>
    <input type="hidden" name="submit_customer_reg" value="1">

    <div class="vcr-row">
      <div>
        <label for="pincode">Customer PIN Code *</label>
        <input type="text" id="pincode" name="pincode" maxlength="6" value="<?= h($old['pincode']) ?>" required>
      </div>
      <div>
        <label for="mobile">Customer Mobile *</label>
        <input type="tel" id="mobile" name="mobile" maxlength="10" value="<?= h($old['mobile']) ?>" required>
      </div>
      <div class="vcr-full">
        <label for="plan_key">Membership Plan *</label>
        <select id="plan_key" name="plan_key" required>
          <option value="">-- Select Plan --</option>
          <?php foreach ($plans as $p): ?>
            <option value="<?= h($p['key']) ?>" data-amt="<?= h((string) $p['amount']) ?>" <?= $old['plan_key'] === $p['key'] ? 'selected' : '' ?>>
              <?= h($p['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="full_name">Customer Full Name *</label>
        <input type="text" id="full_name" name="full_name" value="<?= h($old['full_name']) ?>" required>
      </div>
      <div>
        <label for="email">Email (Optional)</label>
        <input type="email" id="email" name="email" value="<?= h($old['email']) ?>">
      </div>
      <div class="vcr-full">
        <label for="photo">Customer Photograph (JPG/PNG/WEBP, max 2 MB) *</label>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" required>
      </div>
      <div class="vcr-full">
        <label for="address">Address *</label>
        <textarea id="address" name="address" rows="2" required><?= h($old['address']) ?></textarea>
      </div>
      <div class="vcr-full">
        <label style="font-weight:400;">
          <input type="checkbox" name="terms_accepted" value="1" required>
          Customer accepts terms &amp; conditions (discounts are not insurance or guaranteed free treatment).
        </label>
      </div>
    </div>

    <div class="vcr-pay">Payable Amount: ₹<span id="amtView">0.00</span></div>
    <button type="submit" class="vcr-btn">Create Registration &amp; Payment Request</button>
  </form>

  <hr style="margin:28px 0; border:0; border-top:1px solid #e2e8f0;">

  <h3>Registration &amp; Payment Status Tracker (F-NEW-2)</h3>
  <?php if ($recentRegs === []): ?>
    <p style="color:#5a6478; font-size:13.5px;">No customer registrations recorded under your vendor ID yet.</p>
  <?php else: ?>
    <div style="overflow-x:auto;">
      <table class="vcr-table">
        <thead>
          <tr>
            <th>Member ID</th>
            <th>Customer</th>
            <th>Card / Amount</th>
            <th>Payment Ref &amp; Status</th>
            <th>Paid Card Schedule</th>
            <th>Payment Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentRegs as $r):
              $sched = paid_card_schedule((string) $r['registration_date'], (string) $r['card_type'], (float) $r['amount']);
          ?>
            <tr>
              <td><strong><?= h((string) $r['member_code']) ?></strong></td>
              <td><?= h((string) $r['full_name']) ?><br><span style="color:#64748b;"><?= h((string) $r['mobile']) ?></span></td>
              <td><?= h(strtoupper((string) $r['card_type'])) ?> &mdash; ₹<?= h(number_format((float) $r['amount'], 2)) ?></td>
              <td>
                <?php if (!empty($r['gateway_transaction_id'])): ?>
                  <code><?= h((string) $r['gateway_transaction_id']) ?></code><br>
                <?php endif; ?>
                Pay: <strong><?= h((string) ($r['pay_status'] ?: 'pending')) ?></strong>
                (<?= h((string) ($r['verification_status'] ?: 'unverified')) ?>)<br>
                Reg: <strong><?= h((string) $r['reg_status']) ?></strong>
              </td>
              <td>
                <?php if ($sched !== null): ?>
                  Reg: <?= h($sched['reg_dmy']) ?><br>
                  Act: <?= h($sched['act_dmy']) ?> &rarr; Exp: <?= h($sched['exp_dmy']) ?><br>
                  <strong><?= h($sched['auto_status']) ?></strong>
                <?php else: ?>
                  <span style="color:#64748b;">N/A (Free/Non-paid)</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($r['reg_status'] === 'pending' && ($r['pay_status'] ?? 'pending') !== 'successful'): ?>
                  <form method="post" style="display:inline-flex; gap:6px; flex-wrap:wrap;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="update_payment_status" value="1">
                    <input type="hidden" name="reg_id" value="<?= (int) $r['reg_id'] ?>">
                    <button type="submit" name="next_status" value="successful" class="vcr-btn-ok">Verify Paid</button>
                    <button type="submit" name="next_status" value="failed" class="vcr-btn-fail">Mark Failed</button>
                  </form>
                <?php else: ?>
                  <span style="color:#64748b;">Settled</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<script>
(function () {
  var sel = document.getElementById('plan_key');
  var view = document.getElementById('amtView');
  function showAmt() {
    var opt = sel.options[sel.selectedIndex];
    var v = opt ? parseFloat(opt.getAttribute('data-amt') || '0') : 0;
    view.textContent = (isNaN(v) ? 0 : v).toFixed(2);
  }
  sel.addEventListener('change', showAmt);
  showAmt();
})();
</script>

<?php if (is_file($footer)) require_once $footer; ?>