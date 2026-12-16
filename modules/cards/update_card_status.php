<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_payments.php';
cards_refresh_status(cards_payment_db());
