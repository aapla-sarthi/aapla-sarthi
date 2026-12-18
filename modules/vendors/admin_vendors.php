<?php
declare(strict_types=1);

/**
 * Team F — Member 4: Administrative Vendor Management & Credential Issuance
 * File: modules/vendors/admin_vendors.php
 *
 * Implements:
 * - Restricted Admin workspace secured via config/auth.php (require_role(['admin']))
 *   plus active DB admin-role verification.
 * - Live MySQL applicant listing with search and status filters
 *   (pending, approved, rejected, suspended) using portable LIKE escaping (ESCAPE '|').
 * - Administrative state transitions: Approve, Reject, Suspend, Activate
 *   enforced via PDO transactions + row locking (FOR UPDATE), CSRF validation,
 *   and Post-Redirect-Get (PRG) pattern.
 * - On Approve: cryptographically safe unique Vendor ID generation (ASV-XXXXXXXX),
 *   secure credential provisioning in users/user_roles via hash_user_password(),
 *   Member 3 confirmation mailer hook (vendor_mailer.php), and immutable audit logging.
 * - Responsive desktop & mobile UI using shared includes/header.php & footer.php
 *   (with Bootstrap 5 fallback when Team A layout files are not yet present).
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
if (is_file(dirname(__DIR__) . '/notifications/includes/notifications_lib.php')) {
    require_once dirname(__DIR__) . '/notifications/includes/notifications_lib.php';
}
require_once __DIR__ . '/../../config/mail.php';

$configuredLogin = (string) env_value('AUTH_LOGIN_PATH', '');
$loginTarget = $configuredLogin !== '' ? app_url($configuredLogin) : null;
require_role(['admin'], $loginTarget);

$adminUserId = current_user_id();
if ($adminUserId === null || !is_numeric((string) $adminUserId) || (int) $adminUserId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated administrator session.', $loginTarget);
}
$adminUserId = (int) $adminUserId;

try {
    $pdo = get_db_connection();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($e->getMessage());
}

// Verify the authenticated session user is an active Admin in MySQL RBAC tables.
$adminCheckStmt = $pdo->prepare(
    'SELECT u.id, u.email, u.mobile, u.status
     FROM users u
     INNER JOIN user_roles ur ON ur.user_id = u.id
     INNER JOIN roles r ON r.id = ur.role_id
     WHERE u.id = :user_id
       AND u.status = "active"
       AND r.name = "admin"
       AND r.is_active = 1
     LIMIT 1'
);
$adminCheckStmt->execute([':user_id' => $adminUserId]);
$adminAccount = $adminCheckStmt->fetch();

if (!$adminAccount) {
    deny_unauthorized_access(403, 'Access denied. Active Administrator privileges are required.');
}

// ---------------------------------------------------------------------------
// Constants & Helper Functions
// ---------------------------------------------------------------------------
const ADMIN_VENDORS_PAGE_SIZE = 15;
const ADMIN_VENDORS_ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'suspended'];
const ADMIN_VENDORS_ALLOWED_ACTIONS = ['approve', 'reject', 'suspend', 'activate'];

/**
 * Resolve a unified display status key from vendors.approval_status + activation_status.
 *
 * @return array{key: string, label: string, badge_class: string}
 */
function resolve_vendor_display_status(array $vendor): array
{
    $approval = (string) ($vendor['approval_status'] ?? 'pending');
    $activation = (string) ($vendor['activation_status'] ?? 'inactive');

    if ($approval === 'pending') {
        return ['key' => 'pending', 'label' => 'Pending', 'badge_class' => 'badge-status-pending'];
    }
    if ($approval === 'rejected') {
        return ['key' => 'rejected', 'label' => 'Rejected', 'badge_class' => 'badge-status-rejected'];
    }
    if ($approval === 'approved' && $activation === 'active') {
        return ['key' => 'approved', 'label' => 'Approved (Active)', 'badge_class' => 'badge-status-approved'];
    }
    if ($approval === 'approved' && $activation === 'blocked') {
        return ['key' => 'suspended', 'label' => 'Suspended', 'badge_class' => 'badge-status-suspended'];
    }
    return ['key' => 'suspended', 'label' => 'Approved (Inactive)', 'badge_class' => 'badge-status-suspended'];
}

/**
 * Determine which admin actions are valid for a vendor's current state.
 *
 * @return array<int, string>
 */
function allowed_vendor_actions(array $vendor): array
{
    $approval = (string) ($vendor['approval_status'] ?? 'pending');
    $activation = (string) ($vendor['activation_status'] ?? 'inactive');

    if ($approval === 'pending') {
        return ['approve', 'reject'];
    }
    if ($approval === 'rejected') {
        return ['approve'];
    }
    if ($approval === 'approved' && $activation === 'active') {
        return ['suspend'];
    }
    if ($approval === 'approved' && in_array($activation, ['blocked', 'inactive'], true)) {
        return ['activate'];
    }
    return [];
}

/**
 * Escape LIKE wildcards safely using '|' so queries work regardless of
 * MySQL NO_BACKSLASH_ESCAPES SQL mode.
 */
function escape_like_term(string $term): string
{
    return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $term);
}

/**
 * Generate a cryptographically safe, unique Vendor ID (ASV-XXXXXXXX).
 * Uses unambiguous Crockford-style characters via random_int() CSPRNG.
 */
function generate_unique_vendor_code(PDO $pdo): string
{
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $maxIdx = strlen($alphabet) - 1;
    $checkStmt = $pdo->prepare('SELECT 1 FROM vendors WHERE vendor_code = :code LIMIT 1');

    for ($attempt = 0; $attempt < 25; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 8; $i++) {
            $suffix .= $alphabet[random_int(0, $maxIdx)];
        }
        $candidate = 'ASV-' . $suffix;

        $checkStmt->execute([':code' => $candidate]);
        if ($checkStmt->fetchColumn() === false) {
            return $candidate;
        }
    }

    throw new RuntimeException('Unable to generate a unique Vendor ID. Please retry.');
}

/**
 * Generate a cryptographically strong temporary password for newly approved vendors.
 */
function generate_vendor_temp_password(int $length = 12): string
{
    $length = max(10, $length);
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '@#$%!&*';
    $all = $upper . $lower . $digits . $symbols;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];

    $allMax = strlen($all) - 1;
    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, $allMax)];
    }

    // Fisher-Yates shuffle using CSPRNG
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

/**
 * Ensure the 'vendor' role exists in roles and return its primary key ID.
 */
function ensure_vendor_role_id(PDO $pdo): int
{
    $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = "vendor" LIMIT 1');
    $stmt->execute();
    $roleId = $stmt->fetchColumn();
    if ($roleId !== false) {
        return (int) $roleId;
    }

    $insert = $pdo->prepare(
        'INSERT INTO roles (name, display_name, is_active) VALUES ("vendor", "Authorised Vendor", 1)'
    );
    $insert->execute();
    return (int) $pdo->lastInsertId();
}

/**
 * Check whether an optional legacy table exists in the current database.
 */
function db_table_exists(PDO $pdo, string $tableName): bool
{
    static $cache = [];
    if (array_key_exists($tableName, $cache)) {
        return $cache[$tableName];
    }

    $stmt = $pdo->prepare(
        'SELECT 1
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table_name
         LIMIT 1'
    );
    $stmt->execute([':table_name' => $tableName]);
    $exists = $stmt->fetchColumn() !== false;
    $cache[$tableName] = $exists;
    return $exists;
}

/**
 * Commit an immutable audit entry into audit_logs (database/schema.sql),
 * invoke config/auth.php log_audit(), and also record into admin_activity_logs
 * if that table exists in the connected database.
 */
function record_vendor_admin_audit(
    PDO $pdo,
    int $adminUserId,
    string $action,
    int $vendorId,
    array $previousValues,
    array $newValues,
    string $summary
): void {
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $requestMethod = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

    $auditStmt = $pdo->prepare(
        'INSERT INTO audit_logs
           (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
         VALUES
           (:user_id, :action, "vendors", :record_id, :previous_values, :new_values, :ip_address, :user_agent, :request_method)'
    );
    $auditStmt->execute([
        ':user_id' => $adminUserId,
        ':action' => $action,
        ':record_id' => (string) $vendorId,
        ':previous_values' => json_encode($previousValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':new_values' => json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
        ':user_agent' => $userAgent !== '' ? $userAgent : null,
        ':request_method' => $requestMethod !== '' ? $requestMethod : null,
    ]);

    if (db_table_exists($pdo, 'admin_activity_logs')) {
        $legacyStmt = $pdo->prepare(
            'INSERT INTO admin_activity_logs (admin_user_id, action, entity_type, entity_id, details, ip_address)
             VALUES (:admin_user_id, :action, "vendors", :entity_id, :details, :ip_address)'
        );
        $legacyStmt->execute([
            ':admin_user_id' => $adminUserId,
            ':action' => $action,
            ':entity_id' => (string) $vendorId,
            ':details' => mb_substr($summary, 0, 1000),
            ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
        ]);
    }

    log_audit($pdo, $action, 'vendors', $vendorId, $summary);
}

/**
 * Invoke Member 3's confirmation/status mailer (vendor_mailer.php) if present.
 * Never throws on missing mailer or SMTP failure; returns structured status for UI flash.
 *
 * @return array{dispatched: bool, status_note: string}
 */
function dispatch_vendor_mailer_notification(array $vendor, string $action, ?string $tempPassword = null, string $reason = ''): array
{
    $recipientEmail = trim((string) ($vendor['email'] ?? ''));
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'dispatched' => false,
            'status_note' => 'No valid vendor email on file; email notification skipped.',
        ];
    }

    $mailerPath = __DIR__ . '/vendor_mailer.php';
    if (!is_file($mailerPath)) {
        return [
            'dispatched' => false,
            'status_note' => 'Member 3 mailer (vendor_mailer.php) is not deployed yet; notification queued for manual sharing.',
        ];
    }

    try {
        require_once $mailerPath;

        $payload = [
            'id' => (int) ($vendor['id'] ?? 0),
            'vendor_code' => (string) ($vendor['vendor_code'] ?? ''),
            'business_name' => (string) ($vendor['business_name'] ?? ''),
            'contact_person' => (string) ($vendor['contact_person'] ?? ''),
            'contact_number' => (string) ($vendor['contact_number'] ?? ''),
            'email' => $recipientEmail,
            'action' => $action,
            'reason' => $reason,
            'temp_password' => $tempPassword,
        ];

        if ($action === 'approve') {
            if (function_exists('send_vendor_approval_email')) {
                $ok = (bool) send_vendor_approval_email($payload, (string) ($tempPassword ?? ''));
                return [
                    'dispatched' => $ok,
                    'status_note' => $ok ? 'Confirmation email sent to ' . $recipientEmail . '.' : 'Approval email could not be sent via SMTP.',
                ];
            }
            if (function_exists('send_vendor_credentials_email')) {
                $ok = (bool) send_vendor_credentials_email($recipientEmail, (string) $vendor['business_name'], (string) $vendor['vendor_code'], (string) ($tempPassword ?? ''));
                return [
                    'dispatched' => $ok,
                    'status_note' => $ok ? 'Credentials email sent to ' . $recipientEmail . '.' : 'Credentials email could not be sent via SMTP.',
                ];
            }
        }

        if (function_exists('send_vendor_status_email')) {
            $ok = (bool) send_vendor_status_email($payload, $action, $reason);
            return [
                'dispatched' => $ok,
                'status_note' => $ok ? 'Status update email sent to ' . $recipientEmail . '.' : 'Status update email could not be sent via SMTP.',
            ];
        }

        if (function_exists('vendor_send_status_notification')) {
            $ok = (bool) vendor_send_status_notification($payload, $action, $reason, $tempPassword);
            return [
                'dispatched' => $ok,
                'status_note' => $ok ? 'Notification email sent to ' . $recipientEmail . '.' : 'Notification email could not be sent via SMTP.',
            ];
        }

        return [
            'dispatched' => false,
            'status_note' => 'vendor_mailer.php loaded, but no compatible status notification handler was found.',
        ];
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Vendor Admin Mailer] ' . $e->getMessage());
        return [
            'dispatched' => false,
            'status_note' => 'Email dispatch encountered an SMTP error (logged safely).',
        ];
    }
}

/**
 * Build a safe relative URL for admin_vendors.php using whitelisted filter parameters.
 */
function admin_vendors_url(array $overrides = []): string
{
    $current = [
        'status' => trim((string) ($_GET['status'] ?? '')),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'page' => trim((string) ($_GET['page'] ?? '')),
    ];

    $merged = array_merge($current, $overrides);

    $clean = [];
    $status = (string) ($merged['status'] ?? '');
    if (in_array($status, ADMIN_VENDORS_ALLOWED_STATUSES, true)) {
        $clean['status'] = $status;
    }

    $q = trim((string) ($merged['q'] ?? ''));
    if ($q !== '') {
        $clean['q'] = mb_substr($q, 0, 100);
    }

    $page = (int) ($merged['page'] ?? 1);
    if ($page > 1) {
        $clean['page'] = $page;
    }

    return $clean === [] ? 'admin_vendors.php' : ('admin_vendors.php?' . http_build_query($clean));
}

function set_admin_vendor_flash(string $type, string $message, ?array $issuedCredentials = null): void
{
    $_SESSION['admin_vendors_flash'] = [
        'type' => $type,
        'message' => $message,
        'credentials' => $issuedCredentials,
    ];
}

function take_admin_vendor_flash(): ?array
{
    $flash = $_SESSION['admin_vendors_flash'] ?? null;
    unset($_SESSION['admin_vendors_flash']);
    return is_array($flash) ? $flash : null;
}

// ---------------------------------------------------------------------------
// POST Handler: Approve / Reject / Suspend / Activate (CSRF + Transaction + PRG)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $vendorId = (int) ($_POST['vendor_id'] ?? 0);
    $action = strtolower(trim((string) ($_POST['action'] ?? '')));
    $reason = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 500);

    $returnStatus = trim((string) ($_POST['return_status'] ?? ''));
    $returnQ = trim((string) ($_POST['return_q'] ?? ''));
    $returnPage = (int) ($_POST['return_page'] ?? 1);
    $redirectTarget = admin_vendors_url([
        'status' => $returnStatus,
        'q' => $returnQ,
        'page' => $returnPage,
    ]);

    if ($vendorId <= 0 || !in_array($action, ADMIN_VENDORS_ALLOWED_ACTIONS, true)) {
        set_admin_vendor_flash('danger', 'Invalid vendor action request.');
        header('Location: ' . $redirectTarget, true, 303);
        exit;
    }

    $issuedCredentials = null;
    $updatedVendorSnapshot = null;
    $tempPasswordForMailer = null;
    $flashMessage = '';

    try {
        $pdo->beginTransaction();

        $lockStmt = $pdo->prepare('SELECT * FROM vendors WHERE id = :id LIMIT 1 FOR UPDATE');
        $lockStmt->execute([':id' => $vendorId]);
        $vendor = $lockStmt->fetch();

        if (!$vendor) {
            throw new RuntimeException('Vendor record not found.');
        }

        $allowedActions = allowed_vendor_actions($vendor);
        if (!in_array($action, $allowedActions, true)) {
            $state = resolve_vendor_display_status($vendor);
            throw new RuntimeException(
                sprintf('Cannot %s "%s" while its status is %s.', $action, (string) $vendor['business_name'], $state['label'])
            );
        }

        $previousValues = [
            'vendor_code' => $vendor['vendor_code'],
            'user_id' => $vendor['user_id'],
            'approval_status' => $vendor['approval_status'],
            'activation_status' => $vendor['activation_status'],
            'rejection_reason' => $vendor['rejection_reason'],
        ];

        if ($action === 'approve') {
            $existingCode = trim((string) ($vendor['vendor_code'] ?? ''));
            $hasOfficialCode = preg_match('/^ASV-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/', $existingCode) === 1;
            $vendorCode = $hasOfficialCode ? $existingCode : generate_unique_vendor_code($pdo);

            $tempPassword = generate_vendor_temp_password(12);
            $passwordHash = hash_user_password($tempPassword);
            $vendorRoleId = ensure_vendor_role_id($pdo);

            $vendorEmailRaw = trim((string) ($vendor['email'] ?? ''));
            $vendorEmail = $vendorEmailRaw !== '' ? strtolower($vendorEmailRaw) : null;
            $vendorMobile = trim((string) $vendor['contact_number']);

            $linkedUserId = $vendor['user_id'] !== null ? (int) $vendor['user_id'] : null;

            if ($linkedUserId !== null) {
                $userLock = $pdo->prepare('SELECT id, email, mobile, status FROM users WHERE id = :id LIMIT 1 FOR UPDATE');
                $userLock->execute([':id' => $linkedUserId]);
                $existingUser = $userLock->fetch();
                if (!$existingUser) {
                    $linkedUserId = null;
                } else {
                    $updateUser = $pdo->prepare(
                        'UPDATE users
                         SET password_hash = :password_hash,
                             status = "active"
                         WHERE id = :id'
                    );
                    $updateUser->execute([
                        ':password_hash' => $passwordHash,
                        ':id' => $linkedUserId,
                    ]);
                }
            }

            if ($linkedUserId === null) {
                if ($vendorEmail !== null) {
                    $findUser = $pdo->prepare(
                        'SELECT id, email, mobile, status
                         FROM users
                         WHERE email = :email OR mobile = :mobile
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $findUser->execute([
                        ':email' => $vendorEmail,
                        ':mobile' => $vendorMobile,
                    ]);
                } else {
                    $findUser = $pdo->prepare(
                        'SELECT id, email, mobile, status
                         FROM users
                         WHERE mobile = :mobile
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $findUser->execute([':mobile' => $vendorMobile]);
                }
                $matchedUser = $findUser->fetch();

                if ($matchedUser) {
                    $matchedId = (int) $matchedUser['id'];
                    $otherVendorCheck = $pdo->prepare(
                        'SELECT id FROM vendors WHERE user_id = :uid AND id <> :vid LIMIT 1'
                    );
                    $otherVendorCheck->execute([':uid' => $matchedId, ':vid' => $vendorId]);
                    if ($otherVendorCheck->fetchColumn() !== false) {
                        throw new RuntimeException('An account with this email or contact number is already linked to another vendor.');
                    }

                    $otherRoleCheck = $pdo->prepare(
                        'SELECT r.name
                         FROM user_roles ur
                         INNER JOIN roles r ON r.id = ur.role_id
                         WHERE ur.user_id = :uid AND r.name <> "vendor"
                         LIMIT 1'
                    );
                    $otherRoleCheck->execute([':uid' => $matchedId]);
                    $otherRole = $otherRoleCheck->fetchColumn();
                    if ($otherRole !== false) {
                        throw new RuntimeException(
                            'An account with this email or contact number already belongs to another platform role (' . (string) $otherRole . ').'
                        );
                    }

                    $pdo->prepare(
                        'UPDATE users SET password_hash = :password_hash, status = "active" WHERE id = :id'
                    )->execute([
                        ':password_hash' => $passwordHash,
                        ':id' => $matchedId,
                    ]);
                    $linkedUserId = $matchedId;
                } else {
                    $insertUser = $pdo->prepare(
                        'INSERT INTO users (email, mobile, password_hash, status)
                         VALUES (:email, :mobile, :password_hash, "active")'
                    );
                    $insertUser->execute([
                        ':email' => $vendorEmail,
                        ':mobile' => $vendorMobile,
                        ':password_hash' => $passwordHash,
                    ]);
                    $linkedUserId = (int) $pdo->lastInsertId();
                }
            }

            $pdo->prepare(
                'INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
            )->execute([
                ':user_id' => $linkedUserId,
                ':role_id' => $vendorRoleId,
            ]);

            $pdo->prepare(
                'UPDATE vendors
                 SET user_id = :user_id,
                     vendor_code = :vendor_code,
                     approval_status = "approved",
                     activation_status = "active",
                     approved_at = NOW(),
                     approved_by = :approved_by,
                     rejection_reason = NULL
                 WHERE id = :id'
            )->execute([
                ':user_id' => $linkedUserId,
                ':vendor_code' => $vendorCode,
                ':approved_by' => $adminUserId,
                ':id' => $vendorId,
            ]);

            $newValues = [
                'vendor_code' => $vendorCode,
                'user_id' => $linkedUserId,
                'approval_status' => 'approved',
                'activation_status' => 'active',
                'approved_by' => $adminUserId,
                'rejection_reason' => null,
            ];

            $summary = sprintf(
                'Approved vendor "%s" (#%d). Assigned Vendor ID %s and provisioned active vendor credentials.',
                (string) $vendor['business_name'],
                $vendorId,
                $vendorCode
            );

            record_vendor_admin_audit($pdo, $adminUserId, 'approve_vendor', $vendorId, $previousValues, $newValues, $summary);

            $updatedVendorSnapshot = array_merge($vendor, $newValues);
            $tempPasswordForMailer = $tempPassword;
            $issuedCredentials = [
                'business_name' => (string) $vendor['business_name'],
                'vendor_code' => $vendorCode,
                'login_identifier' => $vendorEmail ?? $vendorMobile,
                'mobile' => $vendorMobile,
                'email' => $vendorEmail ?? '',
                'temp_password' => $tempPassword,
            ];
            $flashMessage = sprintf(
                'Vendor "%s" approved and activated. Vendor ID %s generated.',
                (string) $vendor['business_name'],
                $vendorCode
            );
        } elseif ($action === 'reject') {
            $storedReason = $reason !== '' ? $reason : null;

            $pdo->prepare(
                'UPDATE vendors
                 SET approval_status = "rejected",
                     activation_status = "inactive",
                     rejection_reason = :reason
                 WHERE id = :id'
            )->execute([
                ':reason' => $storedReason,
                ':id' => $vendorId,
            ]);

            if ($vendor['user_id'] !== null) {
                $pdo->prepare('UPDATE users SET status = "rejected" WHERE id = :id')
                    ->execute([':id' => (int) $vendor['user_id']]);
            }

            $newValues = [
                'vendor_code' => $vendor['vendor_code'],
                'user_id' => $vendor['user_id'],
                'approval_status' => 'rejected',
                'activation_status' => 'inactive',
                'rejection_reason' => $storedReason,
            ];

            $summary = sprintf(
                'Rejected vendor application "%s" (#%d).%s',
                (string) $vendor['business_name'],
                $vendorId,
                $storedReason !== null ? ' Reason: ' . $storedReason : ''
            );

            record_vendor_admin_audit($pdo, $adminUserId, 'reject_vendor', $vendorId, $previousValues, $newValues, $summary);
            $updatedVendorSnapshot = array_merge($vendor, $newValues);
            $flashMessage = sprintf('Vendor "%s" has been rejected.', (string) $vendor['business_name']);
        } elseif ($action === 'suspend') {
            $storedReason = $reason !== '' ? $reason : ($vendor['rejection_reason'] ?? null);

            $pdo->prepare(
                'UPDATE vendors
                 SET activation_status = "blocked",
                     rejection_reason = :reason
                 WHERE id = :id'
            )->execute([
                ':reason' => $storedReason,
                ':id' => $vendorId,
            ]);

            if ($vendor['user_id'] !== null) {
                $pdo->prepare('UPDATE users SET status = "blocked" WHERE id = :id')
                    ->execute([':id' => (int) $vendor['user_id']]);
            }

            $newValues = [
                'vendor_code' => $vendor['vendor_code'],
                'user_id' => $vendor['user_id'],
                'approval_status' => $vendor['approval_status'],
                'activation_status' => 'blocked',
                'rejection_reason' => $storedReason,
            ];

            $summary = sprintf(
                'Suspended vendor "%s" (#%d, %s).%s',
                (string) $vendor['business_name'],
                $vendorId,
                (string) $vendor['vendor_code'],
                $reason !== '' ? ' Reason: ' . $reason : ''
            );

            record_vendor_admin_audit($pdo, $adminUserId, 'suspend_vendor', $vendorId, $previousValues, $newValues, $summary);
            $updatedVendorSnapshot = array_merge($vendor, $newValues);
            $flashMessage = sprintf('Vendor "%s" has been suspended.', (string) $vendor['business_name']);
        } elseif ($action === 'activate') {
            $pdo->prepare(
                'UPDATE vendors
                 SET activation_status = "active",
                     rejection_reason = NULL
                 WHERE id = :id'
            )->execute([':id' => $vendorId]);

            if ($vendor['user_id'] !== null) {
                $pdo->prepare('UPDATE users SET status = "active" WHERE id = :id')
                    ->execute([':id' => (int) $vendor['user_id']]);
            }

            $newValues = [
                'vendor_code' => $vendor['vendor_code'],
                'user_id' => $vendor['user_id'],
                'approval_status' => $vendor['approval_status'],
                'activation_status' => 'active',
                'rejection_reason' => null,
            ];

            $summary = sprintf(
                'Activated vendor "%s" (#%d, %s).',
                (string) $vendor['business_name'],
                $vendorId,
                (string) $vendor['vendor_code']
            );

            record_vendor_admin_audit($pdo, $adminUserId, 'activate_vendor', $vendorId, $previousValues, $newValues, $summary);
            $updatedVendorSnapshot = array_merge($vendor, $newValues);
            $flashMessage = sprintf('Vendor "%s" has been activated.', (string) $vendor['business_name']);
        }

        $pdo->commit();

        // Dispatch notification + email strictly after DB commit succeeds.
        if ($updatedVendorSnapshot !== null) {
            $vUid = !empty($updatedVendorSnapshot['user_id']) ? (int) $updatedVendorSnapshot['user_id'] : null;
            if ($vUid && function_exists('notifications_safe_notify')) {
                $statusWord = ucfirst($action === 'approve' ? 'approved' : ($action === 'reject' ? 'rejected' : ($action === 'suspend' ? 'suspended' : 'activated')));
                notifications_safe_notify(
                    $pdo,
                    $vUid,
                    'Vendor Account ' . $statusWord,
                    sprintf('Authorised Vendor "%s" (%s) is now %s.', (string) $updatedVendorSnapshot['business_name'], (string) ($updatedVendorSnapshot['vendor_code'] ?? ''), strtolower($statusWord)),
                    'approval',
                    "vendor_status:{$vendorId}:{$action}"
                );
            }
            $mailResult = dispatch_vendor_mailer_notification($updatedVendorSnapshot, $action, $tempPasswordForMailer, $reason);
            $flashMessage .= ' ' . $mailResult['status_note'];
            if ($issuedCredentials !== null) {
                $issuedCredentials['mail_dispatched'] = $mailResult['dispatched'];
                $issuedCredentials['mail_note'] = $mailResult['status_note'];
            }
        }

        set_admin_vendor_flash('success', $flashMessage, $issuedCredentials);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $publicError = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update vendor status due to a database error.';
        if (!($e instanceof RuntimeException)) {
            error_log('[Aapla Sarthi Admin Vendors] ' . $e->getMessage());
        }
        set_admin_vendor_flash('danger', $publicError);
    }

    header('Location: ' . $redirectTarget, true, 303);
    exit;
}

// ---------------------------------------------------------------------------
// GET Handler: Status Counts, Filtered Listings & Pagination
// ---------------------------------------------------------------------------
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if (!in_array($statusFilter, ADMIN_VENDORS_ALLOWED_STATUSES, true)) {
    $statusFilter = '';
}

$searchQuery = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$currentPage = max(1, (int) ($_GET['page'] ?? 1));

// Live MySQL status counts across all vendor records
$countsStmt = $pdo->query(
    'SELECT
       COUNT(*) AS total_all,
       COALESCE(SUM(CASE WHEN approval_status = "pending" THEN 1 ELSE 0 END), 0) AS total_pending,
       COALESCE(SUM(CASE WHEN approval_status = "approved" AND activation_status = "active" THEN 1 ELSE 0 END), 0) AS total_approved,
       COALESCE(SUM(CASE WHEN approval_status = "rejected" THEN 1 ELSE 0 END), 0) AS total_rejected,
       COALESCE(SUM(CASE WHEN approval_status = "approved" AND activation_status IN ("blocked", "inactive") THEN 1 ELSE 0 END), 0) AS total_suspended
     FROM vendors'
);
$statusCounts = $countsStmt->fetch() ?: [
    'total_all' => 0,
    'total_pending' => 0,
    'total_approved' => 0,
    'total_rejected' => 0,
    'total_suspended' => 0,
];

$whereClauses = [];
$queryParams = [];

if ($statusFilter === 'pending') {
    $whereClauses[] = 'v.approval_status = "pending"';
} elseif ($statusFilter === 'approved') {
    $whereClauses[] = 'v.approval_status = "approved" AND v.activation_status = "active"';
} elseif ($statusFilter === 'rejected') {
    $whereClauses[] = 'v.approval_status = "rejected"';
} elseif ($statusFilter === 'suspended') {
    $whereClauses[] = 'v.approval_status = "approved" AND v.activation_status IN ("blocked", "inactive")';
}

if ($searchQuery !== '') {
    $likePattern = '%' . escape_like_term($searchQuery) . '%';
    $whereClauses[] = "(
        v.vendor_code LIKE :q_code ESCAPE '|'
        OR v.business_name LIKE :q_bname ESCAPE '|'
        OR v.business_category LIKE :q_bcat ESCAPE '|'
        OR v.contact_person LIKE :q_cperson ESCAPE '|'
        OR v.contact_number LIKE :q_cnum ESCAPE '|'
        OR v.email LIKE :q_email ESCAPE '|'
        OR v.pincode LIKE :q_pin ESCAPE '|'
    )";
    $queryParams[':q_code'] = $likePattern;
    $queryParams[':q_bname'] = $likePattern;
    $queryParams[':q_bcat'] = $likePattern;
    $queryParams[':q_cperson'] = $likePattern;
    $queryParams[':q_cnum'] = $likePattern;
    $queryParams[':q_email'] = $likePattern;
    $queryParams[':q_pin'] = $likePattern;
}

$whereSql = $whereClauses !== [] ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';

$totalStmt = $pdo->prepare("SELECT COUNT(*) FROM vendors v {$whereSql}");
$totalStmt->execute($queryParams);
$totalMatched = (int) $totalStmt->fetchColumn();

$totalPages = max(1, (int) ceil($totalMatched / ADMIN_VENDORS_PAGE_SIZE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * ADMIN_VENDORS_PAGE_SIZE;

$listSql = "SELECT
              v.*,
              u.status AS user_account_status,
              u.email AS user_email,
              u.mobile AS user_mobile,
              d.distributor_code,
              d.name AS distributor_name,
              au.email AS approved_by_email,
              au.mobile AS approved_by_mobile
            FROM vendors v
            LEFT JOIN users u ON u.id = v.user_id
            LEFT JOIN distributors d ON d.id = v.distributor_id
            LEFT JOIN users au ON au.id = v.approved_by
            {$whereSql}
            ORDER BY (v.approval_status = 'pending') DESC, v.application_date DESC, v.id DESC
            LIMIT :limit_val OFFSET :offset_val";

$listStmt = $pdo->prepare($listSql);
foreach ($queryParams as $paramKey => $paramValue) {
    $listStmt->bindValue($paramKey, $paramValue, PDO::PARAM_STR);
}
$listStmt->bindValue(':limit_val', ADMIN_VENDORS_PAGE_SIZE, PDO::PARAM_INT);
$listStmt->bindValue(':offset_val', $offset, PDO::PARAM_INT);
$listStmt->execute();
$vendors = $listStmt->fetchAll();

// Recent vendor-module audit log entries for quick Admin visibility
$recentAuditStmt = $pdo->prepare(
    'SELECT
       al.id,
       al.action,
       al.record_id,
       al.new_values,
       al.ip_address,
       al.created_at,
       u.email AS actor_email,
       u.mobile AS actor_mobile
     FROM audit_logs al
     LEFT JOIN users u ON u.id = al.user_id
     WHERE al.module = "vendors"
     ORDER BY al.id DESC
     LIMIT 8'
);
$recentAuditStmt->execute();
$recentAudits = $recentAuditStmt->fetchAll();

$flash = take_admin_vendor_flash();

// ---------------------------------------------------------------------------
// Render Shared Team A Header (when merged) or Reference-Aligned Bootstrap 5
// ---------------------------------------------------------------------------
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$pageTitle = 'Admin Vendor Management - Aapla Sarthi';

if ($hasCentralHeader) {
    require_once $centralHeader;
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#0B3D91">
  <title><?php echo e($pageTitle); ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
</head>
<body class="d-flex flex-column min-vh-100 ref-body">
<header class="ref-header sticky-top">
  <div class="ref-container px-3 px-md-4 py-2 d-flex flex-wrap align-items-center justify-content-between gap-3">
    <a href="admin_vendors.php" class="d-flex align-items-center gap-3 text-decoration-none">
      <div class="ref-logo-box">
        <?php if (is_file(__DIR__ . '/../../assets/images/logo.png')): ?>
          <img src="../../assets/images/logo.png" alt="Aapla Sarthi" class="img-fluid" style="max-height:58px; object-fit:contain;">
        <?php else: ?>
          <svg width="52" height="52" viewBox="0 0 64 64" fill="none" aria-hidden="true">
            <rect width="64" height="64" rx="16" fill="#0A3D8F"/>
            <circle cx="32" cy="32" r="22" stroke="#FFDF00" stroke-width="3"/>
            <path d="M21 38L32 18L43 38H37L32 28L27 38H21Z" fill="#FFDF00"/>
            <circle cx="32" cy="43" r="3.5" fill="#0E9F6E"/>
          </svg>
        <?php endif; ?>
      </div>
      <div class="lh-1">
        <div class="fw-bolder d-flex align-items-baseline gap-1" style="font-size:22px; letter-spacing:-0.025em;">
          <span style="color:#0A3D8F;">Aapla</span>
          <span style="color:#0E9F6E;">Sarthi</span>
        </div>
        <div class="fw-bold mt-1" style="color:#DC2626; font-size:9px; letter-spacing:0.18em;">ADMINISTRATION &bull; AUTHORISED VENDORS</div>
        <div class="fw-medium mt-1 d-none d-sm-block" style="color:#68748C; font-size:11px;">One Card, Multiple Benefits &mdash; Har Kadam Aapke Saath</div>
      </div>
    </a>

    <div class="d-flex flex-wrap align-items-center gap-2 gap-md-3">
      <nav class="d-flex flex-wrap align-items-center gap-3" aria-label="Admin Vendor Navigation">
        <a href="admin_vendors.php" class="ref-nav-link active">Vendor Approvals</a>
        <?php if (is_file(__DIR__ . '/../admin/index.php')): ?>
          <a href="../admin/index.php" class="ref-nav-link">Admin Home</a>
        <?php endif; ?>
      </nav>
      <span class="ref-header-pill d-none d-sm-inline-flex">
        Admin: <?php echo e((string) ($adminAccount['email'] ?? $adminAccount['mobile'] ?? ('#' . $adminUserId))); ?>
      </span>
    </div>
  </div>
</header>
<?php
}
?>

<style>
  :root {
    --ref-blue: #0A3D8F;
    --ref-blue-deep: #0B3D91;
    --ref-green: #0E9F6E;
    --ref-bg: #EDF1F8;
    --ref-card: #FFFFFF;
    --ref-text: #1A2540;
    --ref-muted: #68748C;
    --ref-border: #DDE4F0;
    --ref-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }
  .ref-body {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  .ref-container {
    width: 100%;
    max-width: 1280px;
    margin-left: auto;
    margin-right: auto;
  }
  .ref-header {
    background-color: rgba(255, 255, 255, 0.96);
    backdrop-filter: blur(8px);
    border-bottom: 2px solid #FFDF00;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
  }
  .ref-logo-box {
    width: 56px;
    height: 56px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    overflow: hidden;
  }
  .ref-nav-link {
    font-size: 13px;
    font-weight: 500;
    color: #374151;
    text-decoration: none;
  }
  .ref-nav-link:hover,
  .ref-nav-link.active {
    color: var(--ref-blue);
  }
  .ref-nav-link.active {
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 6px;
    text-decoration-thickness: 2px;
  }
  .ref-header-pill {
    border: 1px solid #DDE4F0;
    border-radius: 999px;
    padding: 6px 12px;
    font-size: 12px;
    font-weight: 700;
    color: var(--ref-blue);
    background-color: #F4F7FC;
  }
  .ref-card {
    background-color: var(--ref-card);
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    box-shadow: var(--ref-shadow);
  }
  .ref-stat-card {
    display: block;
    text-decoration: none;
    color: inherit;
    background-color: #FFFFFF;
    border: 1px solid var(--ref-border);
    border-radius: 14px;
    padding: 16px;
    transition: transform 0.15s ease, border-color 0.15s ease, box-shadow 0.15s ease;
  }
  .ref-stat-card:hover {
    transform: translateY(-2px);
    border-color: var(--ref-blue);
    box-shadow: var(--ref-shadow);
  }
  .ref-stat-card.active {
    border-color: var(--ref-blue);
    border-width: 2px;
    background-color: #F5F8FF;
  }
  .ref-eyebrow {
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.11em;
    text-transform: uppercase;
    color: var(--ref-blue);
  }
  .ref-section-h {
    font-size: 20px;
    font-weight: 800;
    letter-spacing: -0.02em;
    color: var(--ref-blue);
  }
  .badge-status-pending {
    background-color: #FEF3C7;
    color: #92400E;
    border: 1px solid #FDE68A;
  }
  .badge-status-approved {
    background-color: #D1FAE5;
    color: #065F46;
    border: 1px solid #A7F3D0;
  }
  .badge-status-rejected {
    background-color: #FEE2E2;
    color: #991B1B;
    border: 1px solid #FECACA;
  }
  .badge-status-suspended {
    background-color: #E5E7EB;
    color: #374151;
    border: 1px solid #D1D5DB;
  }
  .vendor-code-pill {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 12px;
    font-weight: 700;
    background-color: #EEF4FF;
    color: #0A3D8F;
    border: 1px solid #CFDDF5;
    border-radius: 8px;
    padding: 3px 8px;
    display: inline-block;
  }
  .cred-box {
    background-color: #F8FAFC;
    border: 1px dashed #0A3D8F;
    border-radius: 12px;
  }
  .table-vendors th {
    font-size: 11.5px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--ref-muted);
    background-color: #F8FAFD;
    border-bottom: 1px solid var(--ref-border);
    white-space: nowrap;
  }
  .table-vendors td {
    vertical-align: middle;
    border-bottom: 1px solid #EEF2F8;
  }
</style>

<main class="ref-container px-3 px-md-4 py-4 flex-grow-1">
  <!-- Workspace Heading -->
  <div class="ref-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
      <div>
        <div class="ref-eyebrow mb-1">Admin Governance &bull; Authorised Vendor Module</div>
        <h1 class="h4 fw-bold mb-1" style="color:var(--ref-blue);">Authorised Vendor Management &amp; Credential Issuance</h1>
        <p class="small text-muted mb-0">
          Review vendor applications, generate cryptographically unique Vendor IDs, provision hashed credentials, and manage vendor lifecycle states.
        </p>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <span class="badge rounded-pill px-3 py-2" style="background-color:#EEF4FF; color:#0A3D8F; border:1px solid #DDE4F0;">
          RBAC: Admin Restricted
        </span>
        <span class="badge rounded-pill px-3 py-2" style="background-color:#FFF9DB; color:#8A6300; border:1px solid #FFE58F;">
          20% Member Commission Role
        </span>
      </div>
    </div>
  </div>

  <!-- PRG Flash & One-Time Issued Credentials Banner -->
  <?php if ($flash !== null): ?>
    <div class="alert alert-<?php echo e((string) ($flash['type'] ?? 'info')); ?> alert-dismissible fade show shadow-sm mb-4" role="alert">
      <div class="fw-semibold"><?php echo e((string) ($flash['message'] ?? '')); ?></div>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>

      <?php if (!empty($flash['credentials']) && is_array($flash['credentials'])):
          $cred = $flash['credentials'];
      ?>
        <div class="cred-box p-3 mt-3 text-dark">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <span class="fw-bold small text-uppercase" style="color:#0A3D8F;">
              One-Time Provisioned Vendor Credentials (<?php echo e((string) ($cred['business_name'] ?? '')); ?>)
            </span>
            <span class="badge bg-warning text-dark">Shown once &mdash; cleared on reload</span>
          </div>
          <div class="row g-2 small">
            <div class="col-12 col-md-4">
              <div class="text-muted">Assigned Vendor ID</div>
              <div class="fw-bold font-monospace fs-6" id="issuedVendorCode"><?php echo e((string) ($cred['vendor_code'] ?? '')); ?></div>
            </div>
            <div class="col-12 col-md-4">
              <div class="text-muted">Login Identifier</div>
              <div class="fw-semibold text-break"><?php echo e((string) ($cred['login_identifier'] ?? '')); ?></div>
            </div>
            <div class="col-12 col-md-4">
              <div class="text-muted">Temporary Password</div>
              <div class="d-flex align-items-center gap-2">
                <code class="fs-6 fw-bold text-danger" id="issuedTempPassword"><?php echo e((string) ($cred['temp_password'] ?? '')); ?></code>
                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" data-copy-target="issuedTempPassword">Copy</button>
              </div>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- Live Status Filter Cards -->
  <section class="mb-4" aria-label="Vendor Status Summary Filters">
    <div class="row g-3">
      <div class="col-6 col-md-4 col-lg">
        <a href="<?php echo e(admin_vendors_url(['status' => '', 'page' => 1])); ?>" class="ref-stat-card <?php echo $statusFilter === '' ? 'active' : ''; ?>">
          <div class="small fw-semibold text-muted">All Vendors</div>
          <div class="h3 fw-bold mb-0 mt-1" style="color:var(--ref-blue);"><?php echo e((string) ((int) $statusCounts['total_all'])); ?></div>
        </a>
      </div>
      <div class="col-6 col-md-4 col-lg">
        <a href="<?php echo e(admin_vendors_url(['status' => 'pending', 'page' => 1])); ?>" class="ref-stat-card <?php echo $statusFilter === 'pending' ? 'active' : ''; ?>">
          <div class="small fw-semibold text-warning-emphasis">Pending Review</div>
          <div class="h3 fw-bold mb-0 mt-1 text-warning-emphasis"><?php echo e((string) ((int) $statusCounts['total_pending'])); ?></div>
        </a>
      </div>
      <div class="col-6 col-md-4 col-lg">
        <a href="<?php echo e(admin_vendors_url(['status' => 'approved', 'page' => 1])); ?>" class="ref-stat-card <?php echo $statusFilter === 'approved' ? 'active' : ''; ?>">
          <div class="small fw-semibold text-success">Approved &amp; Active</div>
          <div class="h3 fw-bold mb-0 mt-1 text-success"><?php echo e((string) ((int) $statusCounts['total_approved'])); ?></div>
        </a>
      </div>
      <div class="col-6 col-md-6 col-lg">
        <a href="<?php echo e(admin_vendors_url(['status' => 'rejected', 'page' => 1])); ?>" class="ref-stat-card <?php echo $statusFilter === 'rejected' ? 'active' : ''; ?>">
          <div class="small fw-semibold text-danger">Rejected</div>
          <div class="h3 fw-bold mb-0 mt-1 text-danger"><?php echo e((string) ((int) $statusCounts['total_rejected'])); ?></div>
        </a>
      </div>
      <div class="col-12 col-md-6 col-lg">
        <a href="<?php echo e(admin_vendors_url(['status' => 'suspended', 'page' => 1])); ?>" class="ref-stat-card <?php echo $statusFilter === 'suspended' ? 'active' : ''; ?>">
          <div class="small fw-semibold text-secondary">Suspended</div>
          <div class="h3 fw-bold mb-0 mt-1 text-secondary"><?php echo e((string) ((int) $statusCounts['total_suspended'])); ?></div>
        </a>
      </div>
    </div>
  </section>

  <!-- Search & Status Filter Form -->
  <section class="ref-card p-3 mb-4" aria-label="Search and Filter Vendors">
    <form method="get" action="admin_vendors.php" class="row g-2 align-items-end">
      <div class="col-12 col-md-3">
        <label for="status" class="form-label small fw-semibold mb-1">Status Filter</label>
        <select id="status" name="status" class="form-select form-select-sm">
          <option value="">All Statuses</option>
          <?php foreach (ADMIN_VENDORS_ALLOWED_STATUSES as $st): ?>
            <option value="<?php echo e($st); ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>>
              <?php echo e(ucfirst($st)); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-6">
        <label for="q" class="form-label small fw-semibold mb-1">Search Applicant / Vendor</label>
        <input
          type="search"
          id="q"
          name="q"
          class="form-control form-control-sm"
          maxlength="100"
          value="<?php echo e($searchQuery); ?>"
          placeholder="Vendor ID, business name, category, contact person, mobile, email or pincode"
        >
      </div>
      <div class="col-12 col-md-3 d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-sm text-white fw-semibold flex-grow-1 flex-md-grow-0" style="background-color:#0A3D8F;">Apply Filter</button>
        <?php if ($statusFilter !== '' || $searchQuery !== ''): ?>
          <a href="admin_vendors.php" class="btn btn-sm btn-outline-secondary">Clear</a>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <!-- Vendor Listings (Desktop Table + Mobile Cards) -->
  <section class="ref-card p-3 p-md-4 mb-4" aria-label="Vendor Applicant Listings">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <h2 class="ref-section-h mb-0">
        Vendor Applications
        <?php if ($statusFilter !== ''): ?>
          <span class="fs-6 fw-semibold text-muted">&middot; <?php echo e(ucfirst($statusFilter)); ?></span>
        <?php endif; ?>
      </h2>
      <span class="small text-muted">
        Showing <?php echo e((string) count($vendors)); ?> of <?php echo e((string) $totalMatched); ?> matching record(s)
      </span>
    </div>

    <?php if ($vendors === []): ?>
      <div class="text-center py-5 border rounded bg-light text-muted">
        <p class="mb-1 fw-semibold">No Authorised Vendor records match the current filter.</p>
        <p class="small mb-0">Adjust your search criteria or switch status tabs above.</p>
      </div>
    <?php else: ?>
      <!-- Desktop / Tablet Table View -->
      <div class="table-responsive d-none d-lg-block">
        <table class="table table-hover table-vendors align-middle mb-0">
          <thead>
            <tr>
              <th>Vendor ID</th>
              <th>Business &amp; Category</th>
              <th>Contact Details</th>
              <th>Location</th>
              <th>Applied On</th>
              <th>Status</th>
              <th class="text-end">Admin Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($vendors as $v):
                $vId = (int) $v['id'];
                $state = resolve_vendor_display_status($v);
                $actions = allowed_vendor_actions($v);
            ?>
              <tr>
                <td>
                  <?php if (!empty($v['vendor_code'])): ?>
                    <span class="vendor-code-pill"><?php echo e((string) $v['vendor_code']); ?></span>
                  <?php else: ?>
                    <span class="text-muted small">Pending ID</span>
                  <?php endif; ?>
                  <div class="small text-muted mt-1">Record #<?php echo e((string) $vId); ?></div>
                </td>
                <td style="max-width:260px;">
                  <div class="fw-bold text-break" style="color:var(--ref-text);"><?php echo e((string) $v['business_name']); ?></div>
                  <div class="small text-muted text-break">
                    <?php echo e((string) ($v['business_category'] ?: 'Uncategorized')); ?>
                  </div>
                  <?php if (!empty($v['distributor_code'])): ?>
                    <div class="small text-muted mt-1">
                      Distributor: <span class="fw-semibold"><?php echo e((string) $v['distributor_code']); ?></span>
                    </div>
                  <?php endif; ?>
                  <details class="mt-1">
                    <summary class="small text-primary" style="cursor:pointer;">View full details</summary>
                    <div class="small text-muted mt-2 p-2 rounded bg-light border">
                      <div><strong>Address:</strong> <?php echo e((string) $v['address']); ?></div>
                      <?php if (!empty($v['alternate_number'])): ?>
                        <div><strong>Alt. Contact:</strong> <?php echo e((string) $v['alternate_number']); ?></div>
                      <?php endif; ?>
                      <?php if (!empty($v['approved_at'])): ?>
                        <div>
                          <strong>Approved:</strong> <?php echo e(date('d M Y, H:i', strtotime((string) $v['approved_at']))); ?>
                          <?php if (!empty($v['approved_by_email']) || !empty($v['approved_by_mobile'])): ?>
                            by <?php echo e((string) ($v['approved_by_email'] ?? $v['approved_by_mobile'])); ?>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($v['rejection_reason'])): ?>
                        <div class="text-danger mt-1"><strong>Admin Note / Reason:</strong> <?php echo e((string) $v['rejection_reason']); ?></div>
                      <?php endif; ?>
                    </div>
                  </details>
                </td>
                <td>
                  <div class="fw-semibold"><?php echo e((string) $v['contact_person']); ?></div>
                  <div class="small">
                    <a href="tel:<?php echo e((string) $v['contact_number']); ?>" class="text-decoration-none">
                      <?php echo e((string) $v['contact_number']); ?>
                    </a>
                  </div>
                  <?php if (!empty($v['email'])): ?>
                    <div class="small text-muted text-break"><?php echo e((string) $v['email']); ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="fw-semibold"><?php echo e((string) $v['pincode']); ?></span>
                </td>
                <td class="small text-nowrap">
                  <?php echo e(date('d M Y', strtotime((string) $v['application_date']))); ?>
                  <div class="text-muted"><?php echo e(date('h:i A', strtotime((string) $v['application_date']))); ?></div>
                </td>
                <td>
                  <span class="badge rounded-pill px-2 py-1 <?php echo e($state['badge_class']); ?>">
                    <?php echo e($state['label']); ?>
                  </span>
                  <?php if (!empty($v['user_account_status'])): ?>
                    <div class="small text-muted mt-1">Login: <?php echo e(ucfirst((string) $v['user_account_status'])); ?></div>
                  <?php endif; ?>
                </td>
                <td class="text-end">
                  <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                    <?php if (in_array('approve', $actions, true)): ?>
                      <form method="post" action="admin_vendors.php" class="d-inline" data-confirm="Approve <?php echo e((string) $v['business_name']); ?>, generate a unique Vendor ID, and issue new login credentials?">
                        <?php echo csrf_input(); ?>
                        <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                        <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                        <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                        <button type="submit" class="btn btn-sm btn-success fw-semibold">Approve</button>
                      </form>
                    <?php endif; ?>

                    <?php if (in_array('activate', $actions, true)): ?>
                      <form method="post" action="admin_vendors.php" class="d-inline" data-confirm="Re-activate <?php echo e((string) $v['business_name']); ?>?">
                        <?php echo csrf_input(); ?>
                        <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                        <input type="hidden" name="action" value="activate">
                        <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                        <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                        <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                        <button type="submit" class="btn btn-sm btn-primary fw-semibold">Activate</button>
                      </form>
                    <?php endif; ?>

                    <?php if (in_array('reject', $actions, true)): ?>
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-danger fw-semibold"
                        data-bs-toggle="modal"
                        data-bs-target="#vendorReasonModal"
                        data-vendor-id="<?php echo e((string) $vId); ?>"
                        data-vendor-name="<?php echo e((string) $v['business_name']); ?>"
                        data-action="reject"
                      >Reject</button>
                    <?php endif; ?>

                    <?php if (in_array('suspend', $actions, true)): ?>
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-warning text-dark fw-semibold"
                        data-bs-toggle="modal"
                        data-bs-target="#vendorReasonModal"
                        data-vendor-id="<?php echo e((string) $vId); ?>"
                        data-vendor-name="<?php echo e((string) $v['business_name']); ?>"
                        data-action="suspend"
                      >Suspend</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- Mobile / Small Viewport Card View -->
      <div class="d-lg-none d-flex flex-column gap-3">
        <?php foreach ($vendors as $v):
            $vId = (int) $v['id'];
            $state = resolve_vendor_display_status($v);
            $actions = allowed_vendor_actions($v);
        ?>
          <article class="border rounded-3 p-3 bg-white shadow-sm">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <div class="min-w-0">
                <span class="vendor-code-pill mb-1"><?php echo e((string) ($v['vendor_code'] ?: ('#' . $vId))); ?></span>
                <h3 class="h6 fw-bold mb-0 text-break" style="color:var(--ref-blue);"><?php echo e((string) $v['business_name']); ?></h3>
                <div class="small text-muted"><?php echo e((string) ($v['business_category'] ?: 'Uncategorized')); ?></div>
              </div>
              <span class="badge rounded-pill px-2 py-1 flex-shrink-0 <?php echo e($state['badge_class']); ?>">
                <?php echo e($state['label']); ?>
              </span>
            </div>

            <dl class="row g-1 small mb-2">
              <dt class="col-4 text-muted">Contact</dt>
              <dd class="col-8 mb-0"><?php echo e((string) $v['contact_person']); ?></dd>
              <dt class="col-4 text-muted">Phone</dt>
              <dd class="col-8 mb-0"><a href="tel:<?php echo e((string) $v['contact_number']); ?>"><?php echo e((string) $v['contact_number']); ?></a></dd>
              <?php if (!empty($v['email'])): ?>
                <dt class="col-4 text-muted">Email</dt>
                <dd class="col-8 mb-0 text-break"><?php echo e((string) $v['email']); ?></dd>
              <?php endif; ?>
              <dt class="col-4 text-muted">Pincode</dt>
              <dd class="col-8 mb-0"><?php echo e((string) $v['pincode']); ?></dd>
              <dt class="col-4 text-muted">Applied</dt>
              <dd class="col-8 mb-0"><?php echo e(date('d M Y, h:i A', strtotime((string) $v['application_date']))); ?></dd>
            </dl>

            <details class="small mb-3">
              <summary class="text-primary fw-semibold" style="cursor:pointer;">Address &amp; Review Details</summary>
              <div class="mt-2 p-2 rounded bg-light border text-muted">
                <div><strong>Address:</strong> <?php echo e((string) $v['address']); ?></div>
                <?php if (!empty($v['alternate_number'])): ?>
                  <div><strong>Alt. Contact:</strong> <?php echo e((string) $v['alternate_number']); ?></div>
                <?php endif; ?>
                <?php if (!empty($v['rejection_reason'])): ?>
                  <div class="text-danger mt-1"><strong>Note:</strong> <?php echo e((string) $v['rejection_reason']); ?></div>
                <?php endif; ?>
              </div>
            </details>

            <div class="d-flex flex-wrap gap-2">
              <?php if (in_array('approve', $actions, true)): ?>
                <form method="post" action="admin_vendors.php" class="flex-grow-1" data-confirm="Approve <?php echo e((string) $v['business_name']); ?> and generate Vendor ID + credentials?">
                  <?php echo csrf_input(); ?>
                  <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                  <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                  <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                  <button type="submit" class="btn btn-sm btn-success fw-semibold w-100">Approve</button>
                </form>
              <?php endif; ?>

              <?php if (in_array('activate', $actions, true)): ?>
                <form method="post" action="admin_vendors.php" class="flex-grow-1" data-confirm="Re-activate <?php echo e((string) $v['business_name']); ?>?">
                  <?php echo csrf_input(); ?>
                  <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                  <input type="hidden" name="action" value="activate">
                  <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                  <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                  <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                  <button type="submit" class="btn btn-sm btn-primary fw-semibold w-100">Activate</button>
                </form>
              <?php endif; ?>

              <?php if (in_array('reject', $actions, true)): ?>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-danger fw-semibold flex-grow-1"
                  data-bs-toggle="modal"
                  data-bs-target="#vendorReasonModal"
                  data-vendor-id="<?php echo e((string) $vId); ?>"
                  data-vendor-name="<?php echo e((string) $v['business_name']); ?>"
                  data-action="reject"
                >Reject</button>
              <?php endif; ?>

              <?php if (in_array('suspend', $actions, true)): ?>
                <button
                  type="button"
                  class="btn btn-sm btn-outline-warning text-dark fw-semibold flex-grow-1"
                  data-bs-toggle="modal"
                  data-bs-target="#vendorReasonModal"
                  data-vendor-id="<?php echo e((string) $vId); ?>"
                  data-vendor-name="<?php echo e((string) $v['business_name']); ?>"
                  data-action="suspend"
                >Suspend</button>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>

      <!-- Pagination -->
      <?php if ($totalPages > 1): ?>
        <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4 pt-3 border-top" aria-label="Vendor Pagination">
          <div class="small text-muted">
            Page <?php echo e((string) $currentPage); ?> of <?php echo e((string) $totalPages); ?>
          </div>
          <div class="d-flex gap-2">
            <?php if ($currentPage > 1): ?>
              <a class="btn btn-sm btn-outline-primary" href="<?php echo e(admin_vendors_url(['page' => $currentPage - 1])); ?>">&larr; Previous</a>
            <?php endif; ?>
            <?php if ($currentPage < $totalPages): ?>
              <a class="btn btn-sm btn-outline-primary" href="<?php echo e(admin_vendors_url(['page' => $currentPage + 1])); ?>">Next &rarr;</a>
            <?php endif; ?>
          </div>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <!-- Recent Immutable Vendor Audit Trail -->
  <section class="ref-card p-3 p-md-4" aria-label="Recent Vendor Governance Audit Logs">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <div class="ref-eyebrow mb-1">Immutable Governance Trail</div>
        <h2 class="h6 fw-bold mb-0" style="color:var(--ref-blue);">Recent Vendor Admin Activity</h2>
      </div>
      <span class="small text-muted">Logged in <code>audit_logs</code></span>
    </div>

    <?php if ($recentAudits === []): ?>
      <p class="small text-muted mb-0">No vendor administrative audit actions have been recorded yet.</p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
          <thead>
            <tr class="text-muted">
              <th>Timestamp</th>
              <th>Action</th>
              <th>Vendor Record</th>
              <th>Admin</th>
              <th>IP</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentAudits as $audit): ?>
              <tr>
                <td class="text-nowrap"><?php echo e(date('d M Y, H:i:s', strtotime((string) $audit['created_at']))); ?></td>
                <td><span class="badge bg-light text-dark border"><?php echo e((string) $audit['action']); ?></span></td>
                <td>Vendor #<?php echo e((string) ($audit['record_id'] ?? '-')); ?></td>
                <td class="text-break"><?php echo e((string) ($audit['actor_email'] ?? $audit['actor_mobile'] ?? 'Admin')); ?></td>
                <td class="font-monospace"><?php echo e((string) ($audit['ip_address'] ?? '-')); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>

<!-- Modal for Reject / Suspend with Optional Reason -->
<div class="modal fade" id="vendorReasonModal" tabindex="-1" aria-labelledby="vendorReasonModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="admin_vendors.php" class="modal-content">
      <?php echo csrf_input(); ?>
      <input type="hidden" name="vendor_id" id="modalVendorId" value="">
      <input type="hidden" name="action" id="modalAction" value="">
      <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
      <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
      <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">

      <div class="modal-header">
        <h5 class="modal-title fw-bold" id="vendorReasonModalLabel" style="color:var(--ref-blue);">Confirm Vendor Action</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="small mb-3" id="modalDescription"></p>
        <div class="mb-2">
          <label for="modalReasonInput" class="form-label small fw-semibold">Reason / Admin Note (Optional)</label>
          <textarea
            id="modalReasonInput"
            name="reason"
            class="form-control form-control-sm"
            rows="3"
            maxlength="500"
            placeholder="Enter reason for audit log and vendor notification..."
          ></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-sm fw-semibold" id="modalSubmitBtn">Confirm</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  // Confirm prompt for Approve / Activate POST forms
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      var msg = form.getAttribute('data-confirm');
      if (msg && !window.confirm(msg)) {
        event.preventDefault();
      }
    });
  });

  // Populate Reject / Suspend reason modal
  var reasonModal = document.getElementById('vendorReasonModal');
  if (reasonModal) {
    reasonModal.addEventListener('show.bs.modal', function (event) {
      var trigger = event.relatedTarget;
      if (!trigger) {
        return;
      }
      var vendorId = trigger.getAttribute('data-vendor-id') || '';
      var vendorName = trigger.getAttribute('data-vendor-name') || 'this vendor';
      var action = trigger.getAttribute('data-action') || '';

      document.getElementById('modalVendorId').value = vendorId;
      document.getElementById('modalAction').value = action;
      document.getElementById('modalReasonInput').value = '';

      var titleEl = document.getElementById('vendorReasonModalLabel');
      var descEl = document.getElementById('modalDescription');
      var submitBtn = document.getElementById('modalSubmitBtn');

      if (action === 'reject') {
        titleEl.textContent = 'Reject Vendor Application';
        descEl.textContent = 'Are you sure you want to reject "' + vendorName + '"?';
        submitBtn.textContent = 'Reject Application';
        submitBtn.className = 'btn btn-sm btn-danger fw-semibold';
      } else {
        titleEl.textContent = 'Suspend Authorised Vendor';
        descEl.textContent = 'Are you sure you want to suspend "' + vendorName + '"? Their vendor login access will be blocked until re-activated.';
        submitBtn.textContent = 'Suspend Vendor';
        submitBtn.className = 'btn btn-sm btn-warning text-dark fw-semibold';
      }
    });
  }

  // Copy temporary password helper
  document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-copy-target');
      var el = targetId ? document.getElementById(targetId) : null;
      if (!el || !navigator.clipboard) {
        return;
      }
      navigator.clipboard.writeText(el.textContent.trim()).then(function () {
        var orig = btn.textContent;
        btn.textContent = 'Copied';
        setTimeout(function () {
          btn.textContent = orig;
        }, 1500);
      });
    });
  });
})();
</script>

<?php
if ($hasCentralFooter) {
    require_once $centralFooter;
} else {
    ?>
<footer class="py-3 mt-4 text-white" style="background-color:#0A3D8F; border-top:4px solid #FFDF00;">
  <div class="ref-container px-3 px-md-4 d-flex flex-column flex-md-row justify-content-between align-items-center gap-2 small">
    <div><strong>Aapla Sarthi</strong> &bull; One Card, Multiple Benefits &mdash; Har Kadam Aapke Saath</div>
    <div>Authorised Vendor Administration (Team F)</div>
  </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>
<?php
}