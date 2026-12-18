<?php
/**
 * POST-only CSRF-protected Distributor Logout.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dist_redirect('index.php');
}

dist_csrf_check();
$uid = dist_current_actor_user_id();
if ($uid !== null) {
    dist_audit($pdo, 'distributor_logout', 'users', $uid, 'Distributor logged out', $uid);
}

dist_logout_distributor();
if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    if (function_exists('start_secure_session')) {
        start_secure_session();
    } else {
        session_start();
    }
}
dist_flash('info', 'You have been logged out safely.');
dist_redirect('login.php');
