<?php
declare(strict_types=1);

/**
 * Aapla Sarthi — Team F (Member 8)
 * Vendor CSV Data Export with Formula-Injection Protection (modules/vendors/export_csv.php)
 *
 * Supports:
 * - type=ledger  (default): Detailed 12-column filtered vendor ledger & registration export
 * - type=summary          : Date-wise aggregated reporting summary (conversion volume & commission earnings)
 *
 * Security Guarantees:
 * - Requires authenticated, approved, active Authorised Vendor session.
 * - Scopes all exported rows strictly to session-derived vendor_id (IDOR-proof).
 * - Rejects invalid custom date ranges with HTTP 400.
 * - Neutralizes CSV / spreadsheet formula injection (CWE-1236) on all exported cells.
 */

require_once __DIR__ . '/includes/reports_lib.php';

try {
    $pdo = get_db_connection();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    error_log('[Aapla Sarthi Vendor Export CSV] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
}

$vendor = require_authenticated_vendor($pdo);
$vendorId = (int) $vendor['id'];

$filters = parse_vendor_report_filters($_GET);
if (!$filters['range']['valid']) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit((string) ($filters['range']['error'] ?? 'Invalid date range.'));
}

$exportType = strtolower(trim((string) ($_GET['type'] ?? 'ledger')));
if (!in_array($exportType, ['ledger', 'summary'], true)) {
    $exportType = 'ledger';
}

$safeVendorCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $vendor['vendor_code']) ?: 'VENDOR';
$filename = 'aapla-sarthi-' . strtolower($safeVendorCode) . '-' . $exportType . '-report-' . date('Y-m-d') . '.csv';

if ($exportType === 'summary') {
    $rows = fetch_vendor_reporting_summary_rows($pdo, $vendorId, $filters);
} else {
    $rows = fetch_vendor_report_rows($pdo, $vendorId, $filters);
}

log_audit(
    $pdo,
    'vendor_export_csv',
    'commission_ledger',
    $vendorId,
    sprintf(
        'Exported %d %s rows (%s, status=%s, card=%s)',
        count($rows),
        $exportType,
        $filters['range']['label'],
        $filters['status'],
        $filters['card_type']
    )
);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

$output = fopen('php://output', 'w');
if ($output === false) {
    http_response_code(500);
    exit('Unable to initialize CSV stream.');
}

// UTF-8 BOM for proper Marathi/Hindi/Unicode rendering in Microsoft Excel.
fwrite($output, "\xEF\xBB\xBF");

if ($exportType === 'summary') {
    $headers = [
        'Period',
        'Total Enrolments',
        'Successful Conversions',
        'Conversion Rate (%)',
        'Pending',
        'Rejected / Cancelled',
        'Health Cards (H)',
        'Gold Cards (G)',
        'Free Awareness',
        'Member Revenue (INR)',
        'Total Commission (INR)',
        'Commission Paid (INR)',
        'Commission Pending (INR)',
    ];
    fputcsv($output, array_map('sanitize_csv_cell', $headers), ',', '"', '');

    foreach ($rows as $row) {
        $total = (int) ($row['total_enrolments'] ?? 0);
        $conv = (int) ($row['successful_conversions'] ?? 0);
        $rate = $total > 0 ? round(($conv / $total) * 100.0, 1) : 0.0;

        $csvRow = [
            (string) ($row['period_key'] ?? ''),
            (string) $total,
            (string) $conv,
            number_format($rate, 1, '.', ''),
            (string) ((int) ($row['pending_count'] ?? 0)),
            (string) ((int) ($row['rejected_count'] ?? 0)),
            (string) ((int) ($row['health_cards'] ?? 0)),
            (string) ((int) ($row['gold_cards'] ?? 0)),
            (string) ((int) ($row['awareness_count'] ?? 0)),
            number_format((float) ($row['total_revenue'] ?? 0), 2, '.', ''),
            number_format((float) ($row['total_commission'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_paid'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_pending'] ?? 0), 2, '.', ''),
        ];
        fputcsv($output, array_map('sanitize_csv_cell', $csvRow), ',', '"', '');
    }
} else {
    $headers = [
        'Date',
        'Transaction ID',
        'Payment Method',
        'Member Name',
        'Member ID',
        'Card Type',
        'Registration Amount (INR)',
        'Member Revenue (INR)',
        'Commission (%)',
        'Total Commission (INR)',
        'Commission Paid (INR)',
        'Commission Pending (INR)',
        'Payment Status',
        'Registration Status',
    ];
    fputcsv($output, array_map('sanitize_csv_cell', $headers), ',', '"', '');

    foreach ($rows as $row) {
        $cardLabel = match ((string) ($row['card_type'] ?? 'none')) {
            'health' => 'Health Card (H)',
            'gold' => 'Gold Card (G)',
            default => 'Free Awareness',
        };

        $csvRow = [
            (!empty($row['report_date']) && ($ts = strtotime((string) $row['report_date'])) !== false)
                ? date('Y-m-d H:i:s', $ts)
                : '',
            (string) ($row['transaction_id'] ?? ''),
            vendor_report_payment_method_label($row['payment_method'] ?? null, $row['payment_gateway'] ?? null),
            (string) ($row['member_name'] ?? ''),
            (string) ($row['member_code'] ?? ''),
            $cardLabel,
            number_format((float) ($row['registration_amount'] ?? 0), 2, '.', ''),
            number_format((float) ($row['member_revenue'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_percent'] ?? 0), 2, '.', ''),
            number_format((float) ($row['total_commission'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_paid'] ?? 0), 2, '.', ''),
            number_format((float) ($row['commission_pending'] ?? 0), 2, '.', ''),
            ucwords(str_replace('_', ' ', (string) ($row['payment_status'] ?? 'pending'))),
            ucfirst((string) ($row['registration_status'] ?? 'pending')),
        ];

        fputcsv($output, array_map('sanitize_csv_cell', $csvRow), ',', '"', '');
    }
}

fclose($output);
exit;