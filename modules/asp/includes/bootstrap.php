<?php
/**
 * ASP Module Bootstrap (Team C)
 *
 * Shared DB connection, secure session, CSRF protection, flash messages,
 * audit logging, and auth integration.
 *
 * Compatibility order:
 *   1. Central config/db.php and config/auth.php (when merged by Team G into main)
 *   2. modules/asp/config.local.php (git-ignored local overrides)
 *   3. XAMPP defaults (127.0.0.1 / root / empty password / aapla_sarthi)
 */
declare(strict_types=1);

define('ASP_ROOT', dirname(__DIR__));
define('ASP_PROJECT_ROOT', dirname(__DIR__, 3));

const ASP_SESSION_IDLE_SECONDS = 1800; // 30 minutes
const ASP_MAX_FAILED_LOGINS    = 5;
const ASP_LOCK_MINUTES         = 15;
const ASP_PAGE_SIZE            = 12;

ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(static function (Throwable $e): void {
    error_log('[aapla-asp] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Error · Aapla Sarthi</title></head>'
       . '<body style="font-family:system-ui,sans-serif;padding:2rem;background:#f5f7fb;color:#1b2333">'
       . '<div style="max-width:560px;margin:2rem auto;background:#fff;padding:1.5rem;border-radius:12px;border:1px solid #dde2ec">'
       . '<h1 style="margin-top:0;color:#173A8A;font-size:1.25rem">Something went wrong</h1>'
       . '<p>We could not complete your request right now. Please try again later.</p>'
       . '</div></body></html>';
});

/**
 * Loads local ASP config (support email, mail transport, optional DB fallback).
 */
function asp_config(): array
{
    static $loaded = null;
    if ($loaded !== null) {
        return $loaded;
    }

    $defaults = [
        'db' => [
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'aapla_sarthi',
            'user' => 'root',
            'pass' => '',
        ],
        'mail' => [
            'support_email' => (string) (getenv('AAPLA_SUPPORT_EMAIL') ?: ''),
            'from_email'    => (string) (getenv('AAPLA_FROM_EMAIL') ?: 'no-reply@aaplasarthi.in'),
            'from_name'     => 'Aapla Sarthi ASP Portal',
            'transport'     => (string) (getenv('AAPLA_MAIL_TRANSPORT') ?: 'log'),
            'smtp' => [
                'host'       => (string) (getenv('AAPLA_SMTP_HOST') ?: ''),
                'port'       => (int) (getenv('AAPLA_SMTP_PORT') ?: 587),
                'encryption' => (string) (getenv('AAPLA_SMTP_ENCRYPTION') ?: 'tls'),
                'username'   => (string) (getenv('AAPLA_SMTP_USER') ?: ''),
                'password'   => (string) (getenv('AAPLA_SMTP_PASS') ?: ''),
                'timeout'    => 10,
            ],
        ],
    ];

    $localFile = ASP_ROOT . '/config.local.php';
    if (is_file($localFile)) {
        $local = (array) require $localFile;
        $loaded = [
            'db'   => array_merge($defaults['db'], (array) ($local['db'] ?? [])),
            'mail' => array_merge($defaults['mail'], (array) ($local['mail'] ?? [])),
        ];
        if (!empty($local['mail']['smtp']) && is_array($local['mail']['smtp'])) {
            $loaded['mail']['smtp'] = array_merge($defaults['mail']['smtp'], $local['mail']['smtp']);
        }
    } else {
        $loaded = $defaults;
    }

    return $loaded;
}

// ---------------------------------------------------------------- Database
$centralDb = ASP_PROJECT_ROOT . '/config/db.php';
if (is_file($centralDb) && filesize($centralDb) > 0) {
    require_once $centralDb;
}

// Prefer Team G's shared environment-backed connection when it is available.
if (function_exists('get_db_connection')) {
    $pdo = get_db_connection();
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $dbCfg = asp_config()['db'];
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

// ---------------------------------------------------------------- Auth & Session
$centralAuth = ASP_PROJECT_ROOT . '/config/auth.php';
if (is_file($centralAuth) && filesize($centralAuth) > 0) {
    require_once $centralAuth;
}

$isAdminArea = defined('ASP_ADMIN_AREA') && ASP_ADMIN_AREA === true;
if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name($isAdminArea ? 'AS_ADMIN' : 'AS_ASP');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => $isAdminArea ? 'Strict' : 'Lax',
    ]);
    session_start();
}

if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    if ($isAdminArea) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
}

// ---------------------------------------------------------------- Helpers
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function post_str(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function get_str(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function flash(string $type, string $msg): void
{
    $_SESSION['asp_flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $list = $_SESSION['asp_flash'] ?? [];
    unset($_SESSION['asp_flash']);
    return is_array($list) ? $list : [];
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    if (empty($_SESSION['asp_csrf']) || !is_string($_SESSION['asp_csrf'])) {
        $_SESSION['asp_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['asp_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['asp_csrf'] ?? '';
    if (!is_string($sent) || $expected === '' || !hash_equals($expected, $sent)) {
        http_response_code(400);
        exit('Invalid or expired form submission. Please go back, reload the page, and try again.');
    }
}

// ---------------------------------------------------------------- Admin Auth
function current_asp_admin(): ?array
{
    if (isset($_SESSION['auth_user']) && is_array($_SESSION['auth_user']) && ($_SESSION['auth_user']['role'] ?? '') === 'admin') {
        return [
            'id' => $_SESSION['auth_user']['id'] ?? null,
            'role' => 'admin',
            'name' => $_SESSION['auth_user']['display_name'] ?? '',
            'email' => $_SESSION['auth_user']['email'] ?? '',
        ];
    }
    if (isset($_SESSION['user']) && is_array($_SESSION['user']) && ($_SESSION['user']['role'] ?? '') === 'admin') {
        return $_SESSION['user'];
    }
    if (isset($_SESSION['admin']) && is_array($_SESSION['admin'])) {
        return $_SESSION['admin'];
    }
    return null;
}

function require_asp_admin(): array
{
    if (function_exists('require_role')) {
        require_role(['admin'], 'login.php');
        $u = current_asp_admin();
        if ($u) {
            return $u;
        }
    }

    $admin = current_asp_admin();
    if (!$admin) {
        redirect('login.php');
    }

    $lastSeen = (int) ($_SESSION['admin_last_seen'] ?? 0);
    if ($lastSeen > 0 && (time() - $lastSeen) > ASP_SESSION_IDLE_SECONDS) {
        session_unset();
        session_regenerate_id(true);
        flash('info', 'Your admin session expired due to inactivity. Please log in again.');
        redirect('login.php');
    }
    $_SESSION['admin_last_seen'] = time();
    return $admin;
}

// ---------------------------------------------------------------- Audit Trail
function asp_audit(PDO $pdo, string $action, ?string $entityType = null, $entityId = null, ?string $details = null): void
{
    if (function_exists('log_audit')) {
        log_audit($pdo, $action, $entityType, $entityId, $details);
        return;
    }

    try {
        $admin = current_asp_admin();
        $stmt = $pdo->prepare(
            'INSERT INTO admin_activity_logs (admin_user_id, action, entity_type, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            isset($admin['id']) ? (int) $admin['id'] : null,
            $action,
            $entityType,
            $entityId === null ? null : (string) $entityId,
            $details,
            client_ip(),
        ]);
    } catch (Throwable $e) {
        error_log('[aapla-asp] audit log skipped: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- Pagination & URL
function asp_paginate(int $total, int $page, int $size = ASP_PAGE_SIZE): array
{
    $pages = max(1, (int) ceil($total / $size));
    $page  = min(max(1, $page), $pages);
    return [($page - 1) * $size, $page, $pages];
}

function asp_qs(array $override = []): string
{
    $q = array_merge($_GET, $override);
    $q = array_filter($q, static fn($v): bool => $v !== '' && $v !== null);
    return $q ? '?' . http_build_query($q) : '?';
}
