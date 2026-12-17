<?php
/**
 * CLI maintenance job for cards whose expiry date has passed.
 *
 * Run once per day from a scheduler:
 * php modules/admin/tools/expire_cards.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../includes/bootstrap.php';

$stmt = $pdo->prepare(
    'UPDATE member_cards
     SET status = ?, updated_at = NOW()
     WHERE status = ? AND expiry_date IS NOT NULL AND expiry_date < CURDATE()'
);
$stmt->execute(['expired', 'active']);
$count = $stmt->rowCount();

if (function_exists('log_audit')) {
    log_audit(
        $pdo,
        'expire_cards',
        'member_cards',
        null,
        $count . ' card record(s) marked expired'
    );
}

fwrite(STDOUT, "Marked {$count} card record(s) as expired.\n");
