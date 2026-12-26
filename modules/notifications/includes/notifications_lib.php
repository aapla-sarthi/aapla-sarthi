<?php
/**
 * Aapla Sarthi - Shared Notifications & Logged Email Delivery Helpers (Team G)
 *
 * Uses central tables:
 * - notifications (user_id, title, message, notification_type, is_read, read_at, related_reference)
 * - email_logs    (recipient_email, user_id, subject, email_type, status, error_message, sent_at)
 *
 * Every user-facing read/mark operation strictly binds user_id to prevent IDOR.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../config/app.php';
require_once __DIR__ . '/../../../config/db.php';
require_once __DIR__ . '/../../../config/security.php';
require_once __DIR__ . '/../../../config/auth.php';
require_once __DIR__ . '/../../../config/mail.php';

prevent_direct_file_access(__FILE__);

if (!function_exists('notifications_allowed_types')) {
    /**
     * Canonical notification types for filtering and display.
     *
     * @return array<string, string>
     */
    function notifications_allowed_types(): array
    {
        return [
            'general'    => 'General',
            'account'    => 'Account',
            'card'       => 'Card',
            'payment'    => 'Payment',
            'commission' => 'Commission',
            'discount'   => 'Discount',
            'approval'   => 'Approval',
            'support'    => 'Support',
            'system'     => 'System',
        ];
    }
}

if (!function_exists('notifications_create')) {
    /**
     * Create an in-app notification for a single user.
     */
    function notifications_create(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null
    ): int {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Valid user ID is required to create a notification.');
        }

        $cleanTitle = mb_substr(trim(str_replace("\0", '', $title)), 0, 200);
        $cleanMsg   = mb_substr(trim(str_replace("\0", '', $message)), 0, 5000);
        $cleanType  = mb_substr(strtolower(trim($type)) ?: 'general', 0, 50);
        $cleanRef   = $relatedReference !== null && trim($relatedReference) !== ''
            ? mb_substr(trim($relatedReference), 0, 255)
            : null;

        if ($cleanTitle === '' || $cleanMsg === '') {
            throw new InvalidArgumentException('Notification title and message are required.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, title, message, notification_type, is_read, related_reference)
             VALUES (:uid, :title, :msg, :type, 0, :ref)'
        );
        $stmt->execute([
            ':uid'   => $userId,
            ':title' => $cleanTitle,
            ':msg'   => $cleanMsg,
            ':type'  => $cleanType,
            ':ref'   => $cleanRef,
        ]);

        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('create_notification')) {
    /**
     * Canonical alias for creating an in-app notification in notifications.
     */
    function create_notification(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null
    ): int {
        return notifications_create($pdo, $userId, $title, $message, $type, $relatedReference);
    }
}

if (!function_exists('notifications_create_unique')) {
    /**
     * Idempotently create a notification if no record already exists for the same user, type, and reference.
     * Safe for retryable flows (payments, webhooks, scheduled transitions).
     */
    function notifications_create_unique(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null
    ): int {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $cleanType = mb_substr(strtolower(trim($type)) ?: 'general', 0, 50);
            $cleanRef = $relatedReference !== null && trim($relatedReference) !== ''
                ? mb_substr(trim($relatedReference), 0, 255)
                : null;
            if ($cleanRef !== null) {
                $chk = $pdo->prepare(
                    'SELECT id FROM notifications
                     WHERE user_id = :uid AND notification_type = :type AND related_reference = :ref
                     LIMIT 1'
                );
                $chk->execute([':uid' => $userId, ':type' => $cleanType, ':ref' => $cleanRef]);
                $existingId = $chk->fetchColumn();
                if ($existingId !== false) {
                    return (int) $existingId;
                }
            }
            return notifications_create($pdo, $userId, $title, $message, $cleanType, $cleanRef);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Notifications] notifications_create_unique failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notifications_safe_notify')) {
    /**
     * Non-throwing wrapper to notify a user or all active admins without failing the caller's transaction.
     */
    function notifications_safe_notify(
        PDO $pdo,
        ?int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null,
        bool $uniqueByReference = true
    ): int {
        try {
            if ($userId === null || $userId <= 0) {
                return 0;
            }
            return $uniqueByReference
                ? notifications_create_unique($pdo, $userId, $title, $message, $type, $relatedReference)
                : notifications_create($pdo, $userId, $title, $message, $type, $relatedReference);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Notifications] safe_notify skipped: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notifications_safe_notify_admins')) {
    /**
     * Non-throwing wrapper to notify all active administrators.
     */
    function notifications_safe_notify_admins(
        PDO $pdo,
        string $title,
        string $message,
        string $type = 'system',
        ?string $relatedReference = null
    ): int {
        try {
            $stmt = $pdo->query(
                "SELECT DISTINCT u.id
                 FROM users u
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE u.status = 'active' AND r.name = 'admin' AND r.is_active = 1"
            );
            $count = 0;
            foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : []) as $adminUid) {
                if (notifications_create_unique($pdo, (int) $adminUid, $title, $message, $type, $relatedReference) > 0) {
                    $count++;
                }
            }
            return $count;
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Notifications] safe_notify_admins skipped: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notifications_broadcast_role')) {
    /**
     * Create notifications for all active users with a given role (or 'all' active users).
     *
     * @return int Number of notifications inserted.
     */
    function notifications_broadcast_role(
        PDO $pdo,
        string $roleName,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null
    ): int {
        $role = strtolower(trim($roleName));
        if ($role === 'all') {
            $stmt = $pdo->query("SELECT id FROM users WHERE status = 'active'");
            $userIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } else {
            if (!is_valid_role($role)) {
                throw new InvalidArgumentException('Unknown target role.');
            }
            $stmt = $pdo->prepare(
                "SELECT DISTINCT u.id
                 FROM users u
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE u.status = 'active'
                   AND r.name = :role
                   AND r.is_active = 1"
            );
            $stmt->execute([':role' => $role]);
            $userIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        }

        $count = 0;
        foreach ($userIds as $uid) {
            notifications_create($pdo, (int) $uid, $title, $message, $type, $relatedReference);
            $count++;
        }
        return $count;
    }
}

if (!function_exists('notifications_unread_count')) {
    /**
     * Count unread notifications strictly for the given user.
     */
    function notifications_unread_count(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0');
        $stmt->execute([':uid' => $userId]);
        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('notifications_count_for_user')) {
    /**
     * Count notifications strictly for one user, optionally filtered by read state and type.
     */
    function notifications_count_for_user(PDO $pdo, int $userId, string $filter = 'all', string $type = ''): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $where = ['user_id = :uid'];
        $params = [':uid' => $userId];

        if ($filter === 'unread') {
            $where[] = 'is_read = 0';
        } elseif ($filter === 'read') {
            $where[] = 'is_read = 1';
        }
        if ($type !== '') {
            $where[] = 'notification_type = :type';
            $params[':type'] = $type;
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('notifications_list_for_user')) {
    /**
     * Retrieve paginated notifications strictly for one user.
     *
     * @return array<int, array<string, mixed>>
     */
    function notifications_list_for_user(
        PDO $pdo,
        int $userId,
        string $filter = 'all',
        string $type = '',
        int $limit = 20,
        int $offset = 0
    ): array {
        if ($userId <= 0) {
            return [];
        }
        $where = ['user_id = :uid'];
        $params = [':uid' => $userId];

        if ($filter === 'unread') {
            $where[] = 'is_read = 0';
        } elseif ($filter === 'read') {
            $where[] = 'is_read = 1';
        }
        if ($type !== '') {
            $where[] = 'notification_type = :type';
            $params[':type'] = $type;
        }

        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);

        $stmt = $pdo->prepare(
            'SELECT id, user_id, title, message, notification_type, is_read, read_at, related_reference, created_at
             FROM notifications
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY is_read ASC, created_at DESC, id DESC
             LIMIT ' . $safeLimit . ' OFFSET ' . $safeOffset
        );
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }
}

if (!function_exists('notifications_find_for_user')) {
    /**
     * Fetch a single notification only if owned by $userId (IDOR protection).
     */
    function notifications_find_for_user(PDO $pdo, int $notificationId, int $userId): ?array
    {
        if ($notificationId <= 0 || $userId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT id, user_id, title, message, notification_type, is_read, read_at, related_reference, created_at
             FROM notifications
             WHERE id = :id AND user_id = :uid
             LIMIT 1'
        );
        $stmt->execute([':id' => $notificationId, ':uid' => $userId]);
        return $stmt->fetch() ?: null;
    }
}

if (!function_exists('notifications_mark_read')) {
    /**
     * Mark one notification as read only if it belongs to $userId.
     */
    function notifications_mark_read(PDO $pdo, int $notificationId, int $userId): bool
    {
        if ($notificationId <= 0 || $userId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1, read_at = COALESCE(read_at, NOW())
             WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute([':id' => $notificationId, ':uid' => $userId]);
        return $stmt->rowCount() > 0;
    }
}

if (!function_exists('notifications_mark_all_read')) {
    /**
     * Mark all unread notifications for $userId as read.
     */
    function notifications_mark_all_read(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1, read_at = NOW()
             WHERE user_id = :uid AND is_read = 0'
        );
        $stmt->execute([':uid' => $userId]);
        return $stmt->rowCount();
    }
}

if (!function_exists('notifications_load_phpmailer')) {
    /**
     * Load bundled PHPMailer classes if not already loaded.
     */
    function notifications_load_phpmailer(): bool
    {
        if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
            return true;
        }

        $baseDir = AAPLA_SARTHI_ROOT . '/includes/PHPMailer/src';
        foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $file) {
            $path = $baseDir . '/' . $file;
            if (!is_file($path) || !is_readable($path)) {
                return false;
            }
            require_once $path;
        }

        return class_exists('\\PHPMailer\\PHPMailer\\PHPMailer');
    }
}

if (!function_exists('log_email_delivery')) {
    /**
     * Record an email attempt into the central email_logs table.
     */
    function log_email_delivery(
        PDO $pdo,
        string $recipientEmail,
        string $subject,
        string $emailType,
        string $status,
        ?int $userId = null,
        ?string $errorMessage = null
    ): int {
        $safeStatus = in_array($status, ['pending', 'sent', 'failed'], true) ? $status : 'failed';
        $safeType = mb_substr(trim($emailType) ?: 'general', 0, 100);

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO email_logs (recipient_email, user_id, subject, email_type, status, error_message, sent_at)
                 VALUES (:email, :uid, :subject, :type, :status, :err, :sent_at)'
            );
            $stmt->execute([
                ':email'   => mb_substr(trim($recipientEmail), 0, 190),
                ':uid'     => ($userId !== null && $userId > 0) ? $userId : null,
                ':subject' => mb_substr(trim(str_replace(["\r", "\n"], ' ', $subject)), 0, 255),
                ':type'    => $safeType,
                ':status'  => $safeStatus,
                ':err'     => $errorMessage !== null ? mb_substr($errorMessage, 0, 2000) : null,
                ':sent_at' => $safeStatus === 'sent' ? date('Y-m-d H:i:s') : null,
            ]);
            return (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi EmailLog] Failed to write email_logs: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('send_logged_email')) {
    /**
     * Send an email using config/mail.php + bundled PHPMailer and record the result in email_logs.
     * Supports optional file attachments: [['path' => string, 'name' => string]].
     * Never throws; returns true when handed off to SMTP successfully.
     */
    function send_logged_email(
        PDO $pdo,
        string $toEmail,
        string $toName,
        string $subject,
        string $textBody,
        string $emailType = 'general',
        ?int $userId = null,
        ?string $htmlBody = null,
        array $attachments = [],
        ?string $profile = null
    ): bool {
        $recipient = trim($toEmail);
        $safeSubject = trim(str_replace(["\r", "\n"], ' ', $subject));
        $safeToName = trim(str_replace(["\r", "\n"], ' ', $toName));

        $GLOBALS['aapla_last_email_log_id'] = null;
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            $GLOBALS['aapla_last_email_log_id'] = log_email_delivery($pdo, $recipient ?: '(empty)', $safeSubject ?: '(no subject)', $emailType, 'failed', $userId, 'Invalid recipient email address.');
            return false;
        }

        $resolvedProfile = ($profile !== null && trim($profile) !== '')
            ? strtolower(trim($profile))
            : (function_exists('mail_profile_for_email_type') ? mail_profile_for_email_type($emailType) : 'general');

        if (!is_mail_configured($resolvedProfile)) {
            $GLOBALS['aapla_last_email_log_id'] = log_email_delivery($pdo, $recipient, $safeSubject, $emailType, 'failed', $userId, 'SMTP mail settings are not configured in .env.');
            return false;
        }

        $cfg = function_exists('mail_profile_config') ? mail_profile_config($resolvedProfile) : mail_config();
        $password = (string) ($cfg['password'] ?? '');

        try {
            if (!notifications_load_phpmailer()) {
                throw new RuntimeException('PHPMailer library is not available.');
            }

            $mailerClass = '\\PHPMailer\\PHPMailer\\PHPMailer';
            $mail = new $mailerClass(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host = (string) $cfg['host'];
            $mail->Port = (int) ($cfg['port'] ?: 587);
            $username = (string) ($cfg['username'] ?? '');
            $mail->SMTPAuth = ($username !== '');
            $mail->Username = $username;
            $mail->Password = $password;
            $mail->Timeout = 12;

            $enc = strtolower((string) ($cfg['encryption'] ?? 'tls'));
            if ($enc === 'ssl') {
                $mail->SMTPSecure = 'ssl';
            } elseif ($enc === 'tls') {
                $mail->SMTPSecure = 'tls';
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            $fromAddress = (string) ($cfg['from']['address'] ?? '');
            $fromName = str_replace(["\r", "\n"], ' ', (string) ($cfg['from']['name'] ?? 'Aapla Sarthi'));
            $mail->setFrom($fromAddress, $fromName);
            $mail->addAddress($recipient, $safeToName);
            $mail->isHTML(true);
            $mail->Subject = $safeSubject;
            $mail->Body = $htmlBody ?? nl2br(e($textBody));
            $mail->AltBody = $textBody;

            foreach ($attachments as $att) {
                $attPath = (string) ($att['path'] ?? '');
                $attName = (string) ($att['name'] ?? basename($attPath));
                if ($attPath !== '' && is_file($attPath) && is_readable($attPath)) {
                    $mail->addAttachment($attPath, $attName);
                }
            }

            $mail->send();
            $GLOBALS['aapla_last_email_log_id'] = log_email_delivery($pdo, $recipient, $safeSubject, $emailType, 'sent', $userId);
            return true;
        } catch (Throwable $e) {
            $err = str_replace(["\r", "\n"], ' ', $e->getMessage());
            if ($password !== '' && str_contains($err, $password)) {
                $err = str_replace($password, '[REDACTED]', $err);
            }
            if ($username !== '' && str_contains($err, $username)) {
                $err = str_replace($username, '[SMTP_USER]', $err);
            }
            error_log('[Aapla Sarthi Mailer] Failed sending ' . $emailType . ' to ' . $recipient . ': ' . $err);
            $GLOBALS['aapla_last_email_log_id'] = log_email_delivery($pdo, $recipient, $safeSubject, $emailType, 'failed', $userId, $err !== '' ? $err : 'SMTP send failed.');
            return false;
        }
    }
}

if (!function_exists('notifications_last_email_log_id')) {
    /**
     * Returns the email_logs.id inserted by the most recent send_logged_email() call.
     */
    function notifications_last_email_log_id(): ?int
    {
        $id = $GLOBALS['aapla_last_email_log_id'] ?? null;
        return (is_int($id) && $id > 0) ? $id : null;
    }
}

if (!function_exists('notify_user_with_email')) {
    /**
     * Create an in-app notification for a user and optionally send a templated email.
     *
     * @return array{notification_id: int, email_sent: bool}
     */
    function notify_user_with_email(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $relatedReference = null,
        ?string $emailTemplateEvent = null,
        array $templateValues = []
    ): array {
        $notifId = notifications_create($pdo, $userId, $title, $message, $type, $relatedReference);
        $emailSent = false;

        if ($emailTemplateEvent !== null && $emailTemplateEvent !== '') {
            $tplFile = AAPLA_SARTHI_ROOT . '/modules/admin/includes/email_templates_lib.php';
            if (is_file($tplFile)) {
                require_once $tplFile;
                $mail = email_template($pdo, $emailTemplateEvent, $templateValues);
                if ($mail !== null) {
                    $uStmt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
                    $uStmt->execute([$userId]);
                    $email = trim((string) $uStmt->fetchColumn());
                    if ($email !== '') {
                        $emailSent = send_logged_email(
                            $pdo,
                            $email,
                            (string) ($templateValues['name'] ?? ''),
                            $mail['subject'],
                            $mail['body'],
                            $emailTemplateEvent,
                            $userId
                        );
                    }
                }
            }
        }

        return ['notification_id' => $notifId, 'email_sent' => $emailSent];
    }
}
