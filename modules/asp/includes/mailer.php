<?php
/**
 * Support Email Notification Helper (Team C - Tejas Damse)
 *
 * Sends an email notification to the configured support email when a new
 * Authorised Service Provider (ASP) application is saved as pending.
 *
 * Supports:
 *   - 'smtp': Shared PHPMailer SMTP configuration via config/mail.php
 *   - 'log' : Safe local development log under modules/asp/logs/ (git-ignored)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/app.php';
require_once __DIR__ . '/../../../config/mail.php';

const ASP_DEFAULT_SUPPORT_EMAIL = 'support.aaplasarthi@gmail.com';

/**
 * Resolves the configured support email (MAIL_ADMIN_ADDRESS -> website_settings -> fallback).
 */
function asp_resolve_support_email(PDO $pdo): string
{
    $adminEmail = trim((string) env_value('MAIL_ADMIN_ADDRESS', ''));
    if ($adminEmail !== '' && filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        return $adminEmail;
    }

    // Read the optional ASP support recipient from Team G's shared settings table.
    try {
        $stmt = $pdo->prepare(
            "SELECT setting_value FROM website_settings WHERE setting_key IN ('asp_support_email', 'support_email') LIMIT 1"
        );
        $stmt->execute();
        $dbEmail = trim((string) $stmt->fetchColumn());
        if ($dbEmail !== '' && filter_var($dbEmail, FILTER_VALIDATE_EMAIL)) {
            return $dbEmail;
        }
    } catch (Throwable $e) {
        // Fall back to the shared environment setting if database settings are unavailable.
    }

    return ASP_DEFAULT_SUPPORT_EMAIL;
}

/**
 * Attempt to load PHPMailer if installed via Composer or bundled includes.
 */
function asp_try_load_phpmailer(): bool
{
    if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        return true;
    }

    $root = defined('AAPLA_SARTHI_ROOT') ? AAPLA_SARTHI_ROOT : dirname(__DIR__, 3);
    $candidates = [
        $root . '/vendor/autoload.php',
        $root . '/includes/PHPMailer/src/PHPMailer.php',
        $root . '/includes/phpmailer/src/PHPMailer.php',
    ];

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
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
    }

    return false;
}

/**
 * Notifies the configured support email after a pending ASP application is saved.
 * Returns ['sent' => bool, 'mode' => string, 'message' => string].
 */
function asp_notify_support_new_application(PDO $pdo, array $application, int $applicationId): array
{
    $to = asp_resolve_support_email($pdo);

    if ($to === '') {
        asp_log_notification('skipped_no_support_email', [
            'application_id' => $applicationId,
            'business_name'  => $application['business_name'] ?? '',
        ]);
        error_log("[aapla-asp] Support email is not configured; skipped alert for ASP #{$applicationId}.");
        return [
            'sent'    => false,
            'mode'    => 'unconfigured',
            'message' => 'Support email is not configured yet.',
        ];
    }

    $catName = '';
    $subName = '';
    try {
        if (!empty($application['category_id'])) {
            $s = $pdo->prepare('SELECT name FROM business_categories WHERE id = ?');
            $s->execute([(int) $application['category_id']]);
            $catName = (string) $s->fetchColumn();
        }
        if (!empty($application['subcategory_id'])) {
            $s = $pdo->prepare('SELECT name FROM business_categories WHERE id = ?');
            $s->execute([(int) $application['subcategory_id']]);
            $subName = (string) $s->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log("[aapla-asp] Failed category lookup for ASP #{$applicationId}: " . $e->getMessage());
    }

    $categoryDisplay = $catName !== '' ? $catName : 'N/A';
    if ($subName !== '') {
        $categoryDisplay .= ' / ' . $subName;
    }

    $businessName   = (string) ($application['business_name'] ?? '');
    $contactPerson  = (string) ($application['contact_person'] ?? '');
    $contactNumber  = (string) ($application['contact_number'] ?? '');
    $altContact     = (string) ($application['alt_contact'] ?? '');
    $applicantEmail = (string) ($application['email'] ?? '');
    $address        = (string) ($application['address'] ?? '');
    $city           = (string) ($application['city'] ?? '');
    $district       = (string) ($application['district'] ?? '');
    $pincode        = (string) ($application['pincode'] ?? '');
    $submittedAt    = date('Y-m-d H:i:s');

    $subject = sprintf(
        '[Aapla Sarthi] New Pending ASP Application #%d: %s',
        $applicationId,
        str_replace(["\r", "\n"], ' ', $businessName)
    );
    $subject = str_replace(["\r", "\n"], ' ', trim($subject));

    $bodyLines = [
        'A new Authorised Service Provider (ASP) application has been submitted and saved as PENDING.',
        '',
        'Application ID : #' . $applicationId,
        'Business Name  : ' . $businessName,
        'Category       : ' . $categoryDisplay,
        'Contact Person : ' . $contactPerson,
        'Primary Phone  : ' . $contactNumber,
        'Alt Phone      : ' . ($altContact !== '' ? $altContact : 'Not provided'),
        'Email          : ' . $applicantEmail,
        'Address        : ' . $address,
        'City / Town    : ' . $city,
        'District       : ' . $district,
        'Pincode        : ' . $pincode,
        'Status         : pending',
        'Submitted At   : ' . $submittedAt,
        '',
        'Please review and approve or reject this application in the Admin ASP Review dashboard.',
    ];
    $textBody = implode("\r\n", $bodyLines);

    if (!is_mail_configured()) {
        if (function_exists('log_email_delivery')) {
            log_email_delivery($pdo, $to, $subject, 'asp_application_submitted', 'failed', null, 'SMTP mail settings are not configured in .env.');
        }
        asp_log_notification('logged_local', [
            'to'             => $to,
            'subject'        => $subject,
            'application_id' => $applicationId,
        ]);
        return ['sent' => false, 'mode' => 'log', 'message' => 'Recorded in email_logs (SMTP not configured).'];
    }

    $esc = static fn(?string $val): string => function_exists('e')
        ? e($val)
        : htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
        . '<h2>New Pending ASP Application</h2>'
        . '<p>A new Authorised Service Provider (ASP) application has been submitted and saved as <strong>PENDING</strong>.</p>'
        . '<table cellpadding="6" cellspacing="0" border="1" style="border-collapse:collapse;">'
        . '<tr><th align="left">Application ID</th><td>#' . (int) $applicationId . '</td></tr>'
        . '<tr><th align="left">Business Name</th><td>' . $esc($businessName) . '</td></tr>'
        . '<tr><th align="left">Category</th><td>' . $esc($categoryDisplay) . '</td></tr>'
        . '<tr><th align="left">Contact Person</th><td>' . $esc($contactPerson) . '</td></tr>'
        . '<tr><th align="left">Primary Phone</th><td>' . $esc($contactNumber) . '</td></tr>'
        . '<tr><th align="left">Alt Phone</th><td>' . $esc($altContact !== '' ? $altContact : 'Not provided') . '</td></tr>'
        . '<tr><th align="left">Email</th><td>' . $esc($applicantEmail !== '' ? $applicantEmail : 'Not provided') . '</td></tr>'
        . '<tr><th align="left">Address</th><td>' . nl2br($esc($address)) . '</td></tr>'
        . '<tr><th align="left">City / Town</th><td>' . $esc($city) . '</td></tr>'
        . '<tr><th align="left">District</th><td>' . $esc($district) . '</td></tr>'
        . '<tr><th align="left">Pincode</th><td>' . $esc($pincode) . '</td></tr>'
        . '<tr><th align="left">Status</th><td>pending</td></tr>'
        . '<tr><th align="left">Submitted At</th><td>' . $esc($submittedAt) . '</td></tr>'
        . '</table>'
        . '<p>Please review and approve or reject this application in the Admin ASP Review dashboard.</p>'
        . '</body></html>';

    $mailCfg = mail_config();
    $rawFromAddress = trim((string) ($mailCfg['from']['address'] ?? ''));
    $fromEmail = filter_var($rawFromAddress, FILTER_VALIDATE_EMAIL) ? $rawFromAddress : 'no-reply@aaplasarthi.local';
    $fromName  = str_replace(["\r", "\n"], ' ', trim((string) ($mailCfg['from']['name'] ?? 'Aapla Sarthi')));
    $replyTo   = filter_var($applicantEmail, FILTER_VALIDATE_EMAIL) ? $applicantEmail : $fromEmail;
    $replyTo   = str_replace(["\r", "\n"], '', trim($replyTo));
    $password  = (string) ($mailCfg['password'] ?? '');

    try {
        if (!asp_try_load_phpmailer()) {
            throw new RuntimeException('PHPMailer library is not available.');
        }

        $mailerClass = '\\PHPMailer\\PHPMailer\\PHPMailer';
        $mail = new $mailerClass(true);
        $mail->CharSet = 'UTF-8';

        $host = trim((string) ($mailCfg['host'] ?? ''));
        $port = (int) ($mailCfg['port'] ?? 587);
        $username = (string) ($mailCfg['username'] ?? '');
        $encryption = strtolower(trim((string) ($mailCfg['encryption'] ?? 'tls')));

        if ($host !== '') {
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = $port > 0 ? $port : 587;
            $mail->SMTPAuth = ($username !== '');
            $mail->Username = $username;
            $mail->Password = $password;
            if ($encryption === 'ssl') {
                $mail->SMTPSecure = 'ssl';
            } elseif ($encryption === 'tls') {
                $mail->SMTPSecure = 'tls';
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }
        }

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($to);
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
            $mail->addReplyTo($replyTo);
        }
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = $textBody;

        $mail->send();
        if (function_exists('log_email_delivery')) {
            log_email_delivery($pdo, $to, $subject, 'asp_application_submitted', 'sent');
        }
        asp_log_notification('smtp_sent', [
            'to'             => $to,
            'application_id' => $applicationId,
        ]);
        return ['sent' => true, 'mode' => 'smtp', 'message' => 'Sent via SMTP.'];
    } catch (Throwable $e) {
        $err = str_replace(["\r", "\n"], ' ', $e->getMessage());
        if ($password !== '' && str_contains($err, $password)) {
            $err = str_replace($password, '[REDACTED]', $err);
        }
        if (function_exists('log_email_delivery')) {
            log_email_delivery($pdo, $to, $subject, 'asp_application_submitted', 'failed', null, $err !== '' ? $err : 'SMTP send failed.');
        }
        asp_log_notification('smtp_failed', [
            'to'             => $to,
            'application_id' => $applicationId,
            'error'          => $err,
        ]);
        error_log("[aapla-asp] SMTP notification failed for ASP #{$applicationId}: {$err}");
        return ['sent' => false, 'mode' => 'smtp', 'message' => $err !== '' ? $err : 'Failed to send SMTP notification.'];
    }
}

/**
 * Send central logged email to an ASP applicant when review status changes.
 */
function asp_notify_applicant_status_update(
    PDO $pdo,
    array $aspRow,
    string $newStatus,
    ?string $aspCode = null,
    ?string $reason = null,
    ?int $userId = null,
    ?string $activationToken = null
): bool {
    $to = trim((string) ($aspRow['email'] ?? ''));
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    $notifLib = (defined('ASP_PROJECT_ROOT') ? ASP_PROJECT_ROOT : dirname(__DIR__, 3)) . '/modules/notifications/includes/notifications_lib.php';
    if (is_file($notifLib)) {
        require_once $notifLib;
    }
    if (!function_exists('send_logged_email')) {
        return false;
    }

    $biz = (string) ($aspRow['business_name'] ?? 'Service Provider');
    $contact = (string) ($aspRow['contact_person'] ?? $biz);
    $statusLabel = ucfirst($newStatus);
    $subject = "Aapla Sarthi ASP Application Update: {$statusLabel} - {$biz}";

    $lines = [
        "Hello {$contact},",
        '',
        "Your Authorised Service Provider (ASP) application for \"{$biz}\" is now: {$statusLabel}.",
    ];
    if ($aspCode) {
        $lines[] = "Assigned ASP Code: {$aspCode}";
    }
    if ($reason !== null && $reason !== '') {
        $lines[] = "Notes: {$reason}";
    }
    if ($activationToken !== null && $activationToken !== '') {
        $lines[] = '';
        $lines[] = 'Use the link below within 48 hours to set your ASP portal password:';
        $lines[] = (function_exists('app_url') ? app_url('reset_password.php?token=' . urlencode($activationToken)) : 'reset_password.php?token=' . urlencode($activationToken));
    }
    $lines[] = '';
    $lines[] = 'Warm regards,';
    $lines[] = 'Aapla Sarthi Team';

    return send_logged_email(
        $pdo,
        $to,
        $contact,
        $subject,
        implode("\n", $lines),
        'asp_status_' . strtolower($newStatus),
        $userId
    );
}

function asp_log_notification(string $event, array $payload): void
{
    $dir = ASP_ROOT . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $entry = json_encode([
        'ts'    => date('c'),
        'event' => $event,
        'data'  => $payload,
    ], JSON_UNESCAPED_SLASHES);
    if ($entry !== false) {
        @file_put_contents($dir . '/mail_notifications.jsonl', $entry . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
