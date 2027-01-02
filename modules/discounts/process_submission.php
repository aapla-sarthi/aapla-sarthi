<?php
/**
 * Team D – Discount Submission & Verification Confirmation Handler.
 */
declare(strict_types=1);

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: entry.php', true, 303);
    exit;
}
http_response_code(410);
exit('This discount submission route is no longer available. Use the secure discount entry page.');
