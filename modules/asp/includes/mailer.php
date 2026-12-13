<?php
/**
 * Support Email Notification Helper (Team C - Tejas Damse)
 *
 * Sends an email notification to the configured support email when a new
 * Authorised Service Provider (ASP) application is saved as pending.
 *
 * Supports:
 *   - 'smtp': Direct SMTP over TLS/SSL/plain (no external Composer dependency)
 *   - 'mail': PHP built-in mail()
 *   - 'log' : Safe local development log under modules/asp/logs/ (git-ignored)
 */
declare(strict_types=1);

/**
 * Resolves the configured support email (config.local.php -> env -> website_settings).
 */
function asp_resolve_support_email(PDO $pdo): string
{
    $cfg = asp_config()['mail'];
    $support = trim((string) ($cfg['support_email'] ?? ''));
    if ($support !== '' && filter_var($support, FILTER_VALIDATE_EMAIL)) {
        return $support;
    }

    // Optional integration with Team G's future website_settings table.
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
        // website_settings does not exist yet before Team G's later batches.
    }

    return '';
}

/**
 * Notifies the configured support email after a pending ASP application is saved.
 * Returns ['sent' => bool, 'mode' => string, 'message' => string].
 */
function asp_notify_support_new_application(PDO $pdo, array $application, int $applicationId): array
{
    $cfg = asp_config()['mail'];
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
            $s = $pdo->prepare('SELECT name FROM business_subcategories WHERE id = ?');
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

    $subject = sprintf(
        '[Aapla Sarthi] New Pending ASP Application #%d: %s',
        $applicationId,
        str_replace(["\r", "\n"], ' ', (string) $application['business_name'])
    );

    $bodyLines = [
        'A new Authorised Service Provider (ASP) application has been submitted and saved as PENDING.',
        '',
        'Application ID : #' . $applicationId,
        'Business Name  : ' . ($application['business_name'] ?? ''),
        'Category       : ' . $categoryDisplay,
        'Contact Person : ' . ($application['contact_person'] ?? ''),
        'Primary Phone  : ' . ($application['contact_number'] ?? ''),
        'Alt Phone      : ' . (($application['alt_contact'] ?? '') !== '' ? $application['alt_contact'] : 'Not provided'),
        'Email          : ' . ($application['email'] ?? ''),
        'Address        : ' . ($application['address'] ?? ''),
        'Pincode        : ' . ($application['pincode'] ?? ''),
        'Status         : pending',
        'Submitted At   : ' . date('Y-m-d H:i:s'),
        '',
        'Please review and approve or reject this application in the Admin ASP Review dashboard.',
    ];
    $body = implode("\r\n", $bodyLines);

    $fromEmail = trim((string) ($cfg['from_email'] ?? 'no-reply@aaplasarthi.in'));
    $fromName  = str_replace(["\r", "\n"], '', (string) ($cfg['from_name'] ?? 'Aapla Sarthi ASP Portal'));
    $replyTo   = filter_var((string) ($application['email'] ?? ''), FILTER_VALIDATE_EMAIL)
        ? (string) $application['email']
        : $fromEmail;
    $transport = strtolower((string) ($cfg['transport'] ?? 'log'));

    if ($transport === 'smtp') {
        $ok = asp_send_via_smtp($cfg['smtp'] ?? [], $fromEmail, $fromName, $to, $replyTo, $subject, $body, $err);
        asp_log_notification($ok ? 'smtp_sent' : 'smtp_failed', [
            'to'             => $to,
            'application_id' => $applicationId,
            'error'          => $err,
        ]);
        if (!$ok) {
            error_log("[aapla-asp] SMTP notification failed for ASP #{$applicationId}: {$err}");
        }
        return ['sent' => $ok, 'mode' => 'smtp', 'message' => $ok ? 'Sent via SMTP.' : $err];
    }

    if ($transport === 'mail') {
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . sprintf('%s <%s>', $fromName, $fromEmail),
            'Reply-To: ' . $replyTo,
        ];
        $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        asp_log_notification($ok ? 'mail_sent' : 'mail_failed', [
            'to'             => $to,
            'application_id' => $applicationId,
        ]);
        if (!$ok) {
            error_log("[aapla-asp] PHP mail() notification failed for ASP #{$applicationId}.");
        }
        return ['sent' => $ok, 'mode' => 'mail', 'message' => $ok ? 'Sent via mail().' : 'PHP mail() returned false.'];
    }

    // Default 'log' mode for local XAMPP dev without mail server.
    asp_log_notification('logged_local', [
        'to'             => $to,
        'subject'        => $subject,
        'application_id' => $applicationId,
    ]);
    return ['sent' => true, 'mode' => 'log', 'message' => 'Recorded in local ASP notification log.'];
}

/**
 * Minimal pure-PHP SMTP sender supporting STARTTLS / SSL / AUTH LOGIN.
 */
function asp_send_via_smtp(
    array $smtp,
    string $fromEmail,
    string $fromName,
    string $to,
    string $replyTo,
    string $subject,
    string $body,
    ?string &$errorOut = null
): bool {
    $host = trim((string) ($smtp['host'] ?? ''));
    $port = (int) ($smtp['port'] ?? 587);
    $enc  = strtolower(trim((string) ($smtp['encryption'] ?? 'tls')));
    $user = (string) ($smtp['username'] ?? '');
    $pass = (string) ($smtp['password'] ?? '');
    $timeout = max(3, (int) ($smtp['timeout'] ?? 10));

    if ($host === '' || $port <= 0) {
        $errorOut = 'SMTP host or port is missing.';
        return false;
    }

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout);
    if (!$fp) {
        $errorOut = "SMTP connect failed ({$errno}): {$errstr}";
        return false;
    }
    stream_set_timeout($fp, $timeout);

    $read = static function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $out;
    };
    $cmd = static function (string $command, array $expectCodes) use ($fp, $read, &$errorOut): bool {
        fwrite($fp, $command . "\r\n");
        $resp = $read();
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, $expectCodes, true)) {
            $errorOut = "SMTP error on '{$command}': " . trim($resp);
            return false;
        }
        return true;
    };

    try {
        $greeting = $read();
        if ((int) substr($greeting, 0, 3) !== 220) {
            $errorOut = 'Invalid SMTP greeting: ' . trim($greeting);
            return false;
        }
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        if (!$cmd("EHLO {$ehloHost}", [250])) return false;

        if ($enc === 'tls') {
            if (!$cmd('STARTTLS', [220])) return false;
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $errorOut = 'Unable to enable STARTTLS encryption.';
                return false;
            }
            if (!$cmd("EHLO {$ehloHost}", [250])) return false;
        }

        if ($user !== '') {
            if (!$cmd('AUTH LOGIN', [334])) return false;
            if (!$cmd(base64_encode($user), [334])) return false;
            if (!$cmd(base64_encode($pass), [235])) return false;
        }

        if (!$cmd("MAIL FROM:<{$fromEmail}>", [250])) return false;
        if (!$cmd("RCPT TO:<{$to}>", [250, 251])) return false;
        if (!$cmd('DATA', [354])) return false;

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = [
            'Date: ' . date('r'),
            'From: ' . sprintf('%s <%s>', $fromName, $fromEmail),
            'To: <' . $to . '>',
            'Reply-To: <' . $replyTo . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        // Dot-stuff body lines per RFC 5321
        $safeBody = preg_replace('/^\./m', '..', $body);
        fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $safeBody . "\r\n.\r\n");

        $dataResp = $read();
        if ((int) substr($dataResp, 0, 3) !== 250) {
            $errorOut = 'SMTP DATA rejected: ' . trim($dataResp);
            return false;
        }
        fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        fclose($fp);
    }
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
