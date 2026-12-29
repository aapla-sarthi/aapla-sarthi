<?php
/**
 * Aapla Sarthi - Protected Free Health Awareness Card PDF Download (Team B)
 *
 * Serves PDFs stored outside public assets via session-scoped download token
 * (or authenticated Admin access), preventing unauthenticated PII enumeration.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$code  = is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';
$token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';

if ($code === '' || !preg_match('/^[A-Za-z0-9_-]{4,40}$/', $code)) {
    http_response_code(400);
    exit('Invalid awareness card reference.');
}

$isAdmin = is_logged_in() && current_user_role() === 'admin';
$sessionToken = $_SESSION['cards_awareness_downloads'][$code] ?? null;
$tokenAuthorized = is_string($sessionToken) && $sessionToken !== '' && $token !== '' && hash_equals($sessionToken, $token);

if (!$isAdmin && !$tokenAuthorized) {
    if (function_exists('security_log_event')) {
        security_log_event('awareness_card_access_denied', 'cards', 'MEDIUM', 'Denied awareness card download for code=' . $code, null);
    }
    http_response_code(403);
    exit('Download authorization expired or unavailable. Please check your email for your PDF card.');
}

try {
    $pdo = get_db_connection();
    $stmt = $pdo->prepare(
        'SELECT card_pdf_path FROM health_awareness_registrations WHERE survey_code = :code LIMIT 1'
    );
    $stmt->execute([':code' => $code]);
    $relPath = $stmt->fetchColumn();
} catch (Throwable $e) {
    error_log('[Cards Awareness Download] DB error: ' . $e->getMessage());
    http_response_code(503);
    exit('Service temporarily unavailable.');
}

if (!is_string($relPath) || trim($relPath) === '') {
    http_response_code(404);
    exit('PDF card not available.');
}

$rootAbs = realpath(PROJECT_ROOT);
$fileAbs = realpath(PROJECT_ROOT . '/' . ltrim(str_replace('\\', '/', trim($relPath)), '/'));
$allowed = $rootAbs && $fileAbs && is_file($fileAbs) && (
    str_starts_with($fileAbs, $rootAbs . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'private_docs' . DIRECTORY_SEPARATOR . 'awareness' . DIRECTORY_SEPARATOR)
    || str_starts_with($fileAbs, $rootAbs . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'cards' . DIRECTORY_SEPARATOR . 'awareness' . DIRECTORY_SEPARATOR)
);

if (!$allowed) {
    http_response_code(404);
    exit('PDF file not found.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($fileAbs);
if ($mime !== 'application/pdf') {
    http_response_code(403);
    exit('Invalid document format.');
}

$safeName = preg_replace('/[^A-Za-z0-9_-]/', '_', $code) . '.pdf';
if (function_exists('log_audit')) {
    log_audit($pdo, 'download_awareness_card_pdf', 'health_awareness_registrations', $code, 'Served free health awareness PDF');
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . (string) filesize($fileAbs));
header('X-Content-Type-Options: nosniff');
readfile($fileAbs);
exit;
