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
    $wireLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($wireLength !== null && (preg_match('/\A[0-9]+\z/', (string) $wireLength) !== 1 || (int) $wireLength > 32768)) {
        http_response_code(413);
        exit('The form is too large. Shorten your details and try again.');
    }
    $tokens = D\DiscountFormTokens::current();
    $pdo = get_db_connection();
    $boundary = new D\SessionDiscountBoundary($pdo, $tokens);
    $dependencies = D\approved_discount_dependencies($pdo);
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
    [$validator, $store] = $tokens->hasUniqueLogin() ? $dependencies->components($pdo) : [null, null];
    $resultId = D\process_discount_entry($_POST, $boundary, $tokens, $validator, $store);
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
