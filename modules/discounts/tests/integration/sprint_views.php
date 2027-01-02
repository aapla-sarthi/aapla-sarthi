<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS',true);
require __DIR__.'/sprint_fixtures.php';
$pages=['index','transactions','comparison','discrepancies','notifications','reports','receipt','retry','member','asp','sent_history','comparison_one_side','reports_verified'];
$screen=$argv[1] ?? '';
$isEmpty=($argv[2] ?? '') === 'empty';
if (!in_array($screen,$pages,true) || ($isEmpty && !in_array($screen,array_slice($pages,0,6),true))) exit(1);
set_error_handler(static function (int $level,string $message,string $file,int $line): never {
    throw new ErrorException($message,0,$level,$file,$line);
});
$finished=false;
register_shutdown_function(static function () use (&$finished) {
    if (!$finished) {
        while (ob_get_level()) ob_end_clean();
        fwrite(STDERR, "FAIL view did not complete\n");
        exit(1);
    }
});
$db=new SprintDb();
SprintDb::$role='admin';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/modules/discounts/';
$_GET=[];
$ref='PUR-'.str_repeat('a',32);
$receipt='SUB-'.str_repeat('b',32);
$db->purchases[$ref]=['purchase_id'=>'1','purchase_reference'=>$ref,'purchase_member_id'=>'11','purchase_asp_id'=>'22',
    'purchase_card_id'=>'90','entry_offer_id'=>'O1'];
$db->entries[11]=[
    'purchase_id'=>'1','reference_id'=>$receipt,'entry_mode'=>'member','member_id'=>'11','asp_id'=>null,
    'bill_amount'=>'100.00','discount_amount'=>'10.00','payable_amount'=>'90.00','discount_percent'=>'10.00',
    'status'=>'pending','invoice_number'=>'<script>invoice</script>','created_at'=>1000,'verified_at'=>null,
    'form_token'=>'PRIVATE_TEST_TOKEN',
];
if (!in_array($screen,['notifications','comparison_one_side'],true)) {
    $db->entries[12]=['entry_mode'=>'ASP','member_id'=>null,'asp_id'=>'22','reference_id'=>'SUB-'.str_repeat('c',32),
        'discount_amount'=>'9.99','payable_amount'=>'90.01','discount_percent'=>'9.99']+$db->entries[11];
}
if (in_array($screen,['notifications','sent_history'],true)) {
    $db->schedules['ASP']=[['reminder_id'=>'71','purchase_id'=>'1','recipient_type'=>'ASP','reminder_status'=>'pending',
        'reminder_count'=>1,'last_reminder_sent_at'=>1100,'next_reminder_at'=>1400]];
    $db->attempts['71']=[['attempt_number'=>1,'attempt_status'=>'sent','attempted_at'=>1099,'sent_at'=>1100]];
}
$view = match ($screen) {
    'index'=>'dashboard',
    'sent_history'=>'notifications', 'comparison_one_side'=>'comparison', 'reports_verified'=>'reports',
    default=>$screen,
};
if ($screen==='reports_verified') {
    $db->entries[11]['status'] = 'verified';
    $db->entries[11]['verified_by'] = '909';
    $db->entries[11]['verified_at'] = 1100;
    $db->entries[12] = ['entry_mode'=>'ASP','member_id'=>null,'asp_id'=>'22','reference_id'=>'SUB-'.str_repeat('c',32)]
        + $db->entries[11];
}
if ($screen==='sent_history') {
    $db->schedules['ASP'][0]['reminder_status']='sent';
    $db->attempts['71'][]=['attempt_number'=>2,'attempt_status'=>'failed','attempted_at'=>1101,'sent_at'=>null];
    $db->attempts['71'][]=['attempt_number'=>3,'attempt_status'=>'sent','attempted_at'=>1102,'sent_at'=>null];
}
if ($isEmpty) {
    $db->purchases=$db->entries=$db->schedules=$db->attempts=[];
}
if (in_array($screen,['member','asp'],true)) {
    $view='history/index';
    SprintDb::$role=$screen;
    $db->entries = $screen==='member'
        ? [11=>['reference_id'=>'SUB-own']+$db->entries[11]]
        : [12=>['reference_id'=>'SUB-own']+$db->entries[12]];
}
if (in_array($screen,['receipt','retry'],true)) {
    $view='entry_result';
    SprintDb::$role='member';
    // Exercise the actual PRG result page with process-local session state only.
    session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'',
        static fn()=>true,static fn()=>true,static fn()=>0);
    session_start();
    $_SESSION['auth_user']=['id'=>101,'role'=>'member','logged_in_at'=>100];
    $actor=new D\DiscountParticipant(101,'member',11);
    $tokens=new D\DiscountFormTokens($_SESSION,(int)ini_get('session.gc_maxlifetime'),100);
    $token=$tokens->issue($actor,time());
    $result=$screen==='receipt'
        ? D\discount_public_result(['success'=>true,'code'=>'REPLAYED','purchase_reference'=>$ref,'reference_id'=>$receipt])
        : D\discount_failure('UNAVAILABLE');
    $_GET['result']=$tokens->flash($actor,$result,time(),$screen==='receipt'?null:['form_token'=>$token]);
}
ob_start();
require dirname(__DIR__,2).'/'.$view.'.php';
$html=ob_get_clean();
$checks=[
    'single body'=>substr_count($html,'<body')===1 && substr_count($html,'</body>')===1,
    'layout'=>str_contains($html,'site-header') && str_contains($html,'site-footer'),
    'escaped'=>!str_contains($html,'<script>unsafe') && !str_contains($html,'<script>invoice'),
    'private'=>!str_contains($html,'PRIVATE_TEST_TOKEN') && (!isset($token) || !str_contains($html,$token)),
    'reference'=>($isEmpty || $screen==='retry') ? !str_contains($html,$ref) : str_contains($html,$ref),
    'content'=>$isEmpty ? str_contains($html,$screen==='index' ? 'No submissions found.' : 'No purchases found on this page.') : match($screen) {
        'member','asp'=>str_contains($html,'Waiting for '.($screen==='member'?'ASP':'member'))
            && str_contains($html,'SUB-own') && str_contains($html,'&lt;script&gt;invoice')
            && !str_contains($html,$receipt) && !str_contains($html,'SUB-'.str_repeat('c',32)),
        'index','transactions'=>str_contains($html,$receipt) && str_contains($html,'SUB-'.str_repeat('c',32)),
        'comparison'=>str_contains($html,'data-different="1"') && str_contains($html,'REVIEW UNRESOLVED') && str_contains($html,'&lt;script&gt;invoice'),
        'discrepancies'=>str_contains($html,'Discount differs') && str_contains($html,'0.01'),
        'reports'=>str_contains($html,'data-status="disputed"') && str_contains($html,'id="countTotal">1'),
        'reports_verified'=>str_contains($html,'data-status="verified"') && str_contains($html,'id="countTotal">1'),
        'comparison_one_side'=>str_contains($html,'Verification requires both submissions.')
            && str_contains($html,'Purchase review · Incomplete') && !str_contains($html,'<form method="post" action="comparison.php"'),
        'sent_history'=>str_contains($html,'id="successfulReminderAttempts">1</div>')
            && str_contains($html,'attempt 1') && str_contains($html,'attempt 2')
            && str_contains($html,'attempt 3') && str_contains($html,'Unconfirmed')
            && str_contains($html,'data-status="')===false && str_contains($html,'const notifications = [];'),
        'notifications'=>str_contains($html,'attempt 1') && str_contains($html,'unresolved') && !str_contains($html,$receipt),
        'receipt'=>str_contains($html,$receipt) && str_contains($html,'original receipt was recovered'),
        'retry'=>str_contains($html,'name="resume"') && str_contains($html,'name="csrf_token"') && !str_contains($html,'name="form_token"'),
    },
];
if ($view === 'reports') {
    $checks['financial totals are withheld']=str_contains($html,'Financial totals and CSV export are unavailable')
        && !str_contains($html,'id="verifiedCount"') && !str_contains($html,'id="billTotal"') && !str_contains($html,'BILL AMOUNT');
    $checks['CSV export is withheld']=!str_contains($html,'id="exportCsv"') && !str_contains($html,'aapla-sarthi-reports.csv');
}
$finished=true;
foreach ($checks as $label=>$success) {
    echo ($success?'PASS ':'FAIL ')."$screen $label\n";
}
exit(in_array(false,$checks,true)?1:0);
