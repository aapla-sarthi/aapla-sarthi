<?php
declare(strict_types=1);
use AaplaSarthi\Discounts as D;
if (PHP_SAPI!=='cli' || PDO::getAvailableDrivers()!==[]) exit(44);
define('DISCOUNT_SPRINT_TESTS',true);
define('DISCOUNT_SHARED_AUTH_TEST',true);
require __DIR__ . '/sprint_fixtures.php';
require dirname(__DIR__, 4) . '/config/auth.php';
session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'',
    static fn()=>true, static fn()=>true,static fn()=>0);
start_secure_session();
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/modules/discounts/entry_result.php';
$db=new SprintDb();
$case=$argv[1] ?? '';
if (!in_array($case, [
    'ACCEPTED', 'REPLAYED', 'RETRY_CONFLICT', 'DUPLICATE_SUBMISSION', 'INVALID_REQUEST', 'INVALID_INPUT',
    'FORBIDDEN', 'ASSOCIATION_UNRESOLVED', 'CLARIFICATION_REQUIRED', 'RECONCILIATION_REQUIRED',
    'REVIEW_REQUIRED', 'UNAVAILABLE', 'EXPIRED', 'OTHER',
], true)) exit(1);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$auth=['id'=>'101','role'=>'member'];
establish_authenticated_session($auth);
$tokens=D\DiscountFormTokens::current();
$actor=D\resolve_discount_participant($db);
$token=$tokens->issue($actor,time());
$good=in_array($case,['ACCEPTED','REPLAYED'],true);
$p=$case==='REPLAYED'?'PUR-'.str_repeat('b',32):'123456';
$r=$case==='REPLAYED'?'SUB-'.str_repeat('c',32):'765432';
$notice=D\discount_public_result(['success'=>$good,'code'=>$case,'message'=>'Private SQL detail','purchase_reference'=>$p,'reference_id'=>$r,'form_token'=>$token]);
$handle=$tokens->flash($actor,$notice,time(),$case==='UNAVAILABLE'?['form_token'=>$token]:null);
$_GET=['result'=>$handle];
if ($case==='EXPIRED') $tokens->clean(time()+86400);
if ($case==='OTHER') { $_SESSION['auth_user']=['id'=>'202','role'=>'asp','logged_in_at'=>current_user()['logged_in_at']]; SprintDb::$role='asp'; }
ob_start();
require dirname(__DIR__, 2) . '/entry_result.php';
$html=ob_get_clean();
$missing=in_array($case,['EXPIRED','OTHER'],true);
$expected=$missing?'This message has expired. Check your transaction history.':$notice['message'];
preg_match('/<form action="entry_process.php" method="post">.*?<\/form>/s',$html,$found);
$retry=$found[0]??'';
$checks = [
'message'=>str_contains($html,e($expected)),
'refs'=>str_contains($html,$p)===$good && str_contains($html,$r)===$good,
'receipt layout'=>str_contains($html,'href="assets/discount.css"')
    && (str_contains($html,'Shared purchase reference') && str_contains($html,'Your submission receipt'))===$good,
'privacy'=>!str_contains($html,$token) && !str_contains($html,'Private SQL detail'),
'status'=>(http_response_code()?:200)===($missing?404:200),
'retry'=>($case==='UNAVAILABLE' ? str_contains($retry,'name="resume" value="'.$handle.'"') && str_contains($retry,'name="csrf_token" value="'.generate_csrf_token().'"') : $retry==='' && !str_contains($html,'name="resume"')),
'history'=>str_contains($html,'href="history/index.php"') && (str_contains($html,'href="entry.php"') === (
    is_file(dirname(__DIR__, 2) . '/entry.php') && !in_array($missing ? '' : $notice['code'], ['UNAVAILABLE','RETRY_CONFLICT','DUPLICATE_SUBMISSION'], true)
)),
];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ') . "$case $name\n";
}
if(in_array(false,$checks,true)) exit(3);
