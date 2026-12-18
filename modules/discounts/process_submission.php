<?php
/**
 * Team D – Discount Submission & Verification Confirmation Handler.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/discount_lib.php';

start_secure_session();
require_role(['member', 'asp'], '../cards/login.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

require_valid_csrf();

try {
    $pdo = get_db_connection();
    $uid = (int) current_user_id();
    $role = (string) current_user_role();
    $actor = discounts_resolve_actor($pdo, $uid, $role);

    $res = discounts_submit_entry($pdo, $actor, [
        'purchase_reference' => $_POST['purchase_reference'] ?? '',
        'asp_id'             => $_POST['asp_id'] ?? 0,
        'member_lookup'      => $_POST['member_lookup'] ?? '',
        'invoice_number'     => $_POST['invoice_number'] ?? '',
        'bill_amount'        => $_POST['bill_amount'] ?? '',
        'discount_amount'    => $_POST['discount_amount'] ?? '',
        'form_token'         => $_POST['form_token'] ?? '',
    ]);

    $_SESSION['discounts_flash'] = [
        'type' => 'success',
        'message' => 'Discount entry ' . $res['reference_id'] . ' submitted under Purchase Reference ' . $res['purchase_reference'] . '.'
            . ($res['both_submitted'] ? ' Both entries are now in for Admin verification.' : ' Waiting for counterparty confirmation.'),
    ];
} catch (Throwable $e) {
    $_SESSION['discounts_flash'] = [
        'type' => 'error',
        'message' => $e->getMessage(),
    ];
}

header('Location: index.php', true, 303);
exit;
