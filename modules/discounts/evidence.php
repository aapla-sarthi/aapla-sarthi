<?php
/**
 * Authorized Discount Receipt Evidence Viewer
 * Serves uploaded JPG/PNG/PDF invoice evidence stored in storage/private_docs/
 * only to the submitting/linked Member, linked ASP, or Admin.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';

ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

require_role(['admin', 'asp', 'member']);

$txIdRaw = $_GET['transaction_id'] ?? '';
if (!is_string($txIdRaw) || preg_match('/\A[1-9][0-9]{0,19}\z/', $txIdRaw) !== 1) {
    http_response_code(400);
    exit('Invalid transaction identifier.');
}

$pdo = get_db_connection();
$stmt = $pdo->prepare(
    'SELECT dt.id, dt.entered_by, dt.member_id, dt.asp_id,
            dp.member_id AS purchase_member_id, dp.asp_id AS purchase_asp_id,
            e.receipt_filename, e.receipt_storage_reference, e.receipt_mime_type,
            m.user_id AS member_user_id, sp.user_id AS asp_user_id
     FROM discount_transactions dt
     JOIN discount_purchases dp ON dp.purchase_id = dt.purchase_id
     JOIN discount_submission_evidence e ON e.transaction_id = dt.id
     LEFT JOIN members m ON m.id = dp.member_id
     LEFT JOIN service_providers sp ON sp.id = dp.asp_id
     WHERE dt.id = CAST(:id AS UNSIGNED)
     LIMIT 1'
);
$stmt->execute(['id' => $txIdRaw]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row || empty($row['receipt_storage_reference'])) {
    http_response_code(404);
    exit('Evidence file not found.');
}

$uid = (int) current_user_id();
$role = (string) current_user_role();
$allowed = match ($role) {
    'admin' => true,
    'member' => !empty($row['member_user_id']) && (int) $row['member_user_id'] === $uid,
    'asp' => !empty($row['asp_user_id']) && (int) $row['asp_user_id'] === $uid,
    default => false,
};

if (!$allowed) {
    if (function_exists('security_log_event')) {
        security_log_event('discount_evidence_access_denied', 'discounts', 'HIGH', 'Unauthorized discount evidence download blocked', $uid, [], true);
    }
    http_response_code(403);
    exit('You are not authorized to access this evidence file.');
}

$basePrivate = realpath((string) app_config('paths.private_docs', dirname(__DIR__, 2) . '/storage/private_docs'));
$relPath = ltrim(str_replace('\\', '/', (string) $row['receipt_storage_reference']), '/');
if ($basePrivate === false || $relPath === '' || str_contains($relPath, '..')) {
    http_response_code(404);
    exit('Evidence file unavailable.');
}

$fullPath = realpath($basePrivate . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
$normalizedBase = rtrim($basePrivate, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if ($fullPath === false || !str_starts_with($fullPath, $normalizedBase) || !is_file($fullPath)) {
    http_response_code(404);
    exit('Evidence file unavailable.');
}

$allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'];
$mime = (string) ($row['receipt_mime_type'] ?? '');
if (!in_array($mime, $allowedMimes, true)) {
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($fullPath);
    $mime = in_array($detected, $allowedMimes, true) ? $detected : 'application/octet-stream';
}

$safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) ($row['receipt_filename'] ?: 'evidence'));
if (function_exists('log_audit')) {
    log_audit($pdo, 'view_discount_evidence', 'discount_transactions', (string) $safeName, 'Served evidence via role=' . $role);
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($fullPath));
header('Content-Disposition: inline; filename="' . $safeName . '"');
readfile($fullPath);
exit;
