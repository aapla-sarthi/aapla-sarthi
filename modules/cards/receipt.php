<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/card_payments.php';

require_role(['member'], 'login.php');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$receipt = cards_receipt(cards_payment_db(), (int)filter_input(INPUT_GET,'payment_id',FILTER_VALIDATE_INT), (int)current_user_id());
if (!$receipt) {
    http_response_code(404);
    exit('Receipt unavailable.');
}
$html = cards_receipt_html($receipt);
if (filter_input(INPUT_GET,'pdf') === '1') {
    cards_download_pdf($html,$receipt['receipt']);
}
echo $html;
