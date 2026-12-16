<?php
/**
 * Aapla Sarthi - Team F (Task F-NEW-3)
 * File: modules/vendors/export_vendor_report.php
 * Purpose: Downloadable, Excel-compatible CSV exports for:
 *          1. Vendor Commission Report (?type=commission)
 *          2. Vendor Registration Report (?type=registrations)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/ledger_query.php';

// Enforces require_role(['vendor']) and resolves active vendor_id strictly from session
$pdo = get_db_connection();
$vendorId = get_authenticated_vendor_id($pdo);

$type = (isset($_GET['type']) && $_GET['type'] === 'registrations') ? 'registrations' : 'commission';

$allowedPeriods = ['all', 'daily', 'weekly', 'monthly', 'yearly', 'custom'];
$period = isset($_GET['period']) && in_array($_GET['period'], $allowedPeriods, true)
    ? $_GET['period']
    : 'all';

$fromDate = isset($_GET['from_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from_date'])
    ? $_GET['from_date']
    : null;
$toDate = isset($_GET['to_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to_date'])
    ? $_GET['to_date']
    : null;

$allowedPayStatuses = ['pending', 'paid', 'partially_paid', 'cancelled'];
$paymentStatus = isset($_GET['payment_status']) && in_array($_GET['payment_status'], $allowedPayStatuses, true)
    ? $_GET['payment_status']
    : null;

$filename = sprintf('aapla_sarthi_vendor_%s_report_%s.csv', $type, date('Ymd_His'));

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');
if ($output === false) {
    http_response_code(500);
    exit('Unable to generate CSV stream.');
}

// UTF-8 BOM for proper Excel rendering
fwrite($output, "\xEF\xBB\xBF");

if ($type === 'registrations') {
    fputcsv($output, [
        'Registration Date',
        'Member ID',
        'Member Name',
        'Card Type',
        'Registration Amount (INR)',
        'Registration Status',
        'Payment Status',
        'Refunded Amount (INR)',
        'Transaction ID',
    ]);

    $range = resolve_date_filter_range($period, $fromDate, $toDate);
    $where = "WHERE mr.vendor_id = :vendor_id";
    $params = [':vendor_id' => $vendorId];

    if ($range['start'] !== null) {
        $where .= " AND mr.registration_date >= :start_date";
        $params[':start_date'] = $range['start'];
    }
    if ($range['end'] !== null) {
        $where .= " AND mr.registration_date <= :end_date";
        $params[':end_date'] = $range['end'];
    }

    $sql = "
        SELECT
            mr.registration_date,
            m.member_code,
            m.full_name,
            mr.card_type,
            mr.amount AS registration_amount,
            mr.status AS registration_status,
            p.status AS payment_status,
            COALESCE(p.refunded_amount, 0.00) AS refunded_amount,
            COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT('REG-', mr.id)) AS transaction_id
        FROM member_registrations mr
        INNER JOIN members m ON m.id = mr.member_id
        LEFT JOIN payments p ON p.registration_id = mr.id
        {$where}
        ORDER BY mr.registration_date DESC, mr.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, [
            $row['registration_date'],
            $row['member_code'] ?? 'N/A',
            $row['full_name'] ?? 'N/A',
            $row['card_type'] ?? 'N/A',
            number_format((float) ($row['registration_amount'] ?? 0), 2, '.', ''),
            ucfirst((string) ($row['registration_status'] ?? 'pending')),
            ucfirst((string) ($row['payment_status'] ?? 'pending')),
            number_format((float) ($row['refunded_amount'] ?? 0), 2, '.', ''),
            $row['transaction_id'] ?? '',
        ]);
    }
} else {
    fputcsv($output, [
        'Date',
        'Transaction ID',
        'Member Name',
        'Member ID',
        'Card Type',
        'Registration Amount (INR)',
        'Member Revenue (INR)',
        'Commission Percentage (%)',
        'Total Commission (INR)',
        'Commission Paid (INR)',
        'Commission Pending (INR)',
        'Payment Status',
    ]);

    // Uses existing ledger_query.php helper
    $rows = get_vendor_ledger_for_export($pdo, $period, $fromDate, $toDate);

    foreach ($rows as $row) {
        if ($paymentStatus !== null && ($row['payment_status'] ?? '') !== $paymentStatus) {
            continue;
        }

        $pStatus = (string) ($row['payment_status'] ?? 'pending');
        $statusLabel = $pStatus === 'cancelled'
            ? 'Reversed / Cancelled'
            : ucwords(str_replace('_', ' ', $pStatus));

        fputcsv($output, [
            $row['ledger_date'],
            $row['transaction_id'],
            $row['member_name'] ?? 'N/A',
            $row['member_id'] ?? 'N/A',
            $row['card_type'] ?? 'N/A',
            number_format((float) ($row['registration_amount'] ?? 0), 2, '.', ''),
            number_format((float) ($row['member_revenue'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_percentage'] ?? 0), 2, '.', ''),
            number_format((float) ($row['total_commission'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_paid'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_pending'] ?? 0), 2, '.', ''),
            $statusLabel,
        ]);
    }
}

fclose($output);
exit;