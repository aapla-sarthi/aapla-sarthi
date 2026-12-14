<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/partners_lib.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('partners.php');
}
csrf_check();

try {
    flash('success', apply_partner_action($pdo, $me['id'], (int) post('id'), post('action'), post('note')));
} catch (RuntimeException $ex) {
    flash('error', $ex->getMessage());
}

// Only return to our own partner pages (no open redirect).
$back = post('return');
if (!preg_match('#^(partners|partner_edit)\.php(\?[\w=&%.+-]*)?$#', $back)) {
    $back = 'partners.php';
}
redirect($back);
