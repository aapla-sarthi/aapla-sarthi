<?php
/**
 * ASP Admin Logout (POST + CSRF only)
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('applications.php');
}
csrf_check();

$admin = current_asp_admin();
if ($admin) {
    asp_audit($pdo, 'asp_admin_logout', 'users', $admin['id'] ?? null, 'Signed out of ASP admin');
}

if (function_exists('logout_user')) {
    logout_user();
} else {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}
redirect('login.php');
