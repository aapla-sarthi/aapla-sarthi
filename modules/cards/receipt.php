<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/card_payments.php';

require_role(['member'], 'login.php');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$paymentId = (int) filter_input(INPUT_GET, 'payment_id', FILTER_VALIDATE_INT);
$db = cards_payment_db();
$receipt = cards_receipt($db, $paymentId, (int) current_user_id());
if (!$receipt) {
    if (function_exists('security_log_event')) {
        security_log_event('receipt_access_denied', 'cards', 'MEDIUM', 'Receipt lookup denied or missing', (int) current_user_id(), ['payment_id' => $paymentId]);
    }
    http_response_code(404);
    exit('Receipt unavailable.');
}
$isPdf = filter_input(INPUT_GET, 'pdf') === '1';
if (function_exists('log_audit')) {
    log_audit($db, $isPdf ? 'download_receipt_pdf' : 'view_receipt', 'payments', $paymentId, 'Served payment receipt via correlation=' . (function_exists('security_correlation_id') ? security_correlation_id() : 'n/a'));
}
$html = cards_receipt_html($receipt);
if ($isPdf) {
    cards_download_pdf($html,$receipt['receipt']);
}
echo $html;
