<?php
/**
 * Aapla Sarthi - Cards Module Integration Hooks (Team B)
 *
 * Clean integration stubs for Team B Member 4 (PDF, QR & Email).
 */

declare(strict_types=1);

if (!function_exists('triggerFreeAwarenessCardPdfAndEmail')) {
    /**
     * Queue or trigger generation of the Free Health Awareness Card (PDF) and
     * email delivery via SMTP (config/mail.php) for Team B Member 4.
     *
     * @param int $awarenessId Primary key from health_awareness_registrations.id
     * @return array{queued: bool, pdf_path: ?string}
     */
    function triggerFreeAwarenessCardPdfAndEmail(int $awarenessId): array
    {
        // Integration stub for Team B Member 4 (PDF, QR & Email).
        return [
            'queued'   => $awarenessId > 0,
            'pdf_path' => null,
        ];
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
