<?php
/**
 * ASP logout through the shared authentication and session system.
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('dashboard.php');
}

require_role(['asp'], 'login.php');
require_valid_csrf();

$userId = current_user_id();
if ($userId !== null) {
    log_audit($pdo, 'asp_logout', 'users', $userId, 'ASP logged out.');
}

logout_user();
start_secure_session();
flash('info', 'You have been logged out safely.');
redirect('login.php');
