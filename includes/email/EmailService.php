<?php
/**
 * Central Email Service & Outbox (cPanel-compatible).
 *
 * Routing Policy:
 * - Support requests      -> SUPPORT_EMAIL (support.aaplasarthi@gmail.com)
 * - General / Applications -> GENERAL_EMAIL (aaplasarthi@gmail.com)
 * - Transactional         -> Corresponding user / account owner (never redirected to admin)
 */
declare(strict_types=1);

namespace AaplaSarthi\Email;

use PDO;
use Throwable;

final class EmailService
{
    public const DEFAULT_GENERAL_EMAIL = 'aaplasarthi@gmail.com';
    public const DEFAULT_SUPPORT_EMAIL = 'support.aaplasarthi@gmail.com';

    /** @var callable|null */
    private static $testTransport = null;

    public static function setTestTransport(?callable $transport): void
    {
        self::$testTransport = $transport;
    }

    public static function generalEmail(): string
    {
        $val = function_exists('env_value') ? (string) env_value('GENERAL_EMAIL', '') : '';
        if ($val === '' && function_exists('env_value')) {
            $val = (string) env_value('MAIL_ADMIN_ADDRESS', '');
        }
        return filter_var($val, FILTER_VALIDATE_EMAIL) ? $val : self::DEFAULT_GENERAL_EMAIL;
    }

    public static function supportEmail(): string
    {
        $val = function_exists('env_value') ? (string) env_value('SUPPORT_EMAIL', '') : '';
        return filter_var($val, FILTER_VALIDATE_EMAIL) ? $val : self::DEFAULT_SUPPORT_EMAIL;
    }

    /**
     * Queue an email in email_outbox (safe if SMTP is offline; preserves delivery state).
     */
    public static function enqueue(
        PDO $pdo,
        string $recipientEmail,
        string $subject,
        string $bodyText,
        string $category = 'general',
        ?string $bodyHtml = null,
        ?string $recipientName = null,
        ?string $replyTo = null
    ): int {
        $stmt = $pdo->prepare(
            "INSERT INTO email_outbox
                (recipient_email, recipient_name, reply_to, subject, body_html, body_text, category, status, next_retry_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW())"
        );
        $stmt->execute([
            $recipientEmail,
            $recipientName,
            $replyTo,
            $subject,
            $bodyHtml ?? nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8')),
            $bodyText,
            $category,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Queue a public support notification strictly to support.aaplasarthi@gmail.com.
     *
     * @return array{outbox_id: int, email_status: string}
     */
    public static function queueSupportNotification(
        PDO $pdo,
        string $requestRef,
        string $cardNumber,
        string $categoryName,
        string $submittedAt
    ): array {
        $to = self::supportEmail();
        $subject = "New Support Request [{$requestRef}] - {$categoryName}";
        $body = "Aapla Sarthi Support Request\n"
            . "Reference: {$requestRef}\n"
            . "ID Card Number: {$cardNumber}\n"
            . "Support Category: {$categoryName}\n"
            . "Submitted At: {$submittedAt}\n";

        $outboxId = self::enqueue($pdo, $to, $subject, $body, 'support');
        $delivered = self::dispatchSingle($pdo, $outboxId);
        return [
            'outbox_id'    => $outboxId,
            'email_status' => $delivered ? 'sent' : 'pending',
        ];
    }

    /**
     * Attempt to deliver one outbox row via test transport or PHPMailer.
     */
    public static function dispatchSingle(PDO $pdo, int $outboxId): bool
    {
        $stmt = $pdo->prepare('SELECT * FROM email_outbox WHERE id = ? LIMIT 1');
        $stmt->execute([$outboxId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] === 'sent') {
            return true;
        }

        $attempts = (int) $row['attempts'] + 1;
        $pdo->prepare("UPDATE email_outbox SET status = 'processing', attempts = ? WHERE id = ?")
            ->execute([$attempts, $outboxId]);

        try {
            if (self::$testTransport !== null) {
                $ok = (bool) call_user_func(self::$testTransport, $row);
                if (!$ok) {
                    throw new \RuntimeException('Test transport returned false.');
                }
            } else {
                $ok = self::sendViaPhpMailer($row);
                if (!$ok) {
                    throw new \RuntimeException('SMTP not configured or delivery failed.');
                }
            }

            $pdo->prepare("UPDATE email_outbox SET status = 'sent', sent_at = NOW(), last_error = NULL WHERE id = ?")
                ->execute([$outboxId]);
            return true;
        } catch (Throwable $e) {
            $max = (int) $row['max_attempts'];
            $nextStatus = $attempts >= $max ? 'failed' : 'pending';
            $delayMins = min(60, 5 * $attempts);
            $pdo->prepare(
                "UPDATE email_outbox
                    SET status = ?, last_error = ?, next_retry_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
                  WHERE id = ?"
            )->execute([$nextStatus, mb_substr($e->getMessage(), 0, 480), $delayMins, $outboxId]);
            return false;
        }
    }

    private static function sendViaPhpMailer(array $row): bool
    {
        $host = function_exists('env_value') ? (string) env_value('MAIL_HOST', '') : '';
        $user = function_exists('env_value') ? (string) env_value('MAIL_USERNAME', '') : '';
        $pass = function_exists('env_value') ? (string) env_value('MAIL_PASSWORD', '') : '';

        if ($host === '' || $user === '' || str_contains($user, 'yourgmail') || str_contains($pass, 'xxxx')) {
            return false;
        }

        $phpMailerBase = dirname(__DIR__) . '/PHPMailer/src';
        if (!is_file($phpMailerBase . '/PHPMailer.php')) {
            return false;
        }
        require_once $phpMailerBase . '/Exception.php';
        require_once $phpMailerBase . '/PHPMailer.php';
        require_once $phpMailerBase . '/SMTP.php';

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = true;
        $mail->Username = $user;
        $mail->Password = $pass;
        $mail->SMTPSecure = (string) (function_exists('env_value') ? env_value('MAIL_ENCRYPTION', 'tls') : 'tls');
        $mail->Port = (int) (function_exists('env_value') ? env_value('MAIL_PORT', 587) : 587);
        $mail->CharSet = 'UTF-8';

        $fromAddr = (string) (function_exists('env_value') ? env_value('MAIL_FROM_ADDRESS', $user) : $user);
        $fromName = (string) (function_exists('env_value') ? env_value('MAIL_FROM_NAME', 'Aapla Sarthi') : 'Aapla Sarthi');
        $mail->setFrom($fromAddr, $fromName);
        $mail->addAddress((string) $row['recipient_email'], (string) ($row['recipient_name'] ?? ''));
        if (!empty($row['reply_to']) && filter_var($row['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo((string) $row['reply_to']);
        }
        $mail->isHTML(true);
        $mail->Subject = (string) $row['subject'];
        $mail->Body = (string) ($row['body_html'] ?? nl2br((string) $row['body_text']));
        $mail->AltBody = (string) $row['body_text'];
        return $mail->send();
    }

    /**
     * Process due pending outbox entries (for cPanel cron or Admin manual retry).
     */
    public static function processPendingOutbox(PDO $pdo, int $limit = 20): array
    {
        $stmt = $pdo->prepare(
            "SELECT id FROM email_outbox
              WHERE status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= NOW())
              ORDER BY id ASC LIMIT ?"
        );
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $sent = 0;
        $failed = 0;
        foreach ($ids as $id) {
            if (self::dispatchSingle($pdo, (int) $id)) {
                $sent++;
            } else {
                $failed++;
            }
        }
        return ['processed' => count($ids), 'sent' => $sent, 'failed' => $failed];
    }
}
