<?php
/**
 * Phase 2 Integration Test Suite (Gates 3-8, 10) against aapla_sarthi_integration_test.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

foreach ([
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_NAME' => 'aapla_sarthi_integration_test',
    'DB_USERNAME' => 'root',
    'DB_PASSWORD' => 'root',
    'DB_USER' => 'root',
    'DB_PASS' => 'root',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/config/auth.php';
require_once dirname(__DIR__, 2) . '/includes/commission/CommissionService.php';
require_once dirname(__DIR__, 2) . '/includes/email/EmailService.php';
require_once dirname(__DIR__, 2) . '/includes/cards/CardProvisioner.php';
require_once dirname(__DIR__, 2) . '/modules/asp/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/asp/includes/asp_lib.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/discount_transactions.php';
require_once dirname(__DIR__, 2) . '/modules/distributors/includes/bootstrap.php';

use AaplaSarthi\Cards\CardProvisioner;
use AaplaSarthi\Commission\CommissionService;
use AaplaSarthi\Email\EmailService;

$pdo = get_db_connection();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'aapla_sarthi_integration_test') {
    fwrite(STDERR, "Wrong DB: {$dbName}\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function p2_assert(bool $cond, string $label): void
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

// Clean up any leftover P2 test fixtures
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("DELETE FROM support_requests WHERE request_reference = 'SUP-2026-P2TEST'");
$pdo->exec("DELETE FROM email_outbox WHERE recipient_email = 'support.aaplasarthi@gmail.com' AND subject LIKE '%Retry Test%' OR subject LIKE '%SUP-2026-P2TEST%'");
$pdo->exec("DELETE FROM commission_ledger WHERE distributor_id IN (SELECT id FROM distributors WHERE distributor_code = 'DIS9001')");
$pdo->exec("DELETE FROM payments WHERE gateway_order_id IN ('ORD_P2_1', 'ORD_P2_REN')");
$pdo->exec("DELETE FROM discount_transactions WHERE purchase_id IN (SELECT purchase_id FROM discount_purchases WHERE purchase_reference = 'P2-PURCH-1')");
$pdo->exec("DELETE FROM discount_purchases WHERE purchase_reference = 'P2-PURCH-1'");
$pdo->exec("DELETE FROM card_renewals WHERE old_expiry_date = '2028-01-13' AND new_expiry_date = '2029-01-13'");
$pdo->exec("DELETE FROM member_cards WHERE card_number = 'G9001'");
$pdo->exec("DELETE FROM member_registrations WHERE member_id IN (SELECT id FROM members WHERE member_code = 'G9001')");
$pdo->exec("DELETE FROM members WHERE member_code = 'G9001'");
$pdo->exec("DELETE FROM distributors WHERE distributor_code = 'DIS9001'");
$pdo->exec("DELETE FROM service_providers WHERE email = 'p2asp@example.com'");
$pdo->exec("DELETE FROM users WHERE email IN ('p2dist@example.com', 'p2mem@example.com', 'p2asp@example.com')");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// 1. Gate 6: Rule selection with active 10%, future 15%, expired 25%, disabled 30%
$pdo->exec("UPDATE commission_rules SET is_active = 0 WHERE recipient_type = 'distributor' AND transaction_type = 'member_registration'");
$pdo->exec("INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, effective_from, effective_to, is_active) VALUES
  ('distributor', 'member_registration', 25.00, '2024-01-01 00:00:00', '2025-01-01 00:00:00', 1),
  ('distributor', 'member_registration', 30.00, '2026-02-01 00:00:00', NULL, 0),
  ('distributor', 'member_registration', 15.00, '2029-01-01 00:00:00', NULL, 1),
  ('distributor', 'member_registration', 10.00, '2026-01-01 00:00:00', NULL, 1)
  ON DUPLICATE KEY UPDATE commission_percent = VALUES(commission_percent), effective_to = VALUES(effective_to), is_active = VALUES(is_active)");
$activeRuleId = (int) $pdo->query("SELECT id FROM commission_rules WHERE recipient_type='distributor' AND transaction_type='member_registration' AND commission_percent=10.00 AND is_active=1 LIMIT 1")->fetchColumn();
$resolved = CommissionService::resolveActiveRule($pdo, 'distributor', 'member_registration', '2026-12-18 10:00:00');
p2_assert($resolved['id'] === $activeRuleId && $resolved['percent'] === '10.00', 'Rule selection picks active 10.00% rule ID over expired/disabled/future rules (active=' . $activeRuleId . ', got=' . json_encode($resolved) . ')');

// 2. Gate 5 & 4: Direct Distributor referral + Renewal preserves original revenue & commission
$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p2dist@example.com', '9810000001', 'h', 'active')");
$dUid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO distributors (user_id, distributor_code, name, mobile, email, address, pincode, approval_status, activation_status) VALUES ({$dUid}, 'DIS9001', 'P2 Dist', '9810000001', 'p2dist@example.com', 'Addr', '411001', 'approved', 'active')");
$dId = (int) $pdo->lastInsertId();

$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p2mem@example.com', '9810000002', 'h', 'active')");
$mUid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO members (user_id, member_code, full_name, mobile, address, pincode, distributor_id, status) VALUES ({$mUid}, 'G9001', 'P2 Member', '9810000002', 'Addr', '411001', {$dId}, 'active')");
$mId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO member_registrations (member_id, distributor_id, registration_type, card_type, status, amount, terms_accepted) VALUES ({$mId}, {$dId}, 'self', 'gold', 'successful', 299.00, 1)");
$regId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES ({$regId}, {$mId}, 299.00, 'Razorpay', 'ORD_P2_1', 'TXN_P2_1', 'successful', 'verified', NOW())");
$payId = (int) $pdo->lastInsertId();

$commRes = CommissionService::recordForMemberPayment($pdo, $payId, $dUid);
p2_assert($commRes['created'] === true && $commRes['amount'] === '29.90', 'Direct Distributor referral records exact Rs 29.90 (10% of 299)');

// Gate 10: CardProvisioner idempotency & dates
$cardId1 = CardProvisioner::ensureCardForRegistration($pdo, $regId);
$cardId2 = CardProvisioner::ensureCardForRegistration($pdo, $regId);
p2_assert($cardId1 !== null && $cardId1 === $cardId2, 'CardProvisioner creates member_cards idempotently without duplicates');

// Simulate subsequent renewal on same registration_id (Team B pattern)
$pdo->exec("INSERT INTO card_renewals (card_id, registration_id, old_expiry_date, new_expiry_date, renewal_status, renewed_at) VALUES ({$cardId1}, {$regId}, '2028-01-13', '2029-01-13', 'successful', NOW())");
$pdo->exec("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES ({$regId}, {$mId}, 299.00, 'Razorpay-renewal', 'ORD_P2_REN', 'TXN_P2_REN', 'successful', 'verified', NOW())");
$renPayId = (int) $pdo->lastInsertId();

$schema = new SchemaAdapter($pdo);
$kpis = dist_dashboard_metrics($pdo, $dId, ['start_utc' => '2020-01-01 00:00:00', 'end_utc' => '2030-01-01 00:00:00'], $schema);
p2_assert((int) $kpis['member_revenue_paise'] === 29900, 'Original Rs 299.00 member revenue survives subsequent card_renewals');

$renBlocked = false;
try {
    dist_admin_record_commission_for_payment($pdo, $renPayId, $dUid, $schema, dist_config());
} catch (RuntimeException $e) {
    $renBlocked = true;
}
p2_assert($renBlocked, 'Renewal payment (Razorpay-renewal) blocked from generating new Distributor commission');

// Gate 4: Cancelled commission pending_amount = 0.00
CommissionService::cancelOrReverse($pdo, (int) $commRes['ledger_id'], 'cancelled', null, 'Test cancellation');
$pendAfterCancel = (string) $pdo->query("SELECT pending_amount FROM commission_ledger WHERE id = " . (int) $commRes['ledger_id'])->fetchColumn();
p2_assert($pendAfterCancel === '0.00', 'Cancelled commission sets pending_amount = 0.00 cleanly');

// 3. Gate 7: ASP Approval -> RBAC user -> login -> suspend
$catId = (int) $pdo->query("SELECT id FROM business_categories LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO service_providers (business_name, category_id, contact_person, contact_number, email, address, pincode, approval_status, activation_status) VALUES ('P2 Clinic', {$catId}, 'Dr Rao', '9820000001', 'p2asp@example.com', 'MG Road, Pune', '411001', 'pending', 'inactive')");
$spId = (int) $pdo->lastInsertId();
$aspRes = asp_apply_review_action($pdo, $dUid, $spId, 'approve', 'Approved for P2');
$aspUser = $pdo->query("SELECT u.id, u.status, r.name AS role_name FROM service_providers sp JOIN users u ON u.id = sp.user_id JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE sp.id = {$spId}")->fetch(PDO::FETCH_ASSOC);
p2_assert($aspUser && $aspUser['role_name'] === 'asp' && $aspUser['status'] === 'active', 'ASP approval provisions active RBAC user with asp role');
asp_apply_review_action($pdo, $dUid, $spId, 'suspend', 'Suspended for P2');
$aspSuspended = (string) $pdo->query("SELECT u.status FROM service_providers sp JOIN users u ON u.id = sp.user_id WHERE sp.id = {$spId}")->fetchColumn();
p2_assert($aspSuspended === 'blocked', 'ASP suspension blocks linked RBAC user');

// 4. Gate 7/8: Team B discount confirm does NOT bypass to 'verified'
$pdo->exec("INSERT INTO discount_purchases (purchase_reference, member_id, asp_id) VALUES ('P2-PURCH-1', {$mId}, {$spId})");
$purchId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO discount_transactions (purchase_id, reference_id, form_token, entry_mode, asp_id, member_id, bill_amount, discount_percent, discount_amount, payable_amount, status, entered_by) VALUES ({$purchId}, 'DT-P2-1', 'FT-P2-1', 'ASP', {$spId}, NULL, 1000.00, 10.00, 100.00, 900.00, 'pending', {$dUid})");
$dtId = (int) $pdo->lastInsertId();
$discAct = cards_handle_member_discount_action($pdo, $mUid, ['discount_action' => 'confirm', 'transaction_id' => $dtId]);
$dtStatus = (string) $pdo->query("SELECT status FROM discount_transactions WHERE id = {$dtId}")->fetchColumn();
p2_assert($discAct['ok'] === true && $dtStatus !== 'verified', 'Team B discount confirm does not bypass matching/review to verified (act=' . json_encode($discAct) . ', status=' . $dtStatus . ')');

// 5. Gate 8: Support submission + Email Outbox routing to support.aaplasarthi@gmail.com + retry
$capturedEmails = [];
EmailService::setTestTransport(static function (array $row) use (&$capturedEmails): bool {
    $capturedEmails[] = $row;
    return true;
});
$supCatId = (int) $pdo->query("SELECT id FROM support_categories WHERE category_code = 'hospital' LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO support_requests (request_reference, member_card_id, submitted_card_number, category_id, status, email_status) VALUES ('SUP-2026-P2TEST', {$cardId1}, 'G9001', {$supCatId}, 'new', 'pending')");
$supMail = EmailService::queueSupportNotification($pdo, 'SUP-2026-P2TEST', 'G9001', 'Hospital', date('Y-m-d H:i:s'));
p2_assert($supMail['email_status'] === 'sent' && ($capturedEmails[0]['recipient_email'] ?? '') === 'support.aaplasarthi@gmail.com', 'Support email routed to support.aaplasarthi@gmail.com and delivered via outbox');

// Failed SMTP preserves pending job & retry delivers
EmailService::setTestTransport(static fn (): bool => false);
$failOutboxId = EmailService::enqueue($pdo, 'support.aaplasarthi@gmail.com', 'Retry Test', 'Body', 'support');
$firstTry = EmailService::dispatchSingle($pdo, $failOutboxId);
$pdo->exec("UPDATE email_outbox SET next_retry_at = NOW() WHERE id = {$failOutboxId}");
EmailService::setTestTransport(static fn (): bool => true);
$retryRes = EmailService::processPendingOutbox($pdo, 10);
p2_assert($firstTry === false && $retryRes['sent'] >= 1, 'Failed SMTP preserves outbox job and retry worker delivers when transport recovers');

echo "\nPhase 2 Gates Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
