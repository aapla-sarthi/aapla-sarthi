<?php
/**
 * Admin module bootstrap: DB connection, secure session, CSRF, flash
 * messages, audit log and small helpers. Every admin page requires this.
 *
 * DB connection lookup order:
 *   1. config/db.php (central file from Team G, must define $pdo)
 *   2. modules/admin/config.local.php (git-ignored, returns an array)
 *   3. XAMPP defaults (localhost / root / no password / aapla_sarthi)
 */
declare(strict_types=1);

const ADMIN_SESSION_IDLE_SECONDS = 1800;   // 30 min idle logout
const ADMIN_MAX_FAILED_LOGINS    = 5;
const ADMIN_LOCK_MINUTES         = 30;
const ADMIN_PAGE_SIZE            = 20;

// Code prefixes for IDs generated on approval (confirm with client).
const ADMIN_CODE_PREFIX = [
    'vendors'           => 'VEN',
    'distributors'      => 'DIS',
    'service_providers' => 'ASP',
];

define('ADMIN_ROOT', dirname(__DIR__));          // modules/admin
define('PROJECT_ROOT', dirname(__DIR__, 3));     // repo root

// ---------------------------------------------------------------- errors
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e): void {
    error_log('[aapla-admin] ' . $e);
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><title>Error</title>'
       . '<p style="font-family:sans-serif;padding:2rem">Something went wrong. '
       . 'The error has been logged. Please go back and try again.</p>';
});

// ---------------------------------------------------------------- database
if (is_file(PROJECT_ROOT . '/config/db.php')) {
    require_once PROJECT_ROOT . '/config/db.php';
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
    $cfg = [
        'host' => '127.0.0.1', 'port' => 3306, 'name' => 'aapla_sarthi',
        'user' => 'root', 'pass' => '',
    ];
    if (is_file(ADMIN_ROOT . '/config.local.php')) {
        $cfg = array_merge($cfg, (array) require ADMIN_ROOT . '/config.local.php');
    }
    $pdo = new PDO(
        "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4",
        $cfg['user'],
        $cfg['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// ---------------------------------------------------------------- session
if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('AS_ADMIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// ---------------------------------------------------------------- helpers
function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function get(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(400);
        exit('Invalid or expired form. Please go back, reload the page and try again.');
    }
}

// ---------------------------------------------------------------- auth
function current_admin(): ?array
{
    return $_SESSION['admin'] ?? null;
}

function require_admin(): array
{
    $a = current_admin();
    if (!$a) {
        redirect('login.php');
    }
    if (time() - ($_SESSION['admin_last_seen'] ?? 0) > ADMIN_SESSION_IDLE_SECONDS) {
        session_unset();
        session_regenerate_id(true);
        flash('info', 'Your session expired. Please log in again.');
        redirect('login.php');
    }
    $_SESSION['admin_last_seen'] = time();
    return $a;
}

function is_super_admin(): bool
{
    $admin = current_admin();
    if (!$admin) {
        return false;
    }
    if (($admin['role'] ?? '') === 'super_admin') {
        return true;
    }

    global $pdo;
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM user_roles ur
         INNER JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = ? AND r.name = ? AND r.is_active = TRUE'
    );
    $stmt->execute([(int) $admin['id'], 'super_admin']);
    return (int) $stmt->fetchColumn() > 0;
}

function require_super_admin(): array
{
    $admin = require_admin();
    if (!is_super_admin()) {
        http_response_code(403);
        exit('Super administrator access required.');
    }
    return $admin;
}

// ---------------------------------------------------------------- audit
/** Same signature as the README's log_audit() so it can be swapped later. */
function admin_audit(PDO $pdo, string $action, ?string $entityType = null, $entityId = null, ?string $details = null): void
{
    if (function_exists('log_audit')) {
        log_audit($pdo, $action, $entityType ?? 'admin', $entityId, $details);
        return;
    }

    $payload = $details !== null ? json_encode(['note' => $details], JSON_UNESCAPED_UNICODE) : null;
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (user_id, action, module, record_id, new_values, ip_address, user_agent, request_method)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        current_admin()['id'] ?? null,
        $action,
        $entityType ?? 'admin',
        $entityId === null ? null : (string) $entityId,
        $payload,
        client_ip(),
        substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'), 0, 10),
    ]);
}

// ---------------------------------------------------------------- misc
function make_code(string $table, int $id): string
{
    return ADMIN_CODE_PREFIX[$table] . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

/** Returns [offset, page, pages]. */
function paginate(int $total, int $page, int $size = ADMIN_PAGE_SIZE): array
{
    $pages = max(1, (int) ceil($total / $size));
    $page  = min(max(1, $page), $pages);
    return [($page - 1) * $size, $page, $pages];
}

/** Builds a query string from current GET params with overrides. */
function qs(array $override = []): string
{
    $q = array_merge($_GET, $override);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return $q ? '?' . http_build_query($q) : '?';
}

/**
 * For the audit trail: "Label: old → new; ..." for every field that changed.
 * Returns '' when nothing changed.
 */
function describe_changes(array $old, array $new, array $labels): string
{
    $out = [];
    foreach ($labels as $key => $label) {
        $a = trim((string) ($old[$key] ?? ''));
        $b = trim((string) ($new[$key] ?? ''));
        $same = (is_numeric($a) && is_numeric($b)) ? (float) $a === (float) $b : $a === $b;
        if (!$same) {
            $out[] = $label . ': ' . ($a === '' ? '(empty)' : $a) . ' → ' . ($b === '' ? '(empty)' : $b);
        }
    }
    return implode('; ', $out);
}

function status_badge(string $status): string
{
    return '<span class="badge badge-' . e($status) . '">' . e(ucfirst($status)) . '</span>';
}
