<?php
/**
 * Aapla Sarthi — Live MariaDB + HTTP End-to-End Security & Functional Verification Suite (CLI Only).
 *
 * Tests NEW-SEC-01, NEW-SEC-02, FUNC-01..04, VULN-01..15, POT-01, MON-01..05 against
 * an isolated *_test database using synthetic test accounts over real HTTP (php -S).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('CLI execution only.');
}

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'CLI';
putenv('AAPLA_MAIL_TRANSPORT=log');
putenv('MAIL_MAILER=log');
putenv('SMTP_HOST=127.0.0.1');
putenv('SMTP_PORT=1');
putenv('SUPPORT_SMTP_HOST=127.0.0.1');
putenv('SUPPORT_SMTP_PORT=1');
putenv('MAIL_HOST=127.0.0.1');
putenv('MAIL_PORT=1');
$_SERVER['AAPLA_MAIL_TRANSPORT'] = 'log';
$_SERVER['MAIL_MAILER'] = 'log';
$_SERVER['SMTP_HOST'] = '127.0.0.1';
$_SERVER['SMTP_PORT'] = '1';
$_SERVER['SUPPORT_SMTP_HOST'] = '127.0.0.1';
$_SERVER['SUPPORT_SMTP_PORT'] = '1';
$_SERVER['MAIL_HOST'] = '127.0.0.1';
$_SERVER['MAIL_PORT'] = '1';

$root = dirname(__DIR__);
require_once $root . '/config/auth.php';
require_once $root . '/config/db.php';
require_once $root . '/config/security.php';
require_once $root . '/modules/cards/includes/card_payments.php';
require_once $root . '/modules/distributors/includes/SchemaAdapter.php';
require_once $root . '/modules/distributors/includes/distributor_lib.php';

$pdo = get_db_connection();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($dbName, '_test')) {
    fwrite(STDERR, "SAFETY ABORT: Database must end with '_test'. Got: {$dbName}\n");
    exit(2);
}

$passed = 0;
$failed = 0;
$createdFiles = [];

function ls_assert(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
    if (function_exists('fflush')) {
        @fflush(STDOUT);
    }
}

function ls_http(
    int $port,
    string $method,
    string $path,
    array &$cookies = [],
    array $post = [],
    array $headers = [],
    ?string $rawBody = null
): array {
    $cookiePairs = [];
    foreach ($cookies as $k => $v) {
        $cookiePairs[] = $k . '=' . $v;
    }
    if ($cookiePairs !== []) {
        $headers[] = 'Cookie: ' . implode('; ', $cookiePairs);
    }

    $content = '';
    if ($rawBody !== null) {
        $content = $rawBody;
    } elseif ($method === 'POST') {
        $content = http_build_query($post);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $headers[] = 'Connection: close';

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ]);

    $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $respHdrs = $http_response_header ?? [];
    $status = 0;
    $location = '';
    foreach ($respHdrs as $h) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $h, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($h, 'Location:') === 0) {
            $location = trim(substr($h, 9));
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $sc = trim(substr($h, 11));
            $first = explode(';', $sc, 2)[0];
            if (str_contains($first, '=')) {
                [$ck, $cv] = explode('=', $first, 2);
                $cookies[trim($ck)] = trim($cv);
            }
        }
    }

    return ['status' => $status, 'location' => $location, 'headers' => $respHdrs, 'body' => $body];
}

function ls_csrf(string $html): string
{
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([a-f0-9]+)["\']/i', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/value=["\']([a-f0-9]+)["\']\s+name=["\']csrf_token["\']/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

function ls_create_user(PDO $pdo, string $email, string $mobile, string $password, string $roleName, string $status = 'active'): int
{
    $pdo->prepare('INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, ?)')
        ->execute([$email, $mobile, password_hash($password, PASSWORD_DEFAULT), $status]);
    $uid = (int) $pdo->lastInsertId();
    $rid = (int) $pdo->query("SELECT id FROM roles WHERE name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
    $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]);
    return $uid;
}

// Create synthetic 1x1 valid PNG images for private photo tests (removed on exit)
$makeSamplePng = static function (string $relPath) use ($root, &$createdFiles): string {
    $abs = $root . '/' . $relPath;
    if (!is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0755, true);
    }
    $im = imagecreatetruecolor(16, 16);
    imagepng($im, $abs);
    imagedestroy($im);
    $createdFiles[] = $abs;
    return $relPath;
};

// Seed synthetic test accounts across all 5 roles
$sfx = bin2hex(random_bytes(3));
$adminPass = 'AdminPass!2026';
$memberAPass = 'MemberAPass!2026';
$memberBPass = 'MemberBPass!2026';
$vendorAPass = 'VendorAPass!2026';
$vendorBPass = 'VendorBPass!2026';
$distPass = 'DistAPass!2026';
$aspPass = 'AspAPass!2026';

$adminUid = ls_create_user($pdo, "secadmin_{$sfx}@test.local", '9900110001', $adminPass, 'admin');
$distUid = ls_create_user($pdo, "secdist_{$sfx}@test.local", '9900110002', $distPass, 'distributor');
$pdo->prepare("INSERT INTO distributors (user_id, distributor_code, name, mobile, email, address, pincode, approval_status, activation_status) VALUES (?, ?, 'Sec Test Dist', '9900110002', ?, 'Test Address Pune', '411001', 'approved', 'active')")
    ->execute([$distUid, 'DIST' . $sfx, "secdist_{$sfx}@test.local"]);
$distId = (int) $pdo->lastInsertId();

$vendorAUid = ls_create_user($pdo, "secvend_a_{$sfx}@test.local", '9900110003', $vendorAPass, 'vendor');
$pdo->prepare("INSERT INTO vendors (user_id, distributor_id, vendor_code, business_name, contact_person, contact_number, address, pincode, email, approval_status, activation_status) VALUES (?, ?, ?, 'Sec Vendor A', 'Owner A', '9900110003', 'Addr A', '411001', ?, 'approved', 'active')")
    ->execute([$vendorAUid, $distId, 'ASV-' . strtoupper($sfx) . 'A1', "secvend_a_{$sfx}@test.local"]);
$vendorAId = (int) $pdo->lastInsertId();

$vendorBUid = ls_create_user($pdo, "secvend_b_{$sfx}@test.local", '9900110004', $vendorBPass, 'vendor');
$pdo->prepare("INSERT INTO vendors (user_id, distributor_id, vendor_code, business_name, contact_person, contact_number, address, pincode, email, approval_status, activation_status) VALUES (?, ?, ?, 'Sec Vendor B', 'Owner B', '9900110004', 'Addr B', '411001', ?, 'approved', 'active')")
    ->execute([$vendorBUid, $distId, 'ASV-' . strtoupper($sfx) . 'B2', "secvend_b_{$sfx}@test.local"]);
$vendorBId = (int) $pdo->lastInsertId();

// Pending vendor (unprovisioned, user_id NULL) for VULN-01
$pendingVendorCode = 'PEND-' . strtoupper($sfx) . '99';
$pdo->prepare("INSERT INTO vendors (user_id, vendor_code, business_name, contact_person, contact_number, address, pincode, email, approval_status, activation_status) VALUES (NULL, ?, 'Pending Vendor Co', 'Pending Owner', '9900110005', 'Pending Addr', '411001', ?, 'pending', 'inactive')")
    ->execute([$pendingVendorCode, "pendingvend_{$sfx}@test.local"]);

$aspUid = ls_create_user($pdo, "secasp_{$sfx}@test.local", '9900110006', $aspPass, 'asp');
$pdo->prepare("INSERT INTO service_providers (user_id, asp_code, business_name, contact_person, contact_number, address, pincode, email, approval_status, activation_status, is_published) VALUES (?, ?, 'Sec ASP Clinic', 'Dr Sec', '9900110006', 'Clinic Addr', '411001', ?, 'approved', 'active', 1)")
    ->execute([$aspUid, 'ASP' . strtoupper($sfx), "secasp_{$sfx}@test.local"]);
$aspId = (int) $pdo->lastInsertId();

$photoRelA = $makeSamplePng('storage/private_docs/members/test_mem_a_' . $sfx . '.png');
$photoRelVendCust = $makeSamplePng('storage/vendor_member_photos/cust_' . $vendorAId . '_test_' . $sfx . '.png');

$memberAUid = ls_create_user($pdo, "secmem_a_{$sfx}@test.local", '9900110007', $memberAPass, 'member');
$memberACode = 'AS-PUN-2026-' . strtoupper($sfx) . '1';
$pdo->prepare("INSERT INTO members (user_id, member_code, vendor_id, full_name, mobile, email, address, pincode, photograph_path, registration_type, status, terms_accepted, registered_at) VALUES (?, ?, ?, 'Member Alpha', '9900110007', ?, 'Member Addr A', '411001', ?, 'vendor', 'active', 1, NOW())")
    ->execute([$memberAUid, $memberACode, $vendorAId, "secmem_a_{$sfx}@test.local", $photoRelA]);
$memberAId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, registration_type, card_type, status, amount, registration_date, activation_date, expiry_date, terms_accepted) VALUES (?, ?, 'vendor', 'health', 'successful', 100.00, NOW(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 364 DAY), 1)")
    ->execute([$memberAId, $vendorAId]);
$regAId = (int) $pdo->lastInsertId();

$cardAToken = bin2hex(random_bytes(32));
$cardANum = 'H-2026-' . strtoupper($sfx) . 'A1';
$pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date, payment_date, activation_date, expiry_date) VALUES (?, ?, 'health', ?, ?, 'active', NOW(), NOW(), NOW(), DATE_ADD(CURDATE(), INTERVAL 364 DAY))")
    ->execute([$regAId, $memberAId, $cardANum, $cardAToken]);
$cardAId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status, payment_date, verification_date) VALUES (?, ?, 'Razorpay', ?, ?, 100.00, 'upi', 'successful', 'verified', NOW(), NOW())")
    ->execute([$regAId, $memberAId, 'order_sec_' . $sfx, 'pay_sec_' . $sfx]);
$payAId = (int) $pdo->lastInsertId();

$memberBUid = ls_create_user($pdo, "secmem_b_{$sfx}@test.local", '9900110008', $memberBPass, 'member');
$memberBCode = 'AS-PUN-2026-' . strtoupper($sfx) . '2';
$pdo->prepare("INSERT INTO members (user_id, member_code, vendor_id, full_name, mobile, email, address, pincode, photograph_path, registration_type, status, terms_accepted, registered_at) VALUES (?, ?, ?, 'Member Beta', '9900110008', ?, 'Member Addr B', '411001', ?, 'vendor', 'active', 1, NOW())")
    ->execute([$memberBUid, $memberBCode, $vendorAId, "secmem_b_{$sfx}@test.local", $photoRelVendCust]);
$memberBId = (int) $pdo->lastInsertId();

// Start isolated HTTP server with DB_NAME=aapla_sarthi_sec_test
$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$addr = stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) substr((string) $addr, (int) strrpos((string) $addr, ':') + 1);

$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['DB_NAME'] = $dbName;
$env['AAPLA_MAIL_TRANSPORT'] = 'log';
$env['MAIL_MAILER'] = 'log';
$env['SMTP_HOST'] = '127.0.0.1';
$env['SMTP_PORT'] = '1';
$env['SUPPORT_SMTP_HOST'] = '127.0.0.1';
$env['SUPPORT_SMTP_PORT'] = '1';
$env['MAIL_HOST'] = '127.0.0.1';
$env['MAIL_PORT'] = '1';
$env['APP_ENV'] = 'development';
$env['APP_URL'] = "http://127.0.0.1:{$port}";

$srvLogFile = tempnam(sys_get_temp_dir(), 'ls_srv_');
$cmd = sprintf('C:\\php82\\php.exe -S 127.0.0.1:%d -t %s', $port, escapeshellarg($root));
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $srvLogFile, 'a'], 2 => ['file', $srvLogFile, 'a']], $pipes, $root, $env, ['bypass_shell' => true]);
fclose($pipes[0]);
$pipes = [];
for ($w = 0; $w < 30; $w++) {
    $c = @fsockopen('127.0.0.1', $port, $pe, $ps, 0.2);
    if ($c) {
        fclose($c);
        break;
    }
    usleep(100000);
}

try {
    // ------------------------------------------------------------------
    // A. Multi-session login for all 5 roles
    // ------------------------------------------------------------------
    $mSess1 = [];
    $gM1 = ls_http($port, 'GET', '/modules/cards/login.php', $mSess1);
    $pM1 = ls_http($port, 'POST', '/modules/cards/login.php', $mSess1, [
        'csrf_token' => ls_csrf($gM1['body']),
        'identifier' => "secmem_a_{$sfx}@test.local",
        'password'   => $memberAPass,
    ]);
    ls_assert(in_array($pM1['status'], [302, 303], true) && str_contains($pM1['location'], 'dashboard.php'), 'NEW-SEC-01: Member A Session 1 logs in', 'status=' . $pM1['status'] . ' loc=' . $pM1['location']);

    $mSess2 = [];
    $gM2 = ls_http($port, 'GET', '/modules/cards/login.php', $mSess2);
    $pM2 = ls_http($port, 'POST', '/modules/cards/login.php', $mSess2, [
        'csrf_token' => ls_csrf($gM2['body']),
        'identifier' => '9900110007',
        'password'   => $memberAPass,
    ]);
    ls_assert(in_array($pM2['status'], [302, 303], true) && str_contains($pM2['location'], 'dashboard.php'), 'NEW-SEC-01: Member A Session 2 logs in', 'status=' . $pM2['status'] . ' loc=' . $pM2['location']);

    $mBSess = [];
    $gMB = ls_http($port, 'GET', '/modules/cards/login.php', $mBSess);
    ls_http($port, 'POST', '/modules/cards/login.php', $mBSess, [
        'csrf_token' => ls_csrf($gMB['body']),
        'identifier' => "secmem_b_{$sfx}@test.local",
        'password'   => $memberBPass,
    ]);

    $vBSess = [];
    $gVB = ls_http($port, 'GET', '/modules/vendors/login.php', $vBSess);
    $pVB = ls_http($port, 'POST', '/modules/vendors/login.php', $vBSess, [
        'csrf_token' => ls_csrf($gVB['body']),
        'identifier' => "secvend_b_{$sfx}@test.local",
        'password'   => $vendorBPass,
    ]);
    ls_assert($pVB['status'] === 303 && str_contains($pVB['location'], 'dashboard.php'), 'Role baseline: Vendor B logs in cleanly');

    $dSess = [];
    $gD = ls_http($port, 'GET', '/modules/distributors/login.php', $dSess);
    $pD = ls_http($port, 'POST', '/modules/distributors/login.php', $dSess, [
        'csrf_token' => ls_csrf($gD['body']),
        'identifier' => "secdist_{$sfx}@test.local",
        'password'   => $distPass,
    ]);
    ls_assert($pD['status'] === 302 || $pD['status'] === 303, 'Role baseline: Distributor logs in cleanly');

    $aspSess = [];
    $gA = ls_http($port, 'GET', '/modules/asp/login.php', $aspSess);
    $pA = ls_http($port, 'POST', '/modules/asp/login.php', $aspSess, [
        'csrf_token' => ls_csrf($gA['body']),
        'identifier' => "secasp_{$sfx}@test.local",
        'password'   => $aspPass,
    ]);
    ls_assert($pA['status'] === 302 || $pA['status'] === 303, 'Role baseline: ASP logs in cleanly');

    $admSess = [];
    $gAdm = ls_http($port, 'GET', '/modules/admin/login.php', $admSess);
    $pAdm = ls_http($port, 'POST', '/modules/admin/login.php', $admSess, [
        'csrf_token' => ls_csrf($gAdm['body']),
        'identifier' => "secadmin_{$sfx}@test.local",
        'password'   => $adminPass,
    ]);
    ls_assert($pAdm['status'] === 302, 'Role baseline: Admin logs in cleanly');

    // Verify Member A protected routes work before suspension
    ls_assert(ls_http($port, 'GET', '/modules/cards/dashboard.php', $mSess1)['status'] === 200, 'NEW-SEC-01: Member A S1 dashboard 200 before suspend');
    ls_assert(ls_http($port, 'GET', "/modules/cards/receipt.php?payment_id={$payAId}", $mSess2)['status'] === 200, 'NEW-SEC-01: Member A S2 receipt 200 before suspend');
    ls_assert(ls_http($port, 'GET', '/modules/notifications/index.php', $mSess2)['status'] === 200, 'NEW-SEC-01: Member A S2 notifications 200 before suspend');
    $pPhotoA = ls_http($port, 'GET', "/modules/cards/photo.php?member_id={$memberAId}", $mSess1);
    ls_assert($pPhotoA['status'] === 200 && str_starts_with($pPhotoA['body'], "\x89PNG"), 'VULN-08: Owner Member A retrieves own photo via photo.php (200 PNG)');

    // VULN-08 / VULN-09 IDOR photo checks
    $pPhotoCross = ls_http($port, 'GET', "/modules/cards/photo.php?member_id={$memberAId}", $mBSess);
    ls_assert($pPhotoCross['status'] === 403, 'VULN-08: Member B blocked (403) from reading Member A photo');
    $vPhotoCross = ls_http($port, 'GET', "/modules/vendors/customer_photo.php?member_id={$memberBId}", $vBSess);
    ls_assert($vPhotoCross['status'] === 403, 'VULN-09: Vendor B blocked (403) from reading Vendor A customer photo');
    $admCustPhoto = ls_http($port, 'GET', "/modules/vendors/customer_photo.php?member_id={$memberBId}", $admSess);
    ls_assert($admCustPhoto['status'] === 200 && str_starts_with($admCustPhoto['body'], "\x89PNG"), 'VULN-09: Admin allowed to view customer photo (200 PNG)', 'status=' . $admCustPhoto['status'] . ' loc=' . $admCustPhoto['location'] . ' body=' . substr($admCustPhoto['body'], 0, 120));

    // ------------------------------------------------------------------
    // B. Admin suspends Member A -> Immediate session revocation across S1 & S2
    // ------------------------------------------------------------------
    $regPage = ls_http($port, 'GET', '/modules/admin/registrations.php?type=members', $admSess);
    $suspPost = ls_http($port, 'POST', '/modules/admin/registrations.php?type=members', $admSess, [
        'csrf_token' => ls_csrf($regPage['body']),
        'type'   => 'members',
        'id'     => (string) $memberAId,
        'action' => 'suspend',
        'note'   => 'Automated security audit test',
    ]);
    ls_assert(in_array($suspPost['status'], [302, 303], true), 'NEW-SEC-01: Admin member suspension request completes', 'regStatus=' . $regPage['status'] . ' suspStatus=' . $suspPost['status'] . ' loc=' . $suspPost['location'] . ' body=' . substr($suspPost['body'], 0, 120));

    $mRow = $pdo->query("SELECT m.status AS m_st, u.status AS u_st FROM members m JOIN users u ON u.id = m.user_id WHERE m.id = {$memberAId}")->fetch(PDO::FETCH_ASSOC);
    $activeInstCount = (int) $pdo->query("SELECT COUNT(*) FROM login_instances WHERE user_id = {$memberAUid} AND revoked_at IS NULL")->fetchColumn();
    ls_assert($mRow['m_st'] === 'blocked' && $mRow['u_st'] === 'blocked' && $activeInstCount === 0, 'NEW-SEC-01: Both members.status and users.status=blocked & all login_instances revoked');

    // Existing Session 1 & Session 2 MUST be denied immediately!
    $s1DashAfter = ls_http($port, 'GET', '/modules/cards/dashboard.php', $mSess1);
    ls_assert($s1DashAfter['status'] === 302 && str_contains($s1DashAfter['location'], 'login.php'), 'NEW-SEC-01: S1 dashboard refresh immediately denied after suspend');
    $s1LoginNotice = ls_http($port, 'GET', '/modules/cards/' . $s1DashAfter['location'], $mSess1);
    ls_assert(str_contains($s1LoginNotice['body'], 'suspended'), 'NEW-SEC-01: Login page surfaces safe suspension message');

    $s2DashAjax = ls_http($port, 'GET', '/modules/cards/dashboard.php', $mSess2, [], ['Accept: application/json']);
    ls_assert($s2DashAjax['status'] === 401, 'NEW-SEC-01: S2 AJAX dashboard call immediately denied (401 JSON)');
    ls_assert(ls_http($port, 'GET', "/modules/cards/receipt.php?payment_id={$payAId}", $mSess2)['status'] === 302, 'NEW-SEC-01: S2 receipt request immediately denied after suspend');
    ls_assert(ls_http($port, 'GET', '/modules/notifications/index.php', $mSess2)['status'] === 302, 'NEW-SEC-01: S2 notifications endpoint immediately denied');
    $discEntryDeny = ls_http($port, 'GET', '/modules/discounts/entry.php', $mSess2);
    ls_assert(in_array($discEntryDeny['status'], [302, 401, 403], true), 'NEW-SEC-01: S2 discount entry immediately denied', 'status=' . $discEntryDeny['status']);
    ls_assert(ls_http($port, 'GET', "/modules/cards/photo.php?member_id={$memberAId}", $mSess2)['status'] === 302, 'NEW-SEC-01: S2 photo endpoint immediately denied');

    // Re-login blocked
    $reLoginGet = ls_http($port, 'GET', '/modules/cards/login.php', $mSess1);
    $reLoginPost = ls_http($port, 'POST', '/modules/cards/login.php', $mSess1, [
        'csrf_token' => ls_csrf($reLoginGet['body']),
        'identifier' => "secmem_a_{$sfx}@test.local",
        'password'   => $memberAPass,
    ]);
    ls_assert($reLoginPost['status'] === 200 && str_contains($reLoginPost['body'], 'suspended'), 'NEW-SEC-01: Suspended Member A cannot log back in');

    // Unrelated Member B, Vendor B, Distributor, ASP, Admin remain active!
    ls_assert(ls_http($port, 'GET', '/modules/cards/dashboard.php', $mBSess)['status'] === 200, 'NEW-SEC-01: Unrelated Member B session remains valid');
    ls_assert(ls_http($port, 'GET', '/modules/vendors/dashboard.php', $vBSess)['status'] === 200, 'NEW-SEC-01: Vendor session unaffected');
    ls_assert(ls_http($port, 'GET', '/modules/distributors/index.php', $dSess)['status'] === 200, 'NEW-SEC-01: Distributor session unaffected');
    ls_assert(ls_http($port, 'GET', '/modules/asp/dashboard.php', $aspSess)['status'] === 200, 'NEW-SEC-01: ASP session unaffected');
    ls_assert(ls_http($port, 'GET', '/modules/admin/index.php', $admSess)['status'] === 200, 'NEW-SEC-01: Admin session unaffected');

    // Test defense-in-depth: even if ONLY members.status='blocked' (users.status='active'), active Member B session fails closed!
    $pdo->exec("UPDATE members SET status = 'blocked' WHERE id = {$memberBId}");
    $mBBlockedDash = ls_http($port, 'GET', '/modules/cards/dashboard.php', $mBSess);
    ls_assert($mBBlockedDash['status'] === 302 && str_contains($mBBlockedDash['location'], 'login.php'), 'NEW-SEC-01: Live profile check terminates session when only members.status=blocked');
    $pdo->exec("UPDATE members SET status = 'active' WHERE id = {$memberBId}");

    // Reactivate Member A -> allowed again
    $regPage2 = ls_http($port, 'GET', '/modules/admin/registrations.php?type=members', $admSess);
    ls_http($port, 'POST', '/modules/admin/registrations.php?type=members', $admSess, [
        'csrf_token' => ls_csrf($regPage2['body']),
        'type'   => 'members',
        'id'     => (string) $memberAId,
        'action' => 'activate',
    ]);
    $mRowAfter = $pdo->query("SELECT m.status AS m_st, u.status AS u_st FROM members m JOIN users u ON u.id = m.user_id WHERE m.id = {$memberAId}")->fetch(PDO::FETCH_ASSOC);
    ls_assert($mRowAfter['m_st'] === 'active' && $mRowAfter['u_st'] === 'active', 'NEW-SEC-01: Reactivate restores both members.status and users.status');

    $mSessNew = [];
    $gMN = ls_http($port, 'GET', '/modules/cards/login.php', $mSessNew);
    $pMN = ls_http($port, 'POST', '/modules/cards/login.php', $mSessNew, [
        'csrf_token' => ls_csrf($gMN['body']),
        'identifier' => "secmem_a_{$sfx}@test.local",
        'password'   => $memberAPass,
    ]);
    ls_assert(
        in_array($pMN['status'], [302, 303], true) && ls_http($port, 'GET', '/modules/cards/dashboard.php', $mSessNew)['status'] === 200,
        'NEW-SEC-01: Reactivated Member A logs in cleanly',
        'loginStatus=' . $pMN['status'] . ' loc=' . $pMN['location']
    );

    // ------------------------------------------------------------------
    // C. FUNC-01 (Diagnostic Plan Transaction), FUNC-04 (Admin member creation block), NEW-SEC-02
    // ------------------------------------------------------------------
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO members (member_code, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at) VALUES (?, 'Diag User', '9900110099', 'Pune', '411001', 'self', 'active', 1, NOW())")
        ->execute(['AS-PUN-2026-D' . strtoupper($sfx)]);
    $diagMemId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_registrations (member_id, registration_type, card_type, status, amount, registration_date, activation_date, expiry_date, terms_accepted) VALUES (?, 'self', 'diagnostic', 'successful', 0.00, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), DATE(DATE_ADD(DATE_ADD(NOW(), INTERVAL 30 DAY), INTERVAL 6 MONTH)), 1)")
        ->execute([$diagMemId]);
    $diagRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date, activation_date, expiry_date) VALUES (?, ?, 'diagnostic', ?, ?, 'pending', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), DATE(DATE_ADD(DATE_ADD(NOW(), INTERVAL 30 DAY), INTERVAL 6 MONTH)))")
        ->execute([$diagRegId, $diagMemId, 'D-2026-' . strtoupper($sfx), bin2hex(random_bytes(32))]);
    $pdo->commit();
    ls_assert($diagRegId > 0, 'FUNC-01: Free diagnostic registration + D-card commits cleanly in DB');

    // FUNC-04: Admin users.php refuses creating bare user with 'member' role
    $memberRoleId = (int) $pdo->query("SELECT id FROM roles WHERE name = 'member'")->fetchColumn();
    $uPage = ls_http($port, 'GET', '/modules/admin/users.php', $admSess);
    ls_http($port, 'POST', '/modules/admin/users.php', $admSess, [
        'csrf_token' => ls_csrf($uPage['body']),
        'action'     => 'create_user',
        'email'      => "baremember_{$sfx}@test.local",
        'mobile'     => '9900110088',
        'password'   => 'TestPass!2026',
        'status'     => 'active',
        'role_ids'   => [(string) $memberRoleId],
    ]);
    $bareCreated = $pdo->query("SELECT COUNT(*) FROM users WHERE email = " . $pdo->quote("baremember_{$sfx}@test.local"))->fetchColumn();
    ls_assert((int) $bareCreated === 0, 'FUNC-04 / NEW-SEC-02: Admin users.php blocks creating bare member user without profile/payment');

    // NEW-SEC-02: Invalid webhook signature denied + logged (MON-04)
    $tmpCookies = [];
    $whResp = ls_http($port, 'POST', '/modules/cards/webhook.php', $tmpCookies, [], [
        'Content-Type: application/json',
        'X-Razorpay-Signature: ' . str_repeat('0', 64),
    ], '{"event":"payment.captured"}');
    ls_assert($whResp['status'] === 401, 'NEW-SEC-02 / MON-04: Webhook invalid signature rejected with 401');

    // ------------------------------------------------------------------
    // D. VULN-01, VULN-02, POT-01, VULN-03, VULN-04, VULN-05, VULN-06, VULN-07, VULN-15
    // ------------------------------------------------------------------
    // VULN-01: Pending vendor login must match nonexistent / wrong password generic response
    $vSessP1 = [];
    $gVP = ls_http($port, 'GET', '/modules/vendors/login.php', $vSessP1);
    $pVP = ls_http($port, 'POST', '/modules/vendors/login.php', $vSessP1, [
        'csrf_token' => ls_csrf($gVP['body']),
        'identifier' => $pendingVendorCode,
        'password'   => 'AnyPass!123',
    ]);
    $vPendingPage = ls_http($port, 'GET', '/modules/vendors/login.php', $vSessP1);
    ls_assert(
        !str_contains(strtolower($vPendingPage['body']), 'pending admin approval')
        && str_contains($vPendingPage['body'], 'Unable to log in. Please check your credentials or contact support.'),
        'VULN-01: Pending vendor login does not disclose approval status'
    );

    // VULN-02 & VULN-15: Persistent DB throttling across fresh sessions
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $freshV = [];
        $gv = ls_http($port, 'GET', '/modules/vendors/login.php', $freshV);
        ls_http($port, 'POST', '/modules/vendors/login.php', $freshV, [
            'csrf_token' => ls_csrf($gv['body']),
            'identifier' => "secvend_a_{$sfx}@test.local",
            'password'   => 'WrongPassword!' . $attempt,
        ]);
    }
    $freshV6 = [];
    $gv6 = ls_http($port, 'GET', '/modules/vendors/login.php', $freshV6);
    ls_http($port, 'POST', '/modules/vendors/login.php', $freshV6, [
        'csrf_token' => ls_csrf($gv6['body']),
        'identifier' => "secvend_a_{$sfx}@test.local",
        'password'   => 'WrongPassword!6',
    ]);
    $gv6Flash = ls_http($port, 'GET', '/modules/vendors/login.php', $freshV6);
    ls_assert(str_contains($gv6Flash['body'], 'Too many attempts'), 'VULN-02: Fresh session cookie does not bypass vendor login rate limiting');

    // VULN-03: Distributor forgot_password throttles after 5 attempts
    for ($dfi = 1; $dfi <= 5; $dfi++) {
        $dFpSess = [];
        $dfGet = ls_http($port, 'GET', '/modules/distributors/forgot_password.php', $dFpSess);
        ls_http($port, 'POST', '/modules/distributors/forgot_password.php', $dFpSess, [
            'csrf_token' => ls_csrf($dfGet['body']),
            'email'      => "secdist_{$sfx}@test.local",
        ]);
    }
    $dFpSess6 = [];
    $dfGet6 = ls_http($port, 'GET', '/modules/distributors/forgot_password.php', $dFpSess6);
    $dfPost6 = ls_http($port, 'POST', '/modules/distributors/forgot_password.php', $dFpSess6, [
        'csrf_token' => ls_csrf($dfGet6['body']),
        'email'      => "secdist_{$sfx}@test.local",
    ]);
    ls_assert(str_contains($dfPost6['body'], 'Too many reset requests'), 'VULN-03: Distributor forgot-password enforces persistent rate limiting');

    // VULN-04: ASP duplicate phone generic response (query real leaf category_id from seed)
    $leafCatId = (int) $pdo->query(
        "SELECT c.id FROM business_categories c
         JOIN business_categories parent ON parent.id = c.parent_id
         WHERE c.is_active = 1 AND parent.is_active = 1
           AND parent.parent_id IS NULL AND LOWER(parent.name) IN ('healthcare', 'general business')
         ORDER BY c.id ASC LIMIT 1"
    )->fetchColumn();
    $aspAppSess = [];
    $aspGet = ls_http($port, 'GET', '/modules/asp/apply.php', $aspAppSess);
    $aspPost = ls_http($port, 'POST', '/modules/asp/apply.php', $aspAppSess, [
        'csrf_token'     => ls_csrf($aspGet['body']),
        'business_name'  => 'Different Clinic Name',
        'category_id'    => (string) max(1, $leafCatId),
        'contact_person' => 'Some Person',
        'contact_number' => '9900110006',
        'email'          => "dupasp_{$sfx}@test.local",
        'address'        => 'Some Full Address Here 123 Pune',
        'city'           => 'Pune',
        'district'       => 'Pune',
        'pincode'        => '411001',
    ]);
    ls_assert(
        !str_contains($aspPost['body'], 'Sec ASP Clinic')
        && str_contains($aspPost['body'], 'An application using these details may already exist'),
        'VULN-04: ASP duplicate phone returns generic message without leaking business name or status',
        'catId=' . $leafCatId . ' status=' . $aspPost['status']
    );

    // VULN-05: Vendor signup duplicate mobile/business returns generic message
    $vRegSess = [];
    $vRegGet = ls_http($port, 'GET', '/modules/vendors/register.php', $vRegSess);
    $vRegPost = ls_http($port, 'POST', '/modules/vendors/process_registration.php', $vRegSess, [
        'csrf_token'        => ls_csrf($vRegGet['body']),
        'business_name'     => 'Unrelated Shop ' . $sfx,
        'business_category' => 'Healthcare',
        'contact_person'    => 'Rajesh Sharma',
        'contact_number'    => '9900110003',
        'address'           => '101 Main Market Road Pune Maharashtra',
        'pincode'           => '411001',
        'email'             => "dupvend_{$sfx}@test.local",
        'terms_accepted'    => '1',
    ]);
    $vRegPage = ls_http($port, 'GET', '/modules/vendors/register.php', $vRegSess);
    ls_assert(
        !str_contains($vRegPage['body'], 'with this Contact Number already exists')
        && !str_contains($vRegPage['body'], 'with this Business Name already exists')
        && str_contains($vRegPage['body'], 'Unable to submit registration with the provided details'),
        'VULN-05: Vendor duplicate mobile/business returns generic non-enumerating message'
    );

    // VULN-06: Distributor duplicate application generic response
    $distSchema = new SchemaAdapter($pdo);
    $distDupRes = dist_register_application($pdo, [
        'full_name'      => 'Another Person',
        'contact_number' => '9900110002',
        'alt_contact'    => '',
        'email'          => "newdist_{$sfx}@test.local",
        'address'        => '45 Test Road Pune Maharashtra',
        'pincode'        => '411001',
        'terms_accepted' => 1,
    ], $distSchema);
    ls_assert(
        $distDupRes['success'] === false
        && !str_contains(strtolower((string) $distDupRes['error']), 'mobile')
        && str_contains((string) $distDupRes['error'], 'Unable to submit application'),
        'VULN-06: Distributor duplicate mobile/email registration returns generic response'
    );

    // VULN-07: Public mobile-only verification denied, Membership ID + Mobile requires OTP, OTP works ONCE
    $vfySess = [];
    $vfyGet = ls_http($port, 'GET', '/modules/cards/verify.php', $vfySess);
    $vfyMobOnly = ls_http($port, 'POST', '/modules/cards/verify.php', $vfySess, [
        'csrf_token' => ls_csrf($vfyGet['body']),
        'lookup'     => '9900110007',
    ]);
    ls_assert(
        !str_contains($vfyMobOnly['body'], 'Aapla Suvidha Health Card')
        && str_contains($vfyMobOnly['body'], 'Additional Verification Required'),
        'VULN-07: Public mobile-only lookup never discloses membership tier or existence'
    );

    $vfyReqOtp = ls_http($port, 'POST', '/modules/cards/verify.php', $vfySess, [
        'csrf_token' => ls_csrf($vfyMobOnly['body']),
        'lookup'     => $cardANum,
        'mobile'     => '9900110007',
    ]);
    preg_match('/Development OTP:\s*<strong>(\d{6})<\/strong>/', $vfyReqOtp['body'], $otpMatch);
    $issuedOtp = $otpMatch[1] ?? '';
    ls_assert(strlen($issuedOtp) === 6, 'VULN-07: Membership ID + mobile triggers 6-digit OTP challenge');

    $vfyBadOtp = ls_http($port, 'POST', '/modules/cards/verify.php', $vfySess, [
        'csrf_token' => ls_csrf($vfyReqOtp['body']),
        'verify_otp' => '1',
        'otp_code'   => $issuedOtp === '000000' ? '111111' : '000000',
    ]);
    ls_assert(!str_contains($vfyBadOtp['body'], 'Aapla Suvidha Health Card'), 'VULN-07: Incorrect OTP rejected');

    $vfyGoodOtp = ls_http($port, 'POST', '/modules/cards/verify.php', $vfySess, [
        'csrf_token' => ls_csrf($vfyBadOtp['body']),
        'verify_otp' => '1',
        'otp_code'   => $issuedOtp,
    ]);
    ls_assert(str_contains($vfyGoodOtp['body'], 'Aapla Suvidha Health Card') && str_contains($vfyGoodOtp['body'], 'Active'), 'VULN-07: Valid OTP reveals membership verification once');

    $vfyReuseOtp = ls_http($port, 'POST', '/modules/cards/verify.php', $vfySess, [
        'csrf_token' => ls_csrf($vfyGoodOtp['body']),
        'verify_otp' => '1',
        'otp_code'   => $issuedOtp,
    ]);
    ls_assert(!str_contains($vfyReuseOtp['body'], 'Aapla Suvidha Health Card'), 'VULN-07: Consumed OTP cannot be reused');

    // VULN-15: Distributor dist_change_password persistent throttling across calls
    $distSchema = new SchemaAdapter($pdo);
    for ($cp = 1; $cp <= 5; $cp++) {
        dist_change_password($pdo, $distUid, 'WrongPass' . $cp, 'NewValid!1234', $distSchema);
    }
    $cpBlocked = dist_change_password($pdo, $distUid, $distPass, 'NewValid!1234', $distSchema);
    ls_assert($cpBlocked['success'] === false && str_contains((string) $cpBlocked['error'], 'Too many attempts'), 'VULN-15: Distributor change-password persists failed-attempt throttling');

    // VULN-15 (Vendor): Vendor change_password persists across fresh sessions (no session reset bypass)
    for ($vcp = 1; $vcp <= 5; $vcp++) {
        $vcGet = ls_http($port, 'GET', '/modules/vendors/change_password.php', $vBSess);
        ls_http($port, 'POST', '/modules/vendors/change_password.php', $vBSess, [
            'csrf_token'       => ls_csrf($vcGet['body']),
            'current_password' => 'WrongVendorCp!' . $vcp,
            'new_password'     => 'NewVendorCp!99',
            'confirm_password' => 'NewVendorCp!99',
        ]);
    }
    // Fresh session cookie for Vendor B -> counter MUST NOT reset!
    $vBSess2 = [];
    $gVB2 = ls_http($port, 'GET', '/modules/vendors/login.php', $vBSess2);
    ls_http($port, 'POST', '/modules/vendors/login.php', $vBSess2, [
        'csrf_token' => ls_csrf($gVB2['body']),
        'identifier' => "secvend_b_{$sfx}@test.local",
        'password'   => $vendorBPass,
    ]);
    $vcGet2 = ls_http($port, 'GET', '/modules/vendors/change_password.php', $vBSess2);
    ls_http($port, 'POST', '/modules/vendors/change_password.php', $vBSess2, [
        'csrf_token'       => ls_csrf($vcGet2['body']),
        'current_password' => $vendorBPass,
        'new_password'     => 'NewVendorCp!99',
        'confirm_password' => 'NewVendorCp!99',
    ]);
    $vcFlash2 = ls_http($port, 'GET', '/modules/vendors/change_password.php', $vBSess2);
    ls_assert(str_contains($vcFlash2['body'], 'Too many attempts'), 'VULN-15: Vendor change-password throttle persists across fresh login sessions');

    // Snapshot historical commission_ledger rows (insert one settled historical record first to prove prospective-only preservation)
    $pdo->prepare(
        "INSERT INTO commission_ledger (recipient_type, distributor_id, vendor_id, source_type, source_payment_id, source_registration_id, commission_percent, commissionable_amount, commission_amount, status, payment_status, paid_amount, pending_amount)
         VALUES ('distributor', ?, NULL, 'member_registration', ?, ?, 10.00, 100.00, 10.00, 'paid', 'paid', 10.00, 0.00)"
    )->execute([$distId, $payAId, $regAId]);
    $histLedgerId = (int) $pdo->lastInsertId();
    $historicalSnapshot = $pdo->query(
        'SELECT id, recipient_type, distributor_id, vendor_id, source_type, commission_percent, commissionable_amount, commission_amount, status, payment_status, paid_amount, pending_amount, commission_key
         FROM commission_ledger WHERE id <= ' . $histLedgerId . ' ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    // FUNC-02 + NEW-SEC-02 Option B: Vendor submits cash registration -> stays pending/unverified, card pending, 0 commissions
    $tmpPngPath = tempnam(sys_get_temp_dir(), 'vpng_');
    $im2 = imagecreatetruecolor(64, 64);
    imagepng($im2, $tmpPngPath);
    imagedestroy($im2);
    $pngBytes = (string) file_get_contents($tmpPngPath);
    @unlink($tmpPngPath);

    $vRegCustGet = ls_http($port, 'GET', '/modules/vendors/register_customer.php', $vBSess);
    $boundary = '----AaplaTestBoundary' . $sfx;
    $custMobile = '98' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
    $mpFields = [
        'csrf_token'          => ls_csrf($vRegCustGet['body']),
        'submit_customer_reg' => '1',
        'pincode'             => '411001',
        'plan_key'            => 'health_standard',
        'payment_mode'        => 'cash',
        'full_name'           => 'Vendor Assist Customer',
        'mobile'              => $custMobile,
        'email'               => "vassist_{$sfx}@test.local",
        'address'             => '22 MG Road Camp Pune Maharashtra',
        'terms_accepted'      => '1',
    ];
    $mpBody = '';
    foreach ($mpFields as $fk => $fv) {
        $mpBody .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$fk}\"\r\n\r\n{$fv}\r\n";
    }
    $mpBody .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"cust.png\"\r\nContent-Type: image/png\r\n\r\n{$pngBytes}\r\n";
    $mpBody .= "--{$boundary}--\r\n";
    $vRegCustPost = ls_http($port, 'POST', '/modules/vendors/register_customer.php', $vBSess, [], [
        "Content-Type: multipart/form-data; boundary={$boundary}",
    ], $mpBody);

    $vcCardRow = $pdo->prepare(
        "SELECT m.id AS mid, m.status AS m_status, m.photograph_path,
                mr.id AS rid, mr.card_type, mr.status AS reg_status,
                mc.id AS cid, mc.card_number, mc.status AS card_status,
                p.id AS pid, p.gateway, p.payment_method, p.status AS pay_status, p.verification_status
         FROM members m
         INNER JOIN member_registrations mr ON mr.member_id = m.id
         LEFT JOIN member_cards mc ON mc.registration_id = mr.id
         LEFT JOIN payments p ON p.registration_id = mr.id
         WHERE m.mobile = ? AND mr.vendor_id = ?
         LIMIT 1"
    );
    $vcCardRow->execute([$custMobile, $vendorBId]);
    $vcCreated = $vcCardRow->fetch(PDO::FETCH_ASSOC);
    if ($vcCreated && !empty($vcCreated['photograph_path'])) {
        $createdFiles[] = $root . '/' . ltrim((string) $vcCreated['photograph_path'], '/');
    }
    $vcRegId = (int) ($vcCreated['rid'] ?? 0);
    $vcPayId = (int) ($vcCreated['pid'] ?? 0);
    $preApproveCommCnt = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$vcPayId} OR source_registration_id = {$vcRegId}")->fetchColumn();
    $vRegCustAfter = ls_http($port, 'GET', '/modules/vendors/register_customer.php', $vBSess);
    ls_assert(
        $vRegCustPost['status'] === 303
        && is_array($vcCreated)
        && !empty($vcCreated['cid'])
        && str_starts_with((string) ($vcCreated['card_number'] ?? ''), 'H-')
        && $vcCreated['gateway'] === 'vendor_cash'
        && $vcCreated['payment_method'] === 'cash'
        && $vcCreated['pay_status'] === 'pending'
        && $vcCreated['verification_status'] === 'unverified'
        && $vcCreated['m_status'] === 'pending'
        && $vcCreated['reg_status'] === 'pending'
        && $vcCreated['card_status'] === 'pending'
        && $preApproveCommCnt === 0
        && !str_contains($vRegCustAfter['body'], 'Confirm Cash Collected')
        && str_contains($vRegCustAfter['body'], 'Awaiting Admin Verification'),
        'NEW-SEC-02 / FUNC-02: Vendor cash submission stays pending/unverified with pending member/card and 0 commission'
    );

    // Vendor self-verification attempt via direct POST update_payment_status & verify_razorpay_payment must fail
    $selfVerifyResp = ls_http($port, 'POST', '/modules/vendors/register_customer.php', $vBSess, [
        'csrf_token'            => ls_csrf($vRegCustAfter['body']),
        'update_payment_status' => '1',
        'reg_id'                => (string) $vcRegId,
        'next_status'           => 'successful',
    ]);
    $forgedRzpResp = ls_http($port, 'POST', '/modules/vendors/register_customer.php', $vBSess, [
        'csrf_token'              => ls_csrf($vRegCustAfter['body']),
        'verify_razorpay_payment' => '1',
        'reg_id'                  => (string) $vcRegId,
        'razorpay_order_id'       => 'order_FakeCashBypass01',
        'razorpay_payment_id'     => 'pay_FakeCashBypass01',
        'razorpay_signature'      => str_repeat('a', 64),
    ]);
    $crossVendorResp = ls_http($port, 'POST', '/modules/vendors/register_customer.php', $vBSess, [
        'csrf_token'            => ls_csrf($vRegCustAfter['body']),
        'update_payment_status' => '1',
        'reg_id'                => (string) $regAId, // owned by Vendor A, not Vendor B
        'next_status'           => 'failed',
    ]);
    $vcAfterSelf = $pdo->query("SELECT status, verification_status FROM payments WHERE id = {$vcPayId}")->fetch(PDO::FETCH_ASSOC);
    ls_assert(
        str_contains($selfVerifyResp['body'], 'independent Admin verification')
        && $vcAfterSelf['status'] === 'pending'
        && $vcAfterSelf['verification_status'] === 'unverified'
        && (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$vcPayId} OR source_registration_id = {$vcRegId}")->fetchColumn() === 0
        && !str_contains($crossVendorResp['body'], 'marked as failed'),
        'NEW-SEC-02: Vendor self-verification, forged Razorpay cash override, and cross-vendor tampering rejected'
    );

    // Unauthorized roles (Vendor & Member) cannot invoke Admin approve_cash handler
    $vAdminTry = ls_http($port, 'POST', '/modules/admin/payments.php', $vBSess, [
        'csrf_token' => ls_csrf($vRegCustAfter['body']),
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
    ]);
    $mAdminTry = ls_http($port, 'POST', '/modules/admin/payments.php', $mSessNew, [
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
    ]);
    $vcAfterUnauth = $pdo->query("SELECT status, verification_status FROM payments WHERE id = {$vcPayId}")->fetch(PDO::FETCH_ASSOC);
    ls_assert(
        in_array($vAdminTry['status'], [302, 403], true)
        && in_array($mAdminTry['status'], [302, 403], true)
        && $vcAfterUnauth['status'] === 'pending'
        && $vcAfterUnauth['verification_status'] === 'unverified',
        'NEW-SEC-02: Non-admin roles blocked from Admin cash approval endpoint'
    );

    // Admin approve_cash missing/invalid CSRF AND Razorpay payment rejection checks (FIND-01 B)
    $admCashPage = ls_http($port, 'GET', '/modules/admin/payments.php?tab=cash_pending', $admSess);
    $admCashCsrf = ls_csrf($admCashPage['body']);
    $admMissingCsrfPost = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
    ]);
    $admBadCsrfPost = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'csrf_token' => 'invalid-csrf-token-' . $sfx,
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
    ]);
    $vcAfterCsrfDeny = $pdo->query("SELECT p.status AS p_st, p.verification_status AS p_vrf, m.status AS m_st, mr.status AS r_st, mc.status AS c_st FROM payments p JOIN member_registrations mr ON mr.id = p.registration_id JOIN members m ON m.id = mr.member_id JOIN member_cards mc ON mc.registration_id = mr.id WHERE p.id = {$vcPayId}")->fetch(PDO::FETCH_ASSOC);
    ls_assert(
        $admMissingCsrfPost['status'] === 403
        && $admBadCsrfPost['status'] === 403
        && $vcAfterCsrfDeny['p_st'] === 'pending'
        && $vcAfterCsrfDeny['p_vrf'] === 'unverified'
        && $vcAfterCsrfDeny['m_st'] === 'pending'
        && $vcAfterCsrfDeny['r_st'] === 'pending'
        && $vcAfterCsrfDeny['c_st'] === 'pending',
        'NEW-SEC-02: Admin approve_cash rejects missing and invalid CSRF tokens without modifying DB state'
    );

    $admRzpCashTry = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'csrf_token' => $admCashCsrf,
        'action'     => 'approve_cash',
        'payment_id' => (string) $payAId, // Razorpay payment, must be rejected!
        'return_to'  => 'detail',
    ]);
    $admRzpFlashPage = ls_http($port, 'GET', "/modules/admin/payments.php?id={$payAId}", $admSess);
    $rzpCommsAfterTry = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$payAId}")->fetchColumn();
    ls_assert(
        $admRzpCashTry['status'] === 302
        && str_contains($admRzpFlashPage['body'], 'Only pending Vendor Cash or Cash-Vendor payments')
        && $rzpCommsAfterTry === 1, // unchanged from initial historical snapshot!
        'NEW-SEC-02: Submitting a Razorpay payment to Admin approve_cash is rejected cleanly'
    );

    // Admin approves valid cash payment -> activates payment/reg/member/card + Vendor-only commission (0 for parent Distributor!)
    $admApprovePost = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'csrf_token' => $admCashCsrf,
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
        'return_to'  => 'detail',
    ]);
    // Second / duplicate Admin approval POST must be rejected without duplicate commission
    $admDetailBeforeDup = ls_http($port, 'GET', "/modules/admin/payments.php?id={$vcPayId}", $admSess);
    $admDupPost = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'csrf_token' => $admCashCsrf,
        'action'     => 'approve_cash',
        'payment_id' => (string) $vcPayId,
        'return_to'  => 'detail',
    ]);
    $admDupFlashPage = ls_http($port, 'GET', "/modules/admin/payments.php?id={$vcPayId}", $admSess);

    $vcApproved = $pdo->query(
        "SELECT m.status AS m_st, mr.status AS r_st, mc.status AS c_st,
                p.status AS p_st, p.verification_status AS p_vrf, p.verification_date
         FROM member_registrations mr
         JOIN members m ON m.id = mr.member_id
         JOIN member_cards mc ON mc.registration_id = mr.id
         JOIN payments p ON p.id = {$vcPayId}
         WHERE mr.id = {$vcRegId}"
    )->fetch(PDO::FETCH_ASSOC);
    $vcCommRows = $pdo->query(
        "SELECT recipient_type, vendor_id, distributor_id, commission_amount, calculated_by
         FROM commission_ledger WHERE source_payment_id = {$vcPayId} OR source_registration_id = {$vcRegId}"
    )->fetchAll(PDO::FETCH_ASSOC);
    require_once $root . '/modules/vendors/commission_helper.php';
    $crossWriterCheck = record_vendor_registration_commission($pdo, $vcRegId, $adminUid);
    $vcCommCountAfterHelper = (int) $pdo->query(
        "SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$vcPayId} OR source_registration_id = {$vcRegId}"
    )->fetchColumn();

    $dbgDetail = sprintf(
        'app=%d dup=%d verifBy=%d noBtn=%d dupMsg=%d p_st=%s p_vrf=%s vdate=%s m=%s r=%s c=%s comm=%s cw=%s',
        $admApprovePost['status'],
        $admDupPost['status'],
        (int) str_contains($admDetailBeforeDup['body'], 'Verified by Admin'),
        (int) !str_contains($admDetailBeforeDup['body'], 'Approve Cash Payment'),
        (int) str_contains($admDupFlashPage['body'], 'already been approved'),
        (string) ($vcApproved['p_st'] ?? ''),
        (string) ($vcApproved['p_vrf'] ?? ''),
        (string) ($vcApproved['verification_date'] ?? ''),
        (string) ($vcApproved['m_st'] ?? ''),
        (string) ($vcApproved['r_st'] ?? ''),
        (string) ($vcApproved['c_st'] ?? ''),
        json_encode($vcCommRows),
        json_encode($crossWriterCheck)
    );
    ls_assert(
        $admApprovePost['status'] === 302
        && $admDupPost['status'] === 302
        && str_contains($admDetailBeforeDup['body'], 'Verified by Admin')
        && !str_contains($admDetailBeforeDup['body'], 'Approve Cash Payment')
        && str_contains($admDupFlashPage['body'], 'already been approved')
        && $vcApproved['p_st'] === 'successful'
        && $vcApproved['p_vrf'] === 'verified'
        && !empty($vcApproved['verification_date'])
        && $vcApproved['m_st'] === 'active'
        && $vcApproved['r_st'] === 'successful'
        && $vcApproved['c_st'] === 'active'
        && count($vcCommRows) === 1
        && $vcCommRows[0]['recipient_type'] === 'vendor'
        && (int) $vcCommRows[0]['vendor_id'] === $vendorBId
        && $vcCommRows[0]['commission_amount'] === '20.00'
        && (int) $vcCommRows[0]['calculated_by'] === $adminUid
        && $crossWriterCheck['success'] === true
        && $crossWriterCheck['created'] === false
        && $vcCommCountAfterHelper === 1,
        'NEW-SEC-02 / FUNC-02: Admin approval activates payment/card/member, credits Vendor only once, and blocks replay & cross-writer duplicates',
        $dbgDetail
    );

    // Cancelled & failed cash payment cannot be approved; concurrent two-process Admin approval & cross-writer concurrency
    $pdo->prepare("INSERT INTO members (member_code, vendor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at) VALUES (?, ?, 'Conc Cash', '9800112244', 'Pune', '411001', 'vendor', 'pending', 1, NOW())")
        ->execute(['ASM-C' . strtoupper($sfx), $vendorBId]);
    $concMemId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, registration_type, card_type, status, amount, registration_date, terms_accepted) VALUES (?, ?, 'vendor', 'health', 'pending', 50.00, NOW(), 1)")
        ->execute([$concMemId, $vendorBId]);
    $concRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date) VALUES (?, ?, 'health', ?, ?, 'pending', NOW())")
        ->execute([$concRegId, $concMemId, 'H-C' . strtoupper($sfx), bin2hex(random_bytes(32))]);
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status) VALUES (?, ?, 'vendor_cash', ?, ?, 50.00, 'cash', 'pending', 'unverified')")
        ->execute([$concRegId, $concMemId, 'CASH-CONC-' . $concRegId, 'CASH_CONC_' . strtoupper($sfx)]);
    $concPayId = (int) $pdo->lastInsertId();

    $concScript = tempnam(sys_get_temp_dir(), 'aapla_conc_cash_') . '.php';
    $createdFiles[] = $concScript;
    file_put_contents($concScript, "<?php\nrequire_once '{$root}/config/db.php';\nrequire_once '{$root}/config/auth.php';\nrequire_once '{$root}/modules/admin/includes/payments_lib.php';\n\$p = get_db_connection();\ntry {\n  admin_approve_cash_payment(\$p, (int) \$argv[1], (int) \$argv[2]);\n  echo 'OK';\n} catch (Throwable \$e) {\n  echo 'ERR:' . \$e->getMessage();\n}\n");
    $cP1 = proc_open([PHP_BINARY, $concScript, (string) $concPayId, (string) $adminUid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp1, $root, $env, ['bypass_shell' => true]);
    $cP2 = proc_open([PHP_BINARY, $concScript, (string) $concPayId, (string) $adminUid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp2, $root, $env, ['bypass_shell' => true]);
    fclose($cp1[0]); fclose($cp2[0]);
    $cOut1 = trim((string) stream_get_contents($cp1[1]));
    $cOut2 = trim((string) stream_get_contents($cp2[1]));
    fclose($cp1[1]); fclose($cp1[2]); fclose($cp2[1]); fclose($cp2[2]);
    proc_close($cP1); proc_close($cP2);
    $concComms = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$concPayId}")->fetchColumn();

    $pdo->prepare("UPDATE payments SET status = 'cancelled' WHERE id = ?")->execute([$concPayId]); // ensure already-processed/cancelled cannot approve
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, amount, payment_method, status, verification_status) VALUES (?, ?, 'vendor_cash', ?, 50.00, 'cash', 'cancelled', 'unverified')")
        ->execute([$concRegId, $concMemId, 'CASH-CANC-' . $concRegId]);
    $cancPayId = (int) $pdo->lastInsertId();
    require_once $root . '/modules/admin/includes/payments_lib.php';
    $cancRejected = false;
    try {
        admin_approve_cash_payment($pdo, $cancPayId, $adminUid);
    } catch (DomainException $e) {
        $cancRejected = true;
    }

    // FIND-03: Mark a cash registration failed via Vendor -> verification_status becomes failed and Admin cannot approve it
    $pdo->prepare("INSERT INTO members (member_code, vendor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at) VALUES (?, ?, 'Fail Cash', '9800112255', 'Pune', '411001', 'vendor', 'pending', 1, NOW())")
        ->execute(['ASM-F' . strtoupper($sfx), $vendorBId]);
    $failMemId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, registration_type, card_type, status, amount, registration_date, terms_accepted) VALUES (?, ?, 'vendor', 'health', 'pending', 50.00, NOW(), 1)")
        ->execute([$failMemId, $vendorBId]);
    $failRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status) VALUES (?, ?, 'Cash-Vendor', ?, ?, 50.00, 'cash', 'pending', 'unverified')")
        ->execute([$failRegId, $failMemId, 'CASH-F-' . $failRegId, 'CASH_F_' . strtoupper($sfx)]);
    $failPayId = (int) $pdo->lastInsertId();
    $vFailGet = ls_http($port, 'GET', '/modules/vendors/register_customer.php', $vBSess);
    ls_http($port, 'POST', '/modules/vendors/register_customer.php', $vBSess, [
        'csrf_token'            => ls_csrf($vFailGet['body']),
        'update_payment_status' => '1',
        'reg_id'                => (string) $failRegId,
        'next_status'           => 'failed',
    ]);
    $failRow = $pdo->query("SELECT status, verification_status FROM payments WHERE id = {$failPayId}")->fetch(PDO::FETCH_ASSOC);
    $failAdmBlocked = false;
    try {
        admin_approve_cash_payment($pdo, $failPayId, $adminUid);
    } catch (DomainException $e) {
        $failAdmBlocked = true;
    }

    // FIND-01 C: Cash-Vendor receipt denied (404) before Admin approval, accessible with Cash reference after Admin approval, denied to another member
    $mBActiveSess = [];
    $gMBL = ls_http($port, 'GET', '/modules/cards/login.php', $mBActiveSess);
    ls_http($port, 'POST', '/modules/cards/login.php', $mBActiveSess, [
        'csrf_token' => ls_csrf($gMBL['body']),
        'identifier' => "secmem_b_{$sfx}@test.local",
        'password'   => $memberBPass,
    ]);
    $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted) VALUES (?, ?, ?, 'vendor', 'gold', 'pending', 299.00, NOW(), 1)")
        ->execute([$memberBId, $vendorBId, $distId]);
    $cvRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date) VALUES (?, ?, 'gold', ?, ?, 'pending', NOW())")
        ->execute([$cvRegId, $memberBId, 'G-CV' . strtoupper($sfx), bin2hex(random_bytes(32))]);
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, amount, payment_method, status, verification_status) VALUES (?, ?, 'Cash-Vendor', ?, 299.00, 'cash', 'pending', 'unverified')")
        ->execute([$cvRegId, $memberBId, 'CASH-CV-' . $cvRegId]);
    $cvPayId = (int) $pdo->lastInsertId();
    $receiptBefore = ls_http($port, 'GET', "/modules/cards/receipt.php?payment_id={$cvPayId}", $mBActiveSess);
    $cvApprovePost = ls_http($port, 'POST', '/modules/admin/payments.php', $admSess, [
        'csrf_token' => $admCashCsrf,
        'action'     => 'approve_cash',
        'payment_id' => (string) $cvPayId,
    ]);
    $receiptAfterOwner = ls_http($port, 'GET', "/modules/cards/receipt.php?payment_id={$cvPayId}", $mBActiveSess);
    $receiptAfterOther = ls_http($port, 'GET', "/modules/cards/receipt.php?payment_id={$cvPayId}", $mSessNew);
    $cvCommCount = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$cvPayId} AND recipient_type = 'vendor'")->fetchColumn();
    $cvDistCount = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$cvPayId} AND recipient_type = 'distributor'")->fetchColumn();

    $cvDbg = sprintf(
        'rb=%d app=%d ro=%d hasRcpt=%d hasCashRef=%d rOther=%d cvC=%d cvD=%d fSt=%s fVrf=%s fBlk=%d',
        $receiptBefore['status'],
        $cvApprovePost['status'],
        $receiptAfterOwner['status'],
        (int) str_contains($receiptAfterOwner['body'], 'Payment receipt'),
        (int) str_contains($receiptAfterOwner['body'], 'Cash reference'),
        $receiptAfterOther['status'],
        $cvCommCount,
        $cvDistCount,
        (string) ($failRow['status'] ?? ''),
        (string) ($failRow['verification_status'] ?? ''),
        (int) $failAdmBlocked
    );
    ls_assert(
        $receiptBefore['status'] === 404
        && $cvApprovePost['status'] === 302
        && $receiptAfterOwner['status'] === 200
        && str_contains($receiptAfterOwner['body'], 'Payment receipt')
        && str_contains($receiptAfterOwner['body'], 'Cash reference')
        && $receiptAfterOther['status'] === 404
        && $cvCommCount === 1
        && $cvDistCount === 0
        && $failRow['status'] === 'failed'
        && $failRow['verification_status'] === 'failed'
        && $failAdmBlocked,
        'FIND-01/FIND-03: Pending Cash-Vendor receipt denied (404), post-Admin receipt issued with Cash reference & owner isolation, and failed cash blocked',
        $cvDbg
    );

    // FIND-01 D & FIND-02: Genuine two-process cross-writer commission concurrency (cards_settle/cards_register_paid vs record_vendor_registration_commission)
    $pdo->prepare("INSERT INTO members (user_id, member_code, vendor_id, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at) VALUES (NULL, ?, ?, ?, 'Conc XW', '9800112266', 'Pune', '411001', 'vendor', 'active', 1, NOW())")
        ->execute(['ASM-XW' . strtoupper($sfx), $vendorBId, $distId]);
    $xwMemId = (int) $pdo->lastInsertId();
    $xwUid = ls_create_user($pdo, "xwmem_{$sfx}@test.local", '9800112266', 'XwPass!2026', 'member');
    $pdo->prepare("UPDATE members SET user_id = ? WHERE id = ?")->execute([$xwUid, $xwMemId]);
    $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted) VALUES (?, ?, ?, 'vendor', 'health', 'successful', 100.00, NOW(), 1)")
        ->execute([$xwMemId, $vendorBId, $distId]);
    $xwRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date) VALUES (?, ?, 'health', ?, ?, 'pending', NOW())")
        ->execute([$xwRegId, $xwMemId, 'H-XW' . strtoupper($sfx), bin2hex(random_bytes(32))]);
    $xwCardId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status, payment_date, verification_date) VALUES (?, ?, 'Razorpay', ?, ?, 100.00, 'upi', 'successful', 'verified', NOW(), NOW())")
        ->execute([$xwRegId, $xwMemId, 'order_xw_' . $sfx, 'pay_xw_' . $sfx]);
    $xwPayId = (int) $pdo->lastInsertId();

    $xwBarrier = tempnam(sys_get_temp_dir(), 'aapla_xw_go_');
    @unlink($xwBarrier);
    $createdFiles[] = $xwBarrier;
    $xwCardScript = tempnam(sys_get_temp_dir(), 'aapla_xw_card_') . '.php';
    $xwVendScript = tempnam(sys_get_temp_dir(), 'aapla_xw_vend_') . '.php';
    $createdFiles[] = $xwCardScript;
    $createdFiles[] = $xwVendScript;

    file_put_contents($xwCardScript, <<<PHP
<?php
require_once '{$root}/config/db.php';
require_once '{$root}/config/auth.php';
require_once '{$root}/modules/cards/includes/card_payments.php';
\$go = \$argv[1];
while (!is_file(\$go)) { usleep(1000); }
\$db = cards_payment_db();
\$db->beginTransaction();
try {
    cards_register_paid(\$db, [
        'id' => (int) \$argv[2],
        'registration_id' => (int) \$argv[3],
        'member_id' => (int) \$argv[4],
        'vendor_id' => (int) \$argv[5],
        'distributor_id' => (int) \$argv[6],
        'plan_key' => 'standard_health',
        'plan_name' => 'Aapla Suvidha Standard Health Card',
        'amount' => '100.00',
        'paise' => 10000,
    ], (int) \$argv[7]);
    \$db->commit();
    echo 'CARD_CREATED';
} catch (Throwable \$e) {
    if (\$db->inTransaction()) { \$db->rollBack(); }
    echo 'CARD_ERR:' . \$e->getMessage();
}
PHP
    );
    file_put_contents($xwVendScript, <<<PHP
<?php
require_once '{$root}/config/db.php';
require_once '{$root}/config/auth.php';
require_once '{$root}/modules/vendors/commission_helper.php';
\$go = \$argv[1];
while (!is_file(\$go)) { usleep(1000); }
\$p = get_db_connection();
\$r = record_vendor_registration_commission(\$p, (int) \$argv[2], (int) \$argv[3]);
echo (\$r['created'] ? 'VEND_CREATED' : (\$r['success'] ? 'VEND_IDEMPOTENT' : 'VEND_ERR:' . \$r['message']));
PHP
    );

    $xwP1 = proc_open([PHP_BINARY, $xwCardScript, $xwBarrier, (string) $xwCardId, (string) $xwRegId, (string) $xwMemId, (string) $vendorBId, (string) $distId, (string) $xwPayId], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $xwp1, $root, $env, ['bypass_shell' => true]);
    $xwP2 = proc_open([PHP_BINARY, $xwVendScript, $xwBarrier, (string) $xwRegId, (string) $vendorBUid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $xwp2, $root, $env, ['bypass_shell' => true]);
    fclose($xwp1[0]); fclose($xwp2[0]);
    usleep(50000);
    file_put_contents($xwBarrier, 'GO');
    $xwOut1 = trim((string) stream_get_contents($xwp1[1]));
    $xwOut2 = trim((string) stream_get_contents($xwp2[1]));
    fclose($xwp1[1]); fclose($xwp1[2]); fclose($xwp2[1]); fclose($xwp2[2]);
    proc_close($xwP1); proc_close($xwP2);

    // Also race full cards_settle() vs record_vendor_registration_commission() in two processes
    $pdo->prepare("INSERT INTO members (user_id, member_code, vendor_id, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at) VALUES (NULL, ?, ?, ?, 'Settle XW', '9800112277', 'Pune', '411001', 'vendor', 'active', 1, NOW())")
        ->execute(['ASM-SX' . strtoupper($sfx), $vendorBId, $distId]);
    $sxMemId = (int) $pdo->lastInsertId();
    $sxUid = ls_create_user($pdo, "sxmem_{$sfx}@test.local", '9800112277', 'SxPass!2026', 'member');
    $pdo->prepare("UPDATE members SET user_id = ? WHERE id = ?")->execute([$sxUid, $sxMemId]);
    $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted) VALUES (?, ?, ?, 'vendor', 'health', 'pending', 100.00, NOW(), 1)")
        ->execute([$sxMemId, $vendorBId, $distId]);
    $sxRegId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date) VALUES (?, ?, 'health', ?, ?, 'pending', NOW())")
        ->execute([$sxRegId, $sxMemId, 'H-SX' . strtoupper($sfx), bin2hex(random_bytes(32))]);
    $pdo->prepare("INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, amount, payment_method, status, verification_status) VALUES (?, ?, 'Razorpay', ?, 100.00, 'upi', 'pending', 'unverified')")
        ->execute([$sxRegId, $sxMemId, 'order_sx_' . $sfx]);
    $sxPayId = (int) $pdo->lastInsertId();

    $sxSettleScript = tempnam(sys_get_temp_dir(), 'aapla_sx_settle_') . '.php';
    $sxVendScript   = tempnam(sys_get_temp_dir(), 'aapla_sx_vend_') . '.php';
    $sxGo           = tempnam(sys_get_temp_dir(), 'aapla_sx_go_');
    @unlink($sxGo);
    $createdFiles[] = $sxSettleScript;
    $createdFiles[] = $sxVendScript;
    $createdFiles[] = $sxGo;
    file_put_contents($sxSettleScript, <<<PHP
<?php
require_once '{$root}/config/db.php';
require_once '{$root}/config/auth.php';
require_once '{$root}/modules/cards/includes/card_payments.php';
while (!is_file(\$argv[1])) { usleep(1000); }
\$db = cards_payment_db();
\$res = cards_settle(\$db, ['id' => \$argv[3], 'order_id' => \$argv[2], 'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0, 'refund_status' => null, 'method' => 'upi'], \$argv[2], \$argv[3]);
echo 'SETTLE_' . \$res['status'];
PHP
    );
    file_put_contents($sxVendScript, <<<PHP
<?php
require_once '{$root}/config/db.php';
require_once '{$root}/config/auth.php';
require_once '{$root}/modules/vendors/commission_helper.php';
while (!is_file(\$argv[1])) { usleep(1000); }
\$p = get_db_connection();
for (\$i = 0; \$i < 5; \$i++) {
    \$r = record_vendor_registration_commission(\$p, (int) \$argv[2], (int) \$argv[3]);
    if (!empty(\$r['success'])) {
        echo \$r['created'] ? 'VEND_CREATED' : 'VEND_IDEMPOTENT';
        exit(0);
    }
    usleep(10000);
}
echo 'VEND_SKIPPED';
PHP
    );
    $sxP1 = proc_open([PHP_BINARY, $sxSettleScript, $sxGo, 'order_sx_' . $sfx, 'pay_sx_' . $sfx], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sxp1, $root, $env, ['bypass_shell' => true]);
    $sxP2 = proc_open([PHP_BINARY, $sxVendScript, $sxGo, (string) $sxRegId, (string) $vendorBUid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sxp2, $root, $env, ['bypass_shell' => true]);
    fclose($sxp1[0]); fclose($sxp2[0]);
    usleep(50000);
    file_put_contents($sxGo, 'GO');
    $sxOut1 = trim((string) stream_get_contents($sxp1[1]));
    $sxOut2 = trim((string) stream_get_contents($sxp2[1]));
    fclose($sxp1[1]); fclose($sxp1[2]); fclose($sxp2[1]); fclose($sxp2[2]);
    proc_close($sxP1); proc_close($sxP2);

    $xwVendTotal = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE recipient_type = 'vendor' AND (source_payment_id = {$xwPayId} OR source_registration_id = {$xwRegId})")->fetchColumn();
    $xwDistTotal = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE recipient_type = 'distributor' AND (source_payment_id = {$xwPayId} OR source_registration_id = {$xwRegId})")->fetchColumn();
    $sxVendTotal = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE recipient_type = 'vendor' AND (source_payment_id = {$sxPayId} OR source_registration_id = {$sxRegId})")->fetchColumn();
    $sxDistTotal = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE recipient_type = 'distributor' AND (source_payment_id = {$sxPayId} OR source_registration_id = {$sxRegId})")->fetchColumn();

    ls_assert(
        $xwVendTotal === 1
        && $xwDistTotal === 0
        && $sxVendTotal === 1
        && $sxDistTotal === 0
        && $sxOut1 === 'SETTLE_settled',
        'FIND-01 D / FIND-02: Genuine two-process cross-writer commission concurrency (cards_register_paid/cards_settle vs record_vendor_registration_commission) creates exactly 1 Vendor commission and 0 Distributor commissions',
        "xw=({$xwOut1} | {$xwOut2}, v={$xwVendTotal}, d={$xwDistTotal}) sx=({$sxOut1} | {$sxOut2}, v={$sxVendTotal}, d={$sxDistTotal})"
    );
    $histAfter = $pdo->query(
        'SELECT id, recipient_type, distributor_id, vendor_id, source_type, commission_percent, commissionable_amount, commission_amount, status, payment_status, paid_amount, pending_amount, commission_key
         FROM commission_ledger WHERE id <= ' . $histLedgerId . ' ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    ls_assert(
        (($cOut1 === 'OK' && str_starts_with($cOut2, 'ERR:')) || ($cOut2 === 'OK' && str_starts_with($cOut1, 'ERR:')))
        && $concComms === 1
        && $cancRejected
        && $histAfter === $historicalSnapshot,
        'NEW-SEC-02 / FUNC-02: Concurrent Admin approvals allow only 1 winner, cancelled cash rejected, and historical commission_ledger unchanged'
    );

    // MON-01..MON-05: CSRF failure & structured system_logs verification
    $csrfFailResp = ls_http($port, 'POST', '/modules/cards/login.php', $vfySess, [
        'csrf_token' => 'forged-token-should-not-appear-in-logs-XYZ',
        'identifier' => 'nobody',
        'password'   => 'SecretPass!NotInLogs',
    ]);
    ls_assert($csrfFailResp['status'] === 403, 'MON-01: Invalid CSRF returns 403');

    $sysLogs = $pdo->query("SELECT action, description FROM system_logs ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $sysAllText = json_encode($sysLogs);
    $actions = array_column($sysLogs, 'action');
    ls_assert(in_array('csrf_validation_failed', $actions, true), 'MON-01: csrf_validation_failed recorded in system_logs');
    ls_assert(in_array('authorization_access_denied', $actions, true) || in_array('member_photo_idor_denied', $actions, true), 'MON-01: Authorization denial recorded in system_logs');
    ls_assert(in_array('suspend_member', $actions, true), 'MON-02: Admin suspend_member recorded in system_logs');
    ls_assert(in_array('verify_otp_failed', $actions, true), 'MON-05: Failed OTP verification recorded in system_logs');
    ls_assert(
        !str_contains((string) $sysAllText, 'forged-token-should-not-appear-in-logs-XYZ')
        && !str_contains((string) $sysAllText, 'SecretPass!NotInLogs')
        && ($issuedOtp === '' || !str_contains((string) $sysAllText, $issuedOtp)),
        'MON-01..05: Raw CSRF tokens, passwords, and OTP values never leak into system_logs'
    );

    // MON-06: Threshold security alert dispatch over isolated local fake SMTP (never external)
    $fakeSmtpPortFile = tempnam(sys_get_temp_dir(), 'aapla_alert_port_');
    $fakeSmtpCaptFile = tempnam(sys_get_temp_dir(), 'aapla_alert_msg_');
    $fakeSmtpScript   = tempnam(sys_get_temp_dir(), 'aapla_alert_srv_') . '.php';
    file_put_contents($fakeSmtpScript, <<<'PHP'
<?php
$portFile = $argv[1];
$captFile = $argv[2];
$srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$srv) { exit(1); }
$name = stream_socket_get_name($srv, false);
$port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
file_put_contents($portFile, (string) $port);
$conn = @stream_socket_accept($srv, 8);
if (!$conn) { fclose($srv); exit(2); }
fwrite($conn, "220 localhost ESMTP AlertTest\r\n");
$inData = false;
$captured = '';
while (($line = fgets($conn)) !== false) {
    if ($inData) {
        if (rtrim($line, "\r\n") === '.') {
            $inData = false;
            file_put_contents($captFile, $captured);
            fwrite($conn, "250 2.0.0 OK queued\r\n");
        } else {
            $captured .= $line;
        }
        continue;
    }
    $cmd = strtoupper(trim($line));
    if (str_starts_with($cmd, 'EHLO') || str_starts_with($cmd, 'HELO')) {
        fwrite($conn, "250-localhost\r\n250 OK\r\n");
    } elseif (str_starts_with($cmd, 'MAIL FROM') || str_starts_with($cmd, 'RCPT TO')) {
        fwrite($conn, "250 OK\r\n");
    } elseif ($cmd === 'DATA') {
        $inData = true;
        fwrite($conn, "354 End data\r\n");
    } elseif ($cmd === 'QUIT') {
        fwrite($conn, "221 Bye\r\n");
        break;
    } else {
        fwrite($conn, "250 OK\r\n");
    }
}
fclose($conn);
fclose($srv);
PHP
    );
    $createdFiles[] = $fakeSmtpPortFile;
    $createdFiles[] = $fakeSmtpCaptFile;
    $createdFiles[] = $fakeSmtpScript;
    @unlink($fakeSmtpPortFile);
    @unlink($fakeSmtpCaptFile);
    $smtpProc = proc_open(
        [PHP_BINARY, $fakeSmtpScript, $fakeSmtpPortFile, $fakeSmtpCaptFile],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $smtpPipes,
        null,
        null,
        ['bypass_shell' => true]
    );
    $smtpPort = 0;
    if (is_resource($smtpProc)) {
        fclose($smtpPipes[0]);
        for ($w = 0; $w < 40; $w++) {
            if (is_file($fakeSmtpPortFile) && (int) trim((string) file_get_contents($fakeSmtpPortFile)) > 0) {
                $smtpPort = (int) trim((string) file_get_contents($fakeSmtpPortFile));
                break;
            }
            usleep(25000);
        }
    }
    $alertEmailLogged = false;
    $alertDelivered = false;
    if ($smtpPort > 0) {
        $alertProbeScript = tempnam(sys_get_temp_dir(), 'aapla_alert_probe_') . '.php';
        $createdFiles[] = $alertProbeScript;
        file_put_contents($alertProbeScript, <<<PHP
<?php
declare(strict_types=1);
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REQUEST_URI'] = '/modules/cards/webhook.php';
require_once '{$root}/config/auth.php';
// Trigger threshold alerts solely via config/auth.php without preloading notifications_lib.php
security_log_event('webhook_signature_invalid', 'cards_webhook', 'HIGH', 'Test sig failure', null, ['signature' => 'secret-sig-must-redact'], true);
security_log_event('webhook_signature_invalid', 'cards_webhook', 'HIGH', 'Test sig failure', null, ['signature' => 'secret-sig-must-redact'], true);
PHP
        );
        $alertEnv = getenv();
        if (!is_array($alertEnv)) { $alertEnv = []; }
        $alertEnv['DB_NAME'] = 'aapla_sarthi_sec_test';
        $alertEnv['MAIL_MAILER'] = 'smtp';
        $alertEnv['SMTP_HOST'] = '127.0.0.1';
        $alertEnv['SMTP_PORT'] = (string) $smtpPort;
        $alertEnv['SMTP_USERNAME'] = '';
        $alertEnv['SMTP_PASSWORD'] = '';
        $alertEnv['SMTP_ENCRYPTION'] = 'none';
        $alertEnv['SMTP_FROM_EMAIL'] = 'alerts-noreply@test.local';
        $alertEnv['SECURITY_ALERT_EMAIL'] = "sec-ops_{$sfx}@test.local";
        $alertEnv['SECURITY_ALERT_THRESHOLD'] = '2';
        $aProc = proc_open([PHP_BINARY, $alertProbeScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $aPipes, $root, $alertEnv, ['bypass_shell' => true]);
        if (is_resource($aProc)) {
            fclose($aPipes[0]);
            stream_get_contents($aPipes[1]);
            stream_get_contents($aPipes[2]);
            fclose($aPipes[1]);
            fclose($aPipes[2]);
            proc_close($aProc);
        }
        if (is_resource($smtpProc)) {
            fclose($smtpPipes[1]);
            fclose($smtpPipes[2]);
            proc_close($smtpProc);
        }
        $alertStmt = $pdo->prepare("SELECT status, subject FROM email_logs WHERE email_type = 'security_alert' AND recipient_email = ? ORDER BY id DESC LIMIT 1");
        $alertStmt->execute(["sec-ops_{$sfx}@test.local"]);
        $alertRow = $alertStmt->fetch(PDO::FETCH_ASSOC);
        $capturedMsg = is_file($fakeSmtpCaptFile) ? (string) file_get_contents($fakeSmtpCaptFile) : '';
        $alertEmailLogged = is_array($alertRow) && $alertRow['status'] === 'sent';
        $alertDelivered = str_contains($capturedMsg, 'webhook_signature_invalid') && !str_contains($capturedMsg, 'secret-sig-must-redact');
    } elseif (is_resource($smtpProc)) {
        proc_terminate($smtpProc);
        proc_close($smtpProc);
    }
    ls_assert($alertEmailLogged && $alertDelivered, 'MON-06: Threshold security alert lazy-loads notifications_lib, sends redacted alert via SMTP, and logs status=sent');
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (isset($srvLogFile) && is_string($srvLogFile) && is_file($srvLogFile)) {
        @unlink($srvLogFile);
    }
    foreach ($createdFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

echo "\nLIVE_DB_SECURITY_SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
