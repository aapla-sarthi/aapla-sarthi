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
require_once __DIR__.'/seed_commissions.php';
$db = cards_payment_db();
if (cards_query($db, 'SELECT DATABASE()')->fetchColumn() !== $testName ||
    cards_query($db, 'SELECT COUNT(*) FROM users')->fetchColumn()) {
    throw new RuntimeException('Use an empty cards_test database.');
}
$beforeRules = (int)$db->query("SELECT COUNT(*) FROM commission_rules WHERE transaction_type='member_registration'")->fetchColumn();
$seed = cards_seed_test_commissions($db, $testName);
check($seed['inserted'] === 2-$beforeRules && $seed['updated'] === 0, 'initialise missing membership rules only');
check(cards_seed_test_commissions($db, $testName) === ['inserted'=>0,'updated'=>0,'unchanged'=>2], 'repeat seed does not write');
foreach (['vendor'=>'20.00','distributor'=>'10.00'] as $role=>$rate) {
    check(cards_query($db,"SELECT commission_percent FROM commission_rules WHERE recipient_type=?
        AND transaction_type='member_registration' AND is_active=1 AND effective_from='2025-01-01'
        AND effective_to IS NULL",[$role])->fetchColumn()===$rate, "$role baseline in percentage points");
}
try {
    cards_seed_test_commissions($db,'aapla_sarthi');
    throw new LogicException('Unsafe target accepted');
} catch (RuntimeException $e) {
    check(!$db->inTransaction(), 'non-test target rejected before writes');
}
check(getCardPdfDownloadUrl(1)==='download_card.php?card_id=1' &&
    getPaymentRedirectUrl(1,2)==='payment.php?registration_id=1&card_id=2' &&
    getRenewalRedirectUrl(1)==='renew.php?card_id=1' &&
    triggerFreeAwarenessCardPdfAndEmail(0)===['queued'=>false,'pdf_path'=>null], 'handoff URLs and invalid awareness ID contract');
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES (1,'test','active')");
cards_query($db, "INSERT INTO distributors(id,distributor_code,name,mobile,approval_status,activation_status)
    VALUES(1,'D1','Test','0000000001','approved','active'),
          (2,'D2','Test','0000000011','approved','active')");
cards_query($db, "INSERT INTO vendors(id,vendor_code,business_name,contact_person,contact_number,address,pincode,
    distributor_id,approval_status,activation_status)
    VALUES(1,'V1','Test','Test','0000000002','Test','400001',1,'approved','active'),
          (2,'V2','Test','Test','0000000012','Test','400001',2,'approved','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,vendor_id,distributor_id,full_name,mobile,address,pincode)
    VALUES(1,1,'M1',NULL,NULL,'Test','0000000003','Test','400001')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
    VALUES(1,1,'vendor','health',50,1,1),(2,1,'vendor','gold',299,2,2)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(1,1,1,'health','H-1','one',NOW()),(2,2,1,'gold','G-1','two',NOW())");
$get = fn($sql, $args=[])=>cards_query($db, $sql, $args)->fetchColumn();
$create = fn($body)=>['id'=>'order_'.$body['receipt'], 'status'=>'created'] + $body;
rejected(fn()=>cards_purchase($db,1,2,false,1), 'another user denied');
rejected(fn()=>cards_purchase($db,1,1,false,2), 'registration mismatch denied');
rejected(fn()=>cards_check_signature('example','invalid','test'), 'invalid signature denied');
foreach ([1=>5000,2=>29900] as $id=>$amount) {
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
    if ($id === 2) {
        // A stale profile restored after order creation must not redirect Gold credits.
        cards_query($db, 'UPDATE members SET vendor_id=1, distributor_id=1 WHERE id=1');
    }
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
    check($get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.registration_id=? AND p.gateway_transaction_id=? AND l.source_type='payment'
        AND l.status='pending' AND l.recipient_type='vendor' AND l.vendor_id=?", [$id,$tx,$id])===1
        && $get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.registration_id=? AND l.recipient_type='distributor'", [$id])===0,
        "registration $id credits Vendor only on Vendor+Distributor registration (FUNC-02 Option B)");
    $credits = cards_query($db, "SELECT recipient_type,pending_amount FROM commission_ledger l
        JOIN payments p ON p.id=l.source_payment_id WHERE p.registration_id=? AND l.payment_status='pending'
        ORDER BY recipient_type", [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
    check(count($credits)===1 && $credits['vendor']===($id===1?'10.00':'59.80')
        && !isset($credits['distributor']), "correct Vendor-only outstanding credit for registration $id");
    check($get("SELECT COUNT(*) FROM payments WHERE registration_id=? AND verification_status='verified'", [$id])===1,
        'signed checkout and repeated capture reconcile');
    check((bool)$get("SELECT status='active' AND registration_date=payment_date AND activation_date=DATE(payment_date)
        AND expiry_date=DATE(activation_date+INTERVAL 1 YEAR-INTERVAL 1 DAY) FROM member_cards WHERE id=?", [$id]), "activation and expiry $id");
    check((bool)$get("SELECT status='successful' FROM member_registrations WHERE id=?", [$id]), 'registration paid');
}
check($get("SELECT GROUP_CONCAT(commission_amount ORDER BY commission_amount) FROM commission_ledger")
    === '10.00,59.80','exact Vendor-only commission amounts with no duplicates');
cards_refresh_status($db,1);
check($get("SELECT COUNT(*) FROM member_cards WHERE status='active'") === 2,'immediate activation');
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
    $remote = ['id'=>$tx,'order_id'=>$order,'amount'=>$id===1 ? 5000 : 29900]+$data;
    cards_settle($db,$remote,$order,$tx);
    cards_settle($db,$remote,$order,$tx);
    $offset = max(0,$days+1);
    check((bool)$get("SELECT old_expiry_date=CURDATE()+INTERVAL ? DAY
        AND new_expiry_date=CURDATE()+INTERVAL ? DAY+INTERVAL 1 YEAR-INTERVAL 1 DAY
        FROM card_renewals WHERE card_id=?", [$days,$offset,$id]), 'renewal history dates');
    check((bool)$get("SELECT status='active' AND expiry_date=CURDATE()+INTERVAL ? DAY+INTERVAL 1 YEAR-INTERVAL 1 DAY
        FROM member_cards WHERE id=?", [$offset,$id]),"renewal from offset $days");
}
check($get("SELECT COUNT(*) FROM commission_ledger") === 2, 'no renewal commission');
check($get("SELECT COUNT(*) FROM card_renewals WHERE renewal_status='successful'") === 2,'exactly two renewals');
check($get("SELECT COUNT(*) FROM payments WHERE verification_status='verified'") === 4,'four verified payments');
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(2,'test','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode)
    VALUES(2,2,'M2','Test','0000000004','Test','400001')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount)
    VALUES(3,2,'self','health',50)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(3,3,2,'health','H-3','three',NOW())");
cards_query($db, 'UPDATE members SET vendor_id=1, distributor_id=1 WHERE id=2');
[, $order] = cards_order($db,3,2,false,3,$create);
$remote = ['order_id'=>$order,'amount'=>5000,'id'=>'pay_1']+$data;
try {
    cards_settle($db,$remote,$order,'pay_1');
    throw new RuntimeException('Transaction reused');
} catch (DomainException $e) {
    check(!$db->inTransaction() &&
        $get("SELECT status FROM payments WHERE registration_id=3")==='pending','duplicate transaction rejected');
}
$remote['id'] = 'pay_3';
cards_settle($db,$remote,$order,'pay_3');
check($get('SELECT COUNT(*) FROM commission_ledger')===2,'no commission for self registration without referrals');

foreach ([4 => 'vendor', 5 => 'distributor'] as $id => $role) {
    cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(?,'test','active')", [$id]);
    cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,vendor_id,distributor_id)
        VALUES(?,?,?,'Example',?,'Test','400001',2,2)",
        [$id,$id,'M'.$id,'900000000'.$id]);
    cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
        VALUES(?,?,?,'health',50,?,?)", [$id,$id,$role==='vendor'?'vendor':'self',$role==='vendor'?1:null,$role==='distributor'?1:null]);
    cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
        VALUES(?,?,?,'health',?,?,NOW())", [$id,$id,$id,'H-'.$id,'token'.$id]);
    [, $order] = cards_order($db,$id,$id,false,$id,$create);
    cards_refresh_status($db);
    check($get("SELECT status FROM member_cards WHERE id=?", [$id])==='pending', 'abandoned order stays unpaid');
    $tx = 'pay_'.$id;
    cards_settle($db,['id'=>$tx,'order_id'=>$order,'amount'=>5000]+$data,$order,$tx);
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
check($sample['activation']==='2026-12-15 00:00:00' && $sample['expiry']==='2027-12-14','inclusive example');
check(paid_end('2028-02-29')==='2029-02-27','leap anniversary clamped before subtraction');
$dates = ['activation_date'=>$sample['activation'],'expiry_date'=>$sample['expiry'],'payment_date'=>'2026-12-15'];
check(paid_period($dates)==='15-12-2026 – 14-12-2027','card validity display');
foreach (['2026-12-14'=>'inactive','2026-12-15'=>'active','2027-12-14'=>'active','2027-12-15'=>'expired'] as $on=>$expected) {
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
// Immediate activation: 15 Dec 2026 expires 14 Dec 2027, so 25 Dec is a late renewal.
$late = paid_schedule('2026-12-15', ['2027-12-25']);
check($late['from']==='2027-12-25' && $late['expiry']==='2028-12-24', 'late renewal starts on renewal day');
check(paid_schedule('2027-01-14',['2027-12-25'])['expiry']==='2029-01-13','early renewal keeps remaining days');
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

// Exercise real order and settlement code with simulated captures only.
foreach ([
    10 => [5000, '10.00', '5.00'],
    11 => [10000, '20.00', '10.00'],
    12 => [15000, '30.00', '15.00'],
    13 => [20000, '40.00', '20.00'],
    14 => [29900, '59.80', '29.90'],
    18 => [29900, '59.80', '29.90'],
    19 => [29900, '59.80', '29.90'],
    15 => [12000, '24.00', '12.00'],
    17 => [20000, '40.00', '20.00'],
    16 => [5000, '6.18', '0.00'],
] as $id => [$paise, $vendorCredit, $distributorCredit]) {
    $colour = [14=>'navy',18=>'emerald',19=>'plum'][$id] ?? null;
    $type = $colour !== null || $id===17 ? 'gold' : 'health';
    // New shared seeds override website_settings via card_plans. Change only disposable fixtures.
    if (in_array($id,[15,17],true)) {
        $key = $id===15 ? 'basic_health' : 'gold';
        cards_query($db, "UPDATE card_plans SET price=? WHERE plan_key=?", [intdiv($paise,100),$key]);
        cards_query($db, "INSERT INTO website_settings(setting_key,setting_value)
            VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)", ['plan_price_'.$key,intdiv($paise,100)]);
    }
    if ($id === 16) {
        cards_query($db,"UPDATE card_plans SET price=IF(plan_key='gold',299,50) WHERE plan_key IN ('gold','basic_health')");
        cards_query($db,"UPDATE website_settings SET setting_value='299.00' WHERE setting_key='plan_price_gold'");
        cards_query($db, "UPDATE website_settings SET setting_value='50.00' WHERE setting_key='plan_price_basic_health'");
        cards_query($db, "INSERT INTO commission_rules
            (recipient_type,transaction_type,commission_percent,is_active,effective_from) VALUES
            ('vendor','member_registration',12.35,1,CURDATE()),
            ('vendor','member_registration',99.99,1,CURDATE()+INTERVAL 1 DAY),
            ('distributor','member_registration',0.00,1,CURDATE())");
    }
    cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(?,'test','active')", [$id]);
    cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,status)
        VALUES(?,?,?,'Test',?,'Test','400001','approved')", [$id,$id,'M'.$id,'99000000'.$id]);
    cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
        VALUES(?,?,'vendor',?,?,1,1)", [$id,$id,$type,intdiv($paise,100)]);
    cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
        VALUES(?,?,?,?,?,?,NOW())", [$id,$id,$id,$type,strtoupper($type[0]).'-'.$id,'test-'.$id]);
    [$purchase,$order] = cards_order($db,$id,$id,false,$id,$create);
    check($purchase['paise']===$paise && $purchase['amount']===$get(
        'SELECT amount FROM payments WHERE gateway_order_id=?',[$order]), "$paise paise order and stored fee");
    $tx = 'pay_fixture'.$id;
    $capture = ['id'=>$tx,'order_id'=>$order,'amount'=>$paise,'method'=>'upi','currency'=>'INR',
        'captured'=>true,'status'=>'captured','amount_refunded'=>0];
    if ($colour !== null) {
        $capture['style'] = $colour;
        check($purchase['plan_key']==='gold', "$colour uses the same Gold plan");
    }
    rejected(fn()=>cards_settle($db,['amount'=>$paise+1]+$capture,$order,$tx), 'one paisa mismatch rejected');
    check($get('SELECT status FROM payments WHERE gateway_order_id=?',[$order])==='pending', 'invalid capture stays pending');
    cards_mark_payment_failed($db,$order,'pay_failed'.$id);
    check($get("SELECT status FROM payments WHERE gateway_order_id=?",[$order])==='failed', 'failed attempt recorded');
    [, $retry] = cards_order($db,$id,$id,false,$id,$create);
    check($retry!==$order,'retry after failure creates a new order');
    $capture['order_id'] = $order = $retry;
    cards_query($db, "UPDATE payments SET status='cancelled' WHERE gateway_order_id=?",[$order]);
    rejected(fn()=>cards_settle($db,$capture,$order,$tx),'cancelled order denied');
    [, $order] = cards_order($db,$id,$id,false,$id,$create);
    $capture['order_id'] = $order;
    check(!$get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.registration_id=?",[$id]), 'no credit for failed, cancelled or pending attempts');
    if ($id === 12) {
        // Force failure on the Vendor credit to exercise rollback of payment + activation + ledger.
        $pid = $get('SELECT id FROM payments WHERE gateway_order_id=?',[$order]);
        cards_query($db,"INSERT INTO commission_ledger(recipient_type,vendor_id,source_type,source_payment_id,
            commission_percent,commissionable_amount,commission_amount,pending_amount)
            VALUES('vendor',1,'payment',?,20,150,30,30)",[$pid]);
        $collision = $db->lastInsertId();
        try {
            cards_settle($db,$capture,$order,$tx);
            throw new RuntimeException('Duplicate credit accepted');
        } catch (PDOException $e) {
            check(($e->errorInfo[1]??0)===1062 && !$db->inTransaction()
                && $get("SELECT status FROM payments WHERE id=?",[$pid])==='pending'
                && $get("SELECT status FROM member_cards WHERE id=?",[$id])==='pending'
                && !$get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND id<>?",[$pid,$collision]),
                'duplicate key rolls back payment, activation and credit');
        }
        cards_query($db,'DELETE FROM commission_ledger WHERE id=?',[$collision]);
    }
    cards_query($db,'UPDATE members SET vendor_id=2,distributor_id=2 WHERE id=?',[$id]);
    $body = json_encode(['event'=>'payment.captured','payload'=>['payment'=>['entity'=>$capture]]]);
    $key = random_bytes(32);
    foreach ([$id%2,1-$id%2,0,1] as $n => $webhook) {
        if ($webhook) {
            $event = cards_parse_webhook_event($body,hash_hmac('sha256',$body,$key),$key);
            $result = cards_settle($db,$capture,$event['order_id'],$event['payment_id']);
        } else {
            $message = $order.'|'.$tx;
            cards_check_signature($message,hash_hmac('sha256',$message,$key),$key);
            $result = cards_settle($db,$capture,$order,$tx);
        }
        check($result['status']===($n===0?'settled':'already_processed'), "$id verified delivery $n");
    }
    $credits = cards_query($db,"SELECT recipient_type,commission_amount FROM commission_ledger
        WHERE source_payment_id=? AND vendor_id=1
        AND pending_amount=commission_amount AND commission_rule_id IS NOT NULL",
        [$result['payment_id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    check($credits['vendor']===$vendorCredit && !isset($credits['distributor']) &&
        $get('SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=?',[$result['payment_id']])===1,
        "$paise paise: vendor $vendorCredit only (distributor excluded) once");
    check((bool)$get("SELECT status='active' AND DATE(activation_date)=DATE(payment_date)
        AND expiry_date=DATE(activation_date)+INTERVAL 1 YEAR-INTERVAL 1 DAY FROM member_cards WHERE id=?",[$id]),
        "$paise paise immediate activation and inclusive expiry");
    $beforeRenewals = $get('SELECT COUNT(*) FROM commission_ledger');
    foreach ([10,-10] as $days) {
        cards_query($db,'UPDATE member_cards SET expiry_date=CURDATE()+INTERVAL ? DAY WHERE id=?',[$days,$id]);
        cards_refresh_status($db,$id);
        [$renewal,$renewOrder] = cards_order($db,$id,$id,true,0,$create);
        $renewTx = 'pay_term'.$id.($days>0?'early':'late');
        $remote = ['id'=>$renewTx,'order_id'=>$renewOrder]+$capture;
        cards_settle($db,$remote,$renewOrder,$renewTx);
        check(cards_settle($db,$remote,$renewOrder,$renewTx)['status']==='already_processed', 'renewal replay ignored');
        check($renewal['paise']===$paise && $get("SELECT status='active'
            AND expiry_date=CURDATE()+INTERVAL ? DAY+INTERVAL 1 YEAR-INTERVAL 1 DAY
            FROM member_cards WHERE id=?",[max(0,$days+1),$id])
            && $get('SELECT COUNT(*) FROM commission_ledger')===$beforeRenewals,
            "$paise paise renewal at offset $days with no credit");
    }
}
check($free===cards_query($db,'SELECT * FROM health_awareness_registrations')->fetchAll(),'free awareness excluded from paid matrix');

$refundState = static fn(string $tx) => cards_query($db,
    'SELECT status,refunded_amount FROM payments WHERE gateway_transaction_id=?',[$tx])->fetch(PDO::FETCH_NUM);
cards_record_refund($db,'pay_fixture10','rfnd_first',2000,'pending');
check($refundState('pay_fixture10')===['successful','0.00'],'pending refund is not completed money');
cards_record_refund($db,'pay_fixture10','rfnd_first',2000);
cards_record_refund($db,'pay_fixture10','rfnd_first',2000);
cards_record_refund($db,'pay_fixture10','rfnd_first',2000,'pending');
check($refundState('pay_fixture10')===['partially_refunded','20.00'],'partial refund and replays');
rejected(fn()=>cards_record_refund($db,'pay_fixture11','rfnd_first',2000),'refund ID bound to original payment');
rejected(fn()=>cards_record_refund($db,'pay_fixture10','rfnd_first',1000),'changed refund amount rejected');
rejected(fn()=>cards_record_refund($db,'pay_fixture10','rfnd_excess',3001),'over-refund rolls back');
cards_record_refund($db,'pay_fixture10','rfnd_second',3000);
check($refundState('pay_fixture10')===['refunded','50.00'] &&
    $get('SELECT COUNT(*) FROM payment_refunds')===2,'two distinct partial refunds sum to full amount');
cards_record_refund($db,'pay_fixture11','rfnd_failed',1500,'failed');
check($refundState('pay_fixture11')===['successful','0.00'],'failed refund has no financial effect');
cards_record_refund($db,'pay_fixture11','rfnd_full',10000);
check($refundState('pay_fixture11')===['refunded','100.00'],'single full refund');

rejected(fn()=>cards_seed_test_commissions($db,$testName),'seed refuses overlapping Admin rates');
check($get("SELECT COUNT(*) FROM commission_rules WHERE transaction_type='member_registration'")===5,
    'seed conflict preserves Admin history');
check($get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
    WHERE p.gateway_transaction_id='pay_fixture10' AND l.vendor_id=1 AND l.commission_percent=20
    AND l.commission_amount=10")===1, 'Admin change and refund preserve original award');
check($get("SELECT COUNT(*) FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
    WHERE p.gateway='Razorpay-renewal' OR p.verification_status<>'verified'
    OR p.status IN ('pending','failed','cancelled')")===0,'no renewal or unsettled credits');
$db->beginTransaction();
try {
    cards_query($db,"UPDATE commission_rules SET is_active=0 WHERE transaction_type='member_registration'");
    foreach (['vendor'=>20.0,'distributor'=>10.0] as $role=>$percent) {
        $fallback = resolve_active_commission_rule($db,$role,'member_registration');
        check($fallback['rule_id']===null && $fallback['commission_percent']===$percent,"$role missing effective rule fallback");
    }
    try {
        cards_query($db,"INSERT INTO commission_rules(recipient_type,transaction_type,commission_percent,effective_from)
            VALUES('vendor','member_registration',101,'2020-01-01')");
        throw new LogicException('Invalid rate accepted');
    } catch (PDOException $e) {
        check(in_array($e->errorInfo[1],[3819,4025],true),'schema rejects percentages above 100');
    }
    cards_query($db,"UPDATE vendors SET distributor_id=2,activation_status='blocked' WHERE id=1");
    check($get("SELECT vendor_id FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.gateway_transaction_id='pay_fixture10' AND l.recipient_type='vendor'")===1
        && $get("SELECT distributor_id FROM commission_ledger l JOIN payments p ON p.id=l.source_payment_id
        WHERE p.gateway_transaction_id='pay_5' AND l.recipient_type='distributor'")===1,
        'vendor changes after settlement do not redirect history');
} finally {
    $db->rollBack();
}

// Special plans (resort_gold / beauty_gold) & cross-writer idempotency (FUNC-02 Option B):
require_once dirname(__DIR__, 2) . '/vendors/commission_helper.php';
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(23,'test','active'),(24,'test','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,status)
    VALUES(23,23,'M23','Test23','9900000023','Test','400001','approved'),
          (24,24,'M24','Test24','9900000024','Test','400001','approved')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
    VALUES(23,23,'vendor','gold',100,1,1),(24,24,'self','gold',100,NULL,1)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(23,23,23,'gold','G-RSRT-2026-0023','token23',NOW()),
          (24,24,24,'gold','G-BTYG-2026-0024','token24',NOW())");
[, $ordRsrt] = cards_order($db, 23, 23, false, 23, $create);
$setRsrt = cards_settle($db, ['id'=>'pay_rsrt23','order_id'=>$ordRsrt,'amount'=>10000]+$data, $ordRsrt, 'pay_rsrt23');
check($get("SELECT commission_amount FROM commission_ledger WHERE source_payment_id=? AND recipient_type='vendor'", [$setRsrt['payment_id']])==='10.00'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND recipient_type='distributor'", [$setRsrt['payment_id']])===0,
    'resort_gold with vendor credits Vendor 10% only and excludes Distributor');
$dupHelper = record_vendor_registration_commission($db, 23, 23);
check($dupHelper['success']===true && $dupHelper['created']===false
    && $get("SELECT COUNT(*) FROM commission_ledger cl LEFT JOIN payments p ON p.id=cl.source_payment_id
        WHERE cl.recipient_type='vendor' AND (cl.source_registration_id=23 OR p.registration_id=23)")===1,
    'cross-writer helper does not double-credit Vendor after payment settlement');
[, $ordBtyg] = cards_order($db, 24, 24, false, 24, $create);
$setBtyg = cards_settle($db, ['id'=>'pay_btyg24','order_id'=>$ordBtyg,'amount'=>10000]+$data, $ordBtyg, 'pay_btyg24');
check($get("SELECT commission_amount FROM commission_ledger WHERE source_payment_id=? AND recipient_type='distributor'", [$setBtyg['payment_id']])==='20.00'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND recipient_type='vendor'", [$setBtyg['payment_id']])===0,
    'beauty_gold direct Distributor referral without Vendor credits Distributor 20%');

// Additional FIND-01 special-plan combinations: resort_gold (Distributor-only) & beauty_gold (with Vendor)
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(25,'test','active'),(26,'test','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,status)
    VALUES(25,25,'M25','Test25','9900000025','Test','400001','approved'),
          (26,26,'M26','Test26','9900000026','Test','400001','approved')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
    VALUES(25,25,'self','gold',100,NULL,1),(26,26,'vendor','gold',100,1,1)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(25,25,25,'gold','G-RSRT-2026-0025','token25',NOW()),
          (26,26,26,'gold','G-BTYG-2026-0026','token26',NOW())");
[, $ordRsrtDist] = cards_order($db, 25, 25, false, 25, $create);
$setRsrtDist = cards_settle($db, ['id'=>'pay_rsrt25','order_id'=>$ordRsrtDist,'amount'=>10000]+$data, $ordRsrtDist, 'pay_rsrt25');
check($get("SELECT commission_amount FROM commission_ledger WHERE source_payment_id=? AND recipient_type='distributor'", [$setRsrtDist['payment_id']])==='20.00'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND recipient_type='vendor'", [$setRsrtDist['payment_id']])===0,
    'resort_gold direct Distributor referral without Vendor credits Distributor 20%');
[, $ordBtygVend] = cards_order($db, 26, 26, false, 26, $create);
$setBtygVend = cards_settle($db, ['id'=>'pay_btyg26','order_id'=>$ordBtygVend,'amount'=>10000]+$data, $ordBtygVend, 'pay_btyg26');
check($get("SELECT commission_amount FROM commission_ledger WHERE source_payment_id=? AND recipient_type='vendor'", [$setBtygVend['payment_id']])==='10.00'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND recipient_type='distributor'", [$setBtygVend['payment_id']])===0,
    'beauty_gold with Vendor credits Vendor 10% only and excludes Distributor');

// FIND-02: Cancelled commission handling & legitimate retry preservation
cards_query($db, "INSERT INTO users(id,password_hash,status) VALUES(27,'test','active'),(28,'test','active')");
cards_query($db, "INSERT INTO members(id,user_id,member_code,full_name,mobile,address,pincode,status)
    VALUES(27,27,'M27','Test27','9900000027','Test','400001','approved'),
          (28,28,'M28','Test28','9900000028','Test','400001','approved')");
cards_query($db, "INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id,distributor_id)
    VALUES(27,27,'vendor','health',50,1,1),(28,28,'vendor','health',50,1,1)");
cards_query($db, "INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(27,27,27,'health','H-27','token27',NOW()),
          (28,28,28,'health','H-28','token28',NOW())");
cards_query($db, "INSERT INTO payments(registration_id,member_id,gateway,gateway_order_id,gateway_transaction_id,amount,payment_method,status,verification_status)
    VALUES(27,27,'Razorpay','order_canc27','pay_canc27',50,'upi','failed','failed')");
$payCanc27Id = (int) $db->lastInsertId();
cards_query($db, "INSERT INTO commission_ledger(recipient_type,vendor_id,source_type,source_payment_id,commission_percent,commissionable_amount,commission_amount,status,payment_status,pending_amount)
    VALUES('vendor',1,'payment',?,20,50,10,'cancelled','cancelled',10)", [$payCanc27Id]);
[, $ordRetry27] = cards_order($db, 27, 27, false, 27, $create);
$setRetry27 = cards_settle($db, ['id'=>'pay_retry27','order_id'=>$ordRetry27,'amount'=>5000]+$data, $ordRetry27, 'pay_retry27');
check($get("SELECT status FROM commission_ledger WHERE source_payment_id=?", [$payCanc27Id])==='cancelled'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id=? AND recipient_type='vendor' AND status='pending'", [$setRetry27['payment_id']])===1,
    'cancelled commission on old failed payment preserved and new replacement payment succeeds');

cards_query($db, "UPDATE member_registrations SET status='successful' WHERE id=28");
cards_query($db, "INSERT INTO payments(registration_id,member_id,gateway,gateway_order_id,gateway_transaction_id,amount,payment_method,status,verification_status,payment_date,verification_date)
    VALUES(28,28,'Razorpay','order_ok28','pay_ok28',50,'upi','successful','verified',NOW(),NOW())");
$payOk28Id = (int) $db->lastInsertId();
cards_query($db, "INSERT INTO commission_ledger(recipient_type,vendor_id,source_type,source_registration_id,source_payment_id,commission_percent,commissionable_amount,commission_amount,status,payment_status,pending_amount)
    VALUES('vendor',1,'member_registration',28,?,20,50,10,'cancelled','cancelled',10)", [$payOk28Id]);
$cancHelperRes = record_vendor_registration_commission($db, 28, 28);
check($cancHelperRes['success']===false && $cancHelperRes['created']===false,
    'cancelled registration commission key does not falsely report active idempotent success');

cards_query($db,"INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id)
    VALUES(21,14,'vendor','health',50,1)");
cards_query($db,"INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
    VALUES(21,21,14,'health','H-21','token21',NOW())");
[, $order] = cards_order($db,21,14,false,21,$create);
cards_query($db,"INSERT INTO commission_ledger(recipient_type,vendor_id,source_type,source_registration_id,
    commission_percent,commissionable_amount,commission_amount,pending_amount)
    VALUES('vendor',1,'member_registration',21,20,50,10,10)");
$remote = ['id'=>'pay_conflict','order_id'=>$order,'amount'=>5000]+$data;
rejected(fn()=>cards_settle($db,$remote,$order,'pay_conflict'),'existing registration award requires reconciliation');
check($get("SELECT status FROM payments WHERE registration_id=21")==='pending'
    && $get("SELECT COUNT(*) FROM commission_ledger WHERE source_registration_id=21")===1,
    'external credit preserved and settlement rolled back');

$db->beginTransaction();
try {
    cards_query($db,"INSERT INTO member_registrations(id,member_id,registration_type,card_type,amount,vendor_id)
        VALUES(22,4,'health_awareness','gold',0,1)");
    cards_query($db,"INSERT INTO member_cards(id,registration_id,member_id,card_type,card_number,verification_token,registration_date)
        VALUES(22,22,4,'gold','G-22','token22',NOW())");
    rejected(fn()=>cards_purchase($db,22,4,false,22),'free awareness with a vendor excluded');
    cards_query($db,"UPDATE member_registrations SET registration_type='vendor' WHERE id=22");
    rejected(fn()=>cards_purchase($db,22,4,false,22),'zero-fee referral cannot enter settlement');
} finally {
    $db->rollBack();
}
