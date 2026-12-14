<?php
/**
 * Integration & IDOR Security Test Suite (Requires MySQL + PHP PDO).
 *
 * Tests against a dedicated test DB (DB name MUST end in '_test') so every method's
 * real transaction boundaries (beginTransaction / commit / rollBack / FOR UPDATE) run natively:
 * 1. Valid registration saved as pending with NULL distributor_code
 * 2. Duplicate mobile/email registration rejected
 * 3. Admin approval generates unique DISxxxx code & idempotency blocks second approve
 * 4. One-time hashed activation token sets password & blocks token reuse
 * 5. Suspend -> Reactivate updates both distributor and user statuses
 * 6. IDOR isolation: Distributor A queries/ledger/KPIs return zero Distributor B records
 * 7. Commission calculation on verified payment + pending payment rejection + replay idempotency + Paid + Reversed
 *
 * Run:
 *   DB_HOST=127.0.0.1 DB_NAME=aapla_sarthi_test DB_USER=aapla_dev DB_PASS=local_dev_only php modules/distributors/tests/integration_idor_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$passed = 0;
$failed = 0;

function it_assert(bool $cond, string $label): void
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

$activeDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($activeDb, '_test')) {
    fwrite(STDERR, "Refusing to run destructive test setup on non-test DB '{$activeDb}'. Set DB_NAME=*_test.\n");
    exit(2);
}

$mainSchemaPath = DIST_PROJECT_ROOT . '/database/schema.sql';
$schemaSql = is_file($mainSchemaPath) ? file_get_contents($mainSchemaPath) : false;
if ($schemaSql === false) {
    fwrite(STDERR, "Could not read central database/schema.sql\n");
    exit(2);
}

if (!$distSchema->hasTable('distributors')) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $existingTables = $pdo->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($existingTables as $tbl) {
        $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $tbl) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $withoutTriggers = preg_replace('/DELIMITER\s+\/\/.*?(?:DELIMITER\s*;|\z)/si', '', $schemaSql) ?? $schemaSql;
    $withoutDbSelect = preg_replace('/^\s*(?:CREATE\s+DATABASE\b.*?;|USE\s+`?aapla_sarthi`?\s*;)/ims', '', $withoutTriggers) ?? $withoutTriggers;
    $cleanSchemaSql = preg_replace('/^\s*--.*$/m', '', $withoutDbSelect) ?? $withoutDbSelect;
    foreach (array_filter(array_map('trim', explode(';', $cleanSchemaSql))) as $stmtSql) {
        if ($stmtSql !== '') {
            $pdo->exec($stmtSql);
        }
    }
    $distSchema = new SchemaAdapter($pdo);
}

if (!$distSchema->hasTable('distributor_tokens')) {
    fwrite(STDOUT, "[SKIP] integration_idor_test.php requires optional distributor_tokens table; use main_schema_compat_test.php for central schema.\n");
    exit(0);
}

function it_cleanup_test_tables(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ([
        'admin_activity_logs',
        'commission_payouts',
        'commission_ledger',
        'payments',
        'members',
        'vendors',
        'distributor_tokens',
        'distributors',
        'users',
    ] as $tbl) {
        $pdo->exec("TRUNCATE TABLE {$tbl}");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

it_cleanup_test_tables($pdo);

$tag = substr(bin2hex(random_bytes(4)), 0, 8);
$adminEmail = "admin-{$tag}@example.invalid";
$distAEmail = "dista-{$tag}@example.invalid";
$distBEmail = "distb-{$tag}@example.invalid";

try {
    // 1. Seed synthetic admin user
    $pdo->prepare(
        "INSERT INTO users (role, username, name, email, password_hash, status)
         VALUES ('admin', ?, 'Test Admin', ?, ?, 'active')"
    )->execute(["admin_{$tag}", $adminEmail, password_hash('AdminPass123!', PASSWORD_DEFAULT)]);
    $adminId = (int) $pdo->lastInsertId();

    // 2. Register Distributor A and Distributor B
    $regA = dist_register_application($pdo, [
        'full_name'      => 'Synthetic Distributor A',
        'contact_number' => '9811111111',
        'alt_contact'    => null,
        'email'          => $distAEmail,
        'address'        => '101 Synthetic Street, Pune',
        'pincode'        => '411001',
        'terms_accepted' => 1,
    ], $distSchema);
    it_assert($regA['success'] === true, 'Distributor A application saved');

    $codeCheck = $pdo->prepare('SELECT distributor_code, status FROM distributors WHERE id = ?');
    $codeCheck->execute([(int) $regA['id']]);
    $rowA = $codeCheck->fetch();
    it_assert($rowA && $rowA['distributor_code'] === null && $rowA['status'] === 'pending', 'Pending application starts with NULL distributor_code');

    $dupA = dist_register_application($pdo, [
        'full_name'      => 'Duplicate Distributor A',
        'contact_number' => '9811111111',
        'alt_contact'    => null,
        'email'          => "other-{$tag}@example.invalid",
        'address'        => '101 Synthetic Street, Pune',
        'pincode'        => '411001',
        'terms_accepted' => 1,
    ], $distSchema);
    it_assert($dupA['success'] === false, 'Duplicate mobile registration rejected');

    $regB = dist_register_application($pdo, [
        'full_name'      => 'Synthetic Distributor B',
        'contact_number' => '9822222222',
        'alt_contact'    => null,
        'email'          => $distBEmail,
        'address'        => '202 Synthetic Street, Nashik',
        'pincode'        => '422001',
        'terms_accepted' => 1,
    ], $distSchema);
    it_assert($regB['success'] === true, 'Distributor B application saved');

    $distAId = (int) $regA['id'];
    $distBId = (int) $regB['id'];

    // 3. Approve both + verify second approve throws (no duplicate ID)
    $appA = dist_admin_approve($pdo, $distAId, $adminId, 'Verified A', $distSchema);
    $appB = dist_admin_approve($pdo, $distBId, $adminId, 'Verified B', $distSchema);
    it_assert(str_starts_with($appA['code'], 'DIS') && $appA['code'] !== $appB['code'], 'Unique DIS codes issued');

    $secondApproveBlocked = false;
    try {
        dist_admin_approve($pdo, $distAId, $adminId, 'Replay approve', $distSchema);
    } catch (RuntimeException $e) {
        $secondApproveBlocked = true;
    }
    it_assert($secondApproveBlocked, 'Re-approving already approved distributor is blocked');

    // 4. Activate Distributor A via single-use token and verify token cannot be reused
    it_assert(!empty($appA['activation_token']), 'Activation token generated');
    $act1 = dist_consume_token_and_set_password($pdo, (string) $appA['activation_token'], 'StrongPass123', $distSchema);
    $act2 = dist_consume_token_and_set_password($pdo, (string) $appA['activation_token'], 'OtherPass123', $distSchema);
    it_assert($act1['success'] === true, 'First token activation succeeds');
    it_assert($act2['success'] === false, 'Reusing activation token fails');

    // Also activate B user so find_active_distributor checks work for both
    $actB = dist_consume_token_and_set_password($pdo, (string) $appB['activation_token'], 'StrongPass123', $distSchema);
    it_assert($actB['success'] === true, 'Distributor B activation succeeds');

    // 4b. Change password for Distributor A (wrong current rejected, same rejected, valid updates hash)
    $dRowA = $pdo->query("SELECT user_id FROM distributors WHERE id = {$distAId}")->fetch();
    $userAId = (int) $dRowA['user_id'];
    $cpWrong = dist_change_password($pdo, $userAId, 'WrongCurrent1', 'NewStrong123', $distSchema);
    $cpSame  = dist_change_password($pdo, $userAId, 'StrongPass123', 'StrongPass123', $distSchema);
    $cpOk    = dist_change_password($pdo, $userAId, 'StrongPass123', 'UpdatedPass99', $distSchema);
    it_assert($cpWrong['success'] === false, 'Change password rejects wrong current password');
    it_assert($cpSame['success'] === false, 'Change password rejects reusing current password');
    it_assert($cpOk['success'] === true, 'Change password updates hash on valid request');
    $newHash = (string) $pdo->query("SELECT password_hash FROM users WHERE id = {$userAId}")->fetchColumn();
    it_assert(password_verify('UpdatedPass99', $newHash) && !password_verify('StrongPass123', $newHash), 'New password verifies and old password no longer matches');

    // 5. Suspend -> verify blocked from active lookup -> Reactivate -> verify restored
    dist_admin_transition($pdo, $distAId, 'suspend', $adminId, 'Audit check', $distSchema);
    it_assert(dist_find_active_distributor_by_user_id($pdo, $userAId, $distSchema) === null, 'Suspended distributor blocked from dashboard lookup');
    dist_admin_transition($pdo, $distAId, 'activate', $adminId, 'Cleared', $distSchema);
    it_assert(dist_find_active_distributor_by_user_id($pdo, $userAId, $distSchema) !== null, 'Reactivated distributor restored');

    // 6. Seed Vendor + Member + Verified Payment + Pending Payment ONLY under Distributor B
    $pdo->prepare(
        "INSERT INTO vendors (distributor_id, vendor_code, business_name, contact_person, contact_number, address, pincode, status)
         VALUES (?, ?, 'Vendor B Shop', 'Owner B', '9833333333', 'Nashik Road', '422101', 'approved')"
    )->execute([$distBId, "VENB{$tag}"]);
    $vendorBId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO members (vendor_id, distributor_id, member_code, card_type, full_name, mobile, registration_type, status)
         VALUES (?, ?, ?, 'gold', 'Member B1', '9844444444', 'vendor', 'active')"
    )->execute([$vendorBId, $distBId, "G{$tag}"]);
    $memberBId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO payments (registration_type, vendor_id, distributor_id, gateway, gateway_transaction_id, amount, commissionable_amount, status, verification_status, payment_date)
         VALUES ('vendor_registration', ?, ?, 'synthetic', ?, 1000.00, 1000.00, 'successful', 'verified', NOW())"
    )->execute([$vendorBId, $distBId, "TXNV-{$tag}"]);
    $payBId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO payments (registration_type, member_id, vendor_id, distributor_id, gateway, gateway_transaction_id, amount, commissionable_amount, status, verification_status, payment_date)
         VALUES ('member_registration', ?, ?, ?, 'synthetic', ?, 200.00, 200.00, 'pending', 'unverified', NOW())"
    )->execute([$memberBId, $vendorBId, $distBId, "TXNPEND-{$tag}"]);
    $payPendingId = (int) $pdo->lastInsertId();

    // Pending/unverified payment MUST NOT produce commission
    $pendRejected = false;
    try {
        dist_admin_record_commission_for_payment($pdo, $payPendingId, $adminId, $distSchema, dist_config());
    } catch (RuntimeException $e) {
        $pendRejected = true;
    }
    it_assert($pendRejected, 'Pending/unverified payment cannot generate commission');

    // Verified payment generates 10% commission once; replay is idempotent
    $commRes1 = dist_admin_record_commission_for_payment($pdo, $payBId, $adminId, $distSchema, dist_config());
    $commRes2 = dist_admin_record_commission_for_payment($pdo, $payBId, $adminId, $distSchema, dist_config());
    it_assert($commRes1['created'] === true && $commRes1['amount'] === '100.00', '10% commission (Rs 100.00) recorded for verified vendor payment');
    it_assert($commRes2['created'] === false, 'Replaying commission calculation does not create duplicate ledger row');

    // IDOR check: Distributor A sees ZERO of Distributor B's vendors, members, revenue, or ledger entries
    $allRange = DateRangeFilter::resolve('all');
    $metricsA = dist_dashboard_metrics($pdo, $distAId, $allRange, $distSchema);
    $ledgerA  = dist_ledger_rows($pdo, $distAId, $allRange, $distSchema);
    $metricsB = dist_dashboard_metrics($pdo, $distBId, $allRange, $distSchema);
    $ledgerB  = dist_ledger_rows($pdo, $distBId, $allRange, $distSchema);

    it_assert(
        $metricsA['total_vendors'] === 0 && $metricsA['total_members'] === 0 && $metricsA['total_commission_paise'] === 0 && $ledgerA['total'] === 0,
        'IDOR isolation: Distributor A sees zero of Distributor B data'
    );
    it_assert(
        $metricsB['total_vendors'] === 1 && $metricsB['total_members'] === 1 && $metricsB['vendor_revenue_paise'] === 100000 && $metricsB['total_commission_paise'] === 10000 && $ledgerB['total'] === 1,
        'Distributor B sees exact scoped metrics and ledger'
    );

    // 7. Settlement transitions: Pending -> Approved -> Payable -> Paid (requires ref) -> Reversed
    $lid = (int) $commRes1['ledger_id'];
    dist_admin_transition_commission($pdo, $lid, 'approved', $adminId, '', 'Checked', $distSchema);
    dist_admin_transition_commission($pdo, $lid, 'payable', $adminId, '', 'Ready', $distSchema);

    $missingRefBlocked = false;
    try {
        dist_admin_transition_commission($pdo, $lid, 'paid', $adminId, '', 'No ref', $distSchema);
    } catch (RuntimeException $e) {
        $missingRefBlocked = true;
    }
    it_assert($missingRefBlocked, 'Marking Paid without payout reference is blocked');

    dist_admin_transition_commission($pdo, $lid, 'paid', $adminId, "UTR-{$tag}", 'Settled', $distSchema);
    $metricsBPaid = dist_dashboard_metrics($pdo, $distBId, $allRange, $distSchema);
    $payoutsB     = dist_payout_history($pdo, $distBId, $distSchema);
    it_assert($metricsBPaid['paid_commission_paise'] === 10000 && $metricsBPaid['pending_commission_paise'] === 0, 'Paid commission updates Paid=100.00 and Pending=0.00');
    it_assert(count($payoutsB) === 1 && $payoutsB[0]['payout_reference'] === "UTR-{$tag}", 'Payout reference recorded for Distributor B');

    // Reversal excludes commission from active total
    dist_admin_transition_commission($pdo, $lid, 'reversed', $adminId, '', 'Refunded txn', $distSchema);
    $metricsBRev = dist_dashboard_metrics($pdo, $distBId, $allRange, $distSchema);
    it_assert($metricsBRev['total_commission_paise'] === 0 && $metricsBRev['pending_commission_paise'] === 0, 'Reversed commission excluded from earned total');
} catch (Throwable $e) {
    fwrite(STDERR, "Integration test error: " . $e->getMessage() . "\n");
    $failed++;
} finally {
    it_cleanup_test_tables($pdo);
}

echo "\nIntegration Summary ({$activeDb}): {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
