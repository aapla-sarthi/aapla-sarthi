<?php
declare(strict_types=1);
if (!isset($renew)) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/card_payments.php';
require_once __DIR__.'/razorpay.php';

header('Cache-Control: no-store');
$id = (int)filter_input(INPUT_GET, 'card_id', FILTER_VALIDATE_INT);
$reg = (int)filter_input(INPUT_GET, 'registration_id', FILTER_VALIDATE_INT);
require_once __DIR__.'/recovery.php';
$db = cards_payment_db();
$restricted = !$renew && current_user_role() !== 'member';
if ($restricted) {
    $owner = cards_recovery_owner($db);
} else {
    require_role(['member'], 'login.php');
    $owner = (int)current_user_id();
}
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    require_valid_csrf();
}
$error = $order = $review = null;
$paymentStatus = 'Pending Payment';
$isCashPending = false;
$vendorInfo = $pendingCashRef = null;
$selectCash = $post && ($_POST['payment_option'] ?? '') === 'cash';
$check = !$renew && $post && ($_POST['action'] ?? '') === 'check';
$switchOnline = !$renew && $post && ($_POST['action'] ?? '') === 'switch_online';
try {
    if ($selectCash && ($renew || $switchOnline || $check)) {
        throw new DomainException('Invalid cash payment request.');
    }
    if (!$renew) {
        $state = cards_query($db, "SELECT r.status FROM member_cards c JOIN member_registrations r
            ON r.id=c.registration_id AND r.member_id=c.member_id JOIN members m ON m.id=c.member_id
            WHERE c.id=? AND r.id=? AND m.user_id=? AND r.amount>0 AND c.card_type IN ('health','gold')",
            [$id,$reg,$owner])->fetchColumn();
        if ($state === 'successful') {
            if ($restricted) {
                cards_recovery_paid();
            }
            cards_redirect('dashboard.php');
        }
        $card = cards_purchase($db,$id,$owner,false,$reg);
        if ($selectCash || $switchOnline) {
            $db->beginTransaction();
            try {
                $card = cards_purchase($db,$id,$owner,false,$reg,true);
                if ($switchOnline) {
                    $changed = cards_query($db, "UPDATE payments SET status='cancelled'
                        WHERE registration_id=? AND member_id=? AND gateway IN ('Cash-Vendor','vendor_cash')
                        AND status='pending' AND verification_status='unverified' AND gateway_transaction_id IS NULL",
                        [$reg,$card['member_id']]);
                    if ($changed->rowCount() !== 1) {
                        throw new DomainException('Payment status changed. Check payment status again.');
                    }
                } else {
                    $vendor = cards_query($db, "SELECT id FROM vendors WHERE id=? AND approval_status='approved'
                        AND activation_status='active' FOR UPDATE", [$card['vendor_id']])->fetchColumn();
                    if (!$vendor) {
                        throw new DomainException('Cash payment requires an active authorised vendor.');
                    }
                    $existing = cards_query($db, "SELECT gateway FROM payments WHERE registration_id=?
                        ORDER BY id DESC LIMIT 1 FOR UPDATE", [$reg])->fetchColumn();
                    if (!$existing) {
                        $ref = 'CASH-' . (($card['registration_reference'] ?? '') ?: $reg.'-'.bin2hex(random_bytes(4)));
                        cards_query($db, "INSERT INTO payments
                            (registration_id,member_id,gateway,gateway_order_id,amount,payment_method,status,verification_status)
                            VALUES (?,?,'Cash-Vendor',?,?,'cash','pending','unverified')",
                            [$reg,$card['member_id'],$ref,$card['amount']]);
                    } elseif (!in_array($existing,['Cash-Vendor','vendor_cash'],true)) {
                        throw new DomainException('An online order exists. Check payment status before retrying.');
                    }
                }
                $db->commit();
            } catch (Throwable $exception) {
                if ($db->inTransaction()) $db->rollBack();
                throw $exception;
            }
        }
        $lastRow = cards_query($db,"SELECT gateway,gateway_order_id,status,verification_status FROM payments
            WHERE registration_id=? AND member_id=? ORDER BY id DESC LIMIT 1",[$reg,$card['member_id']])->fetch(PDO::FETCH_ASSOC);
        $isCashPending = $lastRow && in_array($lastRow['gateway'],['Cash-Vendor','vendor_cash'],true)
            && $lastRow['status']==='pending' && $lastRow['verification_status']==='unverified';
        if ($isCashPending) {
            $pendingCashRef = $lastRow['gateway_order_id'];
        }
        if ($post && !$isCashPending) {
            $review = cards_review_orders($db,$card,'cards_api');
            if ($review['paid']) {
                if ($restricted) {
                    cards_recovery_paid();
                }
                cards_redirect('dashboard.php');
            }
            $paymentStatus = $review['status'];
        } elseif ($isCashPending) {
            $paymentStatus = 'Cash Payment Pending Verification';
        } else {
            $last = is_array($lastRow) ? ($lastRow['status'] ?? '') : '';
            $paymentStatus = match ($last) {
                'failed'=>'Payment failed', 'cancelled'=>'Payment cancelled',
                default=>'Pending Payment'
            };
        }
    }
    if ($post && !$check && !$selectCash && !$isCashPending) {
        $checkoutKey = cards_key('KEY_ID');
        cards_key('KEY_SECRET');
        [$card,$order] = cards_order($db,$id,$owner,$renew,$reg,fn($data)=>cards_api('orders',$data),$review);
        $_SESSION['cards_orders'][$order] = $restricted ? $_SESSION['cards_recovery'][2] : time()+3600;
    } elseif ($renew) {
        $card = cards_purchase($db,$id,$owner,true,$reg);
    }

    if (!empty($card['vendor_id']) && !$renew) {
        $vRow = cards_query($db, 'SELECT vendor_code, business_name FROM vendors WHERE id=? LIMIT 1', [$card['vendor_id']])->fetch(PDO::FETCH_ASSOC);
        $vendorInfo = $vRow ?: null;

    }
} catch (DomainException $e) {
    http_response_code(409);
    $error = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(503);
    error_log('[Cards Checkout] '.($e instanceof PDOException ? 'Database error, SQLSTATE '.$e->getCode()
        : 'Order preparation failed ('.get_class($e).')'));
    $error = 'Checkout is unavailable. If debited, do not pay again. Check with support before retrying.';
}
$basePath = '../../';
$activeNav = 'cards';
require_once __DIR__ . '/card_language.php';
$pageTitle = cards_text($renew ? 'Renew card' : 'Complete payment');
require __DIR__.'/../../../includes/header.php';
?>
<style>
.card-summary {max-width:34rem;margin:clamp(1rem,5vw,3rem) auto;padding:clamp(1rem,5vw,2rem);
    background:#fff;border:1px solid #dbe4f2;border-top:5px solid #173A8A;border-radius:16px;
    display:grid;gap:1rem;overflow-wrap:anywhere;color:#173A8A}
.card-summary dl {background:#f1f5ff;padding:1rem;border-radius:12px;display:grid;
    grid-template-columns:1fr minmax(0,1fr);gap:.6rem}
.card-summary dd {text-align:right;font-weight:bold;margin:0}
.card-summary button {background:#FFDF00;color:#173A8A;width:100%;white-space:normal}
.card-summary button:disabled {opacity:.65;cursor:wait}
.card-summary p {margin:0}
.as-checkout-container .card-summary .recovery-exit button {background:transparent!important;border:none!important;text-decoration:underline}
.as-checkout-container .card-summary button.recovery-check {background:white!important;border:1px solid #173a8a!important}
@media(max-width:480px){
    .as-checkout-container .card-summary {padding:16px!important;gap:12px}
    .as-checkout-container .card-summary dl {padding:12px!important;grid-template-columns:38% 1fr;font-size:14px}
}
</style>
<section class="card-summary">
    <h1 style="color:#173a8a"><?= e($pageTitle) ?></h1>
    <?php if ($error): ?>
        <p role="alert"><?= cards_label($error) ?></p>
        <?php if ($post): ?><a href="<?= e($renew ? 'renew.php?card_id='.$id :
            'payment.php?registration_id='.$reg.'&card_id='.$id) ?>"><?= cards_label('Review order') ?></a><?php endif; ?>
    <?php else: ?>
        <?php if (!$renew): ?>
            <strong role="status"><?= e($paymentStatus) ?></strong>
            <p>Your registration is incomplete. Your details are saved. We’ll check payment status before opening checkout.</p>
        <?php endif; ?>
        <h2><?= cards_label('Order summary') ?></h2>
        <dl>
            <dt><?= cards_label('Selected Plan') ?></dt><dd><?= cards_label((string) ($card['plan_name'] ?? ucfirst($card['card_type']) . ' Card')) ?></dd>
            <?php if (!empty($card['registration_reference'])): ?>
                <dt><?= cards_label('Registration Ref') ?></dt><dd><?= e((string) $card['registration_reference']) ?></dd>
            <?php endif; ?>
            <dt><?= cards_label('Card Number') ?></dt><dd><?= e($card['card_number']) ?></dd>
            <dt><?= cards_label('Eligible Categories') ?></dt><dd><?= e(implode(', ', array_map('cards_text', (array) ($card['plan_categories'] ?? ['Authorised Partners'])))) ?></dd>
            <dt><?= cards_label('Validity') ?></dt><dd><?= (int) ($card['validity_days'] ?? 365) ?> <?= cards_label('Days (Unlimited Usage)') ?></dd>
            <?php if ($renew): ?>
                <dt><?= cards_label('Current Expiry') ?></dt><dd><?= e(date('d M Y', strtotime($card['expiry_date']))) ?></dd>
            <?php endif; ?>
            <dt><?= cards_label('Final Payable Amount') ?></dt><dd>₹<?= e($card['amount']) ?></dd>
        </dl>
        <p><?= cards_label($renew ? 'Your next 365-day validity starts the day after current expiry, or today if already expired.' :
            'Payment verification starts your card term. Member access requires approval. Not an insurance card.') ?></p>
        <?php if ($isCashPending): ?>
            <div class="as-alert as-alert-warning" role="status">
                <strong><?= cards_label('Cash Payment To Vendor — Pending Verification') ?></strong><br>
                <?= cards_label('Your registration draft is saved, but your membership card is NOT active yet. Please pay ₹') . e($card['amount']) . ' ' . cards_label('to your authorised vendor. Activation happens only after vendor/admin verification.') ?>
                <?php if ($vendorInfo): ?>
                    <strong><?= e($vendorInfo['business_name']) ?></strong> (<?= e($vendorInfo['vendor_code']) ?>)
                <?php endif; ?>
                <?= cards_label('Ref:') ?> <code><?= e($pendingCashRef) ?></code>
            </div>
            <form method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="switch_online">
                <button class="btn btn-primary"><?= cards_label('Switch to Online Payment · ₹') ?><?= e($card['amount']) ?></button>
            </form>
        <?php elseif (!$order): ?>
            <form method="POST" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='<?= cards_label('Preparing checkout…') ?>'">
                <?= csrf_input() ?>
                <button class="btn btn-primary"><?= $renew ? cards_label('Continue to payment · ₹') : ($paymentStatus==='Pending Payment' ? 'Continue Payment · ₹' : 'Retry Payment · ₹') ?><?= e($card['amount']) ?></button>
            </form>
            <?php if (!$renew && $vendorInfo !== null && !$lastRow): ?>
                <form method="POST">
                    <?= csrf_input() ?>
                    <input type="hidden" name="payment_option" value="cash">
                    <button type="submit" style="background:#eef4ff;color:#173A8A;border:1.5px solid #173A8A;">
                        <?= cards_label('Or Pay Cash to Vendor in Person') ?> (<?= e((string) $vendorInfo['vendor_code']) ?>)
                    </button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <form method="POST" action="verify_payment.php" id="verification">
                <?= csrf_input() ?>
                <?php foreach (['razorpay_payment_id','razorpay_order_id','razorpay_signature'] as $field): ?>
                    <input type="hidden" name="<?= e($field) ?>">
                <?php endforeach; ?>
                <button class="btn btn-primary" type="button" id="pay" disabled><?= cards_label('Pay Now · ₹') ?><?= e($card['amount']) ?></button>
            </form>
            <p id="notice" role="status"><?= cards_label('If checkout fails to load, refresh this page.') ?></p>
            <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
            <script>
            (() => {
                const form = document.getElementById('verification');
                const pay = document.getElementById('pay');
                const notice = document.getElementById('notice');
                if (!window.Razorpay) {
                    notice.textContent = <?= json_encode(cards_text('Could not load Razorpay. Check your connection and reload checkout.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                    pay.disabled = false;
                    pay.textContent = <?= json_encode(cards_text('Reload checkout'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                    pay.onclick = () => location.replace(location.href);
                    return;
                }
                let verifying = false;
                const options = {
                    <?php if (!$renew): ?>retry: {enabled: false},<?php endif; ?>
                    theme: {color: '#173A8A'},
                    modal: {ondismiss() {
                        if (verifying) return;
                        notice.textContent = 'Payment has not been confirmed. Your details are saved. Check payment status or continue later.';
                        pay.textContent = 'Review and retry payment';
                        pay.disabled = false;
                        pay.onclick = () => location.replace(location.href);
                    }},
                    ...<?= json_encode(['key'=>$checkoutKey,'order_id'=>$order,'amount'=>$card['paise'],
                        'currency'=>'INR','name'=>'Aapla Sarthi','description'=>(string) ($card['plan_name'] ?? $pageTitle)], JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>,
                    handler(result) {
                        if (verifying) return;
                        verifying = true;
                        notice.textContent = <?= json_encode(cards_text('Verifying payment…'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                        for (const field of form.querySelectorAll('input[name^="razorpay_"]')) {
                            field.value = result[field.name];
                        }
                        form.submit();
                    }
                };
                let checkout;
                try {
                    checkout = new window.Razorpay(options);
                } catch {
                    notice.textContent = <?= json_encode(cards_text('Could not start Razorpay. Please reload checkout.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                    pay.disabled = false;
                    pay.textContent = <?= json_encode(cards_text('Reload checkout'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                    pay.onclick = () => location.replace(location.href);
                    return;
                }
                checkout.on('payment.failed', () => {
                    if (verifying) return;
                    pay.textContent = 'Review and retry payment';
                    pay.disabled = false;
                    pay.onclick = () => location.replace(location.href);
                    notice.textContent = <?= json_encode(cards_text('Payment failed. Retry only if no money was debited.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                });
                notice.textContent = '';
                pay.disabled = false;
                pay.onclick = () => {
                    if (pay.disabled || verifying) return;
                    pay.disabled = true;
                    notice.textContent = <?= json_encode(cards_text('Opening secure checkout…'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                    try {
                        checkout.open();
                        // Never reopen a stale order without another server-side review.
                        setTimeout(() => {
                            if (!verifying && pay.disabled) {
                                notice.textContent = 'If checkout did not open, review payment status before trying again.';
                            }
                        }, 8000);
                    }
                    catch {
                        notice.textContent = <?= json_encode(cards_text('Unable to open checkout. Please retry.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                        pay.disabled = false;
                        pay.onclick = () => location.replace(location.href);
                    }
                };
                window.addEventListener('pageshow', event => {
                    if (event.persisted) location.replace(location.href);
                });
                window.addEventListener('offline', () => {
                    notice.textContent = 'Connection lost. Reconnect and check payment status before retrying.';
                });
            })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!$renew): ?>
        <form method="post"><?= csrf_input() ?><button class="btn recovery-check" name="action" value="check">Check Payment Status</button></form>
    <?php endif; ?>
    <?php if ($restricted): ?>
        <form class="recovery-exit" method="post" action="logout.php"><?= csrf_input() ?><button class="btn">Logout and Return to Login</button></form>
    <?php endif; ?>
    <?php if (!$restricted): ?><a href="dashboard.php">Dashboard</a><?php endif; ?>
</section>
<?php require __DIR__.'/../../../includes/footer.php'; ?>
