<?php
/**
 * Admin module bootstrap. Every admin page requires this.
 *
 * Uses the shared Team G foundation:
 *   - config/auth.php  (sessions, CSRF, e(), require_role(), log_audit())
 *   - config/db.php    (get_db_connection(), settings from the project .env file)
 *   - database/schema.sql (central tables)
 */
declare(strict_types=1);

const ADMIN_PAGE_SIZE       = 20;
const ADMIN_MAX_FAILED_LOGINS = 5;    // per IP or per account ...
const ADMIN_LOCK_MINUTES      = 15;   // ... within this many minutes

define('ADMIN_ROOT', dirname(__DIR__));          // modules/admin
define('PROJECT_ROOT', dirname(__DIR__, 3));     // repo root

require_once PROJECT_ROOT . '/config/auth.php';
if (is_file(PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php')) {
    require_once PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
}
require_once __DIR__ . '/layout_lib.php';

// ---------------------------------------------------------------- errors
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $ex): void {
    error_log('[aapla-admin] ' . $ex);
    try {
        if (function_exists('get_db_connection') && function_exists('log_system_event')) {
            log_system_event(
                get_db_connection(),
                'uncaught_exception',
                'admin',
                get_class($ex) . ': ' . $ex->getMessage() . ' in ' . basename($ex->getFile()) . ':' . $ex->getLine()
            );
        }
    } catch (Throwable $ignored) {
        // Never fail inside exception handler.
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo '<!doctype html><meta charset="utf-8"><title>Error</title>'
       . '<p style="font-family:sans-serif;padding:2rem">Something went wrong. '
       . 'The error has been logged. Please go back and try again.</p>';
});

$pdo = get_db_connection();

if (PHP_SAPI !== 'cli') {
    start_secure_session();
}

// ---------------------------------------------------------------- helpers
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
    $_SESSION['admin_flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['admin_flash'] ?? [];
    unset($_SESSION['admin_flash']);
    return $f;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- CSRF (shared helpers)
function csrf_field(): string
{
    return csrf_input();
}

/** Call at the top of every POST handler. */
function csrf_check(): void
{
    require_valid_csrf();
}

// ---------------------------------------------------------------- auth (shared helpers)
function current_admin(): ?array
{
    $u = current_user();
    if (!$u || ($u['role'] ?? '') !== 'admin') {
        return null;
    }
    return ['id' => (int) $u['id'], 'name' => (string) ($u['display_name'] ?? '')];
}

function require_admin(): array
{
    require_role(['admin'], 'login.php');
    return current_admin();
}

// ---------------------------------------------------------------- audit (central audit_logs table)
/**
 * Records an admin action in audit_logs.
 * $old / $new are the changed fields (stored in previous_values / new_values).
 */
function admin_audit(PDO $pdo, string $action, string $module, $recordId = null, ?string $note = null,
                     ?array $old = null, ?array $new = null): void
{
    // Shared log_audit() is used once it is connected to the database.
    if ($old === null && $new === null && log_audit($pdo, $action, $module, $recordId, $note) === true) {
        return;
    }
    if ($note !== null && $note !== '') {
        $new = ['note' => $note] + ($new ?? []);
    }
    $json = fn(?array $a) => $a === null ? null : json_encode($a, JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        current_admin()['id'] ?? null,
        $action,
        $module,
        $recordId === null ? null : (string) $recordId,
        $json($old),
        $json($new),
        client_ip(),
        substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500) ?: null,
        substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'), 0, 10),
    ]);
}

/**
 * For the audit trail: the fields that changed, as [old, new] arrays keyed by label.
 * Returns [[], []] when nothing changed.
 */
function changed_fields(array $old, array $new, array $labels): array
{
    $before = $after = [];
    foreach ($labels as $key => $label) {
        $a = trim((string) ($old[$key] ?? ''));
        $b = trim((string) ($new[$key] ?? ''));
        $same = (is_numeric($a) && is_numeric($b)) ? (float) $a === (float) $b : $a === $b;
        if (!$same) {
            $before[$label] = $a;
            $after[$label]  = $b;
        }
    }
    return [$before, $after];
}

/** "Label: old → new; ..." text for an audit entry's previous/new values. */
function describe_audit(?string $prevJson, ?string $newJson): string
{
    $prev = json_decode((string) $prevJson, true) ?: [];
    $new  = json_decode((string) $newJson, true) ?: [];
    $parts = [];
    // 'note' is written by admin_audit(), 'details' by the shared log_audit() in config/auth.php.
    foreach (['note', 'details'] as $k) {
        if (isset($new[$k]) && is_scalar($new[$k])) {
            $parts[] = (string) $new[$k];
            unset($new[$k]);
        }
    }
    foreach ($new as $label => $value) {
        $show = fn($v) => ($v === '' || $v === null) ? '(empty)' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
        $parts[] = array_key_exists($label, $prev)
            ? "{$label}: {$show($prev[$label])} → {$show($value)}"
            : "{$label}: {$show($value)}";
    }
    return implode('; ', $parts);
}

// ---------------------------------------------------------------- misc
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

function status_badge(string $status): string
{
    return '<span class="badge badge-' . e($status) . '">' . e(ucfirst($status)) . '</span>';
}
