<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../includes/card_payments.php';
require_once __DIR__.'/../includes/razorpay.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function rejected(callable $action, string $message): void
{
    try {
        $action();
    } catch (DomainException $e) {
        check(true, $message);
        return;
    }
    throw new RuntimeException($message);
}

$testName = getenv('TEST_DB') ?: 'cards_test';
if (!preg_match('/^cards_test(?:_[0-9]+)?$/D', $testName)) {
    throw new RuntimeException('Use a disposable cards_test database.');
}
foreach (['DB_HOST'=>'127.0.0.1', 'DB_NAME'=>$testName, 'DB_PORT'=>getenv('TEST_PORT') ?: '3306',
    'DB_USERNAME'=>getenv('TEST_USER') ?: 'root', 'DB_PASSWORD'=>getenv('TEST_PASSWORD') ?: ''] as $key=>$value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/card_hooks.php';
$db = cards_payment_db();
if (cards_query($db, 'SELECT DATABASE()')->fetchColumn() !== $testName ||
    cards_query($db, 'SELECT COUNT(*) FROM users')->fetchColumn()) {
    throw new RuntimeException('Use an empty cards_test database.');
}
check(getCardPdfDownloadUrl(1)==='download_card.php?card_id=1' &&
    getPaymentRedirectUrl(1,2)==='payment.php?registration_id=1&card_id=2' &&
    getRenewalRedirectUrl(1)==='renew.php?card_id=1' &&
    triggerFreeAwarenessCardPdfAndEmail(0)===['queued'=>false,'pdf_path'=>null], 'handoff URLs and invalid awareness ID contract');
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES (1,'test','active')");
cards_query($db, "INSERT INTO distributors(id,distributor_code,name,mobile,approval_status,activation_status)
    VALUES(1,'D1','Test','0000000001','approved','active')");
cards_query($db, "INSERT INTO vendors(id,vendor_code,business_name,contact_person,contact_number,address,pincode,
    distributor_id,approval_status,activation_status)
    VALUES(1,'V1','Test','Test','0000000002','Test','400001',1,'approved','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,vendor_id,distributor_id,full_name,mobile,address,pincode)
    VALUES(1,1,'M1',1,1,'Test','0000000003','Test','400001')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount)
    VALUES(1,1,'vendor','health',120),(2,1,'vendor','gold',200)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(1,1,1,'health','H-1','one',NOW()),(2,2,1,'gold','G-1','two',NOW())");
$get = fn($sql, $args=[])=>cards_query($db, $sql, $args)->fetchColumn();
$create = fn($body)=>['id'=>'order_'.$body['receipt'], 'status'=>'created'] + $body;
rejected(fn()=>cards_purchase($db,1,2,false,1), 'another user denied');
rejected(fn()=>cards_purchase($db,1,1,false,2), 'registration mismatch denied');
rejected(fn()=>cards_check_signature('example','invalid','test'), 'invalid signature denied');
foreach ([1=>12000,2=>20000] as $id=>$amount) {
    rejected(fn()=>cards_capture_event('{}','invalid',random_bytes(32)), 'unsigned capture rejected');
    try {
        cards_order($db,$id,1,false,$id,fn($body)=>['status'=>'paid']+$create($body));
        throw new LogicException('Unexpected order status accepted');
    } catch (UnexpectedValueException $e) {
        check(!$db->inTransaction(), 'invalid order status rejected');
    }
    try {
        cards_order($db,$id,1,false,$id,fn()=>throw new RuntimeException('simulated timeout'));
        throw new LogicException('Expected timeout');
    } catch (RuntimeException $error) {
        check($error->getMessage()==='simulated timeout' && !$db->inTransaction() &&
            !$get('SELECT COUNT(*) FROM payments WHERE registration_id=?', [$id]), 'order timeout rolls back');
    }
    [, $order] = cards_order($db,$id,1,false,$id,$create);
    check(cards_order($db,$id,1,false,$id,$create)[1] === $order, 'reused pending order');
    $tx = 'pay_'.$id;
    $data = ['order_id'=>$order,'id'=>$tx,'amount'=>$amount,'currency'=>'INR','captured'=>true,
        'status'=>'captured','amount_refunded'=>0,'method'=>'upi'];
    foreach (['amount'=>1,'currency'=>'USD','captured'=>false,'amount_refunded'=>1,'refund_status'=>'partial','status'=>'failed','method'=>'','order_id'=>'wrong'] as $key=>$bad) {
        rejected(fn()=>cards_settle($db,[$key=>$bad]+$data,$order,$tx), "reject invalid $key");
    }
    check($get("SELECT status FROM payments WHERE registration_id=?", [$id])==='pending' &&
        !$get("SELECT payment_date FROM member_cards WHERE id=?", [$id]), 'unconfirmed remains unpaid');
    $secret = random_bytes(32);
    $message = $order.'|'.$tx;
    cards_check_signature($message,hash_hmac('sha256',$message,$secret),$secret);
    // Health returns through checkout first. Gold closes before the callback.
    if ($id === 1) {
        cards_settle($db,$data,$order,$tx);
    }
    $body = json_encode(['event'=>'payment.captured','payload'=>['payment'=>['entity'=>$data]]]);
    $signature = hash_hmac('sha256',$body,$secret);
    rejected(fn()=>cards_capture_event($body.' ', $signature, $secret), 'modified webhook body rejected');
    [$wo,$wt] = cards_capture_event($body, $signature, $secret);
    cards_settle($db,$data,$wo,$wt);
    check($get('SELECT status FROM member_registrations WHERE id=?', [$id])==='successful',
        "registration $id settled by capture or earlier callback");
    cards_settle($db,$data,$wo,$wt);
    cards_settle($db,$data,$order,$tx);
    $credits = cards_query($db, "SELECT recipient_type,pending_amount FROM commission_ledger l
        JOIN payments p ON p.id=l.source_payment_id WHERE p.registration_id=? AND l.payment_status='pending'
        ORDER BY recipient_type", [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
    check(count($credits)===2 && $credits['vendor']===($id===1?'24.00':'40.00')
        && $credits['distributor']===($id===1?'12.00':'20.00'), "correct outstanding credits for registration $id");
    check($get("SELECT COUNT(*) FROM payments WHERE registration_id=? AND verification_status='verified'", [$id])===1,
        'signed checkout and repeated capture reconcile');
    check((bool)$get("SELECT status='inactive' AND registration_date=payment_date AND activation_date=DATE(payment_date)+INTERVAL 30 DAY
        AND expiry_date=DATE(activation_date+INTERVAL 1 YEAR-INTERVAL 1 DAY) FROM member_cards WHERE id=?", [$id]), "activation and expiry $id");
    check((bool)$get("SELECT status='successful' FROM member_registrations WHERE id=?", [$id]), 'registration paid');
}
check($get("SELECT GROUP_CONCAT(commission_amount ORDER BY commission_amount) FROM commission_ledger")
    === '12.00,20.00,24.00,40.00','exact commission amounts with no duplicates');
cards_refresh_status($db,1);
check(!$get("SELECT COUNT(*) FROM member_cards WHERE status='active'"),'no early activation');
cards_query($db, "UPDATE member_cards SET activation_date=NOW()-INTERVAL 1 DAY");
cards_refresh_status($db);
check($get("SELECT COUNT(*) FROM member_cards WHERE status='active'") === 2,'automatic activation');
rejected(fn()=>cards_purchase($db,1,1,true,0),'too early to renew');
foreach ([1=>30,2=>-5] as $id=>$days) {
    cards_query($db, "UPDATE member_cards SET expiry_date=CURDATE()+INTERVAL ? DAY WHERE id=?", [$days,$id]);
    cards_refresh_status($db);
    check($get("SELECT status FROM member_cards WHERE id=?", [$id])===($days<0?'expired':'active'),'expiry refresh');
    [, $order] = cards_order($db,$id,1,true,0,$create);
    check(cards_order($db,$id,1,true,0,$create)[1] === $order,'renewal reuses pending order');
    $tx = 'pay_renew'.$id;
    $remote = ['id'=>$tx,'order_id'=>$order,'amount'=>$id===1 ? 12000 : 20000]+$data;
    cards_settle($db,$remote,$order,$tx);
    cards_settle($db,$remote,$order,$tx);
    $offset = max(0,$days+1);
    check((bool)$get("SELECT old_expiry_date=CURDATE()+INTERVAL ? DAY
        AND new_expiry_date=CURDATE()+INTERVAL ? DAY+INTERVAL 1 YEAR-INTERVAL 1 DAY
        FROM card_renewals WHERE card_id=?", [$days,$offset,$id]), 'renewal history dates');
    check((bool)$get("SELECT status='active' AND expiry_date=CURDATE()+INTERVAL ? DAY+INTERVAL 1 YEAR-INTERVAL 1 DAY
        FROM member_cards WHERE id=?", [$offset,$id]),"renewal from offset $days");
}
check($get("SELECT COUNT(*) FROM commission_ledger") === 4, 'no renewal commission');
check($get("SELECT COUNT(*) FROM card_renewals WHERE renewal_status='successful'") === 2,'exactly two renewals');
check($get("SELECT COUNT(*) FROM payments WHERE verification_status='verified'") === 4,'four verified payments');
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(2,'test','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode)
    VALUES(2,2,'M2','Test','0000000004','Test','400001')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount)
    VALUES(3,2,'self','health',120)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(3,3,2,'health','H-3','three',NOW())");
[, $order] = cards_order($db,3,2,false,3,$create);
$remote = ['order_id'=>$order,'amount'=>12000,'id'=>'pay_1']+$data;
try {
    cards_settle($db,$remote,$order,'pay_1');
    throw new RuntimeException('Transaction reused');
} catch (PDOException $e) {
    check($e->getCode()==='23000' && !$db->inTransaction() &&
        $get("SELECT status FROM payments WHERE registration_id=3")==='pending','duplicate transaction rolls back');
}
$remote['id'] = 'pay_3';
cards_settle($db,$remote,$order,'pay_3');
check($get('SELECT COUNT(*) FROM commission_ledger')===4,'no commission for self registration without referrals');

foreach ([4 => 'vendor', 5 => 'distributor'] as $id => $role) {
    cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(?,'test','active')", [$id]);
    cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,vendor_id,distributor_id)
        VALUES(?,?,?,'Example',?,'Test','400001',?,?)",
        [$id,$id,'M'.$id,'900000000'.$id,$id===4?1:null,$id===5?1:null]);
    cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount)
        VALUES(?,?,'self','health',120)", [$id,$id]);
    cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
        VALUES(?,?,?,'health',?,?,NOW())", [$id,$id,$id,'H-'.$id,'token'.$id]);
    [, $order] = cards_order($db,$id,$id,false,$id,$create);
    cards_refresh_status($db);
    check($get("SELECT status FROM member_cards WHERE id=?", [$id])==='pending', 'abandoned order stays unpaid');
    $tx = 'pay_'.$id;
    cards_settle($db,['id'=>$tx,'order_id'=>$order,'amount'=>12000]+$data,$order,$tx);
    $rows = cards_query($db, "SELECT recipient_type FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.registration_id=? AND l.payment_status='pending' AND l.pending_amount=l.commission_amount",
        [$id])->fetchAll(PDO::FETCH_COLUMN);
    check($rows===[$role], "$role only");
}
cards_query($db, "UPDATE member_cards SET status=IF(id=4,'blocked','cancelled'), expiry_date=CURDATE()-INTERVAL 1 DAY
    WHERE id IN (4,5)");
cards_refresh_status($db);
foreach ([4=>'blocked',5=>'cancelled'] as $id=>$status) {
    check($get("SELECT status FROM member_cards WHERE id=?", [$id])===$status, "$status protected");
    rejected(fn()=>cards_purchase($db,$id,$id,true,0),"$status renewal denied");
}
check(!$get("SELECT COUNT(*) FROM member_cards c JOIN member_registrations r ON c.registration_id=r.id
    WHERE c.id IN (1,2,3) AND c.expiry_date<>r.expiry_date"), 'synchronized expiry');

require_once __DIR__.'/../migrate_paid_dates.php';
$sample = paid_schedule('2026-12-15 12:15:12');
check($sample['activation']==='2027-01-14 00:00:00' && $sample['expiry']==='2028-01-13','inclusive example');
check(paid_end('2028-02-29')==='2029-02-27','leap anniversary clamped before subtraction');
$dates = ['activation_date'=>$sample['activation'],'expiry_date'=>$sample['expiry'],'payment_date'=>'2026-12-15'];
check(paid_period($dates)==='14-01-2027 – 13-01-2028','card validity display');
foreach (['2027-01-13'=>'inactive','2027-01-14'=>'active','2028-01-13'=>'active','2028-01-14'=>'expired'] as $on=>$expected) {
    check(paid_state($dates,$on)===$expected,"boundary $on");
}
$log = static function(string $message): void {};
// Align the synthetic renewal fixtures with historical registration times.
foreach ([1=>30,2=>-5] as $id=>$offset) {
    $start = $get("SELECT DATE_SUB(DATE_SUB(CURDATE()+INTERVAL ? DAY, INTERVAL 1 YEAR), INTERVAL 30 DAY)",[$offset]);
    cards_query($db,"UPDATE payments SET payment_date=? WHERE registration_id=? AND gateway='Razorpay'",[$start,$id]);
    cards_query($db,"UPDATE member_cards SET payment_date=?,registration_date=?-INTERVAL 2 DAY WHERE id=?",[$start,$start,$id]);
}
cards_query($db, "INSERT INTO health_awareness_registrations(survey_code,full_name,mobile,card_pdf_path)
    VALUES ('FREE-01','Free test','0000000009','free-test.pdf')");
$free = cards_query($db,'SELECT * FROM health_awareness_registrations')->fetchAll();
$history = cards_query($db,'SELECT * FROM card_renewals ORDER BY id')->fetchAll();
$prior = cards_query($db,'SELECT * FROM member_cards ORDER BY id')->fetchAll();
check(paid_backfill($db,false,$log)['changed']>=2 && $prior===cards_query($db,'SELECT * FROM member_cards ORDER BY id')->fetchAll(),'preview is read only');
check(paid_backfill($db,true,$log)['review']===0,'backfill recognizes both tiers');
check(paid_backfill($db,true,$log)['changed']===0,'second run is a no-op');
check($get("SELECT COUNT(*) FROM member_cards c JOIN member_registrations r ON r.id=c.registration_id
    WHERE c.registration_date=c.payment_date AND r.registration_date=c.payment_date AND r.expiry_date=c.expiry_date")===5,'synchronized after late payments');
check($history===cards_query($db,'SELECT * FROM card_renewals ORDER BY id')->fetchAll(),'history preserved');
check($get("SELECT expiry_date=CURDATE()+INTERVAL 1 YEAR-INTERVAL 1 DAY FROM member_cards WHERE id=2")==1,'expired renewal replay');
check($get("SELECT COUNT(*) FROM member_cards WHERE status IN ('blocked','cancelled')")===2,'backfill preserves restrictions');

check($free===cards_query($db,'SELECT * FROM health_awareness_registrations')->fetchAll(),'free records unchanged');
$cycles = paid_schedule('2026-12-15 09:00:00', ['2027-12-29 12:00:00','2029-02-01 08:00:00']);
check($cycles['from']==='2029-02-01' && $cycles['expiry']==='2030-01-31','multiple renewals with a lapse');
check(paid_schedule('2026-12-15',['2027-12-25'])['expiry']==='2029-01-13','early renewal keeps remaining days');
cards_query($db,"UPDATE payments SET verification_status='unverified' WHERE registration_id=3");
check(paid_backfill($db,false,$log)['review']===1,'missing verified source flagged for review');
cards_query($db,"UPDATE payments SET verification_status='verified' WHERE registration_id=3");

// A verified payment must cover the registration being migrated.
cards_query($db, "UPDATE member_registrations SET amount=200 WHERE id=3");
cards_query($db, "UPDATE member_cards SET expiry_date=DATE_SUB(expiry_date, INTERVAL 1 DAY) WHERE id=3");
$beforeMismatch = $get("SELECT expiry_date FROM member_cards WHERE id=3");
check(paid_backfill($db,false,$log)['review']===1, 'preview flags a mismatched initial payment amount');
$mismatch = paid_backfill($db,true,$log);
check($mismatch['review']===1 && $mismatch['changed']===0 &&
    $get("SELECT expiry_date FROM member_cards WHERE id=3")===$beforeMismatch, 'mismatched payment cannot change card dates');
