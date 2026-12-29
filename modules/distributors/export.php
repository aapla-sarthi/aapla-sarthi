<?php
/**
 * Scoped CSV Export of the 16-column Distributor Ledger (§9.E, §15).
 * Strictly bound to the authenticated session's distributor ID (IDOR-safe)
 * and escapes CSV formula prefixes (=, +, -, @, tab, CR).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$distributor   = dist_require_distributor($pdo, $distSchema);
$distributorId = (int) $distributor['id'];

$preset       = dist_get('range', 'monthly');
$customStart  = dist_get('start_date', '');
$customEnd    = dist_get('end_date', '');
$statusFilter = strtolower(dist_get('status', ''));

$range = DateRangeFilter::resolve($preset, $customStart, $customEnd);
if (!$range['valid']) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit((string) $range['error']);
}

$ledger = dist_ledger_rows($pdo, $distributorId, $range, $distSchema, 5000, 0, $statusFilter);

dist_audit(
    $pdo,
    'export_distributor_ledger',
    'commission_ledger',
    $distributorId,
    "Range={$range['preset']} Rows=" . count($ledger['rows']),
    (int) ($distributor['user_id'] ?? dist_current_actor_user_id())
);

$safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $distributor['distributor_code']) ?: 'distributor';
$filename = 'distributor-ledger-' . $safeCode . '-' . date('Ymd-His') . '.csv';

if (function_exists('dist_audit')) {
    dist_audit($pdo, 'export_distributor_ledger_csv', 'commission_ledger', (string) ($distributor['id'] ?? ''), 'Exported distributor commission ledger CSV (' . count($ledger['rows']) . ' rows)', (int) ($distributor['user_id'] ?? 0));
}

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'wb');
if ($out === false) {
    exit;
}

fputcsv($out, [
    'Date',
    'Transaction ID',
    'Vendor Name',
    'Vendor ID',
    'Member Name',
    'Member ID',
    'Registration Type',
    'Registration Amount',
    'Vendor Revenue',
    'Member Revenue',
    'Vendor Commission',
    'Member Commission',
    'Total Commission',
    'Commission Paid',
    'Commission Pending',
    'Payment Status',
]);

foreach ($ledger['rows'] as $row) {
    $cells = [
        $row['date'],
        $row['transaction_id'],
        $row['vendor_name'],
        $row['vendor_id'],
        $row['member_name'],
        $row['member_id'],
        $row['registration_type'],
        $row['registration_amount'],
        $row['vendor_revenue'],
        $row['member_revenue'],
        $row['vendor_commission'],
        $row['member_commission'],
        $row['total_commission'],
        $row['commission_paid'],
        $row['commission_pending'],
        $row['payment_status'],
    ];
    fputcsv($out, array_map([DistributorValidation::class, 'sanitizeCsvCell'], $cells));
}

fclose($out);
exit;
