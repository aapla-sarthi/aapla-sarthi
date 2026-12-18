<?php
/**
 * Aapla Sarthi – Public & Member Support Request Backend (Team G)
 *
 * Uses central tables:
 *   - support_categories (database-driven expandable categories)
 *   - support_requests   (no mandatory user FK; minimal non-PII storage)
 *   - member_cards       (safe existence/status check without enumeration)
 *   - email_logs         (via send_logged_email -> SUPPORT_EMAIL only)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/app.php';
require_once __DIR__ . '/../../../config/db.php';
require_once __DIR__ . '/../../../config/security.php';
require_once __DIR__ . '/../../../config/auth.php';
require_once __DIR__ . '/../../../config/mail.php';
require_once __DIR__ . '/../../notifications/includes/notifications_lib.php';

prevent_direct_file_access(__FILE__);

if (!function_exists('support_allowed_statuses')) {
    /**
     * Canonical statuses stored in support_requests.status.
     *
     * @return array<string, string>
     */
    function support_allowed_statuses(): array
    {
        return [
            'pending'     => 'Pending',
            'in_progress' => 'In Progress',
            'resolved'    => 'Resolved',
            'rejected'    => 'Rejected',
        ];
    }
}

if (!function_exists('support_get_active_categories')) {
    /**
     * Fetch active support categories strictly from the database (ordered for UI dropdowns).
     *
     * @return list<array{id: int, name: string, display_order: int}>
     */
    function support_get_active_categories(PDO $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT id, name, display_order
             FROM support_categories
             WHERE is_active = 1
             ORDER BY display_order ASC, name ASC, id ASC'
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        return array_map(static fn (array $r): array => [
            'id'            => (int) $r['id'],
            'name'          => (string) $r['name'],
            'display_order' => (int) $r['display_order'],
        ], $rows);
    }
}

if (!function_exists('support_validate_card_number_format')) {
    /**
     * Validate and normalize an ID Card Number against Team B's H/G formats
     * and safe public card identifier rules without leaking account data.
     *
     * @return array{valid: bool, normalized: string, card_series: string, error: string}
     */
    function support_validate_card_number_format(string $rawCardNumber): array
    {
        $trimmed = trim(preg_replace('/\s+/', ' ', str_replace("\0", '', $rawCardNumber)) ?? '');
        if ($trimmed === '') {
            return [
                'valid'       => false,
                'normalized'  => '',
                'card_series' => 'unknown',
                'error'       => 'Please enter your ID Card Number.',
            ];
        }

        // Collapse spaces around hyphens while keeping clean uppercase card characters.
        $normalized = strtoupper((string) preg_replace('/\s*-\s*/', '-', str_replace(' ', '-', $trimmed)));
        $len = strlen($normalized);

        if ($len < 4 || $len > 40) {
            return [
                'valid'       => false,
                'normalized'  => $normalized,
                'card_series' => 'unknown',
                'error'       => 'ID Card Number must be between 4 and 40 characters.',
            ];
        }

        if (!preg_match('/^[A-Z0-9](?:[A-Z0-9\-]{2,38})[A-Z0-9]$/', $normalized) || str_contains($normalized, '--')) {
            return [
                'valid'       => false,
                'normalized'  => $normalized,
                'card_series' => 'unknown',
                'error'       => 'ID Card Number may only contain letters, digits, and single hyphens.',
            ];
        }

        $series = 'public';
        if (str_starts_with($normalized, 'H-')) {
            $series = 'health';
        } elseif (str_starts_with($normalized, 'G-')) {
            $series = 'gold';
        }

        return [
            'valid'       => true,
            'normalized'  => $normalized,
            'card_series' => $series,
            'error'       => '',
        ];
    }
}

if (!function_exists('support_lookup_card_status')) {
    /**
     * Safely inspect whether the normalized card number matches a registered member_cards record.
     * Results are stored strictly for admin triage; zero PII or existence hints are returned publicly.
     *
     * @return array{member_card_id: ?int, verification_state: string}
     */
    function support_lookup_card_status(PDO $pdo, string $normalizedCardNumber): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, status, expiry_date
             FROM member_cards
             WHERE UPPER(card_number) = :card_num
             LIMIT 1'
        );
        $stmt->execute([':card_num' => strtoupper($normalizedCardNumber)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'member_card_id'     => null,
                'verification_state' => 'unverified_public',
            ];
        }

        $today = date('Y-m-d');
        $rawStatus = strtolower((string) ($row['status'] ?? ''));
        $expiry = (string) ($row['expiry_date'] ?? '');
        $isActive = ($rawStatus === 'active') && ($expiry === '' || $expiry === '0000-00-00' || $expiry >= $today);

        return [
            'member_card_id'     => (int) $row['id'],
            'verification_state' => $isActive ? 'verified_active' : 'verified_inactive',
        ];
    }
}

if (!function_exists('support_build_notification_email')) {
    /**
     * Build clean HTML + plain-text email bodies for SUPPORT_EMAIL only.
     *
     * @return array{subject: string, html: string, text: string}
     */
    function support_build_notification_email(
        string $requestReference,
        string $idCardNumber,
        string $categoryName,
        string $submittedAt,
        string $statusLabel
    ): array {
        $subject = 'New Aapla Sarthi Support Request – ' . $requestReference;

        $text = "New Aapla Sarthi Support Request\n"
            . "----------------------------------------\n"
            . "Support Request Reference : {$requestReference}\n"
            . "ID Card Number            : {$idCardNumber}\n"
            . "Selected Support Category : {$categoryName}\n"
            . "Submission Date & Time    : {$submittedAt}\n"
            . "Current Request Status    : {$statusLabel}\n"
            . "----------------------------------------\n"
            . "Please review this request in the Aapla Sarthi Admin Dashboard (Support Requests).\n";

        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="en"><body style="font-family:Arial,sans-serif;background:#f4f6fb;padding:24px;color:#1e293b;">'
            . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;border-top:5px solid #173A8A;padding:24px;border:1px solid #e2e8f0;">'
            . '<h2 style="margin:0 0 12px;color:#173A8A;font-size:18px;">New Aapla Sarthi Support Request</h2>'
            . '<p style="margin:0 0 16px;color:#475569;font-size:14px;">A new support request has been submitted and queued for review.</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;">'
            . '<tr><td style="padding:8px 0;color:#64748b;width:44%;">Request Reference</td><td style="padding:8px 0;font-weight:700;">' . $esc($requestReference) . '</td></tr>'
            . '<tr><td style="padding:8px 0;color:#64748b;">ID Card Number</td><td style="padding:8px 0;font-weight:700;">' . $esc($idCardNumber) . '</td></tr>'
            . '<tr><td style="padding:8px 0;color:#64748b;">Support Category</td><td style="padding:8px 0;font-weight:700;">' . $esc($categoryName) . '</td></tr>'
            . '<tr><td style="padding:8px 0;color:#64748b;">Submission Date &amp; Time</td><td style="padding:8px 0;">' . $esc($submittedAt) . '</td></tr>'
            . '<tr><td style="padding:8px 0;color:#64748b;">Current Status</td><td style="padding:8px 0;"><span style="background:#FEF3C7;color:#92400E;padding:3px 10px;border-radius:999px;font-weight:700;font-size:12px;">' . $esc($statusLabel) . '</span></td></tr>'
            . '</table>'
            . '<p style="margin:18px 0 0;font-size:12px;color:#64748b;">Manage this request in Admin Dashboard → Support Requests.</p>'
            . '</div></body></html>';

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }
}

if (!function_exists('support_submit_request')) {
    /**
     * Validate inputs, persist a new Support Request, and send a notification
     * strictly to support.aaplasarthi@gmail.com without losing DB state if SMTP fails.
     *
     * @return array{
     *   id: int,
     *   request_reference: string,
     *   id_card_number: string,
     *   category_id: int,
     *   category_name: string,
     *   status: string,
     *   submitted_at: string,
     *   email_status: string
     * }
     */
    function support_submit_request(PDO $pdo, string $rawCardNumber, int $categoryId): array
    {
        $cardValidation = support_validate_card_number_format($rawCardNumber);
        if (!$cardValidation['valid']) {
            throw new InvalidArgumentException($cardValidation['error']);
        }
        $cardNumber = $cardValidation['normalized'];

        if ($categoryId <= 0) {
            throw new InvalidArgumentException('Please select a valid Type of Support Required.');
        }

        // Verify category exists AND is currently active in database.
        $catStmt = $pdo->prepare(
            'SELECT id, name, is_active
             FROM support_categories
             WHERE id = :id
             LIMIT 1'
        );
        $catStmt->execute([':id' => $categoryId]);
        $category = $catStmt->fetch(PDO::FETCH_ASSOC);

        if (!$category || !(int) $category['is_active']) {
            throw new InvalidArgumentException('The selected support category is not available. Please choose an active category.');
        }
        $categoryName = (string) $category['name'];

        // Duplicate-submission protection (same card + same category within last 5 minutes).
        $dupStmt = $pdo->prepare(
            "SELECT id
             FROM support_requests
             WHERE id_card_number = :card
               AND category_id = :cat
               AND submitted_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
             LIMIT 1"
        );
        $dupStmt->execute([':card' => $cardNumber, ':cat' => $categoryId]);
        if ($dupStmt->fetchColumn() !== false) {
            throw new RuntimeException('A support request for this card and category was just submitted. Please wait a few minutes before submitting again.');
        }

        $cardLookup = support_lookup_card_status($pdo, $cardNumber);
        $requestRef = 'SUP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $submittedAt = date('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                "INSERT INTO support_requests
                 (request_reference, id_card_number, category_id, category_name_snapshot,
                  member_card_id, card_verification_state, status, email_status, submitted_at)
                 VALUES
                 (:ref, :card, :cat_id, :cat_snap, :mc_id, :verify_state, 'pending', 'pending', :submitted_at)"
            );
            $ins->execute([
                ':ref'          => $requestRef,
                ':card'         => $cardNumber,
                ':cat_id'       => $categoryId,
                ':cat_snap'     => $categoryName,
                ':mc_id'        => $cardLookup['member_card_id'],
                ':verify_state' => $cardLookup['verification_state'],
                ':submitted_at' => $submittedAt,
            ]);
            $requestId = (int) $pdo->lastInsertId();

            log_audit(
                $pdo,
                'submit_support_request',
                'support_requests',
                $requestId,
                "Ref={$requestRef}, Category={$categoryName}, VerifyState={$cardLookup['verification_state']}"
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Send email notification strictly to SUPPORT_EMAIL (support.aaplasarthi@gmail.com) after commit.
        $supportRecipient = mail_recipient_for_purpose('support');
        $emailPayload = support_build_notification_email(
            $requestRef,
            $cardNumber,
            $categoryName,
            date('d M Y, h:i A', strtotime($submittedAt)),
            'Pending'
        );

        $emailSent = send_logged_email(
            $pdo,
            $supportRecipient,
            'Aapla Sarthi Support Desk',
            $emailPayload['subject'],
            $emailPayload['text'],
            'support_request',
            current_user_id(),
            $emailPayload['html']
        );
        $emailLogId = notifications_last_email_log_id();
        $emailStatus = $emailSent ? 'sent' : 'failed';

        try {
            $upd = $pdo->prepare(
                'UPDATE support_requests
                 SET email_status = :estatus, email_log_id = :elid
                 WHERE id = :id'
            );
            $upd->execute([
                ':estatus' => $emailStatus,
                ':elid'    => $emailLogId,
                ':id'      => $requestId,
            ]);
        } catch (Throwable $ignored) {
            error_log('[Aapla Sarthi Support] Could not update support_requests email status for #' . $requestId);
        }

        notifications_safe_notify_admins(
            $pdo,
            'New Support Request (' . $requestRef . ')',
            "Card {$cardNumber} requested support under category '{$categoryName}'.",
            'support',
            $requestRef
        );

        return [
            'id'                => $requestId,
            'request_reference' => $requestRef,
            'id_card_number'    => $cardNumber,
            'category_id'       => $categoryId,
            'category_name'     => $categoryName,
            'status'            => 'pending',
            'submitted_at'      => $submittedAt,
            'email_status'      => $emailStatus,
        ];
    }
}
