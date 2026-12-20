<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../history/history_service.php';
use function AaplaSarthi\Discounts\History\filters;
$role=$argv[1]??'member';
if (!in_array($role,['member','asp','empty','error'],true)) exit(2);
$mode=$role; $role=$mode==='asp'?'asp':'member';
$self='/modules/discounts/history/index.php';$css='/modules/discounts/history/history.css';
$f=filters(['q'=>'<script>alert(1)</script>']);
$periods=['all'=>'All dates','today'=>'Today','week'=>'This week','month'=>'This month','custom'=>'Custom range'];
$error=$mode==='error'?'Unable to connect.':null;
$summary=['purchases'=>1,'verified_count'=>1,'bill_total'=>'1000.00','discount_total'=>'200.00','payable_total'=>'800.00'];
$row=['purchase_reference'=>'PUR-001','purchase_date'=>'2026-12-14 10:00:00','counterparty_name'=>$role==='asp'?null:'Clinic <script>','counterparty_code'=>$role==='asp'?'MEM01':'ASP01','submission_reference'=>'SUB-001','submission_date'=>'2026-12-14 11:00:00','invoice_number'=>'<img src=x onerror=alert(1)>','bill_amount'=>'1000.00','discount_amount'=>'200.00','discount_percent'=>'20.00','payable_amount'=>'800.00','own_verification'=>'verified','progress'=>'both_submitted','review'=>'verified'];
$result=['summary'=>$summary,'rows'=>$mode==='empty'?[]:[$row],'pagination'=>['page'=>1,'pages'=>2,'size'=>15,'offset'=>0]];
if ($mode==='empty') { $summary=['purchases'=>0,'verified_count'=>0,'bill_total'=>'0.00','discount_total'=>'0.00','payable_total'=>'0.00']; $result['summary']=$summary; $result['pagination']['pages']=1; }
// Keep shared header/footer rendering offline. No application session, .env or social-link query.
if (isset($argv[2])) {
    define('AAPLA_SARTHI_ROOT', __DIR__);
    function is_logged_in(): bool { return false; }
    function as_db(): ?PDO { return null; }
}
$useSharedLayout=false;
if (isset($argv[2])) { $layoutRoot=$argv[2]; $useSharedLayout=true; function app_url(string $path=''):string{return '/aapla-sarthi/'.ltrim($path,'/');} $_SERVER['REQUEST_URI']=$self; }
ob_start();require __DIR__.'/../history/history_view.php';$html=ob_get_clean();
$checks=['valid document'=>stripos($html,'<!doctype html>')!==false && str_contains($html,'</html>'),'single document'=>substr_count(strtolower($html),'<html')===1,'correct stylesheet'=>str_contains($html,$css),'correct role label'=>in_array($mode,['empty','error'],true)||str_contains($html,$role==='asp'?'Member code':'Service provider'),'script escaped'=>!str_contains($html,'<script>alert(1)</script>'),'inline handler escaped'=>!str_contains($html,'<img src=x onerror=alert(1)>'),'no private token'=>!str_contains($html,'form_token')];
if ($mode==='empty') $checks['empty message']=str_contains($html,'No purchases found');
elseif ($mode==='error') $checks['error state']=str_contains($html,'Unable to load history')&&!str_contains($html,'PUR-001');
else {$checks['purchase and submission refs']=str_contains($html,'PUR-001')&&str_contains($html,'SUB-001');$checks['own amounts remain visible']=str_contains($html,'₹1,000.00')&&str_contains($html,'₹200.00');$checks['financial totals are withheld']=str_contains($html,'Financial totals are unavailable')&&!str_contains($html,'Verified bill amount');$checks['pagination']=str_contains($html,'page=2');$checks['escaped invoice']=str_contains($html,'&lt;img src=x onerror=alert(1)&gt;');}
if ($useSharedLayout) $checks['shared shell']=str_contains($html,'site-header')&&str_contains($html,'site-footer');
$fail=0;foreach($checks as $name=>$ok){echo ($ok?'PASS ':'FAIL ').$mode.' '.$name.PHP_EOL;if(!$ok)++$fail;}echo (count($checks)-$fail).' passed; '.$fail.' failed'.PHP_EOL;exit($fail?1:0);
