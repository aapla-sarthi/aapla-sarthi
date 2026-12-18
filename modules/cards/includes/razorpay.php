<?php
declare(strict_types=1);

function cards_key(string $name): string
{
    $value = trim((string)env_value('RAZORPAY_'.$name, ''));
    if ($value === '') {
        error_log('[Razorpay] Configuration missing: RAZORPAY_'.$name);
        throw new RuntimeException('Gateway configuration incomplete.');
    }
    return $value;
}

function cards_capture_event(string $body, string $signature, string $secret): ?array
{
    cards_check_signature($body, $signature, $secret);
    $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (($event['event'] ?? '') !== 'payment.captured') {
        return null;
    }
    $entity = $event['payload']['payment']['entity'] ?? [];
    return [$entity['order_id'] ?? '', $entity['id'] ?? ''];
}

/**
 * Verify Razorpay webhook signature via HMAC-SHA256 + hash_equals() and
 * extract normalized event metadata for payment.captured, order.paid,
 * payment.failed, refund.created, and refund.processed.
 *
 * @return array<string, mixed>
 */
function cards_parse_webhook_event(string $body, string $signature, string $secret): array
{
    if ($secret === '' || $signature === '') {
        throw new DomainException('Missing webhook signature or secret.');
    }

    cards_check_signature($body, $signature, $secret);
    $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new UnexpectedValueException('Invalid webhook payload.');
    }

    $eventName = (string) ($decoded['event'] ?? '');
    $paymentEntity = $decoded['payload']['payment']['entity'] ?? [];
    $orderEntity   = $decoded['payload']['order']['entity'] ?? [];
    $refundEntity  = $decoded['payload']['refund']['entity'] ?? [];

    return [
        'event'         => $eventName,
        'order_id'      => (string) ($paymentEntity['order_id'] ?? ($orderEntity['id'] ?? '')),
        'payment_id'    => (string) ($paymentEntity['id'] ?? ($refundEntity['payment_id'] ?? '')),
        'refund_id'     => (string) ($refundEntity['id'] ?? ''),
        'refund_amount' => (int) ($refundEntity['amount'] ?? 0),
        'refund_status' => (string) ($refundEntity['status'] ?? ''),
    ];
}

function cards_api(string $path, ?array $payload = null): array
{
    if (!extension_loaded('curl')) {
        error_log('[Razorpay] Configuration error: PHP cURL unavailable');
        throw new RuntimeException('Gateway configuration incomplete.');
    }
    $handle = curl_init('https://api.razorpay.com/v1/'.$path);
    curl_setopt_array($handle, [
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERPWD => cards_key('KEY_ID').':'.cards_key('KEY_SECRET'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($payload !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $response = curl_exec($handle);
    $code = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($handle);
    $operation = $payload === null ? 'Payment lookup' : 'Order creation';
    $category = match (true) {
        in_array($errno, [35, 51, 58, 60, 77, 83, 90, 91], true) => 'TLS or CA configuration',
        $errno === 6 => 'DNS resolution',
        $errno === 28 => 'timeout',
        $response === false || !$code => 'network connection',
        $code === 400 => 'invalid request',
        $code === 401 => 'authentication',
        $code === 403 => 'permission',
        $code === 429 => 'rate limit',
        $code >= 500 => 'gateway service',
        $code < 200 || $code >= 300 => 'unexpected response',
        default => 'OK',
    };
    // Never log response bodies, URLs with identifiers, headers or exception messages.
    error_log(sprintf('[Razorpay] %s: HTTP %d, cURL %d (%s), %s',
        $operation, $code, $errno, curl_strerror($errno), $category));
    if ($category !== 'OK') {
        $error = json_decode((string)$response, true)['error'] ?? [];
        $reason = $error['code'] ?? '';
        if (in_array($reason, ['BAD_REQUEST_ERROR','GATEWAY_ERROR','SERVER_ERROR'], true)) {
            error_log('[Razorpay] '.$reason);
        }
        throw new RuntimeException('Gateway request failed.');
    }
    $data = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new UnexpectedValueException('Invalid gateway response.');
    }
    return $data;
}

function cards_check_signature(string $message, string $signature, string $secret): void
{
    if (!hash_equals(hash_hmac('sha256', $message, $secret), $signature)) {
        throw new DomainException('Invalid payment signature.');
    }
}
