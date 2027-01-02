<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Use the discount review form.');
}

try {
    require_once __DIR__ . '/../../config/auth.php';
    ini_set('display_errors', '0');
    require_role('admin', app_url('modules/admin/login.php'));
    if (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf_token($_POST['csrf_token'])) {
        http_response_code(403);
        exit('Refresh the review page and sign in if needed.');
    }
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null && (preg_match('/\A[0-9]+\z/', (string) $contentLength) !== 1 || (int) $contentLength > 32768)) {
        http_response_code(413);
        exit('The review form is too large.');
    }
    require_once __DIR__ . '/storage/admin_actions.php';
    require_once __DIR__ . '/workflow/eligibility_resolver.php';
    require_once __DIR__ . '/workflow/participant_resolver.php';
    $action = $_POST['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['verify','reject','correct'], true)) {
        http_response_code(400);
        exit('Check the requested review action.');
    }
    $writer = D\approved_discount_admin_write_evidence($action);
    if ($writer === null) {
        http_response_code(503);
        exit('Saving discount reviews is currently unavailable.');
    }
    $pdo = get_db_connection();
    $store = new D\PdoDiscountAdminActionStore($pdo, new D\PdoDiscountEvidence(), $writer);
    $result = D\discount_apply_admin_action(
        $_POST,
        static fn(): ?string => D\discount_admin_authorised($pdo, $pdo->inTransaction()) ? D\discount_id(current_user_id()) : null,
        verify_csrf_token(...),
        time(...),
        $store,
    );
    if (in_array($result['code'], ['SAVED','STALE','BLOCKED','OUTCOME_UNKNOWN'], true)) {
        $_SESSION['team_d_review_result'] = [
            'account'=>D\discount_id(current_user_id()), 'reference'=>$_POST['reference'], 'code'=>$result['code'],
        ];
        $query = http_build_query(['reference'=>$_POST['reference']]);
        header('Location: comparison.php?' . $query, true, 303);
        exit;
    }
    [$status, $message] = match ($result['code']) {
        'FORBIDDEN' => [403, 'Administrator access required.'],
        'NOT_FOUND' => [404, 'The selected purchase is unavailable.'],
        'INVALID_REQUEST' => [400, 'Check the requested action, amounts and review reason.'],
        default => [503, 'Saving discount reviews is currently unavailable.'],
    };
    http_response_code($status);
    exit($message);
} catch (Throwable) {
    http_response_code(503);
    exit('Discount review is unavailable. Refresh the purchase before trying again.');
}
