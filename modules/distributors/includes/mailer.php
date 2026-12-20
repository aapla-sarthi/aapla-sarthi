<?php
/**
 * Safe notification helper for Team E (§14, §18).
 *
 * Supports:
 *   - Central PHPMailer SMTP configuration (config/mail.php + includes/PHPMailer/src/)
 *   - Central Admin-managed email templates (modules/admin/includes/email_templates_lib.php)
 *   - Email delivery auditing to email_logs when available
 *   - Local development log fallback without leaking tokens in non-dev environments
 */
declare(strict_types=1);

/**
 * Resolve the Admin recipient email from central env, website_settings, or local config.
 */
function dist_resolve_admin_email(?PDO $pdo = null, ?SchemaAdapter $schema = null): string
{
    $envAdmin = function_exists('env_value')
        ? trim((string) env_value('MAIL_ADMIN_ADDRESS', ''))
        : trim((string) (getenv('MAIL_ADMIN_ADDRESS') ?: getenv('AAPLA_ADMIN_EMAIL') ?: ''));
    if ($envAdmin !== '' && filter_var($envAdmin, FILTER_VALIDATE_EMAIL) !== false) {
        return $envAdmin;
    }

    if ($pdo !== null && $schema !== null && $schema->hasTable('website_settings')) {
        try {
            $stmt = $pdo->query(
                "SELECT setting_value FROM website_settings
                 WHERE setting_key IN ('admin_email', 'support_email')
                 ORDER BY FIELD(setting_key, 'admin_email', 'support_email')
                 LIMIT 2"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $val) {
                $candidate = trim((string) $val);
                if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                    return $candidate;
                }
            }
        } catch (Throwable $e) {
            error_log('[aapla-distributors mail] website_settings lookup failed: ' . $e->getMessage());
        }
    }

    return (string) dist_config()['mail']['admin_email'];
}

/**
 * Load bundled PHPMailer classes if available in central includes/ or vendor/.
 */
function dist_load_phpmailer(): bool
{
    if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        return true;
    }

    $candidates = [
        DIST_PROJECT_ROOT . '/vendor/autoload.php',
        DIST_PROJECT_ROOT . '/includes/PHPMailer/src/PHPMailer.php',
        DIST_PROJECT_ROOT . '/includes/phpmailer/src/PHPMailer.php',
    ];

    foreach ($candidates as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        require_once $path;
        if (str_ends_with($path, 'PHPMailer.php')) {
            $dir = dirname($path);
            foreach (['Exception.php', 'SMTP.php'] as $dep) {
                if (is_file($dir . '/' . $dep)) {
                    require_once $dir . '/' . $dep;
                }
            }
        }
        if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
            return true;
        }
    }

    return false;
}

/**
 * Record email send outcome into central email_logs when the table is present.
 */
function dist_log_email_record(
    ?PDO $pdo,
    ?SchemaAdapter $schema,
    string $toEmail,
    string $subject,
    string $emailType,
    string $status,
    ?string $errorMessage = null,
    ?int $userId = null
): void {
    if ($pdo === null || $schema === null || !$schema->hasTable('email_logs')) {
        return;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO email_logs (recipient_email, user_id, subject, email_type, status, error_message, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            mb_substr($toEmail, 0, 190),
            $userId,
            mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 255),
            mb_substr($emailType !== '' ? $emailType : 'notification', 0, 100),
            in_array($status, ['pending', 'sent', 'failed'], true) ? $status : 'failed',
            $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
            $status === 'sent' ? date('Y-m-d H:i:s') : null,
        ]);
    } catch (Throwable $e) {
        error_log('[aapla-distributors email_logs] ' . $e->getMessage());
    }
}

/**
 * Send notification via central PHPMailer SMTP (when configured), PHP mail(), or safe dev log.
 */
function dist_send_notification(
    string $toEmail,
    string $subject,
    string $body,
    ?PDO $pdo = null,
    ?SchemaAdapter $schema = null,
    string $emailType = 'distributor_notification',
    ?int $userId = null
): bool {
    $cfg = dist_config()['mail'];
    $to  = trim($toEmail);
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }

    $cleanSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));

    $centralMail = DIST_PROJECT_ROOT . '/config/mail.php';
    if (is_file($centralMail) && filesize($centralMail) > 0 && !function_exists('mail_config')) {
        require_once $centralMail;
    }

    $transport = strtolower((string) ($cfg['transport'] ?? 'auto'));
    $centralSmtp = function_exists('mail_config') ? (array) mail_config() : [];
    $smtpUser = trim((string) ($centralSmtp['username'] ?? ''));
    $smtpPass = (string) ($centralSmtp['password'] ?? '');
    $smtpReady = function_exists('is_mail_configured')
        && is_mail_configured()
        && $smtpUser !== ''
        && strtolower($smtpUser) !== 'yourgmail@gmail.com'
        && $smtpPass !== '';

    $shouldTrySmtp = ($transport === 'smtp' && $smtpReady)
        || ($transport !== 'log' && $transport !== 'mail' && $smtpReady);

    if ($shouldTrySmtp && dist_load_phpmailer()) {
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = (string) ($centralSmtp['host'] ?? '');
            $mail->Port       = (int) ($centralSmtp['port'] ?? 587);
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $enc = strtolower((string) ($centralSmtp['encryption'] ?? 'tls'));
            if ($enc === 'ssl') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($enc === 'tls') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            }
            $mail->Timeout    = 10;
            $mail->CharSet    = 'UTF-8';
            $fromAddr = (string) ($centralSmtp['from']['address'] ?? $cfg['from_email'] ?: 'no-reply@aaplasarthi.in');
            $fromName = (string) ($centralSmtp['from']['name'] ?? $cfg['from_name'] ?? 'Aapla Sarthi');
            $mail->setFrom($fromAddr, $fromName);
            $mail->addAddress($to);
            $mail->Subject = $cleanSubject;
            $mail->Body    = $body;
            $mail->isHTML(false);
            $mail->send();

            dist_log_email_record($pdo, $schema, $to, $cleanSubject, $emailType, 'sent', null, $userId);
            return true;
        } catch (Throwable $e) {
            error_log('[aapla-distributors smtp] ' . $e->getMessage());
            dist_log_email_record($pdo, $schema, $to, $cleanSubject, $emailType, 'failed', $e->getMessage(), $userId);
            return false;
        }
    }

    if ($transport === 'mail') {
        $from = (string) ($cfg['from_email'] ?: 'no-reply@aaplasarthi.in');
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . ($cfg['from_name'] ?? 'Aapla Sarthi') . ' <' . $from . '>',
        ];
        $ok = @mail($to, $cleanSubject, $body, implode("\r\n", $headers));
        dist_log_email_record($pdo, $schema, $to, $cleanSubject, $emailType, $ok ? 'sent' : 'failed', $ok ? null : 'PHP mail() returned false', $userId);
        return $ok;
    }

    // Safe development log transport (do not log activation URLs in production).
    $redactedBody = dist_is_dev() ? $body : '[redacted in non-development mode]';
    error_log(sprintf("[aapla-distributors mail:log] to=%s subject=%s\n%s", $to, $cleanSubject, $redactedBody));

    if (dist_is_dev()) {
        $logFile = DIST_ROOT . '/mail_dev.log';
        $entry = sprintf("[%s] TO: %s | SUBJECT: %s\n%s\n%s\n", date('c'), $to, $cleanSubject, $redactedBody, str_repeat('-', 50));
        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
    }

    dist_log_email_record(
        $pdo,
        $schema,
        $to,
        $cleanSubject,
        $emailType,
        'pending',
        'Development log fallback (email was not delivered via SMTP)',
        $userId
    );
    return false;
}

/**
 * Send notification using Admin-configurable email templates when website_settings & central lib are present.
 */
function dist_send_templated_notification(
    PDO $pdo,
    SchemaAdapter $schema,
    string $toEmail,
    string $templateEvent,
    array $values,
    string $fallbackSubject,
    string $fallbackBody,
    ?int $userId = null
): bool {
    $subject = $fallbackSubject;
    $body    = $fallbackBody;

    $tplLib = DIST_PROJECT_ROOT . '/modules/admin/includes/email_templates_lib.php';
    if ($schema->hasTable('website_settings') && is_file($tplLib)) {
        try {
            require_once $tplLib;
            if (function_exists('email_template')) {
                $rendered = email_template($pdo, $templateEvent, $values);
                if ($rendered === null) {
                    // Admin explicitly disabled this optional email notification.
                    return false;
                }
                if (!empty($rendered['subject']) && !empty($rendered['body'])) {
                    $subject = (string) $rendered['subject'];
                    $body    = (string) $rendered['body'];
                }
            }
        } catch (Throwable $e) {
            error_log('[aapla-distributors email_template] ' . $e->getMessage());
        }
    }

    return dist_send_notification($toEmail, $subject, $body, $pdo, $schema, $templateEvent, $userId);
}
