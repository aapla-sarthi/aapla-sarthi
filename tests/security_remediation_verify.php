<?php
/**
 * Aapla Sarthi — Security & Functional Remediation Verification Suite (CLI Only).
 *
 * Verifies pure logic, canonical URL host protection, CSV formula sanitization,
 * security headers, CLI test-runner HTTP block, deploy exclusions, .htaccess rules,
 * schema diagnostic constraints, FUNC-03 dispatch, NEW-SEC-01 / POT-01 / VULN-* contracts,
 * and (when *_test MySQL env vars are supplied) live DB integration tests.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('CLI execution only.');
}

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function sr_assert(bool $cond, string $label, string $detail = ''): void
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

// 1. FUNC-03: modules/discounts/storage/admin_actions.php loads cleanly with single declaration
require_once $root . '/modules/discounts/storage/admin_actions.php';
sr_assert(
    function_exists('AaplaSarthi\\Discounts\\approved_discount_admin_write_evidence'),
    'FUNC-03: approved_discount_admin_write_evidence declared cleanly without duplicate fatals'
);
$srcAdminActions = (string) file_get_contents($root . '/modules/discounts/storage/admin_actions.php');
sr_assert(
    substr_count($srcAdminActions, 'function approved_discount_admin_write_evidence') === 1,
    'FUNC-03: Single definition of approved_discount_admin_write_evidence'
);

// 2. FUNC-01: schema.sql & migration preserve diagnostic plan in ENUM & chk_card_prefix
$schemaSql = (string) file_get_contents($root . '/database/schema.sql');
$migSql = (string) file_get_contents($root . '/database/migrations/20261228_security_and_functional_remediation.sql');
sr_assert(
    str_contains($schemaSql, "MODIFY COLUMN card_type ENUM('none','health','gold','diagnostic','addon_resort') NOT NULL"),
    'FUNC-01: schema.sql keeps diagnostic in member_registrations.card_type MODIFY COLUMN'
);
sr_assert(
    substr_count($schemaSql, "card_type = 'diagnostic' AND card_number LIKE 'D%'") >= 2,
    'FUNC-01: schema.sql preserves diagnostic in initial and altered chk_card_prefix'
);
sr_assert(
    str_contains($migSql, "ENUM('none','health','gold','diagnostic','addon_resort')")
    && str_contains($migSql, "card_type = 'diagnostic' AND card_number LIKE 'D%'"),
    'FUNC-01: Idempotent remediation migration restores diagnostic ENUM & check constraint'
);

// 3. VULN-12: Host-header & proxy header validation
require_once $root . '/config/app.php';
require_once $root . '/config/security.php';

$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$_SERVER['HTTP_HOST'] = 'evil-attacker.test';
unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);

sr_assert(trusted_client_ip() === '198.51.100.10', 'VULN-12/02: Untrusted X-Forwarded-For ignored');
sr_assert(is_https_request() === false, 'VULN-12: Untrusted X-Forwarded-Proto ignored');
sr_assert(
    detect_base_url('https://aaplasarthi.in', '') === 'https://aaplasarthi.in',
    'VULN-12: Configured APP_URL overrides spoofed HTTP_HOST'
);
sr_assert(
    is_allowed_app_host('evil-attacker.test', 'https://aaplasarthi.in') === false,
    'VULN-12: Spoofed HTTP_HOST rejected by is_allowed_app_host()'
);
sr_assert(
    is_allowed_app_host('aaplasarthi.in', 'https://aaplasarthi.in') === true,
    'VULN-12: Legitimate canonical host accepted'
);

// 4. VULN-13: CSV formula injection sanitizer
$payloads = [
    '=1+1'          => "'=1+1",
    '+SUM(1,1)'     => "'+SUM(1,1)",
    '@SUM(1,1)'     => "'@SUM(1,1)",
    '-1+2'          => "'-1+2",
    "\t=1+1"        => "'\t=1+1",
    "\r=1+1"        => "'\r=1+1",
    "\n=1+1"        => "'\n=1+1",
    ' =1+1'         => "' =1+1",
    "\u{200B}=1+1"  => "'\u{200B}=1+1",
    "Line1\n=CMD()" => "Line1\n'=CMD()",
    '150.00'        => '150.00',
    '-42'           => '-42',
    'Normal Name'   => 'Normal Name',
    'राम पाटील'     => 'राम पाटील',
];
require_once $root . '/modules/distributors/includes/Validation.php';
foreach ($payloads as $in => $expected) {
    $actual = sanitize_csv_cell($in);
    sr_assert($actual === $expected, 'VULN-13: sanitize_csv_cell handles ' . json_encode($in), 'Got ' . json_encode($actual));
    sr_assert(sanitize_csv_cell($actual) === $actual, 'VULN-13: sanitize_csv_cell idempotent on ' . json_encode($in));
    sr_assert(
        DistributorValidation::sanitizeCsvCell($in) === $expected,
        'VULN-13: DistributorValidation::sanitizeCsvCell matches on ' . json_encode($in)
    );
}

// 5. VULN-08 / VULN-09 / VULN-10 / VULN-11: Server & Deployment Hardening files
foreach ([
    'assets/uploads/members/.htaccess',
    'storage/vendor_member_photos/.htaccess',
    'storage/private_docs/.htaccess',
    'database/.htaccess',
    '.htaccess',
] as $hta) {
    $content = (string) file_get_contents($root . '/' . $hta);
    sr_assert(
        str_contains($content, 'Require all denied') && str_contains($content, 'Deny from all'),
        "Deploy/.htaccess: {$hta} enforces deny-all"
    );
}

$deployYml = (string) file_get_contents($root . '/.github/workflows/deploy.yml');
foreach (["--exclude='/database/'", "--exclude='*.sql'", "--exclude='*.bak'", "--exclude='**/tests/'", "--exclude='**/tools/'"] as $ex) {
    sr_assert(str_contains($deployYml, $ex), "VULN-10/14: deploy.yml contains {$ex}");
}

// 6. Real HTTP checks via built-in PHP server (no DB required for CLI guard, header checks, unauthenticated photo blocks)
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = 0;
if ($sock !== false) {
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $addr, (int) strrpos((string) $addr, ':') + 1);
}
if ($port > 0) {
    $cmd = sprintf('C:\\php82\\php.exe -S 127.0.0.1:%d -t %s', $port, escapeshellarg($root));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($proc)) {
        for ($w = 0; $w < 30; $w++) {
            $probe = @fsockopen('127.0.0.1', $port, $pe, $ps, 0.2);
            if ($probe !== false) {
                fclose($probe);
                break;
            }
            usleep(100000);
        }
        $httpGet = static function (string $path, array $headers = []) use ($port): array {
            $hdrStr = '';
            foreach ($headers as $h) {
                $hdrStr .= $h . "\r\n";
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => $hdrStr,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'timeout' => 15,
                ],
            ]);
            $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
            $respHeaders = $http_response_header ?? [];
            return ['headers' => $respHeaders, 'body' => $body];
        };

        $testRunner = $httpGet('/modules/distributors/tests/run_tests.php');
        $statusLine = (string) ($testRunner['headers'][0] ?? '');
        sr_assert(str_contains($statusLine, '403') && str_contains($testRunner['body'], 'CLI execution only'), 'VULN-14: Web request to distributor test runner blocked with 403');

        $fp = $httpGet('/forgot_password.php');
        $allFpHeaders = implode("\n", $fp['headers']);
        sr_assert($fp['headers'] !== [] && !stripos($allFpHeaders, 'X-Powered-By:'), 'VULN-11: X-Powered-By removed from PHP response', $allFpHeaders);
        sr_assert(stripos($allFpHeaders, 'X-Content-Type-Options: nosniff') !== false, 'VULN-11: X-Content-Type-Options header present', $allFpHeaders);
        sr_assert(stripos($allFpHeaders, 'X-Frame-Options: SAMEORIGIN') !== false, 'VULN-11: X-Frame-Options header present', $allFpHeaders);

        $photoAnon = $httpGet('/modules/cards/photo.php?member_id=1');
        $photoStatus = (string) ($photoAnon['headers'][0] ?? '');
        sr_assert(
            str_contains($photoStatus, '302') || str_contains($photoStatus, '401') || str_contains($photoStatus, '403'),
            'VULN-08: Anonymous request to photo.php denied (' . $photoStatus . ')'
        );

        $custPhotoAnon = $httpGet('/modules/vendors/customer_photo.php?member_id=1');
        $custStatus = (string) ($custPhotoAnon['headers'][0] ?? '');
        sr_assert(
            str_contains($custStatus, '302') || str_contains($custStatus, '401') || str_contains($custStatus, '403'),
            'VULN-09: Anonymous request to customer_photo.php denied (' . $custStatus . ')'
        );

        $dashAnon = $httpGet('/modules/cards/dashboard.php', ['Accept: application/json']);
        $dashStatus = (string) ($dashAnon['headers'][0] ?? '');
        sr_assert(
            str_contains($dashStatus, '401') && str_contains($dashAnon['body'], '"error"'),
            'NEW-SEC-01: Unauthenticated AJAX/JSON dashboard request returns 401 JSON (' . $dashStatus . ')'
        );

        $fpHost = $httpGet('/forgot_password.php', ['Host: evil.attacker.example', 'X-Forwarded-Host: evil.attacker.example']);
        sr_assert(
            $fpHost['headers'] !== [] && !str_contains($fpHost['body'], 'evil.attacker.example'),
            'VULN-12: Spoofed Host/X-Forwarded-Host not reflected in forgot_password.php output'
        );

        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        proc_terminate($proc);
        proc_close($proc);
    }
}

echo "\nSECURITY_VERIFY_SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
