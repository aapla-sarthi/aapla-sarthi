<?php
declare(strict_types=1);

require_once __DIR__.'/render.php';

function cards_receipt_number(int $payment): string
{
    return sprintf('AS-M-%09d', $payment);
}

// Called once while holding the payment lock, before commit. No contact or gateway secrets.
function cards_issue_receipt(PDO $db, int $payment, array $card, bool $renew): void
{
    $term = cards_query($db, 'SELECT c.activation_date,c.expiry_date,p.payment_date
        FROM member_cards c JOIN payments p ON p.registration_id=c.registration_id
        WHERE c.id=? AND p.id=?', [$card['id'],$payment])->fetch(PDO::FETCH_ASSOC);
    $snapshot = [
        'receipt' => cards_receipt_number($payment),
        'plan' => $card['plan_name'],
        'amount' => $card['amount'],
        'from' => $renew ? paid_next_start($card['expiry_date'], $term['payment_date']) : $term['activation_date'],
        'until' => $term['expiry_date'],
    ];
    cards_query($db, "INSERT INTO audit_logs (module,action,record_id,new_values)
        VALUES ('cards','receipt_issued',?,?)", [(string)$payment,json_encode($snapshot, JSON_THROW_ON_ERROR)]);
}

function cards_receiptable(array $p): bool
{
    return $p['verification_status'] === 'verified' && $p['amount'] > 0 && !empty($p['payment_date'])
        && !empty($p['gateway_transaction_id']) && in_array($p['gateway'], ['Razorpay','Razorpay-renewal','vendor_cash','Cash-Vendor'], true)
        && in_array($p['status'], ['successful','refunded','partially_refunded'], true);
}

function cards_receipt(PDO $db, int $payment, int $user): ?array
{
    $plan = cards_table_has_column($db,'member_registrations','plan_key') ? ',r.plan_key' : '';
    $row = cards_query($db, "SELECT p.id,p.amount,p.status,p.payment_date,p.gateway,p.payment_method,
        p.verification_status,p.gateway_transaction_id,p.refunded_amount,p.refund_status,
        m.full_name,m.member_code,u.email,c.id AS card_id,c.card_number,c.card_type,c.activation_date,
        r.amount AS original_amount $plan
        FROM payments p JOIN members m ON m.id=p.member_id JOIN users u ON u.id=m.user_id
        JOIN member_registrations r ON r.id=p.registration_id AND r.member_id=m.id
        JOIN member_cards c ON c.registration_id=r.id AND c.member_id=m.id AND c.card_type=r.card_type
        WHERE p.id=? AND u.id=? AND r.registration_type<>'health_awareness' AND r.card_type IN ('health','gold')",
        [$payment,$user])->fetch(PDO::FETCH_ASSOC);
    if (!$row || !cards_receiptable($row)) {
        return null;
    }
    $renew = $row['gateway'] === 'Razorpay-renewal';
    $row['purpose'] = $renew ? 'Renewal' : 'Registration';
    $row['receipt'] = cards_receipt_number($payment);
    $snapshot = cards_query($db, "SELECT new_values FROM audit_logs WHERE module='cards'
        AND action='receipt_issued' AND record_id=? ORDER BY id LIMIT 1", [(string)$payment])->fetchColumn();
    if ($snapshot) {
        $row += json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
    } else {
        // Historical payments have no receipt snapshot. Do not substitute today's price or latest expiry.
        $row['plan'] = ucfirst($row['card_type']).' (legacy)';
        foreach (cards_default_plans() as $key=>$item) {
            if ($item['card_type'] === $row['card_type'] && (!empty($row['plan_key'])
                ? $key === $row['plan_key'] : number_format($item['price'],2,'.','') === $row['original_amount'])) {
                $row['plan'] = $item['full_name'];
                break;
            }
        }
        if ($renew) {
            $terms = cards_query($db, "SELECT old_expiry_date,new_expiry_date,renewed_at FROM card_renewals
                WHERE card_id=? AND renewal_status='successful' AND DATE(renewed_at)=DATE(?)",
                [$row['card_id'],$row['payment_date']])->fetchAll(PDO::FETCH_ASSOC);
            if (count($terms) === 1 && $terms[0]['old_expiry_date']) {
                $row['from'] = paid_next_start($terms[0]['old_expiry_date'],$terms[0]['renewed_at']);
                $row['until'] = $terms[0]['new_expiry_date'];
            }
        } elseif ($row['activation_date']) {
            $row['from'] = $row['activation_date'];
            $row['until'] = paid_end($row['from']);
        }
    }
    $row['refunds'] = cards_query($db, 'SELECT gateway_refund_id,amount,status,processed_at FROM payment_refunds
        WHERE payment_id=? ORDER BY id', [$payment])->fetchAll(PDO::FETCH_ASSOC);
    return $row;
}

function cards_receipt_html(array $r): string
{
    $fields = [
        'Member' => $r['full_name'], 'Member ID' => $r['member_code'], 'Card number' => $r['card_number'],
        'Membership' => ucfirst($r['card_type']).' · '.$r['plan'], 'Payment type' => $r['purpose'],
        'Paid on (IST)' => date('d-m-Y H:i:s', strtotime($r['payment_date'])),
        'Method' => strtoupper($r['payment_method'] ?: 'Razorpay'),
        (in_array($r['gateway'], ['vendor_cash', 'Cash-Vendor'], true) ? 'Cash reference' : 'Razorpay reference') => $r['gateway_transaction_id'],
        'Transaction' => ucfirst(str_replace('_',' ',$r['status'])).' · Verified',
        'Validity purchased' => isset($r['from'],$r['until']) ? paid_date($r['from']).' – '.paid_date($r['until']) : 'Confirm with support',
    ];
    if ($r['refund_status'] !== 'none' || $r['refunds']) {
        $fields['Refunds'] = ucfirst($r['refund_status']).' · ₹'.$r['refunded_amount'].' completed';
    }
    foreach ($r['refunds'] as $i=>$refund) {
        $fields['Refund '.($i+1)] = trim(implode(' ', [$refund['gateway_refund_id'], '₹'.$refund['amount'],
            $refund['status'], $refund['processed_at']]));
    }
    ob_start();
    ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Payment receipt <?= e($r['receipt']) ?></title>
<style>
@page{size:A4;margin:16mm}body{font:16px/1.5 Arial,sans-serif;color:#162d52;margin:5% auto;padding:0 5%;max-width:660px}
header{color:#193e87;font-weight:bold;border-bottom:4px solid #edbc23;padding-bottom:12px}
h1{font-size:26px}p{color:#146454;font-size:21px;font-weight:bold}
dl div{display:flex;gap:12px;border-bottom:1px solid #dae2ef;padding:9px 0;break-inside:avoid}
dt{width:35%;color:#455d79}dd{margin:0;flex:1;overflow-wrap:anywhere}nav{display:flex;flex-wrap:wrap;gap:14px;margin-top:30px}
button,a{font:inherit;color:#183f84;text-decoration:underline;cursor:pointer;background:none;border:0;padding:0}
@media print{nav{display:none}body{margin:0;padding:0}}
</style></head><body>
<header>AAPLA SARTHI · Aapla Suvidha</header>
<h1>Payment receipt</h1><?= e($r['receipt']) ?>
<p>Amount paid &nbsp; ₹<?= e($r['amount']) ?></p>
<dl><?php foreach ($fields as $label=>$value): ?>
<div><dt><?= e($label) ?></dt><dd><?= e((string)$value) ?></dd></div>
<?php endforeach; ?></dl>
<small>Payment acknowledgement only. For help contact support.aaplasarthi@gmail.com</small>
<nav><button onclick="window.print()">Print Receipt</button>
<a href="?payment_id=<?= (int)$r['id'] ?>&amp;pdf=1">Download PDF</a><a href="dashboard.php">Dashboard</a></nav>
</body></html>
    <?php
    return ob_get_clean();
}

// Both HTTP entry points call this after commit. Replayed callbacks cannot enqueue another send.
function cards_deliver_receipt(PDO $db, array $result): void
{
    if ($result['status'] !== 'settled') {
        return;
    }
    $path = null;
    try {
        require_once __DIR__.'/card_mailer.php';
        if (!is_mail_configured()) {
            return;
        }
        $id = (int)$result['payment_id'];
        $user = (int)cards_query($db, 'SELECT m.user_id FROM payments p JOIN members m ON m.id=p.member_id
            WHERE p.id=?', [$id])->fetchColumn();
        $r = cards_receipt($db,$id,$user);
        if (!$r || !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $bytes = cards_render('pdf', cards_receipt_html($r));
        $path = tempnam(sys_get_temp_dir(), 'asr');
        if (!$path || file_put_contents($path,$bytes) !== strlen($bytes)
            || !cards_send_smtp_email_with_pdf($r['email'],$r['full_name'],'Aapla Sarthi receipt '.$r['receipt'],
                'Your verified membership payment receipt is attached. View current refund details in your dashboard.',
                $path,$r['receipt'].'.pdf','membership_receipt',$user)) {
            error_log('[Cards] Receipt delivery failed');
        }
    } catch (Throwable $e) {
        error_log('[Cards] Receipt delivery unavailable');
    } finally {
        if ($path && is_file($path)) {
            unlink($path);
        }
    }
}
