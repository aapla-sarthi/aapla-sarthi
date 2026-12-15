<?php
/**
 * Admin ASP Application Action Handler (POST + CSRF + PRG)
 * Owners: Shreya Sagurle, Chirag Bangal
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/asp_lib.php';

$admin = require_asp_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('applications.php');
}
csrf_check();

$id     = (int) post_str('id', '0');
$action = post_str('action');
$note   = post_str('note');
$back   = post_str('return', 'applications.php');

// Prevent open redirects
if (!preg_match('#^(applications|application_view)\.php(\?[\w=&%.+-]*)?$#', $back)) {
    $back = 'applications.php';
}

try {
    $result = asp_apply_review_action($pdo, (int) ($admin['id'] ?? 0), $id, $action, $note);
    $msg = sprintf('%s is now %s.', $result['business_name'], $result['status']);
    if ($action === 'approve' && !empty($result['asp_code'])) {
        $msg .= ' Generated ASP Code: ' . $result['asp_code'] . '.';
    }
    flash('success', $msg);
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}

redirect($back);
