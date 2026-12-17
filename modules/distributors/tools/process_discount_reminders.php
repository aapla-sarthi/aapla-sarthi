<?php
/**
 * CLI reminder processor for incomplete Member/ASP discount submissions.
 *
 * Run periodically from a scheduler, for example once per hour:
 * php modules/distributors/tools/process_discount_reminders.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../includes/bootstrap.php';

const REMINDER_INTERVAL_SECONDS = 259200;
const REMINDER_MAX_ATTEMPTS = 5;

$pdo->beginTransaction();
try {
    $purchases = $pdo->query(
        'SELECT purchase_id, member_id, asp_id
         FROM discount_purchases'
    )->fetchAll(PDO::FETCH_ASSOC);

    $insertReminder = $pdo->prepare(
        'INSERT IGNORE INTO discount_submission_reminders
         (purchase_id, recipient_type, reminder_status, next_reminder_at)
         VALUES (?, ?, ?, NOW())'
    );

    foreach ($purchases as $purchase) {
        $purchaseId = (int) $purchase['purchase_id'];
        $submittedModes = $pdo->prepare(
            'SELECT entry_mode FROM discount_transactions
             WHERE purchase_id = ? AND entry_mode IN (?, ?)'
        );
        $submittedModes->execute([$purchaseId, 'member', 'ASP']);
        $submitted = array_fill_keys(
            array_column($submittedModes->fetchAll(PDO::FETCH_ASSOC), 'entry_mode'),
            true
        );

        $memberMissing = !empty($purchase['member_id']) && !isset($submitted['member']);
        $aspMissing = !empty($purchase['asp_id']) && !isset($submitted['ASP']);

        if (!$memberMissing && !$aspMissing) {
            $pauseBoth = $pdo->prepare(
                'UPDATE discount_submission_reminders
                 SET reminder_status = ?, next_reminder_at = NULL, updated_at = NOW()
                 WHERE purchase_id = ?'
            );
            $pauseBoth->execute(['paused', $purchaseId]);
            continue;
        }

        if ($memberMissing) {
            $insertReminder->execute([$purchaseId, 'member', 'pending']);
        }
        if ($aspMissing) {
            $insertReminder->execute([$purchaseId, 'ASP', 'pending']);
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Unable to initialize reminder rows safely.\n");
    exit(1);
}

$pdo->beginTransaction();
$due = $pdo->prepare(
    'SELECT r.*
     FROM discount_submission_reminders r
     INNER JOIN discount_purchases p ON p.purchase_id = r.purchase_id
     WHERE r.reminder_status IN (?, ?)
       AND r.reminder_count < ?
       AND (r.next_reminder_at IS NULL OR r.next_reminder_at <= NOW())
     ORDER BY r.next_reminder_at ASC, r.reminder_id ASC
     LIMIT 100
     FOR UPDATE'
);
$due->execute(['pending', 'failed', REMINDER_MAX_ATTEMPTS]);
$reminders = $due->fetchAll(PDO::FETCH_ASSOC);

$hasSubmission = $pdo->prepare(
    'SELECT COUNT(*)
     FROM discount_transactions
     WHERE purchase_id = ? AND entry_mode = ?'
);

$purchaseParties = $pdo->prepare(
    'SELECT member_id, asp_id
     FROM discount_purchases
     WHERE purchase_id = ?'
);

$pauseReminder = $pdo->prepare(
    'UPDATE discount_submission_reminders
     SET reminder_status = ?, next_reminder_at = NULL, updated_at = NOW()
     WHERE reminder_id = ?'
);

$countReminder = $pdo->prepare(
    'UPDATE discount_submission_reminders
     SET reminder_status = ?, reminder_count = ?, last_reminder_sent_at = ?, next_reminder_at = ?, updated_at = NOW()
     WHERE reminder_id = ?'
);

$addAttempt = $pdo->prepare(
    'INSERT INTO discount_submission_reminder_attempts
     (reminder_id, attempt_number, attempt_status, attempted_at, sent_at)
     VALUES (?, ?, ?, NOW(), ?)'
);

$addEmailLog = $pdo->prepare(
    'INSERT INTO email_logs
     (recipient_email, subject, email_type, delivery_status, error_message, related_user_id, sent_at, expires_at)
     VALUES (?, ?, ?, ?, NULL, ?, ?, DATE_ADD(NOW(), INTERVAL 180 DAY))'
);

$sent = 0;
$failed = 0;

foreach ($reminders as $reminder) {
    $purchaseId = (int) $reminder['purchase_id'];
    $recipientType = (string) $reminder['recipient_type'];
    $entryMode = $recipientType === 'ASP' ? 'ASP' : 'member';

    $purchaseParties->execute([$purchaseId]);
    $partyRow = $purchaseParties->fetch(PDO::FETCH_ASSOC);
    $memberRequired = is_array($partyRow) && $partyRow['member_id'] !== null;
    $aspRequired = is_array($partyRow) && $partyRow['asp_id'] !== null;

    $memberSubmitted = false;
    $aspSubmitted = false;
    if ($memberRequired) {
        $hasSubmission->execute([$purchaseId, 'member']);
        $memberSubmitted = (int) $hasSubmission->fetchColumn() > 0;
    }
    if ($aspRequired) {
        $hasSubmission->execute([$purchaseId, 'ASP']);
        $aspSubmitted = (int) $hasSubmission->fetchColumn() > 0;
    }
    if ((!$memberRequired || $memberSubmitted) && (!$aspRequired || $aspSubmitted)) {
        $pauseBoth = $pdo->prepare(
            'UPDATE discount_submission_reminders
             SET reminder_status = ?, next_reminder_at = NULL, updated_at = NOW()
             WHERE purchase_id = ?'
        );
        $pauseBoth->execute(['paused', $purchaseId]);
        continue;
    }

    $hasSubmission->execute([$purchaseId, $entryMode]);
    if ((int) $hasSubmission->fetchColumn() > 0) {
        $pauseReminder->execute(['paused', (int) $reminder['reminder_id']]);
        continue;
    }

    $recipientEmail = null;
    $recipientName = 'User';
    $relatedUserId = null;

    if ($recipientType === 'ASP') {
        $stmt = $pdo->prepare(
            'SELECT sp.email, sp.business_name, sp.user_id
             FROM discount_purchases dp
             INNER JOIN service_providers sp ON sp.id = dp.asp_id
             WHERE dp.purchase_id = ?'
        );
        $stmt->execute([$purchaseId]);
        $recipient = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($recipient)) {
            $recipientEmail = filter_var((string) ($recipient['email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: null;
            $recipientName = (string) ($recipient['business_name'] ?? 'Service Provider');
            $relatedUserId = isset($recipient['user_id']) ? (int) $recipient['user_id'] : null;
        }
    } else {
        $stmt = $pdo->prepare(
            'SELECT m.email, m.full_name, m.user_id
             FROM discount_purchases dp
             INNER JOIN members m ON m.id = dp.member_id
             WHERE dp.purchase_id = ?'
        );
        $stmt->execute([$purchaseId]);
        $recipient = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($recipient)) {
            $recipientEmail = filter_var((string) ($recipient['email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: null;
            $recipientName = (string) ($recipient['full_name'] ?? 'Member');
            $relatedUserId = isset($recipient['user_id']) ? (int) $recipient['user_id'] : null;
        }
    }

    $subject = 'Aapla Sarthi discount submission reminder';
    $body = sprintf(
        'Dear %s, please complete your %s discount submission for purchase %s.',
        $recipientName,
        $recipientType,
        $purchaseId
    );

    $attemptNumber = (int) $reminder['reminder_count'] + 1;
    $success = $recipientEmail !== null && dist_send_notification($recipientEmail, $subject, $body);
    $now = date('Y-m-d H:i:s');
    $nextReminder = date('Y-m-d H:i:s', time() + REMINDER_INTERVAL_SECONDS);

    if ($success) {
        $sent++;
        $attemptStatus = 'sent';
        $countReminder->execute([
            $attemptNumber >= REMINDER_MAX_ATTEMPTS ? 'paused' : 'pending',
            $attemptNumber,
            $now,
            $attemptNumber >= REMINDER_MAX_ATTEMPTS ? null : $nextReminder,
            (int) $reminder['reminder_id'],
        ]);
        $addAttempt->execute([(int) $reminder['reminder_id'], $attemptNumber, $attemptStatus, $now]);
        $addEmailLog->execute([$recipientEmail, $subject, 'discount_reminder', 'sent', $relatedUserId, $now]);
    } else {
        $failed++;
        $attemptStatus = 'failed';
        $countReminder->execute([
            'failed',
            $attemptNumber,
            null,
            $nextReminder,
            (int) $reminder['reminder_id'],
        ]);
        $addAttempt->execute([(int) $reminder['reminder_id'], $attemptNumber, $attemptStatus, null]);
        if ($recipientEmail !== null) {
            $addEmailLog->execute([
                $recipientEmail,
                $subject,
                'discount_reminder',
                'failed',
                $relatedUserId,
                null,
            ]);
        }
    }
}

if ($pdo->inTransaction()) {
    $pdo->commit();
}

fwrite(STDOUT, "Processed discount reminders: {$sent} sent, {$failed} failed.\n");
