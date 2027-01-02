<?php
/**
 * Integration Compatibility Test Suite against origin/main central database/schema.sql + database/seed.sql + config/*.
 *
 * Verifies Team E works seamlessly against Team G's central RBAC schema:
 * 1. SchemaAdapter detects 'rbac_tables' mode, 'audit_logs', and live column ENUMs
 * 2. Registration creates pending distributor with PEND-* placeholder when distributor_code is NOT NULL
 * 3. Admin RBAC user approval generates unique DISxxxx code, links user_roles ('distributor'), and writes audit_logs
 * 4. Suspend maps cleanly to users.status='blocked' (avoiding 'suspended' ENUM truncation) and reactivate restores 'active'
 * 5. Change password succeeds without failed_logins / locked_until columns
 * 6. Verified payment via member_registrations calculates 10% distributor commission & supports pending -> approved -> paid
 * 7. Unsupported 'payable' status is blocked cleanly before SQL ENUM truncation
 * 8. Dashboard KPIs, 16-column ledger, linked members, and payout history execute cleanly against central schema
 *
 * Run:
 *   DB_HOST=127.0.0.1 DB_NAME=aapla_sarthi_test DB_USER=aapla_dev DB_PASS=local_dev_only php modules/distributors/tests/main_schema_compat_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

ob_start();
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'CLI';
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$passed = 0;
$failed = 0;

function mt_assert(bool $cond, string $label): void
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
    fwrite(STDERR, "Refusing to reset non-test DB '{$activeDb}'. Set DB_NAME=*_test.\n");
    exit(2);
}

$mainSchemaPath = DIST_PROJECT_ROOT . '/database/schema.sql';
$mainSeedPath   = DIST_PROJECT_ROOT . '/database/seed.sql';
if (!is_file($mainSchemaPath) || !is_file($mainSeedPath)) {
    fwrite(STDERR, "Central database/schema.sql or database/seed.sql not found.\n");
    exit(2);
}

// Drop all tables in *_test before loading central schema + seed cleanly via PDO.
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $tbl) {
    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $tbl) . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$loadSqlStatements = static function (string $rawSql): array {
    // Remove DELIMITER blocks (triggers require CLI client / SUPER privilege under binlog)
    $withoutTriggers = preg_replace('/DELIMITER\s+\/\/.*?(?:DELIMITER\s*;|\z)/si', '', $rawSql) ?? $rawSql;
    // Strip hardcoded CREATE DATABASE / USE aapla_sarthi statements so active *_test DB is used
    $withoutDbSelect = preg_replace('/^\s*(?:CREATE\s+DATABASE\b.*?;|USE\s+`?aapla_sarthi`?\s*;)/ims', '', $withoutTriggers) ?? $withoutTriggers;
    // Strip single-line SQL comments
    $clean = preg_replace('/^\s*--.*$/m', '', $withoutDbSelect) ?? $withoutDbSelect;
    return array_values(array_filter(array_map('trim', explode(';', $clean)), static fn (string $s): bool => $s !== ''));
};

foreach ($loadSqlStatements((string) file_get_contents($mainSchemaPath)) as $sql) {
    $stmt = $pdo->query($sql);
    if ($stmt instanceof PDOStatement) {
        $stmt->fetchAll();
        $stmt->closeCursor();
    }
}
foreach ($loadSqlStatements((string) file_get_contents($mainSeedPath)) as $sql) {
    $stmt = $pdo->query($sql);
    if ($stmt instanceof PDOStatement) {
        $stmt->fetchAll();
        $stmt->closeCursor();
    }
}

$distSchema = new SchemaAdapter($pdo);

mt_assert($distSchema->userSchemaMode() === 'rbac_tables', 'Detects central rbac_tables user schema');
mt_assert($distSchema->auditTable() === 'audit_logs', 'Detects central audit_logs table');
mt_assert(
    $distSchema->enumValues('users', 'status') === ['pending', 'active', 'inactive', 'rejected', 'blocked'],
    'Reads users.status ENUM values from information_schema'
);
mt_assert(
    $distSchema->enumValues('commission_ledger', 'status') === ['pending', 'approved', 'paid', 'cancelled'],
    'Reads central commission_ledger.status ENUM values'
);

// Seed an active Admin user with RBAC 'admin' role
$adminHash = password_hash('AdminPass!123', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, 'active')")
    ->execute(['admin.rbac@aaplasarthi.test', '9999900001', $adminHash]);
$adminId = (int) $pdo->lastInsertId();
$adminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE name = 'admin'")->fetchColumn();
$pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$adminId, $adminRoleId]);

// Verify central RBAC admin lookup query matches what admin/login.php runs (including r.is_active = 1)
$aStmt = $pdo->prepare(
    "SELECT u.* FROM users u
     INNER JOIN user_roles ur ON ur.user_id = u.id
     INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'admin' AND r.is_active = 1
     WHERE u.email = ? LIMIT 1"
);
$aStmt->execute(['admin.rbac@aaplasarthi.test']);
$adminRow = $aStmt->fetch();
mt_assert($adminRow !== false && password_verify('AdminPass!123', (string) $adminRow['password_hash']), 'Central RBAC admin login lookup and password verify succeed');

// 1. Register Distributor #1 & #2
$reg1 = dist_register_application($pdo, [
    'full_name'      => 'Main Compat Dist One',
    'contact_number' => '9876501001',
    'alt_contact'    => '',
    'email'          => 'dist1.main@example.com',
    'address'        => '101 FC Road, Deccan Gymkhana, Pune',
    'pincode'        => '411004',
    'terms_accepted' => 1,
], $distSchema);
$reg2 = dist_register_application($pdo, [
    'full_name'      => 'Main Compat Dist Two',
    'contact_number' => '9876501002',
    'alt_contact'    => '',
    'email'          => 'dist2.main@example.com',
    'address'        => '202 Station Road, Aurangabad',
    'pincode'        => '431001',
    'terms_accepted' => 1,
], $distSchema);
mt_assert($reg1['success'] === true && $reg2['success'] === true, 'Registers distributors onto central schema');

$rawPend = (string) $pdo->query('SELECT distributor_code FROM distributors WHERE id = ' . (int) $reg1['id'])->fetchColumn();
mt_assert(str_starts_with($rawPend, 'PEND-'), 'Uses PEND-* placeholder for NOT NULL distributor_code before approval');

// 2. Approve Dist #1 -> generates DIS0001 + RBAC distributor role + audit_logs row
$app1 = dist_admin_approve($pdo, (int) $reg1['id'], $adminId, 'Verified docs', $distSchema);
$uDistRow = $pdo->prepare('SELECT * FROM users WHERE email = ?');
$uDistRow->execute(['dist1.main@example.com']);
$distUser = $uDistRow->fetch();
mt_assert(
    $app1['success'] === true && $app1['code'] === 'DIS0001' && $distUser !== false,
    'Admin approval issues DIS0001 and links RBAC user on central schema'
);

$hasDistRole = (int) $pdo->query(
    "SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id
     WHERE ur.user_id = " . (int) $distUser['id'] . " AND r.name = 'distributor'"
)->fetchColumn();
mt_assert($hasDistRole === 1, 'Assigns distributor role in user_roles on approval');

// Activate via central password_resets token issued on approval + verify single-use + role guard
mt_assert(
    !empty($app1['activation_token']),
    'dist_admin_approve issues single-use activation token via central password_resets'
);
$actRes = dist_consume_token_and_set_password($pdo, (string) $app1['activation_token'], 'DistSecret!1', $distSchema);
$replayActRes = dist_consume_token_and_set_password($pdo, (string) $app1['activation_token'], 'DistSecret!9', $distSchema);
$adminTok = dist_issue_user_token($pdo, $adminId, 0, 'password_reset', 3600, $distSchema);
$nonDistAct = $adminTok !== null
    ? dist_consume_token_and_set_password($pdo, $adminTok, 'AdminHack!9', $distSchema)
    : ['success' => false];
$activeDist = dist_find_active_distributor_by_user_id($pdo, (int) $distUser['id'], $distSchema);
mt_assert(
    $actRes['success'] === true
    && $replayActRes['success'] === false
    && $nonDistAct['success'] === false
    && $activeDist !== null
    && $activeDist['distributor_code'] === 'DIS0001',
    'Central password_resets activation sets password, rejects replay & non-distributor tokens'
);

// 3. Suspend maps to users.status='blocked' cleanly; Reactivate restores 'active'; Reject updates dist #2
$stSusp = dist_admin_transition($pdo, (int) $reg1['id'], 'suspend', $adminId, 'Audit hold', $distSchema);
$uStatusAfterSusp = (string) $pdo->query('SELECT status FROM users WHERE id = ' . (int) $distUser['id'])->fetchColumn();
mt_assert(
    $stSusp === 'suspended' && $uStatusAfterSusp === 'blocked' && dist_find_active_distributor_by_user_id($pdo, (int) $distUser['id'], $distSchema) === null,
    'Suspend maps users.status to blocked and blocks distributor access on central schema'
);

$stAct = dist_admin_transition($pdo, (int) $reg1['id'], 'activate', $adminId, 'Hold cleared', $distSchema);
$uStatusAfterAct = (string) $pdo->query('SELECT status FROM users WHERE id = ' . (int) $distUser['id'])->fetchColumn();
mt_assert($stAct === 'approved' && $uStatusAfterAct === 'active', 'Reactivate restores users.status to active');

$stRej = dist_admin_transition($pdo, (int) $reg2['id'], 'reject', $adminId, 'Incomplete KYC', $distSchema);
mt_assert($stRej === 'rejected', 'Reject transitions pending distributor #2 on central schema');

// 4. Change password works without failed_logins / locked_until columns
$cpRes = dist_change_password($pdo, (int) $distUser['id'], 'DistSecret!1', 'DistSecret!2', $distSchema);
mt_assert($cpRes['success'] === true, 'dist_change_password works cleanly on central users table');

// 5. Verified payment through member_registrations -> 10% commission -> Pending -> Approved -> Paid
$pdo->prepare(
    "INSERT INTO members (member_code, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at)
     VALUES ('MEM-C1', ?, 'Central Member', '9800011223', 'MG Road, Pune', '411001', 'self', 'active', 1, NOW())"
)->execute([(int) $reg1['id']]);
$memId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO member_registrations (member_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted)
     VALUES (?, ?, 'self', 'health', 'successful', 1000.00, NOW(), 1)"
)->execute([$memId, (int) $reg1['id']]);
$mrId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, status, verification_status, payment_date)
     VALUES (?, ?, 'razorpay', 'RZP-CENTRAL-100', 1000.00, 'successful', 'verified', NOW())"
)->execute([$mrId, $memId]);
$payId = (int) $pdo->lastInsertId();

$comm = dist_admin_record_commission_for_payment($pdo, $payId, $adminId, $distSchema, dist_config());
mt_assert(
    $comm['created'] === true && $comm['rate'] === '10.00' && $comm['amount'] === '100.00',
    'Records 10.00% commission on central member_registrations verified payment'
);

$ledgerId = (int) $comm['ledger_id'];
$payableThrew = false;
try {
    dist_admin_transition_commission($pdo, $ledgerId, 'payable', $adminId, '', 'unsupported on main', $distSchema);
} catch (RuntimeException $e) {
    $payableThrew = str_contains($e->getMessage(), 'does not yet support');
}
mt_assert($payableThrew, 'Blocks unsupported central ENUM transition (payable) cleanly before SQL truncation');

dist_admin_transition_commission($pdo, $ledgerId, 'approved', $adminId, '', 'Approved on main', $distSchema);
dist_admin_transition_commission($pdo, $ledgerId, 'paid', $adminId, 'UTR-CENTRAL-100', 'Paid via NEFT', $distSchema);

// 6. Dashboard metrics, ledger, linked members, payout history, audit_logs
$range = DateRangeFilter::resolve('monthly');
$metrics = dist_dashboard_metrics($pdo, (int) $reg1['id'], $range, $distSchema);
$ledger  = dist_ledger_rows($pdo, (int) $reg1['id'], $range, $distSchema, 20, 0, '');
$members = dist_linked_members($pdo, (int) $reg1['id'], $range, $distSchema, 10);
$payouts = dist_payout_history($pdo, (int) $reg1['id'], $distSchema);
$auditCount = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

mt_assert(
    $metrics['total_members'] === 1
    && $metrics['member_revenue_paise'] === 100000
    && $metrics['total_commission_paise'] === 10000
    && $metrics['paid_commission_paise'] === 10000
    && $metrics['pending_commission_paise'] === 0,
    'Dashboard KPIs match central DB state accurately'
);
mt_assert(count($ledger['rows']) === 1 && $ledger['rows'][0]['member_id'] === 'MEM-C1', '16-column ledger joins member_registrations -> members on central schema');
mt_assert(count($members) === 1 && count($payouts) === 1 && $auditCount >= 6, 'Linked members, payout history, and audit_logs verified on central schema');

// 7. Distinct payment_id != registration_id idempotency & trigger-aligned key format
$pdo->prepare(
    "INSERT INTO members (member_code, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at)
     VALUES ('MEM-C2', ?, 'Second Central Member', '9800011224', 'Karve Nagar, Pune', '411052', 'self', 'active', 1, NOW())"
)->execute([(int) $reg1['id']]);
$mem2Id = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO member_registrations (member_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted)
     VALUES (?, ?, 'self', 'gold', 'successful', 500.00, NOW(), 1)"
)->execute([$mem2Id, (int) $reg1['id']]);
$mr2Id = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, status, verification_status, payment_date)
     VALUES (?, ?, 'razorpay', 'RZP-CENTRAL-FAIL', 500.00, 'failed', 'unverified', NOW())"
)->execute([$mr2Id, $mem2Id]);
$unverifiedPayId = (int) $pdo->lastInsertId();

$unverifiedThrew = false;
try {
    dist_admin_record_commission_for_payment($pdo, $unverifiedPayId, $adminId, $distSchema, dist_config());
} catch (RuntimeException $e) {
    $unverifiedThrew = true;
}
mt_assert($unverifiedThrew, 'Blocks commission on failed/unverified payment');

$pdo->prepare(
    "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, status, verification_status, payment_date)
     VALUES (?, ?, 'razorpay', 'RZP-CENTRAL-200', 500.00, 'successful', 'verified', NOW())"
)->execute([$mr2Id, $mem2Id]);
$pay2Id = (int) $pdo->lastInsertId();
mt_assert($pay2Id !== $mr2Id, 'Test payment ID differs from member_registrations ID');

$comm2 = dist_admin_record_commission_for_payment($pdo, $pay2Id, $adminId, $distSchema, dist_config());
$storedKey2 = (string) $pdo->query('SELECT commission_key FROM commission_ledger WHERE id = ' . (int) $comm2['ledger_id'])->fetchColumn();
$replay2 = dist_admin_record_commission_for_payment($pdo, $pay2Id, $adminId, $distSchema, dist_config());
mt_assert(
    $comm2['created'] === true
    && $storedKey2 === 'distributor:' . (int) $reg1['id'] . ':member_registration:' . $mr2Id
    && $replay2['created'] === false
    && (int) $replay2['ledger_id'] === (int) $comm2['ledger_id'],
    'Aligns commission_key with central trigger (source_registration_id) and skips replay cleanly'
);

// 8. Card renewal exclusion (card_renewals must never earn Distributor commission or revenue)
$pdo->prepare(
    "INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date)
     VALUES (?, ?, 'health', 'H000001', 'tok-card-0001', 'active', NOW())"
)->execute([$mrId, $memId]);
$cardId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO member_registrations (member_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted)
     VALUES (?, ?, 'self', 'health', 'successful', 1000.00, NOW(), 1)"
)->execute([$memId, (int) $reg1['id']]);
$mrRenId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO card_renewals (card_id, registration_id, renewal_status, renewed_at)
     VALUES (?, ?, 'successful', NOW())"
)->execute([$cardId, $mrRenId]);
$pdo->prepare(
    "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, status, verification_status, payment_date)
     VALUES (?, ?, 'razorpay', 'RZP-CENTRAL-REN1', 1000.00, 'successful', 'verified', NOW())"
)->execute([$mrRenId, $memId]);
$renPayId = (int) $pdo->lastInsertId();

$pendingAfterRen = array_map(static fn (array $r): int => (int) $r['id'], dist_fetch_pending_distributor_payments($pdo, $distSchema, 50));
$renThrew = false;
try {
    dist_admin_record_commission_for_payment($pdo, $renPayId, $adminId, $distSchema, dist_config());
} catch (RuntimeException $e) {
    $renThrew = str_contains(strtolower($e->getMessage()), 'renewal');
}
mt_assert(
    !in_array($renPayId, $pendingAfterRen, true) && !in_array($unverifiedPayId, $pendingAfterRen, true) && $renThrew,
    'Excludes card_renewals and unverified payments from pending list and commission engine'
);

// 9. Direct Vendor registration by Distributor + exclusion of Vendor-registered Member commissions
$venRes = dist_register_vendor_by_distributor($pdo, (int) $reg1['id'], (int) $distUser['id'], [
    'business_name'     => 'Sahyadri Medical Mart',
    'business_category' => 'Pharmacy',
    'contact_person'    => 'Ramesh Joshi',
    'contact_number'    => '9822011223',
    'alternate_number'  => '',
    'email'             => 'vendor.sahyadri@example.com',
    'address'           => 'Shop 4, Tilak Road, Pune',
    'pincode'           => '411030',
], $distSchema);
$dupBizRes = dist_register_vendor_by_distributor($pdo, (int) $reg1['id'], (int) $distUser['id'], [
    'business_name'     => '  sahyadri medical mart ',
    'business_category' => 'Pharmacy',
    'contact_person'    => 'Other Person',
    'contact_number'    => '9822011229',
    'alternate_number'  => '',
    'email'             => '',
    'address'           => 'Shop 5, Tilak Road, Pune',
    'pincode'           => '411030',
], $distSchema);
$roleConflictRes = dist_register_vendor_by_distributor($pdo, (int) $reg1['id'], (int) $distUser['id'], [
    'business_name'     => 'Conflict Role Store',
    'business_category' => 'General',
    'contact_person'    => 'Dist Conflict',
    'contact_number'    => '9899988877',
    'alternate_number'  => '',
    'email'             => 'dist1.main@example.com',
    'address'           => 'Shop 9, FC Road, Pune',
    'pincode'           => '411004',
], $distSchema);
mt_assert(
    $venRes['success'] === true && $dupBizRes['success'] === false && $roleConflictRes['success'] === false,
    'Direct Vendor registration enforces Team F business_name duplicates and non-vendor user role conflicts'
);

$vendorId = (int) $venRes['id'];
$pdo->prepare("UPDATE vendors SET vendor_code = 'VEN0001', approval_status = 'approved', activation_status = 'active', approved_at = NOW(), approved_by = ? WHERE id = ?")
    ->execute([$adminId, $vendorId]);
$pdo->prepare(
    "INSERT INTO members (member_code, vendor_id, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at)
     VALUES ('MEM-V1', ?, ?, 'Vendor Referred Member', '9800011299', 'Swargate, Pune', '411042', 'vendor', 'active', 1, NOW())"
)->execute([$vendorId, (int) $reg1['id']]);
$venMemId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted)
     VALUES (?, ?, ?, 'vendor', 'health', 'successful', 1000.00, NOW(), 1)"
)->execute([$venMemId, $vendorId, (int) $reg1['id']]);
$venMrId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, status, verification_status, payment_date)
     VALUES (?, ?, 'razorpay', 'RZP-CENTRAL-VENMEM', 1000.00, 'successful', 'verified', NOW())"
)->execute([$venMrId, $venMemId]);
$venMemPayId = (int) $pdo->lastInsertId();

$pendingAfterVen = array_map(static fn (array $r): int => (int) $r['id'], dist_fetch_pending_distributor_payments($pdo, $distSchema, 50));
$venMemThrew = false;
try {
    dist_admin_record_commission_for_payment($pdo, $venMemPayId, $adminId, $distSchema, dist_config());
} catch (RuntimeException $e) {
    $venMemThrew = str_contains($e->getMessage(), 'Vendor');
}
$metricsFinal = dist_dashboard_metrics($pdo, (int) $reg1['id'], $range, $distSchema);
$membersFinal = dist_linked_members($pdo, (int) $reg1['id'], $range, $distSchema, 10);
mt_assert(
    !in_array($venMemPayId, $pendingAfterVen, true)
    && $venMemThrew
    && $metricsFinal['total_vendors'] === 1
    && $metricsFinal['total_members'] === 3
    && $metricsFinal['member_revenue_paise'] === 150000
    && count($membersFinal) === 3,
    'Excludes Vendor-registered Member payments and renewals from Distributor revenue & commission while showing network members'
);

// 10. Cross-distributor IDOR isolation on central schema
$reg3 = dist_register_application($pdo, [
    'full_name'      => 'Main Compat Dist Three',
    'contact_number' => '9876501003',
    'alt_contact'    => '',
    'email'          => 'dist3.main@example.com',
    'address'        => '303 MG Road, Nashik',
    'pincode'        => '422001',
    'terms_accepted' => 1,
], $distSchema);
$app3 = dist_admin_approve($pdo, (int) $reg3['id'], $adminId, 'Approved dist 3', $distSchema);
$d3Metrics = dist_dashboard_metrics($pdo, (int) $reg3['id'], $range, $distSchema);
$d3Ledger  = dist_ledger_rows($pdo, (int) $reg3['id'], $range, $distSchema, 20, 0, '');
$d3Members = dist_linked_members($pdo, (int) $reg3['id'], $range, $distSchema, 10);
mt_assert(
    $app3['success'] === true
    && $app3['code'] === 'DIS0003'
    && $d3Metrics['total_vendors'] === 0
    && $d3Metrics['total_members'] === 0
    && $d3Metrics['member_revenue_paise'] === 0
    && count($d3Ledger['rows']) === 0
    && count($d3Members) === 0,
    'Cross-distributor IDOR isolation keeps DIS0003 completely isolated from DIS0001 data'
);

// 11. Aadhaar KYC MIME sniffing rejection & private storage .htaccess creation
$spoofTmp = tempnam(sys_get_temp_dir(), 'kyc_spoof_');
$realPdfTmp = tempnam(sys_get_temp_dir(), 'kyc_pdf_');
file_put_contents($spoofTmp, "<?php echo 'hack';");
file_put_contents($realPdfTmp, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
mt_assert(
    DistributorValidation::verifiedKycMime('jpg', $spoofTmp) === null
    && DistributorValidation::verifiedKycMime('pdf', $realPdfTmp) === 'application/pdf',
    'Kyc MIME verifier rejects spoofed PHP bytes and accepts genuine PDF bytes'
);
@unlink($spoofTmp);

dist_store_kyc_record($pdo, (int) $reg1['id'], [
    'aadhaar_number'      => '234567890123',
    'bank_account_name'   => 'Main Compat Dist One',
    'bank_account_number' => '123456789012',
    'bank_ifsc'           => 'SBIN0001234',
    'upi_id'              => 'dist1@upi',
], [
    'name'     => 'aadhaar.pdf',
    'tmp_name' => $realPdfTmp,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($realPdfTmp),
], $distSchema);
$kycSummary = dist_read_kyc_summary((int) $reg1['id']);
$privateDir = dist_kyc_private_dir();
$savedDocAbs = is_array($kycSummary) && !empty($kycSummary['aadhaar_doc_path'])
    ? DIST_PROJECT_ROOT . '/' . $kycSummary['aadhaar_doc_path']
    : '';
mt_assert(
    is_file($privateDir . '/.htaccess')
    && str_contains((string) file_get_contents($privateDir . '/.htaccess'), 'Require all denied')
    && is_array($kycSummary)
    && $kycSummary['aadhaar_masked'] === 'XXXX-XXXX-0123'
    && $kycSummary['pan_required'] === false
    && $savedDocAbs !== ''
    && is_file($savedDocAbs),
    'Private KYC storage enforces .htaccess denial and stores masked summary + Aadhaar PDF'
);
if ($savedDocAbs !== '' && is_file($savedDocAbs)) {
    @unlink($savedDocAbs);
}
if (is_file($privateDir . '/kyc_' . (int) $reg1['id'] . '.json')) {
    @unlink($privateDir . '/kyc_' . (int) $reg1['id'] . '.json');
}

// 12. Team B card_payments ledger join fallback + central email_logs + Admin videos integration
$pdo->prepare(
    "INSERT INTO commission_ledger
     (recipient_type, vendor_id, distributor_id, source_type, source_payment_id, commission_percent, commissionable_amount, commission_amount, status, payment_status, calculation_date, paid_amount, pending_amount, commission_key)
     VALUES ('distributor', NULL, ?, 'payment', ?, 10.00, 500.00, 50.00, 'pending', 'pending', NOW(), 0.00, 50.00, ?)"
)->execute([(int) $reg3['id'], $pay2Id, 'distributor:' . (int) $reg3['id'] . ':payment:' . $pay2Id]);
$teamBLedger = dist_ledger_rows($pdo, (int) $reg3['id'], $range, $distSchema, 10, 0, '');
mt_assert(
    count($teamBLedger['rows']) === 1
    && $teamBLedger['rows'][0]['member_id'] === 'MEM-C2'
    && $teamBLedger['rows'][0]['member_name'] === 'Second Central Member',
    'dist_ledger_rows resolves member_name & member_code via payments.member_id when cl.member_id is NULL (Team B compat)'
);

$emailLogCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM email_logs WHERE email_type IN ('distributor_application', 'application_approved', 'application_rejected', 'vendor_application', 'commission_paid')"
)->fetchColumn();
mt_assert($emailLogCount >= 5, 'Central email_logs captures templated distributor & commission paid notifications');

$notifCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM notifications WHERE related_reference LIKE 'distributor_%' OR related_reference LIKE 'commission_%' OR related_reference LIKE 'vendor_application:%'"
)->fetchColumn();
mt_assert($notifCount >= 7, 'Central in-app notifications capture distributor applications, approvals, status transitions, activation & commissions');

$pdo->prepare(
    "INSERT INTO videos (title, description, video_url, category, display_order, is_active)
     VALUES ('Admin Published Dist Guide', 'Live walkthrough from Admin Videos', 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'Distributor Tutorials', 1, 1)"
)->execute();
$dynCatalog = dist_tutorial_catalog($pdo, $distSchema);
$dynMatches = array_values(array_filter(
    $dynCatalog,
    static fn (array $item, string $k): bool => str_starts_with($k, 'db_video_') && $item['category'] === 'distributor',
    ARRAY_FILTER_USE_BOTH
));
$dummyLeaked = array_filter(
    $dynCatalog,
    static fn (array $item): bool => str_contains((string) ($item['langs']['en']['video_url'] ?? ''), 'watch?v=example')
);
mt_assert(
    count($dynMatches) === 1
    && $dynMatches[0]['langs']['en']['title'] === 'Admin Published Dist Guide'
    && count($dummyLeaked) === 0,
    'Tutorials catalog merges active Admin videos dynamically and filters placeholder seed links'
);

// 12. Central login_instances detection, inactive role blocking, and suspend/reset instance revocation
mt_assert($distSchema->hasTable('login_instances'), 'SchemaAdapter recognizes central login_instances table');

$pdo->prepare("UPDATE roles SET is_active = 0 WHERE name = 'distributor'")->execute();
$inactiveDistLookup = dist_find_active_distributor_by_user_id($pdo, (int) $distUser['id'], $distSchema);
$pdo->prepare("UPDATE roles SET is_active = 1 WHERE name = 'distributor'")->execute();
$restoredDistLookup = dist_find_active_distributor_by_user_id($pdo, (int) $distUser['id'], $distSchema);
mt_assert(
    $inactiveDistLookup === null && $restoredDistLookup !== null,
    'dist_find_active_distributor_by_user_id rejects inactive distributor role and restores when active'
);

$suspInstId = bin2hex(random_bytes(32));
$pdo->prepare(
    "INSERT INTO login_instances (login_instance_id, user_id, role, session_id_hash, ip_address, user_agent)
     VALUES (?, ?, 'distributor', ?, '127.0.0.1', 'CLI-Test')"
)->execute([$suspInstId, (int) $distUser['id'], hash('sha256', 'seed-sid-1')]);
dist_admin_transition($pdo, (int) $reg1['id'], 'suspend', $adminId, 'Revoke instance check', $distSchema);
$revokedAtSusp = $pdo->prepare('SELECT revoked_at FROM login_instances WHERE login_instance_id = ?');
$revokedAtSusp->execute([$suspInstId]);
$suspRevokedVal = $revokedAtSusp->fetchColumn();
dist_admin_transition($pdo, (int) $reg1['id'], 'activate', $adminId, 'Restore after check', $distSchema);
mt_assert($suspRevokedVal !== false && $suspRevokedVal !== null, 'Suspending a distributor revokes active central login_instances');

// 13. Manual Admin commission consistency for resort_gold & beauty_gold (FUNC-02 Option B)
require_once dirname(__DIR__, 2) . '/cards/includes/card_payments.php';

$distIdForSpecial = (int) $reg1['id'];
$specialCases = [
    ['code' => 'MEM-RSRT-D', 'mobile' => '9800019101', 'card' => 'G-RSRT-2026-9101', 'plan' => 'resort_gold', 'vendor' => null,      'dist' => $distIdForSpecial, 'tx' => 'RZP-RSRT-DIST'],
    ['code' => 'MEM-BTYG-D', 'mobile' => '9800019102', 'card' => 'G-BTYG-2026-9102', 'plan' => 'beauty_gold', 'vendor' => null,      'dist' => $distIdForSpecial, 'tx' => 'RZP-BTYG-DIST'],
    ['code' => 'MEM-RSRT-V', 'mobile' => '9800019103', 'card' => 'G-RSRT-2026-9103', 'plan' => 'resort_gold', 'vendor' => $vendorId, 'dist' => $distIdForSpecial, 'tx' => 'RZP-RSRT-VEND'],
    ['code' => 'MEM-BTYG-V', 'mobile' => '9800019104', 'card' => 'G-BTYG-2026-9104', 'plan' => 'beauty_gold', 'vendor' => $vendorId, 'dist' => $distIdForSpecial, 'tx' => 'RZP-BTYG-VEND'],
];
foreach ($specialCases as $sc) {
    $pdo->prepare(
        "INSERT INTO members (member_code, vendor_id, distributor_id, full_name, mobile, address, pincode, registration_type, status, terms_accepted, registered_at)
         VALUES (?, ?, ?, ?, ?, 'Pune', '411001', ?, 'active', 1, NOW())"
    )->execute([$sc['code'], $sc['vendor'], $sc['dist'], 'Special ' . $sc['plan'], $sc['mobile'], $sc['vendor'] ? 'vendor' : 'self']);
    $scMemId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, registration_date, terms_accepted)
         VALUES (?, ?, ?, ?, 'gold', 'successful', 100.00, NOW(), 1)"
    )->execute([$scMemId, $sc['vendor'], $sc['dist'], $sc['vendor'] ? 'vendor' : 'self']);
    $scRegId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO member_cards (registration_id, member_id, card_type, card_number, verification_token, status, registration_date)
         VALUES (?, ?, 'gold', ?, ?, 'pending', NOW())"
    )->execute([$scRegId, $scMemId, $sc['card'], bin2hex(random_bytes(32))]);
    $scCardId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO payments (registration_id, member_id, gateway, gateway_transaction_id, amount, payment_method, status, verification_status, payment_date, verification_date)
         VALUES (?, ?, 'Razorpay', ?, 100.00, 'upi', 'successful', 'verified', NOW(), NOW())"
    )->execute([$scRegId, $scMemId, $sc['tx']]);
    $scPayId = (int) $pdo->lastInsertId();

    if ($sc['vendor'] === null) {
        $mRes = dist_admin_record_commission_for_payment($pdo, $scPayId, $adminId, $distSchema, dist_config());
        $mRep = dist_admin_record_commission_for_payment($pdo, $scPayId, $adminId, $distSchema, dist_config());
        $rows = $pdo->query("SELECT recipient_type, commission_percent, commission_amount, commission_rule_id FROM commission_ledger WHERE source_payment_id = {$scPayId} OR source_registration_id = {$scRegId}")->fetchAll(PDO::FETCH_ASSOC);
        mt_assert(
            $mRes['created'] === true
            && $mRes['rate'] === '20.00'
            && $mRes['amount'] === '20.00'
            && $mRep['created'] === false
            && count($rows) === 1
            && $rows[0]['recipient_type'] === 'distributor'
            && $rows[0]['commission_percent'] === '20.00'
            && $rows[0]['commission_amount'] === '20.00'
            && $rows[0]['commission_rule_id'] === null,
            "Manual Admin trigger credits Distributor 20.00% once on Distributor-only {$sc['plan']} (idempotent on replay)"
        );
    } else {
        $manualBlocked = false;
        try {
            dist_admin_record_commission_for_payment($pdo, $scPayId, $adminId, $distSchema, dist_config());
        } catch (RuntimeException $e) {
            $manualBlocked = str_contains($e->getMessage(), 'Vendor');
        }
        $pdo->beginTransaction();
        cards_register_paid($pdo, [
            'id' => $scCardId,
            'registration_id' => $scRegId,
            'member_id' => $scMemId,
            'vendor_id' => $sc['vendor'],
            'distributor_id' => $sc['dist'],
            'plan_key' => $sc['plan'],
            'plan_name' => $sc['plan'],
            'amount' => '100.00',
            'paise' => 10000,
        ], $scPayId, $adminId);
        $pdo->commit();
        $rows = $pdo->query("SELECT recipient_type, vendor_id, distributor_id, commission_percent, commission_amount FROM commission_ledger WHERE source_payment_id = {$scPayId} OR source_registration_id = {$scRegId}")->fetchAll(PDO::FETCH_ASSOC);
        mt_assert(
            $manualBlocked
            && count($rows) === 1
            && $rows[0]['recipient_type'] === 'vendor'
            && (int) $rows[0]['vendor_id'] === (int) $sc['vendor']
            && $rows[0]['distributor_id'] === null
            && $rows[0]['commission_percent'] === '10.00'
            && $rows[0]['commission_amount'] === '10.00',
            "Manual Admin trigger refuses Distributor commission on Vendor-associated {$sc['plan']}; Vendor gets 10.00% only"
        );
    }
}

ob_end_flush();
echo "\nCentral Main Schema Compatibility Results: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
