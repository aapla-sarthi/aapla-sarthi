<?php
/**
 * Aapla Sarthi - Authentication & Role-Based Access Control (RBAC) Foundation
 *
 * Supported Platform Roles (5):
 * - admin       : Admin
 * - distributor : Distributor
 * - vendor      : Authorised Vendor
 * - member      : Member
 * - asp         : Authorised Service Provider (ASP)
 *
 * IMPORTANT - DATABASE INTEGRATION PENDING:
 * No SQL queries, table names, or column names are invented here.
 * Database-dependent login, account status verification, and audit logging
 * will be finalized in Stage 8 once the Database Team approves database/schema.sql.
 */

declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/db.php';
prevent_direct_file_access(__FILE__);

if (!defined('AAPLA_SARTHI_ROLES')) {
    define('AAPLA_SARTHI_ROLES', [
        'admin' => 'Admin',
        'distributor' => 'Distributor',
        'vendor' => 'Authorised Vendor',
        'member' => 'Member',
        'asp' => 'Authorised Service Provider (ASP)',
    ]);
}

// Initialize secure session and timeout checks whenever auth.php is included.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    validate_session_timeout();
}

if (!function_exists('auth_allowed_roles')) {
    /**
     * Return all supported role keys and human-readable labels.
     */
    function auth_allowed_roles(): array
    {
        return AAPLA_SARTHI_ROLES;
    }
}

if (!function_exists('is_valid_role')) {
    /**
     * Check whether a role identifier is one of the 5 allowed roles.
     */
    function is_valid_role(string $role): bool
    {
        return array_key_exists(strtolower(trim($role)), AAPLA_SARTHI_ROLES);
    }
}

if (!function_exists('hash_user_password')) {
    /**
     * Hash a plain-text password using PHP's secure default algorithm (bcrypt/argon2).
     */
    function hash_user_password(string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }
}

if (!function_exists('verify_user_password')) {
    /**
     * Verify a plain-text password against a stored password hash.
     */
    function verify_user_password(string $plainPassword, string $storedHash): bool
    {
        if ($plainPassword === '' || $storedHash === '') {
            return false;
        }

        return password_verify($plainPassword, $storedHash);
    }
}

if (!function_exists('establish_authenticated_session')) {
    /**
     * Store verified user identity inside the session after regenerating session ID.
     *
     * Expected keys once DB schema is wired in Stage 8:
     * - id (int|string)
     * - role (one of AAPLA_SARTHI_ROLES)
     * - display_name (optional string)
     * - status (optional string)
     */
    function establish_authenticated_session(array $userContext): void
    {
        $role = strtolower(trim((string) ($userContext['role'] ?? '')));
        if (!isset($userContext['id']) || !is_valid_role($role)) {
            throw new InvalidArgumentException('Valid user ID and role are required to establish a session.');
        }

        regenerate_session_safely();

        $_SESSION['auth_user'] = [
            'id' => $userContext['id'],
            'role' => $role,
            'display_name' => (string) ($userContext['display_name'] ?? ''),
            'status' => (string) ($userContext['status'] ?? ''),
            'logged_in_at' => time(),
        ];
    }
}

if (!function_exists('is_logged_in')) {
    /**
     * Determine whether an authenticated user session currently exists.
     */
    function is_logged_in(): bool
    {
        start_secure_session();

        $user = $_SESSION['auth_user'] ?? null;
        if (!is_array($user) || !isset($user['id'], $user['role'])) {
            return false;
        }

        return is_valid_role((string) $user['role']);
    }
}

if (!function_exists('current_user')) {
    /**
     * Return the authenticated user's session payload, or null if guest.
     */
    function current_user(): ?array
    {
        if (!is_logged_in()) {
            return null;
        }

        return $_SESSION['auth_user'];
    }
}

if (!function_exists('current_user_id')) {
    /**
     * Return the logged-in user's ID, or null if not logged in.
     */
    function current_user_id(): int|string|null
    {
        $user = current_user();
        return $user['id'] ?? null;
    }
}

if (!function_exists('current_user_role')) {
    /**
     * Return the logged-in user's normalized role string, or null if not logged in.
     */
    function current_user_role(): ?string
    {
        $user = current_user();
        return isset($user['role']) ? strtolower((string) $user['role']) : null;
    }
}

if (!function_exists('has_role')) {
    /**
     * Check whether the logged-in user holds one of the specified roles.
     *
     * @param string|array<int, string> $allowedRoles
     */
    function has_role(string|array $allowedRoles): bool
    {
        $role = current_user_role();
        if ($role === null) {
            return false;
        }

        $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];
        $normalized = array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $roles
        );

        return in_array($role, $normalized, true);
    }
}

if (!function_exists('deny_unauthorized_access')) {
    /**
     * Stop unauthorized requests safely (redirect to login path if set, or return HTTP 401/403).
     */
    function deny_unauthorized_access(int $statusCode, string $message, ?string $redirectPath = null): void
    {
        if ($redirectPath !== null && $redirectPath !== '' && !headers_sent()) {
            header('Location: ' . $redirectPath, true, 302);
            exit;
        }

        if (!headers_sent()) {
            http_response_code($statusCode);
        }

        $acceptsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        if ($acceptsJson) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode(['error' => $message], JSON_THROW_ON_ERROR);
            exit;
        }

        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo $message;
        exit;
    }
}

if (!function_exists('require_login')) {
    /**
     * Require an authenticated user session; otherwise block or redirect to login.
     */
    function require_login(?string $loginRedirectPath = null): void
    {
        if (is_logged_in()) {
            return;
        }

        $configuredLogin = (string) env_value('AUTH_LOGIN_PATH', '');
        $target = $loginRedirectPath ?? ($configuredLogin !== '' ? app_url($configuredLogin) : null);

        deny_unauthorized_access(401, 'Authentication required. Please log in to continue.', $target);
    }
}

if (!function_exists('require_role')) {
    /**
     * Protect a page or endpoint so only users with one of the allowed roles may access it.
     *
     * Example (matches README.md):
     *   require_once __DIR__ . '/../../config/auth.php';
     *   require_role(['vendor']);
     *
     * @param string|array<int, string> $allowedRoles
     */
    function require_role(string|array $allowedRoles, ?string $loginRedirectPath = null): void
    {
        require_login($loginRedirectPath);

        if (!has_role($allowedRoles)) {
            deny_unauthorized_access(403, 'Access denied. You do not have permission to view this page.');
        }
    }
}

if (!function_exists('logout_user')) {
    /**
     * Log out the current user and destroy their session safely.
     */
    function logout_user(): void
    {
        start_secure_session();
        unset($_SESSION['auth_user']);
        destroy_session_safely();
    }
}

if (!function_exists('check_account_eligibility')) {
    /**
     * Placeholder for checking active, pending-approval, or blocked account states.
     *
     * TODO (Stage 8 - Database Schema Required):
     * Replace with exact column names and allowed status/approval values provided
     * by the Database Team (including role-specific approval checks for ASP, Vendor,
     * and Distributor accounts if stored in separate profile tables).
     *
     * @return array{allowed: bool, reason: string}
     */
    function check_account_eligibility(array $accountData): array
    {
        return [
            'allowed' => false,
            'reason' => 'Account status rules are waiting for the approved database schema.',
        ];
    }
}

if (!function_exists('attempt_login')) {
    /**
     * Placeholder for authenticating a user against the MySQL database.
     *
     * TODO (Stage 8 - Database Schema Required):
     * 1. Query the approved users table via PDO prepared statement using the approved login identifier.
     * 2. Verify the password hash via verify_user_password().
     * 3. Check account status / approval via check_account_eligibility().
     * 4. Resolve role (and linked Member / ASP / Vendor / Distributor relationship if needed).
     * 5. Call establish_authenticated_session([...]).
     *
     * @return array{success: bool, code: string, message: string}
     */
    function attempt_login(string $identifier, string $password): array
    {
        if (trim($identifier) === '' || $password === '') {
            return [
                'success' => false,
                'code' => 'MISSING_CREDENTIALS',
                'message' => 'Login identifier and password are required.',
            ];
        }

        return [
            'success' => false,
            'code' => 'SCHEMA_PENDING',
            'message' => 'Login is not connected to the database yet. Waiting for the approved Team G database schema.',
        ];
    }
}

if (!function_exists('log_audit')) {
    /**
     * Placeholder audit-logging interface documented in README.md.
     *
     * TODO (Stage 8 - Database Schema Required):
     * Implement INSERT into the approved audit/activity log table once the
     * Database Team confirms the table name and exact columns.
     */
    function log_audit(
        PDO $pdo,
        string $action,
        string $entityTable,
        int|string|null $entityId = null,
        ?string $details = null
    ): bool {
        // Parameter validation ensures callers pass valid arguments even before DB logging is wired.
        if (trim($action) === '' || trim($entityTable) === '') {
            return false;
        }

        // Safely record a non-sensitive trace in server logs until the audit table schema is finalized.
        error_log(sprintf(
            '[Aapla Sarthi Audit Pending Schema] action=%s entity=%s id=%s actor=%s',
            $action,
            $entityTable,
            (string) ($entityId ?? 'null'),
            (string) (current_user_id() ?? 'guest')
        ));

        return false;
    }
}