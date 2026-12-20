<?php
/**
 * Admin Logout for Team E Admin views.
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dist_redirect('approvals.php');
}

dist_csrf_check();
if (function_exists('logout_user') && function_exists('is_logged_in') && is_logged_in()) {
    logout_user();
} else {
    unset($_SESSION['admin'], $_SESSION['admin_last_seen']);
    session_regenerate_id(true);
}
if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    if (function_exists('start_secure_session')) {
        start_secure_session();
    } else {
        session_start();
    }
}
dist_flash('info', 'Admin session closed.');
dist_redirect('login.php');
