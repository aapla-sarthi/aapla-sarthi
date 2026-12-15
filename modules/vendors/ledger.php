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

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$userId = current_user_id();
if ($userId === null || !is_numeric((string) $userId) || (int) $userId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
}

$pdo = get_db_connection();

// Resolve vendor profile from the authenticated session. Never accept vendor IDs from the URL.
$vendorStmt = $pdo->prepare(
    'SELECT id, user_id, vendor_code, business_name, approval_status, activation_status
     FROM vendors
     WHERE user_id = :user_id
     LIMIT 1'
);
$vendorStmt->execute([':user_id' => (int) $userId]);
$vendor = $vendorStmt->fetch();

if (!$vendor) {
    deny_unauthorized_access(403, 'Authorised Vendor profile not found for this account.');
}
if ($vendor['approval_status'] !== 'approved' || $vendor['activation_status'] !== 'active') {
    deny_unauthorized_access(403, 'Your Authorised Vendor account is not approved and active.');
}

// Validate filters before passing them to the shared query layer.
$allowedPeriods = ['all', 'daily', 'weekly', 'monthly', 'yearly', 'custom'];
$period = strtolower(trim((string) ($_GET['period'] ?? 'all')));
if (!in_array($period, $allowedPeriods, true)) {
    $period = 'all';
}

$fromDate = trim((string) ($_GET['from_date'] ?? ''));
$toDate = trim((string) ($_GET['to_date'] ?? ''));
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
if ($period === 'custom' && $fromDate === '' && $toDate === '') {
    $dateError = $dateError ?? 'Select at least one date for a custom range.';
}

$paymentStatus = strtolower(trim((string) ($_GET['payment_status'] ?? '')));
$allowedStatuses = ['', 'pending', 'paid', 'partially_paid', 'cancelled'];
if (!in_array($paymentStatus, $allowedStatuses, true)) {
    $paymentStatus = '';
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
        $paymentStatus !== '' ? $paymentStatus : null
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

$pageTitle = 'Vendor Commission Ledger - Aapla Sarthi';
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$filterQuery = [
    'period' => $period,
    'from_date' => $period === 'custom' ? $fromDate : '',
    'to_date' => $period === 'custom' ? $toDate : '',
    'payment_status' => $paymentStatus,
];
$paginationUrl = static function (int $targetPage) use ($filterQuery): string {
    return 'ledger.php?' . http_build_query($filterQuery + ['page' => $targetPage]);
};

$statusClass = static function (string $status): string {
    return match (strtolower($status)) {
        'paid' => 'status-paid',
        'partially_paid' => 'status-partial',
        'pending' => 'status-pending',
        'cancelled' => 'status-cancelled',
        default => 'status-neutral',
    };
};

if ($hasCentralHeader) {
    require_once $centralHeader;
} else {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title><?php echo e($pageTitle); ?></title>
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    </head>
    <body class="bg-light">
    <header class="bg-white border-bottom shadow-sm">
      <div class="container-fluid px-3 px-lg-4 py-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <a class="text-decoration-none fw-bold fs-4" href="dashboard.php"><span class="text-primary">Aapla</span> <span class="text-success">Sarthi</span></a>
        <nav class="d-flex flex-wrap gap-3 align-items-center" aria-label="Vendor navigation">
          <a href="dashboard.php">Dashboard</a><a href="members.php">Members</a><a class="fw-bold" href="ledger.php">Ledger</a><a href="reports.php">Reports</a><a href="profile.php">Profile</a>
          <form method="post" action="logout.php" class="m-0"><?php echo csrf_input(); ?><button class="btn btn-outline-danger btn-sm" type="submit">Logout</button></form>
        </nav>
      </div>
    </header>
    <?php
}
?>

<style>
  :root{--as-blue:#0A3D8F;--as-green:#0A9B4A;--as-bg:#EDF1F8;--as-border:#DDE4F0;--as-muted:#68748C;--as-text:#1A2540}
  body{background:var(--as-bg);color:var(--as-text);font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif}
  .as-container{max-width:1440px;margin:auto}
  .as-card{background:#fff;border:1px solid var(--as-border);border-radius:16px;box-shadow:0 8px 24px rgba(11,61,145,.07)}
  .as-heading{color:var(--as-blue);font-weight:800;letter-spacing:-.025em}
  .as-muted{color:var(--as-muted)}
  .as-label{font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#475569}
  .as-input{width:100%;border:1px solid var(--as-border);border-radius:10px;padding:9px 11px;background:#fff;color:var(--as-text)}
  .as-btn{border:0;border-radius:10px;padding:10px 16px;background:var(--as-blue);color:#fff;font-weight:700}
  .as-btn:hover{background:#082f70;color:#fff}
  .as-reset{display:inline-block;border:1px solid var(--as-border);border-radius:10px;padding:9px 14px;color:var(--as-text);text-decoration:none;font-weight:700;background:#fff}
  .table-wrap{overflow-x:auto;border-radius:12px}
  .ledger-table{min-width:1500px;font-size:12px;vertical-align:middle}
  .ledger-table thead th{background:#F0F5FF;color:#183B78;white-space:nowrap;font-size:10px;letter-spacing:.035em;text-transform:uppercase;padding:13px 10px}
  .ledger-table tbody td{padding:12px 10px;white-space:nowrap;border-color:#edf0f5}
  .status-pill{display:inline-block;border-radius:999px;padding:5px 9px;font-size:10px;font-weight:800;text-transform:capitalize}
  .status-paid{background:#DCFCE7;color:#166534}.status-partial{background:#FEF3C7;color:#92400E}.status-pending{background:#DBEAFE;color:#1E40AF}.status-cancelled{background:#FEE2E2;color:#991B1B}.status-neutral{background:#E5E7EB;color:#374151}
  .amount{font-variant-numeric:tabular-nums;font-weight:700}
  .pagination a,.pagination span{display:inline-block;padding:7px 11px;border:1px solid var(--as-border);border-radius:8px;text-decoration:none;color:var(--as-blue);background:#fff;font-size:12px;font-weight:700}
  .pagination .current{background:var(--as-blue);border-color:var(--as-blue);color:#fff}
  @media(max-width:767px){.page-title{font-size:22px}.filter-grid{row-gap:12px}}
</style>

<?php if ($hasCentralHeader): ?>
<div class="bg-white border-bottom py-2">
  <div class="container-fluid px-3 px-lg-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div><span class="badge text-bg-primary">Vendor Code: <?php echo e((string) $vendor['vendor_code']); ?></span> <strong class="ms-2"><?php echo e((string) $vendor['business_name']); ?></strong></div>
    <nav class="d-flex flex-wrap gap-3 align-items-center" aria-label="Vendor portal navigation">
      <a href="dashboard.php">Dashboard</a><a href="members.php">Members</a><a class="fw-bold" href="ledger.php">Ledger</a><a href="reports.php">Reports</a><a href="profile.php">Profile</a>
      <form method="post" action="logout.php" class="m-0"><?php echo csrf_input(); ?><button type="submit" class="btn btn-outline-danger btn-sm">Logout</button></form>
    </nav>
  </div>
</div>
<?php endif; ?>

<main class="as-container container-fluid px-3 px-lg-4 py-4">
  <section class="as-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
      <div>
        <div class="as-label mb-2">Authorised Vendor Portal</div>
        <h1 class="as-heading page-title mb-1">Commission Ledger</h1>
        <p class="as-muted mb-0 small">Transaction-wise record of commissions credited to your vendor account.</p>
      </div>
      <div class="text-md-end"><span class="badge rounded-pill text-bg-success">Read-only</span><div class="small as-muted mt-2">Vendor: <?php echo e((string) $vendor['vendor_code']); ?></div></div>
    </div>
  </section>

  <section class="as-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <h2 class="as-heading h5 mb-0">Filter Transactions</h2>
      <span class="small as-muted">Records are restricted to your authenticated vendor account.</span>
    </div>
    <?php if ($dateError !== null): ?><div class="alert alert-warning py-2 small"><?php echo e($dateError); ?></div><?php endif; ?>
    <form method="get" action="ledger.php" class="row g-3 align-items-end filter-grid">
      <div class="col-12 col-sm-6 col-lg-3">
        <label class="as-label mb-1" for="period">Date Range</label>
        <select class="as-input" id="period" name="period">
          <?php foreach (['all'=>'All Time','daily'=>'Today','weekly'=>'This Week','monthly'=>'This Month','yearly'=>'This Year','custom'=>'Custom Range'] as $value=>$label): ?>
            <option value="<?php echo e($value); ?>" <?php echo $period === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-6 col-lg-2">
        <label class="as-label mb-1" for="from_date">From Date</label>
        <input class="as-input" type="date" id="from_date" name="from_date" value="<?php echo e($fromDate); ?>">
      </div>
      <div class="col-6 col-lg-2">
        <label class="as-label mb-1" for="to_date">To Date</label>
        <input class="as-input" type="date" id="to_date" name="to_date" value="<?php echo e($toDate); ?>">
      </div>
      <div class="col-12 col-sm-6 col-lg-3">
        <label class="as-label mb-1" for="payment_status">Payment Status</label>
        <select class="as-input" id="payment_status" name="payment_status">
          <option value="">All statuses</option>
          <?php foreach (['pending'=>'Pending','paid'=>'Paid','partially_paid'=>'Partially Paid','cancelled'=>'Cancelled'] as $value=>$label): ?>
            <option value="<?php echo e($value); ?>" <?php echo $paymentStatus === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-sm-6 col-lg-2 d-flex gap-2">
        <button class="as-btn flex-grow-1" type="submit">Apply</button>
        <a class="as-reset" href="ledger.php">Reset</a>
      </div>
    </form>
  </section>

  <section class="as-card p-3 p-md-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div><h2 class="as-heading h5 mb-1">Transaction Details</h2><p class="small as-muted mb-0">12-column commission ledger</p></div>
      <div class="small as-muted">Total records: <strong><?php echo e((string) $totalRows); ?></strong> · Page <?php echo e((string) $currentPage); ?> of <?php echo e((string) $totalPages); ?></div>
    </div>

    <?php if ($rows === []): ?>
      <div class="text-center py-5">
        <div class="fw-bold mb-1">No ledger transactions found</div>
        <p class="as-muted small mb-0">No commission records match the selected filters.</p>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table table-hover ledger-table mb-0">
          <thead><tr>
            <th>Ledger Date</th><th>Transaction ID</th><th>Member Name</th><th>Member ID</th><th>Card Type</th><th>Registration Amount</th><th>Member Revenue</th><th>Commission %</th><th>Total Commission</th><th>Commission Paid</th><th>Commission Pending</th><th>Payment Status</th>
          </tr></thead>
          <tbody>
          <?php foreach ($rows as $row): ?>
            <?php $status = (string) ($row['payment_status'] ?? 'unknown'); ?>
            <tr>
              <td><?php echo e(!empty($row['ledger_date']) ? date('d M Y', strtotime((string) $row['ledger_date'])) : '—'); ?></td>
              <td class="fw-semibold"><?php echo e((string) ($row['transaction_id'] ?? '—')); ?></td>
              <td><?php echo e((string) ($row['member_name'] ?? '—')); ?></td>
              <td><?php echo e((string) ($row['member_id'] ?? '—')); ?></td>
              <td><?php echo e(ucfirst((string) ($row['card_type'] ?? '—'))); ?></td>
              <td class="amount">₹<?php echo e(number_format((float) ($row['registration_amount'] ?? 0), 2)); ?></td>
              <td class="amount">₹<?php echo e(number_format((float) ($row['member_revenue'] ?? 0), 2)); ?></td>
              <td><?php echo e(number_format((float) ($row['commission_percentage'] ?? 0), 2)); ?>%</td>
              <td class="amount">₹<?php echo e(number_format((float) ($row['total_commission'] ?? 0), 2)); ?></td>
              <td class="amount">₹<?php echo e(number_format((float) ($row['commission_paid'] ?? 0), 2)); ?></td>
              <td class="amount">₹<?php echo e(number_format((float) ($row['commission_pending'] ?? 0), 2)); ?></td>
              <td><span class="status-pill <?php echo e($statusClass($status)); ?>"><?php echo e(str_replace('_', ' ', $status)); ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($totalPages > 1): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4">
          <div class="small as-muted">Showing page <?php echo e((string) $currentPage); ?> of <?php echo e((string) $totalPages); ?></div>
          <nav class="pagination d-flex gap-2" aria-label="Ledger pagination">
            <?php if ($currentPage > 1): ?><a href="<?php echo e($paginationUrl($currentPage - 1)); ?>">Previous</a><?php endif; ?>
            <span class="current"><?php echo e((string) $currentPage); ?></span>
            <?php if ($currentPage < $totalPages): ?><a href="<?php echo e($paginationUrl($currentPage + 1)); ?>">Next</a><?php endif; ?>
          </nav>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</main>

<?php
if ($hasCentralFooter) {
    require_once $centralFooter;
} else {
    ?>
    <footer class="bg-white border-top mt-4 py-3"><div class="container text-center small text-secondary">© 2026 Aapla Sarthi · Authorised Vendor Portal</div></footer>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    </body></html>
    <?php
}
?>
