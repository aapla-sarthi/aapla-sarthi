<?php
/**
 * Aapla Sarthi - Razorpay Server-to-Server Webhook Endpoint (Team B)
 *
 * Verifies X-Razorpay-Signature against RAZORPAY_WEBHOOK_SECRET using
 * HMAC-SHA256 + hash_equals() and processes payment.captured, order.paid,
 * payment.failed, refund.created, refund.failed and refund.processed idempotently.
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
    if (function_exists('security_log_event')) {
        security_log_event('webhook_malformed_request', 'payments', 'MEDIUM', 'Missing Razorpay webhook payload or signature header', null, [], true);
    }
    http_response_code(400);
    echo json_encode(['error' => 'Missing webhook payload or signature']);
    exit;
}

try {
    $webhookSecret = cards_key('WEBHOOK_SECRET');
} catch (Throwable $e) {
    if (function_exists('security_log_event')) {
        security_log_event('webhook_secret_unavailable', 'payments', 'HIGH', 'Razorpay webhook secret not configured', null, [], true);
    }
    http_response_code(401);
    echo json_encode(['error' => 'Webhook secret not configured']);
    exit;
}

try {
    $event = cards_parse_webhook_event($rawBody, $signature, $webhookSecret);
} catch (DomainException $e) {
    if (function_exists('security_log_event')) {
        security_log_event('webhook_signature_invalid', 'payments', 'HIGH', 'Invalid Razorpay webhook signature rejected', null, [], true);
    }
    http_response_code(401);
    echo json_encode(['error' => 'Invalid webhook signature']);
    exit;
} catch (Throwable $e) {
    if (function_exists('security_log_event')) {
        security_log_event('webhook_payload_invalid', 'payments', 'MEDIUM', 'Malformed Razorpay webhook payload rejected', null, [], true);
    }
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
            if (function_exists('security_log_event')) {
                security_log_event('webhook_invalid_identifiers', 'payments', 'MEDIUM', 'Invalid order/payment identifier in webhook', null, ['event' => $eventName]);
            }
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payment or order identifier']);
            exit;
        }

        $remote = cards_api('payments/' . $paymentId);
        $settlement = cards_settle($db, $remote, $orderId, $paymentId, true);
        cards_deliver_receipt($db, $settlement);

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

    if (in_array($eventName, ['refund.created','refund.processed','refund.failed'], true)) {
        $refundId     = (string) ($event['refund_id'] ?? '');
        $refundAmount = (int) ($event['refund_amount'] ?? 0);
        $refundStatus = match (true) {
            $eventName === 'refund.failed', $event['refund_status'] === 'failed' => 'failed',
            $eventName === 'refund.processed', $event['refund_status'] === 'processed' => 'completed',
            default => 'pending',
        };

        cards_record_refund($db, $paymentId, $refundId, $refundAmount, $refundStatus);
        http_response_code(200);
        echo json_encode(['status' => 'refund_recorded', 'event' => $eventName]);
        exit;
    }

    http_response_code(204);
    exit;
} catch (DomainException $e) {
    error_log('[Cards Webhook] Domain error: ' . $e->getMessage());
    if (function_exists('security_log_event')) {
        security_log_event('webhook_reconciliation_conflict', 'payments', 'HIGH', 'Webhook domain error: ' . $e->getMessage(), null, ['event' => $eventName, 'order_id' => $orderId], true);
    }
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
} catch (Throwable $e) {
    error_log('[Cards Webhook] ' . ($e instanceof PDOException ? 'Database error, SQLSTATE ' . $e->getCode()
        : 'Processing failed (' . get_class($e) . ')'));
    if (function_exists('security_log_event')) {
        security_log_event('webhook_processing_error', 'payments', 'HIGH', 'Webhook exception (' . get_class($e) . ')', null, ['event' => $eventName], true);
    }
    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing error']);
    exit;
}
