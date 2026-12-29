<?php
/**
 * Aapla Sarthi - Security, Session Hardening & CSRF Helpers
 *
 * Configures secure PHP session settings (HttpOnly, Secure on HTTPS, SameSite),
 * session fixation defense, idle timeout tracking, CSRF protection, and output escaping.
 */

declare(strict_types=1);

require_once __DIR__ . '/app.php';
prevent_direct_file_access(__FILE__);

if (!function_exists('should_use_secure_cookie')) {
    /**
     * Determine whether session cookies should carry the Secure flag.
     */
    function should_use_secure_cookie(): bool
    {
        return env_bool('SESSION_SECURE_COOKIE', false) || is_https_request();
    }
}

if (!function_exists('apply_security_headers')) {
    /**
     * Send baseline HTTP security headers if headers have not yet been sent.
     */
    function apply_security_headers(): void
    {
        @ini_set('expose_php', '0');

        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || headers_sent()) {
            return;
        }

        if (function_exists('header_remove')) {
            @header_remove('X-Powered-By');
        }

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
        if (function_exists('is_https_request') && is_https_request()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }
}

if (!function_exists('start_secure_session')) {
    /**
     * Start a PHP session with production-grade cookie and fixation protections.
     */
    function start_secure_session(): void
    {
        apply_security_headers();

        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent()) {
            return;
        }

        // Reject uninitialized session IDs provided by attackers (prevents session fixation).
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        $sessionName = (string) env_value('SESSION_NAME', 'aapla_sarthi_session');
        if (preg_match('/^[a-zA-Z0-9_]+$/', $sessionName)) {
            session_name($sessionName);
        }

        $lifetime = max(300, (int) env_value('SESSION_LIFETIME', 1800));
        ini_set('session.gc_maxlifetime', (string) $lifetime);

        $cookieParams = [
            'lifetime' => 0, // Session cookie expires when browser closes unless server timeout expires first.
            'path' => '/',
            'domain' => '',
            'secure' => should_use_secure_cookie(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        session_set_cookie_params($cookieParams);
        session_start();

        if (!isset($_SESSION['_security_created_at'])) {
            $_SESSION['_security_created_at'] = time();
        }
        if (!isset($_SESSION['_security_regenerated_at'])) {
            $_SESSION['_security_regenerated_at'] = time();
        }
    }
}

if (!function_exists('regenerate_session_safely')) {
    /**
     * Regenerate the session ID (required immediately after login or privilege change).
     */
    function regenerate_session_safely(): void
    {
        start_secure_session();
        session_regenerate_id(true);
        $_SESSION['_security_regenerated_at'] = time();
        $_SESSION['_security_last_activity'] = time();
        if (function_exists('sync_login_instance_session_hash')) {
            sync_login_instance_session_hash();
        }
    }
}

if (!function_exists('destroy_session_safely')) {
    /**
     * Clear session data, expire the session cookie, and destroy the PHP session.
     */
    function destroy_session_safely(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            return;
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?? '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }
}

if (!function_exists('validate_session_timeout')) {
    /**
     * Enforce inactivity timeout and periodic session ID rotation.
     *
     * @return bool False if the previous session expired and was reset; true otherwise.
     */
    function validate_session_timeout(): bool
    {
        start_secure_session();

        $now = time();
        $idleLimit = max(300, (int) env_value('SESSION_LIFETIME', 1800));
        $lastActivity = $_SESSION['_security_last_activity'] ?? null;

        if (is_int($lastActivity) && ($now - $lastActivity) > $idleLimit) {
            destroy_session_safely();
            start_secure_session();
            session_regenerate_id(true);
            $_SESSION['_security_timed_out'] = true;
            $_SESSION['_security_last_activity'] = $now;
            return false;
        }

        // Periodically rotate session ID every 15 minutes during active sessions.
        $lastRegenerated = (int) ($_SESSION['_security_regenerated_at'] ?? $now);
        if (($now - $lastRegenerated) > 900) {
            session_regenerate_id(true);
            $_SESSION['_security_regenerated_at'] = $now;
            if (function_exists('sync_login_instance_session_hash')) {
                sync_login_instance_session_hash();
            }
        }

        $_SESSION['_security_last_activity'] = $now;
        return true;
    }
}

if (!function_exists('generate_csrf_token')) {
    /**
     * Generate (or retrieve) the current session's CSRF token.
     */
    function generate_csrf_token(): string
    {
        start_secure_session();

        $existing = $_SESSION['_csrf_token'] ?? null;
        if (is_string($existing) && strlen($existing) === 64) {
            return $existing;
        }

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }
}

if (!function_exists('csrf_input')) {
    /**
     * Render a hidden HTML input containing the CSRF token for POST forms.
     */
    function csrf_input(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(generate_csrf_token()) . '">';
    }
}

if (!function_exists('verify_csrf_token')) {
    /**
     * Timing-safe verification of a submitted CSRF token.
     */
    function verify_csrf_token(?string $submittedToken): bool
    {
        start_secure_session();

        $expected = $_SESSION['_csrf_token'] ?? null;
        if (!is_string($expected) || !is_string($submittedToken) || $submittedToken === '') {
            return false;
        }

        return hash_equals($expected, $submittedToken);
    }
}

if (!function_exists('require_valid_csrf')) {
    /**
     * Abort with 403 Forbidden if a POST/state-changing request has an invalid CSRF token.
     */
    function require_valid_csrf(?string $submittedToken = null): void
    {
        $token = $submittedToken
            ?? ($_POST['csrf_token'] ?? null)
            ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

        if (!verify_csrf_token(is_string($token) ? $token : null)) {
            $reason = (!is_string($token) || trim($token) === '') ? 'missing_csrf_token' : 'invalid_or_expired_csrf_token';
            if (function_exists('security_log_event')) {
                security_log_event('csrf_validation_failed', 'security', 'HIGH', 'CSRF rejection: ' . $reason, null, ['reason' => $reason], true);
            } else {
                error_log('[Aapla Sarthi CSRF] Rejection: ' . $reason);
            }
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Invalid or expired security token (CSRF). Please refresh and try again.');
        }
    }
}

if (!function_exists('sanitize_csv_cell')) {
    /**
     * Neutralise CSV / spreadsheet formula injection (CWE-1236) uniformly across exports.
     * Preserves legitimate pure numeric scalars while prefixing dangerous formula triggers.
     */
    function sanitize_csv_cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = (string) $value;
        if ($text === '') {
            return '';
        }

        if (preg_match('/^-?\d+(?:\.\d+)?$/D', $text) === 1) {
            return $text;
        }

        if (preg_match('/^\'(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
            $rest = substr($text, 1);
            return "'" . (preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $rest) ?? $rest);
        }

        $text = preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $text) ?? $text;
        if (preg_match('/^(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
            return "'" . $text;
        }

        return $text;
    }
}

if (!function_exists('e')) {
    /**
     * Escape output safely for HTML rendering (XSS prevention helper).
     */
    function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('validate_uploaded_file')) {
    /**
     * Validate an uploaded file using PHP upload error status, size bounds,
     * is_uploaded_file(), and real MIME detection via fileinfo.
     *
     * @param array<string, mixed>  $file
     * @param array<string, string> $allowedMimeToExt Map of allowed MIME => canonical extension
     * @return string Canonical safe extension
     * @throws RuntimeException With a safe user-facing validation error
     */
    function validate_uploaded_file(array $file, array $allowedMimeToExt, int $maxBytes): string
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File upload failed or no file was provided.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $maxMb = round($maxBytes / (1024 * 1024), 1);
            throw new RuntimeException("Uploaded file must be {$maxMb} MB or smaller.");
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new RuntimeException('Invalid uploaded file source.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        if (!is_string($mime) || !isset($allowedMimeToExt[$mime])) {
            throw new RuntimeException('Unsupported file type uploaded.');
        }

        if (str_starts_with($mime, 'image/') && @getimagesize($tmpPath) === false) {
            throw new RuntimeException('Uploaded image file is invalid or corrupted.');
        }

        return $allowedMimeToExt[$mime];
    }
}

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    apply_security_headers();
}