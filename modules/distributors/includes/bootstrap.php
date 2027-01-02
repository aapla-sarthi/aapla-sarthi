<?php
/**
 * Team E (Distributor Module) Bootstrap
 *
 * Uses the shared database connector and authentication/session helpers.
 * The ignored module-local file remains a compatibility source for local DB
 * settings when the root environment has not supplied any DB settings.
 */
declare(strict_types=1);

if (!defined('DIST_ROOT')) {
    define('DIST_ROOT', dirname(__DIR__));
}
if (!defined('DIST_PROJECT_ROOT')) {
    define('DIST_PROJECT_ROOT', dirname(__DIR__, 3));
}

require_once DIST_PROJECT_ROOT . '/config/app.php';

const DIST_SESSION_IDLE_SECONDS = 1800; // 30 minutes
const DIST_MAX_FAILED_LOGINS    = 5;
const DIST_LOCK_MINUTES         = 15;
const DIST_PAGE_SIZE            = 20;

require_once DIST_ROOT . '/includes/CommissionCalculator.php';
require_once DIST_ROOT . '/includes/DateRangeFilter.php';
require_once DIST_ROOT . '/includes/Validation.php';
require_once DIST_ROOT . '/includes/SchemaAdapter.php';

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    set_exception_handler(static function (Throwable $e): void {
        error_log('[aapla-distributors] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>Error · Aapla Sarthi</title></head>'
           . '<body style="font-family:system-ui,sans-serif;padding:2rem;background:#f5f7fb;color:#1b2333">'
           . '<div style="max-width:560px;margin:2rem auto;background:#fff;padding:1.5rem;border-radius:12px;border:1px solid #dde2ec;border-top:4px solid #173A8A">'
           . '<h1 style="margin-top:0;color:#173A8A;font-size:1.25rem">Something went wrong</h1>'
           . '<p>We could not complete your request right now. Please try again later.</p>'
           . '</div></body></html>';
    });
}

date_default_timezone_set(DateRangeFilter::TIMEZONE);

function dist_config(): array
{
    static $loaded = null;
    if ($loaded !== null) {
        return $loaded;
    }

    $defaults = [
        'app_env' => (string) env_value('APP_ENV', 'production'),
        'db' => [
            'host' => (string) env_value('DB_HOST', ''),
            'port' => (int) env_value('DB_PORT', 3306),
            'name' => (string) env_value('DB_NAME', ''),
            'user' => (string) (env_value('DB_USERNAME') ?: env_value('DB_USER', '')),
            'pass' => (string) (env_value('DB_PASSWORD') ?? env_value('DB_PASS', '')),
        ],
        // Updated confirmed rates: Distributor = 10%, Vendor = 20% (DB commission_rules overrides these).
        'commission' => [
            'distributor_vendor_registration_percent' => '10.00',
            'distributor_member_registration_percent' => '10.00',
            'vendor_member_registration_percent'      => '20.00',
            'allow_payout_mutation_by_admin_only'     => true,
        ],
        'mail' => [
            'admin_email' => (string) (env_value('AAPLA_ADMIN_EMAIL') ?: env_value('MAIL_ADMIN_ADDRESS', 'aaplasarthi@gmail.com')),
            'from_email'  => (string) env_value('MAIL_FROM_ADDRESS', 'no-reply@aaplasarthi.in'),
            'from_name'   => 'Aapla Sarthi Distributor Portal',
            'transport'   => (string) env_value('AAPLA_MAIL_TRANSPORT', env_value('MAIL_MAILER', 'auto')),
        ],
    ];

    $localPath = DIST_ROOT . '/config.local.php';
    if (is_file($localPath)) {
        $local = (array) require $localPath;
        $loaded = [
            'app_env'    => (string) ($local['app_env'] ?? $defaults['app_env']),
            'db'         => array_merge($defaults['db'], (array) ($local['db'] ?? [])),
            'commission' => array_merge($defaults['commission'], (array) ($local['commission'] ?? [])),
            'mail'       => array_merge($defaults['mail'], (array) ($local['mail'] ?? [])),
        ];
    } else {
        $loaded = $defaults;
    }

    // Root .env and process environment override the legacy module-local file.
    $loaded['app_env'] = (string) env_value('APP_ENV', $loaded['app_env']);
    $loaded['mail']['transport'] = (string) env_value(
        'AAPLA_MAIL_TRANSPORT',
        env_value('MAIL_MAILER', $loaded['mail']['transport'])
    );
    foreach (['DB_HOST' => 'host', 'DB_NAME' => 'name'] as $envKey => $dbKey) {
        $envVal = env_value($envKey);
        if ($envVal !== null && $envVal !== '') {
            $loaded['db'][$dbKey] = $envVal;
        }
    }
    $envPort = env_value('DB_PORT');
    if ($envPort !== null && $envPort !== '') {
        $loaded['db']['port'] = (int) $envPort;
    }
    $envUser = env_value('DB_USERNAME');
    if ($envUser === null || $envUser === '') {
        $envUser = env_value('DB_USER');
    }
    if ($envUser !== null && $envUser !== '') {
        $loaded['db']['user'] = (string) $envUser;
    }
    $envPassword = env_value('DB_PASSWORD');
    if ($envPassword === null) {
        $envPassword = env_value('DB_PASS');
    }
    if ($envPassword !== null) {
        $loaded['db']['pass'] = (string) $envPassword;
    }

    return $loaded;
}

function dist_is_dev(): bool
{
    $env = strtolower(trim((string) dist_config()['app_env']));
    return in_array($env, ['development', 'dev', 'local'], true);
}

// ---------------------------------------------------------------- Database ($pdo)
$centralDb = DIST_PROJECT_ROOT . '/config/db.php';
if (!is_file($centralDb) || filesize($centralDb) === 0) {
    throw new RuntimeException('The shared database configuration is unavailable.');
}

require_once $centralDb;

if (!function_exists('get_db_connection') || !function_exists('is_database_configured')) {
    throw new RuntimeException('The shared database connector is unavailable.');
}

if (!is_database_configured() && is_file(DIST_ROOT . '/config.local.php')) {
    $hasDatabaseEnvironment = false;
    foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USERNAME', 'DB_PASSWORD', 'DB_USER', 'DB_PASS'] as $key) {
        if (array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER) || getenv($key) !== false) {
            $hasDatabaseEnvironment = true;
            break;
        }
    }

    if (!$hasDatabaseEnvironment) {
        $localDb = dist_config()['db'];
        foreach ([
            'DB_HOST' => 'host',
            'DB_PORT' => 'port',
            'DB_NAME' => 'name',
            'DB_USERNAME' => 'user',
            'DB_PASSWORD' => 'pass',
        ] as $key => $localKey) {
            $value = (string) ($localDb[$localKey] ?? '');
            if ($value !== '') {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}

$pdo = get_db_connection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$distSchema = new SchemaAdapter($pdo);

// ---------------------------------------------------------------- Central Auth & Notifications Integration (fail-closed)
$centralAuth = DIST_PROJECT_ROOT . '/config/auth.php';
if (!is_file($centralAuth) || filesize($centralAuth) === 0) {
    throw new RuntimeException('The shared authentication configuration is unavailable.');
}
require_once $centralAuth;

foreach ([
    'is_logged_in',
    'current_user',
    'current_user_id',
    'current_user_role',
    'require_role',
    'establish_authenticated_session',
    'logout_user',
    'start_secure_session',
    'regenerate_session_safely',
    'generate_csrf_token',
    'verify_csrf_token',
] as $requiredAuthFn) {
    if (!function_exists($requiredAuthFn)) {
        throw new RuntimeException('The shared authentication helpers are unavailable.');
    }
}

$notifLib = DIST_PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
if (is_file($notifLib) && filesize($notifLib) > 0) {
    require_once $notifLib;
}

// Session startup and cookie naming (aapla_sarthi_session) are handled centrally
// by config/auth.php -> start_secure_session(); scrub any stale legacy session keys.
$isAdminArea = defined('DIST_ADMIN_AREA') && DIST_ADMIN_AREA === true;
if (session_status() === PHP_SESSION_ACTIVE) {
    unset($_SESSION['dist_user'], $_SESSION['admin'], $_SESSION['_dist_csrf']);
}

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if ($isAdminArea) {
        header('X-Frame-Options: DENY');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
}

// ---------------------------------------------------------------- Shared Helpers
if (!function_exists('e')) {
    function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function dist_redirect(string $to): void
{
    header('Location: ' . $to, true, 303);
    exit;
}

function dist_post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function dist_get(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function dist_flash(string $type, string $message): void
{
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && session_status() !== PHP_SESSION_ACTIVE) {
        start_secure_session();
    }
    $_SESSION['_dist_flashes'][] = ['type' => $type, 'msg' => $message];
}

function dist_take_flashes(): array
{
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && session_status() !== PHP_SESSION_ACTIVE) {
        start_secure_session();
    }
    $flashes = $_SESSION['_dist_flashes'] ?? [];
    unset($_SESSION['_dist_flashes']);
    return is_array($flashes) ? $flashes : [];
}

function dist_client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- CSRF (central helpers only)
function dist_csrf_token(): string
{
    return generate_csrf_token();
}

function dist_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(dist_csrf_token()) . '">';
}

function dist_csrf_check(): void
{
    $token = $_POST['csrf_token'] ?? $_POST['csrf'] ?? '';
    if (!is_string($token) || !verify_csrf_token($token)) {
        $reason = (!is_string($token) || trim($token) === '') ? 'missing_csrf_token' : 'invalid_or_expired_csrf_token';
        if (function_exists('security_log_event')) {
            security_log_event('csrf_validation_failed', 'distributors', 'HIGH', 'Distributor CSRF rejection: ' . $reason, null, ['reason' => $reason], true);
        }
        http_response_code(403);
        exit('Invalid or expired security token (CSRF). Please refresh and try again.');
    }
}

// ---------------------------------------------------------------- Audit Logging
function dist_audit(
    PDO $pdo,
    string $action,
    string $entityTable,
    int|string|null $entityId = null,
    ?string $details = null,
    ?int $actorUserId = null
): void {
    global $distSchema;

    if (function_exists('log_audit')) {
        if (log_audit($pdo, $action, $entityTable, $entityId, $details) === true) {
            return;
        }
    }

    $uid = $actorUserId ?? dist_current_actor_user_id();
    $auditTable = $distSchema->auditTable();
    try {
        if ($auditTable === 'audit_logs') {
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, new_values, ip_address, request_method)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $payload = $details !== null ? json_encode(['note' => $details], JSON_UNESCAPED_UNICODE) : null;
            $stmt->execute([
                $uid,
                $action,
                $entityTable,
                $entityId === null ? null : (string) $entityId,
                $payload,
                dist_client_ip(),
                substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'), 0, 10),
            ]);
            return;
        }

        if ($auditTable === 'admin_activity_logs') {
            $stmt = $pdo->prepare(
                'INSERT INTO admin_activity_logs (admin_user_id, action, entity_type, entity_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $uid,
                $action,
                $entityTable,
                $entityId === null ? null : (string) $entityId,
                $details,
                dist_client_ip(),
            ]);
            return;
        }
    } catch (Throwable $e) {
        error_log('[aapla-distributors audit fallback] ' . $e->getMessage());
    }

    error_log(sprintf(
        '[aapla-distributors audit] action=%s entity=%s id=%s actor=%s',
        $action,
        $entityTable,
        (string) ($entityId ?? 'null'),
        (string) ($uid ?? 'guest')
    ));
}

// ---------------------------------------------------------------- Auth Session Management (central auth only)
function dist_clear_legacy_session_keys(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['dist_user'], $_SESSION['admin'], $_SESSION['_dist_csrf']);
    }
}

/**
 * Verify in live DB that a user account is active and holds an active RBAC role.
 */
function dist_user_has_active_role(PDO $pdo, SchemaAdapter $schema, int $userId, string $roleName): bool
{
    if ($userId <= 0 || $schema->userSchemaMode() !== 'rbac_tables') {
        return false;
    }
    $roleActiveFilter = $schema->hasColumn('roles', 'is_active') ? ' AND r.is_active = 1' : '';
    $stmt = $pdo->prepare(
        "SELECT 1
         FROM users u
         INNER JOIN user_roles ur ON ur.user_id = u.id
         INNER JOIN roles r ON r.id = ur.role_id AND r.name = ?{$roleActiveFilter}
         WHERE u.id = ? AND u.status = 'active'
         LIMIT 1"
    );
    $stmt->execute([$roleName, $userId]);
    return $stmt->fetchColumn() !== false;
}

function dist_current_actor_user_id(): ?int
{
    $uid = current_user_id();
    return ($uid !== null && is_numeric((string) $uid) && (int) $uid > 0) ? (int) $uid : null;
}

function dist_establish_distributor_session(array $userRow, array $distRow): void
{
    establish_authenticated_session([
        'id'           => (int) $userRow['id'],
        'role'         => 'distributor',
        'display_name' => (string) ($distRow['full_name'] ?? $distRow['name'] ?? $userRow['name'] ?? ''),
        'status'       => 'active',
    ]);
    dist_clear_legacy_session_keys();
    unset($_SESSION['_csrf_token']);
    generate_csrf_token();
}

function dist_sync_login_instance_session_hash(PDO $pdo, SchemaAdapter $schema, bool $revokeOtherInstances = false): void
{
    $user = current_user();
    if (!is_array($user) || empty($user['id'])) {
        return;
    }

    $userId     = (int) $user['id'];
    $instanceId = (string) ($user['login_instance_id'] ?? '');
    if ($instanceId === '') {
        // Ensure a central login instance row is issued and hashed if the session predated tracking.
        establish_authenticated_session([
            'id'           => $userId,
            'role'         => (string) ($user['role'] ?? 'distributor'),
            'display_name' => (string) ($user['display_name'] ?? ''),
            'status'       => (string) ($user['status'] ?? 'active'),
        ]);
        $refreshed = current_user();
        $instanceId = is_array($refreshed) ? (string) ($refreshed['login_instance_id'] ?? '') : '';
    }

    if (!$schema->hasTable('login_instances')) {
        return;
    }

    $sid = session_id();
    if ($instanceId !== '' && $sid !== '') {
        $pdo->prepare(
            'UPDATE login_instances
             SET session_id_hash = ?, last_activity_at = CURRENT_TIMESTAMP
             WHERE login_instance_id = ? AND user_id = ? AND revoked_at IS NULL'
        )->execute([hash('sha256', $sid), $instanceId, $userId]);
    }

    if ($revokeOtherInstances) {
        if ($instanceId !== '') {
            $pdo->prepare(
                'UPDATE login_instances
                 SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
                 WHERE user_id = ? AND login_instance_id <> ? AND revoked_at IS NULL'
            )->execute([$userId, $instanceId]);
        } else {
            $pdo->prepare(
                'UPDATE login_instances
                 SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
                 WHERE user_id = ? AND revoked_at IS NULL'
            )->execute([$userId]);
        }
    }
}

function dist_logout_distributor(): void
{
    logout_user();
    dist_clear_legacy_session_keys();
}

/**
 * Enforce authenticated, active, approved Distributor role (§9.B, §15, §18).
 * Never trusts distributor_id from GET/POST or legacy session keys; relies strictly on central auth.
 */
function dist_require_distributor(PDO $pdo, SchemaAdapter $schema): array
{
    dist_clear_legacy_session_keys();
    if (!is_logged_in()) {
        $timedOut = !empty($_SESSION['_security_timed_out']);
        unset($_SESSION['_security_timed_out']);
        dist_flash('info', $timedOut
            ? 'Your session timed out due to inactivity. Please log in again.'
            : 'Please log in with your approved Distributor account.');
        dist_redirect('login.php');
    }

    require_role(['distributor'], 'login.php');
    $userId = (int) (current_user_id() ?? 0);

    $dist = dist_find_active_distributor_by_user_id($pdo, $userId, $schema);
    if ($dist === null) {
        dist_logout_distributor();
        start_secure_session();
        dist_clear_legacy_session_keys();
        dist_flash('error', 'Your Distributor account is pending approval, suspended, or unavailable.');
        dist_redirect('login.php');
    }

    return $dist;
}

/**
 * Enforce authenticated central Admin role for Team E approval / commission settlement endpoints.
 */
function dist_require_admin(): array
{
    global $pdo, $distSchema;

    dist_clear_legacy_session_keys();
    if (!is_logged_in()) {
        $timedOut = !empty($_SESSION['_security_timed_out']);
        unset($_SESSION['_security_timed_out']);
        if ($timedOut) {
            dist_flash('info', 'Admin session expired. Please log in again.');
        }
        require_role(['admin'], 'login.php');
    }

    require_role(['admin'], 'login.php');
    $u      = current_user();
    $userId = is_array($u) && isset($u['id']) ? (int) $u['id'] : 0;

    if ($userId <= 0) {
        dist_logout_distributor();
        dist_redirect('login.php');
    }

    if (isset($pdo, $distSchema) && $pdo instanceof PDO && $distSchema instanceof SchemaAdapter) {
        if (!dist_user_has_active_role($pdo, $distSchema, $userId, 'admin')) {
            dist_logout_distributor();
            start_secure_session();
            dist_clear_legacy_session_keys();
            dist_flash('error', 'Admin access is inactive or revoked.');
            dist_redirect('login.php');
        }
    }

    return ['id' => $userId, 'name' => (string) ($u['display_name'] ?? 'Admin')];
}

require_once DIST_ROOT . '/includes/mailer.php';
require_once DIST_ROOT . '/includes/distributor_lib.php';
require_once DIST_ROOT . '/includes/tutorial_widget.php';
require_once DIST_ROOT . '/includes/layout.php';
