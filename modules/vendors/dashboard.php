<?php
declare(strict_types=1);

/**
 * Team F — Member 6: Authorised Vendor Dashboard (modules/vendors/dashboard.php)
 *
 * Implements:
 * - Central authentication & RBAC guard via config/auth.php (require_role(['vendor']))
 * - Strict session-scoped vendor lookup (prevents IDOR across vendors)
 * - 9 Live KPI cards loaded dynamically from MySQL via PDO prepared statements
 * - Interactive dashboard visualizations (monthly trend + card-type breakdown + payout bar)
 * - Optional date filter for trend/activity inspection
 * - Central Advertisement Slider wired to advertisements + advertisement_locations ('vendor_dashboard')
 * - Persistent navigation links to members.php, ledger.php, reports.php, profile.php, logout.php
 * - Automatic import of Team A's includes/header.php & footer.php when available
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

// Resolve the authenticated vendor strictly from the session user ID (zero URL IDOR)
$vendorStmt = $pdo->prepare(
    'SELECT
       v.id,
       v.user_id,
       v.vendor_code,
       v.business_name,
       v.business_category,
       v.contact_person,
       v.contact_number,
       v.email,
       v.pincode,
       v.approval_status,
       v.activation_status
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
    deny_unauthorized_access(
        403,
        'Your Authorised Vendor account is currently ' . (string) $vendor['approval_status'] . ' / ' . (string) $vendor['activation_status'] . '.'
    );
}

$vendorId = (int) $vendor['id'];

// Validate optional GET date filter (used for filtered view & trend breakdown; keeps fixed 9 KPIs accurate)
$rawFrom = trim((string) ($_GET['from_date'] ?? ''));
$rawTo = trim((string) ($_GET['to_date'] ?? ''));
$dateFilterError = null;

$isValidYmd = static function (string $value): bool {
    if ($value === '') {
        return true;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
    return $dt !== false && $dt->format('Y-m-d') === $value;
};

if (!$isValidYmd($rawFrom)) {
    $rawFrom = '';
    $dateFilterError = 'Invalid From Date format. Expected YYYY-MM-DD.';
}
if (!$isValidYmd($rawTo)) {
    $rawTo = '';
    $dateFilterError = 'Invalid To Date format. Expected YYYY-MM-DD.';
}
if ($rawFrom !== '' && $rawTo !== '' && $rawFrom > $rawTo) {
    $dateFilterError = 'From Date cannot be later than To Date; range adjusted.';
    [$rawFrom, $rawTo] = [$rawTo, $rawFrom];
}

// ---------------------------------------------------------------------------
// 9 Live KPI Cards (Zero hardcoded mock data — 100% live MySQL aggregates)
// ---------------------------------------------------------------------------

// KPIs 1-5: Daily, Weekly, Monthly, Yearly & Total Registered Members linked to vendor
$memberKpiStmt = $pdo->prepare(
    'SELECT
       COALESCE(SUM(CASE WHEN DATE(m.registered_at) = CURDATE() THEN 1 ELSE 0 END), 0) AS daily_members,
       COALESCE(SUM(CASE WHEN YEARWEEK(m.registered_at, 1) = YEARWEEK(CURDATE(), 1) THEN 1 ELSE 0 END), 0) AS weekly_members,
       COALESCE(SUM(CASE WHEN YEAR(m.registered_at) = YEAR(CURDATE()) AND MONTH(m.registered_at) = MONTH(CURDATE()) THEN 1 ELSE 0 END), 0) AS monthly_members,
       COALESCE(SUM(CASE WHEN YEAR(m.registered_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END), 0) AS yearly_members,
       COUNT(*) AS total_members
     FROM members m
     WHERE m.vendor_id = :vendor_id
       AND m.status IN ("approved", "active")'
);
$memberKpiStmt->execute([':vendor_id' => $vendorId]);
$memberKpis = $memberKpiStmt->fetch() ?: [
    'daily_members' => 0,
    'weekly_members' => 0,
    'monthly_members' => 0,
    'yearly_members' => 0,
    'total_members' => 0,
];

// KPI 6: Total Member Registration Revenue (verified & successful payments only)
$revenueStmt = $pdo->prepare(
    'SELECT
       COALESCE(SUM(p.amount - p.refunded_amount), 0.00) AS total_revenue
     FROM payments p
     INNER JOIN member_registrations mr ON mr.id = p.registration_id
     WHERE mr.vendor_id = :vendor_id
       AND mr.status = "successful"
       AND p.status IN ("successful", "partially_refunded")
       AND p.verification_status = "verified"'
);
$revenueStmt->execute([':vendor_id' => $vendorId]);
$totalRevenue = (float) ($revenueStmt->fetchColumn() ?: 0.00);

// KPIs 7-9: Total Commission, Commission Paid, Commission Pending (from commission_ledger)
$commissionStmt = $pdo->prepare(
    'SELECT
       COALESCE(SUM(cl.commission_amount), 0.00) AS total_commission,
       COALESCE(SUM(cl.paid_amount), 0.00) AS commission_paid,
       COALESCE(SUM(cl.pending_amount), 0.00) AS commission_pending
     FROM commission_ledger cl
     WHERE cl.recipient_type = "vendor"
       AND cl.vendor_id = :vendor_id
       AND cl.status <> "cancelled"'
);
$commissionStmt->execute([':vendor_id' => $vendorId]);
$commissionKpis = $commissionStmt->fetch() ?: [
    'total_commission' => 0.00,
    'commission_paid' => 0.00,
    'commission_pending' => 0.00,
];

$totalCommission = (float) $commissionKpis['total_commission'];
$commissionPaid = (float) $commissionKpis['commission_paid'];
$commissionPending = (float) $commissionKpis['commission_pending'];
$paidSharePercent = $totalCommission > 0.0
    ? min(100.0, round(($commissionPaid / $totalCommission) * 100.0, 1))
    : 0.0;

// ---------------------------------------------------------------------------
// Visualization Data (Filtered cleanly by optional date range)
// ---------------------------------------------------------------------------
$trendConditions = [
    'mr.vendor_id = :vendor_id',
    'mr.status = "successful"',
];
$trendParams = [':vendor_id' => $vendorId];
if ($rawFrom !== '') {
    $trendConditions[] = 'DATE(mr.registration_date) >= :from_date';
    $trendParams[':from_date'] = $rawFrom;
} else {
    $trendConditions[] = 'mr.registration_date >= DATE_SUB(DATE_FORMAT(CURDATE(), "%Y-%m-01"), INTERVAL 5 MONTH)';
}
if ($rawTo !== '') {
    $trendConditions[] = 'DATE(mr.registration_date) <= :to_date';
    $trendParams[':to_date'] = $rawTo;
}

$trendStmt = $pdo->prepare(
    'SELECT
       DATE_FORMAT(mr.registration_date, "%Y-%m") AS ym,
       DATE_FORMAT(mr.registration_date, "%b %Y") AS month_label,
       COUNT(*) AS reg_count,
       COALESCE(SUM(mr.amount), 0.00) AS reg_revenue
     FROM member_registrations mr
     INNER JOIN members m ON m.id = mr.member_id
     WHERE ' . implode(' AND ', $trendConditions) . '
       AND m.status IN ("approved", "active")
     GROUP BY DATE_FORMAT(mr.registration_date, "%Y-%m"), DATE_FORMAT(mr.registration_date, "%b %Y")
     ORDER BY ym ASC
     LIMIT 12'
);
$trendStmt->execute($trendParams);
$trendRows = $trendStmt->fetchAll();

// Card Type Distribution (Health 'H' vs Gold 'G' vs Free Awareness)
$cardConditions = [
    'mr.vendor_id = :vendor_id',
    'mr.status = "successful"',
];
$cardParams = [':vendor_id' => $vendorId];
if ($rawFrom !== '') {
    $cardConditions[] = 'DATE(mr.registration_date) >= :from_date';
    $cardParams[':from_date'] = $rawFrom;
}
if ($rawTo !== '') {
    $cardConditions[] = 'DATE(mr.registration_date) <= :to_date';
    $cardParams[':to_date'] = $rawTo;
}

$cardDistStmt = $pdo->prepare(
    'SELECT
       mr.card_type,
       COUNT(*) AS card_count,
       COALESCE(SUM(mr.amount), 0.00) AS card_revenue
     FROM member_registrations mr
     INNER JOIN members m ON m.id = mr.member_id
     WHERE ' . implode(' AND ', $cardConditions) . '
       AND m.status IN ("approved", "active")
     GROUP BY mr.card_type'
);
$cardDistStmt->execute($cardParams);
$cardDistRows = $cardDistStmt->fetchAll();

$cardCounts = [
    'health' => 0,
    'gold' => 0,
    'none' => 0,
];
foreach ($cardDistRows as $cdRow) {
    $ct = (string) ($cdRow['card_type'] ?? '');
    if (array_key_exists($ct, $cardCounts)) {
        $cardCounts[$ct] = (int) $cdRow['card_count'];
    }
}

// ---------------------------------------------------------------------------
// Central Advertisement Slider (advertisements + advertisement_locations)
// ---------------------------------------------------------------------------
$adStmt = $pdo->prepare(
    'SELECT
       a.id,
       a.title,
       a.description,
       a.image_path,
       a.destination_url,
       a.sliding_interval_seconds
     FROM advertisements a
     INNER JOIN advertisement_location_map alm ON alm.advertisement_id = a.id
     INNER JOIN advertisement_locations al ON al.id = alm.location_id
     WHERE al.code = "vendor_dashboard"
       AND al.is_active = 1
       AND alm.is_active = 1
       AND a.is_active = 1
       AND (a.start_date IS NULL OR a.start_date <= NOW())
       AND (a.end_date IS NULL OR a.end_date >= NOW())
     ORDER BY alm.display_order ASC, a.display_order ASC, a.id DESC
     LIMIT 10'
);
$adStmt->execute();
$centralAds = $adStmt->fetchAll();

$resolveSafeAdImage = static function (?string $rawPath): ?string {
    $path = trim((string) $rawPath);
    if ($path === '' || str_contains($path, '..') || preg_match('#^(https?:)?//#i', $path)) {
        return null;
    }
    $clean = ltrim(str_replace('\\', '/', $path), '/');
    if (str_starts_with($clean, 'assets/uploads/')) {
        return '../../' . $clean;
    }
    return null;
};

$resolveSafeAdUrl = static function (?string $rawUrl): ?string {
    $url = trim((string) $rawUrl);
    if ($url === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    if (!preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $url) && !str_contains($url, '..')) {
        return $url;
    }
    return null;
};

// ---------------------------------------------------------------------------
// Render Shared Team A Header (when merged) or Clean Bootstrap 5 Fallback
// ---------------------------------------------------------------------------
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$pageTitle = 'Vendor Dashboard - Aapla Sarthi';

if ($hasCentralHeader) {
    require_once $centralHeader;
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo e($pageTitle); ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
</head>
<body class="d-flex flex-column min-vh-100" style="background-color:#F4F7FC;">
<nav class="navbar navbar-expand-lg shadow-sm" style="background-color:#173A8A; border-bottom:4px solid #FFDF00;">
  <div class="container">
    <a class="navbar-brand fw-bold text-white d-flex align-items-center gap-2" href="dashboard.php">
      <span class="badge" style="background-color:#FFDF00; color:#173A8A;">AAPLA SARTHI</span>
      <span class="d-none d-sm-inline">Authorised Vendor</span>
    </a>
    <span class="text-warning small fw-semibold d-none d-md-inline">आपला सारथी &bull; Har Kadam Aapke Saath</span>
  </div>
</nav>
<?php
}
?>

<style>
  .vendor-shell-bar {
    background-color: #FFFFFF;
    border-bottom: 2px solid #FFDF00;
  }
  .vendor-nav-btn {
    color: #173A8A;
    border: 1px solid #CFD9EE;
    font-weight: 600;
  }
  .vendor-nav-btn.active,
  .vendor-nav-btn:hover {
    background-color: #173A8A;
    border-color: #173A8A;
    color: #FFFFFF;
  }
  .vendor-card {
    background-color: #FFFFFF;
    border: 1px solid #DDE5F4;
    border-radius: 12px;
    box-shadow: 0 4px 12px rgba(23, 58, 138, 0.06);
  }
  .kpi-blue {
    border-top: 4px solid #173A8A;
  }
  .kpi-yellow {
    border-top: 4px solid #FFDF00;
  }
  .vendor-ad-banner {
    background: linear-gradient(135deg, #173A8A 0%, #1F4DB5 100%);
    color: #FFFFFF;
    border: 2px solid #FFDF00;
    border-radius: 12px;
  }
</style>

<!-- Persistent Vendor Portal Navigation -->
<div class="vendor-shell-bar py-2 shadow-sm">
  <div class="container d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
      <span class="badge" style="background-color:#173A8A; color:#FFDF00;">Vendor Code: <?php echo e($vendor['vendor_code']); ?></span>
      <span class="fw-semibold small text-dark text-break"><?php echo e($vendor['business_name']); ?></span>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <a href="dashboard.php" class="btn btn-sm vendor-nav-btn active">Dashboard</a>
      <a href="members.php" class="btn btn-sm vendor-nav-btn">Members</a>
      <a href="ledger.php" class="btn btn-sm vendor-nav-btn">Ledger</a>
      <a href="reports.php" class="btn btn-sm vendor-nav-btn">Reports</a>
      <a href="profile.php" class="btn btn-sm vendor-nav-btn">Profile</a>
      <form method="post" action="logout.php" class="d-inline">
        <?php echo csrf_input(); ?>
        <button type="submit" class="btn btn-sm btn-outline-danger fw-semibold">Logout</button>
      </form>
    </div>
  </div>
</div>

<main class="container py-4 flex-grow-1">
  <!-- Vendor Welcome Header -->
  <div class="vendor-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
      <div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="badge" style="background-color:#173A8A; color:#FFDF00;">TEAM F &bull; AUTHORISED VENDOR</span>
          <span class="badge bg-success">Approved &amp; Active</span>
        </div>
        <h1 class="h4 fw-bold mb-1 text-break" style="color:#173A8A;"><?php echo e($vendor['business_name']); ?></h1>
        <p class="small text-muted mb-0">
          Contact: <strong><?php echo e($vendor['contact_person']); ?></strong> &bull;
          Pincode: <strong><?php echo e($vendor['pincode']); ?></strong> &bull;
          Code: <strong><?php echo e($vendor['vendor_code']); ?></strong>
        </p>
      </div>
      <div class="text-md-end">
        <span class="badge bg-light text-dark border px-3 py-2">20% Verified Member Commission</span>
      </div>
    </div>
  </div>

  <!-- Central Advertisement Slider -->
  <section class="vendor-ad-banner p-3 p-md-4 mb-4 shadow-sm" aria-label="Central Advertisement Slider">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <span class="badge" style="background-color:#FFDF00; color:#173A8A;">CENTRAL ADVERTISEMENT SLIDER</span>
      <span class="small opacity-75">Aapla Sarthi Partner Updates</span>
    </div>

    <?php if ($centralAds !== []):
        $firstInterval = max(2000, ((int) ($centralAds[0]['sliding_interval_seconds'] ?? 5)) * 1000);
    ?>
      <div id="vendorCentralAdSlider" class="carousel slide" data-bs-ride="carousel" data-bs-interval="<?php echo e((string) $firstInterval); ?>">
        <div class="carousel-inner">
          <?php foreach ($centralAds as $idx => $ad):
              $adImg = $resolveSafeAdImage($ad['image_path'] ?? null);
              $adUrl = $resolveSafeAdUrl($ad['destination_url'] ?? null);
              $slideInterval = max(2000, ((int) ($ad['sliding_interval_seconds'] ?? 5)) * 1000);
          ?>
            <div class="carousel-item <?php echo $idx === 0 ? 'active' : ''; ?>" data-bs-interval="<?php echo e((string) $slideInterval); ?>">
              <div class="row align-items-center g-3">
                <?php if ($adImg !== null): ?>
                  <div class="col-md-4 text-center">
                    <img src="<?php echo e($adImg); ?>" alt="<?php echo e($ad['title']); ?>" class="img-fluid rounded border border-warning" style="max-height:140px; object-fit:cover;">
                  </div>
                <?php endif; ?>
                <div class="<?php echo $adImg !== null ? 'col-md-8' : 'col-12'; ?> min-w-0">
                  <h2 class="h5 fw-bold mb-1 text-break" style="color:#FFDF00;"><?php echo e($ad['title']); ?></h2>
                  <p class="small mb-2 text-break"><?php echo e($ad['description'] ?? ''); ?></p>
                  <?php if ($adUrl !== null): ?>
                    <a href="<?php echo e($adUrl); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm fw-bold" style="background-color:#FFDF00; color:#173A8A;">
                      Open Link
                    </a>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if (count($centralAds) > 1): ?>
          <div class="d-flex justify-content-end gap-2 mt-2">
            <button class="btn btn-sm btn-outline-warning" type="button" data-bs-target="#vendorCentralAdSlider" data-bs-slide="prev">Prev</button>
            <button class="btn btn-sm btn-outline-warning" type="button" data-bs-target="#vendorCentralAdSlider" data-bs-slide="next">Next</button>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <p class="small mb-0 opacity-75">No active advertisements are scheduled for the Vendor Dashboard slot yet.</p>
    <?php endif; ?>
  </section>

  <!-- 9 Live KPI Cards -->
  <section class="mb-4" aria-label="Nine Live Vendor KPIs">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <h2 class="h5 fw-bold mb-0" style="color:#173A8A;">Live Performance KPIs</h2>
      <span class="small text-muted">Sourced directly from MySQL</span>
    </div>

    <div class="row g-3">
      <!-- KPI 1: Daily Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">1. Daily Registered Members</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;"><?php echo e((string) ((int) $memberKpis['daily_members'])); ?></div>
          <div class="small text-muted">Registered today</div>
        </div>
      </div>

      <!-- KPI 2: Weekly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">2. Weekly Registered Members</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;"><?php echo e((string) ((int) $memberKpis['weekly_members'])); ?></div>
          <div class="small text-muted">Current week</div>
        </div>
      </div>

      <!-- KPI 3: Monthly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">3. Monthly Registered Members</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;"><?php echo e((string) ((int) $memberKpis['monthly_members'])); ?></div>
          <div class="small text-muted">Current month</div>
        </div>
      </div>

      <!-- KPI 4: Yearly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">4. Yearly Registered Members</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;"><?php echo e((string) ((int) $memberKpis['yearly_members'])); ?></div>
          <div class="small text-muted">Current year</div>
        </div>
      </div>

      <!-- KPI 5: Total Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-yellow p-3 h-100">
          <div class="small text-muted fw-semibold">5. Total Members</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;"><?php echo e((string) ((int) $memberKpis['total_members'])); ?></div>
          <div class="small text-muted">All approved/active members</div>
        </div>
      </div>

      <!-- KPI 6: Total Member Registration Revenue -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-yellow p-3 h-100">
          <div class="small text-muted fw-semibold">6. Total Member Registration Revenue</div>
          <div class="h3 fw-bold my-1" style="color:#173A8A;">&#8377;<?php echo e(number_format($totalRevenue, 2)); ?></div>
          <div class="small text-muted">Verified successful payments</div>
        </div>
      </div>

      <!-- KPI 7: Total Commission -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-yellow p-3 h-100">
          <div class="small text-muted fw-semibold">7. Total Commission</div>
          <div class="h3 fw-bold text-success my-1">&#8377;<?php echo e(number_format($totalCommission, 2)); ?></div>
          <div class="small text-muted">20% vendor share</div>
        </div>
      </div>

      <!-- KPI 8: Commission Paid -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">8. Commission Paid</div>
          <div class="h3 fw-bold text-primary my-1">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></div>
          <div class="small text-muted">Settled payout</div>
        </div>
      </div>

      <!-- KPI 9: Commission Pending -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="vendor-card kpi-blue p-3 h-100">
          <div class="small text-muted fw-semibold">9. Commission Pending</div>
          <div class="h3 fw-bold text-warning-emphasis my-1">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></div>
          <div class="small text-muted">Payable balance</div>
        </div>
      </div>
    </div>
  </section>

  <!-- Date Filter Bar for Visualizations -->
  <div class="vendor-card p-3 mb-4">
    <?php if ($dateFilterError !== null): ?>
      <div class="alert alert-warning py-2 small"><?php echo e($dateFilterError); ?></div>
    <?php endif; ?>
    <form method="get" action="dashboard.php" class="row g-2 align-items-end">
      <div class="col-6 col-md-3">
        <label for="from_date" class="form-label small fw-semibold mb-1">Chart From Date</label>
        <input type="date" class="form-control form-control-sm" id="from_date" name="from_date" value="<?php echo e($rawFrom); ?>">
      </div>
      <div class="col-6 col-md-3">
        <label for="to_date" class="form-label small fw-semibold mb-1">Chart To Date</label>
        <input type="date" class="form-control form-control-sm" id="to_date" name="to_date" value="<?php echo e($rawTo); ?>">
      </div>
      <div class="col-12 col-md-6 d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-sm text-white fw-semibold" style="background-color:#173A8A;">Filter Charts</button>
        <a href="dashboard.php" class="btn btn-sm btn-outline-secondary">Reset</a>
        <a href="ledger.php" class="btn btn-sm fw-semibold ms-md-auto" style="background-color:#FFDF00; color:#173A8A;">Open Full Ledger &rarr;</a>
      </div>
    </form>
  </div>

  <!-- Dashboard Visualizations -->
  <section class="row g-3" aria-label="Dashboard Visualizations">
    <div class="col-12 col-lg-7">
      <div class="vendor-card p-3 p-md-4 h-100">
        <h3 class="h6 fw-bold mb-1" style="color:#173A8A;">Monthly Member Registrations &amp; Revenue</h3>
        <p class="small text-muted mb-3">Live trend from successful registrations linked to your Vendor ID</p>
        <?php if ($trendRows === []): ?>
          <div class="text-center text-muted py-5 small border rounded bg-light">
            No successful member registrations found for this period.
          </div>
        <?php else: ?>
          <div style="position:relative; height:260px;">
            <canvas id="vendorMonthlyTrendChart"></canvas>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="col-12 col-lg-5 d-flex flex-column gap-3">
      <div class="vendor-card p-3 p-md-4">
        <h3 class="h6 fw-bold mb-1" style="color:#173A8A;">Card Mix Breakdown</h3>
        <p class="small text-muted mb-3">Health Card (H) vs. Gold Card (G)</p>
        <?php if (($cardCounts['health'] + $cardCounts['gold'] + $cardCounts['none']) === 0): ?>
          <div class="text-center text-muted py-4 small border rounded bg-light">
            No card registrations recorded yet.
          </div>
        <?php else: ?>
          <div style="position:relative; height:190px;">
            <canvas id="vendorCardMixChart"></canvas>
          </div>
        <?php endif; ?>
      </div>

      <div class="vendor-card p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h3 class="h6 fw-bold mb-0" style="color:#173A8A;">Commission Settlement Progress</h3>
          <span class="badge" style="background-color:#FFDF00; color:#173A8A;"><?php echo e((string) $paidSharePercent); ?>% Paid</span>
        </div>
        <div class="progress mb-2" style="height:14px;" role="progressbar" aria-valuenow="<?php echo e((string) $paidSharePercent); ?>" aria-valuemin="0" aria-valuemax="100">
          <div class="progress-bar" style="width: <?php echo e((string) $paidSharePercent); ?>%; background-color:#173A8A;"></div>
        </div>
        <div class="d-flex justify-content-between small text-muted">
          <span>Paid: &#8377;<?php echo e(number_format($commissionPaid, 2)); ?></span>
          <span>Pending: &#8377;<?php echo e(number_format($commissionPending, 2)); ?></span>
        </div>
      </div>
    </div>
  </section>
</main>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  if (typeof Chart === 'undefined') {
    return;
  }

  var trendData = <?php echo json_encode(array_map(static fn (array $r): array => [
      'label' => (string) $r['month_label'],
      'count' => (int) $r['reg_count'],
      'revenue' => (float) $r['reg_revenue'],
  ], $trendRows), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;

  var trendCanvas = document.getElementById('vendorMonthlyTrendChart');
  if (trendCanvas && trendData.length > 0) {
    new Chart(trendCanvas, {
      type: 'bar',
      data: {
        labels: trendData.map(function (d) { return d.label; }),
        datasets: [
          {
            label: 'Registered Members',
            data: trendData.map(function (d) { return d.count; }),
            backgroundColor: '#173A8A',
            borderRadius: 6,
            yAxisID: 'y'
          },
          {
            label: 'Revenue (INR)',
            data: trendData.map(function (d) { return d.revenue; }),
            type: 'line',
            borderColor: '#FFDF00',
            backgroundColor: '#FFDF00',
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

  var cardMixCanvas = document.getElementById('vendorCardMixChart');
  var cardCounts = <?php echo json_encode([
      $cardCounts['health'],
      $cardCounts['gold'],
      $cardCounts['none'],
  ]); ?>;
  if (cardMixCanvas && (cardCounts[0] + cardCounts[1] + cardCounts[2]) > 0) {
    new Chart(cardMixCanvas, {
      type: 'doughnut',
      data: {
        labels: ['Health Card (H)', 'Gold Card (G)', 'Free Awareness'],
        datasets: [{
          data: cardCounts,
          backgroundColor: ['#173A8A', '#FFDF00', '#6C757D'],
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
if ($hasCentralFooter) {
    require_once $centralFooter;
} else {
    ?>
<footer class="py-3 mt-4 text-white" style="background-color:#173A8A; border-top:4px solid #FFDF00;">
  <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-2 small">
    <div><strong>Aapla Sarthi</strong> &bull; One Card, Multiple Benefits &mdash; Har Kadam Aapke Saath</div>
    <div>Authorised Vendor Portal (Team F)</div>
  </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>
<?php
}
