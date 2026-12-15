<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (is_logged_in()) {
        if (current_user_role() === 'vendor') {
            header('Location: dashboard.php', true, 302);
            exit;
        }
        deny_unauthorized_access(403, 'Access denied. Only Authorised Vendors may access the Vendor Portal.');
    }

    header('Location: login.php', true, 302);
    exit;
}

require_valid_csrf();

$isVendorSession = is_logged_in() && current_user_role() === 'vendor';
$rawUserId = $isVendorSession ? current_user_id() : null;
$userId = ($rawUserId !== null && is_numeric((string) $rawUserId) && (int) $rawUserId > 0)
    ? (int) $rawUserId
    : null;

if ($userId !== null) {
    try {
        $pdo = get_db_connection();

        $vendorStmt = $pdo->prepare(
            'SELECT id, vendor_code FROM vendors WHERE user_id = :user_id LIMIT 1'
        );
        $vendorStmt->execute([':user_id' => $userId]);
        $vendorRow = $vendorStmt->fetch();

        $recordId = $vendorRow ? (string) $vendorRow['id'] : (string) $userId;
        $newValues = $vendorRow
            ? ['vendor_code' => (string) $vendorRow['vendor_code'], 'event' => 'logout']
            : ['user_id' => $userId, 'event' => 'logout'];

        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        $requestMethod = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

        $auditStmt = $pdo->prepare(
            'INSERT INTO audit_logs
               (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
             VALUES
               (:user_id, "vendor_logout", "vendors", :record_id, NULL, :new_values, :ip_address, :user_agent, :request_method)'
        );
        $auditStmt->execute([
            ':user_id' => $userId,
            ':record_id' => $recordId,
            ':new_values' => json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip_address' => $ipAddress !== '' ? $ipAddress : null,
            ':user_agent' => $userAgent !== '' ? $userAgent : null,
            ':request_method' => $requestMethod !== '' ? $requestMethod : null,
        ]);
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Vendor Logout Audit] ' . $e->getMessage());
    }
}

logout_user();

start_secure_session();
regenerate_session_safely();
$_SESSION['vendor_auth_flash'] = [
    'type' => 'success',
    'message' => 'You have been logged out securely.',
];

header('Location: login.php', true, 303);
exit;