<?php
/**
 * Aapla Sarthi — Authenticated Vendor Customer Photo Controller (VULN-09 / MON-03).
 *
 * Replaces public image exposure with authenticated vendor-ownership or admin checks.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

require_role(['vendor', 'admin'], 'login.php');

$pdo = get_db_connection();
$actorUid = (int) current_user_id();
$actorRole = (string) current_user_role();

$memberIdParam = filter_input(INPUT_GET, 'member_id', FILTER_VALIDATE_INT);
$memberId = ($memberIdParam !== false && $memberIdParam !== null && $memberIdParam > 0) ? (int) $memberIdParam : 0;
if ($memberId <= 0) {
    http_response_code(400);
    exit('Valid member identifier required.');
}

if ($actorRole === 'admin') {
    $stmt = $pdo->prepare('SELECT photograph_path FROM members WHERE id = :mid LIMIT 1');
    $stmt->execute([':mid' => $memberId]);
    $relPath = $stmt->fetchColumn();
} else {
    $vStmt = $pdo->prepare(
        'SELECT id FROM vendors WHERE user_id = :uid AND approval_status = "approved" AND activation_status = "active" LIMIT 1'
    );
    $vStmt->execute([':uid' => $actorUid]);
    $vendorId = (int) ($vStmt->fetchColumn() ?: 0);
    if ($vendorId <= 0) {
        if (function_exists('log_system_event')) {
            log_system_event($pdo, 'vendor_photo_ineligible_denied', 'vendors', 'Ineligible vendor #' . $actorUid . ' requested member #' . $memberId . ' photo', $actorUid);
        }
        deny_unauthorized_access(403, 'Vendor account is not active.');
    }

    $stmt = $pdo->prepare(
        'SELECT m.photograph_path
         FROM members m
         WHERE m.id = :mid
           AND (m.vendor_id = :vid1 OR EXISTS (
               SELECT 1 FROM member_registrations mr WHERE mr.member_id = m.id AND mr.vendor_id = :vid2
           ))
         LIMIT 1'
    );
    $stmt->execute([':mid' => $memberId, ':vid1' => $vendorId, ':vid2' => $vendorId]);
    $relPath = $stmt->fetchColumn();
}

if ($relPath === false) {
    if (function_exists('log_system_event')) {
        log_system_event($pdo, 'vendor_photo_idor_denied', 'vendors', 'Blocked ' . $actorRole . ' #' . $actorUid . ' reading customer photo for member #' . $memberId, $actorUid);
    }
    deny_unauthorized_access(403, 'Access denied.');
}

$cleanRel = ltrim(str_replace('\\', '/', trim((string) $relPath)), '/');
if ($cleanRel === '' || str_contains($cleanRel, '..') || str_contains($cleanRel, "\0")) {
    http_response_code(404);
    exit('Photo not found.');
}

$rootAbs = realpath(__DIR__ . '/../..');
$allowedRoots = array_filter([
    realpath(__DIR__ . '/../../storage/vendor_member_photos'),
    realpath(__DIR__ . '/../../storage/private_docs/members'),
    realpath(__DIR__ . '/../../assets/uploads/members'),
]);
$fileAbs = $rootAbs ? realpath($rootAbs . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel)) : false;

$contained = false;
if ($fileAbs && is_file($fileAbs) && is_readable($fileAbs)) {
    foreach ($allowedRoots as $baseDir) {
        if ($baseDir && str_starts_with($fileAbs, $baseDir . DIRECTORY_SEPARATOR)) {
            $contained = true;
            break;
        }
    }
}

if (!$contained) {
    http_response_code(404);
    exit('Photo not found.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = strtolower((string) $finfo->file($fileAbs));
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(403);
    exit('Unsupported photo format.');
}

if (function_exists('log_audit')) {
    log_audit($pdo, 'view_vendor_customer_photo', 'vendors', $memberId, 'Served customer photograph via role=' . $actorRole);
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($fileAbs));
header('Content-Disposition: inline; filename="customer-photo-' . $memberId . '"');
readfile($fileAbs);
exit;
