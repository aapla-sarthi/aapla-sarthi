<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

// Exercise the real endpoint, role guard, timeouts, CSRF and session helpers. Never start HTTP or MySQL.
if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SHARED_AUTH_TEST', true);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';
require dirname(__DIR__, 4) . '/config/auth.php';
$cases = [
    'method'=>[405,null], 'wrong_role'=>[403,null], 'csrf'=>[403,null],
    'revoked'=>[403,null], 'expired'=>[303,'FORBIDDEN'], 'clarify'=>[303,'CLARIFICATION_REQUIRED'],
    'closed'=>[303,'UNAVAILABLE'], 'asp'=>[303,'UNAVAILABLE'],
    'oversized_body'=>[413,null], 'oversized_field'=>[303,'INVALID_INPUT'],
    'grant_closed'=>[503,null], 'grant_wrong_fields'=>[400,null], 'prior_login_grant'=>[303,'FORBIDDEN'],
];
$case = $argv[1] ?? '';
if (!isset($cases[$case])) exit(1);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'',
    static fn()=>true, static fn()=>true, static fn()=>0);
start_secure_session();
$db = new SprintDb();
SprintDb::$role = $case === 'asp' ? 'asp' : 'member';
$account = SprintDb::$role === 'asp' ? '202' : '101';
establish_authenticated_session(['id'=>$account, 'role'=>SprintDb::$role]);
// Simulate only the proposed login identifier. Authentication and routine rotation are shared helpers.
$_SESSION['auth_user']['login_instance_id'] = bin2hex(random_bytes(32));
$tokens = D\DiscountFormTokens::current();
$actor = D\resolve_discount_participant($db);
$token = $tokens->issue($actor, $case === 'expired' ? time() - (int)ini_get('session.gc_maxlifetime') : time());
$csrf = generate_csrf_token();
$oldId = session_id();
$_SESSION['_security_regenerated_at'] = time() - 901;
if (!validate_session_timeout() || session_id() === $oldId || !verify_csrf_token($csrf)) exit(1);
if ($case !== 'expired' && !D\DiscountFormTokens::current()->accepts($actor,$token,time())) exit(1);
if ($case === 'prior_login_grant') {
    $priorEpoch = current_user()['logged_in_at'];
    establish_authenticated_session(['id'=>$account,'role'=>SprintDb::$role]);
    $_SESSION['auth_user']['logged_in_at'] = $priorEpoch;
    $_SESSION['auth_user']['login_instance_id'] = bin2hex(random_bytes(32));
}
$_SERVER['REQUEST_METHOD'] = $case === 'method' ? 'GET' : 'POST';
$_POST = ['action'=>'clarify', 'csrf_token'=>$case === 'csrf' ? 'wrong' : $csrf, 'form_token'=>$token];
if (in_array($case, ['closed','asp'], true)) {
    $_POST['action'] = 'initiate';
    $_POST += ['bill_amount'=>'100.00', 'discount_amount'=>'10.00','member_code'=>'M-11','asp_code'=>'ASP-22'];
}
if ($case === 'oversized_body') $_SERVER['CONTENT_LENGTH'] = '32769';
if ($case === 'oversized_field') {
    $_POST['action'] = 'initiate';
    $_POST['service_delivered'] = str_repeat('x',4097);
}
if (in_array($case,['grant_closed','grant_wrong_fields'],true)) {
    $_POST = ['action'=>'issue_form_token','csrf_token'=>$csrf];
    if ($case === 'grant_wrong_fields') $_POST['form_token'] = $token;
}
if ($case === 'wrong_role') $_SESSION['auth_user']['role'] = 'admin';
if ($case === 'revoked') $db->active = false;
$db->queries = [];
ob_start();
register_shutdown_function(static function () use ($cases, $case, $db, $token, $csrf) {
    $body = ob_get_clean();
    [$status, $code] = $cases[$case];
    $flashes = array_values($_SESSION['team_d']['messages'] ?? []);
    $checks = [
        'response status' => http_response_code() === $status,
        'safe response' => !str_contains($body, $token) && !str_contains($body, $csrf)
            && !preg_match('/SQLSTATE|Warning|Exception|Stack trace/i', $body) && ($status !== 303 || $body === ''),
        'session outcome' => $code === null ? !$flashes :
            count($flashes) === 1 && $flashes[0]['message'] === D\discount_failure($code)
            && $flashes[0]['retry'] === null && session_status() !== PHP_SESSION_ACTIVE,
        'read boundary' => !$db->entries && !$db->purchases && !$db->receipts && !$db->inTransaction()
            && (in_array($case, ['method','wrong_role','csrf','oversized_body'], true) ? !$db->queries :
                count($db->queries) > 0 && !array_filter($db->queries, static fn($sql)=>!str_starts_with(ltrim($sql),'SELECT p.id FROM'))),
    ];
    $expectedBody = match ($case) {
        'grant_closed' => json_decode($body,true) === D\discount_failure('UNAVAILABLE'),
        'grant_wrong_fields' => json_decode($body,true) === D\discount_failure('INVALID_REQUEST'),
        'oversized_body' => str_contains($body,'The form is too large'),
        default => null,
    };
    if ($expectedBody !== null) $checks['grant or size response'] = $expectedBody;
    foreach ($checks as $name=>$ok) echo ($ok ? 'PASS ' : 'FAIL ') . "$case $name\n";
    if (in_array(false, $checks, true)) exit(1);
});
require dirname(__DIR__, 2) . '/entry_process.php';
