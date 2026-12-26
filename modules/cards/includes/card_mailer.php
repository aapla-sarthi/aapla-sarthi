<?php
/**
 * Aapla Sarthi - Lightweight SMTP Mailer with PDF Attachment (Team B - Member 4)
 *
 * Reads SMTP credentials exclusively from config/mail.php (mail_config()).
 */

declare(strict_types=1);

$cardsMailerRoot = defined('PROJECT_ROOT') ? PROJECT_ROOT : dirname(__DIR__, 3);
require_once $cardsMailerRoot . '/config/mail.php';

if (!function_exists('cards_smtp_read_response')) {
    function cards_smtp_read_response($socket): string
    {
        $response = '';
        while (!feof($socket)) {
            $line = fgets($socket, 515);
            if ($line === false) {
                break;
            }
            $response .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        return $response;
    }
}

if (!function_exists('cards_smtp_command')) {
    function cards_smtp_command($socket, string $command, array $expectedCodes): bool
    {
        if (fwrite($socket, $command . "\r\n") === false) {
            return false;
        }
        $resp = cards_smtp_read_response($socket);
        $code = (int) substr(trim($resp), 0, 3);
        return in_array($code, $expectedCodes, true);
    }
}

if (!function_exists('cards_send_smtp_email_with_pdf')) {
    /**
     * Send an email (with optional PDF attachment) using central send_logged_email() + config/mail.php
     * and record the outcome in email_logs.
     */
    function cards_send_smtp_email_with_pdf(
        string $toEmail,
        string $toName,
        string $subject,
        string $bodyText,
        ?string $pdfAbsolutePath = null,
        string $attachmentName = 'Aapla-Sarthi-Card.pdf',
        string $emailType = 'card_notification',
        ?int $userId = null
    ): bool {
        $toEmail = trim($toEmail);
        $cardsRoot = defined('PROJECT_ROOT') ? PROJECT_ROOT : dirname(__DIR__, 3);
        $notifLib = $cardsRoot . '/modules/notifications/includes/notifications_lib.php';
        if (is_file($notifLib)) {
            require_once $notifLib;
            if (function_exists('send_logged_email') && function_exists('get_db_connection')) {
                try {
                    $attachments = [];
                    if ($pdfAbsolutePath !== null && is_file($pdfAbsolutePath) && is_readable($pdfAbsolutePath)) {
                        $safeAttach = preg_replace('/[^A-Za-z0-9._-]/', '_', $attachmentName) ?: 'card.pdf';
                        $attachments[] = ['path' => $pdfAbsolutePath, 'name' => $safeAttach];
                    }
                    return send_logged_email(
                        get_db_connection(),
                        $toEmail,
                        $toName,
                        $subject,
                        $bodyText,
                        $emailType,
                        $userId,
                        null,
                        $attachments
                    );
                } catch (Throwable $e) {
                    error_log('[Cards Mailer] Central send_logged_email error: ' . $e->getMessage());
                    return false;
                }
            }
        }

        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (!is_mail_configured()) {
            return false;
        }

        $cfg        = mail_config();
        $host       = (string) $cfg['host'];
        $port       = (int) $cfg['port'];
        $username   = (string) $cfg['username'];
        $password   = (string) $cfg['password'];
        $encryption = (string) $cfg['encryption'];
        $fromEmail  = (string) $cfg['from']['address'];
        $fromName   = (string) $cfg['from']['name'];

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 10);
        if (!$socket) {
            return false;
        }

        stream_set_timeout($socket, 10);

        $greeting = cards_smtp_read_response($socket);
        if ((int) substr(trim($greeting), 0, 3) !== 220) {
            fclose($socket);
            return false;
        }

        $ehloHost = $_SERVER['SERVER_NAME'] ?? 'localhost';
        if (!cards_smtp_command($socket, 'EHLO ' . $ehloHost, [250])) {
            fclose($socket);
            return false;
        }

        if ($encryption === 'tls') {
            if (!cards_smtp_command($socket, 'STARTTLS', [220])) {
                fclose($socket);
                return false;
            }
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return false;
            }
            if (!cards_smtp_command($socket, 'EHLO ' . $ehloHost, [250])) {
                fclose($socket);
                return false;
            }
        }

        if ($username !== '' && $password !== '') {
            if (
                !cards_smtp_command($socket, 'AUTH LOGIN', [334])
                || !cards_smtp_command($socket, base64_encode($username), [334])
                || !cards_smtp_command($socket, base64_encode($password), [235])
            ) {
                fclose($socket);
                return false;
            }
        }

        if (
            !cards_smtp_command($socket, 'MAIL FROM:<' . $fromEmail . '>', [250])
            || !cards_smtp_command($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251])
            || !cards_smtp_command($socket, 'DATA', [354])
        ) {
            fclose($socket);
            return false;
        }

        $boundary = '==AaplaSarthi_' . bin2hex(random_bytes(8));
        $safeSubject = str_replace(["\r", "\n"], '', $subject);
        $safeFromName = str_replace(["\r", "\n", '"'], '', $fromName);
        $safeToName = str_replace(["\r", "\n", '"'], '', $toName);

        $headers  = "From: \"{$safeFromName}\" <{$fromEmail}>\r\n";
        $headers .= "To: \"{$safeToName}\" <{$toEmail}>\r\n";
        $headers .= "Subject: {$safeSubject}\r\n";
        $headers .= "Date: " . date(DATE_RFC2822) . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";

        $message  = "--{$boundary}\r\n";
        $message .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $message .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $message .= $bodyText . "\r\n\r\n";

        if ($pdfAbsolutePath !== null && is_file($pdfAbsolutePath) && is_readable($pdfAbsolutePath)) {
            $pdfBytes = @file_get_contents($pdfAbsolutePath);
            if ($pdfBytes !== false && $pdfBytes !== '') {
                $safeAttach = preg_replace('/[^A-Za-z0-9._-]/', '_', $attachmentName) ?: 'card.pdf';
                $message .= "--{$boundary}\r\n";
                $message .= "Content-Type: application/pdf; name=\"{$safeAttach}\"\r\n";
                $message .= "Content-Transfer-Encoding: base64\r\n";
                $message .= "Content-Disposition: attachment; filename=\"{$safeAttach}\"\r\n\r\n";
                $message .= chunk_split(base64_encode($pdfBytes)) . "\r\n";
            }
        }

        $message .= "--{$boundary}--\r\n";

        // Dot-stuffing per RFC 5321
        $payload = str_replace("\r\n.", "\r\n..", $headers . $message) . "\r\n.";
        $sent = cards_smtp_command($socket, $payload, [250]);

        cards_smtp_command($socket, 'QUIT', [221]);
        fclose($socket);

        return $sent;
    }
}

if (!function_exists('cards_send_paid_membership_email')) {
    /**
     * Send the Aapla Suvidha Digital Membership confirmation email with the
     * two-sided PDF card attachment, selected package name, 365-day validity,
     * and "NOT AN INSURANCE CARD" notice.
     */
    function cards_send_paid_membership_email(array $card, ?string $pdfAbsolutePath = null, ?PDO $pdo = null): bool
    {
        $recipientEmail = trim((string) ($card['email'] ?? ''));
        if ($recipientEmail === '') {
            return false;
        }

        require_once __DIR__ . '/plans.php';
        require_once __DIR__ . '/card_pdf_helper.php';

        $plan         = cards_resolve_card_plan_details($card, $pdo);
        $isDiagnostic = (($card['card_type'] ?? '') === 'diagnostic');
        $packageName  = (string) ($plan['name'] ?? 'Aapla Suvidha Membership');
        $fullName     = trim((string) ($card['full_name'] ?? 'Member'));
        $cardNumber   = trim((string) ($card['card_number'] ?? ''));
        $expiryDate   = !empty($card['expiry_date'])
            ? paid_date((string) $card['expiry_date'])
            : ($isDiagnostic ? '6 months (180 days) from activation' : '365 days from activation');
        $validityText = $isDiagnostic ? '6 Months (180 Days)' : '365 Days';

        $subject = 'Your Aapla Suvidha Digital Membership Card - ' . $packageName;
        $body    = "Hello {$fullName},\n\n"
            . "Welcome to Aapla Suvidha Digital Membership!\n\n"
            . "Selected Package: {$packageName}\n"
            . "Membership ID: {$cardNumber}\n"
            . "Validity: {$validityText} (Valid Till: {$expiryDate})\n\n"
            . "How to Use: Show your digital card (Front & Back PDF attached) with Membership ID and photo at participating partner businesses for unlimited discount opportunities. No wallet balance or recharge is required.\n\n"
            . "IMPORTANT: THIS IS NOT AN INSURANCE CARD.\n\n"
            . "Warm regards,\nAapla Sarthi Team";

        $attachName = ($cardNumber !== '' ? $cardNumber : 'Aapla-Suvidha-Card') . '.pdf';

        return cards_send_smtp_email_with_pdf(
            $recipientEmail,
            $fullName,
            $subject,
            $body,
            $pdfAbsolutePath,
            $attachName
        );
    }
}
