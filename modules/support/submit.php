<?php
/**
 * Public Support Submission Handler (PRG + Throttling + Email Outbox).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../includes/email/EmailService.php';

start_secure_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 302);
    exit;
}

require_valid_csrf();

$cardNumber = strtoupper(trim((string) ($_POST['card_number'] ?? '')));
$categoryId = filter_input(INPUT_POST, 'category_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($cardNumber === '' || strlen($cardNumber) < 4 || strlen($cardNumber) > 40 || !preg_match('/^[A-Z0-9\-]+$/', $cardNumber)) {
    $_SESSION['support_error'] = 'Please enter a valid ID Card Number.';
    header('Location: index.php', true, 302);
    exit;
}

if (!$categoryId) {
    $_SESSION['support_error'] = 'Please select the Type of Support Required.';
    header('Location: index.php', true, 302);
    exit;
}

// Session-level throttling & duplicate suppression (15 seconds for identical card+category)
$dupKey = $cardNumber . '|' . $categoryId;
$lastSubmit = $_SESSION['support_last_submit'] ?? null;
if (is_array($lastSubmit) && ($lastSubmit['key'] ?? '') === $dupKey && (time() - (int) ($lastSubmit['ts'] ?? 0)) < 15) {
    header('Location: confirmation.php?ref=' . urlencode((string) $lastSubmit['ref']), true, 302);
    exit;
}

try {
    $pdo = get_db_connection();

    $catStmt = $pdo->prepare('SELECT id, name_en FROM support_categories WHERE id = ? AND is_active = 1 LIMIT 1');
    $catStmt->execute([$categoryId]);
    $cat = $catStmt->fetch(PDO::FETCH_ASSOC);
    if (!$cat) {
        $_SESSION['support_error'] = 'Selected support category is invalid or inactive.';
        header('Location: index.php', true, 302);
        exit;
    }

    // Resolve card internally without exposing membership status to the public form
    $cardStmt = $pdo->prepare('SELECT id FROM member_cards WHERE card_number = ? LIMIT 1');
    $cardStmt->execute([$cardNumber]);
    $memberCardId = $cardStmt->fetchColumn();
    $memberCardId = $memberCardId ? (int) $memberCardId : null;

    // Concurrency-safe unique reference generation
    $ref = 'SUP-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $submittedAt = date('Y-m-d H:i:s');

    $ins = $pdo->prepare(
        "INSERT INTO support_requests
            (request_reference, member_card_id, submitted_card_number, category_id, status, email_status, submitted_at)
         VALUES (?, ?, ?, ?, 'new', 'pending', ?)"
    );
    $ins->execute([$ref, $memberCardId, $cardNumber, $categoryId, $submittedAt]);
    $reqId = (int) $pdo->lastInsertId();

    $mailRes = \AaplaSarthi\Email\EmailService::queueSupportNotification(
        $pdo,
        $ref,
        $cardNumber,
        (string) $cat['name_en'],
        $submittedAt
    );

    $pdo->prepare('UPDATE support_requests SET email_status = ? WHERE id = ?')
        ->execute([$mailRes['email_status'], $reqId]);

    $_SESSION['support_last_submit'] = ['key' => $dupKey, 'ts' => time(), 'ref' => $ref];

    header('Location: confirmation.php?ref=' . urlencode($ref), true, 302);
    exit;
} catch (Throwable $e) {
    error_log('[Support Submit] ' . $e->getMessage());
    $_SESSION['support_error'] = 'Could not submit your support request right now. Please try again.';
    header('Location: index.php', true, 302);
    exit;
}
