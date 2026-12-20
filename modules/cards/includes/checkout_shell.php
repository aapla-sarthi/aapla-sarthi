<?php
/**
 * Aapla Sarthi - Checkout & Renewal UI Wrapper (Team B - Member 1)
 *
 * Wraps Member 3's includes/checkout.php output with the Cards module styling
 * without modifying includes/checkout.php, CSRF inputs, or Razorpay hooks.
 */

declare(strict_types=1);

if (!isset($renew)) {
    http_response_code(404);
    exit;
}

$basePath  = '../../';
$activeNav = 'cards';

ob_start();
require __DIR__ . '/checkout.php';
$checkoutHtml = ob_get_clean();

if (is_string($checkoutHtml) && $checkoutHtml !== '') {
    $cardsAssets = '<link rel="stylesheet" href="assets/css/cards.css">' . "\n"
        . '<script src="assets/js/cards.js" defer></script>' . "\n";
    $checkoutHtml = str_replace('</head>', $cardsAssets . '</head>', $checkoutHtml);

    $stepBadge = $renew ? 'Card Renewal Checkout' : 'Card Payment Checkout';
    $stepTitle = $renew ? 'Renew Your Aapla Suvidha Card' : 'Complete Your Card Payment';
    $stepSub   = $renew
        ? 'Review your renewal quote and pay securely via Razorpay to extend validity by 365 days.'
        : 'Pay securely via Razorpay. Your membership activates immediately for 365 days upon verified payment.';

    $wrapperOpen = '<section class="as-cards-page">'
        . '<div class="container as-checkout-container">'
        . '<div class="as-checkout-header">'
        . '<span class="as-badge as-badge-blue">' . htmlspecialchars($stepBadge, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>'
        . '<h1>' . htmlspecialchars($stepTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1>'
        . '<p>' . htmlspecialchars($stepSub, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        . '</div>';

    $wrapperClose = '<div class="as-checkout-trust">'
        . '<span>&#128274; 256-bit SSL Encrypted Checkout</span>'
        . '<span>&#10003; Server-Side Razorpay Verification</span>'
        . '</div></div></section>';

    $wrapped = preg_replace(
        '/(<main\s+class="card-summary">[\s\S]*?<\/main>)/i',
        $wrapperOpen . '$1' . $wrapperClose,
        $checkoutHtml,
        1
    );

    echo is_string($wrapped) ? $wrapped : $checkoutHtml;
}
