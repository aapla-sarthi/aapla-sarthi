<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SHARED_AUTH_TEST', true);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';
require dirname(__DIR__, 4) . '/config/auth.php';

$cases = ['get'=>405, 'member'=>403, 'asp'=>403, 'csrf'=>403, 'oversize'=>413, 'disabled'=>503];
$case = $argv[1] ?? '';
if (!isset($cases[$case])) exit(1);
session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'',
    static fn()=>true, static fn()=>true, static fn()=>0);
start_secure_session();
$role = in_array($case, ['member','asp'], true) ? $case : 'admin';
new SprintDb();
establish_authenticated_session(['id'=>'303','role'=>$role]);
$_SERVER['REQUEST_METHOD'] = $case === 'get' ? 'GET' : 'POST';
if ($case === 'oversize') $_SERVER['CONTENT_LENGTH'] = '32769';
$_POST = [
    'csrf_token'=>$case === 'csrf' ? 'bad' : generate_csrf_token(),
    'action'=>'correct','reference'=>'PUR-hidden','bill_amount'=>'1234.77','reason'=>'private audit',
];

ob_start();
register_shutdown_function(static function () use ($case, $cases): void {
    $body = ob_get_clean();
    $checks = [
        'HTTP boundary'=>http_response_code() === $cases[$case],
        'no discount storage queries or transaction'=>!SprintDb::$db->queries && !SprintDb::$db->inTransaction(),
        'no payload or infrastructure leakage'=>preg_match('/PUR-hidden|1234\.77|private audit|Warning|SQLSTATE|Stack trace/', $body) === 0,
    ];
    foreach ($checks as $label=>$ok) echo ($ok ? 'PASS ' : 'FAIL ') . "$case $label\n";
    if (in_array(false,$checks,true)) exit(1);
});
require dirname(__DIR__, 2) . '/admin_action.php';
