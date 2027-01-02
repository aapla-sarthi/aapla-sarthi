<?php
/**
 * Live HTTP & DB Authentication Security Regression Suite for Team E.
 *
 * Verifies every critical central-authentication security control over real HTTP
 * requests with isolated session storage and disposable *_test DB state:
 * 1. Central session cookie name ('aapla_sarthi_session') is used from start (no late AS_ADMIN / AS_DIST).
 * 2. Legacy $_SESSION['dist_user'] and $_SESSION['admin'] fallbacks cannot bypass central auth or
 *    access protected distributor/admin routes, and are scrubbed cleanly.
 * 3. Revoking login_instances.revoked_at immediately invalidates sessions even if legacy keys are injected.
 * 4. Inactive RBAC roles (roles.is_active = 0) are rejected at both login and live protected endpoints.
 * 5. Cross-role access (member/distributor -> admin, admin -> distributor) fails closed with HTTP 403.
 * 6. change_password.php calls regenerate_session_safely() and synchronizes login_instances.session_id_hash
 *    while revoking other open instances for the user.
 * 7. Central Admin login (modules/admin/login.php) shares the session cleanly into Team E admin pages.
 *
 * Run (after main_schema_compat_test.php or against an initialized *_test DB):
 *   DB_HOST=127.0.0.1 DB_NAME=aapla_sarthi_test DB_USER=aapla_dev DB_PASS=local_dev_only php modules/distributors/tests/auth_security_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

ob_start();
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'CLI';
putenv('AAPLA_MAIL_TRANSPORT=log');
putenv('MAIL_MAILER=log');
$_SERVER['AAPLA_MAIL_TRANSPORT'] = 'log';
$_SERVER['MAIL_MAILER'] = 'log';
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$activeDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($activeDb, '_test')) {
    fwrite(STDERR, "SAFETY ABORT: DB_NAME must end with '_test'. Got: '{$activeDb}'\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function sec_assert(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

/**
 * Minimal self-contained HTTP/1.1 client with persistent cookie jar (no php-curl needed).
 *
 * @param array<string, string> $cookies
 * @param array<string, string> $postFields
 * @return array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string, location: string}
 */
function http_call(
    string $host,
    int $port,
    string $method,
    string $path,
    array $cookies = [],
    array $postFields = []
): array {
    $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
    if (!$sock) {
        throw new RuntimeException("HTTP connect failed ({$errno}): {$errstr}");
    }
    stream_set_timeout($sock, 10);

    $bodyPayload = $method === 'POST' ? http_build_query($postFields) : '';
    $req  = "{$method} {$path} HTTP/1.1\r\n";
    $req .= "Host: {$host}:{$port}\r\n";
    $req .= "Connection: close\r\n";
    if ($cookies !== []) {
        $pairs = [];
        foreach ($cookies as $k => $v) {
            $pairs[] = "{$k}={$v}";
        }
        $req .= 'Cookie: ' . implode('; ', $pairs) . "\r\n";
    }
    if ($method === 'POST') {
        $req .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $req .= 'Content-Length: ' . strlen($bodyPayload) . "\r\n";
    }
    $req .= "\r\n" . $bodyPayload;

    fwrite($sock, $req);
    $raw = stream_get_contents($sock);
    $meta = stream_get_meta_data($sock);
    fclose($sock);
    if ($raw === false || !empty($meta['timed_out'])) {
        throw new RuntimeException("Failed reading HTTP response for {$method} {$path}");
    }

    $parts = preg_split("/\r\n\r\n/", $raw, 2);
    $rawHead = $parts[0] ?? '';
    $body    = $parts[1] ?? '';

    $lines = explode("\r\n", $rawHead);
    $statusLine = array_shift($lines) ?: '';
    preg_match('/HTTP\/\d\.\d\s+(\d+)/', $statusLine, $sm);
    $status = isset($sm[1]) ? (int) $sm[1] : 0;

    $headers = [];
    $newCookies = [];
    $location = '';
    foreach ($lines as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        $val  = trim(substr($line, $pos + 1));
        $headers[$name][] = $val;
        if ($name === 'location') {
            $location = $val;
        } elseif ($name === 'set-cookie') {
            $semi = strpos($val, ';');
            $kv   = $semi === false ? $val : substr($val, 0, $semi);
            $eq   = strpos($kv, '=');
            if ($eq !== false) {
                $ck = substr($kv, 0, $eq);
                $cv = substr($kv, $eq + 1);
                if ($cv === '' || strtolower($cv) === 'deleted') {
                    unset($newCookies[$ck]);
                } else {
                    $newCookies[$ck] = $cv;
                }
            }
        }
    }

    return [
        'status'   => $status,
        'headers'  => $headers,
        'cookies'  => $newCookies,
        'body'     => $body,
        'location' => $location,
    ];
}

function extract_csrf(string $html): string
{
    if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

function find_free_port(string $host = '127.0.0.1'): int
{
    $sock = @stream_socket_server("tcp://{$host}:0", $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException("Could not reserve ephemeral port: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string) $name);
    return (int) end($parts);
}

/**
 * Start a built-in PHP HTTP server directly (bypassing shell wrappers so Windows/Linux terminate cleanly).
 *
 * @param array<string, string> $env
 * @return array{proc: resource, port: int, errFile: string}
 */
function sec_start_php_server(string $sessDir, array $env, string $logPrefix = 'server'): array
{
    $port = find_free_port();
    $cmd = [
        PHP_BINARY,
        '-d',
        'session.save_path=' . $sessDir,
        '-S',
        "127.0.0.1:{$port}",
        '-t',
        DIST_PROJECT_ROOT,
    ];
    $logFile = $sessDir . '/' . $logPrefix . '.log';
    $errFile = $sessDir . '/' . $logPrefix . '.err';
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $errFile, 'a'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, DIST_PROJECT_ROOT, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to start local PHP test server ({$logPrefix}).");
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $ready = false;
    for ($i = 0; $i < 60; $i++) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            break;
        }
        $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.2);
        if ($s) {
            fclose($s);
            $ready = true;
            break;
        }
        usleep(50000);
    }

    if (!$ready) {
        $errOut = is_file($errFile) ? trim((string) file_get_contents($errFile)) : '';
        proc_terminate($proc);
        proc_close($proc);
        throw new RuntimeException("Local PHP server ({$logPrefix}) did not become ready on port {$port}" . ($errOut !== '' ? ": {$errOut}" : '.'));
    }

    return ['proc' => $proc, 'port' => $port, 'errFile' => $errFile];
}

/**
 * Stop a built-in PHP HTTP server without hanging on process cleanup.
 *
 * @param array{proc: resource, port: int, errFile: string} $server
 */
function sec_stop_php_server(array $server): void
{
    $proc = $server['proc'] ?? null;
    if (!is_resource($proc)) {
        return;
    }
    proc_terminate($proc);
    for ($i = 0; $i < 20; $i++) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            break;
        }
        usleep(25000);
    }
    proc_close($proc);
}

// Re-initialize schema cleanly inside *_test using main_schema_compat_test schema loader approach.
$mainSchemaPath = DIST_PROJECT_ROOT . '/database/schema.sql';
$mainSeedPath   = DIST_PROJECT_ROOT . '/database/seed.sql';
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $tbl) {
    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $tbl) . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$loadSqlStatements = static function (string $rawSql): array {
    $withoutTriggers = preg_replace('/DELIMITER\s+\/\/.*?(?:DELIMITER\s*;|\z)/si', '', $rawSql) ?? $rawSql;
    $withoutDbSelect = preg_replace('/^\s*(?:CREATE\s+DATABASE\b.*?;|USE\s+`?aapla_sarthi`?\s*;)/ims', '', $withoutTriggers) ?? $withoutTriggers;
    $clean = preg_replace('/^\s*--.*$/m', '', $withoutDbSelect) ?? $withoutDbSelect;
    return array_values(array_filter(array_map('trim', explode(';', $clean)), static fn (string $s): bool => $s !== ''));
};
foreach ($loadSqlStatements((string) file_get_contents($mainSchemaPath)) as $sql) {
    $st = $pdo->query($sql);
    if ($st instanceof PDOStatement) {
        $st->fetchAll();
        $st->closeCursor();
    }
}
$pdo->beginTransaction();
try {
    foreach ($loadSqlStatements((string) file_get_contents($mainSeedPath)) as $sql) {
        $st = $pdo->query($sql);
        if ($st instanceof PDOStatement) {
            $st->fetchAll();
            $st->closeCursor();
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
} catch (Throwable $seedErr) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $seedErr;
}

$distSchema = new SchemaAdapter($pdo);

// Seed active admin, active approved distributor, and active member for HTTP security tests.
$adminEmail = 'secadmin@aaplasarthi.test';
$adminPass  = 'SecAdmin!2026';
$pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES (?, '9988776601', ?, 'active')")
    ->execute([$adminEmail, password_hash($adminPass, PASSWORD_DEFAULT)]);
$adminUid = (int) $pdo->lastInsertId();
$adminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE name = 'admin'")->fetchColumn();
$pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$adminUid, $adminRoleId]);

$distReg = dist_register_application($pdo, [
    'full_name'      => 'Security Audit Distributor',
    'contact_number' => '9876543219',
    'alt_contact'    => '',
    'email'          => 'secdist@example.com',
    'address'        => '45 Security Enclave, Pune',
    'pincode'        => '411005',
    'terms_accepted' => 1,
], $distSchema);
$distApprove = dist_admin_approve($pdo, (int) $distReg['id'], $adminUid, 'Approved for security audit', $distSchema);
$distPass1 = 'DistPass!2026';
$distPass2 = 'DistPass!2027';
dist_consume_token_and_set_password($pdo, (string) $distApprove['activation_token'], $distPass1, $distSchema);
$distUserId = (int) $pdo->query("SELECT id FROM users WHERE email = 'secdist@example.com'")->fetchColumn();

$memberPass = 'MemberPass!2026';
$pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES ('secmember@example.com', '9876543299', ?, 'active')")
    ->execute([password_hash($memberPass, PASSWORD_DEFAULT)]);
$memberUid = (int) $pdo->lastInsertId();
$memberRoleId = (int) $pdo->query("SELECT id FROM roles WHERE name = 'member'")->fetchColumn();
$pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$memberUid, $memberRoleId]);
$pdo->prepare(
    "INSERT INTO members (user_id, member_code, full_name, mobile, email, address, pincode, registration_type, status, terms_accepted, registered_at)
     VALUES (?, 'MEM-SEC1', 'Security Audit Member', '9876543299', 'secmember@example.com', '10 Test Street', '411001', 'self', 'active', 1, NOW())"
)->execute([$memberUid]);

$sessDir = sys_get_temp_dir() . '/aapla_sec_sess_' . bin2hex(random_bytes(4));
mkdir($sessDir, 0700, true);

$rawEnv = getenv();
$env = is_array($rawEnv) ? $rawEnv : [];
$resolvedDb = function_exists('db_config') ? db_config() : [];
if (!empty($resolvedDb['host'])) {
    $env['DB_HOST'] = (string) $resolvedDb['host'];
}
if (!empty($resolvedDb['port'])) {
    $env['DB_PORT'] = (string) $resolvedDb['port'];
}
$env['DB_NAME'] = $activeDb;
if (isset($resolvedDb['username']) && $resolvedDb['username'] !== '') {
    $env['DB_USERNAME'] = (string) $resolvedDb['username'];
    $env['DB_USER']     = (string) $resolvedDb['username'];
}
if (array_key_exists('password', $resolvedDb)) {
    $env['DB_PASSWORD'] = (string) $resolvedDb['password'];
    $env['DB_PASS']     = (string) $resolvedDb['password'];
}
$env['AAPLA_MAIL_TRANSPORT'] = 'log';
$env['MAIL_MAILER']          = 'log';

$mainServer = sec_start_php_server($sessDir, $env, 'server');
$port = $mainServer['port'];

try {

    // 1. Session cookie names: both distributor and admin login pages use central aapla_sarthi_session
    $distLoginPage  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
    $adminLoginPage = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/login.php');
    $distHasCentralCookie  = isset($distLoginPage['cookies']['aapla_sarthi_session']) && !isset($distLoginPage['cookies']['AS_DIST']);
    $adminHasCentralCookie = isset($adminLoginPage['cookies']['aapla_sarthi_session']) && !isset($adminLoginPage['cookies']['AS_ADMIN']);
    sec_assert($distHasCentralCookie, 'Distributor login initializes central aapla_sarthi_session cookie (not late AS_DIST)');
    sec_assert($adminHasCentralCookie, 'Distributor Admin login initializes central aapla_sarthi_session cookie (not late AS_ADMIN)');

    // 2. Plant legacy-only session with $_SESSION['dist_user'] (no $_SESSION['auth_user']) and try bypass
    $forgedDistSid = 'legacybypassdist' . bin2hex(random_bytes(8));
    $legacyDistPayload = serialize(['id' => $distUserId, 'distributor_id' => (int) $distReg['id'], 'distributor_code' => $distApprove['code'], 'name' => 'Forged', 'role' => 'distributor', 'last_seen' => time()]);
    // Use PHP session handler syntax by spinning a helper or writing serialized PHP session data cleanly via serialize handler?
    // Default php serialize_handler stores: key|serialized_value
    file_put_contents(
        "{$sessDir}/sess_{$forgedDistSid}",
        'dist_user|' . $legacyDistPayload
    );
    $legacyCookie = ['aapla_sarthi_session' => $forgedDistSid];
    $rIdx  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $legacyCookie);
    $rVreg = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/vendor_register.php', $legacyCookie);
    $rCp   = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/change_password.php', $legacyCookie);
    $rExp  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/export.php', $legacyCookie);
    $rTut  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/tutorials.php', $legacyCookie);
    $sessAfterDist = (string) @file_get_contents("{$sessDir}/sess_{$forgedDistSid}");
    sec_assert(
        in_array($rIdx['status'], [302, 303], true) && str_contains($rIdx['location'], 'login.php')
        && in_array($rVreg['status'], [302, 303], true) && str_contains($rVreg['location'], 'login.php')
        && in_array($rCp['status'], [302, 303], true) && str_contains($rCp['location'], 'login.php')
        && in_array($rExp['status'], [302, 303], true) && str_contains($rExp['location'], 'login.php'),
        'Legacy $_SESSION[dist_user] without central auth cannot access index/vendor_register/change_password/export'
    );
    sec_assert(
        $rTut['status'] === 200 && !str_contains($rTut['body'], (string) $distApprove['code']) && !str_contains($sessAfterDist, 'dist_user|'),
        'Legacy $_SESSION[dist_user] is ignored by tutorials.php and scrubbed from PHP session'
    );

    // 3. Plant legacy-only session with $_SESSION['admin'] (no $_SESSION['auth_user']) and try admin bypass
    $forgedAdminSid = 'legacybypassadmin' . bin2hex(random_bytes(8));
    file_put_contents(
        "{$sessDir}/sess_{$forgedAdminSid}",
        'admin|' . serialize(['id' => $adminUid, 'name' => 'Forged Admin', 'username' => $adminEmail]) . 'admin_last_seen|' . serialize(time())
    );
    $legacyAdminCookie = ['aapla_sarthi_session' => $forgedAdminSid];
    $rApp = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', $legacyAdminCookie);
    $rCom = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/commissions.php', $legacyAdminCookie);
    $rKyc = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/kyc_doc.php?id=' . (int) $distReg['id'], $legacyAdminCookie);
    $rAdmL = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/login.php', $legacyAdminCookie);
    sec_assert(
        in_array($rApp['status'], [302, 303], true) && str_contains($rApp['location'], 'login.php')
        && in_array($rCom['status'], [302, 303], true) && str_contains($rCom['location'], 'login.php')
        && in_array($rKyc['status'], [302, 303], true) && str_contains($rKyc['location'], 'login.php')
        && $rAdmL['status'] === 200,
        'Legacy $_SESSION[admin] without central auth cannot bypass approvals/commissions/kyc_doc or auto-redirect from admin login'
    );

    // 4. Legitimate Distributor login -> central login_instances -> revoke + legacy injection -> blocked
    $distCookies = $distLoginPage['cookies'];
    $distCsrf    = extract_csrf($distLoginPage['body']);
    $distPost    = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $distCookies, [
        'csrf_token' => $distCsrf,
        'identifier' => (string) $distApprove['code'],
        'password'   => $distPass1,
    ]);
    $distAuthedCookie = $distPost['cookies']['aapla_sarthi_session'] ?? '';
    $distJar = ['aapla_sarthi_session' => $distAuthedCookie];
    $rDashOk = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $distJar);

    $instStmt = $pdo->prepare("SELECT * FROM login_instances WHERE user_id = ? AND role = 'distributor' AND revoked_at IS NULL ORDER BY created_at DESC LIMIT 1");
    $instStmt->execute([$distUserId]);
    $distInst = $instStmt->fetch();
    $rawSessAfterDistLogin = (string) @file_get_contents("{$sessDir}/sess_{$distAuthedCookie}");
    sec_assert(
        $distPost['status'] === 303 && $distAuthedCookie !== '' && $rDashOk['status'] === 200
        && $distInst !== false && $distInst['session_id_hash'] === hash('sha256', $distAuthedCookie)
        && !str_contains($rawSessAfterDistLogin, 'dist_user|'),
        'Distributor login stores central auth_user + login_instances hash without writing $_SESSION[dist_user]'
    );

    // Now test password change regeneration + session_id_hash sync + revoking other active session!
    $otherInstId = bin2hex(random_bytes(32));
    $pdo->prepare(
        "INSERT INTO login_instances (login_instance_id, user_id, role, session_id_hash, ip_address, user_agent)
         VALUES (?, ?, 'distributor', ?, '127.0.0.1', 'Other-Device')"
    )->execute([$otherInstId, $distUserId, hash('sha256', 'other-session-id')]);

    $cpGet  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/change_password.php', $distJar);
    $cpCsrf = extract_csrf($cpGet['body']);
    $cpPost = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/change_password.php', $distJar, [
        'csrf_token'       => $cpCsrf,
        'current_password' => $distPass1,
        'new_password'     => $distPass2,
        'confirm_password' => $distPass2,
    ]);
    $rotatedSid = $cpPost['cookies']['aapla_sarthi_session'] ?? '';
    $instAfterCpStmt = $pdo->prepare('SELECT * FROM login_instances WHERE login_instance_id = ?');
    $instAfterCpStmt->execute([$distInst['login_instance_id']]);
    $instAfterCp = $instAfterCpStmt->fetch();
    $otherAfterCpStmt = $pdo->prepare('SELECT revoked_at FROM login_instances WHERE login_instance_id = ?');
    $otherAfterCpStmt->execute([$otherInstId]);
    $otherRevokedAt = $otherAfterCpStmt->fetchColumn();

    $rDashNew = $rotatedSid !== '' ? http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', ['aapla_sarthi_session' => $rotatedSid]) : ['status' => 0];
    $rDashOld = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $distJar);

    sec_assert(
        $cpPost['status'] === 303 && $rotatedSid !== '' && $rotatedSid !== $distAuthedCookie
        && $instAfterCp && $instAfterCp['revoked_at'] === null
        && $instAfterCp['session_id_hash'] === hash('sha256', $rotatedSid)
        && $otherRevokedAt !== false && $otherRevokedAt !== null
        && $rDashNew['status'] === 200
        && in_array($rDashOld['status'], [302, 303], true),
        'change_password regenerates session ID, synchronizes login_instances.session_id_hash, revokes other sessions, and preserves new session'
    );

    // Inject $_SESSION['dist_user'] AND revoke current login_instance_id -> must immediately deny index.php!
    $liveSessContent = (string) @file_get_contents("{$sessDir}/sess_{$rotatedSid}");
    file_put_contents("{$sessDir}/sess_{$rotatedSid}", $liveSessContent . 'dist_user|' . $legacyDistPayload);
    $pdo->prepare('UPDATE login_instances SET revoked_at = NOW() WHERE login_instance_id = ?')->execute([$distInst['login_instance_id']]);
    $rDashRevoked = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', ['aapla_sarthi_session' => $rotatedSid]);
    sec_assert(
        in_array($rDashRevoked['status'], [302, 303], true) && str_contains($rDashRevoked['location'], 'login.php'),
        'Revoked login_instance_id rejects distributor access even if $_SESSION[dist_user] is present'
    );

    // 5. Inactive admin role rejected on admin/login.php; active admin role succeeds without $_SESSION[admin]; cross-role 403
    $pdo->prepare("UPDATE roles SET is_active = 0 WHERE name = 'admin'")->execute();
    $admGet1 = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/login.php');
    $admFail = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/admin/login.php', $admGet1['cookies'], [
        'csrf_token' => extract_csrf($admGet1['body']),
        'username'   => $adminEmail,
        'password'   => $adminPass,
    ]);
    sec_assert(
        $admFail['status'] === 200 && str_contains($admFail['body'], 'Invalid admin username/email or password.'),
        'modules/distributors/admin/login.php rejects user when admin role is inactive (roles.is_active = 0)'
    );

    $pdo->prepare("UPDATE roles SET is_active = 1 WHERE name = 'admin'")->execute();
    $admGet2 = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/login.php');
    $admOk   = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/admin/login.php', $admGet2['cookies'], [
        'csrf_token' => extract_csrf($admGet2['body']),
        'username'   => $adminEmail,
        'password'   => $adminPass,
    ]);
    $admSid = $admOk['cookies']['aapla_sarthi_session'] ?? '';
    $admJar = ['aapla_sarthi_session' => $admSid];
    $rAdmApprovals = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', $admJar);
    $rawAdmSess    = (string) @file_get_contents("{$sessDir}/sess_{$admSid}");
    sec_assert(
        $admOk['status'] === 303 && $admSid !== '' && $rAdmApprovals['status'] === 200
        && !str_contains($rawAdmSess, 'admin|') && !str_contains($rawAdmSess, 'admin_last_seen|'),
        'Admin login uses central auth + login_instances, loads approvals.php (200), and writes no $_SESSION[admin]'
    );

    // Cross-role 403: admin cannot access distributor index.php; member cannot access admin/approvals.php
    $rCrossAdmToDist = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $admJar);
    sec_assert($rCrossAdmToDist['status'] === 403, 'Admin session hitting Distributor dashboard is blocked with HTTP 403');

    // Member logs in via central modules/cards/login.php -> hits Team E pages -> 403
    $memGet = http_call('127.0.0.1', $port, 'GET', '/modules/cards/login.php');
    $memPost = http_call('127.0.0.1', $port, 'POST', '/modules/cards/login.php', $memGet['cookies'], [
        'csrf_token' => extract_csrf($memGet['body']),
        'identifier' => 'secmember@example.com',
        'password'   => $memberPass,
    ]);
    $memSid = $memPost['cookies']['aapla_sarthi_session'] ?? $memGet['cookies']['aapla_sarthi_session'] ?? '';
    $memJar = ['aapla_sarthi_session' => $memSid];
    $rMemToDist = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $memJar);
    $rMemToAdm  = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', $memJar);
    sec_assert(
        in_array($memPost['status'], [302, 303], true) && $rMemToDist['status'] === 403 && $rMemToAdm['status'] === 403,
        'Member session hitting Distributor dashboard or Admin approvals is blocked with HTTP 403',
        "memPost={$memPost['status']} rMemToDist={$rMemToDist['status']} rMemToAdm={$rMemToAdm['status']}"
    );

    // Distributor login rejects inactive distributor role, succeeds when active, blocks admin 403, and logout revokes instance
    $pdo->prepare("UPDATE roles SET is_active = 0 WHERE name = 'distributor'")->execute();
    $dInactGet = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
    $dInactPost = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $dInactGet['cookies'], [
        'csrf_token' => extract_csrf($dInactGet['body']),
        'identifier' => (string) $distApprove['code'],
        'password'   => $distPass2,
    ]);
    $pdo->prepare("UPDATE roles SET is_active = 1 WHERE name = 'distributor'")->execute();
    sec_assert(
        $dInactPost['status'] === 200 && str_contains($dInactPost['body'], 'Invalid credentials'),
        'modules/distributors/login.php rejects user when distributor role is inactive (roles.is_active = 0)'
    );

    $dActGet = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
    $dActPost = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $dActGet['cookies'], [
        'csrf_token' => extract_csrf($dActGet['body']),
        'identifier' => (string) $distApprove['code'],
        'password'   => $distPass2,
    ]);
    $dActSid = $dActPost['cookies']['aapla_sarthi_session'] ?? '';
    $dActJar = ['aapla_sarthi_session' => $dActSid];
    $rDistToAdm = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', $dActJar);
    sec_assert($rDistToAdm['status'] === 403, 'Distributor session hitting Admin approvals is blocked with HTTP 403');

    $dOutPage = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', $dActJar);
    $dOutPost = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/logout.php', $dActJar, [
        'csrf_token' => extract_csrf($dOutPage['body']),
    ]);
    $rAfterOut = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/index.php', ['aapla_sarthi_session' => $dActPost['cookies']['aapla_sarthi_session'] ?? $dActSid]);
    $activeAfterOutStmt = $pdo->prepare("SELECT COUNT(*) FROM login_instances WHERE user_id = ? AND role = 'distributor' AND revoked_at IS NULL");
    $activeAfterOutStmt->execute([$distUserId]);
    $activeAfterOut = (int) $activeAfterOutStmt->fetchColumn();
    sec_assert(
        $dOutPost['status'] === 303 && in_array($rAfterOut['status'], [302, 303], true) && $activeAfterOut === 0,
        'Distributor logout revokes central login_instance and blocks reused cookie'
    );

    // Live mid-session deactivation of admin role revokes session immediately!
    $pdo->prepare("UPDATE roles SET is_active = 0 WHERE name = 'admin'")->execute();
    $rAdmDeactivated = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', $admJar);
    $pdo->prepare("UPDATE roles SET is_active = 1 WHERE name = 'admin'")->execute();
    sec_assert(
        in_array($rAdmDeactivated['status'], [302, 303], true) && str_contains($rAdmDeactivated['location'], 'login.php'),
        'Deactivating admin role mid-session revokes access on next Team E admin request'
    );

    // 7. Central Admin SSO: log in via modules/admin/login.php -> open modules/distributors/admin/approvals.php cleanly
    $cAdmGet  = http_call('127.0.0.1', $port, 'GET', '/modules/admin/login.php');
    $cAdmPost = http_call('127.0.0.1', $port, 'POST', '/modules/admin/login.php', $cAdmGet['cookies'], [
        'csrf_token' => extract_csrf($cAdmGet['body']),
        'identifier' => $adminEmail,
        'password'   => $adminPass,
    ]);
    $cAdmSid = $cAdmPost['cookies']['aapla_sarthi_session'] ?? '';
    $rSsoTeamE = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/admin/approvals.php', ['aapla_sarthi_session' => $cAdmSid]);
    sec_assert(
        $cAdmPost['status'] === 302 && $rSsoTeamE['status'] === 200 && str_contains($rSsoTeamE['body'], 'Logged in as'),
        'Central Admin login SSO seamlessly accesses Team E admin/approvals.php via unified aapla_sarthi_session'
    );

    // 8. Production fail-closed default: bootstrap defaults APP_ENV to production and forgot_password hides devLink
    $distModuleDir = DIST_PROJECT_ROOT . '/modules/distributors';
    $bootstrapPath = $distModuleDir . '/includes/bootstrap.php';
    $bootstrapSrc = (string) file_get_contents($bootstrapPath);
    $isolatedProdDefault = false;
    if (!is_file($distModuleDir . '/config.local.php')) {
        $probeScript = sys_get_temp_dir() . '/aapla_auth_prod_probe_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(
            $probeScript,
            "<?php\ndeclare(strict_types=1);\n\$_SERVER['REQUEST_METHOD'] = 'CLI';\n"
            . "\$_ENV['APP_ENV'] = '';\n\$_SERVER['APP_ENV'] = '';\n"
            . 'require_once ' . var_export($bootstrapPath, true) . ";\n"
            . "echo json_encode(['app_env' => dist_config()['app_env'] ?? '', 'is_dev' => dist_is_dev()]);\n"
        );
        $probeEnv = $env;
        $probeEnv['APP_ENV'] = '';
        $probeProc = proc_open(
            [PHP_BINARY, $probeScript],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $probePipes,
            null,
            $probeEnv,
            ['bypass_shell' => true]
        );
        $probeOut = '';
        if (is_resource($probeProc)) {
            fclose($probePipes[0]);
            $probeOut = trim((string) stream_get_contents($probePipes[1]));
            fclose($probePipes[1]);
            fclose($probePipes[2]);
            proc_close($probeProc);
        }
        @unlink($probeScript);
        $probeData = json_decode($probeOut, true);
        $isolatedProdDefault = is_array($probeData)
            && ($probeData['app_env'] ?? '') === 'production'
            && ($probeData['is_dev'] ?? true) === false;
    } else {
        $isolatedProdDefault = true;
    }
    $prodFallbackOk = str_contains($bootstrapSrc, "env_value('APP_ENV', 'production')")
        && !str_contains($bootstrapSrc, "env_value('APP_ENV', 'development')")
        && $isolatedProdDefault;
    $prodEnv  = $env;
    $prodEnv['APP_ENV'] = 'production';
    $prodServer = sec_start_php_server($sessDir, $prodEnv, 'prod_server');
    $prodPort = $prodServer['port'];
    $prodLinkHidden = false;
    try {
        $fpGet = http_call('127.0.0.1', $prodPort, 'GET', '/modules/distributors/forgot_password.php');
        $fpPost = http_call('127.0.0.1', $prodPort, 'POST', '/modules/distributors/forgot_password.php', $fpGet['cookies'], [
            'csrf_token' => extract_csrf($fpGet['body']),
            'email'      => 'secdist@example.com',
        ]);
        $prodLinkHidden = $fpPost['status'] === 200
            && str_contains($fpPost['body'], 'If an approved Distributor account matches that email')
            && !str_contains($fpPost['body'], 'Development mode helper')
            && !str_contains($fpPost['body'], 'activate.php?token=');
    } finally {
        sec_stop_php_server($prodServer);
    }
    sec_assert(
        $prodFallbackOk && $prodLinkHidden,
        'bootstrap APP_ENV defaults fail-closed to production and forgot_password suppresses reset token links in production'
    );

    // 9. Library-level dist_change_password revokes other login_instances (or all when no preserve ID is passed)
    $distPass3 = 'DistPass!2028';
    $distPass4 = 'DistPass!2029';
    $libInstKeep   = bin2hex(random_bytes(32));
    $libInstRevoke = bin2hex(random_bytes(32));
    $insInstStmt   = $pdo->prepare(
        "INSERT INTO login_instances (login_instance_id, user_id, role, session_id_hash, ip_address, user_agent)
         VALUES (?, ?, 'distributor', ?, '127.0.0.1', 'Lib-Test')"
    );
    $insInstStmt->execute([$libInstKeep, $distUserId, hash('sha256', 'lib-keep')]);
    $insInstStmt->execute([$libInstRevoke, $distUserId, hash('sha256', 'lib-revoke')]);
    $libCpKeep = dist_change_password($pdo, $distUserId, $distPass2, $distPass3, $distSchema, $libInstKeep);
    $keepRevAt1   = $pdo->query("SELECT revoked_at FROM login_instances WHERE login_instance_id = " . $pdo->quote($libInstKeep))->fetchColumn();
    $revokeRevAt1 = $pdo->query("SELECT revoked_at FROM login_instances WHERE login_instance_id = " . $pdo->quote($libInstRevoke))->fetchColumn();

    $libInstExtra = bin2hex(random_bytes(32));
    $insInstStmt->execute([$libInstExtra, $distUserId, hash('sha256', 'lib-extra')]);
    $libCpAll = dist_change_password($pdo, $distUserId, $distPass3, $distPass4, $distSchema);
    $keepRevAt2  = $pdo->query("SELECT revoked_at FROM login_instances WHERE login_instance_id = " . $pdo->quote($libInstKeep))->fetchColumn();
    $extraRevAt2 = $pdo->query("SELECT revoked_at FROM login_instances WHERE login_instance_id = " . $pdo->quote($libInstExtra))->fetchColumn();
    sec_assert(
        $libCpKeep['success'] === true && $keepRevAt1 === null && $revokeRevAt1 !== false && $revokeRevAt1 !== null
        && $libCpAll['success'] === true && $keepRevAt2 !== false && $keepRevAt2 !== null && $extraRevAt2 !== false && $extraRevAt2 !== null,
        'Direct dist_change_password revokes concurrent login_instances cleanly while optionally preserving active instance'
    );

    // 10. Distributor login enforces audit_logs lockout (without legacy failed_logins columns), including unknown IDs
    $pdo->exec("DELETE FROM audit_logs WHERE action = 'distributor_login_failed'");
    $failCountBeforeLock = true;
    for ($i = 0; $i < DIST_MAX_FAILED_LOGINS; $i++) {
        $g = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
        $ident = $i < 3 ? 'UNKNOWN-DIST-999' : (string) $distApprove['code'];
        $p = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $g['cookies'], [
            'csrf_token' => extract_csrf($g['body']),
            'identifier' => $ident,
            'password'   => 'WrongPassword!1',
        ]);
        if ($p['status'] !== 200 || !str_contains($p['body'], 'Invalid credentials or account not yet activated.')) {
            $failCountBeforeLock = false;
        }
    }
    $gLock = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
    $pLocked = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $gLock['cookies'], [
        'csrf_token' => extract_csrf($gLock['body']),
        'identifier' => (string) $distApprove['code'],
        'password'   => $distPass4,
    ]);
    $pdo->exec("DELETE FROM audit_logs WHERE action = 'distributor_login_failed'");
    $gAfterUnlock = http_call('127.0.0.1', $port, 'GET', '/modules/distributors/login.php');
    $pUnlocked = http_call('127.0.0.1', $port, 'POST', '/modules/distributors/login.php', $gAfterUnlock['cookies'], [
        'csrf_token' => extract_csrf($gAfterUnlock['body']),
        'identifier' => (string) $distApprove['code'],
        'password'   => $distPass4,
    ]);
    sec_assert(
        $failCountBeforeLock
        && $pLocked['status'] === 200
        && str_contains($pLocked['body'], 'Too many failed login attempts.')
        && $pUnlocked['status'] === 303,
        'Distributor login enforces central audit_logs lockout across unknown & valid identifiers and permits valid login once cleared'
    );
} finally {
    $pdo->prepare("UPDATE roles SET is_active = 1 WHERE name IN ('admin', 'distributor')")->execute();
    sec_stop_php_server($mainServer);
    if (is_dir($sessDir)) {
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($sessDir);
    }
}

ob_end_flush();
echo "\nAuth Security Regression Results: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
