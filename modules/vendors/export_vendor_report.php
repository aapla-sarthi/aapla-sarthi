<?php
/**
 * Aapla Sarthi - Team F (Task F-NEW-3)
 * File: modules/vendors/export_vendor_report.php
 * Purpose: Downloadable, Excel-compatible CSV exports for:
 *          1. Vendor Commission Report (?type=commission)
 *          2. Vendor Registration Report (?type=registrations)
 *
 * Security: rows are scoped to the session-derived vendor_id and every text cell is
 * neutralised against CSV / spreadsheet formula injection (CWE-1236).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/ledger_query.php';

/**
 * Neutralise CSV / spreadsheet formula injection (CWE-1236).
 * Matches sanitize_csv_cell(): handles leading triggers, whitespace/control chars before triggers,
 * and embedded newline + trigger sequences.
 */
function vendor_export_safe_cell(mixed $value): string
{
    if (function_exists('sanitize_csv_cell')) {
        return sanitize_csv_cell($value);
    }
    if ($value === null) {
        return '';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    $text = (string) $value;
    if ($text === '' || preg_match('/^-?\d+(?:\.\d+)?$/D', $text) === 1) {
        return $text;
    }
    if (preg_match('/^\'(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
        $rest = substr($text, 1);
        return "'" . (preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $rest) ?? $rest);
    }
    $text = preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $text) ?? $text;
    if (preg_match('/^(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
        return "'" . $text;
    }
    return $text;
}

// Enforces require_role(['vendor']) and resolves active vendor_id strictly from session
$pdo = get_db_connection();
$vendorId = get_authenticated_vendor_id($pdo);

$qs = static fn(string $key): string => isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : '';

$type = $qs('type') === 'registrations' ? 'registrations' : 'commission';

$allowedPeriods = ['all', 'daily', 'weekly', 'monthly', 'yearly', 'custom'];
$period = in_array($qs('period'), $allowedPeriods, true) ? $qs('period') : 'all';

$isRealDate = static function (string $v): bool {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return $dt !== false && $dt->format('Y-m-d') === $v;
};
$fromDate = $isRealDate($qs('from_date')) ? $qs('from_date') : null;
$toDate = $isRealDate($qs('to_date')) ? $qs('to_date') : null;
if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}
// Dates supplied with "All Time" were silently ignored: treat them as a custom range.
if ($period === 'all' && ($fromDate !== null || $toDate !== null)) {
    $period = 'custom';
}

$allowedPayStatuses = ['pending', 'paid', 'partially_paid', 'cancelled'];
$paymentStatus = in_array($qs('payment_status'), $allowedPayStatuses, true) ? $qs('payment_status') : null;

$filename = sprintf('aapla_sarthi_vendor_%s_report_%s.csv', $type, date('Ymd_His'));

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');
if ($output === false) {
    http_response_code(500);
    exit('Unable to generate CSV stream.');
}

// UTF-8 BOM for proper Excel rendering
fwrite($output, "\xEF\xBB\xBF");

$exportedRows = 0;

if ($type === 'registrations') {
    fputcsv($output, [
        'Registration Date',
        'Member ID',
        'Member Name',
        'Card Type',
        'Registration Amount (INR)',
        'Registration Status',
        'Payment Status',
        'Payment Method',
        'Refunded Amount (INR)',
        'Transaction ID',
    ], ',', '"', '');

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

    // One row per registration: a retried payment creates several payments rows,
    // so join only the latest one (a plain LEFT JOIN duplicated registrations).
    $sql = "
        SELECT
            mr.registration_date,
            m.member_code,
            m.full_name,
            mr.card_type,
            mr.amount AS registration_amount,
            mr.status AS registration_status,
            p.status AS payment_status,
            p.payment_method,
            p.gateway AS payment_gateway,
            COALESCE(p.refunded_amount, 0.00) AS refunded_amount,
            COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT('REG-', mr.id)) AS transaction_id
        FROM member_registrations mr
        INNER JOIN members m ON m.id = mr.member_id
        LEFT JOIN payments p
               ON p.id = (SELECT MAX(p2.id) FROM payments p2 WHERE p2.registration_id = mr.id)
        {$where}
        ORDER BY mr.registration_date DESC, mr.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, array_map('vendor_export_safe_cell', [
            $row['registration_date'],
            $row['member_code'] ?? 'N/A',
            $row['full_name'] ?? 'N/A',
            $row['card_type'] ?? 'N/A',
            number_format((float) ($row['registration_amount'] ?? 0), 2, '.', ''),
            ucwords(str_replace('_', ' ', (string) ($row['registration_status'] ?? 'pending'))),
            ucwords(str_replace('_', ' ', (string) ($row['payment_status'] ?? 'pending'))),
            vendor_format_payment_method($row['payment_method'] ?? null, $row['payment_gateway'] ?? null),
            number_format((float) ($row['refunded_amount'] ?? 0), 2, '.', ''),
            $row['transaction_id'] ?? '',
        ]), ',', '"', '');
        $exportedRows++;
    }
} else {
    fputcsv($output, [
        'Date',
        'Transaction ID',
        'Payment Method',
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
    ], ',', '"', '');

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

        fputcsv($output, array_map('vendor_export_safe_cell', [
            $row['ledger_date'] ?? '',
            $row['transaction_id'] ?? '',
            vendor_format_payment_method($row['payment_method'] ?? null, $row['payment_gateway'] ?? null),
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
        ]), ',', '"', '');
        $exportedRows++;
    }
}

fclose($output);

// Audit trail for data exports (same convention as export_csv.php); never break the download.
if (function_exists('log_audit')) {
    try {
        log_audit(
            $pdo,
            'vendor_export_csv',
            'commission_ledger',
            $vendorId,
            sprintf('Exported %d %s rows (period=%s)', $exportedRows, $type, $period)
        );
    } catch (Throwable $e) {
        error_log('[Team F Export] audit failed: ' . $e->getMessage());
    }
}
exit;