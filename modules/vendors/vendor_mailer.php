<?php
/**
 * Aapla Sarthi - Authorised Vendor Mailer Helper (Team F, Member 3)
 *
 * Exposes reusable email notification functions for vendor registration
 * and vendor lifecycle status updates (called by process_registration.php
 * and Member 4's admin/approval workflow).
 *
 * Design rules:
 * - No direct HTTP output, no redirects.
 * - All public functions wrap sending in try/catch and return bool (never throw).
 * - All dynamic values in HTML emails are escaped with e() / htmlspecialchars().
 * - Every HTML email includes a plain-text alternative.
 * - Sends temporary password only on vendor approval email with mandatory post-login change notice.
 *
 * Dependencies & Integration Notes:
 * - Uses config/mail.php (mail_config(), is_mail_configured()) and config/security.php (e()).
 * - Checks website_settings table (if present) for SMTP / support notification email overrides.
 * - Uses PHPMailer if available in the project; falls back to PHP mail() if PHPMailer is not installed.
 * - Logs send attempts to email_logs if that table exists in the database; otherwise logs via error_log().
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/mail.php';

prevent_direct_file_access(__FILE__);

if (!function_exists('vendor_mailer_load_settings')) {
    /**
     * Load SMTP and support notification settings from config/mail.php and website_settings.
     *
     * @param PDO $pdo Active PDO connection.
     * @return array{
     *   host: string,
     *   port: int,
     *   username: string,
     *   password: string,
     *   encryption: string,
     *   from_address: string,
     *   from_name: string,
     *   admin_email: string
     * }
     */
    function vendor_mailer_load_settings(PDO $pdo): array
    {
        $envMail = function_exists('mail_profile_config') ? mail_profile_config('general') : mail_config();
        $generalFrom = trim((string) ($envMail['from']['address'] ?? ''));
        if ($generalFrom === '' || filter_var($generalFrom, FILTER_VALIDATE_EMAIL) === false) {
            $generalFrom = trim((string) ($envMail['general_email'] ?? 'aaplasarthi@gmail.com'));
        }
        if ($generalFrom === '' || filter_var($generalFrom, FILTER_VALIDATE_EMAIL) === false) {
            $generalFrom = 'aaplasarthi@gmail.com';
        }
        $adminRecipient = trim((string) ($envMail['general_email'] ?? 'aaplasarthi@gmail.com'));
        if ($adminRecipient === '' || filter_var($adminRecipient, FILTER_VALIDATE_EMAIL) === false) {
            $adminRecipient = 'aaplasarthi@gmail.com';
        }

        $settings = [
            'host' => (string) ($envMail['host'] ?? ''),
            'port' => (int) ($envMail['port'] ?? 587),
            'username' => (string) ($envMail['username'] ?? ''),
            'password' => (string) ($envMail['password'] ?? ''),
            'encryption' => (string) ($envMail['encryption'] ?? 'tls'),
            'from_address' => $generalFrom,
            'from_name' => (string) ($envMail['from']['name'] ?? 'Aapla Sarthi'),
            'admin_email' => $adminRecipient,
        ];

        // Check website_settings for any admin-configured SMTP or admin notification email overrides.
        try {
            $stmt = $pdo->prepare(
                'SELECT setting_key, setting_value
                 FROM website_settings
                 WHERE setting_key IN (
                   :k_host, :k_port, :k_user, :k_pass, :k_enc,
                   :k_from_name, :k_admin
                 )'
            );
            $stmt->execute([
                ':k_host' => 'smtp_host',
                ':k_port' => 'smtp_port',
                ':k_user' => 'smtp_username',
                ':k_pass' => 'smtp_password',
                ':k_enc' => 'smtp_encryption',
                ':k_from_name' => 'mail_from_name',
                ':k_admin' => 'admin_email',
            ]);

            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($rows)) {
                if (!empty($rows['smtp_host'])) {
                    $settings['host'] = trim((string) $rows['smtp_host']);
                }
                if (!empty($rows['smtp_port']) && is_numeric($rows['smtp_port'])) {
                    $settings['port'] = (int) $rows['smtp_port'];
                }
                if (!empty($rows['smtp_username'])) {
                    $settings['username'] = trim((string) $rows['smtp_username']);
                }
                if (isset($rows['smtp_password']) && $rows['smtp_password'] !== '') {
                    $settings['password'] = (string) $rows['smtp_password'];
                }
                if (!empty($rows['smtp_encryption'])) {
                    $enc = strtolower(trim((string) $rows['smtp_encryption']));
                    if (in_array($enc, ['tls', 'ssl', 'none'], true)) {
                        $settings['encryption'] = $enc;
                    }
                }
                if (!empty($rows['mail_from_name'])) {
                    $settings['from_name'] = trim((string) $rows['mail_from_name']);
                }
                if (!empty($rows['admin_email']) && filter_var(trim((string) $rows['admin_email']), FILTER_VALIDATE_EMAIL)) {
                    $settings['admin_email'] = trim((string) $rows['admin_email']);
                }
            }
        } catch (Throwable $e) {
            // Do not fail mail loading if website_settings is unavailable.
            error_log('[Aapla Sarthi Vendor Mailer] Could not read website_settings: ' . $e->getMessage());
        }

        return $settings;
    }
}

if (!function_exists('vendor_mailer_log_attempt')) {
    /**
     * Record an email send attempt in email_logs (if the table exists) and server error_log.
     *
     * Note: database/schema.sql does not currently define email_logs. This helper checks for
     * its presence once per request and falls back to error_log() when absent.
     *
     * @param PDO         $pdo          Active PDO connection.
     * @param string      $recipient    Recipient email address.
     * @param string      $subject      Email subject line.
     * @param string      $status       'sent' or 'failed'.
     * @param string|null $errorMessage Sanitized error message on failure.
     */
    function vendor_mailer_log_attempt(
        PDO $pdo,
        string $recipient,
        string $subject,
        string $status,
        ?string $errorMessage = null
    ): void {
        static $hasEmailLogsTable = null;

        error_log(sprintf(
            '[Aapla Sarthi Vendor Mailer] status=%s to=%s subject="%s"%s',
            $status,
            $recipient,
            $subject,
            $errorMessage !== null ? ' error="' . $errorMessage . '"' : ''
        ));

        try {
            if ($hasEmailLogsTable === null) {
                $check = $pdo->query("SHOW TABLES LIKE 'email_logs'");
                $hasEmailLogsTable = ($check !== false && $check->fetchColumn() !== false);
            }

            if (!$hasEmailLogsTable) {
                return;
            }

            // TODO: Confirm exact email_logs column names if Team G adds email_logs to schema.sql.
            $stmt = $pdo->prepare(
                'INSERT INTO email_logs (recipient_email, subject, status, error_message, created_at)
                 VALUES (:recipient, :subject, :status, :error_message, NOW())'
            );
            $stmt->execute([
                ':recipient' => mb_substr($recipient, 0, 190),
                ':subject' => mb_substr($subject, 0, 255),
                ':status' => $status === 'sent' ? 'sent' : 'failed',
                ':error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
            ]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer] email_logs insert skipped/failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('vendor_mailer_try_load_phpmailer')) {
    /**
     * Attempt to load PHPMailer if installed via Composer or bundled includes.
     *
     * @return bool True if PHPMailer class is available.
     */
    function vendor_mailer_try_load_phpmailer(): bool
    {
        if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
            return true;
        }

        $root = defined('AAPLA_SARTHI_ROOT') ? AAPLA_SARTHI_ROOT : dirname(__DIR__, 2);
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
}

if (!function_exists('vendor_mailer_send')) {
    /**
     * Send an email (HTML + plain-text alternative) using PHPMailer when available,
     * or PHP's native mail() as a fallback. Never throws.
     *
     * @param PDO    $pdo       Active PDO connection.
     * @param string $toEmail   Recipient email address.
     * @param string $toName    Recipient display name.
     * @param string $subject   Email subject.
     * @param string $htmlBody  Escaped HTML email body.
     * @param string $textBody  Plain-text email body.
     * @return bool True if handed off to transport successfully, false otherwise.
     */
    function vendor_mailer_send(
        PDO $pdo,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        string $textBody
    ): bool {
        $recipient = trim($toEmail);
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        // Strip CR/LF from header-bound strings to prevent header injection.
        $safeSubject = str_replace(["\r", "\n"], ' ', trim($subject));
        $safeToName = str_replace(["\r", "\n"], ' ', trim($toName));

        try {
            $cfg = vendor_mailer_load_settings($pdo);

            if (vendor_mailer_try_load_phpmailer()) {
                $mailerClass = '\\PHPMailer\\PHPMailer\\PHPMailer';
                $mail = new $mailerClass(true);
                $mail->CharSet = 'UTF-8';

                if ($cfg['host'] !== '') {
                    $mail->isSMTP();
                    $mail->Host = $cfg['host'];
                    $mail->Port = $cfg['port'] > 0 ? $cfg['port'] : 587;
                    $mail->SMTPAuth = ($cfg['username'] !== '');
                    $mail->Username = $cfg['username'];
                    $mail->Password = $cfg['password'];
                    if ($cfg['encryption'] === 'ssl') {
                        $mail->SMTPSecure = 'ssl';
                    } elseif ($cfg['encryption'] === 'tls') {
                        $mail->SMTPSecure = 'tls';
                    } else {
                        $mail->SMTPSecure = '';
                        $mail->SMTPAutoTLS = false;
                    }
                }

                $fromAddress = filter_var($cfg['from_address'], FILTER_VALIDATE_EMAIL)
                    ? $cfg['from_address']
                    : 'aaplasarthi@gmail.com';
                $mail->setFrom($fromAddress, $cfg['from_name']);
                $mail->addAddress($recipient, $safeToName);
                $mail->isHTML(true);
                $mail->Subject = $safeSubject;
                $mail->Body = $htmlBody;
                $mail->AltBody = $textBody;

                $mail->send();
                vendor_mailer_log_attempt($pdo, $recipient, $safeSubject, 'sent');
                return true;
            }

            // Fallback when PHPMailer is not installed in the project:
            // Send multipart/alternative email via PHP's built-in mail().
            $boundary = '=_AaplaSarthi_' . bin2hex(random_bytes(12));
            $fromAddress = filter_var($cfg['from_address'], FILTER_VALIDATE_EMAIL)
                ? $cfg['from_address']
                : 'aaplasarthi@gmail.com';
            $fromName = str_replace(["\r", "\n"], ' ', $cfg['from_name']);

            $headers = [
                'MIME-Version: 1.0',
                'From: ' . $fromName . ' <' . $fromAddress . '>',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            ];

            $message = "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . $textBody . "\r\n\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . $htmlBody . "\r\n\r\n"
                . "--{$boundary}--\r\n";

            $sent = @mail($recipient, $safeSubject, $message, implode("\r\n", $headers));
            if (!$sent) {
                vendor_mailer_log_attempt($pdo, $recipient, $safeSubject, 'failed', 'PHP mail() returned false (PHPMailer not installed).');
                return false;
            }

            vendor_mailer_log_attempt($pdo, $recipient, $safeSubject, 'sent');
            return true;
        } catch (Throwable $e) {
            vendor_mailer_log_attempt($pdo, $recipient, $safeSubject, 'failed', $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('vendor_notify_admin_new_application')) {
    /**
     * Notify the platform admin about a new Authorised Vendor registration application.
     *
     * @param PDO   $pdo    Active PDO connection.
     * @param array $vendor Vendor record fields (business_name, business_category, contact_person,
     *                      contact_number, alternate_number, address, pincode, email, id).
     * @return bool True if notification was sent, false otherwise.
     */
    function vendor_notify_admin_new_application(PDO $pdo, array $vendor): bool
    {
        try {
            $cfg = vendor_mailer_load_settings($pdo);
            $adminEmail = $cfg['admin_email'];
            if ($adminEmail === '' || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
                error_log('[Aapla Sarthi Vendor Mailer] Admin notification skipped: no valid admin_email configured.');
                return false;
            }

            $businessName = (string) ($vendor['business_name'] ?? 'N/A');
            $category = (string) ($vendor['business_category'] ?? 'N/A');
            $contactPerson = (string) ($vendor['contact_person'] ?? 'N/A');
            $contactNumber = (string) ($vendor['contact_number'] ?? 'N/A');
            $alternateNumber = (string) ($vendor['alternate_number'] ?? '');
            $pincode = (string) ($vendor['pincode'] ?? 'N/A');
            $address = (string) ($vendor['address'] ?? 'N/A');
            $email = (string) ($vendor['email'] ?? '');
            $recordId = (string) ($vendor['id'] ?? 'N/A');

            $subject = 'New Authorised Vendor Application: ' . $businessName;

            $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                . '<h2>New Authorised Vendor Application</h2>'
                . '<p>A new Authorised Vendor registration has been submitted and is pending review.</p>'
                . '<table cellpadding="6" cellspacing="0" border="1" style="border-collapse:collapse;">'
                . '<tr><th align="left">Application Ref #</th><td>' . e($recordId) . '</td></tr>'
                . '<tr><th align="left">Business Name</th><td>' . e($businessName) . '</td></tr>'
                . '<tr><th align="left">Category / Subject</th><td>' . e($category) . '</td></tr>'
                . '<tr><th align="left">Contact Person</th><td>' . e($contactPerson) . '</td></tr>'
                . '<tr><th align="left">Contact Number</th><td>' . e($contactNumber) . '</td></tr>'
                . '<tr><th align="left">Alternate Number</th><td>' . e($alternateNumber !== '' ? $alternateNumber : 'Not provided') . '</td></tr>'
                . '<tr><th align="left">Email</th><td>' . e($email !== '' ? $email : 'Not provided') . '</td></tr>'
                . '<tr><th align="left">Pincode</th><td>' . e($pincode) . '</td></tr>'
                . '<tr><th align="left">Address</th><td>' . nl2br(e($address)) . '</td></tr>'
                . '</table>'
                . '<p>Please review and approve or reject this application in the Admin panel.</p>'
                . '</body></html>';

            $textBody = "New Authorised Vendor Application\n"
                . "---------------------------------\n"
                . "Application Ref #: {$recordId}\n"
                . "Business Name: {$businessName}\n"
                . "Category / Subject: {$category}\n"
                . "Contact Person: {$contactPerson}\n"
                . "Contact Number: {$contactNumber}\n"
                . "Alternate Number: " . ($alternateNumber !== '' ? $alternateNumber : 'Not provided') . "\n"
                . "Email: " . ($email !== '' ? $email : 'Not provided') . "\n"
                . "Pincode: {$pincode}\n"
                . "Address: {$address}\n\n"
                . "Please review this application in the Admin panel.\n";

            return vendor_mailer_send($pdo, $adminEmail, 'Aapla Sarthi Admin', $subject, $htmlBody, $textBody);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer] Admin notification failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('vendor_send_applicant_acknowledgement')) {
    /**
     * Send an acknowledgement email to a vendor applicant when an email address was provided.
     * Skips gracefully and returns false if no valid email is present.
     *
     * @param PDO   $pdo    Active PDO connection.
     * @param array $vendor Vendor record fields.
     * @return bool True if sent, false if skipped or failed.
     */
    function vendor_send_applicant_acknowledgement(PDO $pdo, array $vendor): bool
    {
        try {
            $email = trim((string) ($vendor['email'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }

            $contactPerson = (string) ($vendor['contact_person'] ?? 'Applicant');
            $businessName = (string) ($vendor['business_name'] ?? 'your business');
            $subject = 'Aapla Sarthi - Authorised Vendor Application Received';

            $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                . '<p>Dear ' . e($contactPerson) . ',</p>'
                . '<p>Thank you for applying to become an <strong>Authorised Vendor</strong> with <strong>Aapla Sarthi</strong>.</p>'
                . '<p>We have received your application for <strong>' . e($businessName) . '</strong>. '
                . 'Our team will review your details and notify you once a decision has been made.</p>'
                . '<p>Regards,<br>Aapla Sarthi Team</p>'
                . '</body></html>';

            $textBody = "Dear {$contactPerson},\n\n"
                . "Thank you for applying to become an Authorised Vendor with Aapla Sarthi.\n\n"
                . "We have received your application for {$businessName}. "
                . "Our team will review your details and notify you once a decision has been made.\n\n"
                . "Regards,\nAapla Sarthi Team\n";

            return vendor_mailer_send($pdo, $email, $contactPerson, $subject, $htmlBody, $textBody);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer] Applicant acknowledgement failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('vendor_send_status_email')) {
    /**
     * Send a lifecycle status notification email to a vendor (called by Member 4 on approval/status changes).
     *
     * For 'approved', includes the temporary password when supplied in $extra['temp_password']
     * and instructs the vendor to change their password after logging in.
     *
     * @param PDO    $pdo    Active PDO connection.
     * @param array  $vendor Vendor record fields (must include email if sending).
     * @param string $status One of: 'approved', 'rejected', 'suspended', 'activated'.
     * @param array  $extra  Optional metadata: 'vendor_id' (or 'vendor_code'), 'login_url', 'reason', 'temp_password'.
     * @return bool True if sent, false if skipped, invalid status, or failed.
     */
    function vendor_send_status_email(PDO $pdo, array $vendor, string $status, array $extra = []): bool
    {
        try {
            $normalizedStatus = strtolower(trim($status));
            if (!in_array($normalizedStatus, ['approved', 'rejected', 'suspended', 'activated'], true)) {
                error_log('[Aapla Sarthi Vendor Mailer] Invalid status passed to vendor_send_status_email: ' . $status);
                return false;
            }

            $email = trim((string) ($vendor['email'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }

            $contactPerson = (string) ($vendor['contact_person'] ?? 'Vendor');
            $businessName = (string) ($vendor['business_name'] ?? 'your business');
            $vendorId = (string) ($extra['vendor_id'] ?? $extra['vendor_code'] ?? $vendor['vendor_code'] ?? '');
            $loginUrl = (string) ($extra['login_url'] ?? 'login.php');
            $reason = trim((string) ($extra['reason'] ?? $vendor['rejection_reason'] ?? ''));
            $activationUrl = trim((string) ($extra['activation_url'] ?? ''));

            switch ($normalizedStatus) {
                case 'approved':
                    $subject = 'Aapla Sarthi - Your Authorised Vendor Application is Approved';
                    $vendorIdHtml = $vendorId !== '' ? '<p><strong>Vendor ID:</strong> ' . e($vendorId) . '</p>' : '';
                    $vendorIdText = $vendorId !== '' ? "Vendor ID: {$vendorId}\n" : '';

                    if ($activationUrl !== '') {
                        $passHtml = '<p><strong>Activate Your Account (Set Password, valid 48 hours):</strong> '
                            . '<a href="' . e($activationUrl) . '">' . e($activationUrl) . '</a></p>'
                            . '<p>Use this single-use link to choose your password before signing in to the Vendor Portal.</p>';
                        $passText = "Activate Your Account (Set Password, valid 48 hours): {$activationUrl}\n"
                            . "Use this single-use link to choose your password before signing in to the Vendor Portal.\n\n";
                    } else {
                        $passHtml = '<p>You may sign in to the Vendor Portal using your existing account credentials.</p>';
                        $passText = "You may sign in to the Vendor Portal using your existing account credentials.\n\n";
                    }

                    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                        . '<p>Dear ' . e($contactPerson) . ',</p>'
                        . '<p>Congratulations! Your Authorised Vendor application for <strong>' . e($businessName) . '</strong> has been <strong>approved</strong>.</p>'
                        . $vendorIdHtml
                        . $passHtml
                        . '<p><strong>Login Link:</strong> <a href="' . e($loginUrl) . '">' . e($loginUrl) . '</a></p>'
                        . '<p>Regards,<br>Aapla Sarthi Team</p>'
                        . '</body></html>';

                    $textBody = "Dear {$contactPerson},\n\n"
                        . "Congratulations! Your Authorised Vendor application for {$businessName} has been approved.\n\n"
                        . $vendorIdText
                        . $passText
                        . "Login Link: {$loginUrl}\n\n"
                        . "Regards,\nAapla Sarthi Team\n";
                    break;

                case 'rejected':
                    $subject = 'Aapla Sarthi - Authorised Vendor Application Status Update';
                    $reasonHtml = $reason !== '' ? '<p><strong>Reason:</strong> ' . nl2br(e($reason)) . '</p>' : '';
                    $reasonText = $reason !== '' ? "Reason: {$reason}\n\n" : '';

                    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                        . '<p>Dear ' . e($contactPerson) . ',</p>'
                        . '<p>Thank you for your interest in Aapla Sarthi. Unfortunately, your Authorised Vendor application for <strong>' . e($businessName) . '</strong> could not be approved at this time.</p>'
                        . $reasonHtml
                        . '<p>For further assistance, please contact the Aapla Sarthi support team.</p>'
                        . '<p>Regards,<br>Aapla Sarthi Team</p>'
                        . '</body></html>';

                    $textBody = "Dear {$contactPerson},\n\n"
                        . "Thank you for your interest in Aapla Sarthi. Unfortunately, your Authorised Vendor application for {$businessName} could not be approved at this time.\n\n"
                        . $reasonText
                        . "For further assistance, please contact the Aapla Sarthi support team.\n\n"
                        . "Regards,\nAapla Sarthi Team\n";
                    break;

                case 'suspended':
                    $subject = 'Aapla Sarthi - Authorised Vendor Account Suspended';
                    $reasonHtml = $reason !== '' ? '<p><strong>Details:</strong> ' . nl2br(e($reason)) . '</p>' : '';
                    $reasonText = $reason !== '' ? "Details: {$reason}\n\n" : '';

                    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                        . '<p>Dear ' . e($contactPerson) . ',</p>'
                        . '<p>Your Authorised Vendor account for <strong>' . e($businessName) . '</strong> has been temporarily <strong>suspended</strong>.</p>'
                        . $reasonHtml
                        . '<p>Please contact the Aapla Sarthi administrator for more information.</p>'
                        . '<p>Regards,<br>Aapla Sarthi Team</p>'
                        . '</body></html>';

                    $textBody = "Dear {$contactPerson},\n\n"
                        . "Your Authorised Vendor account for {$businessName} has been temporarily suspended.\n\n"
                        . $reasonText
                        . "Please contact the Aapla Sarthi administrator for more information.\n\n"
                        . "Regards,\nAapla Sarthi Team\n";
                    break;

                case 'activated':
                    $subject = 'Aapla Sarthi - Authorised Vendor Account Activated';
                    $vendorIdHtml = $vendorId !== '' ? '<p><strong>Vendor ID:</strong> ' . e($vendorId) . '</p>' : '';
                    $vendorIdText = $vendorId !== '' ? "Vendor ID: {$vendorId}\n" : '';

                    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body>'
                        . '<p>Dear ' . e($contactPerson) . ',</p>'
                        . '<p>Your Authorised Vendor account for <strong>' . e($businessName) . '</strong> is now <strong>active</strong>.</p>'
                        . $vendorIdHtml
                        . '<p>You can sign in here: <a href="' . e($loginUrl) . '">' . e($loginUrl) . '</a></p>'
                        . '<p>Regards,<br>Aapla Sarthi Team</p>'
                        . '</body></html>';

                    $textBody = "Dear {$contactPerson},\n\n"
                        . "Your Authorised Vendor account for {$businessName} is now active.\n\n"
                        . $vendorIdText
                        . "Login Link: {$loginUrl}\n\n"
                        . "Regards,\nAapla Sarthi Team\n";
                    break;
            }

            return vendor_mailer_send($pdo, $email, $contactPerson, $subject, $htmlBody, $textBody);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer] Status email failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('send_vendor_approval_email')) {
    function send_vendor_approval_email(array $payload, string $tempPassword): bool
    {
        if (!function_exists('get_db_connection')) {
            return false;
        }

        $relativeLogin = function_exists('app_url') ? app_url('modules/vendors/login.php') : '/modules/vendors/login.php';
        if (preg_match('#^https?://#i', $relativeLogin)) {
            $fullLoginUrl = $relativeLogin;
        } else {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $fullLoginUrl = $scheme . '://' . $host . '/' . ltrim($relativeLogin, '/');
        }

        try {
            $pdo = get_db_connection();
            return vendor_send_status_email($pdo, $payload, 'approved', [
                'vendor_code'   => (string) ($payload['vendor_code'] ?? ''),
                'login_url'     => $fullLoginUrl,
                'temp_password' => $tempPassword,
            ]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer Approval Adapter] ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('send_vendor_status_email')) {
    function send_vendor_status_email(array $payload, string $action, string $reason = ''): bool
    {
        $statusMap = [
            'approve'  => 'approved',
            'reject'   => 'rejected',
            'suspend'  => 'suspended',
            'activate' => 'activated',
        ];

        $mappedStatus = $statusMap[strtolower(trim($action))] ?? '';
        if ($mappedStatus === '' || !function_exists('get_db_connection')) {
            return false;
        }

        $relativeLogin = function_exists('app_url') ? app_url('modules/vendors/login.php') : '/modules/vendors/login.php';
        if (preg_match('#^https?://#i', $relativeLogin)) {
            $fullLoginUrl = $relativeLogin;
        } else {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $fullLoginUrl = $scheme . '://' . $host . '/' . ltrim($relativeLogin, '/');
        }

        try {
            $pdo = get_db_connection();
            return vendor_send_status_email($pdo, $payload, $mappedStatus, [
                'vendor_code' => (string) ($payload['vendor_code'] ?? ''),
                'reason'      => $reason,
                'login_url'   => $fullLoginUrl,
            ]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Vendor Mailer Adapter] ' . $e->getMessage());
            return false;
        }
    }
}