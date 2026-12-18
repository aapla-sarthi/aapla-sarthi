<?php
/**
 * POST-only CSRF-protected Vendor Logout (Team F + config/auth.php)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/security.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: dashboard.php', true, 303);
    exit;
}

require_valid_csrf();
logout_user();
header('Location: login.php', true, 303);
exit;
