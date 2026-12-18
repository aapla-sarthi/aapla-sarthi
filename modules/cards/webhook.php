<?php
/**
 * Aapla Sarthi - Razorpay Server-to-Server Webhook Endpoint (Team B)
 *
 * Verifies X-Razorpay-Signature against RAZORPAY_WEBHOOK_SECRET using
 * HMAC-SHA256 + hash_equals() and processes payment.captured, order.paid,
 * payment.failed, refund.created, and refund.processed idempotently.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_payments.php';
require_once __DIR__ . '/includes/razorpay.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$rawBody   = (string) file_get_contents('php://input');
$signature = trim((string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''));

if ($rawBody === '' || $signature === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Missing webhook payload or signature']);
    exit;
}

try {
    $webhookSecret = cards_key('WEBHOOK_SECRET');
} catch (Throwable $e) {
    http_response_code(401);
    echo json_encode(['error' => 'Webhook secret not configured']);
    exit;
}

try {
    $event = cards_parse_webhook_event($rawBody, $signature, $webhookSecret);
} catch (DomainException $e) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid webhook signature']);
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid webhook payload']);
    exit;
}

$eventName = (string) ($event['event'] ?? '');
$orderId   = (string) ($event['order_id'] ?? '');
$paymentId = (string) ($event['payment_id'] ?? '');

try {
    $db = cards_payment_db();

    if ($eventName === 'payment.captured' || $eventName === 'order.paid') {
        if ($paymentId === '' && $orderId !== '' && preg_match('/^order_[a-zA-Z0-9]+$/D', $orderId)) {
            $orderPayments = cards_api('orders/' . $orderId . '/payments');
            foreach ((array) ($orderPayments['items'] ?? []) as $item) {
                if (($item['status'] ?? '') === 'captured' && !empty($item['id'])) {
                    $paymentId = (string) $item['id'];
                    break;
                }
            }
        }

        if (!preg_match('/^pay_[a-zA-Z0-9]+$/D', $paymentId) || !preg_match('/^order_[a-zA-Z0-9]+$/D', $orderId)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payment or order identifier']);
            exit;
        }

        $remote = cards_api('payments/' . $paymentId);
        $settlement = cards_settle($db, $remote, $orderId, $paymentId);

        $registrationId = (int) ($settlement['registration_id'] ?? 0);
        $settledPayId   = (int) ($settlement['payment_id'] ?? 0);
        if ($registrationId > 0 && empty($settlement['renew']) && is_file(__DIR__ . '/../vendors/commission_helper.php')) {
            require_once __DIR__ . '/../vendors/commission_helper.php';
            $commResult = record_vendor_registration_commission($db, $registrationId);
            if (!empty($commResult['success']) && $settledPayId > 0) {
                $delDup = $db->prepare(
                    "DELETE FROM commission_ledger
                     WHERE recipient_type = 'vendor' AND source_type = 'payment' AND source_payment_id = ?"
                );
                $delDup->execute([$settledPayId]);
            }
        }

        http_response_code(200);
        echo json_encode([
            'status' => $settlement['status'],
            'event'  => $eventName,
        ]);
        exit;
    }

    if ($eventName === 'payment.failed') {
        if ($orderId !== '') {
            cards_mark_payment_failed($db, $orderId, $paymentId);
        }
        http_response_code(200);
        echo json_encode(['status' => 'failed_recorded', 'event' => $eventName]);
        exit;
    }

    if ($eventName === 'refund.created' || $eventName === 'refund.processed') {
        $refundId     = (string) ($event['refund_id'] ?? '');
        $refundAmount = (int) ($event['refund_amount'] ?? 0);
        $refundStatus = ($eventName === 'refund.processed' || ($event['refund_status'] ?? '') === 'processed')
            ? 'completed'
            : 'pending';

        cards_record_refund($db, $paymentId, $refundId, $refundAmount, $refundStatus);
        http_response_code(200);
        echo json_encode(['status' => 'refund_recorded', 'event' => $eventName]);
        exit;
    }

    http_response_code(204);
    exit;
} catch (DomainException $e) {
    error_log('[Cards Webhook] Domain error: ' . $e->getMessage());
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
} catch (Throwable $e) {
    error_log('[Cards Webhook] ' . ($e instanceof PDOException ? 'Database error, SQLSTATE ' . $e->getCode()
        : 'Processing failed (' . get_class($e) . ')'));
    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing error']);
    exit;
}
