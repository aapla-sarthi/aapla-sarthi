<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../validation/validation.php';
use function AaplaSarthi\Discounts\Validation\{calculateDiscount, validateInput, ownsSubmission};
$passed = 0; $failed = 0;
function check(string $name, bool $ok): void {
    global $passed, $failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($ok) { ++$passed; } else { ++$failed; }
}
foreach ([['1000','200','20.00','800.00'],['0.03','0.01','33.33','0.02'],['32','1','3.13','31.00'],['9999999999.99','9999999999.99','100.00','0.00'],['1','0','0.00','1.00']] as [$b,$d,$p,$pay]) {
    $r = calculateDiscount($b,$d); check("calculation $b / $d", $r['discount_percent'] === $p && $r['payable_amount'] === $pay);
}
$base = ['member_code'=>'H001','asp_code'=>'ASP001','bill_amount'=>'1000','discount_amount'=>'150'];
check('valid input / optional invoice', validateInput($base)['ok'] && validateInput($base)['data']['invoice_number'] === null);
foreach ([['bill_amount','0'],['bill_amount','-1'],['bill_amount','1e3'],['bill_amount','10000000000'],['bill_amount','1.001'],['bill_amount',[]],['bill_amount',1.5],['discount_amount','1001'],['discount_amount','-1'],['discount_amount',''],['member_code',''],['asp_code',[]],['asp_code',str_repeat('x',31)],['invoice_number',str_repeat('x',101)],['invoice_number',"x\ny"]] as [$key,$value]) {
    check("reject $key " . json_encode($value), !validateInput(array_replace($base,[$key=>$value]))['ok']);
}
$r = validateInput($base + ['discount_percent'=>'99','payable_amount'=>'1','entered_by'=>'999']);
check('ignore tampered derived values', $r['data']['discount_percent'] === '15.00' && $r['data']['payable_amount'] === '850.00' && !isset($r['data']['entered_by']));
check('member ownership', ownsSubmission('member','4',['user_id'=>4],[]));
check('ASP ownership', ownsSubmission('asp','5',[],['user_id'=>5]));
check('reject other member', !ownsSubmission('member','5',['user_id'=>4],[]));
check('reject other ASP', !ownsSubmission('asp','4',[],['user_id'=>5]));
check('reject admin', !ownsSubmission('admin','4',['user_id'=>4],[]));
echo "$passed passed; $failed failed\n"; exit($failed ? 1 : 0);
