<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_payments.php';
require_once __DIR__ . '/includes/razorpay.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$webhook = isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
if ($webhook) {
    require __DIR__ . '/webhook.php';
    exit;
}

try {
    require_valid_csrf();

    $order       = trim((string) ($_POST['razorpay_order_id'] ?? ''));
    $transaction = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
    $signature   = trim((string) ($_POST['razorpay_signature'] ?? ''));

    if ($order === '' || ($_SESSION['cards_orders'][$order] ?? 0) < time()) {
        throw new DomainException('Checkout session expired. Please review your order and try again.');
    }

    if (!preg_match('/^pay_[a-zA-Z0-9]+$/D', $transaction) || !preg_match('/^order_[a-zA-Z0-9]+$/D', $order)) {
        throw new DomainException('Invalid payment identifiers received.');
    }

    cards_check_signature($order . '|' . $transaction, $signature, cards_key('KEY_SECRET'));

    $db     = cards_payment_db();
    $remote = cards_api('payments/' . $transaction);

    if (($remote['status'] ?? '') === 'failed') {
        cards_mark_payment_failed($db, $order, $transaction);
        cards_set_flash('error', 'Payment failed at the gateway. No amount was captured; you may retry checkout.');
        cards_redirect(current_user_role() === 'member' ? 'dashboard.php' : 'login.php');
    }

    $settlement = cards_settle($db, $remote, $order, $transaction);
    $alreadyProcessed = ($settlement['status'] ?? '') === 'already_processed';

    $registrationId = (int) ($settlement['registration_id'] ?? 0);
    $paymentId      = (int) ($settlement['payment_id'] ?? 0);
    if ($registrationId > 0 && empty($settlement['renew']) && is_file(__DIR__ . '/../vendors/commission_helper.php')) {
        require_once __DIR__ . '/../vendors/commission_helper.php';
        $commResult = record_vendor_registration_commission($db, $registrationId);
        if (!empty($commResult['success']) && $paymentId > 0) {
            // Avoid double-counting when cards_register_paid already inserted a payment-sourced vendor row.
            $delDup = $db->prepare(
                "DELETE FROM commission_ledger
                 WHERE recipient_type = 'vendor' AND source_type = 'payment' AND source_payment_id = ?"
            );
            $delDup->execute([$paymentId]);
        }
    }

    unset($_SESSION['cards_checkout'], $_SESSION['cards_checkout_plan'], $_SESSION['cards_selected_plan'], $_SESSION['referral_vendor_code']);

    if (current_user_role() === 'member') {
        $msg = $alreadyProcessed
            ? 'This payment was already verified. Your Aapla Suvidha membership is active for 365 days.'
            : 'Payment verified! Your Aapla Suvidha membership is now active for 365 days.';
        cards_set_flash($alreadyProcessed ? 'info' : 'success', $msg);
        cards_redirect('dashboard.php');
    }

    $guestMsg = $alreadyProcessed
        ? 'This payment was already verified. Your Aapla Suvidha membership is active for 365 days.'
        : 'Payment verified! Your Aapla Suvidha membership is now active for 365 days. Log in to view your card.';
    cards_set_flash($alreadyProcessed ? 'info' : 'success', $guestMsg);
    cards_redirect('login.php');
} catch (DomainException $e) {
    error_log('[Cards Verification] Domain error: ' . $e->getMessage());
    cards_set_flash('error', $e->getMessage());
    cards_redirect(current_user_role() === 'member' ? 'dashboard.php' : 'login.php');
} catch (Throwable $e) {
    error_log('[Cards Verification] ' . ($e instanceof PDOException ? 'Database error, SQLSTATE ' . $e->getCode()
        : 'Verification failed (' . get_class($e) . ')'));
    cards_set_flash(
        'warning',
        'Payment could not be confirmed yet. If money was debited, do not pay again — check your dashboard or contact support.'
    );
    cards_redirect(current_user_role() === 'member' ? 'dashboard.php' : 'login.php');
}
