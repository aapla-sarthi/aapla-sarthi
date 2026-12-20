<?php
/**
 * Aapla Sarthi - Database Configuration Example (Placeholders Only)
 *
 * Reference example only. The application does not load this file; it reads
 * the project-root .env file or process environment through config/db.php.
 * Never commit real database passwords.
 *
 * Example .env values:
 *   DB_HOST=127.0.0.1
 *   DB_PORT=3306
 *   DB_NAME=aapla_sarthi
 *   DB_USERNAME=root
 *   DB_PASSWORD=
 *   DB_CHARSET=utf8mb4
 */

declare(strict_types=1);

return [
    'driver'   => 'mysql',
    'host'     => '127.0.0.1',
    'port'     => '3306',
    'database' => 'aapla_sarthi',
    'username' => 'your_db_username',
    'password' => 'your_db_password',
    'charset'  => 'utf8mb4',
];
