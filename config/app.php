<?php
/**
 * Aapla Sarthi - General Application Configuration
 *
 * Loads environment variables from the project ".env" file (if present),
 * sets safe application defaults, and exposes reusable app configuration helpers.
 */

declare(strict_types=1);

if (!defined('AAPLA_SARTHI_ROOT')) {
    define('AAPLA_SARTHI_ROOT', dirname(__DIR__));
}

if (!function_exists('prevent_direct_file_access')) {
    /**
     * Block direct HTTP requests to internal configuration files.
     */
    function prevent_direct_file_access(string $filePath): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }

        $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($scriptFilename === '') {
            return;
        }

        $resolvedScript = realpath($scriptFilename);
        $resolvedTarget = realpath($filePath);

        if ($resolvedScript !== false && $resolvedTarget !== false && $resolvedScript === $resolvedTarget) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Direct access to configuration files is forbidden.');
        }
    }
}

prevent_direct_file_access(__FILE__);

if (!function_exists('parse_env_value')) {
    /**
     * Parse and clean a raw value from a .env line.
     */
    function parse_env_value(string $rawValue): string
    {
        $value = trim($rawValue);
        if ($value === '') {
            return '';
        }

        $firstChar = $value[0];
        $lastChar = $value[strlen($value) - 1];

        if (strlen($value) >= 2 && (($firstChar === '"' && $lastChar === '"') || ($firstChar === "'" && $lastChar === "'"))) {
            $unquoted = substr($value, 1, -1);
            if ($firstChar === '"') {
                return str_replace(['\\n', '\\r', '\\"'], ["\n", "\r", '"'], $unquoted);
            }
            return $unquoted;
        }

        // Strip trailing inline comments on unquoted values (e.g. VALUE=foo # comment).
        $commentPos = strpos($value, ' #');
        if ($commentPos !== false) {
            $value = rtrim(substr($value, 0, $commentPos));
        }

        return $value;
    }
}

if (!function_exists('load_env_file')) {
    /**
     * Load key=value pairs from a .env file without overwriting existing system env vars.
     */
    function load_env_file(string $envFilePath): void
    {
        static $loadedPaths = [];

        if (isset($loadedPaths[$envFilePath]) || !is_file($envFilePath) || !is_readable($envFilePath)) {
            $loadedPaths[$envFilePath] = true;
            return;
        }

        $lines = file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            $loadedPaths[$envFilePath] = true;
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = ltrim(substr($trimmed, 7));
            }

            $separatorPos = strpos($trimmed, '=');
            if ($separatorPos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $separatorPos));
            if ($key === '' || !preg_match('/^[A-Z0-9_]+$/i', $key)) {
                continue;
            }

            $value = parse_env_value(substr($trimmed, $separatorPos + 1));

            // Keep server-provided environment variables intact if already set.
            if (array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER) || getenv($key) !== false) {
                continue;
            }

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $loadedPaths[$envFilePath] = true;
    }
}

if (!function_exists('env_value')) {
    /**
     * Retrieve an environment variable with an optional fallback value.
     */
    function env_value(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            $val = $_ENV[$key];
            return $val === '' ? $default : $val;
        }

        if (array_key_exists($key, $_SERVER)) {
            $val = $_SERVER[$key];
            return $val === '' ? $default : $val;
        }

        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }

        return $default;
    }
}

if (!function_exists('env_bool')) {
    /**
     * Interpret an environment variable as a boolean safely.
     */
    function env_bool(string $key, bool $default = false): bool
    {
        $raw = env_value($key);
        if ($raw === null) {
            return $default;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        $parsed = filter_var((string) $raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }
}

if (!function_exists('detect_base_path')) {
    /**
     * Determine the web base path dynamically from DOCUMENT_ROOT or APP_URL when possible.
     */
    function detect_base_path(?string $configuredAppUrl): string
    {
        if ($configuredAppUrl !== null && $configuredAppUrl !== '') {
            $path = parse_url($configuredAppUrl, PHP_URL_PATH);
            return is_string($path) ? rtrim($path, '/') : '';
        }

        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($docRoot === '') {
            return '';
        }

        $resolvedDocRoot = realpath($docRoot);
        $resolvedAppRoot = realpath(AAPLA_SARTHI_ROOT);

        if ($resolvedDocRoot === false || $resolvedAppRoot === false) {
            return '';
        }

        $normalizedDocRoot = rtrim(str_replace('\\', '/', $resolvedDocRoot), '/');
        $normalizedAppRoot = rtrim(str_replace('\\', '/', $resolvedAppRoot), '/');

        if (!str_starts_with($normalizedAppRoot, $normalizedDocRoot)) {
            return '';
        }

        $relative = substr($normalizedAppRoot, strlen($normalizedDocRoot));
        return $relative === '/' ? '' : rtrim($relative, '/');
    }
}

if (!function_exists('is_trusted_proxy_request')) {
    /**
     * Check whether REMOTE_ADDR is explicitly listed in TRUSTED_PROXY_IPS.
     */
    function is_trusted_proxy_request(): bool
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote === '') {
            return false;
        }
        $configured = trim((string) env_value('TRUSTED_PROXY_IPS', ''));
        if ($configured === '') {
            return false;
        }
        $trusted = array_filter(array_map('trim', explode(',', $configured)), static fn (string $v): bool => $v !== '');
        return in_array($remote, $trusted, true);
    }
}

if (!function_exists('trusted_client_ip')) {
    /**
     * Resolve client IP strictly from REMOTE_ADDR unless behind a configured trusted proxy.
     */
    function trusted_client_ip(): string
    {
        $remote = substr(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
        if ($remote !== '' && is_trusted_proxy_request()) {
            $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($xff !== '') {
                $parts = array_map('trim', explode(',', $xff));
                foreach ($parts as $cand) {
                    if (filter_var($cand, FILTER_VALIDATE_IP) !== false) {
                        return substr($cand, 0, 45);
                    }
                }
            }
        }
        return $remote;
    }
}

if (!function_exists('is_allowed_app_host')) {
    /**
     * Validate request Host header against APP_ALLOWED_HOSTS / APP_URL host (VULN-12).
     */
    function is_allowed_app_host(string $hostHeader, ?string $configuredAppUrl = null): bool
    {
        $hostOnly = strtolower(trim(explode(':', $hostHeader, 2)[0]));
        if ($hostOnly === '' || !preg_match('/^[a-z0-9.\-]+$/D', $hostOnly)) {
            return false;
        }

        $allowed = [];
        $configuredHosts = trim((string) env_value('APP_ALLOWED_HOSTS', ''));
        if ($configuredHosts !== '') {
            foreach (explode(',', $configuredHosts) as $h) {
                $clean = strtolower(trim($h));
                if ($clean !== '') {
                    $allowed[] = $clean;
                }
            }
        }
        if ($configuredAppUrl !== null && $configuredAppUrl !== '') {
            $parsedHost = parse_url($configuredAppUrl, PHP_URL_HOST);
            if (is_string($parsedHost) && $parsedHost !== '') {
                $allowed[] = strtolower($parsedHost);
            }
        }

        $rawEnv = strtolower(trim((string) env_value('APP_ENV', 'production')));
        $isDev = in_array($rawEnv, ['development', 'dev', 'local'], true);
        if ($isDev) {
            $allowed[] = 'localhost';
            $allowed[] = '127.0.0.1';
            $allowed[] = '[::1]';
        }

        $allowed = array_values(array_unique($allowed));
        return $allowed !== [] && in_array($hostOnly, $allowed, true);
    }
}

if (!function_exists('is_https_request')) {
    /**
     * Detect whether the current HTTP request is served over HTTPS.
     */
    function is_https_request(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string) $https) !== 'off') {
            return true;
        }

        if (($_SERVER['SERVER_PORT'] ?? null) == 443) {
            return true;
        }

        return is_trusted_proxy_request()
            && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}

if (!function_exists('detect_base_url')) {
    /**
     * Determine canonical application URL: always prefer configured APP_URL over Host headers.
     */
    function detect_base_url(?string $configuredAppUrl, string $basePath): ?string
    {
        if ($configuredAppUrl !== null && $configuredAppUrl !== '') {
            return rtrim($configuredAppUrl, '/');
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || !preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) {
            return null;
        }

        if (!is_allowed_app_host($host, $configuredAppUrl)) {
            $serverName = (string) ($_SERVER['SERVER_NAME'] ?? '');
            if ($serverName !== '' && is_allowed_app_host($serverName, $configuredAppUrl)) {
                $host = $serverName;
            } else {
                return null;
            }
        }

        $scheme = is_https_request() ? 'https' : 'http';
        return $scheme . '://' . $host . $basePath;
    }
}

if (!function_exists('app_canonical_url')) {
    /**
     * Build a canonical absolute URL from trusted configuration (never trusting spoofed Host headers).
     */
    function app_canonical_url(string $relativePath = ''): string
    {
        $base = app_config('url');
        $cleaned = ltrim($relativePath, '/');
        if (is_string($base) && $base !== '') {
            return $cleaned === '' ? rtrim($base, '/') . '/' : rtrim($base, '/') . '/' . $cleaned;
        }
        return app_url($relativePath);
    }
}

load_env_file(AAPLA_SARTHI_ROOT . '/.env');

if (!function_exists('app_config')) {
    /**
     * Return general application configuration or a specific nested key (dot notation supported).
     */
    function app_config(?string $key = null, mixed $default = null): mixed
    {
        static $config = null;

        if ($config === null) {
            $rawEnv = strtolower((string) env_value('APP_ENV', 'production'));
            $normalizedEnv = in_array($rawEnv, ['development', 'dev', 'local'], true)
                ? 'development'
                : 'production';

            // Never enable debug mode outside development even if APP_DEBUG=true.
            $isDebug = $normalizedEnv === 'development' && env_bool('APP_DEBUG', false);

            $configuredUrl = env_value('APP_URL');
            $configuredUrlString = is_string($configuredUrl) ? trim($configuredUrl) : null;
            $basePath = detect_base_path($configuredUrlString);
            $baseUrl = detect_base_url($configuredUrlString, $basePath);

            $timezone = (string) env_value('APP_TIMEZONE', 'Asia/Kolkata');
            if (@date_default_timezone_set($timezone) === false) {
                $timezone = 'UTC';
                date_default_timezone_set($timezone);
            }

            // Safe error visibility defaults: never leak internal errors to visitors in production.
            ini_set('display_errors', $isDebug ? '1' : '0');
            ini_set('display_startup_errors', $isDebug ? '1' : '0');
            ini_set('log_errors', '1');
            error_reporting($isDebug ? E_ALL : (E_ALL & ~E_DEPRECATED));

            $config = [
                'name' => (string) env_value('APP_NAME', 'Aapla Sarthi'),
                'env' => $normalizedEnv,
                'is_production' => $normalizedEnv === 'production',
                'is_development' => $normalizedEnv === 'development',
                'debug' => $isDebug,
                'url' => $baseUrl,
                'base_path' => $basePath,
                'timezone' => $timezone,
                'charset' => 'UTF-8',
                'paths' => [
                    'root' => AAPLA_SARTHI_ROOT,
                    'config' => AAPLA_SARTHI_ROOT . '/config',
                    'database' => AAPLA_SARTHI_ROOT . '/database',
                    'includes' => AAPLA_SARTHI_ROOT . '/includes',
                    'modules' => AAPLA_SARTHI_ROOT . '/modules',
                    'uploads' => AAPLA_SARTHI_ROOT . '/assets/uploads',
                    'private_docs' => AAPLA_SARTHI_ROOT . '/storage/private_docs',
                ],
            ];
        }

        if ($key === null) {
            return $config;
        }

        $segments = explode('.', $key);
        $current = $config;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }
}

if (!function_exists('app_url')) {
    /**
     * Build a relative (or configured base-path) URL inside the application.
     */
    function app_url(string $relativePath = ''): string
    {
        $basePath = (string) app_config('base_path', '');
        $cleaned = ltrim($relativePath, '/');

        if ($cleaned === '') {
            return $basePath === '' ? '/' : $basePath . '/';
        }

        return $basePath . '/' . $cleaned;
    }
}

if (!function_exists('website_settings_map')) {
    /**
     * Load website_settings rows into a key => value map using the shared PDO connection.
     *
     * @return array<string, string>
     */
    function website_settings_map(PDO $pdo, bool $refresh = false): array
    {
        static $cached = null;
        if (!$refresh && is_array($cached)) {
            return $cached;
        }
        try {
            $stmt = $pdo->query('SELECT setting_key, setting_value FROM website_settings');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];
            $cached = is_array($rows)
                ? array_map(static fn (mixed $v): string => (string) ($v ?? ''), $rows)
                : [];
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Settings] Could not load website_settings: ' . $e->getMessage());
            $cached = [];
        }
        return $cached;
    }
}

if (!function_exists('website_setting')) {
    /**
     * Fetch a single setting from website_settings with a safe fallback default.
     */
    function website_setting(PDO $pdo, string $key, string $default = ''): string
    {
        $map = website_settings_map($pdo);
        if (!array_key_exists($key, $map) || $map[$key] === '') {
            return $default;
        }
        return $map[$key];
    }
}

if (!defined('AAPLA_VENDOR_COMMISSION_PERCENT')) {
    define('AAPLA_VENDOR_COMMISSION_PERCENT', 20.00);
}
if (!defined('AAPLA_DISTRIBUTOR_COMMISSION_PERCENT')) {
    define('AAPLA_DISTRIBUTOR_COMMISSION_PERCENT', 10.00);
}

if (!function_exists('commission_default_percent')) {
    /**
     * Central authoritative commission rate by recipient role.
     * Client specification: Vendor = 20%, Distributor = 10%.
     */
    function commission_default_percent(string $recipientType, string $transactionType = 'member_registration'): float
    {
        $role = strtolower(trim($recipientType));
        if ($role === 'vendor') {
            return AAPLA_VENDOR_COMMISSION_PERCENT;
        }
        if ($role === 'distributor') {
            return AAPLA_DISTRIBUTOR_COMMISSION_PERCENT;
        }
        return 0.00;
    }
}

if (!function_exists('resolve_active_commission_rule')) {
    /**
     * Resolve the active commission_rules row (with central 20% Vendor / 10% Distributor fallback).
     *
     * @return array{rule_id: ?int, commission_percent: float, source: string}
     */
    function resolve_active_commission_rule(
        PDO $pdo,
        string $recipientType,
        string $transactionType = 'member_registration',
        ?string $asOfDate = null
    ): array {
        $role = strtolower(trim($recipientType));
        $txn = strtolower(trim($transactionType));
        $fallback = commission_default_percent($role, $txn);
        $targetDate = ($asOfDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', trim($asOfDate)))
            ? substr(trim($asOfDate), 0, 10)
            : date('Y-m-d');

        try {
            $stmt = $pdo->prepare(
                'SELECT id, commission_percent
                 FROM commission_rules
                 WHERE recipient_type = :role
                   AND transaction_type = :txn
                   AND is_active = 1
                   AND effective_from <= :as_of_from
                   AND (effective_to IS NULL OR effective_to >= :as_of_to)
                 ORDER BY effective_from DESC, id DESC
                 LIMIT 1'
            );
            $stmt->execute([
                ':role'       => $role,
                ':txn'        => $txn,
                ':as_of_from' => $targetDate,
                ':as_of_to'   => $targetDate,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && is_numeric($row['commission_percent'])) {
                return [
                    'rule_id'            => (int) $row['id'],
                    'commission_percent' => round((float) $row['commission_percent'], 2),
                    'source'             => 'database',
                ];
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Commission] Rule lookup failed: ' . $e->getMessage());
        }

        return [
            'rule_id'            => null,
            'commission_percent' => $fallback,
            'source'             => 'central_default',
        ];
    }
}

if (!function_exists('calculate_commission_amount_decimal')) {
    /**
     * Calculate exact monetary commission using integer paise + half-up basis points.
     *
     * @return array{commissionable_amount: float, commission_percent: float, commission_amount: float, commission_paise: int}
     */
    function calculate_commission_amount_decimal(string|int|float $amount, float $percent): array
    {
        $basePaise = max(0, (int) round(((float) $amount) * 100));
        $rateBps = max(0, min(10000, (int) round($percent * 100)));
        $commPaise = intdiv(($basePaise * $rateBps) + 5000, 10000);

        return [
            'commissionable_amount' => round($basePaise / 100, 2),
            'commission_percent'    => round($rateBps / 100, 2),
            'commission_amount'     => round($commPaise / 100, 2),
            'commission_paise'      => $commPaise,
        ];
    }
}

// Initialize application defaults immediately upon including this file.
return app_config();