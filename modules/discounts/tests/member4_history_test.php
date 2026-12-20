<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit;}
require_once __DIR__.'/../history/history_service.php';
use function AaplaSarthi\Discounts\History\{filters,queryPlan,pageBounds,displayMoney,h,id};
$pass=$fail=0;
function test(string $name,callable $check):void {global $pass,$fail;try{if($check()!==true)throw new RuntimeException('Assertion failed');++$pass;echo "PASS $name\n";}catch(Throwable $e){++$fail;echo "FAIL $name\n";}}
function rejects(callable $f):bool{try{$f();return false;}catch(InvalidArgumentException|RuntimeException $e){return true;}}
$now=new DateTimeImmutable('2026-12-14');
foreach(['all'=>['',''],'today'=>['2026-12-14','2026-12-14'],'week'=>['2026-12-14','2026-12-14'],'month'=>['2026-12-01','2026-12-14']] as $period=>$expected)test('period '.$period,fn()=>array_intersect_key(filters(['period'=>$period],$now),['from'=>1,'to'=>1])===array_combine(['from','to'],$expected));
test('custom leap date',fn()=>filters(['period'=>'custom','from'=>'2024-02-29','to'=>'2024-03-01'])['from']==='2024-02-29');
foreach([['period'=>'custom','from'=>'2026-02-29','to'=>'2026-03-01'],['period'=>'custom','from'=>'2026-12-15','to'=>'2026-12-14'],['period'=>'custom'],['period'=>'bad'],['progress'=>'verified'],['review'=>[]],['q'=>str_repeat('x',101)],['q'=>"a\nb"],['q'=>"\xff"],['page'=>'0'],['page'=>'1e3'],['page'=>[]]] as $i=>$v)test('reject filter '.$i,fn()=>rejects(fn()=>filters($v)));
test('zero results page',fn()=>pageBounds(0,100)===['page'=>1,'pages'=>1,'offset'=>0,'size'=>15]);
test('page clamp',fn()=>pageBounds(16,999)['page']===2);
test('page offset',fn()=>pageBounds(46,3)['offset']===30);
test('page size invalid',fn()=>rejects(fn()=>pageBounds(1,1,101)));
test('large account ID',fn()=>id('18446744073709551615')==='18446744073709551615');
test('overflow account ID rejected',fn()=>rejects(fn()=>id('18446744073709551616')));
test('admin denied',fn()=>rejects(fn()=>queryPlan('admin',1,filters([]))));
test('member scope',fn()=>str_contains(queryPlan('member',1,filters([]))['page'],'actor.id=p.member_id'));
test('ASP scope',fn()=>str_contains(queryPlan('asp',1,filters([]))['page'],'actor.id=p.asp_id'));
test('user cannot override actor',fn()=>queryPlan('member',8,filters(['user_id'=>99,'role'=>'asp']))['params']['account']==='8');
test('search bound and wildcard escaped',function(){ $p=queryPlan('member',1,filters(['q'=>"%_!' OR 1=1"]));return $p['params']['q1']==="%!%!_!!' OR 1=1%"&&!str_contains($p['page'],"OR 1=1");});
test('date end exclusive',fn()=>queryPlan('asp',1,filters(['period'=>'custom','from'=>'2026-12-01','to'=>'2026-12-31']))['params']['date_end']==='2027-01-01 00:00:00');
test('summary not paginated',fn()=>!str_contains(queryPlan('member',1,filters([]))['summary'],'LIMIT'));
test('no private token in query',fn()=>!str_contains(queryPlan('asp',1,filters([]))['page'],'form_token'));
test('ASP omits member name',fn()=>str_contains(queryPlan('asp',1,filters([]))['page'],'NULL AS counterparty_name'));
test('invalid financial scope is refused',fn()=>rejects(fn()=>filters(['financial_scope'=>'unchecked'])));
test('cleared financial scope needs reconciliation access',fn()=>rejects(fn()=>queryPlan('member',1,filters(['financial_scope'=>'cleared']))));
test('cleared financial scope filters both totals and history rows',function () {
    $plan=queryPlan('asp',1,filters(['financial_scope'=>'cleared']),true);
    $predicate="scoped WHERE review='verified' AND clearance='clear'";
    return str_contains($plan['summary'],$predicate) && str_contains($plan['page'],$predicate);
});
test('money exact large decimal',fn()=>displayMoney('9999999999999999.99')==='₹9,999,999,999,999,999.99');
test('missing money not zero',fn()=>displayMoney(null)==='—');
test('float rejected',fn()=>rejects(fn()=>displayMoney(0.1)));
test('HTML escaped',fn()=>h('<script>')==='&lt;script&gt;');
echo "$pass passed; $fail failed\n";exit($fail?1:0);
