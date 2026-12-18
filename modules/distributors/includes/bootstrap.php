<?php
/**
 * Team E (Distributor Module) Bootstrap
 *
 * Central-contract compatibility order:
 *   1. Central config/db.php and config/auth.php (when Team G merges them into main)
 *   2. Git-ignored modules/distributors/config.local.php
 *   3. Local XAMPP/MySQL defaults (127.0.0.1 / root / aapla_sarthi)
 */
declare(strict_types=1);

if (!defined('DIST_ROOT')) {
    define('DIST_ROOT', dirname(__DIR__));
}
if (!defined('DIST_PROJECT_ROOT')) {
    define('DIST_PROJECT_ROOT', dirname(__DIR__, 3));
}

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
        'app_env' => (string) (getenv('APP_ENV') ?: 'development'),
        'db' => [
            'host' => (string) (getenv('DB_HOST') ?: '127.0.0.1'),
            'port' => (int) (getenv('DB_PORT') ?: 3306),
            'name' => (string) (getenv('DB_NAME') ?: 'aapla_sarthi'),
            'user' => (string) (getenv('DB_USER') ?: 'root'),
            'pass' => (string) (getenv('DB_PASS') ?: ''),
        ],
        // Updated confirmed rates: Distributor = 10%, Vendor = 20% (DB commission_rules overrides these).
        'commission' => [
            'distributor_vendor_registration_percent' => '10.00',
            'distributor_member_registration_percent' => '10.00',
            'vendor_member_registration_percent'      => '20.00',
            'allow_payout_mutation_by_admin_only'     => true,
        ],
        'mail' => [
            'admin_email' => (string) (getenv('AAPLA_ADMIN_EMAIL') ?: 'aaplasarthi@gmail.com'),
            'from_email'  => (string) (getenv('MAIL_FROM_ADDRESS') ?: 'no-reply@aaplasarthi.in'),
            'from_name'   => 'Aapla Sarthi Distributor Portal',
            'transport'   => (string) (getenv('AAPLA_MAIL_TRANSPORT') ?: 'log'),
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

    // Explicit process environment variables (e.g. CLI test overrides) take precedence over config.local.php.
    foreach (['DB_HOST' => 'host', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASS' => 'pass'] as $envKey => $dbKey) {
        $envVal = getenv($envKey);
        if ($envVal !== false && $envVal !== '') {
            $loaded['db'][$dbKey] = $envVal;
        }
    }
    $envPort = getenv('DB_PORT');
    if ($envPort !== false && $envPort !== '') {
        $loaded['db']['port'] = (int) $envPort;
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
$hasExplicitCliDb = getenv('DB_NAME') !== false && getenv('DB_NAME') !== '';
if (is_file($centralDb) && filesize($centralDb) > 0) {
    require_once $centralDb;
    if (
        !$hasExplicitCliDb
        && !isset($pdo)
        && function_exists('is_database_configured')
        && is_database_configured()
        && function_exists('get_db_connection')
    ) {
        $pdo = get_db_connection();
    }
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $dbCfg = dist_config()['db'];
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $dbCfg['host'],
        (int) $dbCfg['port'],
        $dbCfg['name']
    );
    $pdo = new PDO($dsn, (string) $dbCfg['user'], (string) $dbCfg['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$distSchema = new SchemaAdapter($pdo);

// ---------------------------------------------------------------- Central Auth & Notifications Integration (guarded)
$centralAuth = DIST_PROJECT_ROOT . '/config/auth.php';
$notifLib    = DIST_PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
if (is_file($centralDb) && is_file($centralAuth) && filesize($centralAuth) > 0) {
    require_once $centralAuth;
    if (is_file($notifLib) && filesize($notifLib) > 0) {
        require_once $notifLib;
    }
}

$isAdminArea = defined('DIST_ADMIN_AREA') && DIST_ADMIN_AREA === true;
if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    session_name($isAdminArea ? 'AS_ADMIN' : 'AS_DIST');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => $isAdminArea ? 'Strict' : 'Lax',
    ]);
    session_start();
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

function dist_redirect(string $to): never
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
    $_SESSION['_dist_flashes'][] = ['type' => $type, 'msg' => $message];
}

function dist_take_flashes(): array
{
    $flashes = $_SESSION['_dist_flashes'] ?? [];
    unset($_SESSION['_dist_flashes']);
    return is_array($flashes) ? $flashes : [];
}

function dist_client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- CSRF
function dist_csrf_token(): string
{
    if (function_exists('generate_csrf_token')) {
        return generate_csrf_token();
    }
    if (empty($_SESSION['_dist_csrf']) || !is_string($_SESSION['_dist_csrf'])) {
        $_SESSION['_dist_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_dist_csrf'];
}

function dist_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(dist_csrf_token()) . '">';
}

function dist_csrf_check(): void
{
    $token = $_POST['csrf_token'] ?? $_POST['csrf'] ?? '';
    if (function_exists('verify_csrf_token')) {
        if (!is_string($token) || !verify_csrf_token($token)) {
            http_response_code(403);
            exit('Invalid or expired security token (CSRF). Please refresh and try again.');
        }
        return;
    }

    $expected = $_SESSION['_dist_csrf'] ?? '';
    if (!is_string($token) || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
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

// ---------------------------------------------------------------- Auth Session Management
function dist_current_actor_user_id(): ?int
{
    if (function_exists('current_user_id') && current_user_id() !== null) {
        return (int) current_user_id();
    }
    if (isset($_SESSION['admin']['id'])) {
        return (int) $_SESSION['admin']['id'];
    }
    if (isset($_SESSION['dist_user']['id'])) {
        return (int) $_SESSION['dist_user']['id'];
    }
    return null;
}

function dist_establish_distributor_session(array $userRow, array $distRow): void
{
    if (function_exists('establish_authenticated_session')) {
        establish_authenticated_session([
            'id'           => (int) $userRow['id'],
            'role'         => 'distributor',
            'display_name' => (string) ($distRow['full_name'] ?? $distRow['name'] ?? $userRow['name'] ?? ''),
            'status'       => 'active',
        ]);
    } else {
        session_regenerate_id(true);
    }

    $_SESSION['dist_user'] = [
        'id'               => (int) $userRow['id'],
        'distributor_id'   => (int) $distRow['id'],
        'distributor_code' => (string) ($distRow['distributor_code'] ?? ''),
        'name'             => (string) ($distRow['full_name'] ?? $distRow['name'] ?? ''),
        'role'             => 'distributor',
        'last_seen'        => time(),
    ];
    unset($_SESSION['_dist_csrf']);
}

function dist_logout_distributor(): void
{
    if (function_exists('logout_user')) {
        logout_user();
    } else {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

/**
 * Enforce authenticated, active, approved Distributor role (§9.B, §15, §18).
 * Never trusts distributor_id from GET/POST; resolves strictly from session user_id.
 */
function dist_require_distributor(PDO $pdo, SchemaAdapter $schema): array
{
    if (function_exists('require_role') && function_exists('is_logged_in') && is_logged_in()) {
        require_role(['distributor'], 'login.php');
        $userId = (int) current_user_id();
    } else {
        $sess = $_SESSION['dist_user'] ?? null;
        if (!is_array($sess) || empty($sess['id']) || ($sess['role'] ?? '') !== 'distributor') {
            dist_flash('info', 'Please log in with your approved Distributor account.');
            dist_redirect('login.php');
        }
        if ((time() - (int) ($sess['last_seen'] ?? 0)) > DIST_SESSION_IDLE_SECONDS) {
            dist_logout_distributor();
            if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
                session_start();
            }
            dist_flash('info', 'Your session timed out due to inactivity. Please log in again.');
            dist_redirect('login.php');
        }
        $_SESSION['dist_user']['last_seen'] = time();
        $userId = (int) $sess['id'];
    }

    $dist = dist_find_active_distributor_by_user_id($pdo, $userId, $schema);
    if ($dist === null) {
        dist_logout_distributor();
        if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
            session_start();
        }
        dist_flash('error', 'Your Distributor account is pending approval, suspended, or unavailable.');
        dist_redirect('login.php');
    }

    return $dist;
}

/**
 * Enforce authenticated Admin role for Team E approval / commission settlement endpoints.
 */
function dist_require_admin(): array
{
    if (function_exists('current_user') && current_user() !== null) {
        $u = current_user();
        if (strtolower((string) ($u['role'] ?? '')) === 'admin') {
            return ['id' => (int) $u['id'], 'name' => (string) ($u['display_name'] ?? 'Admin')];
        }
        http_response_code(403);
        exit('Access denied. Admin privileges required.');
    }

    $admin = $_SESSION['admin'] ?? null;
    if (!is_array($admin) || empty($admin['id'])) {
        dist_redirect('login.php');
    }
    if ((time() - (int) ($_SESSION['admin_last_seen'] ?? 0)) > DIST_SESSION_IDLE_SECONDS) {
        unset($_SESSION['admin'], $_SESSION['admin_last_seen']);
        session_regenerate_id(true);
        dist_flash('info', 'Admin session expired. Please log in again.');
        dist_redirect('login.php');
    }
    $_SESSION['admin_last_seen'] = time();

    return $admin;
}

require_once DIST_ROOT . '/includes/mailer.php';
require_once DIST_ROOT . '/includes/distributor_lib.php';
require_once DIST_ROOT . '/includes/tutorial_widget.php';
require_once DIST_ROOT . '/includes/layout.php';
