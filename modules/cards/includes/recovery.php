<?php
declare(strict_types=1);

require_once __DIR__.'/card_payments.php';

// No auth_user, member role grant or dashboard session. Bind to current credentials.
function cards_recovery_start(int $user, string $hash): void
{
    regenerate_session_safely();
    unset($_SESSION['_csrf_token']);
    unset($_SESSION['cards_orders'], $_SESSION['cards_checkout'], $_SESSION['cards_checkout_plan']);
    $_SESSION['cards_recovery'] = [$user, hash('sha256', $hash), time()+1800];
}

function cards_pending_applications(PDO $db, int $owner): array
{
    return cards_query($db, "SELECT c.id,c.registration_id,c.card_type,r.amount
        FROM members m JOIN member_registrations r ON r.member_id=m.id
        JOIN member_cards c ON c.registration_id=r.id AND c.member_id=m.id AND c.card_type=r.card_type
        WHERE m.user_id=? AND m.status='pending' AND r.status='pending'
        AND r.registration_type IN ('vendor','self') AND r.amount>0 AND c.card_type IN ('health','gold')
        AND c.payment_date IS NULL AND c.status='pending' ORDER BY c.id DESC", [$owner])->fetchAll(PDO::FETCH_ASSOC);
}

// Only after attempt_login verified the password, lockouts and member role.
function cards_try_recovery(PDO $db, string $identifier, string $password): bool
{
    if (is_logged_in()) {
        return false;
    }
    $accounts = cards_query($db, "SELECT u.id,u.password_hash FROM users u
        JOIN members m ON m.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id
        JOIN roles ro ON ro.id=ur.role_id AND ro.name='member' AND ro.is_active=1
        WHERE u.status='active' AND m.status='pending'
        AND (LOWER(u.email)=LOWER(?) OR u.mobile=? OR m.member_code=?) LIMIT 2",
        [$identifier,$identifier,$identifier])->fetchAll(PDO::FETCH_ASSOC);
    if (count($accounts)!==1 || !verify_user_password($password,$accounts[0]['password_hash'])) {
        return false;
    }
    $id = (int)$accounts[0]['id'];
    if (!cards_pending_applications($db,$id)) {
        return false;
    }
    cards_recovery_start($id,$accounts[0]['password_hash']);
    return true;
}

function cards_recovery_owner(PDO $db): int
{
    $session = $_SESSION['cards_recovery'] ?? null;
    if ($session && $session[2]>time() && !is_logged_in()) {
        $hash = cards_query($db, "SELECT u.password_hash FROM users u
            JOIN members m ON m.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id
            JOIN roles ro ON ro.id=ur.role_id AND ro.name='member' AND ro.is_active=1
            WHERE u.id=? AND u.status='active' AND m.status='pending'", [$session[0]])->fetchColumn();
        if ($hash && hash_equals($session[1],hash('sha256',$hash))) {
            return (int)$session[0];
        }
    }
    unset($_SESSION['cards_recovery'], $_SESSION['cards_orders']);
    cards_redirect('login.php');
}

function cards_recovery_paid(): never
{
    unset($_SESSION['cards_recovery'], $_SESSION['cards_orders'], $_SESSION['cards_checkout_plan']);
    cards_set_flash('success','Payment verified. Your application is awaiting administrator approval. Do not pay again.');
    cards_redirect('login.php');
}

// Read every known initial order. A dismissal, a local failure and a timeout are
// not proof that funds have not been captured. Never create an alternative order.
function cards_review_orders(PDO $db, array $card, callable $fetch): array
{
    $rows = cards_query($db, "SELECT id,gateway,gateway_order_id,amount,status,verification_status,
        gateway_transaction_id,refund_status,refunded_amount,member_id FROM payments
        WHERE registration_id=? AND NOT (gateway IN ('Cash-Vendor','vendor_cash')
                AND status='cancelled' AND verification_status='unverified' AND gateway_transaction_id IS NULL)
            ORDER BY id DESC", [$card['registration_id']])->fetchAll(PDO::FETCH_ASSOC);
    $wait = 'Your payment is being verified. Please check your payment status before trying again.';
    $result = ['status'=>'Pending Payment','order'=>null,'paid'=>false];
    $captured = [];
    $busy = false;
    foreach ($rows as $row) {
        $order = (string)$row['gateway_order_id'];
        if ($row['gateway']!=='Razorpay' || (int)$row['member_id']!==(int)$card['member_id']
            || !in_array($row['status'],['pending','failed','cancelled'],true)
            || $row['verification_status']==='verified' || $row['refund_status']!=='none'
            || $row['refunded_amount']!=='0.00' || $row['amount']!==$card['amount']
            || !preg_match('/^order_[a-zA-Z0-9]+$/D',$order)) {
            throw new DomainException('Payment needs review. Do not pay again. Please contact support.');
        }
        $info = $fetch('orders/'.$order);
        $list = $fetch('orders/'.$order.'/payments');
        if (($info['id']??null)!==$order || ($info['currency']??null)!=='INR'
            || ($info['amount']??null)!==$card['paise'] || !is_array($list['items']??null)
            || ($list['count']??null)!==count($list['items'])
            || ($info['attempts']??null)!==count($list['items'])) {
            throw new DomainException($wait);
        }
        $failed = false;
        foreach ($list['items'] as $attempt) {
            if (($attempt['order_id']??null)!==$order || ($attempt['currency']??null)!=='INR'
                || ($attempt['amount']??null)!==$card['paise']
                || !preg_match('/^pay_[a-zA-Z0-9]+$/D',$attempt['id']??'')) {
                throw new DomainException($wait);
            }
            if (($attempt['status']??null)==='captured') {
                $captured[] = [$order,$attempt['id']];
            } elseif (($attempt['status']??null)==='failed') {
                $failed = true;
            } else {
                $busy = true;
            }
        }
        if (!in_array($info['status']??null,['created','attempted'],true)
            || ($info['amount_paid']??null)!==0 || ($info['amount_due']??null)!==$card['paise']) {
            $busy = true;
        }
        if (!$result['order']) {
            $result['order'] = $row;
            $result['status'] = $failed || $row['status']==='failed' ? 'Payment failed'
                : ($row['status']==='cancelled' ? 'Payment cancelled' : 'Pending Payment');
        }
    }
    if (count($captured)===1) {
        [$order,$tx] = $captured[0];
        $settled = cards_settle($db,$fetch('payments/'.$tx),$order,$tx,true);
        cards_deliver_receipt($db,$settled);
        $result['paid'] = true;
    } elseif ($busy || $captured) {
        throw new DomainException($wait);
    }
    return $result;
}
