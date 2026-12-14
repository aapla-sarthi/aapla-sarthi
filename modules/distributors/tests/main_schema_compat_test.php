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
    $pdo->exec($sql);
}
foreach ($loadSqlStatements((string) file_get_contents($mainSeedPath)) as $sql) {
    $pdo->exec($sql);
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

// Verify central RBAC admin lookup query matches what admin/login.php runs
$aStmt = $pdo->prepare(
    "SELECT u.* FROM users u
     INNER JOIN user_roles ur ON ur.user_id = u.id
     INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'admin'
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

// Activate user password manually to simulate activated distributor (distributor_tokens absent in main schema)
dist_update_user_password($pdo, (int) $distUser['id'], password_hash('DistSecret!1', PASSWORD_DEFAULT), 'active', $distSchema);
$activeDist = dist_find_active_distributor_by_user_id($pdo, (int) $distUser['id'], $distSchema);
mt_assert($activeDist !== null && $activeDist['distributor_code'] === 'DIS0001', 'Active distributor lookup succeeds after activation');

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

ob_end_flush();
echo "\nCentral Main Schema Compatibility Results: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
