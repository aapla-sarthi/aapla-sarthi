<?php
/**
 * Phase 4 Refund Edge-Case Verification against aapla_sarthi_integration_test.
 * Tests:
 *   1. Full refund before commission payout -> reverses pending commission (pending_amount = 0.00).
 *   2. Partial refund -> records payment_refunds & partially_refunded; preserves commission for Admin review.
 *   3. Full refund after full commission payout -> preserves settled paid_amount & status = 'paid'.
 *   4. Full refund with partially paid commission -> preserves paid_amount > 0 without silent deduction.
 *   5. Repeated refund notifications -> idempotent payment_refunds & commission_ledger state.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

foreach ([
    'DB_HOST'     => '127.0.0.1',
    'DB_PORT'     => '3306',
    'DB_NAME'     => 'aapla_sarthi_integration_test',
    'DB_USERNAME' => 'root',
    'DB_PASSWORD' => 'root',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/commission/CommissionService.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/card_payments.php';

use AaplaSarthi\Commission\CommissionService;

$pdo = get_db_connection();
$passed = 0;
$failed = 0;
function rf_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

// Cleanup
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("DELETE FROM payment_refunds WHERE gateway_refund_id LIKE 'RF_TEST_%'");
$pdo->exec("DELETE FROM commission_ledger WHERE source_payment_id IN (SELECT id FROM payments WHERE gateway_order_id LIKE 'ORD_RF_%')");
$pdo->exec("DELETE FROM payments WHERE gateway_order_id LIKE 'ORD_RF_%'");
$pdo->exec("DELETE FROM member_registrations WHERE member_id IN (SELECT id FROM members WHERE member_code LIKE 'GRF%')");
$pdo->exec("DELETE FROM members WHERE member_code LIKE 'GRF%'");
$pdo->exec("DELETE FROM vendors WHERE vendor_code = 'VNDRF01'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'rf_%@example.com'");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('rf_vnd@example.com', '9840000001', 'h', 'active')");
$vUid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO vendors (user_id, vendor_code, business_name, contact_person, contact_number, email, address, pincode, approval_status, activation_status) VALUES ({$vUid}, 'VNDRF01', 'RF Vendor', 'RF', '9840000001', 'rf_vnd@example.com', 'Pune', '411001', 'approved', 'active')");
$vId = (int) $pdo->lastInsertId();

$mkCase = function (int $idx) use ($pdo, $vId): array {
    $pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('rf_m{$idx}@example.com', '984000001{$idx}', 'h', 'active')");
    $uId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO members (user_id, member_code, full_name, mobile, address, pincode, vendor_id, status) VALUES ({$uId}, 'GRF0{$idx}', 'RF Member {$idx}', '984000001{$idx}', 'Pune', '411001', {$vId}, 'active')");
    $mId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO member_registrations (member_id, vendor_id, registration_type, card_type, status, amount, terms_accepted) VALUES ({$mId}, {$vId}, 'vendor', 'gold', 'successful', 299.00, 1)");
    $rId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES ({$rId}, {$mId}, 299.00, 'Razorpay', 'ORD_RF_{$idx}', 'TXN_RF_{$idx}', 'successful', 'verified', NOW())");
    $pId = (int) $pdo->lastInsertId();
    $c = CommissionService::recordForMemberPayment($pdo, $pId, $vId ? $uId : null);
    return [$pId, (int) $c['ledger_id']];
};

// 1. Full refund before payout
[$p1, $l1] = $mkCase(1);
cards_record_refund($pdo, 'TXN_RF_1', 'RF_TEST_1', 29900, 'completed');
$r1 = $pdo->query("SELECT status, payment_status, pending_amount FROM commission_ledger WHERE id={$l1}")->fetch(PDO::FETCH_ASSOC);
$pay1 = $pdo->query("SELECT status, refund_status, refunded_amount FROM payments WHERE id={$p1}")->fetch(PDO::FETCH_ASSOC);
rf_assert($r1['status'] === 'reversed' && $r1['payment_status'] === 'cancelled' && $r1['pending_amount'] === '0.00' && $pay1['status'] === 'refunded', 'Full refund before payout reverses unpaid commission (pending=0.00)');

// 2. Partial refund
[$p2, $l2] = $mkCase(2);
cards_record_refund($pdo, 'TXN_RF_2', 'RF_TEST_2', 10000, 'completed');
$r2 = $pdo->query("SELECT status, pending_amount FROM commission_ledger WHERE id={$l2}")->fetch(PDO::FETCH_ASSOC);
$pay2 = $pdo->query("SELECT status, refund_status, refunded_amount FROM payments WHERE id={$p2}")->fetch(PDO::FETCH_ASSOC);
rf_assert($r2['status'] === 'pending' && $r2['pending_amount'] === '59.80' && $pay2['status'] === 'partially_refunded' && $pay2['refunded_amount'] === '100.00', 'Partial refund marks payment partially_refunded and preserves commission for Admin review');

// 3. Full refund after full payout
[$p3, $l3] = $mkCase(3);
$pdo->exec("UPDATE commission_ledger SET status='paid', payment_status='paid', paid_amount=59.80 WHERE id={$l3}");
cards_record_refund($pdo, 'TXN_RF_3', 'RF_TEST_3', 29900, 'completed');
$r3 = $pdo->query("SELECT status, paid_amount, pending_amount FROM commission_ledger WHERE id={$l3}")->fetch(PDO::FETCH_ASSOC);
rf_assert($r3['status'] === 'paid' && $r3['paid_amount'] === '59.80' && $r3['pending_amount'] === '0.00', 'Full refund after payout preserves historical settled paid_amount without silent deduction');

// 4. Full refund with partially paid commission
[$p4, $l4] = $mkCase(4);
$pdo->exec("UPDATE commission_ledger SET status='approved', payment_status='partially_paid', paid_amount=20.00 WHERE id={$l4}");
cards_record_refund($pdo, 'TXN_RF_4', 'RF_TEST_4', 29900, 'completed');
$r4 = $pdo->query("SELECT status, paid_amount, pending_amount FROM commission_ledger WHERE id={$l4}")->fetch(PDO::FETCH_ASSOC);
rf_assert($r4['status'] === 'approved' && $r4['paid_amount'] === '20.00' && $r4['pending_amount'] === '39.80', 'Full refund with partially paid commission preserves paid_amount for Admin clawback handling');

// 5. Repeated refund notifications on RF_TEST_1
cards_record_refund($pdo, 'TXN_RF_1', 'RF_TEST_1', 29900, 'completed');
cards_record_refund($pdo, 'TXN_RF_1', 'RF_TEST_1', 29900, 'completed');
$rfCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_refunds WHERE gateway_refund_id='RF_TEST_1'")->fetchColumn();
$r1Again = $pdo->query("SELECT status, pending_amount FROM commission_ledger WHERE id={$l1}")->fetch(PDO::FETCH_ASSOC);
rf_assert($rfCount === 1 && $r1Again['status'] === 'reversed' && $r1Again['pending_amount'] === '0.00', 'Repeated refund notifications remain idempotent (1 payment_refunds row, reversed commission)');

echo "\nRefund Edge Cases Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
