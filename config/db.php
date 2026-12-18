<?php
/**
 * Aapla Sarthi - Database Connection Configuration (PDO / MySQL)
 *
 * Reads database settings from environment variables without hardcoding
 * credentials, table names, or schema details.
 *
 * IMPORTANT: Do not execute queries against tables until the Database Team
 * provides and merges the approved database/schema.sql.
 */

declare(strict_types=1);

require_once __DIR__ . '/app.php';
prevent_direct_file_access(__FILE__);

if (!function_exists('db_config')) {
    /**
     * Return database connection configuration read from environment variables.
     */
    function db_config(): array
    {
        return [
            'driver' => 'mysql',
            'host' => (string) env_value('DB_HOST', ''),
            'port' => (string) env_value('DB_PORT', '3306'),
            'database' => (string) env_value('DB_NAME', ''),
            'username' => (string) env_value('DB_USERNAME', ''),
            // Empty password is valid in local XAMPP setups; never log or print this value.
            'password' => (string) (env_value('DB_PASSWORD', '') ?? ''),
            'charset' => (string) env_value('DB_CHARSET', 'utf8mb4'),
        ];
    }
}

if (!function_exists('is_database_configured')) {
    /**
     * Check whether the minimum required database environment variables are set.
     */
    function is_database_configured(): bool
    {
        $cfg = db_config();
        return $cfg['host'] !== '' && $cfg['database'] !== '' && $cfg['username'] !== '';
    }
}

if (!function_exists('get_db_connection')) {
    /**
     * Create (and reuse per request) a secure PDO connection to MySQL.
     *
     * @throws RuntimeException When configuration is missing or connection fails (without exposing secrets).
     */
    function get_db_connection(): PDO
    {
        static $pdo = null;

        if ($pdo instanceof PDO) {
            return $pdo;
        }

        if (!extension_loaded('pdo_mysql')) {
            error_log('[Aapla Sarthi DB] Required PHP extension pdo_mysql is not enabled.');
            throw new RuntimeException('Database service is currently unavailable.');
        }

        $cfg = db_config();
        if (!is_database_configured()) {
            error_log('[Aapla Sarthi DB] Database environment variables (DB_HOST, DB_NAME, DB_USERNAME) are incomplete.');
            throw new RuntimeException('Database connection is not configured yet.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $cfg['host'],
            $cfg['port'] !== '' ? $cfg['port'] : '3306',
            $cfg['database'],
            $cfg['charset'] !== '' ? $cfg['charset'] : 'utf8mb4'
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        $lastException = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], $options);
                return $pdo;
            } catch (PDOException $e) {
                $lastException = $e;
                $code = (string) $e->getCode();
                if (!in_array($code, ['1040', '2002', 'HY000'], true) || $attempt === 2) {
                    break;
                }
                usleep(random_int(25000, 75000));
            }
        }

        // Log only a sanitized error summary; never output credentials or raw exception details to visitors.
        error_log(sprintf(
            '[Aapla Sarthi DB] MySQL connection failed (SQLSTATE %s). Verify .env settings and MySQL service.',
            (string) ($lastException ? $lastException->getCode() : 'unknown')
        ));
        throw new RuntimeException('Database service is temporarily unavailable. Please try again later.');
    }
}