<?php
/**
 * Targeted regression suite for all 7 Team E PR #33 findings.
 *
 * Uses a dedicated disposable database specified by DB_NAME (must end with _test).
 * Never drops databases that were not created by the current test execution.
 * Example:
 *   DB_HOST=127.0.0.1 DB_PORT=33307 DB_NAME=aapla_team_e_ready_test DB_USER=root DB_PASS= php modules/distributors/tests/pr33_remediation_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

ob_start();
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'CLI';

$dbName = (string) (getenv('DB_NAME') ?: '');
if ($dbName === '' || !str_ends_with($dbName, '_test') || !preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "SAFETY ABORT: DB_NAME must be set to a disposable database ending with '_test'. Got: '{$dbName}'\n");
    exit(2);
}

// Keep in-process notification calls (F2b, F5, F7c) isolated from external SMTP; F4a/F4b/F4c test transports explicitly via subprocesses.
putenv('AAPLA_MAIL_TRANSPORT=log');
putenv('MAIL_MAILER=log');
$_SERVER['AAPLA_MAIL_TRANSPORT'] = 'log';
$_SERVER['MAIL_MAILER'] = 'log';

require_once dirname(__DIR__) . '/includes/bootstrap.php';

// Verify the actual connected database identity matches DB_NAME before running any writes.
$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== $dbName) {
    fwrite(STDERR, "SAFETY ABORT: Connected database '{$actualDb}' does not match DB_NAME '{$dbName}'.\n");
    exit(2);
}

// Bootstrap central schema + seed automatically if executed standalone against a fresh empty *_test DB.
if (!$distSchema->hasTable('users') || !$distSchema->hasTable('commission_ledger')) {
    $mainSchemaPath = DIST_PROJECT_ROOT . '/database/schema.sql';
    $mainSeedPath   = DIST_PROJECT_ROOT . '/database/seed.sql';
    if (!is_file($mainSchemaPath) || !is_file($mainSeedPath)) {
        fwrite(STDERR, "Central database/schema.sql or database/seed.sql not found.\n");
        exit(2);
    }
    $loadSql = static function (string $rawSql): array {
        $withoutTriggers = preg_replace('/DELIMITER\s+\/\/.*?(?:DELIMITER\s*;|\z)/si', '', $rawSql) ?? $rawSql;
        $withoutDbSelect = preg_replace('/^\s*(?:CREATE\s+DATABASE\b.*?;|USE\s+`?aapla_sarthi`?\s*;)/ims', '', $withoutTriggers) ?? $withoutTriggers;
        $clean = preg_replace('/^\s*--.*$/m', '', $withoutDbSelect) ?? $withoutDbSelect;
        return array_values(array_filter(array_map('trim', explode(';', $clean)), static fn (string $s): bool => $s !== ''));
    };
    foreach ($loadSql((string) file_get_contents($mainSchemaPath)) as $sql) {
        $st = $pdo->query($sql);
        if ($st instanceof PDOStatement) {
            $st->fetchAll();
            $st->closeCursor();
        }
    }
    foreach ($loadSql((string) file_get_contents($mainSeedPath)) as $sql) {
        $st = $pdo->query($sql);
        if ($st instanceof PDOStatement) {
            $st->fetchAll();
            $st->closeCursor();
        }
    }
    $distSchema = new SchemaAdapter($pdo);
}

$passed = 0;
$failed = 0;
$skipped = 0;
$failures = [];
$runId = bin2hex(random_bytes(4));

/** @var list<string> Temporary databases created exclusively by this run. */
$createdTempDbs = [];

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

function t_skip(string $name, string $reason): void
{
    global $skipped;
    $skipped++;
    echo "[SKIP] {$name} -- {$reason}\n";
}

function t_is_create_db_denied(Throwable $e): bool
{
    $msg = strtolower($e->getMessage());
    return str_contains($msg, '1044') || str_contains($msg, 'access denied for user') && str_contains($msg, 'to database');
}

/**
 * Resolve effective DB connection details using shared config/db.php + active test DB name.
 *
 * @return array{host: string, port: int, username: string, password: string, database: string}
 */
function t_resolved_db_params(string $dbOverride): array
{
    $cfg = function_exists('db_config') ? db_config() : [];
    $host = (string) ($cfg['host'] ?? getenv('DB_HOST') ?: '127.0.0.1');
    $port = (int) ($cfg['port'] ?? getenv('DB_PORT') ?: 3306);
    $user = (string) ($cfg['username'] ?? (getenv('DB_USERNAME') ?: getenv('DB_USER') ?: 'root'));
    $pass = array_key_exists('password', $cfg)
        ? (string) $cfg['password']
        : (string) (getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : (getenv('DB_PASS') ?: ''));
    return [
        'host'     => $host !== '' ? $host : '127.0.0.1',
        'port'     => $port > 0 ? $port : 3306,
        'username' => $user !== '' ? $user : 'root',
        'password' => $pass,
        'database' => $dbOverride,
    ];
}

/**
 * Build a clean OS child environment inheriting host vars plus resolved DB credentials.
 *
 * @param array<string, string> $overrides
 * @return array<string, string>
 */
function t_child_env(string $dbName, array $overrides = []): array
{
    $raw = getenv();
    $env = is_array($raw) ? $raw : [];
    $db = t_resolved_db_params($dbName);
    $env['DB_HOST'] = $db['host'];
    $env['DB_PORT'] = (string) $db['port'];
    $env['DB_NAME'] = $db['database'];
    $env['DB_USERNAME'] = $db['username'];
    $env['DB_PASSWORD'] = $db['password'];
    $env['DB_USER'] = $db['username'];
    $env['DB_PASS'] = $db['password'];
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($env[$k]);
        } else {
            $env[$k] = (string) $v;
        }
    }
    return $env;
}

/**
 * Execute an inline PHP script in a clean subprocess without a shell wrapper.
 *
 * @param list<string>          $args
 * @param array<string, string> $env
 * @return array{out: string, err: string}
 */
function t_run_php_snippet(string $runId, string $tag, string $code, array $args, array $env): array
{
    $script = sys_get_temp_dir() . "/aapla_{$tag}_{$runId}.php";
    file_put_contents($script, $code);
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $proc = proc_open(
        $cmd,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env,
        ['bypass_shell' => true]
    );
    $out = '';
    $err = '';
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    @unlink($script);
    return ['out' => $out, 'err' => $err];
}

/**
 * Create a unique per-run disposable database and register it for safe finally cleanup.
 *
 * @return array{name: string, pdo: PDO}
 */
function t_create_temp_db(PDO $adminPdo, string $label, string $runId): array
{
    global $createdTempDbs;
    $safeLabel = preg_replace('/[^a-z0-9_]/', '', strtolower($label)) ?: 'tmp';
    $tmpName = "aapla_pr33_{$safeLabel}_{$runId}_test";
    if (!preg_match('/^aapla_pr33_[a-z0-9_]+_test$/', $tmpName)) {
        throw new RuntimeException("Unsafe temp DB name: {$tmpName}");
    }

    // Refuse to reuse or overwrite an existing database.
    $existsStmt = $adminPdo->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1');
    $existsStmt->execute([$tmpName]);
    if ($existsStmt->fetchColumn() !== false) {
        throw new RuntimeException("Temporary database '{$tmpName}' already exists; refusing to touch it.");
    }

    $adminPdo->exec("CREATE DATABASE `{$tmpName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $createdTempDbs[] = $tmpName;

    $db = t_resolved_db_params($tmpName);
    $tmpPdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $db['host'],
            $db['port'],
            $tmpName
        ),
        $db['username'],
        $db['password'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $actual = (string) $tmpPdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== $tmpName) {
        throw new RuntimeException("Temp DB identity mismatch: expected '{$tmpName}', got '{$actual}'.");
    }

    return ['name' => $tmpName, 'pdo' => $tmpPdo];
}

function t_drop_temp_db(PDO $adminPdo, string $tmpName): void
{
    global $createdTempDbs;
    $idx = array_search($tmpName, $createdTempDbs, true);
    if ($idx === false) {
        throw new RuntimeException("Refusing to drop database '{$tmpName}' not created by this test run.");
    }
    $adminPdo->exec("DROP DATABASE `{$tmpName}`");
    unset($createdTempDbs[$idx]);
}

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

$sfx = $runId;
echo "=== Team E PR #33 Remediation Test Suite (DB: {$actualDb}, run: {$runId}) ===\n";

try {
    // ------------------------------------------------------------------
    // Finding 1: Token purpose & never reactivate blocked/inactive users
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
            'success=' . var_export($resBlocked['success'], true) . ", status={$stBlocked}"
        );

        $inactUid = t_make_user($pdo, "inact_{$sfx}@example.test", '92' . random_int(10000000, 99999999), 'inactive', 'distributor');
        $inactDid = t_make_distributor($pdo, $inactUid, 'DISS' . strtoupper($sfx), "inact_{$sfx}@example.test", '92' . random_int(10000000, 99999999), 'approved', 'inactive');
        $tokInact = dist_issue_user_token($pdo, $inactUid, $inactDid, 'password_reset', 3600, $distSchema);
        $resInact = dist_consume_token_and_set_password($pdo, (string) $tokInact, 'NewPass999', $distSchema);
        $stInact = (string) $pdo->query("SELECT status FROM users WHERE id = {$inactUid}")->fetchColumn();
        t_assert(
            $resInact['success'] === false && $stInact === 'inactive',
            'F1b: password_reset must NOT reactivate an inactive user',
            'success=' . var_export($resInact['success'], true) . ", status={$stInact}"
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
            'first=' . var_export($resActive['success'], true) . ', replay=' . var_export($resReplay['success'], true)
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
            'threw=' . var_export($threw, true) . ", roleLinked={$roleLinked}, linkedUid=" . var_export($linkedUid, true)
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

        $vRes = null;
        $vLedger = null;
        $vregSkipped = false;
        try {
            $vregTmp = t_create_temp_db($pdo, 'vreg', $runId);
            try {
                $vPdo = $vregTmp['pdo'];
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
            } finally {
                t_drop_temp_db($pdo, $vregTmp['name']);
            }
        } catch (Throwable $tmpErr) {
            if (!t_is_create_db_denied($tmpErr)) {
                throw $tmpErr;
            }
            $vregSkipped = true;
        }

        $centralF3Ok = $cRes['created'] === true
            && $ledger
            && $ledger['recipient_type'] === 'distributor'
            && (int) $ledger['distributor_id'] === $distId
            && $ledger['vendor_id'] === null
            && (string) $ledger['commission_percent'] === '10.00'
            && (string) $ledger['commission_amount'] === '29.90'
            && $dupRes['created'] === false;

        if ($vregSkipped) {
            t_assert(
                $centralF3Ok,
                'F3: distributor commission (central chk_commission_recipient) inserts vendor_id=NULL with 10% (29.90) and prevents duplicates',
                json_encode(['cRes' => $cRes, 'ledger' => $ledger])
            );
            t_skip('F3b: vendor_registration isolated temp-DB CHECK test', 'MySQL user lacks CREATE DATABASE privilege');
        } else {
            t_assert(
                $centralF3Ok
                    && ($vRes['created'] ?? false) === true
                    && $vLedger
                    && $vLedger['vendor_id'] === null
                    && (string) $vLedger['commission_amount'] === '29.90',
                'F3: distributor commission (direct member + vendor_registration) inserts vendor_id=NULL with 10% (29.90) and prevents duplicates',
                json_encode(['cRes' => $cRes, 'vRes' => $vRes, 'vLedger' => $vLedger])
            );
        }
    } catch (Throwable $e) {
        t_assert(false, 'F3: distributor commission constraint/recording failed', $e->getMessage());
    }

    // ------------------------------------------------------------------
    // Finding 4: Deterministic SMTP auto-selection vs dev-log fallback
    // ------------------------------------------------------------------
    try {
        $bootstrapPath = dirname(__DIR__) . '/includes/bootstrap.php';

        // F4a: Check default mail.transport in an isolated child PHP process without forced or .env-injected mail transport.
        $f4aRes = t_run_php_snippet(
            $runId,
            'f4a',
            "<?php\ndeclare(strict_types=1);\n\$_SERVER['REQUEST_METHOD'] = 'CLI';\n\$_ENV['AAPLA_MAIL_TRANSPORT'] = '';\n\$_SERVER['AAPLA_MAIL_TRANSPORT'] = '';\n\$_ENV['MAIL_MAILER'] = '';\n\$_SERVER['MAIL_MAILER'] = '';\nrequire_once " . var_export($bootstrapPath, true) . ";\necho strtolower((string) (dist_config()['mail']['transport'] ?? ''));\n",
            [],
            t_child_env($actualDb, ['AAPLA_MAIL_TRANSPORT' => '', 'MAIL_MAILER' => ''])
        );
        $transportDefault = $f4aRes['out'];
        $f4aErr = $f4aRes['err'];
        $bootstrapSrcMail = (string) file_get_contents($bootstrapPath);
        $bootstrapDefaultAuto = str_contains($bootstrapSrcMail, "env_value('MAIL_MAILER', 'auto')")
            && !str_contains($bootstrapSrcMail, "env_value('MAIL_MAILER', 'log')");
        t_assert(
            $transportDefault === 'auto' && $bootstrapDefaultAuto,
            'F4a: default mail.transport is auto (allows SMTP when configured)',
            "transport='{$transportDefault}', bootstrapAuto=" . var_export($bootstrapDefaultAuto, true) . ($f4aErr !== '' ? " err={$f4aErr}" : '')
        );

        // F4b: Dev-log fallback isolated cleanly from live SMTP config must return false and record status='pending'.
        $testTo = "mailcheck_{$sfx}@example.test";
        $f4bRes = t_run_php_snippet(
            $runId,
            'f4b',
            "<?php\ndeclare(strict_types=1);\n\$_SERVER['REQUEST_METHOD'] = 'CLI';\nrequire_once " . var_export($bootstrapPath, true) . ";\n\$ok = dist_send_notification(\$argv[1], 'PR33 DevLog Check', 'Hello', \$pdo, \$distSchema, 'pr33_devlog', null);\necho json_encode(['ok' => \$ok]);\n",
            [$testTo],
            t_child_env($actualDb, ['AAPLA_MAIL_TRANSPORT' => 'log', 'MAIL_MAILER' => 'log'])
        );
        $f4bOut = $f4bRes['out'];
        $f4bJson = json_decode($f4bOut, true);
        $sentLog = $f4bJson['ok'] ?? null;
        $logStmt = $pdo->prepare('SELECT status, sent_at, error_message FROM email_logs WHERE recipient_email = ? ORDER BY id DESC LIMIT 1');
        $logStmt->execute([$testTo]);
        $logRow = $logStmt->fetch();
        t_assert(
            $sentLog === false && $logRow && $logRow['status'] === 'pending' && $logRow['sent_at'] === null,
            'F4b: dev-log fallback returns false and logs email_logs.status=pending (sent_at=NULL)',
            json_encode(['sent' => $sentLog, 'out' => $f4bOut, 'logRow' => $logRow])
        );

        // F4c: Local fake SMTP server on 127.0.0.1 ephemeral port (zero external network).
        $fakeSmtpPortFile = sys_get_temp_dir() . '/aapla_fake_smtp_port_' . $runId . '.txt';
        $fakeSmtpCaptFile = sys_get_temp_dir() . '/aapla_fake_smtp_msg_' . $runId . '.txt';
        $fakeSmtpScript   = sys_get_temp_dir() . '/aapla_fake_smtp_srv_' . $runId . '.php';
        file_put_contents($fakeSmtpScript, <<<'PHP'
<?php
$portFile = $argv[1];
$captFile = $argv[2];
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$srv) {
    fwrite(STDERR, "Fake SMTP bind failed: {$errstr}\n");
    exit(1);
}
$name = stream_socket_get_name($srv, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
file_put_contents($portFile, (string) $port);
$conn = @stream_socket_accept($srv, 10);
if (!$conn) {
    fclose($srv);
    exit(2);
}
fwrite($conn, "220 localhost ESMTP FakeSMTP\r\n");
$inData = false;
$captured = '';
while (($line = fgets($conn)) !== false) {
    if ($inData) {
        if (rtrim($line, "\r\n") === '.') {
            $inData = false;
            file_put_contents($captFile, $captured);
            fwrite($conn, "250 2.0.0 OK queued\r\n");
        } else {
            $captured .= $line;
        }
        continue;
    }
    $cmd = strtoupper(trim($line));
    if (str_starts_with($cmd, 'EHLO') || str_starts_with($cmd, 'HELO')) {
        fwrite($conn, "250-localhost\r\n250 AUTH LOGIN PLAIN\r\n");
    } elseif (str_starts_with($cmd, 'AUTH LOGIN')) {
        fwrite($conn, "334 VXNlcm5hbWU6\r\n");
        fgets($conn);
        fwrite($conn, "334 UGFzc3dvcmQ6\r\n");
        fgets($conn);
        fwrite($conn, "235 2.7.0 Authentication successful\r\n");
    } elseif (str_starts_with($cmd, 'AUTH PLAIN')) {
        fwrite($conn, "235 2.7.0 Authentication successful\r\n");
    } elseif (str_starts_with($cmd, 'MAIL FROM:')) {
        fwrite($conn, "250 2.1.0 OK\r\n");
    } elseif (str_starts_with($cmd, 'RCPT TO:')) {
        fwrite($conn, "250 2.1.5 OK\r\n");
    } elseif ($cmd === 'DATA') {
        $inData = true;
        fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n");
    } elseif ($cmd === 'QUIT') {
        fwrite($conn, "221 2.0.0 Bye\r\n");
        break;
    } else {
        fwrite($conn, "250 OK\r\n");
    }
}
fclose($conn);
fclose($srv);
PHP
        );

        $srvProc = null;
        try {
            $srvDesc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $srvProc = proc_open([PHP_BINARY, $fakeSmtpScript, $fakeSmtpPortFile, $fakeSmtpCaptFile], $srvDesc, $srvPipes, null, t_child_env($actualDb), ['bypass_shell' => true]);
            if (is_resource($srvProc) && isset($srvPipes[0]) && is_resource($srvPipes[0])) {
                fclose($srvPipes[0]);
            }
            $smtpPort = 0;
            for ($i = 0; $i < 40; $i++) {
                if (is_file($fakeSmtpPortFile) && (int) file_get_contents($fakeSmtpPortFile) > 0) {
                    $smtpPort = (int) file_get_contents($fakeSmtpPortFile);
                    break;
                }
                usleep(50000);
            }
            if ($smtpPort <= 0) {
                throw new RuntimeException('Local fake SMTP server did not start in time.');
            }

            $smtpTo = "fakesmtp_{$sfx}@example.test";
            $clientScript = sys_get_temp_dir() . '/aapla_fake_smtp_cli_' . $runId . '.php';
            $mailerPath = dirname(__DIR__) . '/includes/bootstrap.php';
            file_put_contents($clientScript, '<?php
declare(strict_types=1);
function mail_config(): array {
    return [
        "host" => "127.0.0.1",
        "port" => (int) $GLOBALS["argv"][1],
        "username" => "fakeuser@example.test",
        "password" => "fakepass",
        "encryption" => "none",
        "from" => ["address" => "noreply@example.test", "name" => "Aapla Test"],
    ];
}
function is_mail_configured(): bool { return true; }
require_once ' . var_export($mailerPath, true) . ';
$ok = dist_send_notification($argv[2], "PR33 FakeSMTP Subject", "Deterministic SMTP body", $pdo, $distSchema, "pr33_smtp", null);
echo json_encode(["ok" => $ok]);
');
            $env = t_child_env($actualDb, [
                'AAPLA_MAIL_TRANSPORT' => 'auto',
                'MAIL_MAILER'          => 'auto',
            ]);
            $cliDesc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $cliProc = proc_open([PHP_BINARY, $clientScript, (string) $smtpPort, $smtpTo], $cliDesc, $cliPipes, null, $env, ['bypass_shell' => true]);
            $cliOut = (string) stream_get_contents($cliPipes[1]);
            $cliErr = (string) stream_get_contents($cliPipes[2]);
            fclose($cliPipes[0]);
            fclose($cliPipes[1]);
            fclose($cliPipes[2]);
            proc_close($cliProc);
            @unlink($clientScript);

            $cliJson = json_decode(trim($cliOut), true);
            $smtpRowStmt = $pdo->prepare('SELECT status, sent_at FROM email_logs WHERE recipient_email = ? ORDER BY id DESC LIMIT 1');
            $smtpRowStmt->execute([$smtpTo]);
            $smtpRow = $smtpRowStmt->fetch();
            $capturedMsg = is_file($fakeSmtpCaptFile) ? (string) file_get_contents($fakeSmtpCaptFile) : '';

            t_assert(
                ($cliJson['ok'] ?? false) === true
                    && $smtpRow
                    && $smtpRow['status'] === 'sent'
                    && $smtpRow['sent_at'] !== null
                    && str_contains($capturedMsg, 'Deterministic SMTP body'),
                'F4c: auto transport delivers via local fake SMTP, returns true, and records email_logs.status=sent',
                json_encode(['out' => $cliOut, 'err' => $cliErr, 'row' => $smtpRow, 'capturedLen' => strlen($capturedMsg)])
            );
        } finally {
            if (is_resource($srvProc)) {
                foreach ($srvPipes ?? [] as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_terminate($srvProc);
                proc_close($srvProc);
            }
            @unlink($fakeSmtpPortFile);
            @unlink($fakeSmtpCaptFile);
            @unlink($fakeSmtpScript);
        }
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
        $noclSkipped = false;
        try {
            $noclTmp = t_create_temp_db($pdo, 'nocl', $runId);
            try {
                $noclPdo = $noclTmp['pdo'];
                $noclPdo->exec('CREATE TABLE distributors (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, distributor_code VARCHAR(30) NOT NULL, name VARCHAR(150) NOT NULL)');
                $noclPdo->exec('CREATE TABLE payments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, distributor_id BIGINT UNSIGNED NULL, amount DECIMAL(10,2) NOT NULL DEFAULT 0.00, status VARCHAR(20) NOT NULL DEFAULT "successful", verification_status VARCHAR(20) NOT NULL DEFAULT "verified", gateway_transaction_id VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
                $noLedgerSchema = new SchemaAdapter($noclPdo);
                $pendingRows = dist_fetch_pending_distributor_payments($noclPdo, $noLedgerSchema, 10);
            } finally {
                t_drop_temp_db($pdo, $noclTmp['name']);
            }
            t_assert(
                $pendingRows === [],
                'F6: dist_fetch_pending_distributor_payments returns [] when commission_ledger table is absent',
                'Returned non-empty result'
            );
        } catch (Throwable $tmpErr) {
            if (!t_is_create_db_denied($tmpErr)) {
                throw $tmpErr;
            }
            $noclSkipped = true;
            t_skip('F6: dist_fetch_pending_distributor_payments without commission_ledger', 'MySQL user lacks CREATE DATABASE privilege');
        }
    } catch (Throwable $e) {
        t_assert(false, 'F6: threw when commission_ledger missing', $e->getMessage());
    }

    // ------------------------------------------------------------------
    // Finding 7: Dynamic distributor name_col in forgot_password.php & payout notifications
    // ------------------------------------------------------------------
    try {
        $fpSrc = (string) file_get_contents(dirname(__DIR__) . '/forgot_password.php');
        $libSrc = (string) file_get_contents(dirname(__DIR__) . '/includes/distributor_lib.php');
        t_assert(
            !str_contains($fpSrc, 'd.name AS dist_name') && str_contains($fpSrc, 'name_col'),
            'F7a: forgot_password.php uses SchemaAdapter distributorMap()[name_col] instead of hardcoded d.name',
            'Found hardcoded d.name AS dist_name in forgot_password.php'
        );
        t_assert(
            !str_contains($libSrc, 'SELECT user_id, name, email FROM distributors') && str_contains($libSrc, '{$distNameCol} AS dist_name'),
            'F7b: dist_admin_transition_commission payout notification uses dynamic name_col',
            'Hardcoded SELECT user_id, name, email FROM distributors found'
        );

        // F7c: Alternate full_name-only schema with email_logs + notifications tables -> payout + email + in-app notification.
        try {
            $altTmp = t_create_temp_db($pdo, 'altname', $runId);
        } catch (Throwable $tmpErr) {
            if (!t_is_create_db_denied($tmpErr)) {
                throw $tmpErr;
            }
            $altTmp = null;
            t_skip('F7c/F7d: alternate full_name isolated schema checks', 'MySQL user lacks CREATE DATABASE privilege');
        }
        if ($altTmp !== null) {
        try {
            $aPdo = $altTmp['pdo'];
            $aPdo->exec("CREATE TABLE distributors (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NULL, distributor_code VARCHAR(30) NOT NULL, full_name VARCHAR(150) NOT NULL, contact_number VARCHAR(20) NOT NULL, email VARCHAR(190) NULL, status VARCHAR(30) NOT NULL DEFAULT 'approved')");
            $aPdo->exec("CREATE TABLE commission_ledger (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, recipient_type VARCHAR(20) NOT NULL, distributor_id BIGINT UNSIGNED NULL, vendor_id BIGINT UNSIGNED NULL, commission_amount DECIMAL(12,2) NOT NULL, paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, pending_amount DECIMAL(12,2) NOT NULL, status VARCHAR(30) NOT NULL, payment_status VARCHAR(30) NOT NULL, payment_reference VARCHAR(100) NULL, notes TEXT NULL, payout_date DATETIME NULL)");
            $aPdo->exec("CREATE TABLE email_logs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, recipient_email VARCHAR(190) NOT NULL, user_id BIGINT UNSIGNED NULL, subject VARCHAR(255) NOT NULL, email_type VARCHAR(100) NOT NULL, status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending', error_message TEXT NULL, sent_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $aPdo->exec("CREATE TABLE notifications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, title VARCHAR(200) NOT NULL, message TEXT NOT NULL, notification_type VARCHAR(50) NOT NULL DEFAULT 'general', related_reference VARCHAR(150) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $aPdo->exec("INSERT INTO distributors (id, user_id, distributor_code, full_name, contact_number, email, status) VALUES (1, 42, 'DIS0099', 'Alt Schema Dist', '9999988888', 'altdist@example.test', 'approved')");
            $aPdo->exec("INSERT INTO commission_ledger (id, recipient_type, distributor_id, vendor_id, commission_amount, paid_amount, pending_amount, status, payment_status) VALUES (1, 'distributor', 1, NULL, 29.90, 0.00, 29.90, 'approved', 'pending')");
            $aSchema = new SchemaAdapter($aPdo);

            dist_admin_transition_commission($aPdo, 1, 'paid', 1, 'UTR-ALT-1', 'Alt schema payout', $aSchema);
            $aLedger = $aPdo->query('SELECT status, payment_status, paid_amount, pending_amount, payment_reference FROM commission_ledger WHERE id = 1')->fetch();
            $aEmail = $aPdo->query("SELECT recipient_email, email_type, status FROM email_logs WHERE email_type = 'commission_paid' ORDER BY id DESC LIMIT 1")->fetch();
            $aNotif = $aPdo->query("SELECT user_id, title, related_reference FROM notifications WHERE related_reference = 'commission_status:1:paid' LIMIT 1")->fetch();

            t_assert(
                $aLedger
                    && $aLedger['status'] === 'paid'
                    && $aLedger['payment_status'] === 'paid'
                    && (string) $aLedger['paid_amount'] === '29.90'
                    && (string) $aLedger['pending_amount'] === '0.00'
                    && $aLedger['payment_reference'] === 'UTR-ALT-1'
                    && $aEmail
                    && $aEmail['recipient_email'] === 'altdist@example.test'
                    && $aEmail['status'] !== 'sent' // dev-log fallback in default test env
                    && $aNotif
                    && (int) $aNotif['user_id'] === 42,
                'F7c: alternate full_name schema persists payout, records email_logs, and creates in-app notification',
                json_encode(['ledger' => $aLedger, 'email' => $aEmail, 'notif' => $aNotif])
            );

            // F7d: Post-commit notification error must NOT throw or report committed payout as unsuccessful.
            $aPdo->exec("INSERT INTO commission_ledger (id, recipient_type, distributor_id, vendor_id, commission_amount, paid_amount, pending_amount, status, payment_status) VALUES (2, 'distributor', 1, NULL, 15.00, 0.00, 15.00, 'approved', 'pending')");
            $aPdo->exec('DROP TABLE distributors'); // Forces post-commit SELECT on distributors to fail
            $threwOnNotifyErr = false;
            try {
                dist_admin_transition_commission($aPdo, 2, 'paid', 1, 'UTR-ALT-2', 'Notify failure tolerance', $aSchema);
            } catch (Throwable $e) {
                $threwOnNotifyErr = true;
            }
            $aLedger2 = $aPdo->query('SELECT status, paid_amount, payment_reference FROM commission_ledger WHERE id = 2')->fetch();
            t_assert(
                $threwOnNotifyErr === false
                    && $aLedger2
                    && $aLedger2['status'] === 'paid'
                    && (string) $aLedger2['paid_amount'] === '15.00'
                    && $aLedger2['payment_reference'] === 'UTR-ALT-2',
                'F7d: post-commit notification failure does not throw or report committed payout as unsuccessful',
                json_encode(['threw' => $threwOnNotifyErr, 'ledger2' => $aLedger2])
            );
        } finally {
            t_drop_temp_db($pdo, $altTmp['name']);
        }
        }
    } catch (Throwable $e) {
        t_assert(false, 'F7: exception', $e->getMessage());
    }
} finally {
    // Safety net: ensure any temp DB created by this run is dropped even on unexpected errors.
    foreach (array_values($createdTempDbs) as $leftover) {
        try {
            t_drop_temp_db($pdo, $leftover);
        } catch (Throwable $cleanupErr) {
            fwrite(STDERR, "[WARN] Cleanup failed for {$leftover}: {$cleanupErr->getMessage()}\n");
        }
    }
}

ob_end_flush();
$skipNote = $skipped > 0 ? ", {$skipped} skipped" : '';
echo "\n=== Summary: {$passed} passed, {$failed} failed{$skipNote} ===\n";
if ($failed > 0) {
    exit(1);
}
exit(0);
