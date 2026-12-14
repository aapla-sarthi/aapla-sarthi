<?php
require __DIR__ . '/includes/bootstrap.php';

// Logout is POST-only (with CSRF) so a link on another site cannot log the admin out.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
csrf_check();

if ($admin = current_admin()) {
    admin_audit($pdo, 'admin_logout', 'users', $admin['id']);
}
logout_user();
redirect('login.php?logged_out=1');
