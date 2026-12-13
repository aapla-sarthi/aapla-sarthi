<?php
require __DIR__ . '/includes/bootstrap.php';

// Logout is POST-only (with CSRF) so a link on another site cannot log the admin out.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
csrf_check();

if (current_admin()) {
    admin_audit($pdo, 'admin_logout', 'users', current_admin()['id']);
}
$_SESSION = [];
session_regenerate_id(true);
flash('info', 'You have been logged out.');
redirect('login.php');
