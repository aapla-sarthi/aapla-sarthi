<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Use the discount entry form.');
}
try {
    require_once __DIR__ . '/../../config/auth.php';
    ini_set('display_errors', '0');
    header('Referrer-Policy: no-referrer');
    require_once __DIR__ . '/workflow/entry_controller.php';
    require_role(['member', 'asp']);
    if (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf_token($_POST['csrf_token'])) {
        throw new D\SubmissionRejected('FORBIDDEN');
    }
    $issueGrant = ($_POST['action'] ?? null) === 'issue_form_token';
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;
    $maxWireBytes = $isMultipart ? (5 * 1024 * 1024 + 65536) : 32768;
    $wireLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($wireLength !== null && (preg_match('/\A[0-9]+\z/', (string) $wireLength) !== 1 || (int) $wireLength > $maxWireBytes)) {
        http_response_code(413);
        exit('The form is too large. Shorten your details and try again.');
    }
    $tokens = D\DiscountFormTokens::current();
    $pdo = get_db_connection();
    $boundary = new D\SessionDiscountBoundary($pdo, $tokens);
    $evidence = null;
    $uploadedFilePath = null;
    $uploadError = false;
    $hasUpload = !$issueGrant
        && (($_POST['action'] ?? null) !== 'clarify')
        && isset($_FILES['receipt_file'])
        && is_array($_FILES['receipt_file'])
        && (int) ($_FILES['receipt_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if (!defined('DISCOUNT_SPRINT_TESTS') && !defined('DISCOUNT_CLI_TESTS') && \PDO::getAvailableDrivers() !== []) {
        require_once __DIR__ . '/storage/pdo_evidence.php';
        $evidence = new D\PdoDiscountEvidence();
    }
    $dependencies = D\approved_discount_dependencies($evidence);

    if ($issueGrant) {
        $actor = $boundary->currentParticipant();
        if ($actor === null) {
            throw new D\SubmissionRejected('FORBIDDEN');
        }
        $grant = array_diff(array_keys($_POST), ['action', 'csrf_token'])
            ? D\discount_failure('INVALID_REQUEST')
            : D\discount_entry_grant($actor, $tokens, $dependencies);
        if (!session_write_close()) {
            throw new RuntimeException('Session unavailable.');
        }
        http_response_code(match ($grant['code']) {
            'FORM_READY' => 200, 'FORM_LIMIT' => 429, 'INVALID_REQUEST' => 400, default => 503,
        });
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($grant, JSON_THROW_ON_ERROR);
        exit;
    }

    if ($hasUpload && $dependencies->ready() && $evidence instanceof D\PdoDiscountEvidence) {
        $actor = $boundary->currentParticipant();
        $formToken = $_POST['form_token'] ?? '';
        if ($actor === null || !is_string($formToken) || !$tokens->accepts($actor, $formToken, time())) {
            throw new D\SubmissionRejected('FORBIDDEN');
        }
        try {
            $ext = validate_uploaded_file(
                $_FILES['receipt_file'],
                ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'],
                5 * 1024 * 1024
            );
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $_FILES['receipt_file']['tmp_name']);
            $subDir = 'discounts/' . date('Y/m');
            $basePrivate = (string) app_config('paths.private_docs', dirname(__DIR__, 2) . '/storage/private_docs');
            $targetDir = rtrim($basePrivate, '/\\') . '/' . $subDir;
            if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
                throw new RuntimeException('Unable to prepare evidence storage directory.');
            }
            $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
            $targetPath = $targetDir . '/' . $storedName;
            if (!move_uploaded_file((string) $_FILES['receipt_file']['tmp_name'], $targetPath)) {
                throw new RuntimeException('Unable to store uploaded evidence file.');
            }
            $uploadedFilePath = $targetPath;
            $origName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename((string) ($_FILES['receipt_file']['name'] ?? ('evidence.' . $ext))));
            $evidence->attachReceiptUpload($formToken, [
                'receipt_filename' => mb_substr($origName !== '' ? $origName : ('evidence.' . $ext), 0, 255),
                'receipt_storage_reference' => $subDir . '/' . $storedName,
                'receipt_mime_type' => is_string($mime) ? $mime : 'application/octet-stream',
                'receipt_file_size_bytes' => (int) ($_FILES['receipt_file']['size'] ?? 0),
            ]);
        } catch (RuntimeException) {
            $uploadError = true;
        }
    }

    if ($uploadError) {
        $actor = $boundary->currentParticipant();
        if ($actor === null) {
            throw new D\SubmissionRejected('FORBIDDEN');
        }
        $resultId = $tokens->flash($actor, D\discount_failure('INVALID_INPUT'), time());
    } else {
        [$validator, $store] = $tokens->hasUniqueLogin() ? $dependencies->components($pdo) : [null, null];
        $resultId = D\process_discount_entry($_POST, $boundary, $tokens, $validator, $store);
        if ($uploadedFilePath !== null && is_file($uploadedFilePath)) {
            $msgs = $_SESSION['team_d']['messages'] ?? [];
            $outcomeCode = $msgs[$resultId]['message']['code'] ?? null;
            if ($outcomeCode !== 'ACCEPTED') {
                @unlink($uploadedFilePath);
            }
        }
    }
    if (!session_write_close()) {
        throw new RuntimeException('Session unavailable.');
    }
    header('Location: entry_result.php?result=' . rawurlencode($resultId), true, 303);
    exit;
} catch (D\SubmissionRejected) {
    http_response_code(403);
    exit('This entry is not authorised. Sign in and check your history.');
} catch (Throwable) {
    http_response_code(503);
    exit('Submission unavailable. Check your history before retrying the original form.');
}
