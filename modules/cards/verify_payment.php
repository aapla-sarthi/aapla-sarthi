<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/card_payments.php';
require_once __DIR__.'/includes/razorpay.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
$webhook = isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
try {
    if ($webhook) {
        $body = file_get_contents('php://input');
        $event = cards_capture_event($body, $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'], cards_key('WEBHOOK_SECRET'));
        if ($event === null) {
            http_response_code(204);
            exit;
        }
        [$order, $transaction] = $event;
    } else {
        require_valid_csrf();
        $order = $_POST['razorpay_order_id'] ?? '';
        $transaction = $_POST['razorpay_payment_id'] ?? '';
        if (!is_string($order) || ($_SESSION['cards_orders'][$order] ?? 0) < time()) {
            throw new DomainException('Checkout session expired.');
        }
        cards_check_signature($order.'|'.$transaction, $_POST['razorpay_signature'] ?? '', cards_key('KEY_SECRET'));
    }
    if (!preg_match('/^pay_[a-zA-Z0-9]+$/D', $transaction) || !preg_match('/^order_[a-zA-Z0-9]+$/D', $order)) {
        throw new DomainException('Invalid gateway identifiers.');
    }
    cards_settle(cards_payment_db(), cards_api('payments/'.$transaction), $order, $transaction);
    if ($webhook) {
        http_response_code(204);
        exit;
    }
    if (current_user_role() === "member") {
        cards_set_flash('success', 'Payment verified. Your card details have been updated.');
        cards_redirect('dashboard.php');
    }
    unset($_SESSION['cards_checkout']);
    cards_set_flash('success', 'Payment verified. Your card activates in 30 days. Member login requires approval.');
    cards_redirect('login.php');
} catch (Throwable $e) {
    error_log('[Cards Verification] '.($e instanceof PDOException ? 'Database error, SQLSTATE '.$e->getCode()
        : 'Verification failed ('.get_class($e).')'));
    http_response_code($e instanceof DomainException ? 409 : 503);
    if (!$webhook) {
        echo 'Payment could not be confirmed yet. If debited, do not pay again. Check your dashboard or contact support with the payment ID. <a href="login.php">Member login</a>';
    }
}
