<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !preg_match('/^cards_test_[0-9]+$/D',(string)getenv('TEST_DB'))) {
    http_response_code(404);
    exit(1);
}
require __DIR__.'/payments.php';
require_once __DIR__.'/../includes/recovery.php';

cards_query($db,"INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
    VALUES(32,4,'vendor','gold',299,1,1)");
cards_query($db,"INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(32,32,4,'gold','G-32','token32',NOW())");
$card = cards_purchase($db,32,4,false,32);
check(count(cards_pending_applications($db,4))===1,'only incomplete paid application listed');
rejected(fn()=>cards_purchase($db,32,1,false,32),'cross-account checkout denied');
$never = static fn()=>throw new LogicException('Unexpected remote operation');
$empty = cards_review_orders($db,$card,$never);
check(!$empty['order'] && !$empty['paid'],'status lookup creates no order');
[, $order] = cards_order($db,32,4,false,32,$create,$empty);
rejected(fn()=>cards_order($db,32,4,false,32,$never,$empty),'stale concurrent order decision rejected');

$gateway = static function (string $status) use ($order): callable {
    $paid = $status==='captured';
    $attempt = ['id'=>'pay_resumed','order_id'=>$order,'amount'=>29900,'currency'=>'INR',
        'status'=>$status,'captured'=>$paid,'amount_refunded'=>0,'method'=>'upi'];
    $items = $status==='empty' ? [] : [$attempt];
    return static fn(string $path)=>match ($path) {
        'orders/'.$order=>['id'=>$order,'currency'=>'INR','amount'=>29900,'amount_paid'=>$paid?29900:0,
            'amount_due'=>$paid?0:29900,'attempts'=>count($items),'status'=>$paid?'paid':($items?'attempted':'created')],
        'orders/'.$order.'/payments'=>['count'=>count($items),'items'=>$items],
        'payments/pay_resumed'=>$attempt,
    };
};
foreach (['authorized','created','pending','refunded','unknown'] as $state) {
    rejected(fn()=>cards_review_orders($db,$card,$gateway($state)), "$state blocks new checkout");
}
rejected(fn()=>cards_review_orders($db,$card,fn()=>[]),'incomplete gateway response fails closed');
$review = cards_review_orders($db,$card,$gateway('empty'));
check(cards_order($db,32,4,false,32,$never,$review)[1]===$order,'dismissed checkout reuses original order');
cards_mark_payment_failed($db,$order,'pay_firstFailure');
rejected(fn()=>cards_order($db,32,4,false,32,$never,$review),'intervening failure invalidates review');
$review = cards_review_orders($db,$card,$gateway('failed'));
check(cards_order($db,32,4,false,32,$never,$review)[1]===$order,'failed attempt reuses order');
check($get("SELECT COUNT(*) FROM payments WHERE registration_id=32")===1,'one order after retries');
check(!$get("SELECT payment_date FROM member_cards WHERE id=32"),'no paid validity before capture');
$countCredits = fn()=>$get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON l.source_payment_id=p.id
    WHERE p.registration_id=32");
check(!$countCredits(),'no unpaid awards');
$paid = cards_review_orders($db,$card,$gateway('captured'));
check($paid['paid'] && !cards_pending_applications($db,4),'capture recovered after interruption');
check($get('SELECT status FROM members WHERE id=4')==='pending','recovery never approves account');
check($countCredits()===1
    && $get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON l.source_payment_id=p.id WHERE p.registration_id=32 AND l.recipient_type='vendor'")===1
    && $get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON l.source_payment_id=p.id WHERE p.registration_id=32 AND l.recipient_type='distributor'")===0,
    'Vendor-only commission credited once on recovered Vendor+Distributor registration');
check($get("SELECT COUNT(*) FROM audit_logs a JOIN payments p ON p.id=a.record_id
    WHERE p.registration_id=32 AND a.action='receipt_issued'")===1,'one receipt after recovery');
rejected(fn()=>cards_order($db,32,4,false,32,$never,$review),'late retry cannot reopen settled application');
