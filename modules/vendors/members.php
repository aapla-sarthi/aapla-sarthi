<?php
declare(strict_types=1);

/**
 * Team F - Authorised Vendor Members
 * File: modules/vendors/members.php
 *
 * Lists only members assigned to the authenticated vendor.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$userId = current_user_id();
if ($userId === null || !is_numeric((string) $userId) || (int) $userId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
}

$pdo = get_db_connection();

/*
 * Resolve vendor identity from the authenticated session.
 * Never accept vendor_id from GET/POST for access control.
 */
$vendorStmt = $pdo->prepare(
    'SELECT v.id, v.vendor_code, v.business_name, v.approval_status, v.activation_status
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

if ($vendor['approval_status'] !== 'approved' || $vendor['activation_status'] !== 'active') {
    deny_unauthorized_access(403, 'Your Authorised Vendor account is not approved and active.');
}

$vendorId = (int) $vendor['id'];

/* Search and filter inputs */
$search = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($search) > 100) {
    $search = mb_substr($search, 0, 100);
}

$allowedStatuses = ['all', 'pending', 'approved', 'active', 'inactive', 'rejected', 'blocked'];
$statusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($page !== false && $page !== null && $page > 0) ? $page : 1;
$perPage = 10;

/* Build the same WHERE conditions for count and data queries. */
$where = ['m.vendor_id = :vendor_id'];
$params = [':vendor_id' => $vendorId];

if ($search !== '') {
    $where[] = '(m.full_name LIKE :search_name OR m.member_code LIKE :search_code OR m.mobile LIKE :search_mobile)';
    $searchValue = '%' . $search . '%';
    $params[':search_name'] = $searchValue;
    $params[':search_code'] = $searchValue;
    $params[':search_mobile'] = $searchValue;
}

if ($statusFilter !== 'all') {
    $where[] = 'm.status = :member_status';
    $params[':member_status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

/* Summary counts are scoped to this vendor only. */
$summaryStmt = $pdo->prepare(
    'SELECT
       COUNT(*) AS total_members,
       SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) AS pending_members,
       SUM(CASE WHEN status IN ("approved", "active") THEN 1 ELSE 0 END) AS approved_members
     FROM members
     WHERE vendor_id = :vendor_id'
);
$summaryStmt->execute([':vendor_id' => $vendorId]);
$summary = $summaryStmt->fetch() ?: [
    'total_members' => 0,
    'pending_members' => 0,
    'approved_members' => 0,
];

/* Count filtered rows before calculating pagination. */
$countStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM members m
     WHERE ' . $whereSql
);
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();

$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

/*
 * Latest registration and latest payment are displayed for each member.
 * The member list itself remains anchored to members.vendor_id, so a member
 * cannot appear in another vendor's list through a manipulated URL.
 */
$listSql = '
    SELECT
        m.id,
        m.member_code,
        m.full_name,
        m.mobile,
        m.email,
        m.district,
        m.pincode,
        m.registration_type,
        m.status AS member_status,
        m.registered_at,
        mr.id AS registration_id,
        mr.card_type,
        mr.status AS registration_status,
        mr.amount AS registration_amount,
        mr.registration_date,
        p.status AS payment_status,
        p.verification_status,
        p.payment_date
    FROM members m
    LEFT JOIN (
        SELECT r1.*
        FROM member_registrations r1
        INNER JOIN (
            SELECT member_id, MAX(id) AS latest_id
            FROM member_registrations
            WHERE vendor_id = :registration_vendor_id
            GROUP BY member_id
        ) latest_r ON latest_r.latest_id = r1.id
        WHERE r1.vendor_id = :registration_vendor_id_outer
    ) mr ON mr.member_id = m.id
    LEFT JOIN payments p ON p.id = (
        SELECT p2.id
        FROM payments p2
        WHERE p2.registration_id = mr.id
        ORDER BY p2.id DESC
        LIMIT 1
    )
    WHERE ' . $whereSql . '
    ORDER BY m.registered_at DESC, m.id DESC
    LIMIT :limit_rows OFFSET :offset_rows
';

$listStmt = $pdo->prepare($listSql);
$listStmt->bindValue(':registration_vendor_id', $vendorId, PDO::PARAM_INT);
$listStmt->bindValue(':registration_vendor_id_outer', $vendorId, PDO::PARAM_INT);
foreach ($params as $key => $value) {
    $listStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$listStmt->bindValue(':limit_rows', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset_rows', $offset, PDO::PARAM_INT);
$listStmt->execute();
$members = $listStmt->fetchAll();

$pageTitle = 'Registered Members - Aapla Sarthi';
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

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
    <body class="d-flex flex-column min-vh-100" style="background:#F4F7FC;">
    <nav class="navbar navbar-expand-lg shadow-sm" style="background:#173A8A;border-bottom:4px solid #FFDF00;">
      <div class="container">
        <a class="navbar-brand fw-bold text-white" href="dashboard.php">
          <span class="badge" style="background:#FFDF00;color:#173A8A;">AAPLA SARTHI</span>
          <span class="ms-2">Authorised Vendor</span>
        </a>
      </div>
    </nav>
    <?php
}
?>

<style>
  .vendor-shell-bar { background:#fff; border-bottom:2px solid #FFDF00; }
  .vendor-nav-btn { color:#173A8A; border:1px solid #CFD9EE; font-weight:600; }
  .vendor-nav-btn.active, .vendor-nav-btn:hover { background:#173A8A; border-color:#173A8A; color:#fff; }
  .vendor-card { background:#fff; border:1px solid #DDE5F4; border-radius:12px; box-shadow:0 4px 12px rgba(23,58,138,.06); }
  .metric-number { color:#173A8A; font-size:1.7rem; font-weight:750; }
  .table thead th { background:#F1F5FC; color:#173A8A; white-space:nowrap; font-size:.82rem; }
  .table td { vertical-align:middle; font-size:.9rem; }
  .member-code { color:#173A8A; font-weight:700; }
</style>

<div class="vendor-shell-bar py-2 shadow-sm">
  <div class="container d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <span class="badge" style="background:#173A8A;color:#FFDF00;">Vendor: <?php echo e((string) $vendor['vendor_code']); ?></span>
      <span class="fw-semibold small"><?php echo e((string) $vendor['business_name']); ?></span>
    </div>
    <nav class="d-flex flex-wrap gap-2" aria-label="Vendor navigation">
      <a href="dashboard.php" class="btn btn-sm vendor-nav-btn">Dashboard</a>
      <a href="members.php" class="btn btn-sm vendor-nav-btn active" aria-current="page">Members</a>
      <a href="ledger.php" class="btn btn-sm vendor-nav-btn">Ledger</a>
      <a href="reports.php" class="btn btn-sm vendor-nav-btn">Reports</a>
      <a href="profile.php" class="btn btn-sm vendor-nav-btn">Profile</a>
    </nav>
  </div>
</div>

<main class="container py-4 flex-grow-1">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <span class="badge mb-2" style="background:#173A8A;color:#FFDF00;">TEAM F · MEMBER MANAGEMENT</span>
      <h1 class="h3 fw-bold mb-1" style="color:#173A8A;">Registered Members</h1>
      <p class="text-muted mb-0 small">Members registered through your authorised vendor account.</p>
    </div>
    <a href="dashboard.php" class="btn btn-outline-primary">Back to Dashboard</a>
  </div>

  <section class="row g-3 mb-4" aria-label="Member summary">
    <div class="col-12 col-md-4">
      <div class="vendor-card p-3 h-100">
        <div class="small text-muted fw-semibold">Total Members</div>
        <div class="metric-number"><?php echo number_format((int) $summary['total_members']); ?></div>
      </div>
    </div>
    <div class="col-12 col-md-4">
      <div class="vendor-card p-3 h-100">
        <div class="small text-muted fw-semibold">Pending Approval</div>
        <div class="metric-number"><?php echo number_format((int) $summary['pending_members']); ?></div>
      </div>
    </div>
    <div class="col-12 col-md-4">
      <div class="vendor-card p-3 h-100">
        <div class="small text-muted fw-semibold">Approved / Active</div>
        <div class="metric-number"><?php echo number_format((int) $summary['approved_members']); ?></div>
      </div>
    </div>
  </section>

  <section class="vendor-card p-3 p-md-4">
    <form method="get" action="members.php" class="row g-2 align-items-end mb-3">
      <div class="col-12 col-md-6">
        <label for="memberSearch" class="form-label fw-semibold">Search members</label>
        <input id="memberSearch" name="q" type="search" class="form-control"
               placeholder="Name, member code, or mobile number"
               value="<?php echo e($search); ?>" maxlength="100">
      </div>
      <div class="col-12 col-md-3">
        <label for="memberStatus" class="form-label fw-semibold">Member status</label>
        <select id="memberStatus" name="status" class="form-select">
          <?php foreach ($allowedStatuses as $statusOption): ?>
            <option value="<?php echo e($statusOption); ?>" <?php echo $statusFilter === $statusOption ? 'selected' : ''; ?>>
              <?php echo e($statusOption === 'all' ? 'All statuses' : ucfirst($statusOption)); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-3 d-flex gap-2">
        <button type="submit" class="btn btn-primary flex-grow-1">Search</button>
        <a href="members.php" class="btn btn-outline-secondary">Reset</a>
      </div>
    </form>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <div class="small text-muted">
        Showing <?php echo $totalRows > 0 ? ($offset + 1) : 0; ?>-<?php echo min($offset + $perPage, $totalRows); ?>
        of <?php echo number_format($totalRows); ?> members
      </div>
      <div class="small text-muted">Page <?php echo $page; ?> of <?php echo $totalPages; ?></div>
    </div>

    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>Member</th>
            <th>Contact</th>
            <th>Registered</th>
            <th>Member Status</th>
            <th>Latest Registration</th>
            <th>Payment</th>
            <th>Verification</th>
          </tr>
        </thead>
        <tbody>
        <?php if ($members === []): ?>
          <tr>
            <td colspan="7" class="text-center py-5">
              <div class="fw-semibold text-muted">No members found.</div>
              <div class="small text-muted">Try changing the search text or status filter.</div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($members as $member): ?>
            <?php
              $memberStatus = (string) $member['member_status'];
              $memberBadge = match ($memberStatus) {
                  'active', 'approved' => 'success',
                  'pending' => 'warning',
                  'rejected', 'blocked' => 'danger',
                  default => 'secondary',
              };
              $paymentStatus = $member['payment_status'] !== null ? (string) $member['payment_status'] : 'not available';
              $paymentBadge = match ($paymentStatus) {
                  'successful' => 'success',
                  'pending' => 'warning',
                  'failed', 'cancelled', 'refunded' => 'danger',
                  'partially_refunded' => 'info',
                  default => 'secondary',
              };
              $verification = $member['verification_status'] !== null
                  ? (string) $member['verification_status']
                  : 'not available';
              $verificationBadge = $verification === 'verified' ? 'success'
                  : ($verification === 'failed' ? 'danger'
                  : ($verification === 'unverified' ? 'warning' : 'secondary'));
              $registrationStatus = $member['registration_status'] !== null
                  ? ucfirst((string) $member['registration_status'])
                  : 'Not recorded';
              $cardType = $member['card_type'] !== null ? ucfirst((string) $member['card_type']) : 'N/A';
            ?>
            <tr>
              <td>
                <div class="member-code"><?php echo e((string) $member['member_code']); ?></div>
                <div class="fw-semibold"><?php echo e((string) $member['full_name']); ?></div>
                <div class="small text-muted"><?php echo e((string) ($member['district'] ?? '')); ?></div>
              </td>
              <td>
                <div><?php echo e((string) $member['mobile']); ?></div>
                <div class="small text-muted"><?php echo e((string) ($member['email'] ?? '')); ?></div>
              </td>
              <td class="text-nowrap">
                <?php echo e(date('d M Y', strtotime((string) $member['registered_at']))); ?>
              </td>
              <td><span class="badge text-bg-<?php echo e($memberBadge); ?>"><?php echo e(ucfirst($memberStatus)); ?></span></td>
              <td>
                <div class="fw-semibold"><?php echo e($cardType); ?> Card</div>
                <div class="small text-muted"><?php echo e($registrationStatus); ?></div>
                <?php if (!empty($member['registration_date'])): ?>
                  <div class="small text-muted"><?php echo e(date('d M Y', strtotime((string) $member['registration_date']))); ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge text-bg-<?php echo e($paymentBadge); ?>"><?php echo e(ucwords(str_replace('_', ' ', $paymentStatus))); ?></span>
                <?php if ($member['payment_date'] !== null): ?>
                  <div class="small text-muted"><?php echo e(date('d M Y', strtotime((string) $member['payment_date']))); ?></div>
                <?php endif; ?>
              </td>
              <td><span class="badge text-bg-<?php echo e($verificationBadge); ?>"><?php echo e(ucfirst($verification)); ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <nav class="mt-3" aria-label="Members pagination">
        <ul class="pagination pagination-sm justify-content-end mb-0">
          <?php
            $queryBase = ['q' => $search, 'status' => $statusFilter];
            $previousUrl = '?' . http_build_query($queryBase + ['page' => max(1, $page - 1)]);
            $nextUrl = '?' . http_build_query($queryBase + ['page' => min($totalPages, $page + 1)]);
          ?>
          <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo e($previousUrl); ?>" aria-label="Previous page">Previous</a>
          </li>
          <li class="page-item disabled"><span class="page-link"><?php echo $page; ?> / <?php echo $totalPages; ?></span></li>
          <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo e($nextUrl); ?>" aria-label="Next page">Next</a>
          </li>
        </ul>
      </nav>
    <?php endif; ?>
  </section>
</main>

<?php
if ($hasCentralFooter) {
    require_once $centralFooter;
} else {
    ?>
    <footer class="mt-4 py-3 border-top bg-white">
      <div class="container text-center small text-muted">
        &copy; <?php echo date('Y'); ?> Aapla Sarthi · Authorised Vendor Portal
      </div>
    </footer>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    </body>
    </html>
    <?php
}
