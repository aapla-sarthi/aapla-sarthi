<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../validation/eligibility.php';
use function AaplaSarthi\Discounts\Validation\{validateEligibility, checkPercentageOffer, isEligibilityDate};

$passed = 0; $failed = 0;
function check(string $name, bool $ok): void {
    global $passed, $failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($ok) { ++$passed; } else { ++$failed; }
}
// Synthetic test fixtures ONLY: no plan IDs, offers or prices are hardcoded in production.
$plans = [
    'Basic' => ['diagnostic'],
    'Standard' => ['diagnostic', 'medical'],
    'Silver' => ['diagnostic', 'medical', 'hospital'],
    'Premium' => ['diagnostic', 'medical', 'hospital', 'clinic'],
    'Gold' => ['diagnostic', 'medical', 'hospital', 'clinic', 'grocery'],
];
$member = ['status'=>'active', 'payment_verified'=>true, 'activation_date'=>'2026-01-01', 'expiry_date'=>'2026-12-31', 'allowed_category_ids'=>$plans['Gold']];
$partner = ['id'=>'P1','category_id'=>'diagnostic','authorised'=>true,'active'=>true];
$offer = ['id'=>'O1','partner_id'=>'P1','category_id'=>'diagnostic','approved'=>true,'conditions_met'=>true,'type'=>'percentage','min_percent'=>'20','max_percent'=>'30'];
$amounts = ['bill_amount'=>'1000','discount_amount'=>'250'];
$day = '2026-06-15';
foreach ($plans as $plan=>$cats) {
    foreach (['diagnostic','medical','hospital','clinic','grocery'] as $category) {
        $r = validateEligibility(array_replace($member,['allowed_category_ids'=>$cats]),array_replace($partner,['category_id'=>$category]),array_replace($offer,['category_id'=>$category]),$amounts,$day);
        check("$plan / $category", $r['ok'] === in_array($category,$cats,true));
    }
}
foreach ([
    ['expired',['expiry_date'=>'2026-06-14']], ['future activation',['activation_date'=>'2026-06-16']],
    ['suspended',['status'=>'suspended']], ['inactive',['status'=>'inactive']],
    ['payment unverified',['payment_verified'=>false]], ['missing payment evidence',['payment_verified'=>null]],
    ['missing expiry',['expiry_date'=>null]], ['invalid expiry',['expiry_date'=>'2026-02-30']],
    ['missing categories',['allowed_category_ids'=>null]], ['unknown category',['allowed_category_ids'=>['unknown']]],
] as [$name,$change]) {
    check($name,!validateEligibility(array_replace($member,$change),$partner,$offer,$amounts,$day)['ok']);
}
foreach ([['inactive partner',['active'=>false]], ['unauthorised partner',['authorised'=>false]], ['missing partner ID',['id'=>null]]] as [$name,$change]) {
    check($name,!validateEligibility($member,array_replace($partner,$change),$offer,$amounts,$day)['ok']);
}
foreach ([['unapproved offer',['approved'=>false]], ['conditions not met',['conditions_met'=>false]], ['conditions unknown',['conditions_met'=>null]], ['wrong offer partner',['partner_id'=>'P2']], ['wrong offer category',['category_id'=>'clinic']], ['missing offer ID',['id'=>null]], ['unsupported offer type',['type'=>'fixed_amount']], ['invalid range',['min_percent'=>'31']], ['over 100 percent',['max_percent'=>'101']], ['missing percent',['min_percent'=>null]]] as [$name,$change]) {
    check($name,!validateEligibility($member,$partner,array_replace($offer,$change),$amounts,$day)['ok']);
}
foreach ([['below approved range','199.99',false],['lower bound','200',true],['upper bound','300',true],['above approved range','300.01',false],['negative discount','-1',false]] as [$name,$d,$expected]) {
    check($name,validateEligibility($member,$partner,$offer,array_replace($amounts,['discount_amount'=>$d]),$day)['ok']===$expected);
}
check('activation day inclusive',validateEligibility($member,$partner,$offer,$amounts,'2026-01-01')['ok']);
check('expiry day inclusive (provisional)',validateEligibility($member,$partner,$offer,$amounts,'2026-12-31')['ok']);
check('invalid evaluation date rejected',!validateEligibility($member,$partner,$offer,$amounts,'2026-02-30')['ok']);
check('valid leap date',isEligibilityDate('2028-02-29'));
check('zero bill rejected',!checkPercentageOffer('0','0','20','30'));
check('fixed percentage accepted',checkPercentageOffer('1000','200','20','20'));
check('wrong fixed percentage rejected',!checkPercentageOffer('1000','199.99','20','20'));
check('half-up paise rounding',checkPercentageOffer('0.05','0.01','10','10'));
check('largest supported amount',checkPercentageOffer('9999999999.99','9999999999.99','100','100'));
$r = validateEligibility($member,$partner,$offer,$amounts+['discount_percent'=>'99','payable_amount'=>'0','offer_id'=>'fake'],$day);
check('client derived fields ignored',$r['ok'] && $r['data']['discount_percent']==='25.00' && $r['data']['payable_amount']==='750.00' && $r['data']['offer_id']==='O1');
check('repeat eligible purchase not blocked by policy',validateEligibility($member,$partner,$offer,$amounts,$day)['ok'] && validateEligibility($member,$partner,$offer,$amounts,$day)['ok']);
check('bad input fails without leaking data',validateEligibility($member,$partner,$offer,['bill_amount'=>[]],$day)['data']===null);
echo "$passed passed; $failed failed\n"; exit($failed ? 1 : 0);
