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
$cashSelected = false;
$cashOrderRef = null;
$vendorInfo = null;
$pendingCashRef = null;
try {
    $db = cards_payment_db();
    if ($post && ($_POST['payment_option'] ?? '') === 'cash') {
        if ($renew) {
            throw new DomainException('Cash to vendor is only available for initial vendor-referred registrations.');
        }
        $db->beginTransaction();
        try {
            $card = cards_purchase($db, $id, $owner, false, $reg, true);
            if (empty($card['vendor_id'])) {
                throw new DomainException('Cash payment is only available for registrations linked to an Authorised Vendor.');
            }
            $existingCash = cards_query(
                $db,
                "SELECT gateway_order_id FROM payments
                 WHERE registration_id=? AND member_id=? AND gateway='vendor_cash' AND amount=? AND status='pending'
                 ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [$card['registration_id'], $card['member_id'], $card['amount']]
            )->fetchColumn();
            if ($existingCash) {
                $cashOrderRef = (string) $existingCash;
            } else {
                $cashOrderRef = 'CASH-' . $card['registration_id'] . '-' . strtoupper(bin2hex(random_bytes(3)));
                cards_query(
                    $db,
                    "INSERT INTO payments (registration_id, member_id, gateway, gateway_order_id, gateway_transaction_id, amount, payment_method, status, verification_status)
                     VALUES (?, ?, 'vendor_cash', ?, NULL, ?, 'cash', 'pending', 'unverified')",
                    [$card['registration_id'], $card['member_id'], $cashOrderRef, $card['amount']]
                );
            }
            $db->commit();
            $cashSelected = true;
            $pendingCashRef = $cashOrderRef;
        } catch (Throwable $cashErr) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $cashErr;
        }
    } elseif ($post) {
        $checkoutKey = cards_key('KEY_ID');
        cards_key('KEY_SECRET');
        // Only signed webhook requests need the separate webhook secret.
        [$card,$order] = cards_order($db, $id, $owner, $renew, $reg, fn($data)=>cards_api('orders', $data));
        $_SESSION['cards_orders'][$order] = time() + 3600;
    } else {
        $card = cards_purchase($db, $id, $owner, $renew, $reg);
    }

    if (!empty($card['vendor_id']) && !$renew) {
        $vRow = cards_query($db, 'SELECT vendor_code, business_name FROM vendors WHERE id=? LIMIT 1', [$card['vendor_id']])->fetch(PDO::FETCH_ASSOC);
        $vendorInfo = $vRow ?: null;
        if ($pendingCashRef === null) {
            $pendingCash = cards_query(
                $db,
                "SELECT gateway_order_id FROM payments
                 WHERE registration_id=? AND member_id=? AND gateway='vendor_cash' AND status='pending'
                 ORDER BY id DESC LIMIT 1",
                [$card['registration_id'], $card['member_id']]
            )->fetchColumn();
            if ($pendingCash) {
                $pendingCashRef = (string) $pendingCash;
            }
        }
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
            <?php if ($pendingCashRef !== null && $vendorInfo !== null): ?>
                <div style="background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;padding:12px 14px;border-radius:12px;font-size:14px;">
                    <strong><?= cards_label('Cash to Vendor Selected') ?></strong><br>
                    <?= cards_label('Pay') ?> <strong>₹<?= e($card['amount']) ?></strong> <?= cards_label('cash in person to') ?>
                    <strong><?= e((string) $vendorInfo['business_name']) ?></strong> (<code><?= e((string) $vendorInfo['vendor_code']) ?></code>)
                    &bull; <?= cards_label('Ref:') ?> <code><?= e($pendingCashRef) ?></code>.<br>
                    <?= cards_label('Your card activation begins once the vendor confirms cash receipt. Or pay online below:') ?>
                </div>
            <?php endif; ?>
            <form method="POST" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='<?= cards_label('Preparing checkout…') ?>'">
                <?= csrf_input() ?>
                <button class="btn btn-primary"><?= cards_label('Continue to payment · ₹') ?><?= e($card['amount']) ?></button>
            </form>
            <?php if (!$renew && $vendorInfo !== null && $pendingCashRef === null): ?>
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
