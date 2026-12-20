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
if (is_logged_in() && current_user_role() === 'admin') {
    $uid = (int) (current_user_id() ?? 0);
    if ($uid > 0) {
        dist_audit($pdo, 'admin_logout', 'users', $uid, 'Admin logged out from Team E controls', $uid);
    }
}
dist_logout_distributor();
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    start_secure_session();
}
dist_clear_legacy_session_keys();
unset($_SESSION['admin_last_seen']);
dist_flash('info', 'Admin session closed.');
dist_redirect('login.php');
