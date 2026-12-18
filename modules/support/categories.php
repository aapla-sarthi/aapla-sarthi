<?php
/**
 * Aapla Sarthi – Active Support Categories API Endpoint (Team G -> Team A Frontend)
 *
 * Returns database-driven active support categories as JSON (no caching).
 * Optional `?include_csrf=1` returns a session CSRF token for AJAX forms.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/support_lib.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

try {
    start_secure_session();
    $pdo = get_db_connection();
    $categories = support_get_active_categories($pdo);

    $payload = [
        'ok'         => true,
        'categories' => $categories,
    ];
    if (($_GET['include_csrf'] ?? '') === '1') {
        $payload['csrf_token'] = generate_csrf_token();
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Support Categories] ' . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'ok'    => false,
        'error' => 'Support categories are temporarily unavailable.',
    ]);
}
