<?php
/**
 * Aapla Sarthi - Team F (Task F-NEW-3)
 * File: modules/vendors/commission_reports.php
 * Purpose: Vendor Commission Summary (Earned, Pending, Paid, Reversed/Cancelled),
 *          Itemized Commission Ledger, Registration Summary & Print/CSV Export UI.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/ledger_query.php';

if (!function_exists('as_e')) {
    function as_e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

// Explicit RBAC guard (do not rely only on the helper in ledger_query.php).
$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$pdo = get_db_connection();
$vendorId = get_authenticated_vendor_id($pdo);

$vendorStmt = $pdo->prepare(
    'SELECT v.id, v.vendor_code, v.business_name, v.approval_status, v.activation_status, u.status AS user_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.id = :id
     LIMIT 1'
);
$vendorStmt->execute([':id' => $vendorId]);
$vendor = $vendorStmt->fetch();

if (
    !$vendor
    || $vendor['approval_status'] !== 'approved'
    || $vendor['activation_status'] !== 'active'
    || $vendor['user_status'] !== 'active'
) {
    deny_unauthorized_access(403, 'Your Authorised Vendor account is not active.');
}

$qs = static fn(string $key): string => isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : '';

$allowedPeriods = ['all', 'daily', 'weekly', 'monthly', 'yearly', 'custom'];
$period = in_array($qs('period'), $allowedPeriods, true) ? $qs('period') : 'all';

$isRealDate = static function (string $v): bool {
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $v);
    return $dt !== false && $dt->format('Y-m-d') === $v;
};
$fromDate = $isRealDate($qs('from_date')) ? $qs('from_date') : null;
$toDate = $isRealDate($qs('to_date')) ? $qs('to_date') : null;
if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}

$allowedPayStatuses = ['pending', 'paid', 'partially_paid', 'cancelled'];
$paymentStatus = in_array($qs('payment_status'), $allowedPayStatuses, true) ? $qs('payment_status') : null;

// Dates typed while "All Time" is selected were silently ignored: treat them as a custom range.
if ($period === 'all' && ($fromDate !== null || $toDate !== null)) {
    $period = 'custom';
}

$page = max(1, (int) $qs('page'));
$perPage = 20;

$summary = get_vendor_report_summary($pdo, $period, $fromDate, $toDate);

$range = resolve_date_filter_range($period, $fromDate, $toDate);
$revWhere = "WHERE recipient_type = 'vendor' AND vendor_id = :vendor_id AND status = 'cancelled'";
$revParams = [':vendor_id' => $vendorId];
if ($range['start'] !== null) {
    $revWhere .= " AND DATE(calculation_date) >= :start_date";
    $revParams[':start_date'] = substr((string) $range['start'], 0, 10);
}
if ($range['end'] !== null) {
    // DATE() so a DATETIME column still includes the whole end day.
    $revWhere .= " AND DATE(calculation_date) <= :end_date";
    $revParams[':end_date'] = substr((string) $range['end'], 0, 10);
}
$revStmt = $pdo->prepare("
    SELECT
        COUNT(id) AS reversed_count,
        COALESCE(SUM(commission_amount), 0.00) AS reversed_amount
    FROM commission_ledger
    {$revWhere}
");
$revStmt->execute($revParams);
$revRow = $revStmt->fetch() ?: ['reversed_count' => 0, 'reversed_amount' => 0.00];

$ledgerData = get_vendor_ledger_paginated(
    $pdo,
    $page,
    $perPage,
    $period,
    $fromDate,
    $toDate,
    $paymentStatus
);
$totalPages = max(1, (int) $ledgerData['total_pages']);
if ($page > $totalPages) {
    $page = $totalPages;
    $ledgerData = get_vendor_ledger_paginated($pdo, $page, $perPage, $period, $fromDate, $toDate, $paymentStatus);
}
$rows = $ledgerData['rows'];

$filterQuery = http_build_query(array_filter([
    'period'         => $period,
    'from_date'      => $fromDate,
    'to_date'        => $toDate,
    'payment_status' => $paymentStatus,
], static fn($v) => $v !== null && $v !== ''));

$basePath = '../../';
$pageTitle = 'Vendor Commission Reports';
require_once __DIR__ . '/../../includes/header.php';
?>

<style>
  :root {
    --ref-blue: #0A3D8F;
    --ref-blue-deep: #0B3D91;
    --ref-green: #0E9F6E;
    --ref-green-deep: #0A9B4A;
    --ref-bg: #EDF1F8;
    --ref-card: #FFFFFF;
    --ref-text: #1A2540;
    --ref-muted: #68748C;
    --ref-border: #DDE4F0;
    --ref-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }
  .vd-workspace {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    min-height: 70vh;
    padding-bottom: 48px;
  }
  .vd-workspace * {
    box-sizing: border-box;
  }
  .vd-container {
    width: 100%;
    max-width: 1280px;
    margin-left: auto;
    margin-right: auto;
    padding-left: 20px;
    padding-right: 20px;
  }
  .vd-subbar {
    background-color: #FFFFFF;
    border-bottom: 1px solid #E5E7EB;
    box-shadow: 0 1px 3px rgba(11, 61, 145, 0.04);
  }
  .vd-subbar-inner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-top: 12px;
    padding-bottom: 12px;
  }
  .vd-vendor-id-group {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }
  .vd-vendor-name {
    font-weight: 700;
    font-size: 14px;
    color: var(--ref-text);
    overflow-wrap: anywhere;
  }
  .vd-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
  }
  .vd-badge-blue {
    background-color: #EEF4FF;
    color: var(--ref-blue-deep);
    border: 1px solid var(--ref-border);
  }
  .vd-portal-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
  }
  .vd-nav-link {
    font-size: 13px;
    font-weight: 600;
    color: #374151;
    text-decoration: none;
    transition: color 0.15s ease;
  }
  .vd-nav-link:hover {
    color: var(--ref-blue);
  }
  .vd-nav-link.is-active {
    color: var(--ref-blue);
    font-weight: 800;
    text-decoration: underline;
    text-underline-offset: 6px;
    text-decoration-thickness: 2px;
  }
  .vd-logout-form {
    display: inline;
    margin: 0;
  }
  .vd-logout-btn {
    border: 1px solid #FCA5A5;
    border-radius: 999px;
    padding: 6px 14px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: #DC2626;
    background-color: #FFFFFF;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .vd-logout-btn:hover {
    background-color: #FEF2F2;
    color: #B91C1C;
  }
  .vp-shell {
    max-width: 1360px;
    margin: 0 auto;
    padding: 24px 20px 0;
  }
  .vp-box {
    background: #ffffff;
    border: 1px solid var(--ref-border);
    border-radius: 14px;
    padding: 22px 24px;
    box-shadow: 0 6px 20px rgba(15, 42, 107, 0.06);
    margin-bottom: 20px;
  }
  .vp-top-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
  }
  .vp-heading {
    margin: 0 0 4px;
    font-size: 22px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sub {
    margin: 0;
    font-size: 13.5px;
    color: #5a6478;
  }
  .vp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 20px;
  }
  .vp-kpi-card {
    background: #ffffff;
    border: 1px solid var(--ref-border);
    border-top: 4px solid #173a8a;
    border-radius: 14px;
    padding: 18px 20px;
    box-shadow: 0 6px 20px rgba(15, 42, 107, 0.06);
  }
  .vp-kpi-card.is-warn { border-top-color: #d97706; }
  .vp-kpi-card.is-ok   { border-top-color: #0e9f6e; }
  .vp-kpi-card.is-err  { border-top-color: #dc2626; }
  .vp-kpi-val {
    font-size: 22px;
    font-weight: 800;
    margin: 6px 0 4px;
    color: #13213f;
    font-variant-numeric: tabular-nums;
  }
  .vp-filter-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr 1.2fr auto;
    gap: 14px;
    align-items: end;
  }
  .vp-field label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #475569;
    margin-bottom: 6px;
  }
  .vp-control {
    width: 100%;
    padding: 9px 11px;
    font-size: 13.5px;
    color: #13213f;
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
  }
  .vp-btn-primary {
    padding: 10px 16px;
    border: 0;
    border-radius: 10px;
    background: #173a8a;
    color: #ffffff;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
    cursor: pointer;
  }
  .vp-btn-green {
    padding: 9px 14px;
    border: 0;
    border-radius: 10px;
    background: #0e9f6e;
    color: #ffffff;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
    cursor: pointer;
  }
  .vp-btn-sec {
    padding: 9px 14px;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    background: #ffffff;
    color: #13213f;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
    cursor: pointer;
  }
  .vp-table-wrap {
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    margin-top: 14px;
  }
  .vp-ledger-table {
    width: 100%;
    min-width: 1320px;
    border-collapse: collapse;
    font-size: 12.5px;
    color: #13213f;
  }
  .vp-ledger-table thead th {
    background: #f0f5ff;
    color: #173a8a;
    white-space: nowrap;
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    padding: 12px 10px;
    text-align: left;
    border-bottom: 1px solid #dce3f0;
  }
  .vp-ledger-table tbody td {
    padding: 11px 10px;
    white-space: nowrap;
    border-bottom: 1px solid #edf0f5;
  }
  .vp-ledger-table tbody tr:hover {
    background: #f8fafd;
  }
  .vp-amount {
    font-variant-numeric: tabular-nums;
    font-weight: 700;
  }
  .vp-st-pill {
    display: inline-block;
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 10.5px;
    font-weight: 800;
    text-transform: capitalize;
  }
  .vp-st-paid { background: #dcfce7; color: #166534; }
  .vp-st-partial { background: #fef3c7; color: #92400e; }
  .vp-st-pending { background: #dbeafe; color: #1e40af; }
  .vp-st-cancelled { background: #fee2e2; color: #991b1b; }
  .vp-st-neutral { background: #e5e7eb; color: #374151; }
  @media (max-width: 1024px) {
    .vp-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .vp-filter-grid { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 600px) {
    .vp-kpi-grid { grid-template-columns: 1fr; }
    .vp-filter-grid { grid-template-columns: 1fr; }
  }
  @media print {
    .no-print, .vd-subbar, nav, footer { display: none !important; }
    .vd-workspace { background: #ffffff !important; padding-bottom: 0 !important; }
    .vp-box, .vp-kpi-card { box-shadow: none !important; }
  }
</style>

<div class="vd-workspace">
  <div class="vd-subbar">
    <div class="vd-container vd-subbar-inner">
      <div class="vd-vendor-id-group">
        <span class="vd-badge vd-badge-blue">Vendor Code: <?php echo as_e((string) $vendor['vendor_code']); ?></span>
        <span class="vd-vendor-name"><?php echo as_e((string) $vendor['business_name']); ?></span>
      </div>
      <nav class="vd-portal-nav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php" class="vd-nav-link">Dashboard</a>
        <a href="members.php" class="vd-nav-link">Members</a>
        <a href="ledger.php" class="vd-nav-link">Ledger</a>
        <a href="reports.php" class="vd-nav-link">Reports</a>
        <a href="profile.php" class="vd-nav-link">Profile</a>
        <form method="post" action="logout.php" class="vd-logout-form">
          <?php echo csrf_input(); ?>
          <button type="submit" class="vd-logout-btn">Logout</button>
        </form>
      </nav>
    </div>
  </div>

  <div class="vp-shell">
    <section class="vp-box">
      <div class="vp-top-bar">
        <div>
          <h1 class="vp-heading">Vendor Commission Ledger &amp; Reports</h1>
          <p class="vp-sub">
            Commissions apply strictly to verified, successful member registrations. Refunded or cancelled transactions are automatically reversed.
          </p>
        </div>
        <div class="no-print" style="display:flex; flex-wrap:wrap; gap:8px;">
          <a href="export_vendor_report.php?type=commission&amp;<?= as_e($filterQuery) ?>" class="vp-btn-green">
            Download Commission CSV
          </a>
          <a href="export_vendor_report.php?type=registrations&amp;<?= as_e($filterQuery) ?>" class="vp-btn-primary">
            Download Registration CSV
          </a>
          <button type="button" onclick="window.print()" class="vp-btn-sec">Print Report</button>
        </div>
      </div>
    </section>

    <section class="vp-box no-print">
      <form method="get" action="commission_reports.php" class="vp-filter-grid">
        <div class="vp-field">
          <label for="period">Period</label>
          <select id="period" name="period" class="vp-control">
            <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>All Time</option>
            <option value="daily" <?= $period === 'daily' ? 'selected' : '' ?>>Today</option>
            <option value="weekly" <?= $period === 'weekly' ? 'selected' : '' ?>>This Week</option>
            <option value="monthly" <?= $period === 'monthly' ? 'selected' : '' ?>>This Month</option>
            <option value="yearly" <?= $period === 'yearly' ? 'selected' : '' ?>>This Year</option>
            <option value="custom" <?= $period === 'custom' ? 'selected' : '' ?>>Custom Range</option>
          </select>
        </div>
        <div class="vp-field">
          <label for="from_date">From Date</label>
          <input type="date" id="from_date" name="from_date" class="vp-control" value="<?= as_e((string) ($fromDate ?? '')) ?>">
        </div>
        <div class="vp-field">
          <label for="to_date">To Date</label>
          <input type="date" id="to_date" name="to_date" class="vp-control" value="<?= as_e((string) ($toDate ?? '')) ?>">
        </div>
        <div class="vp-field">
          <label for="payment_status">Payout Status</label>
          <select id="payment_status" name="payment_status" class="vp-control">
            <option value="">All Statuses</option>
            <option value="pending" <?= $paymentStatus === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="partially_paid" <?= $paymentStatus === 'partially_paid' ? 'selected' : '' ?>>Partially Paid</option>
            <option value="paid" <?= $paymentStatus === 'paid' ? 'selected' : '' ?>>Paid</option>
            <option value="cancelled" <?= $paymentStatus === 'cancelled' ? 'selected' : '' ?>>Reversed / Cancelled</option>
          </select>
        </div>
        <div style="display:flex; gap:8px;">
          <button type="submit" class="vp-btn-primary">Apply Filter</button>
          <a href="commission_reports.php" class="vp-btn-sec">Reset</a>
        </div>
      </form>
    </section>

    <div class="vp-kpi-grid">
      <div class="vp-kpi-card">
        <div class="vp-sub">Total Earned Commission</div>
        <div class="vp-kpi-val">&#8377;<?= number_format((float) $summary['total_commission'], 2) ?></div>
        <div class="vp-sub"><?= (int) $summary['total_transactions'] ?> eligible registrations</div>
      </div>
      <div class="vp-kpi-card is-warn">
        <div class="vp-sub">Pending Commission</div>
        <div class="vp-kpi-val">&#8377;<?= number_format((float) $summary['commission_pending'], 2) ?></div>
        <div class="vp-sub">Awaiting payout</div>
      </div>
      <div class="vp-kpi-card is-ok">
        <div class="vp-sub">Paid Commission</div>
        <div class="vp-kpi-val">&#8377;<?= number_format((float) $summary['commission_paid'], 2) ?></div>
        <div class="vp-sub">Settled</div>
      </div>
      <div class="vp-kpi-card is-err">
        <div class="vp-sub">Reversed / Cancelled</div>
        <div class="vp-kpi-val">&#8377;<?= number_format((float) $revRow['reversed_amount'], 2) ?></div>
        <div class="vp-sub"><?= (int) $revRow['reversed_count'] ?> refunded/cancelled</div>
      </div>
    </div>

    <section class="vp-box">
      <div class="vp-top-bar">
        <div>
          <h2 class="vp-heading" style="font-size:18px;">Itemized Commission Breakdown</h2>
          <p class="vp-sub">12-column vendor commission ledger</p>
        </div>
        <div class="vp-sub">
          Total Records: <strong><?= (int) $ledgerData['total'] ?></strong> &middot;
          Page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </div>
      </div>

      <div class="vp-table-wrap">
        <table class="vp-ledger-table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Transaction ID</th>
              <th>Member Name</th>
              <th>Member ID</th>
              <th>Card Type</th>
              <th>Reg. Amount</th>
              <th>Net Base</th>
              <th>Rate (%)</th>
              <th>Commission</th>
              <th>Paid</th>
              <th>Pending</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
          <?php if (empty($rows)): ?>
            <tr>
              <td colspan="12" style="text-align:center; padding:36px 16px; color:#5a6478;">
                No commission records found for the selected criteria.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($rows as $row): ?>
              <?php
              $pStatus = strtolower((string) ($row['payment_status'] ?? 'pending'));
              $pillClass = match ($pStatus) {
                  'paid'           => 'vp-st-paid',
                  'partially_paid' => 'vp-st-partial',
                  'pending'        => 'vp-st-pending',
                  'cancelled'      => 'vp-st-cancelled',
                  default          => 'vp-st-neutral',
              };
              $statusLabel = $pStatus === 'cancelled'
                  ? 'Reversed / Cancelled'
                  : ucwords(str_replace('_', ' ', $pStatus));
              ?>
              <tr>
                <td><?= as_e(($ts = strtotime((string) ($row['ledger_date'] ?? ''))) !== false ? date('d-M-Y', $ts) : '-') ?></td>
                <td><strong><?= as_e((string) $row['transaction_id']) ?></strong></td>
                <td><?= as_e((string) ($row['member_name'] ?? 'N/A')) ?></td>
                <td><?= as_e((string) ($row['member_id'] ?? 'N/A')) ?></td>
                <td><?= as_e((string) ($row['card_type'] ?? 'N/A')) ?></td>
                <td class="vp-amount">&#8377;<?= number_format((float) ($row['registration_amount'] ?? 0), 2) ?></td>
                <td class="vp-amount">&#8377;<?= number_format((float) ($row['member_revenue'] ?? 0), 2) ?></td>
                <td><?= number_format((float) ($row['commission_percentage'] ?? 0), 2) ?>%</td>
                <td class="vp-amount">&#8377;<?= number_format((float) ($row['total_commission'] ?? 0), 2) ?></td>
                <td class="vp-amount">&#8377;<?= number_format((float) ($row['commission_paid'] ?? 0), 2) ?></td>
                <td class="vp-amount">&#8377;<?= number_format((float) ($row['commission_pending'] ?? 0), 2) ?></td>
                <td><span class="vp-st-pill <?= as_e($pillClass) ?>"><?= as_e($statusLabel) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if ($totalPages > 1): ?>
        <div class="no-print" style="display:flex; gap:8px; justify-content:center; margin-top:18px; flex-wrap:wrap;">
          <?php for ($p = max(1, $page - 3); $p <= min($totalPages, $page + 3); $p++): ?>
            <?php $pageUrl = 'commission_reports.php?' . ($filterQuery !== '' ? $filterQuery . '&' : '') . 'page=' . $p; ?>
            <a href="<?= as_e($pageUrl) ?>" class="<?= $p === $page ? 'vp-btn-primary' : 'vp-btn-sec' ?>">
              <?= (int) $p ?>
            </a>
          <?php endfor; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>