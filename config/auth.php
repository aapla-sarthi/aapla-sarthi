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

if (!function_exists('get_user_roles')) {
    /**
     * Resolve a user's assigned active roles from the normalized RBAC tables.
     *
     * @return array<int, string>
     */
    function get_user_roles(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            'SELECT r.name
             FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = ? AND r.is_active = TRUE
             ORDER BY r.name'
        );
        $stmt->execute([$userId]);
        return array_map(
            static fn (array $row): string => strtolower((string) $row['name']),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}

if (!function_exists('is_super_admin')) {
    function is_super_admin(?PDO $pdo = null): bool
    {
        $role = current_user_role();
        if ($role === 'super_admin') {
            return true;
        }

        $userId = current_user_id();
        if ($userId === null) {
            return false;
        }

        try {
            $pdo ??= get_db_connection();
            return in_array('super_admin', get_user_roles($pdo, (int) $userId), true);
        } catch (Throwable) {
            return false;
        }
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
        $status = strtolower((string) ($accountData['status'] ?? ''));
        if ($status === 'active') {
            return ['allowed' => true, 'reason' => 'Account is active.'];
        }

        return [
            'allowed' => false,
            'reason' => match ($status) {
                'pending' => 'Account is pending activation.',
                'inactive' => 'Account is inactive.',
                'rejected' => 'Account has been rejected.',
                'blocked' => 'Account is blocked.',
                default => 'Account status is not eligible.',
            },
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

        try {
            $pdo = get_db_connection();
            $normalized = strtolower(trim($identifier));
            $stmt = $pdo->prepare(
                'SELECT u.*
                 FROM users u
                 LEFT JOIN user_roles ur ON ur.user_id = u.id
                 LEFT JOIN roles r ON r.id = ur.role_id AND r.is_active = TRUE
                 WHERE u.email = ? OR u.mobile = ?
                 ORDER BY u.id
                 LIMIT 1'
            );
            $stmt->execute([$normalized, trim($identifier)]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($user)) {
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
                return [
                    'success' => false,
                    'code' => 'INVALID_CREDENTIALS',
                    'message' => 'Invalid login credentials.',
                ];
            }

            $lockedUntil = !empty($user['locked_until']) ? strtotime((string) $user['locked_until']) : false;
            if ($lockedUntil !== false && $lockedUntil > time()) {
                return [
                    'success' => false,
                    'code' => 'ACCOUNT_LOCKED',
                    'message' => 'Too many failed login attempts. Try again later.',
                ];
            }

            if (!password_verify($password, (string) ($user['password_hash'] ?? ''))) {
                $failedLogins = ((int) ($user['failed_logins'] ?? 0)) + 1;
                $lockedUntilValue = null;
                if ($failedLogins >= 5) {
                    $failedLogins = 0;
                    $lockedUntilValue = date('Y-m-d H:i:s', time() + 1800);
                }
                $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$failedLogins, $lockedUntilValue, (int) $user['id']]);

                return [
                    'success' => false,
                    'code' => 'INVALID_CREDENTIALS',
                    'message' => 'Invalid login credentials.',
                ];
            }

            $roles = get_user_roles($pdo, (int) $user['id']);
            $eligibility = check_account_eligibility($user);
            if (!$eligibility['allowed']) {
                return [
                    'success' => false,
                    'code' => 'ACCOUNT_NOT_ACTIVE',
                    'message' => $eligibility['reason'],
                ];
            }
            if ($roles === []) {
                return [
                    'success' => false,
                    'code' => 'NO_ROLE_ASSIGNED',
                    'message' => 'No active role is assigned to this account.',
                ];
            }

            $pdo->prepare(
                'UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?'
            )->execute([(int) $user['id']]);

            $role = in_array('super_admin', $roles, true)
                ? 'super_admin'
                : $roles[0];
            $displayName = trim((string) ($user['email'] ?? $user['mobile'] ?? ''));
            establish_authenticated_session([
                'id' => (int) $user['id'],
                'role' => $role,
                'display_name' => $displayName,
                'status' => (string) $user['status'],
            ]);

            return [
                'success' => true,
                'code' => 'LOGIN_SUCCESS',
                'message' => 'Login successful.',
            ];
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Auth] Login failed safely.');
            return [
                'success' => false,
                'code' => 'AUTH_UNAVAILABLE',
                'message' => 'Authentication is temporarily unavailable.',
            ];
        }
    }
}

if (!function_exists('create_notification')) {
    function create_notification(
        PDO $pdo,
        ?int $userId,
        string $title,
        string $message,
        string $notificationType = 'general',
        ?string $expiresAt = null
    ): bool {
        $title = trim($title);
        $message = trim($message);
        $notificationType = trim($notificationType);
        if ($title === '' || $message === '' || $notificationType === '') {
            return false;
        }

        if ($expiresAt === null) {
            $expiresAt = date('Y-m-d H:i:s', time() + 7776000);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO notifications
             (user_id, title, message, notification_type, is_read, expires_at)
             VALUES (?, ?, ?, ?, FALSE, ?)'
        );
        $stmt->execute([$userId, $title, $message, $notificationType, $expiresAt]);
        return true;
    }
}

if (!function_exists('get_user_notifications')) {
    function get_user_notifications(PDO $pdo, int $userId, int $limit = 50, bool $unreadOnly = false): array
    {
        $limit = max(1, min($limit, 200));
        $sql = 'SELECT id, title, message, notification_type, is_read, created_at, read_at
                FROM notifications
                WHERE user_id = ? AND expires_at > NOW()';
        if ($unreadOnly) {
            $sql .= ' AND is_read = FALSE';
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('mark_notification_read')) {
    function mark_notification_read(PDO $pdo, int $userId, int $notificationId): bool
    {
        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = TRUE, read_at = COALESCE(read_at, NOW())
             WHERE id = ? AND user_id = ? AND expires_at > NOW()'
        );
        $stmt->execute([$notificationId, $userId]);
        return $stmt->rowCount() > 0;
    }
}

if (!function_exists('mark_all_notifications_read')) {
    function mark_all_notifications_read(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = TRUE, read_at = COALESCE(read_at, NOW())
             WHERE user_id = ? AND is_read = FALSE AND expires_at > NOW()'
        );
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }
}

if (!function_exists('log_email_delivery')) {
    function log_email_delivery(
        PDO $pdo,
        string $recipientEmail,
        string $subject,
        string $emailType,
        string $deliveryStatus,
        ?string $errorMessage = null,
        ?int $relatedUserId = null,
        ?string $sentAt = null
    ): bool {
        $recipientEmail = trim($recipientEmail);
        $subject = trim($subject);
        $emailType = trim($emailType);
        $deliveryStatus = strtolower(trim($deliveryStatus));
        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)
            || $subject === ''
            || $emailType === ''
            || !in_array($deliveryStatus, ['sent', 'failed'], true)) {
            return false;
        }

        $safeError = null;
        if ($errorMessage !== null) {
            $safeError = preg_replace(
                '/(?i)(password|token|secret|smtp_[a-z]+|authorization)\s*[=:]\s*[^\s;,]+/',
                '$1=[REDACTED]',
                trim($errorMessage)
            ) ?? trim($errorMessage);
            $safeError = substr($safeError, 0, 4000);
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO email_logs
                 (recipient_email, subject, email_type, delivery_status, error_message,
                  related_user_id, sent_at, created_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 180 DAY))'
            );
            $stmt->execute([
                $recipientEmail,
                $subject,
                $emailType,
                $deliveryStatus,
                $safeError,
                $relatedUserId,
                $sentAt,
            ]);
            return true;
        } catch (Throwable) {
            error_log('[Aapla Sarthi Email] Delivery result could not be recorded safely.');
            return false;
        }
    }
}

if (!function_exists('log_system_event')) {
    function log_system_event(
        PDO $pdo,
        string $logLevel,
        string $message,
        string $source,
        ?array $context = null
    ): bool {
        $logLevel = strtoupper(trim($logLevel));
        $message = trim($message);
        $source = trim($source);
        if (!in_array($logLevel, ['INFO', 'WARNING', 'ERROR', 'CRITICAL'], true)
            || $message === ''
            || $source === '') {
            return false;
        }

        $contextJson = null;
        if ($context !== null) {
            $safeContext = [];
            foreach ($context as $key => $value) {
                $keyName = strtolower((string) $key);
                if (preg_match('/(password|token|secret|credential|authorization|session)/i', $keyName)) {
                    continue;
                }
                if (is_scalar($value) || $value === null) {
                    $safeContext[$keyName] = is_string($value) ? substr($value, 0, 1000) : $value;
                }
            }
            $contextJson = $safeContext === [] ? null : json_encode($safeContext, JSON_UNESCAPED_UNICODE);
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO system_logs
                 (log_level, message, source, context, created_at, expires_at)
                 VALUES (?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY))'
            );
            $stmt->execute([$logLevel, substr($message, 0, 2000), substr($source, 0, 255), $contextJson]);
            return true;
        } catch (Throwable) {
            error_log('[Aapla Sarthi System] System event could not be recorded safely.');
            return false;
        }
    }
}

if (!function_exists('purge_expired_logs')) {
    /**
     * Super-admin-only bounded cleanup for application log retention.
     * Backup file deletion and recovery-sensitive backup metadata are intentionally excluded.
     *
     * @return array<string, int>
     */
    function purge_expired_logs(PDO $pdo, int $batchSize = 500): array
    {
        if (!is_super_admin($pdo)) {
            throw new RuntimeException('Super administrator authorization required.');
        }

        $batchSize = max(1, min($batchSize, 5000));
        $counts = [];

        $queries = [
            'notifications' => 'DELETE FROM notifications
                               WHERE expires_at < NOW()
                               ORDER BY expires_at LIMIT ' . $batchSize,
            'email_logs' => 'DELETE FROM email_logs
                             WHERE expires_at < NOW()
                             ORDER BY expires_at LIMIT ' . $batchSize,
            'system_logs' => 'DELETE FROM system_logs
                              WHERE expires_at < NOW()
                              ORDER BY expires_at LIMIT ' . $batchSize,
            'audit_logs' => 'DELETE FROM audit_logs
                             WHERE created_at < DATE_SUB(NOW(), INTERVAL 365 DAY)
                             ORDER BY created_at LIMIT ' . $batchSize,
        ];

        foreach ($queries as $table => $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute();
            $counts[$table] = $stmt->rowCount();
        }

        return $counts;
    }
}

if (!function_exists('log_audit')) {
    function log_audit(
        PDO $pdo,
        string $action,
        string $entityTable,
        int|string|null $entityId = null,
        ?string $details = null
    ): bool {
        if (trim($action) === '' || trim($entityTable) === '') {
            return false;
        }

        $redactedDetails = $details;
        if ($redactedDetails !== null) {
            $redactedDetails = preg_replace(
                '/(?i)(password|token|secret|authorization|session[_ -]?id)\s*[=:]\s*[^\s;,]+/',
                '$1=[REDACTED]',
                $redactedDetails
            ) ?? $redactedDetails;
        }

        $payload = $redactedDetails !== null
            ? json_encode(['note' => $redactedDetails], JSON_UNESCAPED_UNICODE)
            : null;

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs
                 (user_id, action, module, record_id, new_values, ip_address, user_agent, request_method)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                current_user_id() !== null ? (int) current_user_id() : null,
                trim($action),
                trim($entityTable),
                $entityId === null ? null : (string) $entityId,
                $payload,
                isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
                isset($_SERVER['REQUEST_METHOD']) ? substr((string) $_SERVER['REQUEST_METHOD'], 0, 10) : null,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Audit] Failed to write audit record safely.');
            return false;
        }
    }
}