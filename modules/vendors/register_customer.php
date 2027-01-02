<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/commission_helper.php';

$razorpayLib = __DIR__ . '/includes/razorpay.php';
if (!is_file($razorpayLib)) {
    $razorpayLib = __DIR__ . '/../cards/includes/razorpay.php';
}
if (is_file($razorpayLib)) {
    require_once $razorpayLib;
}

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : 'dev_vendor_login.php';
require_role(['vendor'], $loginTarget);

$vendorUserId = (int) (current_user_id() ?? 0);
if ($vendorUserId <= 0) {
    deny_unauthorized_access(401, 'Invalid session.', $loginTarget);
}

// ---------------------------------------------------------------------------
// Security headers (page contains customer PII, so never cache it)
// ---------------------------------------------------------------------------
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

const VP_MAX_PHOTO_BYTES    = 2 * 1024 * 1024;
const VP_MAX_PHOTO_PIXELS   = 16000000;   // blocks decompression-bomb images
const VP_MAX_REGS_PER_HOUR  = 30;         // per vendor, abuse / spam throttle

/** Errors safe to show to the vendor. Anything else is logged and shown generically. */
class VpUserError extends RuntimeException
{
}

$pdo = get_db_connection();

$vStmt = $pdo->prepare(
    'SELECT v.id, v.vendor_code, v.business_name, v.approval_status, v.activation_status, u.status AS user_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.user_id = :uid LIMIT 1'
);
$vStmt->execute([':uid' => $vendorUserId]);
$vendor = $vStmt->fetch();

if (!$vendor || $vendor['user_status'] !== 'active' || $vendor['approval_status'] !== 'approved' || $vendor['activation_status'] !== 'active') {
    deny_unauthorized_access(403, 'Active approved vendor account required.');
}
$vendorId = (int) $vendor['id'];

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
if (!function_exists('h')) {
    function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function vp_error_message(Throwable $e, string $fallback): string
{
    if ($e instanceof VpUserError) {
        return $e->getMessage();
    }
    error_log('[register_customer] ' . get_class($e) . ': ' . $e->getMessage());
    return $fallback;
}

function vp_redirect_self(): never
{
    header('Location: register_customer.php', true, 303);
    exit;
}

function vp_razorpay_env_mismatch(): bool
{
    if (!function_exists('env_value')) {
        return false;
    }
    $kid = trim((string) env_value('RAZORPAY_KEY_ID', ''));
    if ($kid === '') {
        return false;
    }
    $rawEnv = strtolower(trim((string) env_value('APP_ENV', 'production')));
    $isProd = !in_array($rawEnv, ['local', 'development', 'dev'], true);
    if ($isProd && str_starts_with($kid, 'rzp_test_')) {
        return true;
    }
    if (!$isProd && str_starts_with($kid, 'rzp_live_')) {
        return true;
    }
    return false;
}

function vp_has_razorpay_keys(): bool
{
    if (!function_exists('env_value') || !function_exists('cards_api') || !function_exists('cards_key')) {
        return false;
    }
    $kid  = trim((string) env_value('RAZORPAY_KEY_ID', ''));
    $ksec = trim((string) env_value('RAZORPAY_KEY_SECRET', ''));
    if ($kid === '' || $ksec === '') {
        return false;
    }
    if (vp_razorpay_env_mismatch()) {
        error_log('[register_customer] Razorpay key prefix does not match APP_ENV; disabling online gateway.');
        return false;
    }
    return true;
}

function vp_is_test_key(string $keyId): bool
{
    return str_starts_with($keyId, 'rzp_test_');
}

/**
 * Manual "mark as paid" is ONLY allowed in a local/dev environment with no Razorpay keys.
 * In production this is always false, so a vendor can never self-approve a payment.
 */
function vp_manual_verify_allowed(): bool
{
    if (vp_has_razorpay_keys() || vp_razorpay_env_mismatch() || !function_exists('env_value')) {
        return false;
    }
    $env = strtolower(trim((string) env_value('APP_ENV', 'production')));
    return in_array($env, ['local', 'development', 'dev'], true);
}

function vp_clean_line(string $v, int $maxChars): string
{
    if (!mb_check_encoding($v, 'UTF-8')) {
        return '';
    }
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = preg_replace('/\s+/u', ' ', $v) ?? '';
    return mb_substr(trim($v), 0, $maxChars, 'UTF-8');
}

function vp_clean_multiline(string $v, int $maxChars): string
{
    if (!mb_check_encoding($v, 'UTF-8')) {
        return '';
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = preg_replace('/[ \t]+/u', ' ', $v) ?? '';
    $v = preg_replace('/\n{3,}/', "\n\n", $v) ?? '';
    return mb_substr(trim($v), 0, $maxChars, 'UTF-8');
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

function make_pay_ref(PDO $pdo, string $prefix = 'PAY_'): string
{
    for ($i = 0; $i < 20; $i++) {
        $ref = $prefix . make_code('', 10);
        $chk = $pdo->prepare('SELECT 1 FROM payments WHERE gateway_transaction_id = :t LIMIT 1');
        $chk->execute([':t' => $ref]);
        if ($chk->fetchColumn() === false) {
            return $ref;
        }
    }
    throw new RuntimeException('Could not generate unique payment reference.');
}

function vp_is_cash_payment_row(?array $payRow): bool
{
    if (!is_array($payRow)) {
        return false;
    }
    $gw = strtolower(trim((string) ($payRow['gateway'] ?? '')));
    $pm = strtolower(trim((string) ($payRow['payment_method'] ?? '')));
    return in_array($gw, ['vendor_cash', 'cash-vendor', 'cash'], true) || $pm === 'cash';
}

function write_single_audit(PDO $pdo, int $userId, string $action, string $recordId, string $note): void
{
    $ip     = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua     = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, module, record_id, new_values, ip_address, user_agent, request_method)
         VALUES (:uid, :act, "vendors", :rid, :val, :ip, :ua, :m)'
    )->execute([
        ':uid' => $userId,
        ':act' => substr($action, 0, 100),
        ':rid' => substr($recordId, 0, 100),
        ':val' => json_encode(['note' => mb_substr($note, 0, 500, 'UTF-8')], JSON_UNESCAPED_UNICODE),
        ':ip'  => $ip !== '' ? $ip : null,
        ':ua'  => $ua !== '' ? $ua : null,
        ':m'   => $method !== '' ? $method : null,
    ]);
}

/** Audit logging for security events outside a transaction; must never break the request. */
function vp_audit_safe(PDO $pdo, int $userId, string $action, string $recordId, string $note): void
{
    try {
        write_single_audit($pdo, $userId, $action, $recordId, $note);
    } catch (Throwable $e) {
        error_log('[register_customer] audit failed: ' . $e->getMessage());
    }
}

function vp_create_member_card_for_registration(
    PDO $pdo,
    int $registrationId,
    int $memberId,
    string $cardType,
    ?array $dates,
    string $status,
    bool $isPaid,
    ?string $planKey = null
): int {
    $type = strtolower(trim($cardType));
    if (!in_array($type, ['health', 'gold', 'diagnostic', 'addon_resort'], true)) {
        return 0;
    }

    $existingStmt = $pdo->prepare(
        'SELECT id FROM member_cards WHERE registration_id = :rid OR (member_id = :mid AND card_type = :ct) LIMIT 1 FOR UPDATE'
    );
    $existingStmt->execute([':rid' => $registrationId, ':mid' => $memberId, ':ct' => $type]);
    $existingId = $existingStmt->fetchColumn();
    if ($existingId !== false) {
        return (int) $existingId;
    }

    $prefix = match ($type) {
        'gold'         => 'G',
        'diagnostic'   => 'D',
        'addon_resort' => 'A',
        default        => 'H',
    };

    $cardNumber = '';
    $cardCheck = $pdo->prepare('SELECT 1 FROM member_cards WHERE card_number = :num LIMIT 1');
    for ($i = 0; $i < 15; $i++) {
        $candidate = $prefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $cardCheck->execute([':num' => $candidate]);
        if ($cardCheck->fetchColumn() === false) {
            $cardNumber = $candidate;
            break;
        }
    }
    if ($cardNumber === '') {
        $cardNumber = $prefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(6)));
    }

    $verificationToken = bin2hex(random_bytes(32));
    $hasPlanKey = function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_cards', 'plan_key');

    $cols = [
        'registration_id',
        'member_id',
        'card_type',
        'card_number',
        'verification_token',
        'generation_status',
        'status',
        'registration_date',
    ];
    $vals = [
        ':rid',
        ':mid',
        ':ct',
        ':cnum',
        ':vtok',
        "'pending'",
        ':cst',
        'NOW()',
    ];
    $params = [
        ':rid'  => $registrationId,
        ':mid'  => $memberId,
        ':ct'   => $type,
        ':cnum' => $cardNumber,
        ':vtok' => $verificationToken,
        ':cst'  => $status,
    ];

    if ($isPaid && $dates !== null) {
        $cols[] = 'payment_date';
        $vals[] = 'NOW()';
        $cols[] = 'activation_date';
        $vals[] = ':act';
        $params[':act'] = $dates['act_ymd'] . ' 00:00:00';
        $cols[] = 'expiry_date';
        $vals[] = ':exp';
        $params[':exp'] = $dates['exp_ymd'];
    }
    if ($hasPlanKey && $planKey !== null && $planKey !== '') {
        $cols[] = 'plan_key';
        $vals[] = ':pkey';
        $params[':pkey'] = $planKey;
    }

    $sql = sprintf('INSERT INTO member_cards (%s) VALUES (%s)', implode(', ', $cols), implode(', ', $vals));
    $pdo->prepare($sql)->execute($params);
    return (int) $pdo->lastInsertId();
}

function paid_card_schedule(string $regDateStr, string $cardType, float $amount): ?array
{
    $type = strtolower(trim($cardType));
    if ($type === 'free' || $type === 'none' || $amount <= 0) {
        return null;
    }
    $tz  = new DateTimeZone('Asia/Kolkata');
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

// ---------------------------------------------------------------------------
// Photo upload helpers
// ---------------------------------------------------------------------------

/** Validates the upload and returns its real MIME type. Throws VpUserError if unacceptable. */
function vp_validate_photo(array $file): string
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        throw new VpUserError('Photo upload failed. Please try again with a file under 2 MB.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new VpUserError('Invalid photo upload.');
    }
    $size = filesize($tmp);
    if ($size === false || $size < 1 || $size > VP_MAX_PHOTO_BYTES) {
        throw new VpUserError('Photo must be under 2 MB.');
    }

    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png'  => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];
    if (!isset($allowed[$mime])) {
        throw new VpUserError('Only JPG, PNG, or WEBP photos allowed.');
    }

    $info = @getimagesize($tmp);
    if ($info === false || (int) $info[2] !== $allowed[$mime]) {
        throw new VpUserError('The uploaded file is not a valid image.');
    }
    $w = (int) $info[0];
    $hgt = (int) $info[1];
    if ($w < 50 || $hgt < 50 || ($w * $hgt) > VP_MAX_PHOTO_PIXELS) {
        throw new VpUserError('Photo dimensions are not acceptable.');
    }

    return $mime;
}

/**
 * Stores the photo by re-encoding with GD (strips EXIF/GPS, fixes orientation, rejects corrupt files).
 * Never falls back to a raw move_uploaded_file().
 */
function vp_store_photo(string $tmp, string $mime, string $dest): void
{
    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Photo storage directory is not writable.');
    }

    if (!extension_loaded('gd')) {
        error_log('[register_customer] PHP GD extension is not loaded; refusing raw photo upload.');
        throw new VpUserError('Photo processing is temporarily unavailable. Please contact support.');
    }

    $img = false;
    if ($mime === 'image/jpeg') {
        $img = @imagecreatefromjpeg($tmp);
    } elseif ($mime === 'image/png') {
        $img = @imagecreatefrompng($tmp);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $img = @imagecreatefromwebp($tmp);
    }

    if ($img === false) {
        throw new VpUserError('The uploaded photo is corrupted or unreadable. Please upload a valid image.');
    }

    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmp);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = @imagerotate($img, $angle, 0);
            if ($rotated !== false) {
                $img = $rotated;
            }
        }
    }

    if ($mime !== 'image/jpeg') {
        imagealphablending($img, false);
        imagesavealpha($img, true);
    }

    $ok = false;
    if ($mime === 'image/jpeg') {
        $ok = imagejpeg($img, $dest, 88);
    } elseif ($mime === 'image/png') {
        $ok = imagepng($img, $dest, 6);
    } elseif (function_exists('imagewebp')) {
        $ok = imagewebp($img, $dest, 85);
    }

    if (!$ok) {
        if (is_file($dest)) {
            @unlink($dest);
        }
        throw new RuntimeException('Failed to save photo.');
    }
    @chmod($dest, 0644);
}

// ---------------------------------------------------------------------------
// Razorpay helpers (all verification happens server-side)
// ---------------------------------------------------------------------------
function vp_signature_valid(string $orderId, string $paymentId, string $signature): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $signature)) {
        return false;
    }
    $secret = trim((string) cards_key('KEY_SECRET'));
    if ($secret === '') {
        return false;
    }
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
    return hash_equals($expected, $signature);
}

function vp_fetch_payment(string $paymentId): array
{
    try {
        $res = cards_api('payments/' . $paymentId);
    } catch (Throwable $e) {
        error_log('[register_customer] Razorpay payment fetch failed: ' . $e->getMessage());
        if (function_exists('security_log_event')) {
            security_log_event('vendor_razorpay_fetch_failed', 'payments', 'MEDIUM', 'Vendor Razorpay payment fetch failed (' . get_class($e) . ')', null);
        }
        throw new VpUserError('Could not confirm the payment with Razorpay. Please try again.');
    }
    return is_array($res) ? $res : [];
}

/** @return array<int, array> payments attempted against a Razorpay order */
function vp_fetch_order_payments(string $orderId): array
{
    try {
        $res = cards_api('orders/' . $orderId . '/payments');
    } catch (Throwable $e) {
        error_log('[register_customer] Razorpay order payments fetch failed: ' . $e->getMessage());
        throw new VpUserError('Could not reach Razorpay to check this order. Please try again.');
    }
    $items = is_array($res) ? ($res['items'] ?? []) : [];
    return is_array($items) ? $items : [];
}

function vp_get_vendor_payment(PDO $pdo, int $regId, int $vendorId): array
{
    $st = $pdo->prepare(
        'SELECT p.amount, p.gateway, p.payment_method, p.gateway_order_id, p.status AS pay_status, mr.status AS reg_status
         FROM payments p
         INNER JOIN member_registrations mr ON mr.id = p.registration_id
         WHERE p.registration_id = :rid AND mr.vendor_id = :vid
         ORDER BY p.id DESC LIMIT 1'
    );
    $st->execute([':rid' => $regId, ':vid' => $vendorId]);
    $row = $st->fetch();
    if (!$row) {
        throw new VpUserError('Payment record not found for your vendor account.');
    }
    return $row;
}

/**
 * Settles a registration from a payment object that was fetched from Razorpay's API.
 * Re-validates order, status, currency and amount, then hands over to the locked settle function.
 */
function vp_settle_from_gateway(
    PDO $pdo,
    int $vendorId,
    int $vendorUserId,
    int $regId,
    string $rzpOrderId,
    array $remote
): string {
    $payId = (string) ($remote['id'] ?? '');
    if (!preg_match('/^pay_[a-zA-Z0-9]+$/D', $payId)) {
        throw new VpUserError('Razorpay returned an invalid payment ID.');
    }
    if (($remote['order_id'] ?? '') !== $rzpOrderId || ($remote['status'] ?? '') !== 'captured') {
        throw new VpUserError('Razorpay payment is not captured for this order.');
    }
    if ((string) ($remote['currency'] ?? '') !== 'INR') {
        throw new VpUserError('Payment currency does not match.');
    }
    $method = (isset($remote['method']) && is_string($remote['method']) && $remote['method'] !== '')
        ? substr($remote['method'], 0, 30)
        : 'razorpay';

    return vp_settle_registration_payment(
        $pdo,
        $vendorId,
        $vendorUserId,
        $regId,
        'successful',
        $rzpOrderId,
        $payId,
        $method,
        (int) ($remote['amount'] ?? 0),
        true
    );
}

/** "Check Payment Status": asks Razorpay directly whether this order has a captured payment. */
function vp_sync_from_razorpay(PDO $pdo, int $vendorId, int $vendorUserId, int $regId): string
{
    $info    = vp_get_vendor_payment($pdo, $regId, $vendorId);
    $orderId = trim((string) ($info['gateway_order_id'] ?? ''));
    if (!preg_match('/^order_[a-zA-Z0-9]+$/D', $orderId)) {
        throw new VpUserError('This registration has no Razorpay order to check.');
    }
    foreach (vp_fetch_order_payments($orderId) as $item) {
        if (is_array($item) && ($item['status'] ?? '') === 'captured' && ($item['order_id'] ?? '') === $orderId) {
            return vp_settle_from_gateway($pdo, $vendorId, $vendorUserId, $regId, $orderId, $item);
        }
    }
    throw new VpUserError('No captured Razorpay payment found for this registration yet.');
}

/** Prevents a vendor from marking a registration failed when the customer has actually paid. */
function vp_block_if_gateway_paid(PDO $pdo, int $vendorId, int $regId): void
{
    if (!vp_has_razorpay_keys()) {
        return;
    }
    $info    = vp_get_vendor_payment($pdo, $regId, $vendorId);
    $orderId = trim((string) ($info['gateway_order_id'] ?? ''));
    if (!preg_match('/^order_[a-zA-Z0-9]+$/D', $orderId)) {
        return;
    }
    foreach (vp_fetch_order_payments($orderId) as $item) {
        if (is_array($item) && in_array((string) ($item['status'] ?? ''), ['captured', 'authorized'], true)) {
            throw new VpUserError('Razorpay shows a payment for this order. Use "Check Payment Status" instead of marking it failed.');
        }
    }
}

// ---------------------------------------------------------------------------
// Core settlement (transactional, row-locked)
// ---------------------------------------------------------------------------
function vp_settle_registration_payment(
    PDO $pdo,
    int $vendorId,
    int $vendorUserId,
    int $regId,
    string $nextStatus,
    ?string $gatewayOrderId = null,
    ?string $gatewayPaymentId = null,
    ?string $paymentMethod = null,
    ?int $paidPaise = null,
    bool $viaGateway = false,
    bool $isCash = false
): string {
    if (!in_array($nextStatus, ['successful', 'failed', 'cancelled'], true)) {
        throw new VpUserError('Invalid payment status selected.');
    }

    $pdo->beginTransaction();
    try {
        $rStmt = $pdo->prepare(
            'SELECT mr.id, mr.member_id, mr.vendor_id, mr.card_type, mr.amount, mr.status AS reg_status,
                    mr.registration_date, m.full_name, m.member_code, m.mobile, m.distributor_id
             FROM member_registrations mr
             INNER JOIN members m ON m.id = mr.member_id
             WHERE mr.id = :rid AND mr.vendor_id = :vid
             LIMIT 1 FOR UPDATE'
        );
        $rStmt->execute([':rid' => $regId, ':vid' => $vendorId]);
        $regRow = $rStmt->fetch();

        if (!$regRow) {
            throw new VpUserError('Registration not found for your vendor account.');
        }
        if ($regRow['reg_status'] === 'successful') {
            throw new VpUserError('Registration is already paid/successful. Duplicate payment is blocked.');
        }
        $allowLateGateway = $viaGateway && $nextStatus === 'successful' && $regRow['reg_status'] === 'failed';
        if ($regRow['reg_status'] !== 'pending' && !$allowLateGateway) {
            throw new VpUserError('Only pending registrations can be updated.');
        }
        if ($allowLateGateway) {
            $dupChk = $pdo->prepare(
                'SELECT 1 FROM members m
                 INNER JOIN member_registrations mr ON mr.member_id = m.id
                 WHERE m.mobile = :mob AND mr.card_type = :ct
                   AND mr.status IN ("pending","successful")
                   AND mr.id <> :rid
                 LIMIT 1 FOR UPDATE'
            );
            $dupChk->execute([
                ':mob' => (string) $regRow['mobile'],
                ':ct'  => (string) $regRow['card_type'],
                ':rid' => $regId,
            ]);
            if ($dupChk->fetchColumn() !== false) {
                throw new VpUserError('Another pending or active registration exists for this mobile and card type. Please contact admin to refund this payment.');
            }
        }

        $pStmt = $pdo->prepare(
            'SELECT id, gateway, gateway_order_id, gateway_transaction_id, payment_method, amount, status
             FROM payments
             WHERE registration_id = :rid
             ORDER BY id DESC
             LIMIT 1 FOR UPDATE'
        );
        $pStmt->execute([':rid' => $regId]);
        $payRow = $pStmt->fetch();

        if ($payRow && $payRow['status'] === 'successful') {
            throw new VpUserError('Payment is already marked successful. Duplicate payment is blocked.');
        }

        $cashMode = !$viaGateway && ($isCash || vp_is_cash_payment_row($payRow ?: null));
        if ($cashMode && $payRow && in_array((string) ($payRow['gateway'] ?? ''), ['Razorpay', 'Razorpay-renewal'], true)) {
            throw new VpUserError('This registration has a Razorpay order. Use "Check Payment Status" instead of cash confirmation.');
        }

        // Approved policy (NEW-SEC-02 Option B): Vendors cannot self-verify or settle cash payments.
        if ($cashMode && $nextStatus === 'successful') {
            throw new VpUserError('Cash payments require independent Admin verification and cannot be self-verified by a Vendor.');
        }

        if ($nextStatus === 'successful') {
            if ($viaGateway) {
                if ($gatewayOrderId === null || $gatewayPaymentId === null || $paidPaise === null) {
                    throw new VpUserError('Incomplete gateway payment details.');
                }
                if (!$payRow) {
                    throw new VpUserError('Payment record not found.');
                }
                $storedOrder = trim((string) ($payRow['gateway_order_id'] ?? ''));
                if ($storedOrder === '' || !hash_equals($storedOrder, $gatewayOrderId)) {
                    throw new VpUserError('Razorpay order does not match this registration.');
                }
                $expectedPaise = (int) round(((float) $regRow['amount']) * 100);
                if ($paidPaise !== $expectedPaise) {
                    throw new VpUserError('Paid amount does not match the registration amount.');
                }
                // A single Razorpay payment can only ever settle ONE registration.
                $reuse = $pdo->prepare(
                    'SELECT 1 FROM payments WHERE gateway_transaction_id = :t AND registration_id <> :rid LIMIT 1'
                );
                $reuse->execute([':t' => $gatewayPaymentId, ':rid' => $regId]);
                if ($reuse->fetchColumn() !== false) {
                    throw new VpUserError('This Razorpay payment has already been used for another registration.');
                }
            } elseif (!$cashMode && !vp_manual_verify_allowed()) {
                throw new VpUserError('Manual payment confirmation is disabled. Payment must be completed through Razorpay.');
            }
        }

        if ($cashMode) {
            $existingTx = trim((string) ($payRow['gateway_transaction_id'] ?? ''));
            $txId = $gatewayPaymentId ?: ($existingTx !== '' ? $existingTx : make_pay_ref($pdo, 'CASH_'));
            $existingOrd = trim((string) ($payRow['gateway_order_id'] ?? ''));
            $ordId = $gatewayOrderId ?: ($existingOrd !== '' ? $existingOrd : ('CASH-' . $regId . '-' . substr($txId, -6)));
            $gatewayName = 'vendor_cash';
            $paymentMethod = 'cash';
        } else {
            $txId = $gatewayPaymentId ?: (string) ($payRow['gateway_transaction_id'] ?? make_pay_ref($pdo));
            $ordId = $gatewayOrderId ?: (string) ($payRow['gateway_order_id'] ?? ('ORD-' . $regId));
            $gatewayName = $viaGateway ? 'Razorpay' : (string) ($payRow['gateway'] ?? 'razorpay_test');
        }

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

            $todayIst = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $nextMemberStatus = ($sched && $sched['act_ymd'] > $todayIst) ? 'approved' : 'active';
            $pdo->prepare('UPDATE members SET status = :st WHERE id = :mid')
                ->execute([':st' => $nextMemberStatus, ':mid' => (int) $regRow['member_id']]);

            if ($sched) {
                $nextCardStatus = ($sched['act_ymd'] > $todayIst) ? 'inactive' : 'active';
                $existingCardStmt = $pdo->prepare('SELECT id FROM member_cards WHERE registration_id = :rid LIMIT 1 FOR UPDATE');
                $existingCardStmt->execute([':rid' => $regId]);
                if ($existingCardStmt->fetchColumn() !== false) {
                    $pdo->prepare(
                        'UPDATE member_cards
                         SET status = :cst,
                             payment_date = COALESCE(payment_date, NOW()),
                             activation_date = :act,
                             expiry_date = :exp
                         WHERE registration_id = :rid
                           AND status IN ("pending", "inactive", "active")'
                    )->execute([
                        ':cst' => $nextCardStatus,
                        ':act' => $sched['act_ymd'] . ' 00:00:00',
                        ':exp' => $sched['exp_ymd'],
                        ':rid' => $regId,
                    ]);
                } else {
                    vp_create_member_card_for_registration(
                        $pdo,
                        $regId,
                        (int) $regRow['member_id'],
                        (string) $regRow['card_type'],
                        $sched,
                        $nextCardStatus,
                        true
                    );
                }
            }

            if ($payRow) {
                $paymentId = (int) $payRow['id'];
                $pdo->prepare(
                    'UPDATE payments
                     SET gateway = :gw,
                         gateway_order_id = :ord,
                         gateway_transaction_id = :txid,
                         payment_method = COALESCE(:pm, payment_method),
                         status = "successful",
                         verification_status = "verified",
                         payment_date = COALESCE(payment_date, NOW()),
                         verification_date = NOW()
                     WHERE id = :pid'
                )->execute([
                    ':gw'   => $gatewayName,
                    ':ord'  => $ordId,
                    ':txid' => $txId,
                    ':pm'   => $paymentMethod,
                    ':pid'  => $paymentId,
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO payments
                       (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status, payment_date, verification_date)
                     VALUES (:rid, :mid, :gw, :ord, :txid, :amt, :pm, "successful", "verified", NOW(), NOW())'
                )->execute([
                    ':rid'  => $regId,
                    ':mid'  => (int) $regRow['member_id'],
                    ':gw'   => $gatewayName,
                    ':ord'  => $ordId,
                    ':txid' => $txId,
                    ':amt'  => (float) $regRow['amount'],
                    ':pm'   => $paymentMethod ?? 'razorpay',
                ]);
                $paymentId = (int) $pdo->lastInsertId();
            }

            // Record vendor commission via centralized commission_helper.php (uses commission_rules + idempotent commission_key).
            $amtFloat = (float) $regRow['amount'];
            if ($amtFloat > 0) {
                $commRes = record_vendor_registration_commission($pdo, $regId, $vendorUserId);
                if (empty($commRes['success'])) {
                    throw new RuntimeException((string) ($commRes['message'] ?? 'Unable to record vendor commission.'));
                }
            }

            write_single_audit($pdo, $vendorUserId, 'vendor_payment_verified', (string) $regId, 'Verified ' . $txId . ' for ' . $regRow['member_code']);
            $pdo->commit();
            return 'Payment confirmed (' . $txId . ') for ' . $regRow['member_code'] . ' — ' . $regRow['full_name'] . '.';
        }

        $pdo->prepare('UPDATE member_registrations SET status = :st WHERE id = :rid')
            ->execute([':st' => $nextStatus, ':rid' => $regId]);

        if ($payRow) {
            $pdo->prepare(
                'UPDATE payments
                 SET status = :st,
                     verification_status = CASE WHEN :vst = "failed" THEN "failed" ELSE verification_status END
                 WHERE id = :pid'
            )->execute([
                ':st'  => $nextStatus,
                ':vst' => $nextStatus,
                ':pid' => (int) $payRow['id'],
            ]);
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

// ---------------------------------------------------------------------------
// Page state
// ---------------------------------------------------------------------------
$plans = [
    ['key' => 'health_basic',    'card_type' => 'health', 'name' => 'Basic Health (₹50) — Diagnostic Centres', 'amount' => 50.00],
    ['key' => 'health_standard', 'card_type' => 'health', 'name' => 'Standard Health (₹100) — Diagnostic + Medical Stores', 'amount' => 100.00],
    ['key' => 'health_silver',   'card_type' => 'health', 'name' => 'Silver Health (₹150) — Diagnostic + Medical + Hospitals', 'amount' => 150.00],
    ['key' => 'health_premium',  'card_type' => 'health', 'name' => 'Premium Health (₹200) — Diagnostic + Medical + Hospitals + Clinics', 'amount' => 200.00],
    ['key' => 'gold_365',        'card_type' => 'gold',   'name' => 'Gold Card (₹299) — All Health + Additional Partner Categories', 'amount' => 299.00],
];

$errors = [];
$old = [
    'pincode'      => preg_replace('/\D/', '', is_string($_GET['pin'] ?? null) ? $_GET['pin'] : '') ?? '',
    'plan_key'     => '',
    'payment_mode' => 'razorpay',
    'full_name'    => '',
    'mobile'       => '',
    'email'        => '',
    'address'      => '',
];

$savedMsg = (string) ($_SESSION['vcr_saved'] ?? '');
unset($_SESSION['vcr_saved']);

$rzpEnvMismatch = vp_razorpay_env_mismatch();
$rzpEnabled     = vp_has_razorpay_keys();
$rzpKeyId       = $rzpEnabled ? trim((string) env_value('RAZORPAY_KEY_ID', '')) : '';
$rzpIsTest      = $rzpEnabled && vp_is_test_key($rzpKeyId);
$manualOk       = vp_manual_verify_allowed();
$canCheckPay    = $rzpEnabled || $manualOk;

// ---------------------------------------------------------------------------
// POST handling
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // Body exceeded post_max_size, PHP dropped everything including the CSRF token.
        $errors[] = 'The submitted request was too large. Please upload a photo under 2 MB.';
    } else {
        require_valid_csrf();

        if (isset($_POST['verify_razorpay_payment'])) {
            // ----- Razorpay Checkout callback -----
            $regId        = (int) ($_POST['reg_id'] ?? 0);
            $rzpOrderId   = trim((string) ($_POST['razorpay_order_id'] ?? ''));
            $rzpPaymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
            $rzpSignature = strtolower(trim((string) ($_POST['razorpay_signature'] ?? '')));

            try {
                if (!$rzpEnabled) {
                    throw new VpUserError('Razorpay keys are not configured yet.');
                }
                if ($regId <= 0
                    || !preg_match('/^order_[a-zA-Z0-9]+$/D', $rzpOrderId)
                    || !preg_match('/^pay_[a-zA-Z0-9]+$/D', $rzpPaymentId)) {
                    throw new VpUserError('Invalid registration, Razorpay order, or payment ID.');
                }

                $pInfo = vp_get_vendor_payment($pdo, $regId, $vendorId);
                if (vp_is_cash_payment_row($pInfo)) {
                    throw new VpUserError('Cash payments require independent Admin verification.');
                }
                if (!in_array((string) ($pInfo['reg_status'] ?? ''), ['pending', 'failed'], true)) {
                    throw new VpUserError('Only pending or failed registrations can be verified.');
                }

                // The order ID must be EXACTLY the one we created for this registration.
                $storedOrderId = trim((string) ($pInfo['gateway_order_id'] ?? ''));
                if (!preg_match('/^order_[a-zA-Z0-9]+$/D', $storedOrderId) || !hash_equals($storedOrderId, $rzpOrderId)) {
                    throw new VpUserError('Razorpay order ID does not match this vendor registration.');
                }

                if (!vp_signature_valid($rzpOrderId, $rzpPaymentId, $rzpSignature)) {
                    vp_audit_safe($pdo, $vendorUserId, 'vendor_payment_signature_failed', (string) $regId, 'Invalid signature for ' . $rzpPaymentId);
                    if (function_exists('security_log_event')) {
                        security_log_event('vendor_payment_signature_failed', 'payments', 'HIGH', 'Invalid Razorpay signature on vendor payment verification', $vendorUserId, ['reg_id' => $regId], true);
                    }
                    throw new VpUserError('Payment signature verification failed.');
                }

                $remote = vp_fetch_payment($rzpPaymentId);
                if (($remote['id'] ?? '') !== $rzpPaymentId) {
                    throw new VpUserError('Razorpay returned an unexpected payment.');
                }

                $_SESSION['vcr_saved'] = vp_settle_from_gateway($pdo, $vendorId, $vendorUserId, $regId, $rzpOrderId, $remote);
                vp_redirect_self();
            } catch (Throwable $e) {
                $errors[] = vp_error_message($e, 'Razorpay payment verification failed.');
            }
        } elseif (isset($_POST['update_payment_status'])) {
            // ----- Check payment status / mark failed -----
            $regId      = (int) ($_POST['reg_id'] ?? 0);
            $nextStatus = (string) ($_POST['next_status'] ?? '');

            try {
                if ($regId <= 0 || !in_array($nextStatus, ['successful', 'failed', 'cancelled'], true)) {
                    throw new VpUserError('Invalid request.');
                }

                if ($nextStatus === 'successful') {
                    $pCheck = vp_get_vendor_payment($pdo, $regId, $vendorId);
                    $isCashPending = vp_is_cash_payment_row($pCheck);
                    if ($isCashPending) {
                        vp_audit_safe($pdo, $vendorUserId, 'vendor_cash_self_verify_denied', (string) $regId, 'Blocked vendor self-verification attempt on cash registration #' . $regId);
                        if (function_exists('security_log_event')) {
                            security_log_event('vendor_cash_self_verify_denied', 'payments', 'HIGH', 'Vendor attempted to self-verify pending cash payment', $vendorUserId, ['reg_id' => $regId], true);
                        }
                        throw new VpUserError('Cash payments require independent Admin verification and cannot be self-verified by a Vendor.');
                    } elseif ($rzpEnabled) {
                        // Never trust the vendor: ask Razorpay whether the order was really paid.
                        $_SESSION['vcr_saved'] = vp_sync_from_razorpay($pdo, $vendorId, $vendorUserId, $regId);
                    } elseif ($manualOk) {
                        // Local/dev only (APP_ENV=local, no Razorpay keys).
                        $_SESSION['vcr_saved'] = vp_settle_registration_payment($pdo, $vendorId, $vendorUserId, $regId, 'successful');
                    } else {
                        throw new VpUserError('Online payments are not configured, so payment cannot be confirmed.');
                    }
                } else {
                    vp_block_if_gateway_paid($pdo, $vendorId, $regId);
                    $_SESSION['vcr_saved'] = vp_settle_registration_payment($pdo, $vendorId, $vendorUserId, $regId, $nextStatus);
                }
                vp_redirect_self();
            } catch (Throwable $e) {
                $errors[] = vp_error_message($e, 'Could not update payment status.');
            }
        } elseif (isset($_POST['submit_customer_reg'])) {
            // ----- New customer registration -----
            $old['pincode']      = preg_replace('/\D/', '', is_string($_POST['pincode'] ?? null) ? $_POST['pincode'] : '') ?? '';
            $old['plan_key']     = vp_clean_line(is_string($_POST['plan_key'] ?? null) ? $_POST['plan_key'] : '', 50);
            $rawPayMode          = strtolower(vp_clean_line(is_string($_POST['payment_mode'] ?? null) ? $_POST['payment_mode'] : 'razorpay', 20));
            $old['payment_mode'] = in_array($rawPayMode, ['razorpay', 'cash'], true) ? $rawPayMode : 'razorpay';
            $old['full_name']    = vp_clean_line(is_string($_POST['full_name'] ?? null) ? $_POST['full_name'] : '', 100);
            $old['mobile']       = preg_replace('/\D/', '', is_string($_POST['mobile'] ?? null) ? $_POST['mobile'] : '') ?? '';
            $old['email']        = vp_clean_line(is_string($_POST['email'] ?? null) ? $_POST['email'] : '', 254);
            $old['address']      = vp_clean_multiline(is_string($_POST['address'] ?? null) ? $_POST['address'] : '', 500);
            $agreed              = !empty($_POST['terms_accepted']);

            $chosen = null;
            foreach ($plans as $p) {
                if ($p['key'] === $old['plan_key']) {
                    $chosen = $p;
                    break;
                }
            }

            if ($chosen === null) $errors[] = 'Select a plan.';
            if (!preg_match('/^[1-9][0-9]{5}$/D', $old['pincode'])) $errors[] = 'Enter a valid 6-digit PIN code.';
            if (mb_strlen($old['full_name'], 'UTF-8') < 2
                || !preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'\-]*$/u', $old['full_name'])) {
                $errors[] = 'Enter the customer\'s full name (letters only, 2–100 characters).';
            }
            if (!preg_match('/^[6-9][0-9]{9}$/D', $old['mobile'])) $errors[] = 'Enter a valid 10-digit Indian mobile number.';
            if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email.';
            if (mb_strlen($old['address'], 'UTF-8') < 5) $errors[] = 'Enter customer address (at least 5 characters).';
            if (!$agreed) $errors[] = 'Accept terms & conditions.';

            // Throttle: stops a compromised/abusive vendor session from spamming members + Razorpay orders.
            if ($errors === []) {
                $rate = $pdo->prepare(
                    'SELECT COUNT(*) FROM member_registrations
                     WHERE vendor_id = :vid AND registration_date >= (NOW() - INTERVAL 1 HOUR)'
                );
                $rate->execute([':vid' => $vendorId]);
                if ((int) $rate->fetchColumn() >= VP_MAX_REGS_PER_HOUR) {
                    $errors[] = 'Too many registrations in the last hour. Please try again later.';
                }
            }

            $photoTmp  = null;
            $photoMime = null;
            $file = $_FILES['photo'] ?? null;
            if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                $errors[] = 'Upload a customer photograph.';
            } else {
                try {
                    $photoMime = vp_validate_photo($file);
                    $photoTmp  = (string) $file['tmp_name'];
                } catch (Throwable $e) {
                    $errors[] = vp_error_message($e, 'Photo could not be processed.');
                }
            }

            if ($errors === [] && $chosen !== null && $photoTmp !== null && $photoMime !== null) {
                $savedPhotoAbs = null;
                $lockName = 'vp_reg_' . substr(hash('sha256', $old['mobile'] . '|' . $chosen['card_type']), 0, 56);
                $gotLock = false;
                try {
                    $extMap     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $photoName  = 'cust_' . $vendorId . '_' . bin2hex(random_bytes(12)) . '.' . $extMap[$photoMime];
                    $photoAbs   = __DIR__ . '/../../storage/vendor_member_photos/' . $photoName;
                    $photoPath  = 'storage/vendor_member_photos/' . $photoName;

                    $lockStmt = $pdo->prepare('SELECT GET_LOCK(:lk, 5)');
                    $lockStmt->execute([':lk' => $lockName]);
                    $gotLock = ((int) $lockStmt->fetchColumn()) === 1;
                    if (!$gotLock) {
                        throw new VpUserError('Another registration for this mobile and card type is currently being processed. Please try again.');
                    }

                    $pdo->beginTransaction();

                    $dup = $pdo->prepare(
                        'SELECT 1 FROM members m
                         INNER JOIN member_registrations mr ON mr.member_id = m.id
                         WHERE m.mobile = :mob AND mr.card_type = :ct AND mr.status IN ("pending","successful")
                         LIMIT 1 FOR UPDATE'
                    );
                    $dup->execute([':mob' => $old['mobile'], ':ct' => $chosen['card_type']]);
                    if ($dup->fetchColumn() !== false) {
                        throw new VpUserError('Duplicate pending/active registration for this mobile and card type.');
                    }

                    $isCashMode = ($old['payment_mode'] === 'cash');
                    $memberCode = make_member_code($pdo);
                    $payRef     = make_pay_ref($pdo, $isCashMode ? 'CASH_' : 'PAY_');

                    // Both Razorpay and Cash start pending/unverified until gateway capture or independent Admin cash approval (NEW-SEC-02 Option B).
                    $memberInitStatus = 'pending';
                    $regInitStatus    = 'pending';

                    $pdo->prepare(
                        'INSERT INTO members
                           (member_code, vendor_id, full_name, mobile, email, address, pincode, photograph_path, registration_type, status, terms_accepted, terms_accepted_at, registered_at)
                         VALUES
                           (:code, :vid, :name, :mob, :email, :addr, :pin, :photo, "vendor", :st, 1, NOW(), NOW())'
                    )->execute([
                        ':code'  => $memberCode,
                        ':vid'   => $vendorId,
                        ':name'  => $old['full_name'],
                        ':mob'   => $old['mobile'],
                        ':email' => $old['email'] !== '' ? strtolower($old['email']) : null,
                        ':addr'  => $old['address'],
                        ':pin'   => $old['pincode'],
                        ':photo' => $photoPath,
                        ':st'    => $memberInitStatus,
                    ]);
                    $memberId = (int) $pdo->lastInsertId();

                    $pdo->prepare(
                        'INSERT INTO member_registrations
                           (member_id, vendor_id, registration_type, card_type, status, amount, registration_date, activation_date, expiry_date, terms_accepted)
                         VALUES
                           (:mid, :vid, "vendor", :ct, :st, :amt, NOW(), NULL, NULL, 1)'
                    )->execute([
                        ':mid' => $memberId,
                        ':vid' => $vendorId,
                        ':ct'  => $chosen['card_type'],
                        ':st'  => $regInitStatus,
                        ':amt' => $chosen['amount'],
                    ]);
                    $regId = (int) $pdo->lastInsertId();

                    vp_create_member_card_for_registration(
                        $pdo,
                        $regId,
                        $memberId,
                        (string) $chosen['card_type'],
                        null,
                        'pending',
                        false,
                        (string) $chosen['key']
                    );

                    if ($isCashMode) {
                        if (function_exists('log_system_event')) {
                            log_system_event(
                                $pdo,
                                'vendor_cash_payment_recorded',
                                'vendors',
                                sprintf('Vendor #%d submitted cash payment %s for reg #%d (%s, INR %.2f) — pending Admin verification', $vendorId, $payRef, $regId, $memberCode, (float) $chosen['amount']),
                                $vendorUserId
                            );
                        }
                        $orderId      = 'CASH-' . $regId . '-' . substr($payRef, -6);
                        $gatewayLabel = 'vendor_cash';
                        $pdo->prepare(
                            'INSERT INTO payments
                               (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status)
                             VALUES
                               (:rid, :mid, :gw, :ord, :txid, :amt, "cash", "pending", "unverified")'
                        )->execute([
                            ':rid'  => $regId,
                            ':mid'  => $memberId,
                            ':gw'   => $gatewayLabel,
                            ':ord'  => $orderId,
                            ':txid' => $payRef,
                            ':amt'  => $chosen['amount'],
                        ]);

                        write_single_audit($pdo, $vendorUserId, 'vendor_customer_reg_cash_pending', (string) $regId, 'Submitted pending cash registration ' . $memberCode . ' / ' . $payRef . ' for Admin verification');
                    } else {
                        $orderId      = 'ORD_' . $regId . '_' . substr($payRef, -6);
                        $gatewayLabel = 'razorpay_test';

                        if ($rzpEnabled) {
                            $paise = (int) round(((float) $chosen['amount']) * 100);
                            try {
                                $rzpOrder = cards_api('orders', [
                                    'amount'   => $paise,
                                    'currency' => 'INR',
                                    'receipt'  => 'vreg_' . $regId . '_' . bin2hex(random_bytes(4)),
                                ]);
                            } catch (Throwable $apiErr) {
                                error_log('[register_customer] Razorpay order creation failed: ' . $apiErr->getMessage());
                                throw new VpUserError('Could not create the payment order. Please try again.');
                            }
                            if (!is_array($rzpOrder) || empty($rzpOrder['id']) || !is_string($rzpOrder['id'])
                                || !preg_match('/^order_[a-zA-Z0-9]+$/D', $rzpOrder['id'])) {
                                throw new VpUserError('Payment order creation failed. Please try again or contact support.');
                            }
                            $orderId      = $rzpOrder['id'];
                            $gatewayLabel = 'Razorpay';
                        }

                        $pdo->prepare(
                            'INSERT INTO payments
                               (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status)
                             VALUES
                               (:rid, :mid, :gw, :ord, :txid, :amt, "razorpay", "pending", "unverified")'
                        )->execute([
                            ':rid'  => $regId,
                            ':mid'  => $memberId,
                            ':gw'   => $gatewayLabel,
                            ':ord'  => $orderId,
                            ':txid' => $payRef,
                            ':amt'  => $chosen['amount'],
                        ]);

                        write_single_audit($pdo, $vendorUserId, 'vendor_customer_reg_created', (string) $regId, 'Created ' . $memberCode . ' / ' . $orderId);
                    }

                    // Write the file last, so a failed DB step never leaves an orphaned photo behind.
                    vp_store_photo($photoTmp, $photoMime, $photoAbs);
                    $savedPhotoAbs = $photoAbs;

                    $pdo->commit();
                    if ($gotLock) {
                        $pdo->prepare('SELECT RELEASE_LOCK(:lk)')->execute([':lk' => $lockName]);
                        $gotLock = false;
                    }
                    $_SESSION['vcr_saved'] = $isCashMode
                        ? 'Cash registration submitted (' . $payRef . ') for ' . $memberCode . ' — ' . $old['full_name'] . ' | Amount: ₹' . number_format((float) $chosen['amount'], 2) . '. Pending Admin verification before card activation and vendor commission approval.'
                        : 'Saved ' . $memberCode . ' for ' . $old['full_name'] . ' | Order: ' . $orderId . ' | Payable: ₹' . number_format((float) $chosen['amount'], 2);
                    vp_redirect_self();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($savedPhotoAbs !== null && is_file($savedPhotoAbs)) {
                        @unlink($savedPhotoAbs);
                    }
                    if ($e instanceof PDOException && ((string) $e->getCode() === '40001' || (int) ($e->errorInfo[1] ?? 0) === 1213)) {
                        $errors[] = 'Another registration for this mobile and card type is already being processed. Please try again.';
                    } else {
                        $errors[] = vp_error_message($e, 'Could not save the registration. Please try again.');
                    }
                } finally {
                    if ($gotLock) {
                        try {
                            $relStmt = $pdo->prepare('SELECT RELEASE_LOCK(:lk)');
                            $relStmt->execute([':lk' => $lockName]);
                        } catch (Throwable $relErr) {
                            error_log('[register_customer] RELEASE_LOCK failed: ' . $relErr->getMessage());
                        }
                    }
                }
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Page data
// ---------------------------------------------------------------------------
$partnerCounts = [];
if (preg_match('/^[0-9]{6}$/D', $old['pincode']) === 1) {
    $pcStmt = $pdo->prepare(
        'SELECT COALESCE(bc.name, "Other Partner") AS cat_name, COUNT(*) AS cnt
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         WHERE sp.pincode = :pin
           AND sp.approval_status = "approved"
           AND sp.activation_status = "active"
           AND sp.is_published = 1
         GROUP BY cat_name
         ORDER BY cnt DESC, cat_name ASC
         LIMIT 50'
    );
    $pcStmt->execute([':pin' => $old['pincode']]);
    $partnerCounts = $pcStmt->fetchAll();
}

$recentRegsStmt = $pdo->prepare(
    'SELECT mr.id AS reg_id, mr.card_type, mr.amount, mr.status AS reg_status, mr.registration_date,
            m.member_code, m.full_name, m.mobile, m.email, m.pincode,
            p.gateway, p.payment_method, p.gateway_order_id, p.gateway_transaction_id, p.status AS pay_status, p.verification_status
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
  .vcr-top { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 16px; }
  .vcr-back-link { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #f8fafc; color: #173a8a; text-decoration: none; font-size: 13px; font-weight: 700; }
  .vcr-back-link:hover { background: #eef4ff; border-color: #173a8a; }
  .vcr-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 14px; }
  .vcr-full { grid-column: 1 / -1; }
  .vcr-box label { display: block; font-weight: 700; margin-bottom: 5px; font-size: 14px; }
  .vcr-box input[type="text"], .vcr-box input[type="tel"], .vcr-box input[type="email"], .vcr-box input[type="file"], .vcr-box select, .vcr-box textarea {
    width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box;
  }
  .vcr-pay { background: #f4f7fc; padding: 14px; border-radius: 8px; margin: 16px 0; font-weight: 700; }
  .vcr-btn { background: #173a8a; color: #fff; border: 0; padding: 11px 22px; border-radius: 8px; font-weight: 700; cursor: pointer; }
  .vcr-btn-pay { background: #0a9b4a; color: #fff; border: 0; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
  .vcr-btn-ok { background: #15803d; color: #fff; border: 0; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
  .vcr-btn-fail { background: #b91c1c; color: #fff; border: 0; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
  .vcr-ok { background: #dcfce7; color: #14532d; padding: 12px; border-radius: 8px; margin-bottom: 14px; }
  .vcr-err { background: #fee2e2; color: #7f1d1d; padding: 12px; border-radius: 8px; margin-bottom: 14px; }
  .vcr-note { background: #fef9c3; color: #713f12; padding: 10px 12px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; }
  .vcr-pin-box { background: #f8fafc; border: 1px solid #dce3f0; border-radius: 8px; padding: 12px; margin-bottom: 14px; font-size: 13.5px; }
  .vcr-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 12px; }
  .vcr-table th, .vcr-table td { border-bottom: 1px solid #e2e8f0; padding: 9px 8px; text-align: left; vertical-align: top; }
  .vcr-table th { background: #f8fafc; font-size: 11.5px; text-transform: uppercase; color: #475569; }
  @media (max-width: 700px) { .vcr-row { grid-template-columns: 1fr; } }
</style>

<div class="vcr-box">
  <div class="vcr-top">
    <h2 style="margin:0;">Register New Customer (Vendor: <?= h((string) $vendor['business_name']) ?>)</h2>
    <a href="members.php" class="vcr-back-link">&larr; Back to Members</a>
  </div>

  <?php if ($savedMsg !== ''): ?>
    <div class="vcr-ok"><?= h($savedMsg) ?></div>
  <?php endif; ?>

  <?php if ($errors !== []): ?>
    <div class="vcr-err">
      <?php foreach ($errors as $err): ?><div><?= h($err) ?></div><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($rzpEnvMismatch): ?>
    <div class="vcr-err">Payment gateway configuration mismatch (key mode does not match APP_ENV). Online payments are paused until corrected.</div>
  <?php elseif ($rzpIsTest): ?>
    <div class="vcr-note">
      <strong>Razorpay TEST mode.</strong> In the UPI section enter <code>success@razorpay</code> to simulate a successful payment or <code>failure@razorpay</code> to simulate a failure.
    </div>
  <?php elseif (!$rzpEnabled): ?>
    <div class="vcr-note">Razorpay keys are not configured, so online payment is unavailable.</div>
  <?php endif; ?>

  <form method="get" action="register_customer.php" style="display:flex; gap:10px; align-items:end; margin-bottom:16px; flex-wrap:wrap;">
    <div>
      <label for="check_pin">Check Area Partners by PIN Code</label>
      <input type="text" id="check_pin" name="pin" maxlength="6" inputmode="numeric" pattern="[0-9]{6}" value="<?= h($old['pincode']) ?>" placeholder="e.g. 400706" style="width:180px;">
    </div>
    <button type="submit" class="vcr-btn" style="padding:9px 16px;">Check PIN</button>
  </form>

  <?php if (preg_match('/^[0-9]{6}$/D', $old['pincode']) === 1): ?>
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

  <form method="post" enctype="multipart/form-data" autocomplete="off">
    <?= csrf_input() ?>
    <input type="hidden" name="submit_customer_reg" value="1">

    <div class="vcr-row">
      <div>
        <label for="pincode">Customer PIN Code *</label>
        <input type="text" id="pincode" name="pincode" maxlength="6" inputmode="numeric" pattern="[1-9][0-9]{5}" value="<?= h($old['pincode']) ?>" required>
      </div>
      <div>
        <label for="mobile">Customer Mobile *</label>
        <input type="tel" id="mobile" name="mobile" maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" value="<?= h($old['mobile']) ?>" required>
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
        <input type="text" id="full_name" name="full_name" maxlength="100" value="<?= h($old['full_name']) ?>" required>
      </div>
      <div>
        <label for="email">Email (Optional)</label>
        <input type="email" id="email" name="email" maxlength="254" value="<?= h($old['email']) ?>">
      </div>
      <div class="vcr-full">
        <label for="photo">Customer Photograph (JPG/PNG/WEBP, max 2 MB) *</label>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" required>
      </div>
      <div class="vcr-full">
        <label for="address">Address *</label>
        <textarea id="address" name="address" rows="2" maxlength="500" required><?= h($old['address']) ?></textarea>
      </div>
      <div class="vcr-full">
        <label>Payment Option *</label>
        <div style="display:flex; gap:16px; flex-wrap:wrap; padding:8px 0;">
          <label style="font-weight:600; display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer;">
            <input type="radio" name="payment_mode" value="razorpay" <?= $old['payment_mode'] !== 'cash' ? 'checked' : '' ?>>
            Online Payment (Razorpay)
          </label>
          <label style="font-weight:600; display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer;">
            <input type="radio" name="payment_mode" value="cash" <?= $old['payment_mode'] === 'cash' ? 'checked' : '' ?>>
            Cash Collected in Person (Vendor)
          </label>
        </div>
        <div id="cashNoteBox" style="display:none; background:#fffbeb; border:1px solid #fcd34d; color:#92400e; padding:8px 12px; border-radius:8px; font-size:13px; margin-top:6px;">
          Collect ₹<span id="cashAmtView">0.00</span> cash in person from the customer. The payment, card activation, and 20% vendor commission remain <strong>Pending</strong> until independently verified and approved by an Admin.
        </div>
      </div>
      <div class="vcr-full">
        <label style="font-weight:400;">
          <input type="checkbox" name="terms_accepted" value="1" required>
          Customer accepts terms &amp; conditions (discounts are not insurance or guaranteed free treatment).
        </label>
      </div>
    </div>

    <div class="vcr-pay">Payable Amount: ₹<span id="amtView">0.00</span></div>
    <button type="submit" class="vcr-btn" id="vcrSubmitBtn">Create Registration &amp; Payment Request</button>
  </form>

  <form method="post" id="rzpVerifyForm" style="display:none;">
    <?= csrf_input() ?>
    <input type="hidden" name="verify_razorpay_payment" value="1">
    <input type="hidden" name="reg_id" id="rzp_reg_id" value="">
    <input type="hidden" name="razorpay_order_id" id="rzp_order_id" value="">
    <input type="hidden" name="razorpay_payment_id" id="rzp_payment_id" value="">
    <input type="hidden" name="razorpay_signature" id="rzp_signature" value="">
  </form>

  <hr style="margin:28px 0; border:0; border-top:1px solid #e2e8f0;">

  <h3>Registration &amp; Payment Status Tracker</h3>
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
              $ordId = (string) ($r['gateway_order_id'] ?? '');
              $isCashRow = vp_is_cash_payment_row($r);
              $methodText = $isCashRow
                  ? 'Cash'
                  : (!empty($r['payment_method']) ? ucfirst((string) $r['payment_method']) : 'Razorpay');
              $hasRealOrder = !$isCashRow && $rzpEnabled && preg_match('/^order_[a-zA-Z0-9]+$/D', $ordId) === 1;
              $paiseAmt = (int) round(((float) $r['amount']) * 100);
              // The auto status (Active / Expired ...) only applies once payment succeeded.
              $schedStatus = '';
              if ($sched !== null) {
                  $schedStatus = ((string) $r['reg_status'] === 'successful')
                      ? $sched['auto_status']
                      : (((string) $r['reg_status'] === 'pending')
                          ? 'Awaiting Payment'
                          : 'Not Active (' . ucfirst((string) $r['reg_status']) . ')');
              }
          ?>
            <tr>
              <td><strong><?= h((string) $r['member_code']) ?></strong></td>
              <td><?= h((string) $r['full_name']) ?><br><span style="color:#64748b;"><?= h((string) $r['mobile']) ?></span></td>
              <td><?= h(strtoupper((string) $r['card_type'])) ?> &mdash; ₹<?= h(number_format((float) $r['amount'], 2)) ?></td>
              <td>
                <?php if ($ordId !== ''): ?>
                  <code><?= h($ordId) ?></code><br>
                <?php endif; ?>
                <?php if (!empty($r['gateway_transaction_id'])): ?>
                  <code><?= h((string) $r['gateway_transaction_id']) ?></code><br>
                <?php endif; ?>
                Method: <strong><?= h($methodText) ?></strong><br>
                Pay: <strong><?= h((string) ($r['pay_status'] ?: 'pending')) ?></strong>
                (<?= h((string) ($r['verification_status'] ?: 'unverified')) ?>)<br>
                Reg: <strong><?= h((string) $r['reg_status']) ?></strong>
              </td>
              <td>
                <?php if ($sched !== null): ?>
                  Reg: <?= h($sched['reg_dmy']) ?><br>
                  Act: <?= h($sched['act_dmy']) ?> &rarr; Exp: <?= h($sched['exp_dmy']) ?><br>
                  <strong><?= h($schedStatus) ?></strong>
                <?php else: ?>
                  <span style="color:#64748b;">N/A (Free/Non-paid)</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($r['reg_status'] === 'pending' && ($r['pay_status'] ?? 'pending') !== 'successful'): ?>
                  <div style="display:flex; gap:6px; flex-wrap:wrap;">
                    <?php if ($hasRealOrder): ?>
                      <button
                        type="button"
                        class="vcr-btn-pay"
                        data-rzp-pay
                        data-reg-id="<?= (int) $r['reg_id'] ?>"
                        data-order-id="<?= h($ordId) ?>"
                        data-amount="<?= $paiseAmt ?>"
                        data-name="<?= h((string) $r['full_name']) ?>"
                        data-mobile="<?= h((string) $r['mobile']) ?>"
                        data-email="<?= h((string) ($r['email'] ?? '')) ?>"
                      >Pay Now</button>
                    <?php endif; ?>
                    <form method="post" style="display:inline-flex; gap:6px; flex-wrap:wrap;">
                      <?= csrf_input() ?>
                      <input type="hidden" name="update_payment_status" value="1">
                      <input type="hidden" name="reg_id" value="<?= (int) $r['reg_id'] ?>">
                      <?php if ($isCashRow): ?>
                        <span style="display:inline-flex;align-items:center;padding:5px 9px;border-radius:6px;background:#fef3c7;color:#92400e;font-size:12px;font-weight:700;">Awaiting Admin Verification</span>
                      <?php elseif ($canCheckPay): ?>
                        <button type="submit" name="next_status" value="successful" class="vcr-btn-ok">
                          <?= $rzpEnabled ? 'Check Payment Status' : 'Verify Paid (DEV)' ?>
                        </button>
                      <?php endif; ?>
                      <button type="submit" name="next_status" value="failed" class="vcr-btn-fail"
                              onclick="return confirm('Mark this registration as failed? This cannot be undone.');">Mark Failed</button>
                    </form>
                  </div>
                <?php elseif (!$isCashRow && $r['reg_status'] === 'failed' && $rzpEnabled && $hasRealOrder && ($r['pay_status'] ?? '') !== 'successful'): ?>
                  <form method="post" style="display:inline-flex; gap:6px; flex-wrap:wrap;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="update_payment_status" value="1">
                    <input type="hidden" name="reg_id" value="<?= (int) $r['reg_id'] ?>">
                    <button type="submit" name="next_status" value="successful" class="vcr-btn-ok">Check Payment Status</button>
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

<?php if ($rzpEnabled): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
(function () {
  var keyId = <?= json_encode($rzpKeyId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  var isTestMode = <?= $rzpIsTest ? 'true' : 'false' ?>;
  var verifyForm = document.getElementById('rzpVerifyForm');
  document.querySelectorAll('[data-rzp-pay]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!window.Razorpay || !verifyForm) {
        alert('Razorpay checkout script could not load.');
        return;
      }
      var regId = btn.getAttribute('data-reg-id');
      var orderId = btn.getAttribute('data-order-id');
      var amount = parseInt(btn.getAttribute('data-amount') || '0', 10);

      var options = {
        key: keyId,
        amount: amount,
        currency: 'INR',
        name: 'Aapla Sarthi',
        description: 'Vendor-Assisted Member Registration',
        order_id: orderId,
        prefill: {
          name: btn.getAttribute('data-name') || '',
          contact: btn.getAttribute('data-mobile') || '',
          email: btn.getAttribute('data-email') || ''
        },
        modal: { confirm_close: true },
        handler: function (res) {
          document.getElementById('rzp_reg_id').value = regId;
          document.getElementById('rzp_order_id').value = res.razorpay_order_id || orderId;
          document.getElementById('rzp_payment_id').value = res.razorpay_payment_id || '';
          document.getElementById('rzp_signature').value = res.razorpay_signature || '';
          verifyForm.submit();
        }
      };

      // TEST MODE ONLY: show a UPI block first so success@razorpay / failure@razorpay can be typed in.
      // NOTE: no `flows` restriction here. Restricting to ['collect'] makes Razorpay drop the whole
      // UPI block on accounts where the collect flow is disabled. Default blocks stay enabled as a
      // fallback, so UPI (and every other method) still shows even if this custom block is ignored.
      if (isTestMode) {
        options.config = {
          display: {
            blocks: {
              upi_id: {
                name: 'Pay using UPI',
                instruments: [{ method: 'upi' }]
              },
              other: {
                name: 'Other payment methods',
                instruments: [{ method: 'card' }, { method: 'netbanking' }, { method: 'wallet' }]
              }
            },
            sequence: ['block.upi_id', 'block.other'],
            preferences: { show_default_blocks: true }
          }
        };
      }

      new window.Razorpay(options).open();
    });
  });
})();
</script>
<?php endif; ?>

<script>
(function () {
  var sel = document.getElementById('plan_key');
  var view = document.getElementById('amtView');
  var cashAmtView = document.getElementById('cashAmtView');
  var cashNoteBox = document.getElementById('cashNoteBox');
  var submitBtn = document.getElementById('vcrSubmitBtn');
  var modeRadios = document.querySelectorAll('input[name="payment_mode"]');

  function syncPaymentModeUi() {
    var opt = sel.options[sel.selectedIndex];
    var v = opt ? parseFloat(opt.getAttribute('data-amt') || '0') : 0;
    var formatted = (isNaN(v) ? 0 : v).toFixed(2);
    view.textContent = formatted;
    if (cashAmtView) {
      cashAmtView.textContent = formatted;
    }
    var selectedMode = document.querySelector('input[name="payment_mode"]:checked');
    var isCash = selectedMode && selectedMode.value === 'cash';
    if (cashNoteBox) {
      cashNoteBox.style.display = isCash ? 'block' : 'none';
    }
    if (submitBtn) {
      submitBtn.textContent = isCash
        ? 'Submit Cash Registration (Pending Admin Approval · ₹' + formatted + ')'
        : 'Create Registration & Payment Request';
    }
  }
  sel.addEventListener('change', syncPaymentModeUi);
  modeRadios.forEach(function (r) { r.addEventListener('change', syncPaymentModeUi); });
  syncPaymentModeUi();

  // Prevent double-submits (double payments / duplicate registrations).
  document.querySelectorAll('form[method="post"]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (f.getAttribute('data-busy') === '1') { e.preventDefault(); return; }
      f.setAttribute('data-busy', '1');
    });
  });
  window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-busy]').forEach(function (f) { f.removeAttribute('data-busy'); });
  });
})();
</script>

<?php if (is_file($footer)) require_once $footer; ?>