<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS', true);
define('DISCOUNT_SHARED_AUTH_TEST', true);
require __DIR__ . '/sprint_fixtures.php';
require dirname(__DIR__, 4) . '/config/auth.php';

$case = $argv[1] ?? '';
$expected = [
    'member'=>200, 'asp'=>200, 'page_two'=>200, 'lookup_failure'=>503, 'invalid_page'=>400,
    'guest'=>401, 'wrong_role'=>403, 'revoked'=>403, 'wrong_method'=>405,
];
if (!isset($expected[$case])) exit(1);

set_error_handler(static function (int $level,string $message,string $file,int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'',
    static fn()=>true,static fn()=>true,static fn()=>0);
start_secure_session();
$db = new SprintDb();
$role = $case === 'asp' ? 'asp' : 'member';
$other = $role === 'member' ? 'ASP' : 'member';
SprintDb::$role = $role;
if ($case !== 'guest') {
    establish_authenticated_session([
        'id'=>$role === 'member' ? '101' : '202',
        'role'=>$case === 'wrong_role' ? 'admin' : $role,
    ]);
}
$db->active = $case !== 'revoked';
$db->unavailablePending = $case === 'lookup_failure';
$_SERVER['REQUEST_METHOD'] = $case === 'wrong_method' ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = '/modules/discounts/entry.php';
$_GET = ['role'=>'asp'];
if ($case === 'page_two') $_GET['page'] = '2';
if ($case === 'invalid_page') $_GET['page'] = 'invalid';

$reference = static fn(int $i): string => 'PUR-' . str_pad(dechex($i),32,'0',STR_PAD_LEFT);
$size = $case === 'page_two' ? 26 : 1;
for ($i=1; $i<=$size; $i++) {
    $ref = $reference($i);
    $db->purchases[$ref] = [
        'purchase_id'=>(string)$i,'purchase_reference'=>$ref,'purchase_member_id'=>'11','purchase_asp_id'=>'22',
        'purchase_card_id'=>'90','entry_offer_id'=>'O1',
    ];
    $db->entries[$i] = [
        'purchase_id'=>(string)$i,'entry_mode'=>$other,'status'=>'pending','bill_amount'=>'98765.43',
        'reference_id'=>'PRIVATE-RECEIPT','invoice_number'=>'PRIVATE-INVOICE','form_token'=>'PRIVATE-RETRY-TOKEN',
    ];
}
$otherRef = $reference(90);
$db->purchases[$otherRef] = [
    'purchase_id'=>'90','purchase_reference'=>$otherRef,
    'purchase_member_id'=>$role === 'member' ? '93' : '11','purchase_asp_id'=>$role === 'asp' ? '94' : '22',
    'purchase_card_id'=>'90','entry_offer_id'=>'O1',
];
$db->entries[90] = ['purchase_id'=>'90','entry_mode'=>$other,'status'=>'pending'];

ob_start();
register_shutdown_function(static function () use ($case,$expected,$role,$reference,$otherRef,$db) {
    $html = ob_get_clean();
    $hasForm = $expected[$case] === 200;
    $http = http_response_code() ?: 200;
    $checks = [
        'status'=>$http === $expected[$case] || ($case === 'guest' && $http === 302),
        'privacy'=>!str_contains($html,$otherRef) && !str_contains($html,'98765.43')
            && !str_contains($html,'PRIVATE-') && !str_contains($html,'SQLSTATE'),
        'session and reads'=>empty($_SESSION['team_d']['grants']) && empty($_SESSION['team_d']['messages'])
            && !$db->receipts && !$db->inTransaction()
            && !array_filter($db->queries, static fn($sql)=>!str_starts_with(ltrim($sql),'SELECT')),
        'form boundary'=>$hasForm === str_contains($html,'id="discount-form"')
            && $hasForm === str_contains($html,'action="entry_process.php"'),
        'fields'=>!$hasForm || (str_contains($html,'<input type="hidden" name="form_token" value=""')
            && str_contains($html,'name="csrf_token"') && str_contains($html,'data-ready="0"')
            && count(array_filter(['initiate','join','clarify'], static fn($action)=>str_contains($html,'value="'.$action.'"'))) === 3
            && count(array_filter(['member_code','asp_code','card_number','service_delivered','invoice_number','bill_amount','discount_amount'],
                static fn($field)=>str_contains($html,'name="'.$field.'"'))) === 7),
        'content'=>match ($case) {
            'member','asp'=>str_contains($html,$reference(1)) && str_contains($html,$role === 'member'
                ? '<strong>Member</strong>' : '<strong>Authorised Service Provider</strong>'),
            'page_two'=>str_contains($html,$reference(1)) && !str_contains($html,$reference(26)) && str_contains($html,'?page=1'),
            'lookup_failure'=>str_contains($html,'Purchase selection is temporarily unavailable') && !str_contains($html,'No pending purchases'),
            'invalid_page'=>str_contains($html,'Choose a valid page number.') && !$db->queries,
            'revoked'=>str_contains($html,'Discount entry is unavailable for this account.'),
            default=>!$db->queries,
        },
    ];
    foreach ($checks as $name=>$ok) echo ($ok ? 'PASS ' : 'FAIL ') . "$case $name\n";
    if (in_array(false,$checks,true)) exit(1);
});
require dirname(__DIR__, 2) . '/entry.php';
