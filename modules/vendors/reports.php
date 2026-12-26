<?php
declare(strict_types=1);

/**
 * Aapla Sarthi — Team F (Member 8)
 * Vendor Date-Wise Reporting Engine (modules/vendors/reports.php)
 *
 * Implements:
 * - Vendor authentication & active/approved profile check (config/auth.php)
 * - Strict session-scoped vendor data isolation (zero URL vendor_id IDOR)
 * - Daily / Weekly / Monthly / Yearly / Custom / All-Time date filters with strict validation
 * - Status, Card Type, and Search filters
 * - Live Summary KPI cards + Interactive Chart.js trend & card-mix charts
 * - Paginated 12-column Vendor Report Table + mobile stacked cards
 * - Print / Save as PDF view (?format=print) and CSV Export link (export_csv.php)
 */

require_once __DIR__ . '/includes/reports_lib.php';

try {
    $pdo = get_db_connection();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    error_log('[Aapla Sarthi Vendor Reports] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
}

$vendor = require_authenticated_vendor($pdo);
$vendorId = (int) $vendor['id'];

$filters = parse_vendor_report_filters($_GET);
$range = $filters['range'];
$rangeError = $range['error'];

$pageInput = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($pageInput !== false && $pageInput !== null && $pageInput > 0) ? $pageInput : 1;
$perPage = 15;

$summary = [
    'total_records' => 0,
    'approved_count' => 0,
    'pending_count' => 0,
    'rejected_count' => 0,
    'conversion_rate' => 0.0,
    'paid_card_conversions' => 0,
    'health_conversions' => 0,
    'gold_conversions' => 0,
    'awareness_conversions' => 0,
    'total_revenue' => 0.00,
    'total_commission' => 0.00,
    'commission_paid' => 0.00,
    'commission_pending' => 0.00,
    'avg_commission' => 0.00,
];
$charts = ['trend' => [], 'card_mix' => ['health' => 0, 'gold' => 0, 'none' => 0]];
$rows = [];
$totalRows = 0;
$totalPages = 1;
$offset = 0;

if ($range['valid']) {
    $summary = fetch_vendor_report_summary($pdo, $vendorId, $filters);
    $totalRows = $summary['total_records'];
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    if (($_GET['format'] ?? '') === 'print') {
        $printRows = fetch_vendor_report_rows($pdo, $vendorId, $filters, 2000, 0);
        // Audit logging must never break the print view (log_audit() may not exist in every build).
        try {
            $auditNote = 'Printed vendor report: ' . $range['label'];
            if (function_exists('log_audit')) {
                log_audit($pdo, 'vendor_print_report', 'commission_ledger', $vendorId, $auditNote);
            } else {
                $pdo->prepare(
                    'INSERT INTO audit_logs (user_id, action, module, record_id, new_values, ip_address, user_agent, request_method)
                     VALUES (:uid, :act, :mod, :rid, :val, :ip, :ua, :m)'
                )->execute([
                    ':uid' => (int) $vendor['user_id'],
                    ':act' => 'vendor_print_report',
                    ':mod' => 'commission_ledger',
                    ':rid' => (string) $vendorId,
                    ':val' => json_encode(['note' => mb_substr($auditNote, 0, 500, 'UTF-8')], JSON_UNESCAPED_UNICODE),
                    ':ip'  => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
                    ':ua'  => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500) ?: null,
                    ':m'   => substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 10),
                ]);
            }
        } catch (Throwable $auditErr) {
            error_log('[vendor reports] print audit failed: ' . $auditErr->getMessage());
        }
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Vendor Report - <?php echo e((string) $vendor['vendor_code']); ?> | Aapla Sarthi</title>
  <style>
    body { font-family: "Noto Sans", "Noto Sans Devanagari", system-ui, -apple-system, sans-serif; color: #13213F; background: #fff; margin: 0; padding: 24px; }
    .print-header { border-bottom: 3px solid #173A8A; padding-bottom: 12px; margin-bottom: 16px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
    .print-kpis { display: grid; grid-template-columns: repeat(4, minmax(150px, 1fr)); gap: 10px; margin-bottom: 16px; }
    .print-kpi { border: 1px solid #DCE3F0; border-radius: 10px; padding: 10px 14px; background: #F4F7FC; }
    .print-actions { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 16px; }
    .print-btn { display: inline-flex; align-items: center; padding: 8px 16px; border-radius: 999px; border: 1.5px solid #173A8A; background: #173A8A; color: #fff; font-weight: 700; text-decoration: none; cursor: pointer; font-size: 13px; }
    .print-btn.secondary { background: #fff; color: #173A8A; }
    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #DCE3F0; padding: 7px 8px; font-size: 12px; text-align: left; vertical-align: middle; }
    th { background: #E8EEFA; color: #173A8A; text-transform: uppercase; font-size: 11px; white-space: nowrap; }
    .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    @media (max-width: 760px) { .print-kpis { grid-template-columns: repeat(2, 1fr); } }
    @media print { .no-print { display: none !important; } body { padding: 0; } }
  </style>
</head>
<body>
  <div class="print-actions no-print">
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
      <button type="button" onclick="window.print()" class="print-btn">Print / Save as PDF</button>
      <a href="reports.php?<?php echo e(http_build_query([
          'period' => $range['period'],
          'from' => $range['from_input'],
          'to' => $range['to_input'],
          'status' => $filters['status'],
          'card_type' => $filters['card_type'],
          'payment_method' => $filters['payment_method'],
          'q' => $filters['search'],
      ])); ?>" class="print-btn secondary">Back to Reports</a>
    </div>
    <span style="font-size:12px; color:#5A6478;">Choose "Save as PDF" in your browser print dialog.</span>
  </div>

  <div class="print-header">
    <div>
      <h1 style="margin:0 0 4px; font-size:20px; color:#173A8A;">Aapla Sarthi — Authorised Vendor Report</h1>
      <div style="font-size:13px; color:#5A6478;">
        Vendor: <strong><?php echo e((string) $vendor['business_name']); ?></strong> (<?php echo e((string) $vendor['vendor_code']); ?>)
        &bull; Period: <strong><?php echo e($range['label']); ?></strong>
        &bull; Generated: <?php echo e(date('d M Y, H:i')); ?>
      </div>
    </div>
  </div>

  <div class="print-kpis">
    <div class="print-kpi"><div style="font-size:11px; color:#5A6478;">Total Records</div><div style="font-weight:800; font-size:18px;"><?php echo number_format($summary['total_records']); ?></div></div>
    <div class="print-kpi"><div style="font-size:11px; color:#5A6478;">Approved / Successful</div><div style="font-weight:800; font-size:18px; color:#0A9B4A;"><?php echo number_format($summary['approved_count']); ?></div></div>
    <div class="print-kpi"><div style="font-size:11px; color:#5A6478;">Total Revenue</div><div style="font-weight:800; font-size:18px;">&#8377;<?php echo number_format($summary['total_revenue'], 2); ?></div></div>
    <div class="print-kpi"><div style="font-size:11px; color:#5A6478;">Total Commission</div><div style="font-weight:800; font-size:18px; color:#173A8A;">&#8377;<?php echo number_format($summary['total_commission'], 2); ?></div></div>
  </div>

  <?php if ($printRows === []): ?>
    <p style="color:#5A6478; text-align:center; padding:24px 0;">No records match the selected filters.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Date</th>
            <th>Transaction ID</th>
            <th>Method</th>
            <th>Member</th>
            <th>Card</th>
            <th class="num">Reg. Amt</th>
            <th class="num">Revenue</th>
            <th class="num">Comm %</th>
            <th class="num">Commission</th>
            <th class="num">Paid</th>
            <th class="num">Pending</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($printRows as $r): ?>
            <tr>
              <td style="white-space:nowrap;"><?php echo e(date('d M Y, H:i', strtotime((string) $r['report_date']))); ?></td>
              <td><?php echo e((string) $r['transaction_id']); ?></td>
              <td><?php echo e(vendor_report_payment_method_label($r['payment_method'] ?? null, $r['payment_gateway'] ?? null)); ?></td>
              <td><?php echo e((string) $r['member_name']); ?> <small style="color:#5A6478;">(<?php echo e((string) $r['member_code']); ?>)</small></td>
              <td><?php echo e(ucfirst((string) $r['card_type'])); ?></td>
              <td class="num">&#8377;<?php echo number_format((float) $r['registration_amount'], 2); ?></td>
              <td class="num">&#8377;<?php echo number_format((float) $r['member_revenue'], 2); ?></td>
              <td class="num"><?php echo number_format((float) $r['commission_percent'], 2); ?>%</td>
              <td class="num">&#8377;<?php echo number_format((float) $r['total_commission'], 2); ?></td>
              <td class="num">&#8377;<?php echo number_format((float) $r['commission_paid'], 2); ?></td>
              <td class="num">&#8377;<?php echo number_format((float) $r['commission_pending'], 2); ?></td>
              <td><?php echo e(ucwords(str_replace('_', ' ', (string) $r['payment_status']))); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</body>
</html>
        <?php
        exit;
    }

    $charts = fetch_vendor_report_charts($pdo, $vendorId, $filters);
    $rows = fetch_vendor_report_rows($pdo, $vendorId, $filters, $perPage, $offset);
}

$filterQuery = [
    'period' => $range['period'],
    'from' => $range['from_input'],
    'to' => $range['to_input'],
    'status' => $filters['status'],
    'card_type' => $filters['card_type'],
    'payment_method' => $filters['payment_method'],
    'q' => $filters['search'],
];

$exportUrl = 'export_csv.php?' . http_build_query($filterQuery + ['type' => 'ledger']);
$exportSummaryUrl = 'export_csv.php?' . http_build_query($filterQuery + ['type' => 'summary']);
$printUrl = 'reports.php?' . http_build_query($filterQuery + ['format' => 'print']);

$pageTitle = 'Date-Wise Reports - Aapla Sarthi';
$activeNav = '';
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';

if (is_file($centralHeader)) {
    require_once $centralHeader;
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo e($pageTitle); ?></title>
  <link rel="stylesheet" href="../../assets/css/style.css">
</head>
<body>
<main class="site-main" id="main">
<?php
}
?>

<style>
  .vr-page {
    background: #F4F7FC;
    padding: 28px 0 56px;
    font-family: "Noto Sans", "Noto Sans Devanagari", system-ui, -apple-system, sans-serif;
    color: #13213F;
  }
  .vr-inner {
    width: 100%;
    max-width: 1240px;
    margin: 0 auto;
    padding: 0 20px;
  }
  .vr-subbar {
    background: #fff;
    border-bottom: 1px solid #DCE3F0;
    padding: 10px 0;
    margin-bottom: 22px;
  }
  .vr-subbar-inner {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
  }
  .vr-vendor-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }
  .vr-pill-code {
    background: #E8EEFA;
    color: #173A8A;
    border: 1px solid #C9D7F2;
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 12px;
    font-weight: 800;
  }
  .vr-subnav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
  .vr-subnav a {
    text-decoration: none;
    color: #13213F;
    font-size: 13.5px;
    font-weight: 600;
    padding: 6px 12px;
    border-radius: 8px;
  }
  .vr-subnav a:hover {
    background: #E8EEFA;
    color: #173A8A;
  }
  .vr-subnav a.is-active {
    background: #173A8A;
    color: #fff;
  }
  .vr-card {
    background: #fff;
    border: 1px solid #DCE3F0;
    border-radius: 14px;
    padding: 22px;
    box-shadow: 0 6px 24px rgba(15, 42, 107, .07);
    margin-bottom: 22px;
  }
  .vr-header-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
  }
  .vr-badges {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 8px;
  }
  .vr-badge-blue {
    background: #E8EEFA;
    color: #173A8A;
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .04em;
  }
  .vr-badge-green {
    background: #DCFCE7;
    color: #14532D;
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 11px;
    font-weight: 800;
  }
  .vr-title {
    margin: 0 0 6px;
    font-size: clamp(22px, 2.6vw, 28px);
    font-weight: 800;
    color: #173A8A;
  }
  .vr-subtitle {
    margin: 0;
    font-size: 14px;
    color: #5A6478;
  }
  .vr-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
  }
  .vr-alert-err {
    background: #FEE2E2;
    color: #7F1D1D;
    border: 1px solid #FCA5A5;
    border-radius: 10px;
    padding: 12px 14px;
    margin-bottom: 16px;
    font-size: 14px;
  }
  .vr-filter-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 14px;
    align-items: end;
  }
  .vr-label {
    display: block;
    font-size: 11.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #33405C;
    margin-bottom: 6px;
  }
  .vr-input {
    width: 100%;
    min-height: 42px;
    padding: 8px 12px;
    border: 1.5px solid #DCE3F0;
    border-radius: 8px;
    font: inherit;
    font-size: 14px;
    color: #13213F;
    background: #fff;
  }
  .vr-input:focus {
    border-color: #173A8A;
    outline: none;
    box-shadow: 0 0 0 3px rgba(23, 58, 138, .14);
  }
  .vr-filter-btns {
    grid-column: 1 / -1;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 2px;
  }
  .vr-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
  }
  .vr-kpi {
    background: #fff;
    border: 1px solid #DCE3F0;
    border-top: 4px solid #173A8A;
    border-radius: 14px;
    padding: 18px;
    box-shadow: 0 6px 24px rgba(15, 42, 107, .07);
  }
  .vr-kpi.is-green { border-top-color: #0A9B4A; }
  .vr-kpi.is-amber { border-top-color: #D97706; }
  .vr-kpi.is-red { border-top-color: #DC2626; }
  .vr-kpi-label {
    font-size: 11.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #5A6478;
  }
  .vr-kpi-val {
    font-size: 23px;
    font-weight: 800;
    margin: 6px 0 4px;
    font-variant-numeric: tabular-nums;
    color: #173A8A;
  }
  .vr-kpi.is-green .vr-kpi-val { color: #0A9B4A; }
  .vr-kpi.is-amber .vr-kpi-val { color: #B45309; }
  .vr-kpi.is-red .vr-kpi-val { color: #B91C1C; }
  .vr-kpi-sub {
    font-size: 12.5px;
    color: #5A6478;
  }
  .vr-charts-grid {
    display: grid;
    grid-template-columns: 1.65fr 1fr;
    gap: 20px;
    margin-bottom: 22px;
  }
  .vr-chart-box {
    position: relative;
    height: 250px;
  }
  .vr-empty-box {
    border: 1.5px dashed #DCE3F0;
    border-radius: 10px;
    padding: 24px;
    text-align: center;
    color: #5A6478;
    background: #F8FAFC;
    font-size: 14px;
  }
  .vr-table-head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;
  }
  .vr-table-scroll {
    width: 100%;
    overflow-x: auto;
  }
  .vr-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }
  .vr-table th {
    background: #E8EEFA;
    color: #173A8A;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .03em;
    padding: 10px 8px;
    text-align: left;
    white-space: nowrap;
    border-bottom: 2px solid #C9D7F2;
  }
  .vr-table td {
    padding: 10px 8px;
    border-bottom: 1px solid #E5EBF5;
    vertical-align: middle;
    overflow-wrap: anywhere;
    word-break: break-word;
  }
  .vr-table tr:hover td {
    background: #F8FAFC;
  }
  .vr-num {
    text-align: right !important;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .vr-status-tag {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    background: #E8EEFA;
    color: #173A8A;
  }
  .vr-status-tag.is-ok { background: #DCFCE7; color: #14532D; }
  .vr-status-tag.is-warn { background: #FEF3C7; color: #92400E; }
  .vr-status-tag.is-bad { background: #FEE2E2; color: #991B1B; }
  .vr-pager {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 8px;
    margin-top: 16px;
    flex-wrap: wrap;
  }
  .vr-page-link {
    display: inline-flex;
    align-items: center;
    padding: 6px 12px;
    border-radius: 8px;
    border: 1px solid #DCE3F0;
    background: #fff;
    color: #173A8A;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
  }
  .vr-page-link.is-disabled {
    opacity: .45;
    pointer-events: none;
  }
  @media (max-width: 1024px) {
    .vr-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .vr-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .vr-charts-grid { grid-template-columns: 1fr; }
  }
  @media (max-width: 900px) {
    .vr-table thead { display: none; }
    .vr-table, .vr-table tbody, .vr-table tr, .vr-table td { display: block; width: 100%; }
    .vr-table tr {
      border: 1px solid #DCE3F0;
      border-radius: 12px;
      padding: 10px 14px;
      margin-bottom: 12px;
      background: #fff;
    }
    .vr-table td {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 12px;
      border: 0;
      border-bottom: 1px dashed #E5EBF5;
      padding: 6px 0;
      text-align: right !important;
      white-space: normal !important;
    }
    .vr-table td:last-child { border-bottom: 0; }
    .vr-table td::before {
      content: attr(data-label);
      font-size: 11.5px;
      font-weight: 700;
      color: #5A6478;
      text-align: left;
      flex-shrink: 0;
    }
  }
  @media (max-width: 600px) {
    .vr-filter-grid { grid-template-columns: 1fr; }
    .vr-kpi-grid { grid-template-columns: 1fr; }
  }
</style>

<div class="vr-page">
  <div class="vr-subbar">
    <div class="vr-inner vr-subbar-inner">
      <div class="vr-vendor-meta">
        <span class="vr-pill-code">Vendor Code: <?php echo e((string) $vendor['vendor_code']); ?></span>
        <strong style="font-size:14px;"><?php echo e((string) $vendor['business_name']); ?></strong>
      </div>
      <nav class="vr-subnav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="members.php">Members</a>
        <a href="ledger.php">Ledger</a>
        <a href="reports.php" class="is-active" aria-current="page">Reports</a>
        <a href="profile.php">Profile</a>
      </nav>
    </div>
  </div>

  <div class="vr-inner">
    <section class="vr-card">
      <div class="vr-header-row">
        <div>
          <div class="vr-badges">
            <span class="vr-badge-blue">Authorised Vendor Reports</span>
            <span class="vr-badge-green">Session Isolated</span>
          </div>
          <h1 class="vr-title">Date-Wise Performance &amp; Commission Reports</h1>
          <p class="vr-subtitle">
            Showing records exclusively for <strong><?php echo e((string) $vendor['business_name']); ?></strong>
            (<?php echo e((string) $vendor['vendor_code']); ?>) &bull; Period: <strong><?php echo e($range['label']); ?></strong>
          </p>
        </div>
        <div class="vr-actions">
          <?php if ($range['valid']): ?>
            <a href="<?php echo e($exportUrl); ?>" class="btn btn-primary">Export Ledger CSV</a>
            <a href="<?php echo e($exportSummaryUrl); ?>" class="btn btn-outline">Export Summary CSV</a>
            <a href="<?php echo e($printUrl); ?>" class="btn btn-outline">Print / PDF</a>
          <?php endif; ?>
          <a href="dashboard.php" class="btn btn-outline">&larr; Dashboard</a>
        </div>
      </div>
    </section>

    <section class="vr-card" aria-label="Report filters">
      <?php if ($rangeError !== null): ?>
        <div class="vr-alert-err" role="alert">
          <strong>Invalid Date Range:</strong> <?php echo e($rangeError); ?>
        </div>
      <?php endif; ?>

      <form method="get" action="reports.php" id="vendorReportFilterForm" class="vr-filter-grid">
        <div>
          <label for="period" class="vr-label">Report Period</label>
          <select id="period" name="period" class="vr-input">
            <?php foreach (VENDOR_REPORT_PERIODS as $p): ?>
              <option value="<?php echo e($p); ?>" <?php echo $range['period'] === $p ? 'selected' : ''; ?>>
                <?php echo e($p === 'all' ? 'All Time' : ucfirst($p)); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label for="from" class="vr-label">Start Date</label>
          <input id="from" name="from" type="date" class="vr-input" value="<?php echo e($range['from_input']); ?>">
        </div>

        <div>
          <label for="to" class="vr-label">End Date</label>
          <input id="to" name="to" type="date" class="vr-input" value="<?php echo e($range['to_input']); ?>">
        </div>

        <div>
          <label for="status" class="vr-label">Reg. Status</label>
          <select id="status" name="status" class="vr-input">
            <?php foreach (VENDOR_REPORT_STATUSES as $st): ?>
              <option value="<?php echo e($st); ?>" <?php echo $filters['status'] === $st ? 'selected' : ''; ?>>
                <?php echo e($st === 'all' ? 'All Statuses' : ucfirst($st)); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label for="card_type" class="vr-label">Card Type</label>
          <select id="card_type" name="card_type" class="vr-input">
            <?php foreach (VENDOR_REPORT_CARDS as $ct): ?>
              <option value="<?php echo e($ct); ?>" <?php echo $filters['card_type'] === $ct ? 'selected' : ''; ?>>
                <?php echo e(match ($ct) {
                    'health' => 'Health Card (H)',
                    'gold' => 'Gold Card (G)',
                    'none' => 'Free Awareness',
                    default => 'All Cards',
                }); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label for="payment_method" class="vr-label">Payment Method</label>
          <select id="payment_method" name="payment_method" class="vr-input">
            <?php foreach (VENDOR_REPORT_PAYMENT_METHODS as $pm): ?>
              <option value="<?php echo e($pm); ?>" <?php echo $filters['payment_method'] === $pm ? 'selected' : ''; ?>>
                <?php echo e(match ($pm) {
                    'cash' => 'Cash (In-Person)',
                    'online' => 'Online (Razorpay)',
                    default => 'All Methods',
                }); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label for="q" class="vr-label">Search</label>
          <input id="q" name="q" type="search" class="vr-input" placeholder="Name / ID / Txn" maxlength="100" value="<?php echo e($filters['search']); ?>">
        </div>

        <div class="vr-filter-btns">
          <button type="submit" class="btn btn-primary">Generate Report</button>
          <a href="reports.php" class="btn btn-outline">Reset Filters</a>
        </div>
      </form>
    </section>

    <section class="vr-kpi-grid" aria-label="Report summary KPIs">
      <div class="vr-kpi">
        <div class="vr-kpi-label">Total Records</div>
        <div class="vr-kpi-val"><?php echo number_format($summary['total_records']); ?></div>
        <div class="vr-kpi-sub">Matching selected period</div>
      </div>

      <div class="vr-kpi is-green">
        <div class="vr-kpi-label">Conversion Volume</div>
        <div class="vr-kpi-val">
          <?php echo number_format($summary['approved_count']); ?>
          <span style="font-size:14px; color:#5A6478;">(<?php echo number_format($summary['conversion_rate'], 1); ?>%)</span>
        </div>
        <div class="vr-kpi-sub">
          Paid Cards: <?php echo number_format($summary['paid_card_conversions']); ?> (H: <?php echo number_format($summary['health_conversions']); ?> &bull; G: <?php echo number_format($summary['gold_conversions']); ?>)
        </div>
      </div>

      <div class="vr-kpi is-amber">
        <div class="vr-kpi-label">Pending</div>
        <div class="vr-kpi-val"><?php echo number_format($summary['pending_count']); ?></div>
        <div class="vr-kpi-sub">Awaiting completion</div>
      </div>

      <div class="vr-kpi is-red">
        <div class="vr-kpi-label">Rejected / Cancelled</div>
        <div class="vr-kpi-val"><?php echo number_format($summary['rejected_count']); ?></div>
        <div class="vr-kpi-sub">Failed, cancelled, refunded</div>
      </div>

      <div class="vr-kpi">
        <div class="vr-kpi-label">Member Revenue</div>
        <div class="vr-kpi-val">&#8377;<?php echo number_format($summary['total_revenue'], 2); ?></div>
        <div class="vr-kpi-sub">Successful collections</div>
      </div>

      <div class="vr-kpi is-green">
        <div class="vr-kpi-label">Total Commission</div>
        <div class="vr-kpi-val">&#8377;<?php echo number_format($summary['total_commission'], 2); ?></div>
        <div class="vr-kpi-sub">Avg &#8377;<?php echo number_format($summary['avg_commission'], 2); ?> / conversion</div>
      </div>

      <div class="vr-kpi">
        <div class="vr-kpi-label">Commission Paid</div>
        <div class="vr-kpi-val">&#8377;<?php echo number_format($summary['commission_paid'], 2); ?></div>
        <div class="vr-kpi-sub">Settled payouts</div>
      </div>

      <div class="vr-kpi is-green">
        <div class="vr-kpi-label">Commission Pending</div>
        <div class="vr-kpi-val">&#8377;<?php echo number_format($summary['commission_pending'], 2); ?></div>
        <div class="vr-kpi-sub">Payable balance</div>
      </div>
    </section>

    <section class="vr-charts-grid" aria-label="Report summary charts">
      <div class="vr-card" style="margin-bottom:0;">
        <h2 style="margin:0 0 4px; font-size:18px; color:#173A8A;">Activity &amp; Commission Trend</h2>
        <p class="vr-subtitle" style="margin-bottom:14px;">Date-wise registrations and commission earned for <?php echo e($range['label']); ?></p>
        <?php if ($charts['trend'] === []): ?>
          <div class="vr-empty-box">No chart activity found for the selected filters.</div>
        <?php else: ?>
          <div class="vr-chart-box"><canvas id="vendorReportTrendChart"></canvas></div>
        <?php endif; ?>
      </div>

      <div class="vr-card" style="margin-bottom:0;">
        <h2 style="margin:0 0 4px; font-size:18px; color:#173A8A;">Card Type Mix</h2>
        <p class="vr-subtitle" style="margin-bottom:14px;">Health Card (H), Gold Card (G), and Free Awareness</p>
        <?php if (($charts['card_mix']['health'] + $charts['card_mix']['gold'] + $charts['card_mix']['none']) === 0): ?>
          <div class="vr-empty-box">No card breakdown available for this period.</div>
        <?php else: ?>
          <div class="vr-chart-box"><canvas id="vendorReportCardChart"></canvas></div>
        <?php endif; ?>
      </div>
    </section>

    <section class="vr-card" style="margin-top:22px; margin-bottom:0;" aria-label="Detailed vendor report">
      <div class="vr-table-head">
        <div>
          <h2 style="margin:0 0 2px; font-size:18px; color:#173A8A;">Detailed Report Records</h2>
          <div class="vr-subtitle">
            Showing <?php echo $totalRows > 0 ? ($offset + 1) : 0; ?>–<?php echo min($offset + $perPage, $totalRows); ?>
            of <?php echo number_format($totalRows); ?> records
          </div>
        </div>
        <?php if ($range['valid']): ?>
          <a href="<?php echo e($exportUrl); ?>" class="btn btn-outline">Download CSV</a>
        <?php endif; ?>
      </div>

      <?php if ($rows === []): ?>
        <div class="vr-empty-box">
          <div style="font-weight:700;">No report records found.</div>
          <div style="margin-top:4px;">Try adjusting the report period, status, or search filters.</div>
        </div>
      <?php else: ?>
        <div class="vr-table-scroll">
          <table class="vr-table">
            <thead>
              <tr>
                <th>Date</th>
                <th>Transaction ID</th>
                <th>Method</th>
                <th>Member Name</th>
                <th>Member ID</th>
                <th>Card Type</th>
                <th class="vr-num">Reg. Amount</th>
                <th class="vr-num">Revenue</th>
                <th class="vr-num">Comm %</th>
                <th class="vr-num">Commission</th>
                <th class="vr-num">Paid</th>
                <th class="vr-num">Pending</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $row): ?>
                <?php
                  $payStatus = (string) ($row['payment_status'] ?? 'pending');
                  $tagClass = match ($payStatus) {
                      'paid', 'successful' => 'vr-status-tag is-ok',
                      'pending', 'partially_paid' => 'vr-status-tag is-warn',
                      'failed', 'cancelled', 'refunded' => 'vr-status-tag is-bad',
                      default => 'vr-status-tag',
                  };
                  $cardLabel = match ((string) ($row['card_type'] ?? 'none')) {
                      'health' => 'Health (H)',
                      'gold' => 'Gold (G)',
                      default => 'Awareness',
                  };
                ?>
                <tr>
                  <td data-label="Date" style="white-space:nowrap;"><?php echo e(date('d M Y, H:i', strtotime((string) $row['report_date']))); ?></td>
                  <td data-label="Transaction ID" style="font-weight:700;"><?php echo e((string) $row['transaction_id']); ?></td>
                  <td data-label="Method"><?php echo e(vendor_report_payment_method_label($row['payment_method'] ?? null, $row['payment_gateway'] ?? null)); ?></td>
                  <td data-label="Member Name"><?php echo e((string) $row['member_name']); ?></td>
                  <td data-label="Member ID" style="font-weight:700; color:#173A8A; white-space:nowrap;"><?php echo e((string) $row['member_code']); ?></td>
                  <td data-label="Card Type"><?php echo e($cardLabel); ?></td>
                  <td data-label="Reg. Amount" class="vr-num">&#8377;<?php echo number_format((float) $row['registration_amount'], 2); ?></td>
                  <td data-label="Revenue" class="vr-num">&#8377;<?php echo number_format((float) $row['member_revenue'], 2); ?></td>
                  <td data-label="Comm %" class="vr-num"><?php echo number_format((float) $row['commission_percent'], 2); ?>%</td>
                  <td data-label="Commission" class="vr-num" style="font-weight:700;">&#8377;<?php echo number_format((float) $row['total_commission'], 2); ?></td>
                  <td data-label="Paid" class="vr-num">&#8377;<?php echo number_format((float) $row['commission_paid'], 2); ?></td>
                  <td data-label="Pending" class="vr-num">&#8377;<?php echo number_format((float) $row['commission_pending'], 2); ?></td>
                  <td data-label="Status">
                    <span class="<?php echo e($tagClass); ?>"><?php echo e(ucwords(str_replace('_', ' ', $payStatus))); ?></span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($totalPages > 1): ?>
          <nav class="vr-pager" aria-label="Report pagination">
            <a class="vr-page-link <?php echo $page <= 1 ? 'is-disabled' : ''; ?>" href="?<?php echo e(http_build_query($filterQuery + ['page' => max(1, $page - 1)])); ?>">Previous</a>
            <span class="vr-page-link is-disabled">Page <?php echo $page; ?> / <?php echo $totalPages; ?></span>
            <a class="vr-page-link <?php echo $page >= $totalPages ? 'is-disabled' : ''; ?>" href="?<?php echo e(http_build_query($filterQuery + ['page' => min($totalPages, $page + 1)])); ?>">Next</a>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  var periodEl = document.getElementById('period');
  var fromEl = document.getElementById('from');
  var toEl = document.getElementById('to');

  if (periodEl && fromEl && toEl) {
    var syncPeriodOnDateChange = function () {
      periodEl.value = 'custom';
    };
    fromEl.addEventListener('change', syncPeriodOnDateChange);
    toEl.addEventListener('change', syncPeriodOnDateChange);
  }

  if (typeof Chart === 'undefined') {
    return;
  }

  var trendData = <?php echo json_encode($charts['trend'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
  var trendCanvas = document.getElementById('vendorReportTrendChart');
  if (trendCanvas && trendData.length > 0) {
    new Chart(trendCanvas, {
      type: 'bar',
      data: {
        labels: trendData.map(function (d) { return d.label; }),
        datasets: [
          {
            label: 'Registrations',
            data: trendData.map(function (d) { return d.total_count; }),
            backgroundColor: '#173A8A',
            borderRadius: 6,
            yAxisID: 'y'
          },
          {
            label: 'Commission (INR)',
            data: trendData.map(function (d) { return d.total_commission; }),
            type: 'line',
            borderColor: '#0A9B4A',
            backgroundColor: '#0A9B4A',
            borderWidth: 3,
            tension: 0.25,
            yAxisID: 'y1'
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
          y: { beginAtZero: true, grace: '15%', ticks: { precision: 0 } },
          y1: { beginAtZero: true, grace: '15%', position: 'right', grid: { drawOnChartArea: false } }
        }
      }
    });
  }

  var cardMix = <?php echo json_encode([
      $charts['card_mix']['health'],
      $charts['card_mix']['gold'],
      $charts['card_mix']['none'],
  ]); ?>;
  var cardCanvas = document.getElementById('vendorReportCardChart');
  if (cardCanvas && (cardMix[0] + cardMix[1] + cardMix[2]) > 0) {
    new Chart(cardCanvas, {
      type: 'doughnut',
      data: {
        labels: ['Health Card (H)', 'Gold Card (G)', 'Free Awareness'],
        datasets: [{
          data: cardMix,
          backgroundColor: ['#173A8A', '#FFDF00', '#0A9B4A'],
          borderWidth: 1
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false
      }
    });
  }
})();
</script>

<?php
if (is_file($centralFooter)) {
    require_once $centralFooter;
} else {
    ?>
</main>
<script src="../../assets/js/main.js"></script>
</body>
</html>
<?php
}