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
 * Wired to database/schema.sql:
 * - users, roles, user_roles
 * - vendors, distributors, service_providers, members
 * - audit_logs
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

if (!function_exists('create_login_instance_id')) {
    /**
     * Create a high-entropy identifier for a single authenticated login instance.
     */
    function create_login_instance_id(): string
    {
        return bin2hex(random_bytes(32));
    }
}

if (!function_exists('persist_login_instance')) {
    /**
     * Persist login instance state when the central migration has been applied.
     * Missing table support is handled as a graceful compatibility fallback.
     */
    function persist_login_instance(string $instanceId, int $userId, string $role): bool
    {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'INSERT INTO login_instances
                 (login_instance_id, user_id, role, session_id_hash, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            return $stmt->execute([
                $instanceId,
                $userId,
                $role,
                hash('sha256', session_id()),
                mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] login instance persistence skipped: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('touch_login_instance')) {
    function touch_login_instance(string $instanceId): void
    {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'UPDATE login_instances
                 SET last_activity_at = CURRENT_TIMESTAMP
                 WHERE login_instance_id = ? AND revoked_at IS NULL'
            );
            $stmt->execute([$instanceId]);
        } catch (Throwable $e) {
            // Authentication remains available before the Team G migration is applied.
        }
    }
}

if (!function_exists('sync_login_instance_session_hash')) {
    function sync_login_instance_session_hash(?PDO $existingPdo = null): bool
    {
        $user = $_SESSION['auth_user'] ?? null;
        $instanceId = is_array($user) ? (string) ($user['login_instance_id'] ?? '') : '';
        $sid = session_id();
        if ($instanceId === '' || $sid === '') {
            return false;
        }

        try {
            $pdo = $existingPdo ?? get_db_connection();
            $stmt = $pdo->prepare(
                'UPDATE login_instances
                 SET session_id_hash = ?
                 WHERE login_instance_id = ? AND revoked_at IS NULL'
            );
            return $stmt->execute([hash('sha256', $sid), $instanceId]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] login instance hash sync skipped: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('revoke_login_instance')) {
    function revoke_login_instance(?string $instanceId): bool
    {
        if ($instanceId === null || $instanceId === '') {
            return false;
        }

        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'UPDATE login_instances
                 SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
                 WHERE login_instance_id = ?'
            );
            return $stmt->execute([$instanceId]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] login instance revocation skipped: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('revoke_all_user_login_instances')) {
    function revoke_all_user_login_instances(
        int $userId,
        ?string $preserveInstanceId = null,
        ?PDO $existingPdo = null
    ): bool {
        if ($userId <= 0) {
            return false;
        }

        try {
            $pdo = $existingPdo ?? get_db_connection();
            $preserve = trim((string) $preserveInstanceId);
            if ($preserve !== '') {
                $stmt = $pdo->prepare(
                    'UPDATE login_instances
                     SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
                     WHERE user_id = ? AND login_instance_id <> ? AND revoked_at IS NULL'
                );
                return $stmt->execute([$userId, $preserve]);
            }

            $stmt = $pdo->prepare(
                'UPDATE login_instances
                 SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
                 WHERE user_id = ? AND revoked_at IS NULL'
            );
            return $stmt->execute([$userId]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] bulk login instance revocation skipped: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('is_login_instance_active')) {
    function is_login_instance_active(string $instanceId): bool
    {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'SELECT session_id_hash
                 FROM login_instances
                 WHERE login_instance_id = ? AND revoked_at IS NULL
                 LIMIT 1'
            );
            $stmt->execute([$instanceId]);
            $storedHash = $stmt->fetchColumn();
            if ($storedHash === false) {
                return false;
            }
            $storedHash = (string) $storedHash;
            $sid = session_id();
            if ($storedHash !== '' && $sid !== '' && !hash_equals($storedHash, hash('sha256', $sid))) {
                return false;
            }
            return true;
        } catch (PDOException $e) {
            // Allow pre-migration schemas only if login_instances table does not exist yet (42S02).
            if ((string) $e->getCode() === '42S02') {
                return true;
            }
            error_log('[Aapla Sarthi Auth] login_instances check failed closed: ' . $e->getMessage());
            return false;
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] login_instances check failed closed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('establish_authenticated_session')) {
    /**
     * Store verified user identity inside the session after regenerating session ID.
     *
     * Expected keys:
     * - id (int|string — users.id)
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
        $loginInstanceId = create_login_instance_id();

        $_SESSION['auth_user'] = [
            'id' => $userContext['id'],
            'role' => $role,
            'display_name' => (string) ($userContext['display_name'] ?? ''),
            'status' => (string) ($userContext['status'] ?? ''),
            'logged_in_at' => time(),
            'login_instance_id' => $loginInstanceId,
        ];
        persist_login_instance($loginInstanceId, (int) $userContext['id'], $role);
    }
}

if (!function_exists('enforce_active_session_eligibility')) {
    /**
     * Authoritative live DB check verifying user, active role, and role profile status.
     *
     * @return array{allowed: bool, code: string, message: string}
     */
    function enforce_active_session_eligibility(PDO $pdo, int $userId, string $role): array
    {
        $chk = $pdo->prepare(
            "SELECT u.status
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.id = ?
               AND r.name = ?
               AND r.is_active = 1
             LIMIT 1"
        );
        $chk->execute([$userId, $role]);
        $userStatus = $chk->fetchColumn();
        if ($userStatus === false) {
            return [
                'allowed' => false,
                'code'    => 'ROLE_INACTIVE',
                'message' => 'Your session is no longer valid. Please log in again.',
            ];
        }

        $userStatusNorm = strtolower(trim((string) $userStatus));
        if ($userStatusNorm !== 'active') {
            $msg = in_array($userStatusNorm, ['blocked', 'inactive'], true)
                ? 'Your account has been suspended. Please contact the administration team.'
                : 'Your account is not eligible to access this portal. Please contact support.';
            return [
                'allowed' => false,
                'code'    => 'USER_' . strtoupper($userStatusNorm),
                'message' => $msg,
            ];
        }

        $profile = resolve_role_profile_for_login($pdo, $userId, $role, '');
        if (!$profile['found']) {
            return [
                'allowed' => false,
                'code'    => 'MISSING_PROFILE',
                'message' => 'Your account profile is incomplete or unavailable. Please contact support.',
            ];
        }

        $eligibility = check_account_eligibility(array_merge(
            $profile['eligibility_data'],
            ['status' => $userStatusNorm]
        ));
        if (!$eligibility['allowed']) {
            $ap = strtolower(trim((string) ($profile['eligibility_data']['approval_status'] ?? '')));
            $ac = strtolower(trim((string) ($profile['eligibility_data']['activation_status'] ?? '')));
            $isSuspended = in_array('blocked', [$ap, $ac], true) || in_array('inactive', [$ap, $ac], true);
            return [
                'allowed' => false,
                'code'    => 'PROFILE_INELIGIBLE',
                'message' => $isSuspended
                    ? 'Your account has been suspended. Please contact the administration team.'
                    : (string) $eligibility['reason'],
            ];
        }

        return ['allowed' => true, 'code' => 'OK', 'message' => 'Eligible'];
    }
}

if (!function_exists('take_auth_revoked_notice')) {
    /**
     * Pop any safe notice recorded when an active session was invalidated.
     */
    function take_auth_revoked_notice(): ?string
    {
        start_secure_session();
        $notice = $_SESSION['_auth_revoked_notice'] ?? null;
        unset($_SESSION['_auth_revoked_notice']);
        return is_string($notice) && $notice !== '' ? $notice : null;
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

        $userId = is_numeric((string) $user['id']) ? (int) $user['id'] : 0;
        $role = strtolower(trim((string) $user['role']));
        if ($userId <= 0 || !is_valid_role($role)) {
            return false;
        }

        $instanceId = (string) ($user['login_instance_id'] ?? '');
        if ($instanceId !== '' && !is_login_instance_active($instanceId)) {
            $revNotice = 'Your account has been suspended or signed out. Please log in again.';
            try {
                $pdoForNotice = get_db_connection();
                $elig = enforce_active_session_eligibility($pdoForNotice, $userId, $role);
                if (!$elig['allowed']) {
                    $revNotice = $elig['message'];
                }
                log_system_event($pdoForNotice, 'session_revoked_access_denied', 'auth', 'Active session rejected after revocation (' . $role . ')', $userId);
            } catch (Throwable $e) {
                error_log('[Aapla Sarthi Auth] revocation check notice fallback: ' . $e->getMessage());
            }
            unset($_SESSION['auth_user']);
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                regenerate_session_safely();
            }
            $_SESSION['_auth_revoked_notice'] = $revNotice;
            return false;
        }

        static $verifiedCache = [];
        $cacheKey = $userId . '|' . $role . '|' . $instanceId . '|' . session_id();
        $denialMessage = null;
        if (PHP_SAPI === 'cli' || !isset($verifiedCache[$cacheKey])) {
            try {
                $pdo = get_db_connection();
                $elig = enforce_active_session_eligibility($pdo, $userId, $role);
                $isActiveInDb = $elig['allowed'];
                if (!$isActiveInDb) {
                    $denialMessage = $elig['message'];
                    if ($instanceId !== '') {
                        revoke_login_instance($instanceId);
                    }
                    log_system_event(
                        $pdo,
                        'session_ineligible_terminated',
                        'auth',
                        'Terminated active session due to eligibility code ' . $elig['code'] . ' (' . $role . ')',
                        $userId
                    );
                }
            } catch (Throwable $e) {
                error_log('[Aapla Sarthi Auth] live user/role/profile status check failed closed: ' . $e->getMessage());
                $isActiveInDb = false;
                $denialMessage = 'Your session could not be verified. Please log in again.';
            }
            if (PHP_SAPI !== 'cli') {
                $verifiedCache[$cacheKey] = $isActiveInDb;
            }
        } else {
            $isActiveInDb = $verifiedCache[$cacheKey];
        }

        if (!$isActiveInDb) {
            unset($_SESSION['auth_user']);
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                regenerate_session_safely();
            }
            if ($denialMessage !== null && $denialMessage !== '') {
                $_SESSION['_auth_revoked_notice'] = $denialMessage;
            }
            return false;
        }

        if ($instanceId !== '') {
            touch_login_instance($instanceId);
        }
        return true;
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

if (!function_exists('auth_user')) {
    /**
     * Alias for current_user(): return the authenticated user's session payload, or null if guest.
     */
    function auth_user(): ?array
    {
        return current_user();
    }
}

if (!function_exists('current_user_id')) {
    /**
     * Return the logged-in user's ID (users.id), or null if not logged in.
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
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
            header('Pragma: no-cache');
        }

        if (function_exists('security_log_event')) {
            $sessUser = $_SESSION['auth_user'] ?? null;
            $sessUid = is_array($sessUser) && is_numeric((string) ($sessUser['id'] ?? '')) ? (int) $sessUser['id'] : null;
            $sessRole = is_array($sessUser) ? strtolower(trim((string) ($sessUser['role'] ?? 'guest'))) : 'guest';
            $eventType = $statusCode === 403 ? 'authorization_access_denied' : 'authentication_required_denied';
            security_log_event(
                $eventType,
                'auth',
                $statusCode === 403 ? 'HIGH' : 'MEDIUM',
                'HTTP ' . $statusCode . ' denial for role=' . ($sessRole !== '' ? $sessRole : 'guest'),
                $sessUid,
                ['status_code' => $statusCode],
                $statusCode === 403
            );
        }

        $acceptsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ($acceptsJson) {
            if (!headers_sent()) {
                http_response_code($statusCode);
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode(['error' => $message], JSON_THROW_ON_ERROR);
            exit;
        }

        if ($redirectPath !== null && $redirectPath !== '' && !headers_sent()) {
            header('Location: ' . $redirectPath, true, 302);
            exit;
        }

        if (!headers_sent()) {
            http_response_code($statusCode);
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
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
            header('Pragma: no-cache');
        }

        if (is_logged_in()) {
            return;
        }

        $configuredLogin = (string) env_value('AUTH_LOGIN_PATH', '');
        $target = $loginRedirectPath ?? ($configuredLogin !== '' ? app_url($configuredLogin) : null);
        $notice = is_string($_SESSION['_auth_revoked_notice'] ?? null) && $_SESSION['_auth_revoked_notice'] !== ''
            ? (string) $_SESSION['_auth_revoked_notice']
            : 'Authentication required. Please log in to continue.';

        deny_unauthorized_access(401, $notice, $target);
    }
}

if (!function_exists('require_role')) {
    /**
     * Protect a page or endpoint so only users with one of the allowed roles may access it.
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
        $user = $_SESSION['auth_user'] ?? null;
        $instanceId = is_array($user) ? (string) ($user['login_instance_id'] ?? '') : '';
        revoke_login_instance($instanceId !== '' ? $instanceId : null);
        unset($_SESSION['auth_user']);
        destroy_session_safely();
    }
}

if (!function_exists('check_account_eligibility')) {
    /**
     * Validate account eligibility against database/schema.sql status columns:
     * - users.status: ENUM('pending','active','inactive','rejected','blocked')
     * - profile approval_status (vendors, distributors, service_providers): ENUM('pending','approved','rejected')
     * - profile activation_status (vendors, distributors, service_providers): ENUM('inactive','active','blocked')
     *
     * @return array{allowed: bool, reason: string}
     */
    function check_account_eligibility(array $accountData): array
    {
        $userStatus = strtolower(trim((string) ($accountData['status'] ?? '')));

        if ($userStatus !== 'active') {
            $reason = match ($userStatus) {
                'pending'  => 'Your account is pending administrator approval.',
                'rejected' => 'Your application was rejected. Please contact Aapla Sarthi support.',
                'blocked'  => 'Your account has been suspended or blocked. Please contact the administrator.',
                'inactive' => 'Your account is currently inactive. Please contact the administrator.',
                default    => 'Your account is not eligible to sign in.',
            };
            return ['allowed' => false, 'reason' => $reason];
        }

        if (array_key_exists('approval_status', $accountData) && $accountData['approval_status'] !== null) {
            $approval = strtolower(trim((string) $accountData['approval_status']));
            if ($approval !== 'approved') {
                $reason = $approval === 'rejected'
                    ? 'Your application was rejected. Please contact Aapla Sarthi support.'
                    : 'Your application is still pending administrator approval.';
                return ['allowed' => false, 'reason' => $reason];
            }
        }

        if (array_key_exists('activation_status', $accountData) && $accountData['activation_status'] !== null) {
            $activation = strtolower(trim((string) $accountData['activation_status']));
            if ($activation !== 'active') {
                $reason = $activation === 'blocked'
                    ? 'Your account has been suspended. Please contact the administrator.'
                    : 'Your account is currently inactive. Please contact the administrator.';
                return ['allowed' => false, 'reason' => $reason];
            }
        }

        return ['allowed' => true, 'reason' => 'Account is active and approved.'];
    }
}

if (!function_exists('resolve_role_profile_for_login')) {
    /**
     * Fetch role-specific profile state and display name for the authenticated user.
     *
     * @return array{found: bool, display_name: string, eligibility_data: array<string, mixed>}
     */
    function resolve_role_profile_for_login(PDO $pdo, int $userId, string $role, string $fallbackLabel): array
    {
        switch ($role) {
            case 'admin':
                return [
                    'found' => true,
                    'display_name' => $fallbackLabel !== '' ? $fallbackLabel : 'Administrator',
                    'eligibility_data' => [],
                ];

            case 'vendor':
                $stmt = $pdo->prepare(
                    'SELECT business_name, approval_status, activation_status
                     FROM vendors
                     WHERE user_id = :user_id
                     LIMIT 1'
                );
                $stmt->execute([':user_id' => $userId]);
                $row = $stmt->fetch();
                if (!$row) {
                    return ['found' => false, 'display_name' => '', 'eligibility_data' => []];
                }
                return [
                    'found' => true,
                    'display_name' => (string) ($row['business_name'] ?? $fallbackLabel),
                    'eligibility_data' => [
                        'approval_status' => $row['approval_status'],
                        'activation_status' => $row['activation_status'],
                    ],
                ];

            case 'distributor':
                $stmt = $pdo->prepare(
                    'SELECT name, approval_status, activation_status
                     FROM distributors
                     WHERE user_id = :user_id
                     LIMIT 1'
                );
                $stmt->execute([':user_id' => $userId]);
                $row = $stmt->fetch();
                if (!$row) {
                    return ['found' => false, 'display_name' => '', 'eligibility_data' => []];
                }
                return [
                    'found' => true,
                    'display_name' => (string) ($row['name'] ?? $fallbackLabel),
                    'eligibility_data' => [
                        'approval_status' => $row['approval_status'],
                        'activation_status' => $row['activation_status'],
                    ],
                ];

            case 'asp':
                $stmt = $pdo->prepare(
                    'SELECT business_name, approval_status, activation_status
                     FROM service_providers
                     WHERE user_id = :user_id
                     LIMIT 1'
                );
                $stmt->execute([':user_id' => $userId]);
                $row = $stmt->fetch();
                if (!$row) {
                    return ['found' => false, 'display_name' => '', 'eligibility_data' => []];
                }
                return [
                    'found' => true,
                    'display_name' => (string) ($row['business_name'] ?? $fallbackLabel),
                    'eligibility_data' => [
                        'approval_status' => $row['approval_status'],
                        'activation_status' => $row['activation_status'],
                    ],
                ];

            case 'member':
                $stmt = $pdo->prepare(
                    'SELECT full_name, status
                     FROM members
                     WHERE user_id = :user_id
                     LIMIT 1'
                );
                $stmt->execute([':user_id' => $userId]);
                $row = $stmt->fetch();
                if (!$row) {
                    return ['found' => false, 'display_name' => '', 'eligibility_data' => []];
                }
                $memberStatus = strtolower(trim((string) ($row['status'] ?? '')));
                $isMemberAllowed = in_array($memberStatus, ['approved', 'active'], true);
                return [
                    'found' => true,
                    'display_name' => (string) ($row['full_name'] ?? $fallbackLabel),
                    'eligibility_data' => [
                        'approval_status' => $isMemberAllowed ? 'approved' : $memberStatus,
                        'activation_status' => $isMemberAllowed ? 'active' : $memberStatus,
                    ],
                ];
        }

        return ['found' => false, 'display_name' => '', 'eligibility_data' => []];
    }
}

if (!function_exists('auth_client_ip')) {
    function auth_client_ip(): string
    {
        if (function_exists('trusted_client_ip')) {
            return trusted_client_ip();
        }
        return substr(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
    }
}

if (!function_exists('auth_client_ip_subnet')) {
    function auth_client_ip_subnet(string $ip): string
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        if (str_contains($ip, ':')) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return '';
            }
            $prefix = substr($packed, 0, 8) . str_repeat("\0", 8);
            $net = @inet_ntop($prefix);
            return is_string($net) ? $net . '/64' : '';
        }
        $parts = explode('.', $ip);
        if (count($parts) === 4) {
            return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
        }
        return '';
    }
}

if (!function_exists('auth_rate_limit_check')) {
    /**
     * Multi-dimensional persistent progressive rate limiter backed by audit_logs.
     *
     * @param array<int, array{bucket: string, max: int, progressive?: bool}> $dimensions
     * @return array{allowed: bool, retry_after: int, reason: string}
     */
    function auth_rate_limit_check(PDO $pdo, string $scope, array $dimensions, int $windowSeconds = 900): array
    {
        $cleanScope = preg_replace('/[^a-z0-9_]/', '', strtolower($scope));
        if ($cleanScope === '') {
            return ['allowed' => true, 'retry_after' => 0, 'reason' => ''];
        }
        $window = max(60, $windowSeconds);
        $hitAction = 'rl_hit_' . $cleanScope;
        $resetAction = 'rl_reset_' . $cleanScope;
        $maxRetry = 0;

        try {
            foreach ($dimensions as $dim) {
                $bucket = mb_substr((string) ($dim['bucket'] ?? ''), 0, 100);
                $max = max(1, (int) ($dim['max'] ?? 5));
                if ($bucket === '') {
                    continue;
                }

                $resetStmt = $pdo->prepare(
                    "SELECT COALESCE(MAX(id), 0) FROM audit_logs
                     WHERE module = 'auth_rate_limit' AND action = ? AND record_id = ?
                       AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)"
                );
                $resetStmt->execute([$resetAction, $bucket, $window]);
                $lastResetId = (int) $resetStmt->fetchColumn();

                $cntStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS cnt, MAX(created_at) AS last_at
                     FROM audit_logs
                     WHERE module = 'auth_rate_limit' AND action = ? AND record_id = ?
                       AND id > ?
                       AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)"
                );
                $cntStmt->execute([$hitAction, $bucket, $lastResetId, $window]);
                $row = $cntStmt->fetch(PDO::FETCH_ASSOC);
                $cnt = (int) ($row['cnt'] ?? 0);
                if ($cnt >= $max && !empty($row['last_at'])) {
                    $progressive = $dim['progressive'] ?? true;
                    $cooldown = $progressive
                        ? min($window, 15 * (1 << min(6, $cnt - $max)))
                        : $window;
                    $lastTs = strtotime((string) $row['last_at']);
                    $remaining = $lastTs !== false ? ($lastTs + $cooldown - time()) : $cooldown;
                    if ($remaining > $maxRetry) {
                        $maxRetry = $remaining;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi RateLimit] Check skipped: ' . $e->getMessage());
            return ['allowed' => true, 'retry_after' => 0, 'reason' => ''];
        }

        if ($maxRetry > 0) {
            return [
                'allowed'     => false,
                'retry_after' => $maxRetry,
                'reason'      => 'Too many attempts. Please wait ' . ($maxRetry >= 60 ? max(1, (int) ceil($maxRetry / 60)) . ' minute(s)' : $maxRetry . ' second(s)') . ' before trying again.',
            ];
        }

        return ['allowed' => true, 'retry_after' => 0, 'reason' => ''];
    }
}

if (!function_exists('auth_rate_limit_hit')) {
    /**
     * Record a failed/throttled attempt across every dimension bucket and prune old rows.
     *
     * @param array<int, string> $buckets
     */
    function auth_rate_limit_hit(PDO $pdo, string $scope, array $buckets, ?int $userId = null): void
    {
        $cleanScope = preg_replace('/[^a-z0-9_]/', '', strtolower($scope));
        if ($cleanScope === '') {
            return;
        }
        $hitAction = mb_substr('rl_hit_' . $cleanScope, 0, 100);
        $ip = auth_client_ip();

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, ip_address, request_method)
                 VALUES (?, ?, 'auth_rate_limit', ?, ?, ?)"
            );
            $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);
            foreach (array_unique($buckets) as $bucket) {
                $b = mb_substr(trim((string) $bucket), 0, 100);
                if ($b === '') {
                    continue;
                }
                $stmt->execute([$userId, $hitAction, $b, $ip !== '' ? $ip : null, $method !== '' ? $method : null]);
            }

            if (random_int(1, 100) === 1) {
                $pdo->exec("DELETE FROM audit_logs WHERE module = 'auth_rate_limit' AND created_at < DATE_SUB(NOW(), INTERVAL 14 DAY) LIMIT 500");
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi RateLimit] Hit log skipped: ' . $e->getMessage());
        }
    }
}

if (!function_exists('auth_rate_limit_reset')) {
    /**
     * Reset specific buckets on successful authentication (keeps broader IP/subnet counters intact against enumeration).
     *
     * @param array<int, string> $buckets
     */
    function auth_rate_limit_reset(PDO $pdo, string $scope, array $buckets, ?int $userId = null): void
    {
        $cleanScope = preg_replace('/[^a-z0-9_]/', '', strtolower($scope));
        if ($cleanScope === '') {
            return;
        }
        $resetAction = mb_substr('rl_reset_' . $cleanScope, 0, 100);
        $ip = auth_client_ip();

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, ip_address, request_method)
                 VALUES (?, ?, 'auth_rate_limit', ?, ?, ?)"
            );
            $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);
            foreach (array_unique($buckets) as $bucket) {
                $b = mb_substr(trim((string) $bucket), 0, 100);
                if ($b === '') {
                    continue;
                }
                $stmt->execute([$userId, $resetAction, $b, $ip !== '' ? $ip : null, $method !== '' ? $method : null]);
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi RateLimit] Reset skipped: ' . $e->getMessage());
        }
    }
}

if (!function_exists('attempt_login')) {
    /**
     * Authenticate a user against database/schema.sql (by email, mobile, or role code).
     *
     * @param string      $identifier   Email address, 10-digit mobile, or role code (e.g., ASV-XXXXXXXX).
     * @param string      $password     Plain-text password submitted by the user.
     * @param string|null $expectedRole Optional role restriction (e.g., 'vendor' on vendor login portal).
     * @return array{success: bool, code: string, message: string, role?: string}
     */
    function attempt_login(string $identifier, string $password, ?string $expectedRole = null): array
    {
        $cleanId = trim($identifier);
        if ($cleanId === '' || $password === '') {
            return [
                'success' => false,
                'code' => 'MISSING_CREDENTIALS',
                'message' => 'Login identifier and password are required.',
            ];
        }

        if ($expectedRole !== null && !is_valid_role($expectedRole)) {
            return [
                'success' => false,
                'code' => 'INVALID_ROLE',
                'message' => 'Invalid login portal role configuration.',
            ];
        }

        try {
            $pdo = get_db_connection();
            $clientIp = auth_client_ip();
            $subnet = auth_client_ip_subnet($clientIp);
            $identHash = substr(hash('sha256', strtolower($cleanId)), 0, 32);
            $identKey = 'ident:' . $identHash;
            $pairBucket = 'pair:' . substr(hash('sha256', strtolower($cleanId) . '|' . $clientIp), 0, 32);
            $ipBucket = $clientIp !== '' ? ('ip:' . substr(hash('sha256', $clientIp), 0, 32)) : '';
            $subnetBucket = $subnet !== '' ? ('sub:' . substr(hash('sha256', $subnet), 0, 32)) : '';

            // 0. Multi-dimensional persistent progressive rate limiting (POT-01 / VULN-02).
            $dims = [
                ['bucket' => $pairBucket, 'max' => 5, 'progressive' => true],
                ['bucket' => $identKey, 'max' => 15, 'progressive' => true],
            ];
            if ($ipBucket !== '') {
                $dims[] = ['bucket' => $ipBucket, 'max' => 20, 'progressive' => true];
            }
            if ($subnetBucket !== '') {
                $dims[] = ['bucket' => $subnetBucket, 'max' => 45, 'progressive' => false];
            }
            $rlCheck = auth_rate_limit_check($pdo, 'login', $dims, 900);
            if (!$rlCheck['allowed']) {
                log_system_event($pdo, 'auth_rate_limited', 'auth', 'Login throttled (' . ($expectedRole ?? 'any') . ') retry_after=' . $rlCheck['retry_after'], null);
                return [
                    'success' => false,
                    'code' => 'RATE_LIMITED',
                    'message' => $rlCheck['reason'],
                ];
            }

            // 1. Lookup by users.email or users.mobile (distinct placeholders for ATTR_EMULATE_PREPARES=false)
            $userStmt = $pdo->prepare(
                'SELECT id, email, mobile, password_hash, status
                 FROM users
                 WHERE LOWER(email) = LOWER(:id_email)
                    OR mobile = :id_mobile
                 LIMIT 1'
            );
            $userStmt->execute([
                ':id_email' => $cleanId,
                ':id_mobile' => $cleanId,
            ]);
            $user = $userStmt->fetch();

            // 2. Fallback lookup by role-specific code (vendor_code / distributor_code / asp_code / member_code)
            if (!$user) {
                $codeUpper = strtoupper($cleanId);
                $codeQueries = [
                    'SELECT u.id, u.email, u.mobile, u.password_hash, u.status
                     FROM vendors v INNER JOIN users u ON u.id = v.user_id
                     WHERE v.vendor_code = :code LIMIT 1',
                    'SELECT u.id, u.email, u.mobile, u.password_hash, u.status
                     FROM distributors d INNER JOIN users u ON u.id = d.user_id
                     WHERE d.distributor_code = :code LIMIT 1',
                    'SELECT u.id, u.email, u.mobile, u.password_hash, u.status
                     FROM service_providers sp INNER JOIN users u ON u.id = sp.user_id
                     WHERE sp.asp_code = :code LIMIT 1',
                    'SELECT u.id, u.email, u.mobile, u.password_hash, u.status
                     FROM members m INNER JOIN users u ON u.id = m.user_id
                     WHERE m.member_code = :code LIMIT 1',
                ];

                foreach ($codeQueries as $sql) {
                    $cStmt = $pdo->prepare($sql);
                    $cStmt->execute([':code' => $codeUpper]);
                    $foundByCode = $cStmt->fetch();
                    if ($foundByCode) {
                        $user = $foundByCode;
                        break;
                    }
                }
            }

            $hitBuckets = array_filter([$pairBucket, $identKey, $ipBucket, $subnetBucket]);
            if (!$user) {
                // Constant-time dummy check to mitigate user enumeration
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
                auth_rate_limit_hit($pdo, 'login', $hitBuckets, null);
                return [
                    'success' => false,
                    'code' => 'INVALID_CREDENTIALS',
                    'message' => 'Invalid login credentials.',
                ];
            }

            $userId = (int) $user['id'];
            $uidBucket = 'uid:' . $userId;
            $uidCheck = auth_rate_limit_check($pdo, 'login', [
                ['bucket' => $uidBucket, 'max' => 15, 'progressive' => true],
            ], 900);
            if (!$uidCheck['allowed']) {
                log_system_event($pdo, 'auth_user_rate_limited', 'auth', 'Per-user threshold reached on login attempt', $userId);
                return [
                    'success' => false,
                    'code' => 'RATE_LIMITED',
                    'message' => $uidCheck['reason'],
                ];
            }

            // 3. Verify password hash
            if (!verify_user_password($password, (string) $user['password_hash'])) {
                log_audit($pdo, 'user_login_failed', 'users', $userId, 'Invalid password attempt.');
                auth_rate_limit_hit($pdo, 'login', array_merge($hitBuckets, [$uidBucket]), $userId);
                return [
                    'success' => false,
                    'code' => 'INVALID_CREDENTIALS',
                    'message' => 'Invalid login credentials.',
                ];
            }

            // 4. Fetch active RBAC roles for this user
            $roleStmt = $pdo->prepare(
                'SELECT r.name
                 FROM user_roles ur
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = :user_id
                   AND r.is_active = 1'
            );
            $roleStmt->execute([':user_id' => $userId]);
            $assignedRoles = array_map(
                static fn ($r): string => strtolower(trim((string) $r)),
                $roleStmt->fetchAll(PDO::FETCH_COLUMN) ?: []
            );

            if ($assignedRoles === []) {
                return [
                    'success' => false,
                    'code' => 'NO_ROLE_ASSIGNED',
                    'message' => 'No active platform role is assigned to this account.',
                ];
            }

            if ($expectedRole !== null) {
                $targetRole = strtolower(trim($expectedRole));
                if (!in_array($targetRole, $assignedRoles, true)) {
                    log_audit($pdo, 'user_login_role_denied', 'users', $userId, 'Attempted portal role: ' . $targetRole);
                    return [
                        'success' => false,
                        'code' => 'ROLE_MISMATCH',
                        'message' => 'This account is not authorised for the ' . (AAPLA_SARTHI_ROLES[$targetRole] ?? $targetRole) . ' portal.',
                    ];
                }
                $resolvedRole = $targetRole;
            } else {
                $priority = ['admin', 'distributor', 'vendor', 'asp', 'member'];
                $resolvedRole = $assignedRoles[0];
                foreach ($priority as $candidate) {
                    if (in_array($candidate, $assignedRoles, true)) {
                        $resolvedRole = $candidate;
                        break;
                    }
                }
            }

            // 5. Check users.status + role-specific profile eligibility
            $fallbackLabel = (string) ($user['email'] ?? $user['mobile'] ?? ('User #' . $userId));
            $profile = resolve_role_profile_for_login($pdo, $userId, $resolvedRole, $fallbackLabel);

            if (!$profile['found']) {
                log_system_event($pdo, 'auth_missing_profile', 'auth', 'Authenticated user lacks profile for role ' . $resolvedRole, $userId);
                return [
                    'success' => false,
                    'code' => 'PROFILE_MISSING',
                    'message' => 'Role profile record not found. Please contact the administrator.',
                ];
            }

            $eligibility = check_account_eligibility(array_merge(
                ['status' => $user['status']],
                $profile['eligibility_data']
            ));

            if (!$eligibility['allowed']) {
                log_audit($pdo, 'user_login_blocked', 'users', $userId, $eligibility['reason']);
                return [
                    'success' => false,
                    'code' => 'ACCOUNT_INELIGIBLE',
                    'message' => $eligibility['reason'],
                ];
            }

            // 6. Establish secure session & log successful login
            establish_authenticated_session([
                'id' => $userId,
                'role' => $resolvedRole,
                'display_name' => $profile['display_name'],
                'status' => 'active',
            ]);

            log_audit($pdo, 'user_login_success', 'users', $userId, 'Authenticated as ' . $resolvedRole);
            auth_rate_limit_reset($pdo, 'login', [$pairBucket, $identKey, $uidBucket], $userId);

            return [
                'success' => true,
                'code' => 'LOGIN_SUCCESS',
                'message' => 'Login successful.',
                'role' => $resolvedRole,
            ];
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] attempt_login error: ' . $e->getMessage());
            return [
                'success' => false,
                'code' => 'AUTH_SERVICE_ERROR',
                'message' => 'Authentication service is temporarily unavailable. Please try again later.',
            ];
        }
    }
}

if (!function_exists('log_audit')) {
    /**
     * Persist an immutable audit entry into audit_logs (database/schema.sql).
     * Never throws so audit logging cannot break calling business transactions.
     */
    function log_audit(
        PDO $pdo,
        string $action,
        string $entityTable,
        int|string|null $entityId = null,
        ?string $details = null
    ): bool {
        $cleanAction = trim($action);
        $cleanModule = trim($entityTable);
        if ($cleanAction === '' || $cleanModule === '') {
            return false;
        }

        try {
            $actorRaw = current_user_id();
            $actorId = ($actorRaw !== null && is_numeric((string) $actorRaw) && (int) $actorRaw > 0)
                ? (int) $actorRaw
                : null;

            $recordId = $entityId !== null ? mb_substr((string) $entityId, 0, 100) : null;
            $newValuesJson = ($details !== null && trim($details) !== '')
                ? json_encode(['details' => $details], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : null;

            $ipAddress = auth_client_ip();
            $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
            $requestMethod = substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10);

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs
                   (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
                 VALUES
                   (:user_id, :action, :module, :record_id, NULL, :new_values, :ip_address, :user_agent, :request_method)'
            );

            return $stmt->execute([
                ':user_id' => $actorId,
                ':action' => mb_substr($cleanAction, 0, 100),
                ':module' => mb_substr($cleanModule, 0, 100),
                ':record_id' => $recordId,
                ':new_values' => $newValuesJson,
                ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
                ':user_agent' => $userAgent !== '' ? $userAgent : null,
                ':request_method' => $requestMethod !== '' ? $requestMethod : null,
            ]);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[Aapla Sarthi Audit Fallback] action=%s entity=%s id=%s error=%s',
                $cleanAction,
                $cleanModule,
                (string) ($entityId ?? 'null'),
                $e->getMessage()
            ));
            return false;
        }
    }
}

if (!function_exists('security_correlation_id')) {
    /**
     * Per-request correlation ID for linking audit logs, system events, and security alerts.
     */
    function security_correlation_id(): string
    {
        static $cid = null;
        if ($cid === null) {
            try {
                $cid = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $cid = substr(hash('sha256', uniqid('', true)), 0, 16);
            }
        }
        return $cid;
    }
}

if (!function_exists('security_maybe_send_alert')) {
    /**
     * Dispatch threshold-gated non-sensitive security alert emails via configured SMTP.
     */
    function security_maybe_send_alert(
        PDO $pdo,
        string $eventType,
        string $module,
        string $severity,
        string $cid
    ): void {
        $to = trim((string) env_value('SECURITY_ALERT_EMAIL', (string) env_value('MAIL_ADMIN_ADDRESS', '')));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $threshold = max(1, (int) env_value('SECURITY_ALERT_THRESHOLD', 5));
        try {
            $recentAlerts = $pdo->prepare(
                "SELECT COUNT(*) FROM system_logs
                 WHERE module = 'security_alert' AND action = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $recentAlerts->execute([mb_substr('alert_' . $eventType, 0, 100)]);
            if ((int) $recentAlerts->fetchColumn() > 0) {
                return;
            }

            $hitCnt = $pdo->prepare(
                "SELECT COUNT(*) FROM system_logs
                 WHERE action = ? AND module = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $hitCnt->execute([mb_substr($eventType, 0, 100), mb_substr($module, 0, 100)]);
            if ((int) $hitCnt->fetchColumn() < $threshold) {
                return;
            }

            $pdo->prepare(
                "INSERT INTO system_logs (user_id, action, description, module, ip_address)
                 VALUES (NULL, ?, ?, 'security_alert', ?)"
            )->execute([
                mb_substr('alert_' . $eventType, 0, 100),
                "cid={$cid} severity={$severity} threshold={$threshold} reached in 15m",
                auth_client_ip() ?: null,
            ]);

            if (!function_exists('send_logged_email')) {
                $notifLib = dirname(__DIR__) . '/modules/notifications/includes/notifications_lib.php';
                if (is_file($notifLib)) {
                    require_once $notifLib;
                }
            }

            if (function_exists('send_logged_email')) {
                send_logged_email(
                    $pdo,
                    $to,
                    'Security Team',
                    "[Aapla Sarthi Security Alert][{$severity}] {$eventType}",
                    "Security monitoring threshold reached.\nEvent: {$eventType}\nModule: {$module}\nSeverity: {$severity}\nCorrelation ID: {$cid}\nTimestamp: " . gmdate('c') . "\nInspect Admin -> System Logs for redacted details.",
                    'security_alert',
                    null
                );
            }
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi SecurityAlert] Alert dispatch skipped: ' . $e->getMessage());
        }
    }
}

if (!function_exists('security_log_event')) {
    /**
     * Central structured security-event logger routing into system_logs (MON-01..MON-05).
     * Never throws, never logs passwords/tokens/CSRF secrets/payment secrets.
     *
     * @param array<string, scalar|null> $meta
     */
    function security_log_event(
        string $eventType,
        string $module,
        string $severity,
        string $outcomeDesc,
        ?int $userId = null,
        array $meta = [],
        bool $allowAlert = false
    ): bool {
        $cid = security_correlation_id();
        $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? PHP_SAPI), 0, 10);
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $route = $rawUri !== '' ? substr((string) strtok($rawUri, '?'), 0, 180) : PHP_SAPI;
        $ip = auth_client_ip();

        $sessUser = $_SESSION['auth_user'] ?? null;
        if ($userId === null && is_array($sessUser) && is_numeric((string) ($sessUser['id'] ?? ''))) {
            $userId = (int) $sessUser['id'];
        }
        $role = is_array($sessUser) ? strtolower(trim((string) ($sessUser['role'] ?? 'guest'))) : 'guest';

        $safeMetaParts = [];
        foreach ($meta as $k => $v) {
            $key = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) $k);
            if ($key === '' || preg_match('/password|secret|token|otp|signature|cookie|authorization/i', $key) === 1) {
                continue;
            }
            $safeMetaParts[] = $key . '=' . mb_substr(str_replace(["\r", "\n"], ' ', (string) ($v ?? '')), 0, 120);
        }

        $desc = sprintf(
            '[sev=%s][cid=%s][route=%s %s][role=%s] %s%s',
            strtoupper(preg_replace('/[^a-zA-Z0-9_]/', '', $severity) ?: 'INFO'),
            $cid,
            $method,
            $route,
            $role !== '' ? $role : 'guest',
            str_replace(["\r", "\n"], ' ', $outcomeDesc),
            $safeMetaParts !== [] ? (' | ' . implode('; ', $safeMetaParts)) : ''
        );

        try {
            $pdo = get_db_connection();
            $ok = log_system_event($pdo, $eventType, $module, $desc, $userId);
            if ($ok && $allowAlert) {
                security_maybe_send_alert($pdo, $eventType, $module, strtoupper($severity), $cid);
            }
            return $ok;
        } catch (Throwable $e) {
            error_log("[Aapla Sarthi SecurityLog][{$module}][{$eventType}][ip={$ip}] {$desc}");
            return false;
        }
    }
}

if (!function_exists('log_system_event')) {
    /**
     * Persist an application or error event into system_logs (database/schema.sql).
     * Never throws so logging cannot break calling workflows.
     */
    function log_system_event(
        PDO $pdo,
        string $action,
        string $module,
        ?string $description = null,
        ?int $userId = null
    ): bool {
        $cleanAction = trim($action);
        $cleanModule = trim($module);
        if ($cleanAction === '' || $cleanModule === '') {
            return false;
        }

        try {
            $actor = $userId;
            if ($actor === null) {
                $raw = current_user_id();
                $actor = ($raw !== null && is_numeric((string) $raw) && (int) $raw > 0) ? (int) $raw : null;
            }
            $ipAddress = auth_client_ip();

            $stmt = $pdo->prepare(
                'INSERT INTO system_logs (user_id, action, description, module, ip_address)
                 VALUES (:user_id, :action, :description, :module, :ip_address)'
            );
            return $stmt->execute([
                ':user_id'     => $actor,
                ':action'      => mb_substr($cleanAction, 0, 100),
                ':description' => $description !== null ? mb_substr($description, 0, 4000) : null,
                ':module'      => mb_substr($cleanModule, 0, 100),
                ':ip_address'  => $ipAddress !== '' ? $ipAddress : null,
            ]);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi SystemLog Fallback] ' . $cleanModule . '/' . $cleanAction . ': ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('create_password_reset_token')) {
    /**
     * Issue a single-use SHA-256 hashed token in password_resets ('password_reset' or 'activation').
     * Invalidates any previous unused tokens of the same purpose for the user.
     */
    function create_password_reset_token(
        PDO $pdo,
        int $userId,
        int $ttlSeconds = 3600,
        string $purpose = 'password_reset'
    ): string {
        $ttl = max(300, min(604800, $ttlSeconds));
        $cleanPurpose = in_array($purpose, ['password_reset', 'activation'], true) ? $purpose : 'password_reset';
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = :uid AND purpose = :purpose AND used_at IS NULL')
            ->execute([':uid' => $userId, ':purpose' => $cleanPurpose]);

        $pdo->prepare(
            'INSERT INTO password_resets (user_id, purpose, token_hash, expires_at)
             VALUES (:uid, :purpose, :hash, :exp)'
        )->execute([
            ':uid'     => $userId,
            ':purpose' => $cleanPurpose,
            ':hash'    => $tokenHash,
            ':exp'     => $expiresAt,
        ]);

        return $rawToken;
    }
}

if (!function_exists('verify_password_reset_token')) {
    /**
     * Validate a raw password reset token against password_resets without consuming it.
     *
     * @return array<string, mixed>|null Matching reset + user row if valid and unexpired.
     */
    function verify_password_reset_token(PDO $pdo, string $rawToken): ?array
    {
        $clean = trim($rawToken);
        if (!preg_match('/^[a-f0-9]{64}$/i', $clean)) {
            if (function_exists('security_log_event')) {
                security_log_event('invalid_reset_token_format', 'auth', 'MEDIUM', 'Malformed password reset token rejected', null);
            }
            return null;
        }

        $tokenHash = hash('sha256', strtolower($clean));
        $stmt = $pdo->prepare(
            'SELECT pr.id AS reset_id, pr.user_id, pr.purpose, pr.expires_at, u.email, u.mobile, u.status
             FROM password_resets pr
             INNER JOIN users u ON u.id = pr.user_id
             WHERE pr.token_hash = :hash
               AND pr.used_at IS NULL
               AND pr.expires_at > NOW()
             LIMIT 1'
        );
        $stmt->execute([':hash' => $tokenHash]);
        $found = $stmt->fetch() ?: null;
        if ($found === null && function_exists('security_log_event')) {
            security_log_event('invalid_or_expired_reset_token', 'auth', 'MEDIUM', 'Invalid or expired password reset token checked', null);
        }
        return $found;
    }
}

if (!function_exists('consume_password_reset_token')) {
    /**
     * Consume a valid password reset token atomically and update the user's password hash.
     *
     * @return array{success: bool, error?: string, user_id?: int}
     */
    function consume_password_reset_token(PDO $pdo, string $rawToken, string $newPassword): array
    {
        $clean = trim($rawToken);
        if (!preg_match('/^[a-f0-9]{64}$/i', $clean)) {
            return ['success' => false, 'error' => 'Invalid or malformed password reset token.'];
        }
        if (strlen($newPassword) < 8) {
            return ['success' => false, 'error' => 'Password must be at least 8 characters long.'];
        }

        $tokenHash = hash('sha256', strtolower($clean));

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT pr.id AS reset_id, pr.user_id, pr.purpose, pr.expires_at, pr.used_at, u.status
                 FROM password_resets pr
                 INNER JOIN users u ON u.id = pr.user_id
                 WHERE pr.token_hash = :hash
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute([':hash' => $tokenHash]);
            $row = $stmt->fetch();

            if (!$row || $row['used_at'] !== null || strtotime((string) $row['expires_at']) <= time()) {
                $pdo->rollBack();
                if (function_exists('security_log_event')) {
                    security_log_event(
                        'expired_or_reused_reset_token',
                        'auth',
                        'MEDIUM',
                        'Expired, used, or unknown password reset token rejected on consume',
                        $row ? (int) $row['user_id'] : null
                    );
                }
                return ['success' => false, 'error' => 'This password reset link has expired or has already been used.'];
            }

            if (in_array((string) $row['status'], ['blocked', 'rejected'], true)) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'This account is blocked or rejected and cannot reset its password.'];
            }

            $userId = (int) $row['user_id'];
            $purpose = (string) ($row['purpose'] ?? 'password_reset');
            $newHash = hash_user_password($newPassword);

            if ($purpose === 'activation' && (string) $row['status'] === 'pending') {
                $pdo->prepare("UPDATE users SET password_hash = :hash, status = 'active' WHERE id = :uid")
                    ->execute([':hash' => $newHash, ':uid' => $userId]);
            } else {
                $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :uid')
                    ->execute([':hash' => $newHash, ':uid' => $userId]);
            }

            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = :uid AND used_at IS NULL')
                ->execute([':uid' => $userId]);

            revoke_all_user_login_instances($userId, null, $pdo);

            $auditAction = $purpose === 'activation' ? 'account_activated' : 'password_reset_completed';
            $auditDetail = $purpose === 'activation' ? 'Password set via activation token' : 'Password updated via reset token';
            log_audit($pdo, $auditAction, 'users', $userId, $auditDetail);
            $pdo->commit();

            return ['success' => true, 'user_id' => $userId, 'purpose' => $purpose];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[Aapla Sarthi Auth] consume_password_reset_token error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to reset password right now. Please try again.'];
        }
    }
}