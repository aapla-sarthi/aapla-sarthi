<?php
declare(strict_types=1);

// Allow local browser checks and CLI use without exposing runtime details remotely.
if (PHP_SAPI !== 'cli') {
    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
        http_response_code(404);
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

$checks = [
    'php_82_or_newer' => PHP_VERSION_ID >= 80200,
    '64_bit' => PHP_INT_SIZE >= 8,
    'pdo_mysql' => class_exists('PDO', false) && extension_loaded('pdo_mysql'),
];
$compatible = !in_array(false, $checks, true);

if (PHP_SAPI !== 'cli') {
    http_response_code($compatible ? 200 : 503);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
        exit;
    }
}

echo json_encode([
    'compatible' => $compatible,
    'php_version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;

if (PHP_SAPI === 'cli') {
    exit($compatible ? 0 : 1);
}
