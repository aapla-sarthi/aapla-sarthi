<?php
/**
 * Aapla Sarthi — Authenticated / Token-Authorized Member Photo Controller (VULN-08 / MON-03).
 *
 * Serves member photographs stored outside public web paths (or protected legacy paths)
 * only after strict authentication + ownership/role authorization OR active QR token validation.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_payments.php';

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$token = is_string($_GET['token'] ?? null) ? trim((string) $_GET['token']) : '';
$memberIdParam = filter_input(INPUT_GET, 'member_id', FILTER_VALIDATE_INT);
$memberId = ($memberIdParam !== false && $memberIdParam !== null && $memberIdParam > 0) ? (int) $memberIdParam : 0;

if ($token === '') {
    require_login('login.php');
}

try {
    $pdo = get_db_connection();
} catch (Throwable $e) {
    error_log('[Cards Photo] DB connection error: ' . $e->getMessage());
    http_response_code(503);
    exit('Service temporarily unavailable.');
}
$relPath = '';
$actorUid = is_logged_in() && is_numeric((string) current_user_id()) ? (int) current_user_id() : null;
$actorRole = is_logged_in() ? (string) current_user_role() : 'public_qr';

if ($token !== '') {
    if (!preg_match('/^[A-Fa-f0-9]{16,128}$/D', $token)) {
        http_response_code(400);
        exit('Invalid verification token.');
    }

    $stmt = $pdo->prepare(
        "SELECT mc.id, mc.card_type, mc.status, mc.payment_date, mc.activation_date, mc.expiry_date,
                m.id AS member_id, m.status AS member_status, m.photograph_path,
                mr.status AS registration_status, mr.amount,
                EXISTS (
                    SELECT 1 FROM payments pr
                    WHERE pr.registration_id = mr.id
                      AND pr.gateway IN ('Razorpay', 'Razorpay-renewal')
                      AND pr.verification_status = 'verified'
                      AND pr.status = 'refunded'
                ) AS has_full_refund
         FROM member_cards mc
         INNER JOIN members m ON m.id = mc.member_id
         INNER JOIN member_registrations mr ON mr.id = mc.registration_id AND mr.member_id = m.id
         WHERE mc.verification_token = :token
           AND mr.registration_type <> 'health_awareness'
         LIMIT 1"
    );
    $stmt->execute([':token' => $token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $today = date('Y-m-d');
    $nowDt = date('Y-m-d H:i:s');
    $diagnostic = ($row['card_type'] ?? '') === 'diagnostic';
    $eligible = is_array($row)
        && ($row['registration_status'] ?? '') === 'successful'
        && empty($row['has_full_refund'])
        && in_array((string) ($row['member_status'] ?? ''), ['approved', 'active'], true)
        && ($diagnostic ? ((float) ($row['amount'] ?? 1) === 0.0) : (!empty($row['payment_date']) && (float) ($row['amount'] ?? 0) > 0))
        && !empty($row['activation_date'])
        && !empty($row['expiry_date'])
        && (string) $row['expiry_date'] >= $today
        && (string) $row['activation_date'] <= $nowDt
        && ((string) ($row['status'] ?? '') === 'active'
            || ($diagnostic && in_array((string) ($row['status'] ?? ''), ['pending', 'inactive', 'active'], true)));

    if (!$eligible) {
        if (function_exists('log_system_event')) {
            log_system_event($pdo, 'member_photo_token_denied', 'cards', 'Denied member photo lookup for invalid/inactive verification token', $actorUid);
        }
        http_response_code(403);
        exit('Photo unavailable.');
    }

    $memberId = (int) $row['member_id'];
    $relPath = (string) ($row['photograph_path'] ?? '');
} else {
    $actorUid = (int) current_user_id();
    $actorRole = (string) current_user_role();

    if ($memberId <= 0 && $actorRole === 'member') {
        $own = $pdo->prepare('SELECT id, photograph_path FROM members WHERE user_id = :uid LIMIT 1');
        $own->execute([':uid' => $actorUid]);
        $ownRow = $own->fetch(PDO::FETCH_ASSOC);
        if (!$ownRow) {
            http_response_code(404);
            exit('Member photo not found.');
        }
        $memberId = (int) $ownRow['id'];
        $relPath = (string) ($ownRow['photograph_path'] ?? '');
    } else {
        if ($memberId <= 0) {
            http_response_code(400);
            exit('Member reference required.');
        }

        if ($actorRole === 'admin') {
            $s = $pdo->prepare('SELECT photograph_path FROM members WHERE id = :mid LIMIT 1');
            $s->execute([':mid' => $memberId]);
            $relPath = (string) ($s->fetchColumn() ?: '');
        } elseif ($actorRole === 'member') {
            $s = $pdo->prepare('SELECT photograph_path FROM members WHERE id = :mid AND user_id = :uid LIMIT 1');
            $s->execute([':mid' => $memberId, ':uid' => $actorUid]);
            $val = $s->fetchColumn();
            if ($val === false) {
                if (function_exists('log_system_event')) {
                    log_system_event($pdo, 'member_photo_idor_denied', 'cards', 'Blocked member #' . $actorUid . ' reading member #' . $memberId . ' photo', $actorUid);
                }
                deny_unauthorized_access(403, 'Access denied.');
            }
            $relPath = (string) $val;
        } elseif ($actorRole === 'vendor') {
            $s = $pdo->prepare(
                'SELECT m.photograph_path
                 FROM members m
                 INNER JOIN vendors v ON v.user_id = :uid AND v.approval_status = "approved" AND v.activation_status = "active"
                 WHERE m.id = :mid
                   AND (m.vendor_id = v.id OR EXISTS (
                       SELECT 1 FROM member_registrations mr WHERE mr.member_id = m.id AND mr.vendor_id = v.id
                   ))
                 LIMIT 1'
            );
            $s->execute([':mid' => $memberId, ':uid' => $actorUid]);
            $val = $s->fetchColumn();
            if ($val === false) {
                if (function_exists('log_system_event')) {
                    log_system_event($pdo, 'member_photo_vendor_denied', 'cards', 'Blocked vendor #' . $actorUid . ' reading unrelated member #' . $memberId . ' photo', $actorUid);
                }
                deny_unauthorized_access(403, 'Access denied.');
            }
            $relPath = (string) $val;
        } else {
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'member_photo_role_denied', 'cards', 'Blocked role ' . $actorRole . ' reading member #' . $memberId . ' photo', $actorUid);
            }
            deny_unauthorized_access(403, 'Access denied.');
        }
    }
}

$cleanRel = ltrim(str_replace('\\', '/', trim($relPath)), '/');
if ($cleanRel === '' || str_contains($cleanRel, '..') || str_contains($cleanRel, "\0")) {
    http_response_code(404);
    exit('Photo not found.');
}

$rootAbs = realpath(PROJECT_ROOT);
$allowedRoots = array_filter([
    realpath(PROJECT_ROOT . '/storage/private_docs/members'),
    realpath(PROJECT_ROOT . '/assets/uploads/members'),
    realpath(PROJECT_ROOT . '/storage/vendor_member_photos'),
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
$allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
if (!in_array($mime, $allowedMimes, true)) {
    http_response_code(403);
    exit('Unsupported photo format.');
}

if (function_exists('log_audit') && $actorUid !== null) {
    log_audit($pdo, 'view_member_photo', 'members', $memberId, 'Served member photograph via role=' . $actorRole);
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($fileAbs));
header('Content-Disposition: inline; filename="member-photo-' . $memberId . '"');
readfile($fileAbs);
exit;
