<?php
/**
 * Aapla Sarthi - Paid Digital Card PDF & QR Download (Team B - Member 4)
 *
 * Guarded by member role; verifies ownership and active card status before
 * generating/serving the Health or Gold Digital Card PDF.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_pdf_helper.php';
require_once __DIR__ . '/includes/card_payments.php';

require_role(['member'], 'login.php');

// Resolve logged-in user ID from auth helper or session
$userId = 0;
if (function_exists('current_user_id')) {
    $userId = (int) current_user_id();
} elseif (function_exists('current_user')) {
    $u = current_user();
    $userId = (int) ($u['id'] ?? 0);
} elseif (isset($_SESSION['user_id'])) {
    $userId = (int) $_SESSION['user_id'];
} elseif (isset($_SESSION['user']['id'])) {
    $userId = (int) $_SESSION['user']['id'];
}

$cardId = filter_input(INPUT_GET, 'card_id', FILTER_VALIDATE_INT);
if (!$cardId || $cardId <= 0 || $userId <= 0) {
    cards_set_flash('error', 'Invalid card download request.');
    cards_redirect('dashboard.php');
}

try {
    $pdo = cards_payment_db();
    cards_refresh_status($pdo, $userId);

    $extraCols = '';
    if (function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_registrations', 'plan_key')) {
        $extraCols .= ', r.plan_key AS reg_plan_key';
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_cards', 'plan_key')) {
        $extraCols .= ', mc.plan_key AS card_plan_key';
    }

    $stmt = $pdo->prepare(
        "SELECT mc.*, r.amount{$extraCols}, m.member_code, m.full_name, m.mobile, m.email, m.photograph_path, m.user_id
         FROM member_cards mc
         INNER JOIN members m ON m.id = mc.member_id
         INNER JOIN member_registrations r ON r.id = mc.registration_id AND r.member_id = m.id AND r.card_type = mc.card_type
         WHERE mc.id = :card_id
           AND r.amount > 0 AND r.status = 'successful' AND r.registration_type <> 'health_awareness'
           AND m.status IN ('approved', 'active')
           AND m.user_id = :user_id
         LIMIT 1"
    );
    $stmt->execute([
        ':card_id' => $cardId,
        ':user_id' => $userId,
    ]);
    $card = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!is_array($card)) {
        cards_set_flash('error', 'Card not found or you do not have permission to access it.');
        cards_redirect('dashboard.php');
    }

    if ($card['status'] !== 'active' || paid_state($card) !== 'active') {
        cards_set_flash('warning', 'Your digital card is not active yet. It can be downloaded once activated.');
        cards_redirect('dashboard.php');
    }

    $forceRegen = isset($_GET['regenerate']) && $_GET['regenerate'] === '1';
    $pdfRelPath = (string) ($card['pdf_path'] ?? '');
    $qrRelPath  = (string) ($card['qr_code_path'] ?? '');
    $pdfAbsPath = $pdfRelPath !== '' ? (PROJECT_ROOT . '/' . ltrim($pdfRelPath, '/')) : '';

    if ($forceRegen || $pdfRelPath === '' || !is_file($pdfAbsPath)) {
        $cards = [$card];
        paid_add_starts($pdo, $cards);
        $card = $cards[0];
        $generated  = cards_generate_paid_card_pdf($card, $pdo);
        $pdfRelPath = (string) ($generated['pdf_path'] ?? '');
        $qrRelPath  = (string) ($generated['qr_code_path'] ?? $qrRelPath);

        if ($pdfRelPath === '') {
            $failStmt = $pdo->prepare(
                "UPDATE member_cards SET generation_status = 'failed' WHERE id = :id"
            );
            $failStmt->execute([':id' => $cardId]);

            cards_set_flash('error', 'Unable to generate your digital card PDF right now. Please try again.');
            cards_redirect('dashboard.php');
        }

        $updStmt = $pdo->prepare(
            "UPDATE member_cards
             SET qr_code_path = :qr_path,
                 pdf_path = :pdf_path,
                 generation_status = 'generated',
                 generated_at = NOW()
             WHERE id = :id"
        );
        $updStmt->execute([
            ':qr_path'  => $qrRelPath !== '' ? $qrRelPath : null,
            ':pdf_path' => $pdfRelPath,
            ':id'       => $cardId,
        ]);

        $pdfAbsPath = PROJECT_ROOT . '/' . ltrim($pdfRelPath, '/');
    }

    if (!is_file($pdfAbsPath) || !is_readable($pdfAbsPath)) {
        cards_set_flash('error', 'Generated PDF file could not be read.');
        cards_redirect('dashboard.php');
    }

    $downloadName = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $card['card_number']) . '.pdf';

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string) filesize($pdfAbsPath));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    readfile($pdfAbsPath);
    exit;
} catch (Throwable $e) {
    error_log('download_card.php error: ' . $e->getMessage());
    cards_set_flash('error', 'An unexpected error occurred while preparing your digital card.');
    cards_redirect('dashboard.php');
}
