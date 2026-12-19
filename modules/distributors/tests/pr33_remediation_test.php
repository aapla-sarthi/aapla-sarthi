<?php
/**
 * Targeted regression suite for all 7 Team E PR #33 findings.
 *
 * Uses a dedicated disposable database specified by DB_NAME (must end with _test).
 * Example:
 *   DB_HOST=127.0.0.1 DB_PORT=33307 DB_NAME=aapla_team_e_pr33_test DB_USER=root DB_PASS= php modules/distributors/tests/pr33_remediation_test.php
 */
declare(strict_types=1);

$dbName = (string) (getenv('DB_NAME') ?: '');
if ($dbName === '' || !str_ends_with($dbName, '_test')) {
    fwrite(STDERR, "SAFETY ABORT: DB_NAME must be set to a disposable database ending with '_test'. Got: '{$dbName}'\n");
    exit(2);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$passed = 0;
$failed = 0;
$failures = [];

function t_assert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $msg = $detail !== '' ? "{$name} -- {$detail}" : $name;
        $failures[] = $msg;
        echo "[FAIL] {$msg}\n";
    }
}

/** @return int Role ID */
function t_role_id(PDO $pdo, string $roleName): int
{
    $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = ? LIMIT 1');
    $stmt->execute([$roleName]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        $pdo->prepare('INSERT INTO roles (name, description) VALUES (?, ?)')->execute([$roleName, $roleName]);
        return (int) $pdo->lastInsertId();
    }
    return (int) $id;
}

function t_make_user(PDO $pdo, string $email, string $mobile, string $status, string $role): int
{
    $hash = password_hash('ValidPass123', PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, ?)')
        ->execute([$email, $mobile, $hash, $status]);
    $uid = (int) $pdo->lastInsertId();
    $rid = t_role_id($pdo, $role);
    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]);
    return $uid;
}

function t_make_distributor(PDO $pdo, ?int $userId, string $code, string $email, string $mobile, string $approval = 'approved', string $activation = 'active'): int
{
    $pdo->prepare(
        'INSERT INTO distributors (user_id, distributor_code, name, mobile, email, address, pincode, approval_status, activation_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$userId, $code, 'Test Dist ' . $code, $mobile, $email, 'Test Address', '400043', $approval, $activation]);
    return (int) $pdo->lastInsertId();
}

$sfx = bin2hex(random_bytes(4));

echo "=== Team E PR #33 Remediation Test Suite (DB: {$dbName}) ===\n";

// ------------------------------------------------------------------
// Finding 1: Token purpose & never reactivate blocked/suspended users
// ------------------------------------------------------------------
try {
    $blockedUid = t_make_user($pdo, "blocked_{$sfx}@example.test", '91' . random_int(10000000, 99999999), 'blocked', 'distributor');
    $blockedDid = t_make_distributor($pdo, $blockedUid, 'DISB' . strtoupper($sfx), "blocked_{$sfx}@example.test", '91' . random_int(10000000, 99999999), 'approved', 'active');
    $tokBlocked = dist_issue_user_token($pdo, $blockedUid, $blockedDid, 'password_reset', 3600, $distSchema);
    $resBlocked = dist_consume_token_and_set_password($pdo, (string) $tokBlocked, 'NewPass999', $distSchema);
    $stBlocked = (string) $pdo->query("SELECT status FROM users WHERE id = {$blockedUid}")->fetchColumn();
    t_assert(
        $resBlocked['success'] === false && $stBlocked === 'blocked',
        'F1a: password_reset must NOT reactivate a blocked user',
        "success=" . var_export($resBlocked['success'], true) . ", status={$stBlocked}"
    );

    $suspUid = t_make_user($pdo, "inact_{$sfx}@example.test", '92' . random_int(10000000, 99999999), 'inactive', 'distributor');
    $suspDid = t_make_distributor($pdo, $suspUid, 'DISS' . strtoupper($sfx), "inact_{$sfx}@example.test", '92' . random_int(10000000, 99999999), 'approved', 'inactive');
    $tokSusp = dist_issue_user_token($pdo, $suspUid, $suspDid, 'password_reset', 3600, $distSchema);
    $resSusp = dist_consume_token_and_set_password($pdo, (string) $tokSusp, 'NewPass999', $distSchema);
    $stSusp = (string) $pdo->query("SELECT status FROM users WHERE id = {$suspUid}")->fetchColumn();
    t_assert(
        $resSusp['success'] === false && $stSusp === 'inactive',
        'F1b: password_reset must NOT reactivate an inactive user',
        "success=" . var_export($resSusp['success'], true) . ", status={$stSusp}"
    );

    $nonDistUid = t_make_user($pdo, "member_{$sfx}@example.test", '93' . random_int(10000000, 99999999), 'active', 'member');
    $nonDistDid = t_make_distributor($pdo, $nonDistUid, 'DISM' . strtoupper($sfx), "member_{$sfx}@example.test", '93' . random_int(10000000, 99999999), 'approved', 'active');
    $tokNonDist = dist_issue_user_token($pdo, $nonDistUid, $nonDistDid, 'password_reset', 3600, $distSchema);
    $resNonDist = dist_consume_token_and_set_password($pdo, (string) $tokNonDist, 'NewPass999', $distSchema);
    t_assert(
        $resNonDist['success'] === false,
        'F1c: token consumption rejects user without distributor role',
        'success=' . var_export($resNonDist['success'], true)
    );

    $activeUid = t_make_user($pdo, "active_{$sfx}@example.test", '94' . random_int(10000000, 99999999), 'active', 'distributor');
    $activeDid = t_make_distributor($pdo, $activeUid, 'DISA' . strtoupper($sfx), "active_{$sfx}@example.test", '94' . random_int(10000000, 99999999), 'approved', 'active');
    $tokActive = dist_issue_user_token($pdo, $activeUid, $activeDid, 'password_reset', 3600, $distSchema);
    $resActive = dist_consume_token_and_set_password($pdo, (string) $tokActive, 'NewPass999', $distSchema);
    $resReplay = dist_consume_token_and_set_password($pdo, (string) $tokActive, 'NewPass888', $distSchema);
    t_assert(
        $resActive['success'] === true && $resReplay['success'] === false,
        'F1d: active distributor password_reset succeeds once and rejects replay',
        "first=" . var_export($resActive['success'], true) . ", replay=" . var_export($resReplay['success'], true)
    );
} catch (Throwable $e) {
    t_assert(false, 'F1: exception', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 2: Prevent unauthorized RBAC role linking on approval
// ------------------------------------------------------------------
try {
    $adminEmail = "existing_admin_{$sfx}@example.test";
    $adminUid = t_make_user($pdo, $adminEmail, '95' . random_int(10000000, 99999999), 'active', 'admin');
    $pendDid = t_make_distributor($pdo, null, 'PEND-' . strtoupper($sfx), $adminEmail, '95' . random_int(10000000, 99999999), 'pending', 'inactive');

    $threw = false;
    try {
        dist_admin_approve($pdo, $pendDid, $adminUid, 'Trying to hijack admin', $distSchema);
    } catch (Throwable $e) {
        $threw = true;
    }

    $distRoleId = t_role_id($pdo, 'distributor');
    $chkRole = $pdo->prepare('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?');
    $chkRole->execute([$adminUid, $distRoleId]);
    $roleLinked = (int) $chkRole->fetchColumn();
    $linkedUid = $pdo->query("SELECT user_id FROM distributors WHERE id = {$pendDid}")->fetchColumn();

    t_assert(
        $threw && $roleLinked === 0 && ($linkedUid === false || $linkedUid === null),
        'F2a: dist_admin_approve rejects linking existing non-distributor RBAC user',
        "threw=" . var_export($threw, true) . ", roleLinked={$roleLinked}, linkedUid=" . var_export($linkedUid, true)
    );

    $freshEmail = "fresh_dist_{$sfx}@example.test";
    $freshMob = '96' . random_int(10000000, 99999999);
    $freshDid = t_make_distributor($pdo, null, 'PEND-F' . strtoupper($sfx), $freshEmail, $freshMob, 'pending', 'inactive');
    $approveRes = dist_admin_approve($pdo, $freshDid, $adminUid, 'Legitimate approval', $distSchema);
    $freshLinkedUid = (int) $pdo->query("SELECT user_id FROM distributors WHERE id = {$freshDid}")->fetchColumn();
    $tokActivate = (string) ($approveRes['activation_token'] ?? '');
    $actRes = dist_consume_token_and_set_password($pdo, $tokActivate, 'FreshPass123', $distSchema);
    $freshUserStatus = (string) $pdo->query("SELECT status FROM users WHERE id = {$freshLinkedUid}")->fetchColumn();
    t_assert(
        $freshLinkedUid > 0 && $tokActivate !== '' && $actRes['success'] === true && $freshUserStatus === 'active',
        'F2b: fresh distributor approval creates pending user, issues token, and activates cleanly',
        "uid={$freshLinkedUid}, actSuccess=" . var_export($actRes['success'], true) . ", status={$freshUserStatus}"
    );
} catch (Throwable $e) {
    t_assert(false, 'F2: exception', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 3: Distributor commission row must have vendor_id = NULL
// ------------------------------------------------------------------
try {
    $distUid = t_make_user($pdo, "commdist_{$sfx}@example.test", '97' . random_int(10000000, 99999999), 'active', 'distributor');
    $distId = t_make_distributor($pdo, $distUid, 'DISC' . strtoupper($sfx), "commdist_{$sfx}@example.test", '97' . random_int(10000000, 99999999), 'approved', 'active');
    $adminUid2 = t_make_user($pdo, "commadmin_{$sfx}@example.test", '98' . random_int(10000000, 99999999), 'active', 'admin');

    $venUid = t_make_user($pdo, "commven_{$sfx}@example.test", '99' . random_int(10000000, 99999999), 'active', 'vendor');
    $pdo->prepare(
        "INSERT INTO vendors (user_id, distributor_id, vendor_code, business_name, contact_person, contact_number, address, pincode, email, approval_status, activation_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', 'active')"
    )->execute([$venUid, $distId, 'VENC' . strtoupper($sfx), 'Test Vendor Shop', 'Test Vendor', '99' . random_int(10000000, 99999999), 'Vendor Street', '400043', "commven_{$sfx}@example.test"]);
    $venId = (int) $pdo->lastInsertId();

    // Direct member registration test on main schema (10% distributor commission, idempotent)
    $memMob = '90' . random_int(10000000, 99999999);
    $pdo->prepare(
        "INSERT INTO members (member_code, distributor_id, full_name, mobile, address, pincode)
         VALUES (?, ?, 'Direct Dist Member', ?, 'Member Street', '400043')"
    )->execute(['MEM' . strtoupper($sfx), $distId, $memMob]);
    $memId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO member_registrations (member_id, vendor_id, distributor_id, registration_type, card_type, status, amount, terms_accepted)
         VALUES (?, NULL, ?, 'self', 'gold', 'successful', 299.00, 1)"
    )->execute([$memId, $distId]);
    $regId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO payments (registration_id, member_id, amount, status, verification_status, gateway, gateway_transaction_id, payment_date)
         VALUES (?, ?, 299.00, 'successful', 'verified', 'mock', ?, NOW())"
    )->execute([$regId, $memId, 'TXN_M_' . strtoupper($sfx)]);
    $payId = (int) $pdo->lastInsertId();

    $cRes = dist_admin_record_commission_for_payment($pdo, $payId, $adminUid2, $distSchema, dist_config());
    $cRow = $pdo->prepare('SELECT recipient_type, distributor_id, vendor_id, commission_percent, commission_amount FROM commission_ledger WHERE id = ?');
    $cRow->execute([(int) $cRes['ledger_id']]);
    $ledger = $cRow->fetch();
    $dupRes = dist_admin_record_commission_for_payment($pdo, $payId, $adminUid2, $distSchema, dist_config());

    // Vendor-registration test with non-null payments.vendor_id + chk_commission_recipient
    $vregDb = 'aapla_team_e_pr33_vreg_test';
    $pdo->exec("DROP DATABASE IF EXISTS `{$vregDb}`");
    $pdo->exec("CREATE DATABASE `{$vregDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $vPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) getenv('DB_HOST'), (int) getenv('DB_PORT'), $vregDb),
        (string) getenv('DB_USER'),
        (string) getenv('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $vPdo->exec('CREATE TABLE distributors (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, distributor_code VARCHAR(30) NOT NULL, name VARCHAR(150) NOT NULL)');
    $vPdo->exec("CREATE TABLE payments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, registration_type VARCHAR(40) NOT NULL, vendor_id BIGINT UNSIGNED NULL, distributor_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, commissionable_amount DECIMAL(12,2) NOT NULL, status VARCHAR(30) NOT NULL, verification_status VARCHAR(30) NOT NULL, refund_status VARCHAR(30) NOT NULL DEFAULT 'none', gateway VARCHAR(40) NULL, gateway_transaction_id VARCHAR(100) NULL, payment_date DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $vPdo->exec("CREATE TABLE commission_ledger (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        recipient_type ENUM('distributor','vendor') NOT NULL,
        distributor_id BIGINT UNSIGNED NULL,
        vendor_id BIGINT UNSIGNED NULL,
        source_type VARCHAR(40) NOT NULL,
        source_payment_id BIGINT UNSIGNED NULL,
        commission_rule_id BIGINT UNSIGNED NULL,
        commission_key VARCHAR(120) NOT NULL UNIQUE,
        commission_percent DECIMAL(5,2) NOT NULL,
        commissionable_amount DECIMAL(12,2) NOT NULL,
        commission_amount DECIMAL(12,2) NOT NULL,
        status VARCHAR(30) NOT NULL,
        payment_status VARCHAR(30) NOT NULL,
        calculation_date DATETIME NOT NULL,
        paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        pending_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        calculated_by BIGINT UNSIGNED NULL,
        CONSTRAINT chk_commission_recipient CHECK (
            (recipient_type = 'distributor' AND distributor_id IS NOT NULL AND vendor_id IS NULL)
            OR (recipient_type = 'vendor' AND vendor_id IS NOT NULL AND distributor_id IS NULL)
        )
    )");
    $vPdo->exec("INSERT INTO distributors (id, distributor_code, name) VALUES (1, 'DIS0001', 'VReg Dist')");
    $vPdo->exec("INSERT INTO payments (id, registration_type, vendor_id, distributor_id, amount, commissionable_amount, status, verification_status, gateway, gateway_transaction_id, payment_date) VALUES (10, 'vendor_registration', 77, 1, 299.00, 299.00, 'successful', 'verified', 'mock', 'TXN_VREG', NOW())");
    $vSchema = new SchemaAdapter($vPdo);
    $vRes = dist_admin_record_commission_for_payment($vPdo, 10, 1, $vSchema, dist_config());
    $vLedger = $vPdo->query('SELECT recipient_type, distributor_id, vendor_id, commission_percent, commission_amount FROM commission_ledger WHERE id = ' . (int) $vRes['ledger_id'])->fetch();
    $pdo->exec("DROP DATABASE IF EXISTS `{$vregDb}`");

    t_assert(
        $cRes['created'] === true
            && $ledger
            && $ledger['recipient_type'] === 'distributor'
            && (int) $ledger['distributor_id'] === $distId
            && $ledger['vendor_id'] === null
            && (string) $ledger['commission_percent'] === '10.00'
            && (string) $ledger['commission_amount'] === '29.90'
            && $dupRes['created'] === false
            && $vRes['created'] === true
            && $vLedger
            && $vLedger['vendor_id'] === null
            && (string) $vLedger['commission_amount'] === '29.90',
        'F3: distributor commission (direct member + vendor_registration) inserts vendor_id=NULL with 10% (29.90) and prevents duplicates',
        json_encode(['cRes' => $cRes, 'vRes' => $vRes, 'vLedger' => $vLedger])
    );
} catch (Throwable $e) {
    t_assert(false, 'F3: distributor commission constraint/recording failed', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 4: SMTP transport selection & dev-log not marked 'sent'
// ------------------------------------------------------------------
try {
    $transportDefault = strtolower((string) (dist_config()['mail']['transport'] ?? ''));
    t_assert(
        $transportDefault !== 'log',
        'F4a: default mail.transport does not hard-lock to log (allows auto SMTP)',
        "transport='{$transportDefault}'"
    );

    $testTo = "mailcheck_{$sfx}@example.test";
    $sent = dist_send_notification($testTo, 'PR33 Mail Check', 'Hello', $pdo, $distSchema, 'pr33_check', null);
    $logStmt = $pdo->prepare('SELECT status, sent_at FROM email_logs WHERE recipient_email = ? ORDER BY id DESC LIMIT 1');
    $logStmt->execute([$testTo]);
    $logRow = $logStmt->fetch();
    t_assert(
        $sent === false && $logRow && $logRow['status'] !== 'sent' && $logRow['sent_at'] === null,
        'F4b: dev-log fallback does NOT return true or record email_logs.status=sent',
        json_encode(['sent' => $sent, 'logRow' => $logRow])
    );
} catch (Throwable $e) {
    t_assert(false, 'F4: exception', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 5: No external email side effects before transaction commit
// ------------------------------------------------------------------
try {
    $mailDevLog = dirname(__DIR__) . '/mail_dev.log';
    $beforeSize = is_file($mailDevLog) ? (int) filesize($mailDevLog) : 0;
    $regEmail = "txrollback_{$sfx}@example.test";
    $regMob = '90' . random_int(10000000, 99999999);
    $ref = new ReflectionFunction('dist_register_application');
    $supportsDefer = $ref->getNumberOfParameters() >= 4;

    if ($supportsDefer) {
        $pdo->beginTransaction();
        $regRes = dist_register_application($pdo, [
            'full_name'      => 'Rollback Test User',
            'contact_number' => $regMob,
            'alt_contact'    => null,
            'email'          => $regEmail,
            'address'        => 'Rollback Street',
            'pincode'        => '400043',
            'terms_accepted' => 1,
        ], $distSchema, true);
        $pdo->rollBack();
        clearstatcache(true, $mailDevLog);
        $afterSize = is_file($mailDevLog) ? (int) filesize($mailDevLog) : 0;
        $registerSrc = (string) file_get_contents(dirname(__DIR__) . '/register.php');
        t_assert(
            $regRes['success'] === true && !empty($regRes['notification']) && $afterSize === $beforeSize && str_contains($registerSrc, 'notification'),
            'F5: dist_register_application defers external notification until after commit',
            "beforeBytes={$beforeSize}, afterBytes={$afterSize}"
        );
    } else {
        $pdo->beginTransaction();
        dist_register_application($pdo, [
            'full_name'      => 'Rollback Test User',
            'contact_number' => $regMob,
            'alt_contact'    => null,
            'email'          => $regEmail,
            'address'        => 'Rollback Street',
            'pincode'        => '400043',
            'terms_accepted' => 1,
        ], $distSchema);
        $pdo->rollBack();
        clearstatcache(true, $mailDevLog);
        $afterSize = is_file($mailDevLog) ? (int) filesize($mailDevLog) : 0;
        t_assert(
            $afterSize === $beforeSize,
            'F5: dist_register_application must not emit external notification before commit',
            "beforeBytes={$beforeSize}, afterBytes={$afterSize} (phantom email emitted inside rolled-back tx)"
        );
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    t_assert(false, 'F5: exception', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 6: hasTable('commission_ledger') guard
// ------------------------------------------------------------------
try {
    $noLedgerDb = 'aapla_team_e_pr33_nocl_test';
    $pdo->exec("DROP DATABASE IF EXISTS `{$noLedgerDb}`");
    $pdo->exec("CREATE DATABASE `{$noLedgerDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $noclPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) getenv('DB_HOST'), (int) getenv('DB_PORT'), $noLedgerDb),
        (string) getenv('DB_USER'),
        (string) getenv('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $noclPdo->exec('CREATE TABLE distributors (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, distributor_code VARCHAR(30) NOT NULL, name VARCHAR(150) NOT NULL)');
    $noclPdo->exec('CREATE TABLE payments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, distributor_id BIGINT UNSIGNED NULL, amount DECIMAL(10,2) NOT NULL DEFAULT 0.00, status VARCHAR(20) NOT NULL DEFAULT "successful", verification_status VARCHAR(20) NOT NULL DEFAULT "verified", gateway_transaction_id VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $noLedgerSchema = new SchemaAdapter($noclPdo);
    $pendingRows = dist_fetch_pending_distributor_payments($noclPdo, $noLedgerSchema, 10);
    $pdo->exec("DROP DATABASE IF EXISTS `{$noLedgerDb}`");
    t_assert(
        $pendingRows === [],
        'F6: dist_fetch_pending_distributor_payments returns [] when commission_ledger table is absent',
        'Returned non-empty result'
    );
} catch (Throwable $e) {
    t_assert(false, 'F6: threw when commission_ledger missing', $e->getMessage());
}

// ------------------------------------------------------------------
// Finding 7: No hardcoded d.name in forgot_password.php OR payout notification query
// ------------------------------------------------------------------
try {
    $fpSrc = (string) file_get_contents(dirname(__DIR__) . '/forgot_password.php');
    $libSrc = (string) file_get_contents(dirname(__DIR__) . '/includes/distributor_lib.php');
    t_assert(
        !str_contains($fpSrc, 'd.name AS dist_name') && str_contains($fpSrc, "name_col"),
        'F7a: forgot_password.php uses SchemaAdapter distributorMap()[name_col] instead of hardcoded d.name',
        'Found hardcoded d.name AS dist_name in forgot_password.php'
    );
    t_assert(
        !str_contains($libSrc, 'SELECT user_id, name, email FROM distributors') && str_contains($libSrc, '$distNameCol AS dist_name') === false && str_contains($libSrc, '{$distNameCol} AS dist_name'),
        'F7b: dist_admin_transition_commission payout notification uses dynamic name_col',
        'Hardcoded SELECT user_id, name, email FROM distributors found'
    );

    // Execute dist_admin_transition_commission('paid') against an alternate full_name-only distributors schema
    $altDb = 'aapla_team_e_pr33_altname_test';
    $pdo->exec("DROP DATABASE IF EXISTS `{$altDb}`");
    $pdo->exec("CREATE DATABASE `{$altDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $aPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) getenv('DB_HOST'), (int) getenv('DB_PORT'), $altDb),
        (string) getenv('DB_USER'),
        (string) getenv('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $aPdo->exec("CREATE TABLE distributors (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NULL, distributor_code VARCHAR(30) NOT NULL, full_name VARCHAR(150) NOT NULL, contact_number VARCHAR(20) NOT NULL, email VARCHAR(190) NULL, status VARCHAR(30) NOT NULL DEFAULT 'approved')");
    $aPdo->exec("CREATE TABLE commission_ledger (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, recipient_type VARCHAR(20) NOT NULL, distributor_id BIGINT UNSIGNED NULL, vendor_id BIGINT UNSIGNED NULL, commission_amount DECIMAL(12,2) NOT NULL, paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, pending_amount DECIMAL(12,2) NOT NULL, status VARCHAR(30) NOT NULL, payment_status VARCHAR(30) NOT NULL, payment_reference VARCHAR(100) NULL, notes TEXT NULL, payout_date DATETIME NULL)");
    $aPdo->exec("INSERT INTO distributors (id, user_id, distributor_code, full_name, contact_number, email, status) VALUES (1, NULL, 'DIS0099', 'Alt Schema Dist', '9999988888', 'altdist@example.test', 'approved')");
    $aPdo->exec("INSERT INTO commission_ledger (id, recipient_type, distributor_id, vendor_id, commission_amount, paid_amount, pending_amount, status, payment_status) VALUES (1, 'distributor', 1, NULL, 29.90, 0.00, 29.90, 'approved', 'pending')");
    $aSchema = new SchemaAdapter($aPdo);
    dist_admin_transition_commission($aPdo, 1, 'paid', 1, 'UTR-ALT-1', 'Alt schema payout', $aSchema);
    $aStatus = (string) $aPdo->query('SELECT status FROM commission_ledger WHERE id = 1')->fetchColumn();
    $pdo->exec("DROP DATABASE IF EXISTS `{$altDb}`");
    t_assert(
        $aStatus === 'paid',
        'F7c: dist_admin_transition_commission payout notification succeeds on alternate full_name-only schema',
        "status={$aStatus}"
    );
} catch (Throwable $e) {
    t_assert(false, 'F7: exception', $e->getMessage());
}

echo "\n=== Summary: {$passed} passed, {$failed} failed ===\n";
if ($failed > 0) {
    exit(1);
}
exit(0);
