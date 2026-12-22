<?php
/**
 * Aapla Sarthi - Cards Module Bootstrap (Team B)
 *
 * Shared initialization, flash/redirect helpers, district-based member_code
 * generation, and schema compatibility checks for modules/cards/.
 */

declare(strict_types=1);

if (!defined('CARDS_ROOT')) {
    define('CARDS_ROOT', dirname(__DIR__));
}

if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', dirname(__DIR__, 3));
}

require_once PROJECT_ROOT . '/config/app.php';
require_once PROJECT_ROOT . '/config/security.php';
require_once PROJECT_ROOT . '/config/db.php';
require_once PROJECT_ROOT . '/config/auth.php';

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    start_secure_session();
}

if (!function_exists('cards_set_flash')) {
    /**
     * Store a flash notification in the current session.
     *
     * @param string            $type    One of: success | error | warning | info
     * @param string            $message Main alert message
     * @param array<int,string> $errors  Optional list of field/validation errors
     */
    function cards_set_flash(string $type, string $message, array $errors = []): void
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            start_secure_session();
        }

        $allowedTypes = ['success', 'error', 'warning', 'info'];
        $safeType = in_array($type, $allowedTypes, true) ? $type : 'info';

        $_SESSION['cards_flash'][] = [
            'type'    => $safeType,
            'message' => $message,
            'errors'  => array_values(array_map('strval', $errors)),
        ];
    }
}

if (!function_exists('cards_take_flashes')) {
    /**
     * Retrieve and clear queued flash notifications for modules/cards/.
     *
     * @return array<int, array{type: string, message: string, errors: array<int, string>}>
     */
    function cards_take_flashes(): array
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            start_secure_session();
        }

        $flashes = $_SESSION['cards_flash'] ?? [];
        unset($_SESSION['cards_flash']);

        return is_array($flashes) ? $flashes : [];
    }
}

if (!function_exists('cards_set_old_input')) {
    /**
     * Save sanitized form input in session across a Post-Redirect-Get cycle.
     *
     * @param array<string, mixed> $input
     */
    function cards_set_old_input(array $input): void
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            start_secure_session();
        }

        $_SESSION['cards_old_input'] = $input;
    }
}

if (!function_exists('cards_take_old_input')) {
    /**
     * Retrieve and clear previously saved form input from session.
     *
     * @return array<string, mixed>
     */
    function cards_take_old_input(): array
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            start_secure_session();
        }

        $old = $_SESSION['cards_old_input'] ?? [];
        unset($_SESSION['cards_old_input']);

        return is_array($old) ? $old : [];
    }
}

if (!function_exists('cards_redirect')) {
    /**
     * Redirect safely to a relative path within modules/cards/ (PRG / open-redirect defense).
     */
    function cards_redirect(string $relativePath, int $statusCode = 303): never
    {
        $clean = str_replace(["\r", "\n", "\0"], '', trim($relativePath));

        // Reject external URLs, protocol-relative URLs, or absolute paths.
        if (
            $clean === ''
            || str_contains($clean, '://')
            || str_starts_with($clean, '//')
            || str_starts_with($clean, '/')
            || str_starts_with($clean, '\\')
        ) {
            $clean = 'index.php';
        }

        header('Location: ' . $clean, true, $statusCode);
        exit;
    }
}

if (!function_exists('cards_table_exists')) {
    /**
     * Check whether a table exists in the currently connected database.
     */
    function cards_table_exists(PDO $pdo, string $table): bool
    {
        static $cache = [];

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return false;
        }

        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
             LIMIT 1'
        );
        $stmt->execute([':table_name' => $table]);

        $cache[$table] = ($stmt->fetchColumn() !== false);
        return $cache[$table];
    }
}

if (!function_exists('cards_table_has_column')) {
    /**
     * Check whether an optional column (e.g., district_code, registration_for) exists
     * on a table in the active database, keeping queries compatible with database/schema.sql.
     */
    function cards_table_has_column(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
            return false;
        }

        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
               AND COLUMN_NAME = :column_name
             LIMIT 1'
        );
        $stmt->execute([
            ':table_name'  => $table,
            ':column_name' => $column,
        ]);

        $cache[$cacheKey] = ($stmt->fetchColumn() !== false);
        return $cache[$cacheKey];
    }
}

if (!function_exists('cards_normalize_district_code')) {
    /**
     * Normalize a district name or code into a 3-character uppercase prefix (e.g., Pune -> PUN).
     */
    function cards_normalize_district_code(string $district): string
    {
        $alpha = preg_replace('/[^A-Za-z0-9]/', '', strtoupper(trim($district))) ?? '';
        if ($alpha === '') {
            return 'GEN';
        }

        return str_pad(substr($alpha, 0, 3), 3, 'X');
    }
}

if (!function_exists('cards_generate_member_code')) {
    /**
     * Generate a unique district-based member_code: AS-<DIST>-<YEAR>-<RAND5>.
     * Verifies uniqueness against members.member_code via PDO prepared statements.
     */
    function cards_generate_member_code(PDO $pdo, string $district = ''): string
    {
        $distCode = cards_normalize_district_code($district);
        $year     = date('Y');
        $prefix   = "AS-{$distCode}-{$year}-";

        $checkStmt = $pdo->prepare('SELECT 1 FROM members WHERE member_code = :code LIMIT 1');

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $suffix = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            $candidate = $prefix . $suffix;

            $checkStmt->execute([':code' => $candidate]);
            if ($checkStmt->fetchColumn() === false) {
                return $candidate;
            }
        }

        // High-entropy fallback if all numeric attempts collided.
        return $prefix . strtoupper(bin2hex(random_bytes(3)));
    }
}

if (!function_exists('cards_ensure_registration_reference_column')) {
    /**
     * Ensure member_registrations.registration_reference exists (call outside transactions).
     */
    function cards_ensure_registration_reference_column(PDO $pdo): bool
    {
        static $checked = false;
        static $available = false;

        if ($checked) {
            return $available;
        }

        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM member_registrations LIKE 'registration_reference'");
            if ($stmt && $stmt->fetchColumn() !== false) {
                $checked = true;
                $available = true;
                return true;
            }

            $pdo->exec('ALTER TABLE member_registrations ADD COLUMN registration_reference VARCHAR(40) NULL UNIQUE AFTER card_type');
            $checked = true;
            $available = true;
            return true;
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Cards] registration_reference column check skipped: ' . $e->getMessage());
            $checked = true;
            $available = false;
            return false;
        }
    }
}

if (!function_exists('cards_generate_registration_reference')) {
    /**
     * Generate a unique server-side New Registration reference: REG-YYYYMMDD-XXXXXX.
     * Verifies uniqueness against member_registrations.registration_reference.
     */
    function cards_generate_registration_reference(PDO $pdo): string
    {
        $prefix = 'REG-' . date('Ymd') . '-';
        $hasCol = cards_ensure_registration_reference_column($pdo);

        if ($hasCol) {
            $checkStmt = $pdo->prepare('SELECT 1 FROM member_registrations WHERE registration_reference = :ref LIMIT 1');
            for ($attempt = 0; $attempt < 15; $attempt++) {
                $candidate = $prefix . strtoupper(bin2hex(random_bytes(3)));
                $checkStmt->execute([':ref' => $candidate]);
                if ($checkStmt->fetchColumn() === false) {
                    return $candidate;
                }
            }
        }

        return $prefix . strtoupper(bin2hex(random_bytes(5)));
    }
}

if (!function_exists('cards_maharashtra_districts')) {
    /**
     * Return all 36 Maharashtra districts in alphabetical order.
     *
     * @return array<int, string>
     */
    function cards_maharashtra_districts(): array
    {
        return [
            'Ahmednagar',
            'Akola',
            'Amravati',
            'Aurangabad [Chh. Sambhajinagar]',
            'Beed',
            'Bhandara',
            'Buldhana',
            'Chandrapur',
            'Dhule',
            'Gadchiroli',
            'Gondia',
            'Hingoli',
            'Jalgaon',
            'Jalna',
            'Kolhapur',
            'Latur',
            'Mumbai City',
            'Mumbai Suburban',
            'Nagpur',
            'Nanded',
            'Nandurbar',
            'Nashik',
            'Osmanabad [Dharashiv]',
            'Palghar',
            'Parbhani',
            'Pune',
            'Raigad',
            'Ratnagiri',
            'Sangli',
            'Satara',
            'Sindhudurg',
            'Solapur',
            'Thane',
            'Wardha',
            'Washim',
            'Yavatmal',
        ];
    }
}

if (!function_exists('cards_resolve_maharashtra_district')) {
    /**
     * Validate and normalize a Maharashtra district name (including renamed aliases).
     */
    function cards_resolve_maharashtra_district(string $input): ?string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $input) ?? $input);
        if ($trimmed === '') {
            return null;
        }

        $lower = mb_strtolower($trimmed);
        foreach (cards_maharashtra_districts() as $dist) {
            if (mb_strtolower($dist) === $lower) {
                return $dist;
            }
        }

        $aliases = [
            'ahilyanagar'            => 'Ahmednagar',
            'ahmednagar'             => 'Ahmednagar',
            'aurangabad'             => 'Aurangabad [Chh. Sambhajinagar]',
            'chh. sambhajinagar'     => 'Aurangabad [Chh. Sambhajinagar]',
            'chhatrapati sambhajinagar' => 'Aurangabad [Chh. Sambhajinagar]',
            'sambhajinagar'          => 'Aurangabad [Chh. Sambhajinagar]',
            'osmanabad'              => 'Osmanabad [Dharashiv]',
            'dharashiv'              => 'Osmanabad [Dharashiv]',
            'mumbai'                 => 'Mumbai City',
        ];

        return $aliases[$lower] ?? null;
    }
}
