<?php
/**
 * Safe notification & logged email helper for Team E (§14, §18).
 *
 * Uses central send_logged_email() + config/mail.php + email_logs when configured,
 * and falls back safely to dev logging when SMTP is unconfigured without ever logging
 * SMTP credentials or plaintext passwords.
 */
declare(strict_types=1);

function dist_send_notification(
    string $toEmail,
    string $subject,
    string $body,
    string $emailType = 'distributor_notification',
    ?int $userId = null
): bool {
    $cfg = dist_config()['mail'];
    $to  = trim($toEmail);
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }

    $centralMail = DIST_PROJECT_ROOT . '/config/mail.php';
    if (is_file($centralMail) && filesize($centralMail) > 0 && !function_exists('mail_config')) {
        require_once $centralMail;
    }

    $notifLib = DIST_PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
    if (is_file($notifLib)) {
        require_once $notifLib;
    }

    if (function_exists('send_logged_email') && function_exists('get_db_connection')) {
        try {
            $pdo = isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO ? $GLOBALS['pdo'] : get_db_connection();
            if (function_exists('is_mail_configured') && is_mail_configured()) {
                return send_logged_email($pdo, $to, $to, $subject, $body, $emailType, $userId);
            }
            // SMTP not configured in .env: still log failed/unconfigured attempt in central email_logs (never leak raw tokens in error_message).
            if (function_exists('log_email_delivery')) {
                log_email_delivery($pdo, $to, $subject, $emailType, 'failed', $userId, 'SMTP mail settings are not configured in .env.');
            }
        } catch (Throwable $e) {
            error_log('[aapla-distributors mail:central] ' . $e->getMessage());
        }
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

    $redactedBody = dist_is_dev() ? $body : '[redacted in non-development mode]';
    error_log(sprintf("[aapla-distributors mail:log] to=%s subject=%s\n%s", $to, $subject, $redactedBody));

    if (dist_is_dev()) {
        $logFile = DIST_ROOT . '/mail_dev.log';
        $entry = sprintf("[%s] TO: %s | SUBJECT: %s\n%s\n%s\n", date('c'), $to, $subject, $redactedBody, str_repeat('-', 50));
        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
    }

    return true;
}
