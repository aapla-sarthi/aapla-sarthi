<?php
/**
 * Aapla Sarthi – Public & Member Support Request Submission Backend (Team G)
 *
 * Accepts ONLY:
 *   - id_card_number
 *   - category_id
 * Works for both public (unauthenticated) users and logged-in members.
 * Supports traditional form POST + PRG redirect OR JSON/AJAX responses.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/support_lib.php';

start_secure_session();

$acceptsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if ($acceptsJson) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'POST method is required.']);
    } else {
        header('Location: ../../index.php', true, 303);
    }
    exit;
}

require_valid_csrf();

// Parse form POST or JSON body cleanly.
$input = $_POST;
if (str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$respondJson = static function (int $statusCode, array $payload): never {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
};

// Session-based rate limit: max 5 support submissions per 5 minutes.
$now = time();
$window = array_values(array_filter(
    is_array($_SESSION['support_submit_timestamps'] ?? null) ? $_SESSION['support_submit_timestamps'] : [],
    static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) <= 300
));
if (count($window) >= 5) {
    $rateMsg = 'Too many support requests submitted in a short time. Please wait a few minutes before trying again.';
    if ($acceptsJson) {
        $respondJson(429, ['ok' => false, 'error' => $rateMsg]);
    }
    $_SESSION['support_flash'] = ['type' => 'error', 'message' => $rateMsg];
    header('Location: ../../index.php', true, 303);
    exit;
}

$rawCardNumber = trim((string) ($input['id_card_number'] ?? ''));
$categoryId    = (int) ($input['category_id'] ?? 0);

// Validate optional relative redirect target cleanly (prevent open redirects).
$redirectRaw = trim((string) ($input['redirect_to'] ?? ''));
$redirectTarget = '../../index.php';
if ($redirectRaw !== '' && !str_contains($redirectRaw, "\r") && !str_contains($redirectRaw, "\n")) {
    if (preg_match('#^(?!//)(?![a-z][a-z0-9+.-]*:)[A-Za-z0-9_./?=&%-]+$#', $redirectRaw)) {
        $redirectTarget = $redirectRaw;
    }
}

try {
    $pdo = get_db_connection();
    $result = support_submit_request($pdo, $rawCardNumber, $categoryId);

    $window[] = $now;
    $_SESSION['support_submit_timestamps'] = $window;

    $successMessage = 'Support request ' . $result['request_reference'] . ' has been submitted with status Pending.';
    if ($acceptsJson) {
        $respondJson(201, [
            'ok'                => true,
            'message'           => $successMessage,
            'request_reference' => $result['request_reference'],
            'category_name'     => $result['category_name'],
            'status'            => 'Pending',
            'submitted_at'      => $result['submitted_at'],
        ]);
    }

    $_SESSION['support_flash'] = [
        'type'              => 'success',
        'message'           => $successMessage,
        'request_reference' => $result['request_reference'],
    ];
    header('Location: ' . $redirectTarget, true, 303);
    exit;
} catch (InvalidArgumentException $e) {
    if ($acceptsJson) {
        $respondJson(422, ['ok' => false, 'error' => $e->getMessage()]);
    }
    $_SESSION['support_flash'] = ['type' => 'error', 'message' => $e->getMessage()];
    header('Location: ' . $redirectTarget, true, 303);
    exit;
} catch (RuntimeException $e) {
    if ($acceptsJson) {
        $respondJson(429, ['ok' => false, 'error' => $e->getMessage()]);
    }
    $_SESSION['support_flash'] = ['type' => 'error', 'message' => $e->getMessage()];
    header('Location: ' . $redirectTarget, true, 303);
    exit;
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Support Submit] ' . $e->getMessage());
    $safeErr = 'Unable to submit your support request right now. Please try again later.';
    if ($acceptsJson) {
        $respondJson(500, ['ok' => false, 'error' => $safeErr]);
    }
    $_SESSION['support_flash'] = ['type' => 'error', 'message' => $safeErr];
    header('Location: ' . $redirectTarget, true, 303);
    exit;
}
