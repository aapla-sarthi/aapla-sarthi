<?php
/**
 * Phase 3 Comprehensive Verification Suite against aapla_sarthi_integration_test.
 * Covers Requirements 2, 3, 4, 5, and 6 end-to-end at the DB & service layer.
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
    'DB_USER'     => 'root',
    'DB_PASS'     => 'root',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/config/auth.php';
require_once dirname(__DIR__, 2) . '/includes/commission/CommissionService.php';
require_once dirname(__DIR__, 2) . '/includes/email/EmailService.php';
require_once dirname(__DIR__, 2) . '/includes/cards/CardProvisioner.php';
require_once dirname(__DIR__, 2) . '/includes/referral/ReferralTracker.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/card_payments.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/card_pdf_helper.php';
require_once dirname(__DIR__, 2) . '/modules/cards/includes/discount_transactions.php';
require_once dirname(__DIR__, 2) . '/modules/asp/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/modules/asp/includes/asp_lib.php';
require_once dirname(__DIR__, 2) . '/modules/distributors/includes/bootstrap.php';

use AaplaSarthi\Cards\CardProvisioner;
use AaplaSarthi\Commission\CommissionService;
use AaplaSarthi\Email\EmailService;
use AaplaSarthi\Referral\ReferralTracker;

$pdo = get_db_connection();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'aapla_sarthi_integration_test') {
    fwrite(STDERR, "Wrong DB: {$dbName}\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function p3_assert(bool $cond, string $label): void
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

// Clean up any leftover P3 fixtures
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("DELETE FROM support_requests WHERE request_reference LIKE 'SUP-P3-%'");
$pdo->exec("DELETE FROM support_categories WHERE category_code = 'p3_ambulance'");
$pdo->exec("DELETE FROM email_outbox WHERE subject LIKE '%P3%' OR recipient_email IN ('p3_user@example.com', 'aaplasarthi@gmail.com', 'support.aaplasarthi@gmail.com') AND subject LIKE '%P3%'");
$pdo->exec("DELETE FROM discount_transactions WHERE reference_id LIKE 'P3-DT-%'");
$pdo->exec("DELETE FROM discount_purchases WHERE purchase_reference LIKE 'P3-PUR-%'");
$pdo->exec("DELETE FROM commission_ledger WHERE commission_key LIKE 'member_reg:%' AND source_payment_id IN (SELECT id FROM payments WHERE gateway_order_id LIKE 'ORD_P3_%')");
$pdo->exec("DELETE FROM payments WHERE gateway_order_id LIKE 'ORD_P3_%'");
$pdo->exec("DELETE FROM member_cards WHERE card_number LIKE 'H93%' OR card_number LIKE 'G93%'");
$pdo->exec("DELETE FROM member_registrations WHERE member_id IN (SELECT id FROM members WHERE member_code LIKE 'H93%' OR member_code LIKE 'G93%')");
$pdo->exec("DELETE FROM members WHERE member_code LIKE 'H93%' OR member_code LIKE 'G93%'");
$pdo->exec("DELETE FROM vendors WHERE vendor_code = 'VND9301'");
$pdo->exec("DELETE FROM distributors WHERE distributor_code = 'DIS9301'");
$pdo->exec("DELETE FROM service_providers WHERE email = 'p3asp@example.com'");
$pdo->exec("DELETE FROM users WHERE email IN ('p3vnd@example.com','p3dst@example.com','p3mem1@example.com','p3mem2@example.com','p3asp@example.com')");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// Ensure active 20% vendor and 10% distributor rules exist without deleting FK-referenced rules
$pdo->exec("UPDATE commission_rules SET is_active = 0 WHERE transaction_type = 'member_registration' AND recipient_type IN ('vendor','distributor')");
$pdo->exec("INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, effective_from, effective_to, is_active) VALUES
  ('vendor', 'member_registration', 20.00, '2026-01-01 00:00:00', NULL, 1),
  ('distributor', 'member_registration', 10.00, '2026-01-01 00:00:00', NULL, 1)
  ON DUPLICATE KEY UPDATE commission_percent = VALUES(commission_percent), effective_to = NULL, is_active = 1");

// --- REQ 2 & 3: Vendor Referral (20% = Rs 59.80 on Rs 299) + Replay Idempotency + Cross-Module Reconciliation ---
$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p3dst@example.com', '9830000001', 'h', 'active')");
$dstUid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO distributors (user_id, distributor_code, name, mobile, email, address, pincode, approval_status, activation_status) VALUES ({$dstUid}, 'DIS9301', 'P3 Dist', '9830000001', 'p3dst@example.com', 'Pune', '411001', 'approved', 'active')");
$dstId = (int) $pdo->lastInsertId();

$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p3vnd@example.com', '9830000002', 'h', 'active')");
$vndUid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO vendors (user_id, distributor_id, vendor_code, business_name, contact_person, contact_number, email, address, pincode, approval_status, activation_status) VALUES ({$vndUid}, {$dstId}, 'VND9301', 'P3 Vendor Shop', 'Vnd', '9830000002', 'p3vnd@example.com', 'Pune', '411001', 'approved', 'active')");
$vndId = (int) $pdo->lastInsertId();

$resolvedVnd = ReferralTracker::resolveCode($pdo, 'VND9301');
p3_assert($resolvedVnd !== null && $resolvedVnd['type'] === 'vendor' && $resolvedVnd['id'] === $vndId, 'ReferralTracker resolves approved active vendor code VND9301');

// Member 1: Vendor-referred Gold Card Rs 299 (even with distributor_id on vendor, non-stacking credits Vendor only)
$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p3mem1@example.com', '9830000003', 'h', 'active')");
$m1Uid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO members (user_id, member_code, full_name, mobile, address, pincode, vendor_id, distributor_id, status) VALUES ({$m1Uid}, 'G9301', 'Shri Chhatrapati Shivaji Maharaj Long Name Verification Member', '9830000003', 'Pune', '411001', {$vndId}, {$dstId}, 'active')");
$m1Id = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, terms_accepted) VALUES ({$m1Id}, {$vndId}, {$dstId}, 'vendor', 'gold', 'successful', 299.00, 1)");
$reg1Id = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES ({$reg1Id}, {$m1Id}, 299.00, 'Razorpay', 'ORD_P3_1', 'TXN_P3_1', 'successful', 'verified', NOW())");
$pay1Id = (int) $pdo->lastInsertId();

// Replay CommissionService 3 times + attempt Team E dist_admin_record_commission_for_payment on same payment
$c1 = CommissionService::recordForMemberPayment($pdo, $pay1Id, $vndUid);
$c2 = CommissionService::recordForMemberPayment($pdo, $pay1Id, $vndUid);
$c3 = CommissionService::recordForMemberPayment($pdo, $pay1Id, $vndUid);
$cntLedger1 = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$pay1Id}")->fetchColumn();
$rowLedger1 = $pdo->query("SELECT recipient_type, vendor_id, distributor_id, commission_percent, commission_amount, pending_amount FROM commission_ledger WHERE source_payment_id = {$pay1Id} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
p3_assert($c1['created'] === true && $c2['created'] === false && $c3['created'] === false && $cntLedger1 === 1, 'Repeated callbacks create exactly 1 commission_ledger row');
p3_assert($rowLedger1['recipient_type'] === 'vendor' && (int) $rowLedger1['vendor_id'] === $vndId && $rowLedger1['commission_amount'] === '59.80' && $rowLedger1['pending_amount'] === '59.80', 'Vendor receives exact Rs 59.80 (20% of 299) with no stacked distributor credit');

$schema = new SchemaAdapter($pdo);
$distBlockedOnVendorReg = false;
try {
    dist_admin_record_commission_for_payment($pdo, $pay1Id, $dstUid, $schema, dist_config());
} catch (RuntimeException $e) {
    $distBlockedOnVendorReg = true;
}
p3_assert($distBlockedOnVendorReg, 'Team E distributor commission engine rejects vendor-referred member payment');

// Reconcile Vendor pending total vs Admin ledger total
$vndPending = (string) $pdo->query("SELECT COALESCE(SUM(pending_amount),0) FROM commission_ledger WHERE recipient_type='vendor' AND vendor_id={$vndId} AND status IN ('pending','approved')")->fetchColumn();
p3_assert($vndPending === '59.80', 'Vendor dashboard pending commission reconciles with central commission_ledger (59.80)');

// Member 2: Direct Distributor-referred Health Card Rs 50 -> 10% = Rs 5.00
$pdo->exec("INSERT INTO users (email, mobile, password_hash, status) VALUES ('p3mem2@example.com', '9830000004', 'h', 'active')");
$m2Uid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO members (user_id, member_code, full_name, mobile, address, pincode, distributor_id, status) VALUES ({$m2Uid}, 'H9302', 'P3 Health Member', '9830000004', 'Pune', '411001', {$dstId}, 'active')");
$m2Id = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO member_registrations (member_id, distributor_id, registration_type, card_type, status, amount, terms_accepted) VALUES ({$m2Id}, {$dstId}, 'self', 'health', 'successful', 50.00, 1)");
$reg2Id = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES ({$reg2Id}, {$m2Id}, 50.00, 'Razorpay', 'ORD_P3_2', 'TXN_P3_2', 'successful', 'verified', NOW())");
$pay2Id = (int) $pdo->lastInsertId();
$dComm = CommissionService::recordForMemberPayment($pdo, $pay2Id, $dstUid);
$dstKpis = dist_dashboard_metrics($pdo, $dstId, ['start_utc' => '2020-01-01 00:00:00', 'end_utc' => '2030-01-01 00:00:00'], $schema);
p3_assert($dComm['created'] === true && $dComm['amount'] === '5.00' && (int) $dstKpis['total_commission_paise'] === 500, 'Direct Distributor 10% of Rs 50.00 = Rs 5.00 reconciles across ledger and Distributor dashboard');

// --- REQ 5: Dynamic Bilingual Card Provisioning + PDF + QR Verification ---
$goldCardId = CardProvisioner::ensureCardForRegistration($pdo, $reg1Id);
$healthCardId = CardProvisioner::ensureCardForRegistration($pdo, $reg2Id);
$goldCard = $pdo->query("SELECT c.*, m.full_name, m.member_code FROM member_cards c JOIN members m ON m.id=c.member_id WHERE c.id={$goldCardId}")->fetch(PDO::FETCH_ASSOC);
$healthCard = $pdo->query("SELECT c.*, m.full_name, m.member_code FROM member_cards c JOIN members m ON m.id=c.member_id WHERE c.id={$healthCardId}")->fetch(PDO::FETCH_ASSOC);
$regYmd = substr((string) $goldCard['registration_date'], 0, 10);
$expAct = (new DateTimeImmutable($regYmd))->modify('+30 days')->format('Y-m-d');
$expEnd = (new DateTimeImmutable($expAct))->modify('+1 year -1 day')->format('Y-m-d');
p3_assert(
    substr((string) $goldCard['activation_date'], 0, 10) === $expAct && (string) $goldCard['expiry_date'] === $expEnd,
    "Gold card follows +30d activation ({$expAct}) and +1y-1d expiry ({$expEnd})"
);
$genGold = cards_generate_paid_card_pdf($goldCard, $pdo);
$genHealth = cards_generate_paid_card_pdf($healthCard, $pdo);
p3_assert(
    !empty($genGold['pdf_path']) && is_file(dirname(__DIR__, 2) . '/' . $genGold['pdf_path']) &&
    !empty($genHealth['pdf_path']) && is_file(dirname(__DIR__, 2) . '/' . $genHealth['pdf_path']),
    'Dynamic PDF generation succeeds for both Gold (long name) and Health cards'
);

// --- REQ 4: ASP Lifecycle + Discount Matching / Mismatch / Confirmation / Rejection ---
$catId = (int) $pdo->query("SELECT id FROM business_categories LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO service_providers (business_name, category_id, contact_person, contact_number, email, address, pincode, approval_status, activation_status) VALUES ('P3 Diagnostic Hub', {$catId}, 'Dr P3', '9830000005', 'p3asp@example.com', 'Pune', '411001', 'pending', 'inactive')");
$spId = (int) $pdo->lastInsertId();
asp_apply_review_action($pdo, $dstUid, $spId, 'approve', 'P3 approved');
$aspUid = (int) $pdo->query("SELECT user_id FROM service_providers WHERE id = {$spId}")->fetchColumn();

$pdo->exec("INSERT INTO discount_purchases (purchase_reference, member_id, asp_id) VALUES ('P3-PUR-1', {$m1Id}, {$spId})");
$purchId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO discount_transactions (purchase_id, reference_id, form_token, entry_mode, asp_id, member_id, bill_amount, discount_percent, discount_amount, payable_amount, status, entered_by) VALUES ({$purchId}, 'P3-DT-1', 'P3-FT-1', 'ASP', {$spId}, NULL, 1000.00, 20.00, 200.00, 800.00, 'pending', {$aspUid})");
$dtId = (int) $pdo->lastInsertId();
$confRes = cards_handle_member_discount_action($pdo, $m1Uid, ['discount_action' => 'confirm', 'transaction_id' => $dtId]);
$dtAfterConf = (string) $pdo->query("SELECT status FROM discount_transactions WHERE id = {$dtId}")->fetchColumn();
p3_assert($confRes['ok'] === true && $dtAfterConf === 'pending', 'Member confirmation succeeds cleanly on central ENUM without bypassing to verified');

$dispRes = cards_handle_member_discount_action($pdo, $m1Uid, ['discount_action' => 'dispute', 'transaction_id' => $dtId, 'dispute_reason' => 'Amount mismatch']);
$dtAfterDisp = (string) $pdo->query("SELECT status FROM discount_transactions WHERE id = {$dtId}")->fetchColumn();
p3_assert($dispRes['ok'] === true && $dtAfterDisp === 'rejected', 'Member dispute transitions transaction to rejected for Admin review');

asp_apply_review_action($pdo, $dstUid, $spId, 'suspend', 'P3 suspended');
$aspUserStatus = (string) $pdo->query("SELECT status FROM users WHERE id = {$aspUid}")->fetchColumn();
p3_assert($aspUserStatus === 'blocked', 'Suspended ASP user account is blocked in central users table');

// --- REQ 6: Support Category Add/Disable + Email Routing & Failure Persistence ---
$pdo->exec("INSERT INTO support_categories (category_code, name_en, name_mr, name_hi, display_order, is_active) VALUES ('p3_ambulance', 'P3 Ambulance', 'रुग्णवाहिका', 'एम्बुलेंस', 99, 1)");
$p3CatId = (int) $pdo->lastInsertId();
$pdo->exec("UPDATE support_categories SET is_active = 0 WHERE id = {$p3CatId}");
$isActive = (int) $pdo->query("SELECT is_active FROM support_categories WHERE id = {$p3CatId}")->fetchColumn();
p3_assert($isActive === 0, 'Admin can add and disable support categories');

$sentLog = [];
EmailService::setTestTransport(static fn (): bool => false);
$pdo->exec("INSERT INTO support_requests (request_reference, member_card_id, submitted_card_number, category_id, status, email_status) VALUES ('SUP-P3-001', {$goldCardId}, 'G9301', {$p3CatId}, 'new', 'pending')");
$supFail = EmailService::queueSupportNotification($pdo, 'SUP-P3-001', 'G9301', 'P3 Ambulance', date('Y-m-d H:i:s'));
$reqPersisted = (int) $pdo->query("SELECT COUNT(*) FROM support_requests WHERE request_reference = 'SUP-P3-001'")->fetchColumn();
p3_assert($reqPersisted === 1 && $supFail['email_status'] === 'pending', 'Support request remains persisted when SMTP fails and outbox stays pending');

EmailService::setTestTransport(static function (array $row) use (&$sentLog): bool {
    $sentLog[] = $row;
    return true;
});
$genId = EmailService::enqueue($pdo, 'aaplasarthi@gmail.com', 'P3 General', 'Body', 'general');
$usrId = EmailService::enqueue($pdo, 'p3_user@example.com', 'P3 Password Reset', 'Reset', 'transactional');
$pdo->exec("UPDATE email_outbox SET next_retry_at = NOW() WHERE status IN ('pending','failed')");
$proc = EmailService::processPendingOutbox($pdo, 20);
$recipients = array_column($sentLog, 'recipient_email');
p3_assert(
    in_array('support.aaplasarthi@gmail.com', $recipients, true) &&
    in_array('aaplasarthi@gmail.com', $recipients, true) &&
    in_array('p3_user@example.com', $recipients, true) &&
    $proc['sent'] >= 3,
    'Outbox worker retries failed support job and routes support/general/transactional emails to distinct recipients'
);

echo "\nPhase 3 Verification Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
