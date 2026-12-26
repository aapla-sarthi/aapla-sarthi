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

/*
 * Resolve vendor identity from the authenticated session.
 * Never accept vendor_id from GET/POST for access control.
 */
$vendorStmt = $pdo->prepare(
    'SELECT v.id, v.vendor_code, v.business_name, v.approval_status, v.activation_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.user_id = :user_id
       AND u.status = "active"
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
    // Escape LIKE wildcards so % and _ are searched literally.
    $searchValue = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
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
        p.payment_method,
        p.gateway AS payment_gateway,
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

$queryBase = ['q' => $search, 'status' => $statusFilter];
$paginationUrl = static function (int $targetPage) use ($queryBase): string {
    return 'members.php?' . http_build_query($queryBase + ['page' => $targetPage]);
};

$basePath = '../../';
$pageTitle = 'Registered Members - Aapla Sarthi';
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
  .vp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 20px;
  }
  .vp-kpi-card {
    background: #ffffff;
    border: 1px solid #dce3f0;
    border-top: 4px solid #173a8a;
    border-radius: 14px;
    padding: 18px 20px;
    box-shadow: 0 6px 20px rgba(15, 42, 107, 0.06);
  }
  .vp-kpi-card.is-warn { border-top-color: #d97706; }
  .vp-kpi-card.is-ok   { border-top-color: #0e9f6e; }
  .vp-kpi-val {
    font-size: 24px;
    font-weight: 800;
    margin: 6px 0 2px;
    color: #13213f;
    font-variant-numeric: tabular-nums;
  }
  .vp-filter-grid {
    display: grid;
    grid-template-columns: 2fr 1fr auto;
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
  .vp-control:focus {
    outline: none;
    border-color: #173a8a;
    box-shadow: 0 0 0 3px rgba(23, 58, 138, 0.14);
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
  .vp-table-wrap {
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    margin-top: 14px;
  }
  .vp-ledger-table {
    width: 100%;
    min-width: 1100px;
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
    border-bottom: 1px solid #edf0f5;
    vertical-align: top;
  }
  .vp-ledger-table tbody tr:hover {
    background: #f8fafd;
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
    align-items: center;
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
  .vp-pag-links .is-disabled {
    opacity: 0.45;
    pointer-events: none;
  }
  @media (max-width: 900px) {
    .vp-kpi-grid { grid-template-columns: 1fr; }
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
        <a href="members.php" class="vd-nav-link is-active">Members</a>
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
          <div class="vp-tag" style="margin-bottom:6px;">&middot; MEMBER MANAGEMENT</div>
          <h1 class="vp-heading">Registered Members</h1>
          <p class="vp-sub">Members registered through your authorised vendor account.</p>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <a href="register_customer.php" class="vp-btn-primary">Register Customer</a>
          <a href="offline_sync.php" class="vp-btn-sec">Offline Sync</a>
          <a href="dashboard.php" class="vp-btn-sec">Back to Dashboard</a>
        </div>
      </div>
    </section>

    <div class="vp-kpi-grid">
      <div class="vp-kpi-card">
        <div class="vp-sub">Total Members</div>
        <div class="vp-kpi-val"><?php echo number_format((int) $summary['total_members']); ?></div>
      </div>
      <div class="vp-kpi-card is-warn">
        <div class="vp-sub">Pending Approval</div>
        <div class="vp-kpi-val"><?php echo number_format((int) $summary['pending_members']); ?></div>
      </div>
      <div class="vp-kpi-card is-ok">
        <div class="vp-sub">Approved / Active</div>
        <div class="vp-kpi-val"><?php echo number_format((int) $summary['approved_members']); ?></div>
      </div>
    </div>

    <section class="vp-box">
      <div class="vp-top-bar" style="margin-bottom:14px;">
        <div>
          <h2 class="vp-sec-title">Member Directory</h2>
          <p class="vp-sub" style="margin-top:3px;">
            Showing <?php echo $totalRows > 0 ? ($offset + 1) : 0; ?>&ndash;<?php echo min($offset + $perPage, $totalRows); ?>
            of <?php echo number_format($totalRows); ?> members &middot;
            Page <?php echo (int) $page; ?> of <?php echo (int) $totalPages; ?>
          </p>
        </div>
      </div>

      <form method="get" action="members.php" class="vp-filter-grid">
        <div class="vp-field">
          <label for="memberSearch">Search Members</label>
          <input id="memberSearch" name="q" type="search" class="vp-control"
                 placeholder="Name, member code, or mobile number"
                 value="<?php echo as_e($search); ?>" maxlength="100">
        </div>
        <div class="vp-field">
          <label for="memberStatus">Member Status</label>
          <select id="memberStatus" name="status" class="vp-control">
            <?php foreach ($allowedStatuses as $statusOption): ?>
              <option value="<?php echo as_e($statusOption); ?>" <?php echo $statusFilter === $statusOption ? 'selected' : ''; ?>>
                <?php echo as_e($statusOption === 'all' ? 'All statuses' : ucfirst($statusOption)); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="display:flex; gap:8px;">
          <button type="submit" class="vp-btn-primary">Search</button>
          <a href="members.php" class="vp-btn-sec">Reset</a>
        </div>
      </form>

      <?php if ($members === []): ?>
        <div style="text-align:center; padding:42px 16px;">
          <div style="font-weight:800; color:#13213f; margin-bottom:4px;">No members found</div>
          <p class="vp-sub">Try changing the search text or status filter.</p>
        </div>
      <?php else: ?>
        <div class="vp-table-wrap">
          <table class="vp-ledger-table">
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
            <?php foreach ($members as $member): ?>
              <?php
                $memberStatus = (string) $member['member_status'];
                $memberPill = match ($memberStatus) {
                    'active', 'approved' => 'vp-st-paid',
                    'pending' => 'vp-st-partial',
                    'rejected', 'blocked' => 'vp-st-cancelled',
                    default => 'vp-st-neutral',
                };
                $paymentStatus = $member['payment_status'] !== null ? (string) $member['payment_status'] : 'not available';
                $paymentPill = match ($paymentStatus) {
                    'successful' => 'vp-st-paid',
                    'pending' => 'vp-st-partial',
                    'failed', 'cancelled', 'refunded', 'partially_refunded' => 'vp-st-cancelled',
                    default => 'vp-st-neutral',
                };
                $verification = $member['verification_status'] !== null
                    ? (string) $member['verification_status']
                    : 'not available';
                $verificationPill = match ($verification) {
                    'verified' => 'vp-st-paid',
                    'unverified' => 'vp-st-partial',
                    'failed' => 'vp-st-cancelled',
                    default => 'vp-st-neutral',
                };
                $rawMethod = strtolower(trim((string) ($member['payment_method'] ?? '')));
                $rawGateway = strtolower(trim((string) ($member['payment_gateway'] ?? '')));
                $methodLabel = null;
                if ($rawMethod === 'cash' || $rawGateway === 'vendor_cash' || $rawGateway === 'cash') {
                    $methodLabel = 'Cash';
                } elseif ($rawMethod !== '') {
                    $methodLabel = ucfirst($rawMethod);
                } elseif ($rawGateway !== '') {
                    $methodLabel = str_starts_with($rawGateway, 'razorpay') ? 'Razorpay' : ucfirst($rawGateway);
                }
                $registrationStatus = $member['registration_status'] !== null
                    ? ucfirst((string) $member['registration_status'])
                    : 'Not recorded';
                $cardType = $member['card_type'] !== null ? ucfirst((string) $member['card_type']) : 'N/A';
              ?>
              <tr>
                <td>
                  <div style="font-weight:800; color:#173a8a;"><?php echo as_e((string) $member['member_code']); ?></div>
                  <div style="font-weight:700;"><?php echo as_e((string) $member['full_name']); ?></div>
                  <div class="vp-sub" style="font-size:12px;"><?php echo as_e((string) ($member['district'] ?? '')); ?></div>
                </td>
                <td>
                  <div><?php echo as_e((string) $member['mobile']); ?></div>
                  <div class="vp-sub" style="font-size:12px;"><?php echo as_e((string) ($member['email'] ?? '')); ?></div>
                </td>
                <td><?php echo as_e(date('d M Y', strtotime((string) $member['registered_at']))); ?></td>
                <td><span class="vp-st-pill <?php echo as_e($memberPill); ?>"><?php echo as_e(ucfirst($memberStatus)); ?></span></td>
                <td>
                  <div style="font-weight:700;"><?php echo as_e($cardType); ?> Card</div>
                  <div class="vp-sub" style="font-size:12px;"><?php echo as_e($registrationStatus); ?></div>
                  <?php if (!empty($member['registration_date'])): ?>
                    <div class="vp-sub" style="font-size:12px;"><?php echo as_e(date('d M Y', strtotime((string) $member['registration_date']))); ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="vp-st-pill <?php echo as_e($paymentPill); ?>"><?php echo as_e(ucwords(str_replace('_', ' ', $paymentStatus))); ?></span>
                  <?php if ($methodLabel !== null): ?>
                    <div class="vp-sub" style="font-size:12px; margin-top:4px; font-weight:700; color:#173a8a;"><?php echo as_e($methodLabel); ?></div>
                  <?php endif; ?>
                  <?php if ($member['payment_date'] !== null): ?>
                    <div class="vp-sub" style="font-size:12px; margin-top:2px;"><?php echo as_e(date('d M Y', strtotime((string) $member['payment_date']))); ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="vp-st-pill <?php echo as_e($verificationPill); ?>"><?php echo as_e(ucfirst($verification)); ?></span></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($totalPages > 1): ?>
          <div class="vp-pag-row">
            <div class="vp-sub">Showing page <?php echo (int) $page; ?> of <?php echo (int) $totalPages; ?></div>
            <nav class="vp-pag-links" aria-label="Members pagination">
              <a href="<?php echo as_e($paginationUrl(max(1, $page - 1))); ?>"
                 class="<?php echo $page <= 1 ? 'is-disabled' : ''; ?>">Previous</a>
              <span class="is-current"><?php echo (int) $page; ?> / <?php echo (int) $totalPages; ?></span>
              <a href="<?php echo as_e($paginationUrl(min($totalPages, $page + 1))); ?>"
                 class="<?php echo $page >= $totalPages ? 'is-disabled' : ''; ?>">Next</a>
            </nav>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>