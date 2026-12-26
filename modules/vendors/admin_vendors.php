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
 *   without clobbering Team A header styles.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/mail.php';

// This page can display one-time credentials: never let browsers/proxies cache it.
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

// Escaping helper fallback (some config files expose e(), others as_e()).
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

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
    error_log('[Aapla Sarthi Admin Vendors] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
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

function escape_like_term(string $term): string
{
    return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $term);
}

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

    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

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
 * Safety guard: a vendor application must never be able to reset, block or
 * reject a login that belongs to another platform role (e.g. an admin) just
 * because vendors.user_id / email / mobile points at it.
 */
function assert_user_is_vendor_only(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare(
        'SELECT r.name
         FROM user_roles ur
         INNER JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = :uid AND r.name <> "vendor"
         LIMIT 1'
    );
    $stmt->execute([':uid' => $userId]);
    $other = $stmt->fetchColumn();
    if ($other !== false) {
        throw new RuntimeException(
            'The linked login account belongs to another platform role (' . (string) $other . '); action blocked.'
        );
    }
}

function format_admin_date(?string $value, string $format): string
{
    $ts = $value !== null && $value !== '' ? strtotime($value) : false;
    return $ts === false ? '-' : date($format, $ts);
}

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
}

function dispatch_vendor_mailer_notification(PDO $pdo, array $vendor, string $action, ?string $activationUrl = null, string $reason = ''): array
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

        $statusMap = [
            'approve'  => 'approved',
            'reject'   => 'rejected',
            'suspend'  => 'suspended',
            'activate' => 'activated',
        ];
        $mailStatus = $statusMap[$action] ?? $action;
        $baseUrl = function_exists('app_config') ? app_config('url') : null;
        $loginUrl = (is_string($baseUrl) && $baseUrl !== '')
            ? rtrim($baseUrl, '/') . '/modules/vendors/login.php'
            : 'modules/vendors/login.php';

        $payload = [
            'id'               => (int) ($vendor['id'] ?? 0),
            'vendor_code'      => (string) ($vendor['vendor_code'] ?? ''),
            'business_name'    => (string) ($vendor['business_name'] ?? ''),
            'contact_person'   => (string) ($vendor['contact_person'] ?? ''),
            'contact_number'   => (string) ($vendor['contact_number'] ?? ''),
            'email'            => $recipientEmail,
            'rejection_reason' => $reason,
        ];

        if (function_exists('vendor_send_status_email')) {
            $ok = (bool) vendor_send_status_email($pdo, $payload, $mailStatus, [
                'vendor_code'    => (string) ($vendor['vendor_code'] ?? ''),
                'login_url'      => $loginUrl,
                'reason'         => $reason,
                'activation_url' => $activationUrl ?? '',
            ]);
            return [
                'dispatched' => $ok,
                'status_note' => $ok ? 'Confirmation email sent to ' . $recipientEmail . '.' : 'Status email could not be sent via SMTP.',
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
    $activationUrlForMailer = null;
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

            $randomDummyHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $vendorRoleId = ensure_vendor_role_id($pdo);

            $vendorEmailRaw = trim((string) ($vendor['email'] ?? ''));
            $vendorEmail = $vendorEmailRaw !== '' ? strtolower($vendorEmailRaw) : null;
            $vendorMobile = trim((string) $vendor['contact_number']);

            $linkedUserId = $vendor['user_id'] !== null ? (int) $vendor['user_id'] : null;
            $needsActivationToken = false;

            if ($linkedUserId !== null) {
                $userLock = $pdo->prepare('SELECT id, email, mobile, status FROM users WHERE id = :id LIMIT 1 FOR UPDATE');
                $userLock->execute([':id' => $linkedUserId]);
                $existingUser = $userLock->fetch();
                if (!$existingUser) {
                    $linkedUserId = null;
                } else {
                    if (in_array((string) $existingUser['status'], ['blocked', 'rejected'], true)) {
                        throw new RuntimeException('Cannot approve: the linked user account is blocked or rejected.');
                    }
                    assert_user_is_vendor_only($pdo, $linkedUserId);
                    if (in_array((string) $existingUser['status'], ['pending', 'inactive'], true)) {
                        $pdo->prepare('UPDATE users SET status = "pending" WHERE id = :id')
                            ->execute([':id' => $linkedUserId]);
                        $needsActivationToken = true;
                    }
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
                    if (in_array((string) $matchedUser['status'], ['blocked', 'rejected'], true)) {
                        throw new RuntimeException('Cannot approve: the matching user account is blocked or rejected.');
                    }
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

                    if (in_array((string) $matchedUser['status'], ['pending', 'inactive'], true)) {
                        $pdo->prepare('UPDATE users SET status = "pending" WHERE id = :id')
                            ->execute([':id' => $matchedId]);
                        $needsActivationToken = true;
                    }
                    $linkedUserId = $matchedId;
                } else {
                    $insertUser = $pdo->prepare(
                        'INSERT INTO users (email, mobile, password_hash, status)
                         VALUES (:email, :mobile, :password_hash, "pending")'
                    );
                    $insertUser->execute([
                        ':email' => $vendorEmail,
                        ':mobile' => $vendorMobile,
                        ':password_hash' => $randomDummyHash,
                    ]);
                    $linkedUserId = (int) $pdo->lastInsertId();
                    $needsActivationToken = true;
                }
            }

            $pdo->prepare(
                'INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
            )->execute([
                ':user_id' => $linkedUserId,
                ':role_id' => $vendorRoleId,
            ]);

            $activationToken = null;
            if ($needsActivationToken && function_exists('create_password_reset_token')) {
                $activationToken = create_password_reset_token($pdo, $linkedUserId, 48 * 3600, 'activation');
            }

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
                'Approved vendor "%s" (#%d). Assigned Vendor ID %s%s.',
                (string) $vendor['business_name'],
                $vendorId,
                $vendorCode,
                $activationToken !== null ? ' and issued one-time activation token' : ''
            );

            record_vendor_admin_audit($pdo, $adminUserId, 'approve_vendor', $vendorId, $previousValues, $newValues, $summary);

            $updatedVendorSnapshot = array_merge($vendor, $newValues);
            $activationRel = $activationToken !== null ? ('reset_password.php?token=' . urlencode($activationToken)) : null;
            $baseUrl = function_exists('app_config') ? app_config('url') : null;
            $activationUrl = $activationRel !== null
                ? ((is_string($baseUrl) && $baseUrl !== '') ? rtrim($baseUrl, '/') . '/' . $activationRel : '../../' . $activationRel)
                : null;
            $activationUrlForMailer = $activationUrl;
            $issuedCredentials = [
                'business_name' => (string) $vendor['business_name'],
                'vendor_code' => $vendorCode,
                'login_identifier' => $vendorEmail ?? $vendorMobile,
                'mobile' => $vendorMobile,
                'email' => $vendorEmail ?? '',
                'activation_link' => $activationUrl ?? '',
            ];
            $flashMessage = sprintf(
                'Vendor "%s" approved. Vendor ID %s generated.',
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
                assert_user_is_vendor_only($pdo, (int) $vendor['user_id']);
                $pdo->prepare('UPDATE users SET status = "rejected" WHERE id = :id')
                    ->execute([':id' => (int) $vendor['user_id']]);
                revoke_all_user_login_instances((int) $vendor['user_id'], null, $pdo);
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
                assert_user_is_vendor_only($pdo, (int) $vendor['user_id']);
                $pdo->prepare('UPDATE users SET status = "blocked" WHERE id = :id')
                    ->execute([':id' => (int) $vendor['user_id']]);
                revoke_all_user_login_instances((int) $vendor['user_id'], null, $pdo);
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
                assert_user_is_vendor_only($pdo, (int) $vendor['user_id']);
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

        if ($updatedVendorSnapshot !== null) {
            $mailResult = dispatch_vendor_mailer_notification($pdo, $updatedVendorSnapshot, $action, $activationUrlForMailer, $reason);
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
        $publicError = ($e instanceof RuntimeException && !($e instanceof PDOException))
            ? $e->getMessage()
            : 'Unable to update vendor status due to a database error.';
        if (!($e instanceof RuntimeException) || $e instanceof PDOException) {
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
// Render Shared Team A Header (when merged) or Fallback Layout
// ---------------------------------------------------------------------------
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$pageTitle = 'Admin Vendor Management - Aapla Sarthi';

if ($hasCentralHeader) {
    require_once $centralHeader;
    // Admin menu beside this page (Team G admin panel).
    if (is_file(__DIR__ . '/../admin/includes/layout_lib.php')) {
        require_once __DIR__ . '/../admin/includes/layout_lib.php';
        admin_embed_start('vendor_approvals', '../admin/');
    }
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#0B3D91">
  <title><?php echo e($pageTitle); ?></title>
</head>
<body class="av-body">
<header class="av-fallback-header">
  <div class="av-wrap av-fallback-header-inner">
    <a href="admin_vendors.php" class="av-fallback-brand">
      <strong>Aapla Sarthi</strong> &bull; Admin Vendor Management
    </a>
    <span class="av-pill av-pill-blue">
      Admin: <?php echo e((string) ($adminAccount['email'] ?? $adminAccount['mobile'] ?? ('#' . $adminUserId))); ?>
    </span>
  </div>
</header>
<main class="av-main">
<?php
}
?>

<style>
  :root {
    --av-blue: #0A3D8F;
    --av-blue-dark: #072C68;
    --av-yellow: #FFDF00;
    --av-green: #0E9F6E;
    --av-bg: #EDF1F8;
    --av-card: #FFFFFF;
    --av-text: #1A2540;
    --av-muted: #68748C;
    --av-border: #DDE4F0;
    --av-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }

  /* Keep Team A's header logo proportioned properly on nested module routes */
  .site-header .brand-logo {
    width: 238px;
    height: auto;
    max-height: 68px;
    object-fit: contain;
    flex-shrink: 0;
  }

  @media (max-width: 420px) {
    .site-header .brand-logo {
      width: 205px;
      max-height: 58px;
      height: auto;
    }
  }

  .av-body {
    margin: 0;
    background-color: var(--av-bg);
    color: var(--av-text);
    font-family: Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
  }

  .av-fallback-header {
    background: #FFFFFF;
    border-bottom: 3px solid var(--av-yellow);
    padding: 12px 0;
    box-shadow: 0 2px 8px rgba(0,0,0,0.06);
  }

  .av-fallback-header-inner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }

  .av-fallback-brand {
    color: var(--av-blue);
    text-decoration: none;
    font-size: 16px;
  }

  .av-main {
    background-color: var(--av-bg);
    color: var(--av-text);
    padding: <?php echo $hasCentralHeader ? '36px' : '24px'; ?> 16px 48px;
    box-sizing: border-box;
  }

  .av-main *,
  .av-main *::before,
  .av-main *::after,
  .av-modal-backdrop,
  .av-modal-backdrop *,
  .av-modal-backdrop *::before,
  .av-modal-backdrop *::after {
    box-sizing: border-box;
  }

  .av-wrap {
    max-width: 1280px;
    margin: 0 auto;
  }

  .av-card {
    background: var(--av-card);
    border: 1px solid var(--av-border);
    border-radius: 16px;
    box-shadow: var(--av-shadow);
    padding: 20px;
    margin-bottom: 20px;
  }

  .av-eyebrow {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--av-blue);
    margin-bottom: 4px;
  }

  .av-title {
    margin: 0 0 6px;
    font-size: 22px;
    font-weight: 800;
    color: var(--av-blue);
  }

  .av-section-h {
    margin: 0;
    font-size: 18px;
    font-weight: 800;
    color: var(--av-blue);
  }

  .av-muted {
    color: var(--av-muted);
    font-size: 13px;
  }

  .av-flex-between {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
  }

  .av-gap-2 {
    display: inline-flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
  }

  .av-pill {
    display: inline-block;
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
  }

  .av-pill-blue {
    background: #EEF4FF;
    color: var(--av-blue);
    border: 1px solid #CFDDF5;
  }

  .av-pill-gold {
    background: #FFF9DB;
    color: #8A6300;
    border: 1px solid #FFE58F;
  }

  .av-stats-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
  }

  .av-stat {
    display: block;
    text-decoration: none;
    color: inherit;
    background: #FFFFFF;
    border: 1px solid var(--av-border);
    border-radius: 14px;
    padding: 16px;
    transition: transform 0.15s ease, border-color 0.15s ease;
  }

  .av-stat:hover {
    transform: translateY(-2px);
    border-color: var(--av-blue);
  }

  .av-stat.active {
    border: 2px solid var(--av-blue);
    background: #F5F8FF;
  }

  .av-stat-label {
    font-size: 13px;
    font-weight: 600;
    color: var(--av-muted);
  }

  .av-stat-num {
    font-size: 28px;
    font-weight: 800;
    margin-top: 6px;
    color: var(--av-blue);
  }

  .av-filter-form {
    display: grid;
    grid-template-columns: 220px 1fr auto;
    gap: 12px;
    align-items: end;
  }

  .av-label {
    display: block;
    font-size: 12.5px;
    font-weight: 600;
    margin-bottom: 6px;
    color: var(--av-text);
  }

  .av-input,
  .av-select,
  .av-textarea {
    width: 100%;
    padding: 9px 12px;
    font-size: 14px;
    border: 1px solid #CBD5E1;
    border-radius: 8px;
    background: #FFFFFF;
    color: var(--av-text);
  }

  .av-input:focus,
  .av-select:focus,
  .av-textarea:focus {
    outline: none;
    border-color: var(--av-blue);
    box-shadow: 0 0 0 3px rgba(10, 61, 143, 0.12);
  }

  .av-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 8px 14px;
    font-size: 13px;
    font-weight: 600;
    border-radius: 8px;
    border: 1px solid transparent;
    cursor: pointer;
    text-decoration: none;
    line-height: 1.25;
  }

  .av-btn-primary {
    background: var(--av-blue);
    color: #FFFFFF;
  }

  .av-btn-primary:hover {
    background: var(--av-blue-dark);
  }

  .av-btn-secondary {
    background: #FFFFFF;
    color: #334155;
    border-color: #CBD5E1;
  }

  .av-btn-success {
    background: #15803D;
    color: #FFFFFF;
  }

  .av-btn-danger-outline {
    background: #FFFFFF;
    color: #B91C1C;
    border-color: #FCA5A5;
  }

  .av-btn-warn-outline {
    background: #FEF9C3;
    color: #854D0E;
    border-color: #FDE047;
  }

  .av-btn-danger {
    background: #DC2626;
    color: #FFFFFF;
  }

  .av-btn-warn {
    background: #EAB308;
    color: #1A2540;
  }

  .av-table-wrap {
    width: 100%;
    overflow-x: auto;
    margin-top: 14px;
  }

  .av-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13.5px;
  }

  .av-table th {
    text-align: left;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--av-muted);
    background: #F8FAFD;
    padding: 10px 12px;
    border-bottom: 1px solid var(--av-border);
    white-space: nowrap;
  }

  .av-table td {
    padding: 12px;
    border-bottom: 1px solid #EEF2F8;
    vertical-align: middle;
  }

  .av-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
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

  .av-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 12px;
    font-weight: 700;
    background: #EEF4FF;
    color: var(--av-blue);
    border: 1px solid #CFDDF5;
    border-radius: 8px;
    padding: 3px 8px;
    display: inline-block;
  }

  .av-alert {
    padding: 14px 16px;
    border-radius: 10px;
    margin-bottom: 20px;
    font-size: 14px;
  }

  .av-alert-success {
    background: #DCFCE7;
    color: #14532D;
    border: 1px solid #86EFAC;
  }

  .av-alert-danger {
    background: #FEE2E2;
    color: #7F1D1D;
    border: 1px solid #FCA5A5;
  }

  .av-cred-box {
    margin-top: 12px;
    padding: 14px;
    background: #F8FAFC;
    border: 1px dashed var(--av-blue);
    border-radius: 10px;
    color: var(--av-text);
  }

  .av-cred-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-top: 8px;
  }

  .av-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
    z-index: 9999;
  }

  .av-modal-backdrop.is-open {
    display: flex;
  }

  .av-modal-dialog {
    background: #FFFFFF;
    border-radius: 14px;
    max-width: 480px;
    width: 100%;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.25);
    overflow: hidden;
  }

  .av-modal-header,
  .av-modal-footer {
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }

  .av-modal-header {
    border-bottom: 1px solid var(--av-border);
  }

  .av-modal-body {
    padding: 16px 18px;
  }

  .av-modal-footer {
    border-top: 1px solid var(--av-border);
    justify-content: flex-end;
  }

  @media (max-width: 960px) {
    .av-stats-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .av-filter-form {
      grid-template-columns: 1fr;
    }
    .av-cred-grid {
      grid-template-columns: 1fr;
    }
  }
</style>

<div class="av-main">
  <div class="av-wrap">
    <div class="av-card">
      <div class="av-flex-between">
        <div>
          <div class="av-eyebrow">Admin Governance &bull; Authorised Vendor Module</div>
          <h1 class="av-title">Authorised Vendor Management &amp; Credential Issuance</h1>
          <p class="av-muted" style="margin:0;">
            Review vendor applications, generate cryptographically unique Vendor IDs, provision hashed credentials, and manage vendor lifecycle states.
          </p>
        </div>
        <div class="av-gap-2">
          <span class="av-pill av-pill-blue">RBAC: Admin Restricted</span>
          <span class="av-pill av-pill-gold">Commission-Based Vendor Role</span>
        </div>
      </div>
    </div>

    <?php if ($flash !== null): ?>
      <div class="av-alert av-alert-<?php echo ($flash['type'] ?? '') === 'danger' ? 'danger' : 'success'; ?>" role="alert">
        <div style="font-weight:600;"><?php echo e((string) ($flash['message'] ?? '')); ?></div>

        <?php if (!empty($flash['credentials']) && is_array($flash['credentials'])):
            $cred = $flash['credentials'];
        ?>
          <div class="av-cred-box">
            <div class="av-flex-between">
              <strong style="font-size:12px; text-transform:uppercase; color:var(--av-blue);">
                One-Time Provisioned Vendor Credentials (<?php echo e((string) ($cred['business_name'] ?? '')); ?>)
              </strong>
              <span class="av-pill av-pill-gold">Shown once &mdash; cleared on reload</span>
            </div>
            <div class="av-cred-grid">
              <div>
                <div class="av-muted">Assigned Vendor ID</div>
                <div style="font-weight:700; font-family:monospace; font-size:15px; margin-top:2px;">
                  <?php echo e((string) ($cred['vendor_code'] ?? '')); ?>
                </div>
              </div>
              <div>
                <div class="av-muted">Login Identifier</div>
                <div style="font-weight:600; margin-top:2px; word-break:break-word;">
                  <?php echo e((string) ($cred['login_identifier'] ?? '')); ?>
                </div>
              </div>
              <div>
                <div class="av-muted">Account Onboarding Link (48h Single-Use)</div>
                <div class="av-gap-2" style="margin-top:2px;">
                  <?php if (!empty($cred['activation_link'])): ?>
                    <code id="issuedActivationLink" style="font-size:12px; font-weight:600; word-break:break-all; color:var(--av-blue);"><?php echo e((string) $cred['activation_link']); ?></code>
                    <button type="button" class="av-btn av-btn-secondary" data-copy-target="issuedActivationLink">Copy</button>
                  <?php else: ?>
                    <span class="av-muted">Existing active credentials retained.</span>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <section class="av-stats-grid" aria-label="Vendor Status Summary Filters">
      <a href="<?php echo e(admin_vendors_url(['status' => '', 'page' => 1])); ?>" class="av-stat <?php echo $statusFilter === '' ? 'active' : ''; ?>">
        <div class="av-stat-label">All Vendors</div>
        <div class="av-stat-num"><?php echo e((string) ((int) $statusCounts['total_all'])); ?></div>
      </a>
      <a href="<?php echo e(admin_vendors_url(['status' => 'pending', 'page' => 1])); ?>" class="av-stat <?php echo $statusFilter === 'pending' ? 'active' : ''; ?>">
        <div class="av-stat-label" style="color:#92400E;">Pending Review</div>
        <div class="av-stat-num" style="color:#92400E;"><?php echo e((string) ((int) $statusCounts['total_pending'])); ?></div>
      </a>
      <a href="<?php echo e(admin_vendors_url(['status' => 'approved', 'page' => 1])); ?>" class="av-stat <?php echo $statusFilter === 'approved' ? 'active' : ''; ?>">
        <div class="av-stat-label" style="color:#065F46;">Approved &amp; Active</div>
        <div class="av-stat-num" style="color:#065F46;"><?php echo e((string) ((int) $statusCounts['total_approved'])); ?></div>
      </a>
      <a href="<?php echo e(admin_vendors_url(['status' => 'rejected', 'page' => 1])); ?>" class="av-stat <?php echo $statusFilter === 'rejected' ? 'active' : ''; ?>">
        <div class="av-stat-label" style="color:#991B1B;">Rejected</div>
        <div class="av-stat-num" style="color:#991B1B;"><?php echo e((string) ((int) $statusCounts['total_rejected'])); ?></div>
      </a>
      <a href="<?php echo e(admin_vendors_url(['status' => 'suspended', 'page' => 1])); ?>" class="av-stat <?php echo $statusFilter === 'suspended' ? 'active' : ''; ?>">
        <div class="av-stat-label" style="color:#374151;">Suspended</div>
        <div class="av-stat-num" style="color:#374151;"><?php echo e((string) ((int) $statusCounts['total_suspended'])); ?></div>
      </a>
    </section>

    <section class="av-card" aria-label="Search and Filter Vendors">
      <form method="get" action="admin_vendors.php" class="av-filter-form">
        <div>
          <label for="status" class="av-label">Status Filter</label>
          <select id="status" name="status" class="av-select">
            <option value="">All Statuses</option>
            <?php foreach (ADMIN_VENDORS_ALLOWED_STATUSES as $st): ?>
              <option value="<?php echo e($st); ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>>
                <?php echo e(ucfirst($st)); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="q" class="av-label">Search Applicant / Vendor</label>
          <input
            type="search"
            id="q"
            name="q"
            class="av-input"
            maxlength="100"
            value="<?php echo e($searchQuery); ?>"
            placeholder="Vendor ID, business name, category, contact person, mobile, email or pincode"
          >
        </div>
        <div class="av-gap-2">
          <button type="submit" class="av-btn av-btn-primary">Apply Filter</button>
          <?php if ($statusFilter !== '' || $searchQuery !== ''): ?>
            <a href="admin_vendors.php" class="av-btn av-btn-secondary">Clear</a>
          <?php endif; ?>
        </div>
      </form>
    </section>

    <section class="av-card" aria-label="Vendor Applicant Listings">
      <div class="av-flex-between">
        <h2 class="av-section-h">
          Vendor Applications
          <?php if ($statusFilter !== ''): ?>
            <span class="av-muted">&middot; <?php echo e(ucfirst($statusFilter)); ?></span>
          <?php endif; ?>
        </h2>
        <span class="av-muted">
          Showing <?php echo e((string) count($vendors)); ?> of <?php echo e((string) $totalMatched); ?> matching record(s)
        </span>
      </div>

      <?php if ($vendors === []): ?>
        <div style="text-align:center; padding:40px 16px; margin-top:14px; border:1px solid var(--av-border); border-radius:10px; background:#F8FAFC;">
          <div style="font-weight:600; margin-bottom:4px;">No Authorised Vendor records match the current filter.</div>
          <div class="av-muted">Adjust your search criteria or switch status tabs above.</div>
        </div>
      <?php else: ?>
        <div class="av-table-wrap">
          <table class="av-table">
            <thead>
              <tr>
                <th>Vendor ID</th>
                <th>Business &amp; Category</th>
                <th>Contact Details</th>
                <th>Pincode</th>
                <th>Applied On</th>
                <th>Status</th>
                <th style="text-align:right;">Admin Actions</th>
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
                      <span class="av-code"><?php echo e((string) $v['vendor_code']); ?></span>
                    <?php else: ?>
                      <span class="av-muted">Pending ID</span>
                    <?php endif; ?>
                    <div class="av-muted" style="margin-top:4px;">Record #<?php echo e((string) $vId); ?></div>
                  </td>
                  <td style="max-width:280px;">
                    <div style="font-weight:700; word-break:break-word;"><?php echo e((string) $v['business_name']); ?></div>
                    <div class="av-muted" style="word-break:break-word;"><?php echo e((string) ($v['business_category'] ?: 'Uncategorized')); ?></div>
                    <details style="margin-top:6px;">
                      <summary style="font-size:12px; color:var(--av-blue); cursor:pointer;">View full details</summary>
                      <div class="av-muted" style="margin-top:6px; padding:8px; background:#F8FAFC; border:1px solid var(--av-border); border-radius:8px;">
                        <div><strong>Address:</strong> <?php echo e((string) $v['address']); ?></div>
                        <?php if (!empty($v['alternate_number'])): ?>
                          <div><strong>Alt. Contact:</strong> <?php echo e((string) $v['alternate_number']); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($v['rejection_reason'])): ?>
                          <div style="color:#B91C1C; margin-top:4px;"><strong>Note / Reason:</strong> <?php echo e((string) $v['rejection_reason']); ?></div>
                        <?php endif; ?>
                      </div>
                    </details>
                  </td>
                  <td>
                    <div style="font-weight:600;"><?php echo e((string) $v['contact_person']); ?></div>
                    <div style="font-size:13px;"><?php echo e((string) $v['contact_number']); ?></div>
                    <?php if (!empty($v['email'])): ?>
                      <div class="av-muted" style="word-break:break-word;"><?php echo e((string) $v['email']); ?></div>
                    <?php endif; ?>
                  </td>
                  <td><strong><?php echo e((string) $v['pincode']); ?></strong></td>
                  <td style="white-space:nowrap;">
                    <div><?php echo e(format_admin_date($v['application_date'] ?? null, 'd M Y')); ?></div>
                    <div class="av-muted"><?php echo e(format_admin_date($v['application_date'] ?? null, 'h:i A')); ?></div>
                  </td>
                  <td>
                    <span class="av-badge <?php echo e($state['badge_class']); ?>"><?php echo e($state['label']); ?></span>
                    <?php if (!empty($v['user_account_status'])): ?>
                      <div class="av-muted" style="margin-top:4px;">Login: <?php echo e(ucfirst((string) $v['user_account_status'])); ?></div>
                    <?php endif; ?>
                  </td>
                  <td style="text-align:right;">
                    <div class="av-gap-2" style="justify-content:flex-end;">
                      <?php if (in_array('approve', $actions, true)): ?>
                        <form method="post" action="admin_vendors.php" style="display:inline;" data-confirm="Approve <?php echo e((string) $v['business_name']); ?>, generate a unique Vendor ID, and issue new login credentials?">
                          <?php echo csrf_input(); ?>
                          <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                          <input type="hidden" name="action" value="approve">
                          <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                          <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                          <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                          <button type="submit" class="av-btn av-btn-success">Approve</button>
                        </form>
                      <?php endif; ?>

                      <?php if (in_array('activate', $actions, true)): ?>
                        <form method="post" action="admin_vendors.php" style="display:inline;" data-confirm="Re-activate <?php echo e((string) $v['business_name']); ?>?">
                          <?php echo csrf_input(); ?>
                          <input type="hidden" name="vendor_id" value="<?php echo e((string) $vId); ?>">
                          <input type="hidden" name="action" value="activate">
                          <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
                          <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
                          <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">
                          <button type="submit" class="av-btn av-btn-primary">Activate</button>
                        </form>
                      <?php endif; ?>

                      <?php if (in_array('reject', $actions, true)): ?>
                        <button
                          type="button"
                          class="av-btn av-btn-danger-outline"
                          data-open-reason-modal="1"
                          data-vendor-id="<?php echo e((string) $vId); ?>"
                          data-vendor-name="<?php echo e((string) $v['business_name']); ?>"
                          data-action="reject"
                        >Reject</button>
                      <?php endif; ?>

                      <?php if (in_array('suspend', $actions, true)): ?>
                        <button
                          type="button"
                          class="av-btn av-btn-warn-outline"
                          data-open-reason-modal="1"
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

        <?php if ($totalPages > 1): ?>
          <div class="av-flex-between" style="margin-top:16px; padding-top:14px; border-top:1px solid var(--av-border);">
            <div class="av-muted">Page <?php echo e((string) $currentPage); ?> of <?php echo e((string) $totalPages); ?></div>
            <div class="av-gap-2">
              <?php if ($currentPage > 1): ?>
                <a class="av-btn av-btn-secondary" href="<?php echo e(admin_vendors_url(['page' => $currentPage - 1])); ?>">&larr; Previous</a>
              <?php endif; ?>
              <?php if ($currentPage < $totalPages): ?>
                <a class="av-btn av-btn-secondary" href="<?php echo e(admin_vendors_url(['page' => $currentPage + 1])); ?>">Next &rarr;</a>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="av-card" aria-label="Recent Vendor Governance Audit Logs">
      <div class="av-flex-between">
        <div>
          <div class="av-eyebrow">Immutable Governance Trail</div>
          <h2 class="av-section-h">Recent Vendor Admin Activity</h2>
        </div>
        <span class="av-muted">Logged in <code>audit_logs</code></span>
      </div>

      <?php if ($recentAudits === []): ?>
        <p class="av-muted" style="margin:12px 0 0;">No vendor administrative audit actions have been recorded yet.</p>
      <?php else: ?>
        <div class="av-table-wrap">
          <table class="av-table">
            <thead>
              <tr>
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
                  <td style="white-space:nowrap;"><?php echo e(format_admin_date($audit['created_at'] ?? null, 'd M Y, H:i:s')); ?></td>
                  <td><span class="av-pill av-pill-blue"><?php echo e((string) $audit['action']); ?></span></td>
                  <td>Vendor #<?php echo e((string) ($audit['record_id'] ?? '-')); ?></td>
                  <td style="word-break:break-word;"><?php echo e((string) ($audit['actor_email'] ?? $audit['actor_mobile'] ?? 'Admin')); ?></td>
                  <td style="font-family:monospace;"><?php echo e((string) ($audit['ip_address'] ?? '-')); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>

<!-- Modal for Reject / Suspend with Optional Reason -->
<div class="av-modal-backdrop" id="vendorReasonModal" tabindex="-1" aria-hidden="true">
  <div class="av-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="vendorReasonModalLabel">
    <form method="post" action="admin_vendors.php">
      <?php echo csrf_input(); ?>
      <input type="hidden" name="vendor_id" id="modalVendorId" value="">
      <input type="hidden" name="action" id="modalAction" value="">
      <input type="hidden" name="return_status" value="<?php echo e($statusFilter); ?>">
      <input type="hidden" name="return_q" value="<?php echo e($searchQuery); ?>">
      <input type="hidden" name="return_page" value="<?php echo e((string) $currentPage); ?>">

      <div class="av-modal-header">
        <strong id="vendorReasonModalLabel" style="font-size:16px; color:var(--av-blue);">Confirm Vendor Action</strong>
        <button type="button" class="av-btn av-btn-secondary" id="modalCloseBtn" aria-label="Close">&times;</button>
      </div>
      <div class="av-modal-body">
        <p class="av-muted" id="modalDescription" style="margin:0 0 12px;"></p>
        <label for="modalReasonInput" class="av-label">Reason / Admin Note (Optional)</label>
        <textarea
          id="modalReasonInput"
          name="reason"
          class="av-textarea"
          rows="3"
          maxlength="500"
          placeholder="Enter reason for audit log and vendor notification..."
        ></textarea>
      </div>
      <div class="av-modal-footer">
        <button type="button" class="av-btn av-btn-secondary" id="modalCancelBtn">Cancel</button>
        <button type="submit" class="av-btn av-btn-danger" id="modalSubmitBtn">Confirm</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      var msg = form.getAttribute('data-confirm');
      if (msg && !window.confirm(msg)) {
        event.preventDefault();
      }
    });
  });

  var modal = document.getElementById('vendorReasonModal');
  var closeBtn = document.getElementById('modalCloseBtn');
  var cancelBtn = document.getElementById('modalCancelBtn');

  function closeReasonModal() {
    if (modal) {
      modal.classList.remove('is-open');
      modal.setAttribute('aria-hidden', 'true');
    }
  }

  document.querySelectorAll('[data-open-reason-modal]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!modal) return;
      var vendorId = btn.getAttribute('data-vendor-id') || '';
      var vendorName = btn.getAttribute('data-vendor-name') || 'this vendor';
      var action = btn.getAttribute('data-action') || '';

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
        submitBtn.className = 'av-btn av-btn-danger';
      } else {
        titleEl.textContent = 'Suspend Authorised Vendor';
        descEl.textContent = 'Are you sure you want to suspend "' + vendorName + '"? Their vendor login access will be blocked until re-activated.';
        submitBtn.textContent = 'Suspend Vendor';
        submitBtn.className = 'av-btn av-btn-warn';
      }

      modal.classList.add('is-open');
      modal.setAttribute('aria-hidden', 'false');
    });
  });

  if (closeBtn) closeBtn.addEventListener('click', closeReasonModal);
  if (cancelBtn) cancelBtn.addEventListener('click', closeReasonModal);
  if (modal) {
    modal.addEventListener('click', function (e) {
      if (e.target === modal) closeReasonModal();
    });
  }

  document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-copy-target');
      var el = targetId ? document.getElementById(targetId) : null;
      if (!el || !navigator.clipboard) return;
      navigator.clipboard.writeText(el.textContent.trim()).then(function () {
        var orig = btn.textContent;
        btn.textContent = 'Copied';
        setTimeout(function () { btn.textContent = orig; }, 1500);
      });
    });
  });
})();
</script>

<?php
if ($hasCentralFooter) {
    if (function_exists('admin_embed_end')) {
        admin_embed_end('../admin/');
    }
    require_once $centralFooter;
} else {
    ?>
</main>
<footer style="padding:14px 16px; background:#0A3D8F; color:#FFFFFF; border-top:4px solid #FFDF00; font-size:13px;">
  <div class="av-wrap av-flex-between">
    <div><strong>Aapla Sarthi</strong> &bull; One Card, Multiple Benefits &mdash; Har Kadam Aapke Saath</div>
    <div>Authorised Vendor Administration (Team F)</div>
  </div>
</footer>
</body>
</html>
<?php
}