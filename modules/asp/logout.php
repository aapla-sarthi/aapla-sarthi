<?php
/**
 * ASP Logout Handler (POST + CSRF).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';

start_secure_session();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
}
logout_user();
header('Location: login.php', true, 302);
exit;
