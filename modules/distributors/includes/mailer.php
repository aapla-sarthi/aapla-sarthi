<?php
/**
 * Safe notification helper for Team E (§14, §18).
 *
 * Uses central config/mail.php when available, or local log/mail transport.
 * Never logs raw passwords or SMTP secrets.
 */
declare(strict_types=1);

function dist_send_notification(string $toEmail, string $subject, string $body): bool
{
    $cfg = dist_config()['mail'];
    $to  = trim($toEmail);
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }

    // Load central mail_config() if Team G merged config/mail.php.
    $centralMail = DIST_PROJECT_ROOT . '/config/mail.php';
    if (is_file($centralMail) && filesize($centralMail) > 0 && !function_exists('mail_config')) {
        require_once $centralMail;
    }

    $transport = strtolower((string) ($cfg['transport'] ?? 'log'));
    if ($transport === 'mail') {
        $from = (string) ($cfg['from_email'] ?: 'no-reply@aaplasarthi.in');
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . ($cfg['from_name'] ?? 'Aapla Sarthi') . ' <' . $from . '>',
        ];
        return @mail($to, $subject, $body, implode("\r\n", $headers));
    }

    // Safe development log transport (do not log activation URLs in production).
    $redactedBody = dist_is_dev() ? $body : '[redacted in non-development mode]';
    error_log(sprintf("[aapla-distributors mail:log] to=%s subject=%s\n%s", $to, $subject, $redactedBody));

    if (dist_is_dev()) {
        $logFile = DIST_ROOT . '/mail_dev.log';
        $entry = sprintf("[%s] TO: %s | SUBJECT: %s\n%s\n%s\n", date('c'), $to, $subject, $redactedBody, str_repeat('-', 50));
        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
    }

    return true;
}
