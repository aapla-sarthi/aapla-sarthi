<?php
declare(strict_types=1);

/**
 * Team F — Member 7: Authorised Vendor Commission Ledger
 * Read-only, session-scoped view of the vendor's commission_ledger records.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/ledger_query.php';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}
if (!function_exists('as_e')) {
    function as_e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$userId = current_user_id();
if ($userId === null || !is_numeric((string) $userId) || (int) $userId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
}

$pdo = get_db_connection();

// Resolve vendor profile from the authenticated session. Never accept vendor IDs from the URL.
$vendorStmt = $pdo->prepare(
    'SELECT v.id, v.user_id, v.vendor_code, v.business_name, v.approval_status, v.activation_status,
            u.status AS user_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.user_id = :user_id
     LIMIT 1'
);
$vendorStmt->execute([':user_id' => (int) $userId]);
$vendor = $vendorStmt->fetch();

if (!$vendor) {
    deny_unauthorized_access(403, 'Authorised Vendor profile not found for this account.');
}
if (
    $vendor['approval_status'] !== 'approved'
    || $vendor['activation_status'] !== 'active'
    || $vendor['user_status'] !== 'active'
) {
    deny_unauthorized_access(403, 'Your Authorised Vendor account is not approved and active.');
}

// Validate filters before passing them to the shared query layer.
$allowedPeriods = ['all', 'daily', 'weekly', 'monthly', 'yearly', 'custom'];
$period = strtolower(trim(is_string($_GET['period'] ?? null) ? $_GET['period'] : 'all'));
if (!in_array($period, $allowedPeriods, true)) {
    $period = 'all';
}

$fromDate = isset($_GET['from_date']) && is_string($_GET['from_date']) ? trim($_GET['from_date']) : '';
$toDate = isset($_GET['to_date']) && is_string($_GET['to_date']) ? trim($_GET['to_date']) : '';
$dateError = null;
$isValidDate = static function (string $value): bool {
    if ($value === '') {
        return true;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};

if (!$isValidDate($fromDate) || !$isValidDate($toDate)) {
    $fromDate = '';
    $toDate = '';
    $dateError = 'Invalid date. Please select a valid date.';
}
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
    $dateError = 'The date range was adjusted because the start date was later than the end date.';
}
// Dates typed while "All Time" is selected were silently ignored: treat them as a custom range.
if ($period === 'all' && ($fromDate !== '' || $toDate !== '')) {
    $period = 'custom';
}
if ($period === 'custom' && $fromDate === '' && $toDate === '') {
    $dateError = $dateError ?? 'Select at least one date for a custom range.';
}

$paymentStatus = strtolower(trim(is_string($_GET['payment_status'] ?? null) ? $_GET['payment_status'] : ''));
$allowedStatuses = ['', 'pending', 'paid', 'partially_paid', 'cancelled'];
if (!in_array($paymentStatus, $allowedStatuses, true)) {
    $paymentStatus = '';
}

$paymentMethod = strtolower(trim(is_string($_GET['payment_method'] ?? null) ? $_GET['payment_method'] : ''));
if (!in_array($paymentMethod, ['', 'cash', 'online'], true)) {
    $paymentMethod = '';
}

$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($page === false || $page === null) ? 1 : max(1, $page);
$perPage = 20;

try {
    $ledger = get_vendor_ledger_paginated(
        $pdo,
        $page,
        $perPage,
        $period,
        $period === 'custom' ? ($fromDate !== '' ? $fromDate : null) : null,
        $period === 'custom' ? ($toDate !== '' ? $toDate : null) : null,
        $paymentStatus !== '' ? $paymentStatus : null,
        $paymentMethod
    );
} catch (Throwable $e) {
    error_log('[Team F Ledger] ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load the vendor ledger right now. Please try again later.');
}

$totalRows = (int) $ledger['total'];
$totalPages = max(1, (int) $ledger['total_pages']);
$currentPage = min((int) $ledger['page'], $totalPages);
$rows = $ledger['rows'];

$filterQuery = [
    'period' => $period,
    'from_date' => $period === 'custom' ? $fromDate : '',
    'to_date' => $period === 'custom' ? $toDate : '',
    'payment_status' => $paymentStatus,
    'payment_method' => $paymentMethod,
];
$paginationUrl = static function (int $targetPage) use ($filterQuery): string {
    return 'ledger.php?' . http_build_query($filterQuery + ['page' => $targetPage]);
};

$statusClass = static function (string $status): string {
    return match (strtolower($status)) {
        'paid' => 'vp-st-paid',
        'partially_paid' => 'vp-st-partial',
        'pending' => 'vp-st-pending',
        'cancelled' => 'vp-st-cancelled',
        default => 'vp-st-neutral',
    };
};

$basePath = '../../';
$pageTitle = 'Vendor Commission Ledger';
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
    border: 1px solid #dce3f0;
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
  .vp-tag {
    display: inline-block;
    background: #eef4ff;
    color: #173a8a;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.05em;
    padding: 4px 10px;
    border-radius: 999px;
  }
  .vp-pill-ok {
    display: inline-block;
    background: #dcfce7;
    color: #166534;
    font-size: 11px;
    font-weight: 800;
    padding: 4px 10px;
    border-radius: 999px;
  }
  .vp-heading {
    margin: 6px 0 4px;
    font-size: 22px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sec-title {
    margin: 0;
    font-size: 17px;
    font-weight: 800;
    color: #173a8a;
  }
  .vp-sub {
    margin: 0;
    font-size: 13.5px;
    color: #5a6478;
  }
  .vp-filter-grid {
    display: grid;
    grid-template-columns: 1.1fr 1fr 1fr 1.1fr 1fr auto;
    gap: 14px;
    align-items: end;
    margin-top: 14px;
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
    box-sizing: border-box;
    padding: 9px 11px;
    font-size: 13.5px;
    color: #13213f;
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
  }
  .vp-control:focus {
    outline: none;
    border-color: #173a8a;
    box-shadow: 0 0 0 3px rgba(23, 58, 138, 0.14);
  }
  .vp-filter-actions {
    display: flex;
    gap: 8px;
  }
  .vp-btn-primary {
    padding: 10px 16px;
    border: 0;
    border-radius: 10px;
    background: #173a8a;
    color: #ffffff;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
    cursor: pointer;
  }
  .vp-btn-primary:hover {
    background: #0f2a6b;
  }
  .vp-btn-sec {
    padding: 9px 14px;
    border: 1.5px solid #cbd5e1;
    border-radius: 10px;
    background: #ffffff;
    color: #13213f;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    display: inline-block;
  }
  .vp-alert-warn {
    padding: 10px 14px;
    border-radius: 10px;
    font-size: 13px;
    background: #fef3c7;
    color: #78350f;
    border: 1px solid #fcd34d;
    margin-top: 12px;
  }
  .vp-table-wrap {
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    margin-top: 14px;
  }
  .vp-ledger-table {
    width: 100%;
    min-width: 1420px;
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
  .vp-pag-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-top: 18px;
  }
  .vp-pag-links {
    display: flex;
    gap: 8px;
  }
  .vp-pag-links a,
  .vp-pag-links span {
    display: inline-block;
    padding: 7px 12px;
    border: 1.5px solid #cbd5e1;
    border-radius: 8px;
    text-decoration: none;
    color: #173a8a;
    background: #ffffff;
    font-size: 12.5px;
    font-weight: 700;
  }
  .vp-pag-links .is-current {
    background: #173a8a;
    border-color: #173a8a;
    color: #ffffff;
  }
  @media (max-width: 960px) {
    .vp-filter-grid { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 600px) {
    .vp-filter-grid { grid-template-columns: 1fr; }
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
        <a href="ledger.php" class="vd-nav-link is-active">Ledger</a>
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
          <div class="vp-tag" style="margin-bottom:6px;">AUTHORISED VENDOR PORTAL</div>
          <h1 class="vp-heading">Commission Ledger</h1>
          <p class="vp-sub">Transaction-wise record of commissions credited to your vendor account.</p>
        </div>
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
          <a href="commission_reports.php" class="vp-btn-primary">Commission Reports</a>
          <span class="vp-pill-ok">Read-only</span>
        </div>
      </div>
    </section>

    <section class="vp-box">
      <div class="vp-top-bar">
        <h2 class="vp-sec-title">Filter Transactions</h2>
        <span class="vp-sub">Records are restricted to your authenticated vendor account.</span>
      </div>

      <?php if ($dateError !== null): ?>
        <div class="vp-alert-warn"><?php echo as_e($dateError); ?></div>
      <?php endif; ?>

      <form method="get" action="ledger.php" class="vp-filter-grid">
        <div class="vp-field">
          <label for="period">Date Range</label>
          <select class="vp-control" id="period" name="period">
            <?php foreach (['all' => 'All Time', 'daily' => 'Today', 'weekly' => 'This Week', 'monthly' => 'This Month', 'yearly' => 'This Year', 'custom' => 'Custom Range'] as $value => $label): ?>
              <option value="<?php echo as_e($value); ?>" <?php echo $period === $value ? 'selected' : ''; ?>><?php echo as_e($label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="vp-field">
          <label for="from_date">From Date</label>
          <input class="vp-control" type="date" id="from_date" name="from_date" value="<?php echo as_e($fromDate); ?>">
        </div>

        <div class="vp-field">
          <label for="to_date">To Date</label>
          <input class="vp-control" type="date" id="to_date" name="to_date" value="<?php echo as_e($toDate); ?>">
        </div>

        <div class="vp-field">
          <label for="payment_status">Payment Status</label>
          <select class="vp-control" id="payment_status" name="payment_status">
            <option value="">All statuses</option>
            <?php foreach (['pending' => 'Pending', 'paid' => 'Paid', 'partially_paid' => 'Partially Paid', 'cancelled' => 'Cancelled'] as $value => $label): ?>
              <option value="<?php echo as_e($value); ?>" <?php echo $paymentStatus === $value ? 'selected' : ''; ?>><?php echo as_e($label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="vp-field">
          <label for="payment_method">Payment Method</label>
          <select class="vp-control" id="payment_method" name="payment_method">
            <option value="">All methods</option>
            <?php foreach (['cash' => 'Cash (In-Person)', 'online' => 'Online (Razorpay)'] as $value => $label): ?>
              <option value="<?php echo as_e($value); ?>" <?php echo $paymentMethod === $value ? 'selected' : ''; ?>><?php echo as_e($label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="vp-filter-actions">
          <button class="vp-btn-primary" type="submit">Apply</button>
          <a class="vp-btn-sec" href="ledger.php">Reset</a>
        </div>
      </form>
    </section>

    <section class="vp-box">
      <div class="vp-top-bar">
        <div>
          <h2 class="vp-sec-title">Transaction Details</h2>
          <p class="vp-sub" style="margin-top:3px;">12-column commission ledger</p>
        </div>
        <div class="vp-sub">
          Total records: <strong><?php echo as_e((string) $totalRows); ?></strong> &middot;
          Page <?php echo as_e((string) $currentPage); ?> of <?php echo as_e((string) $totalPages); ?>
        </div>
      </div>

      <?php if ($rows === []): ?>
        <div style="text-align:center; padding:42px 16px;">
          <div style="font-weight:800; color:#13213f; margin-bottom:4px;">No ledger transactions found</div>
          <p class="vp-sub">No commission records match the selected filters.</p>
        </div>
      <?php else: ?>
        <div class="vp-table-wrap">
          <table class="vp-ledger-table">
            <thead>
              <tr>
                <th>Ledger Date</th>
                <th>Transaction ID</th>
                <th>Method</th>
                <th>Member Name</th>
                <th>Member ID</th>
                <th>Card Type</th>
                <th>Registration Amount</th>
                <th>Member Revenue</th>
                <th>Commission %</th>
                <th>Total Commission</th>
                <th>Commission Paid</th>
                <th>Commission Pending</th>
                <th>Payment Status</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
              <?php $status = (string) ($row['payment_status'] ?? 'unknown'); ?>
              <?php $methodLabel = vendor_format_payment_method($row['payment_method'] ?? null, $row['payment_gateway'] ?? null); ?>
              <tr>
                <td><?php echo as_e(!empty($row['ledger_date']) ? date('d M Y', strtotime((string) $row['ledger_date'])) : '—'); ?></td>
                <td style="font-weight:700;"><?php echo as_e((string) ($row['transaction_id'] ?? '—')); ?></td>
                <td><?php echo as_e($methodLabel); ?></td>
                <td><?php echo as_e((string) ($row['member_name'] ?? '—')); ?></td>
                <td><?php echo as_e((string) ($row['member_id'] ?? '—')); ?></td>
                <td><?php echo as_e(ucfirst((string) ($row['card_type'] ?? '—'))); ?></td>
                <td class="vp-amount">₹<?php echo as_e(number_format((float) ($row['registration_amount'] ?? 0), 2)); ?></td>
                <td class="vp-amount">₹<?php echo as_e(number_format((float) ($row['member_revenue'] ?? 0), 2)); ?></td>
                <td><?php echo as_e(number_format((float) ($row['commission_percentage'] ?? 0), 2)); ?>%</td>
                <td class="vp-amount">₹<?php echo as_e(number_format((float) ($row['total_commission'] ?? 0), 2)); ?></td>
                <td class="vp-amount">₹<?php echo as_e(number_format((float) ($row['commission_paid'] ?? 0), 2)); ?></td>
                <td class="vp-amount">₹<?php echo as_e(number_format((float) ($row['commission_pending'] ?? 0), 2)); ?></td>
                <td><span class="vp-st-pill <?php echo as_e($statusClass($status)); ?>"><?php echo as_e(str_replace('_', ' ', $status)); ?></span></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($totalPages > 1): ?>
          <div class="vp-pag-row">
            <div class="vp-sub">Showing page <?php echo as_e((string) $currentPage); ?> of <?php echo as_e((string) $totalPages); ?></div>
            <nav class="vp-pag-links" aria-label="Ledger pagination">
              <?php if ($currentPage > 1): ?><a href="<?php echo as_e($paginationUrl($currentPage - 1)); ?>">Previous</a><?php endif; ?>
              <span class="is-current"><?php echo as_e((string) $currentPage); ?></span>
              <?php if ($currentPage < $totalPages): ?><a href="<?php echo as_e($paginationUrl($currentPage + 1)); ?>">Next</a><?php endif; ?>
            </nav>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>