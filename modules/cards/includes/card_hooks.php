<?php
/**
 * Aapla Sarthi - Cards Module Integration Hooks (Team B)
 *
 * Member 4 (PDF, QR & Email) implementation for Free Health Awareness Card
 * plus relative handoff URLs for Member 3 & Member 4.
 */

declare(strict_types=1);

require_once __DIR__ . '/card_pdf_helper.php';
require_once __DIR__ . '/card_mailer.php';

if (!function_exists('triggerFreeAwarenessCardPdfAndEmail')) {
    /**
     * Generate the Free Health Awareness Card PDF, save its path to
     * health_awareness_registrations.card_pdf_path, and email it via SMTP (config/mail.php).
     *
     * @param int $awarenessId Primary key from health_awareness_registrations.id
     * @return array{queued: bool, pdf_path: ?string}
     */
    function triggerFreeAwarenessCardPdfAndEmail(int $awarenessId): array
    {
        if ($awarenessId <= 0) {
            return ['queued' => false, 'pdf_path' => null];
        }

        try {
            $pdo = get_db_connection();

            $stmt = $pdo->prepare(
                'SELECT har.*, m.email AS member_email
                 FROM health_awareness_registrations har
                 LEFT JOIN members m ON m.id = har.member_id
                 WHERE har.id = :id
                 LIMIT 1'
            );
            $stmt->execute([':id' => $awarenessId]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($record)) {
                return ['queued' => false, 'pdf_path' => null];
            }

            // 1. Generate Free Health Awareness Card PDF
            $pdfRelPath = cards_generate_awareness_pdf($record);
            if ($pdfRelPath !== null) {
                $upd = $pdo->prepare(
                    "UPDATE health_awareness_registrations
                     SET card_pdf_path = :pdf_path,
                         status = 'processed'
                     WHERE id = :id"
                );
                $upd->execute([
                    ':pdf_path' => $pdfRelPath,
                    ':id'       => $awarenessId,
                ]);
            }

            // 2. Resolve recipient email (from submitted_details JSON or linked members.email)
            $recipientEmail = trim((string) ($record['member_email'] ?? ''));
            if ($recipientEmail === '' && !empty($record['submitted_details'])) {
                $details = json_decode((string) $record['submitted_details'], true);
                if (is_array($details) && !empty($details['email'])) {
                    $recipientEmail = trim((string) $details['email']);
                }
            }

            // 3. Send SMTP Email with PDF attachment if email & SMTP are configured
            $emailSent = false;
            if ($recipientEmail !== '' && $pdfRelPath !== null) {
                $fullName   = (string) ($record['full_name'] ?? 'Member');
                $surveyCode = (string) ($record['survey_code'] ?? '');
                $subject    = 'Your Free Health Awareness Card - Aapla Sarthi';
                $body       = "Hello {$fullName},\n\n"
                    . "Thank you for registering for the Aapla Sarthi Free Health Awareness Program.\n"
                    . "Your Survey Code: {$surveyCode}\n\n"
                    . "Your Digital Health Awareness Card PDF is attached to this email.\n\n"
                    . "Warm regards,\nAapla Sarthi Team";

                $emailSent = cards_send_smtp_email_with_pdf(
                    $recipientEmail,
                    $fullName,
                    $subject,
                    $body,
                    PROJECT_ROOT . '/' . $pdfRelPath,
                    'Health-Awareness-Card-' . $surveyCode . '.pdf'
                );
            }

            return [
                'queued'   => ($pdfRelPath !== null || $emailSent),
                'pdf_path' => $pdfRelPath,
            ];
        } catch (Throwable $e) {
            error_log('triggerFreeAwarenessCardPdfAndEmail error: ' . $e->getMessage());
            return ['queued' => false, 'pdf_path' => null];
        }
    }
}

if (!function_exists('getPaymentRedirectUrl')) {
    /**
     * Build the relative payment handoff URL for Team B Member 3 (Payments & Activation).
     */
    function getPaymentRedirectUrl(int $registrationId, int $cardId): string
    {
        return sprintf(
            'payment.php?registration_id=%d&card_id=%d',
            $registrationId,
            $cardId
        );
    }
}

if (!function_exists('getRenewalRedirectUrl')) {
    /**
     * Build the relative card renewal URL for Team B Member 3 (Payments & Activation).
     */
    function getRenewalRedirectUrl(int $cardId): string
    {
        return sprintf('renew.php?card_id=%d', $cardId);
    }
}

if (!function_exists('getCardPdfDownloadUrl')) {
    /**
     * Build the relative digital card PDF download URL for Team B Member 4 (PDF, QR & Email).
     */
    function getCardPdfDownloadUrl(int $cardId): string
    {
        return sprintf('download_card.php?card_id=%d', $cardId);
    }
}
