<?php
/**
 * Admin-only Private KYC Document Viewer for Team E Approvals.
 * Streams uploaded Aadhaar documents strictly from storage/private_docs/distributors/.
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$admin = dist_require_admin();
$distId = (int) dist_get('id', '0');
if ($distId <= 0) {
    http_response_code(400);
    exit('Invalid distributor ID.');
}

$kyc = dist_read_kyc_summary($distId);
$relPath = (string) ($kyc['aadhaar_doc_path'] ?? '');
if ($relPath === '') {
    http_response_code(404);
    exit('Aadhaar document not found for this application.');
}

$baseDir = realpath(dist_kyc_private_dir());
$targetFile = realpath(DIST_PROJECT_ROOT . '/' . ltrim($relPath, '/'));
if (
    $baseDir === false
    || $targetFile === false
    || !str_starts_with($targetFile, $baseDir . DIRECTORY_SEPARATOR)
    || !is_file($targetFile)
) {
    http_response_code(404);
    exit('KYC document file is unavailable.');
}

$ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
$mime = DistributorValidation::verifiedKycMime($ext, $targetFile);
if ($mime === null) {
    http_response_code(403);
    exit('Unsupported document format or content verification failed.');
}

dist_audit($pdo, 'admin_view_distributor_kyc', 'distributors', $distId, 'Viewed distributor Aadhaar KYC document', (int) $admin['id']);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($targetFile));
header('Content-Disposition: inline; filename="distributor_' . $distId . '_aadhaar.' . $ext . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
readfile($targetFile);
exit;
