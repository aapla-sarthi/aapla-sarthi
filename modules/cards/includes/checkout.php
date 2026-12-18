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
$handoff = $_SESSION['cards_checkout'] ?? null;
if (!$renew && current_user_role() !== "member" && $handoff && $handoff[0] === $id && $handoff[1] === $reg && $handoff[3] > time()) {
    $owner = $handoff[2];
} else {
    require_role(['member'], 'login.php');
    $owner = (int)current_user_id();
}
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    require_valid_csrf();
}
$error = null;
$order = null;
try {
    $db = cards_payment_db();
    if ($post) {
        $checkoutKey = cards_key('KEY_ID');
        cards_key('KEY_SECRET');
        // Only signed webhook requests need the separate webhook secret.
        [$card,$order] = cards_order($db, $id, $owner, $renew, $reg, fn($data)=>cards_api('orders', $data));
        $_SESSION['cards_orders'][$order] = time() + 3600;
    } else {
        $card = cards_purchase($db, $id, $owner, $renew, $reg);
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
</style>
<main class="card-summary">
    <h1 style="color:#173a8a"><?= e($pageTitle) ?></h1>
    <?php if ($error): ?>
        <p role="alert"><?= cards_label($error) ?></p>
        <?php if ($post): ?><a href="<?= e($renew ? 'renew.php?card_id='.$id :
            'payment.php?registration_id='.$reg.'&card_id='.$id) ?>"><?= cards_label('Review order') ?></a><?php endif; ?>
    <?php else: ?>
        <h2><?= cards_label('Order summary') ?></h2>
        <dl>
            <dt><?= cards_label('Selected Plan') ?></dt><dd><?= cards_label((string) ($card['plan_name'] ?? ucfirst($card['card_type']) . ' Card')) ?></dd>
            <dt><?= cards_label('Card Number') ?></dt><dd><?= e($card['card_number']) ?></dd>
            <dt><?= cards_label('Eligible Categories') ?></dt><dd><?= e(implode(', ', array_map('cards_text', (array) ($card['plan_categories'] ?? ['Authorised Partners'])))) ?></dd>
            <dt><?= cards_label('Validity') ?></dt><dd><?= (int) ($card['validity_days'] ?? 365) ?> <?= cards_label('Days (Unlimited Usage)') ?></dd>
            <?php if ($renew): ?>
                <dt><?= cards_label('Current Expiry') ?></dt><dd><?= e(date('d M Y', strtotime($card['expiry_date']))) ?></dd>
            <?php endif; ?>
            <dt><?= cards_label('Final Payable Amount') ?></dt><dd>₹<?= e($card['amount']) ?></dd>
        </dl>
        <p><?= cards_label($renew ? 'Your next 365-day validity starts the day after current expiry, or today if already expired.' :
            'Your Aapla Suvidha membership activates immediately for 365 days upon server-side payment verification. Not an insurance card.') ?></p>
        <?php if (!$order): ?>
            <form method="POST" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='<?= cards_label('Preparing checkout…') ?>'">
                <?= csrf_input() ?>
                <button class="btn btn-primary"><?= cards_label('Continue to payment · ₹') ?><?= e($card['amount']) ?></button>
            </form>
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
                    theme: {color: '#173A8A'},
                    modal: {ondismiss() {
                        if (verifying) return;
                        notice.textContent = <?= json_encode(cards_text('Checkout closed. If debited, wait for confirmation before retrying.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                        pay.disabled = false;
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
                        // A blocked automatic open can return silently.
                        setTimeout(() => {
                            if (!verifying && pay.disabled) {
                                notice.textContent = <?= json_encode(cards_text('If checkout did not open, select Pay Now.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                                pay.disabled = false;
                            }
                        }, 4000);
                    }
                    catch {
                        notice.textContent = <?= json_encode(cards_text('Unable to open checkout. Please retry.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
                        pay.disabled = false;
                    }
                };
                pay.click();
            })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
    <p><a href="<?= current_user_role() === "member" ? 'dashboard.php' : 'login.php' ?>"><?= current_user_role() === "member" ? 'Dashboard' : 'Member login' ?></a></p>
</main>
<?php require __DIR__.'/../../../includes/footer.php'; ?>
