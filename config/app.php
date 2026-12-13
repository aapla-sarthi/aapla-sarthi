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

        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}

if (!function_exists('detect_base_url')) {
    /**
     * Determine the application URL only when APP_URL is configured or an HTTP host is active.
     */
    function detect_base_url(?string $configuredAppUrl, string $basePath): ?string
    {
        if ($configuredAppUrl !== null && $configuredAppUrl !== '') {
            return rtrim($configuredAppUrl, '/');
        }

        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '' || !preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) {
            return null;
        }

        $scheme = is_https_request() ? 'https' : 'http';
        return $scheme . '://' . $host . $basePath;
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

// Initialize application defaults immediately upon including this file.
return app_config();