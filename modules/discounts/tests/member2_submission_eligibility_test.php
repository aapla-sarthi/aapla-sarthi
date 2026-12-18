<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../validation/submission_eligibility.php';
use function AaplaSarthi\Discounts\Validation\{applySubmissionEligibility, normalizedRecordId};
$passed=0; $failed=0;
function check(string $name, bool $ok): void {
    global $passed,$failed; echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;
    if ($ok) { ++$passed; } else { ++$failed; }
}
// Synthetic fixtures only; no database or session is mocked as real authentication.
$data = ['member_code'=>'MEM1','asp_code'=>'ASP1','member_id'=>10,'asp_id'=>'20','entered_by'=>5,'entry_mode'=>'member','invoice_number'=>null,'bill_amount'=>'1000.00','discount_amount'=>'250.00','discount_percent'=>'99.00','payable_amount'=>'1.00','private_field'=>'do not expose'];
$verified=['ok'=>true,'errors'=>[],'data'=>$data];
$facts=[
    'membership'=>['member_id'=>'10','lookup_code'=>'MEM1','status'=>'active','payment_verified'=>true,'activation_date'=>'2026-01-01','expiry_date'=>'2026-12-31','allowed_category_ids'=>['3']],
    'partner'=>['id'=>20,'category_id'=>'3','authorised'=>true,'active'=>true],
    'offer'=>['id'=>'O1','partner_id'=>20,'category_id'=>'3','approved'=>true,'conditions_met'=>true,'type'=>'percentage','min_percent'=>'20','max_percent'=>'30'],
];
$day='2026-06-15';
$r=applySubmissionEligibility($verified,$facts,$day);
check('valid combined submission', $r['ok'] && $r['data']['member_id']===10 && $r['data']['asp_id']==='20');
check('derived amounts recalculated', $r['data']['discount_percent']==='25.00' && $r['data']['payable_amount']==='750.00');
check('private data not returned', !isset($r['data']['private_field']) && !isset($r['data']['membership']));
check('offer ID returned from trusted facts', $r['data']['offer_id']==='O1');
$v=$verified; $v['data']['entry_mode']='ASP';
check('ASP submission accepted', applySubmissionEligibility($v,$facts,$day)['ok']);
$bad=['ok'=>false,'errors'=>['authorization'=>'Denied'],'data'=>null];
check('base validation denial preserved', applySubmissionEligibility($bad,$facts,$day)===$bad);
foreach ([
    ['wrong membership owner','membership','member_id','11'],
    ['wrong membership lookup code','membership','lookup_code','OTHER'],
    ['wrong partner','partner','id','21'],
    ['wrong offer partner','offer','partner_id','21'],
    ['wrong offer category','offer','category_id','4'],
    ['missing payment verification','membership','payment_verified',null],
    ['inactive membership','membership','status','blocked'],
    ['expired membership','membership','expiry_date','2026-06-14'],
    ['category not covered','membership','allowed_category_ids',['4']],
    ['inactive partner','partner','active',false],
    ['offer not approved','offer','approved',false],
    ['unknown offer conditions','offer','conditions_met',null],
    ['unsupported offer type','offer','type','flat'],
    ['discount outside offer','offer','max_percent','24'],
] as [$label,$group,$field,$value]) {
    $f=$facts; $f[$group][$field]=$value;
    $r=applySubmissionEligibility($verified,$f,$day);
    check($label,!$r['ok'] && $r['data']===null);
}
foreach (['membership','partner','offer'] as $group) {
    $f=$facts; unset($f[$group]);
    check('missing '.$group, !applySubmissionEligibility($verified,$f,$day)['ok']);
}
foreach (['member_id','asp_id','entered_by','entry_mode','member_code','asp_code'] as $key) {
    $v=$verified; unset($v['data'][$key]);
    check('missing verified '.$key, !applySubmissionEligibility($v,$facts,$day)['ok']);
}
check('invalid server date',!applySubmissionEligibility($verified,$facts,'2026-02-30')['ok']);
check('empty base validation result',!applySubmissionEligibility([],$facts,$day)['ok']);
check('integer and string ID normalization',normalizedRecordId(20)==='20' && normalizedRecordId('20')==='20');
check('invalid IDs rejected',normalizedRecordId(0)===null && normalizedRecordId('020')===null && normalizedRecordId([])===null);
echo "$passed passed; $failed failed\n"; exit($failed?1:0);
