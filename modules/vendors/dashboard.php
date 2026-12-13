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
    $fallbackLogoUri = 'data:image/png;base64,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';
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#0B3D91">
  <title><?php echo e($pageTitle); ?></title>
  <link rel="icon" type="image/png" href="<?php echo e($fallbackLogoUri); ?>">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
</head>
<body class="d-flex flex-column min-vh-100 ref-body">
<header class="ref-header sticky-top">
  <div class="ref-container px-3 px-md-4 py-2 d-flex flex-wrap align-items-center justify-content-between gap-3">
    <a href="dashboard.php" class="d-flex align-items-center gap-3 text-decoration-none">
      <div class="ref-logo-box">
        <?php if (is_file(__DIR__ . '/../../assets/images/logo.png')): ?>
          <img src="../../assets/images/logo.png" alt="Aapla Sarthi" class="img-fluid" style="max-height:64px; object-fit:contain;">
        <?php else: ?>
          <img src="<?php echo e($fallbackLogoUri); ?>" alt="Aapla Sarthi" class="img-fluid" style="max-height:60px; width:auto; object-fit:contain;" draggable="false">
        <?php endif; ?>
      </div>
      <div class="lh-1">
        <div class="fw-bolder d-flex align-items-baseline gap-1" style="font-size:24px; letter-spacing:-0.025em;">
          <span style="color:#0A3D8F;">Aapla</span>
          <span style="color:#0E9F6E;">Sarthi</span>
        </div>
        <div class="fw-bold mt-1" style="color:#DC2626; font-size:9px; letter-spacing:0.18em;">WE BELIEVE IN HUMANITY</div>
        <div class="fw-medium mt-1 d-none d-sm-block" style="color:#9CA3AF; font-size:10px;">&#x0928;&#x094B;&#x0902;&#x0926;&#x0923;&#x0940; &#x0915;&#x094D;&#x0930;.: MH-18-0002258</div>
      </div>
    </a>

    <div class="d-flex flex-wrap align-items-center gap-2 gap-md-4">
      <nav class="d-flex flex-wrap align-items-center gap-3 gap-md-4" aria-label="Vendor Navigation">
        <a href="dashboard.php" class="ref-nav-link active">Dashboard</a>
        <a href="members.php" class="ref-nav-link">Members</a>
        <a href="ledger.php" class="ref-nav-link">Ledger</a>
        <a href="reports.php" class="ref-nav-link">Reports</a>
        <a href="profile.php" class="ref-nav-link">Profile</a>
      </nav>
      <div class="d-flex align-items-center gap-2">
        <span class="ref-header-pill d-none d-md-inline-flex"><?php echo e($vendor['vendor_code']); ?></span>
        <form method="post" action="logout.php" class="d-inline">
          <?php echo csrf_input(); ?>
          <button type="submit" class="ref-logout-btn">Logout</button>
        </form>
      </div>
    </div>
  </div>
</header>
<?php
}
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
    --ref-readout-bg: #F2F7FF;
    --ref-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }
  .ref-body {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  .ref-container {
    width: 100%;
    max-width: 1280px;
    margin-left: auto;
    margin-right: auto;
  }
  .ref-header {
    background-color: rgba(255, 255, 255, 0.96);
    backdrop-filter: blur(8px);
    border-bottom: 1px solid #F3F4F6;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
    min-height: 82px;
  }
  .ref-logo-box {
    width: 64px;
    height: 64px;
    border-radius: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    overflow: hidden;
  }
  .ref-nav-link {
    font-size: 13px;
    font-weight: 500;
    color: #374151;
    text-decoration: none;
    transition: color 0.15s ease;
  }
  .ref-nav-link:hover {
    color: var(--ref-blue);
  }
  .ref-nav-link.active {
    color: var(--ref-blue);
    font-weight: 700;
    text-decoration: underline;
    text-underline-offset: 6px;
    text-decoration-thickness: 2px;
  }
  .ref-header-pill {
    border: 1px solid #E5E7EB;
    border-radius: 999px;
    padding: 6px 12px;
    font-size: 12px;
    font-weight: 700;
    color: var(--ref-blue);
    background-color: #FFFFFF;
  }
  .ref-logout-btn {
    border: 1px solid #FCA5A5;
    border-radius: 999px;
    padding: 6px 14px;
    font-size: 12px;
    font-weight: 700;
    color: #DC2626;
    background-color: #FFFFFF;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .ref-logout-btn:hover {
    background-color: #FEF2F2;
    color: #B91C1C;
  }
  .ref-subbar {
    background-color: #FFFFFF;
    border-bottom: 1px solid #E5E7EB;
  }
  .ref-card {
    background-color: var(--ref-card);
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    box-shadow: var(--ref-shadow);
  }
  .ref-eyebrow {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--ref-blue);
  }
  .ref-section-h {
    font-size: 20px;
    font-weight: 800;
    letter-spacing: -0.025em;
    color: var(--ref-blue);
    line-height: 1.3;
  }
  .ref-badge-blue {
    background-color: #EEF4FF;
    color: var(--ref-blue-deep);
    border: 1px solid #DDE4F0;
    border-radius: 999px;
    padding: 4px 12px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
  }
  .ref-badge-green {
    color: #FFFFFF;
    background: linear-gradient(135deg, #3BD984 0%, #0A9B4A 55%, #066B33 100%);
    border-radius: 999px;
    padding: 5px 12px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.05em;
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.4), 0 2px 6px rgba(0, 0, 0, 0.14);
  }
  .ref-readout {
    border: 1.5px dashed var(--ref-green-deep);
    background-color: var(--ref-readout-bg);
    color: var(--ref-green-deep);
    border-radius: 12px;
    padding: 10px 14px;
    font-size: 14px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
  }
  .ref-kpi-label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #374151;
  }
  .ref-kpi-value {
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
  }
  .ref-field-label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #374151;
    margin-bottom: 6px;
  }
  .ref-field-input {
    border: 1.5px solid var(--ref-border);
    background-color: #FFFFFF;
    color: var(--ref-text);
    border-radius: 12px;
    padding: 9px 12px;
    font-size: 13px;
    width: 100%;
    outline: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
  }
  .ref-field-input:focus {
    border-color: var(--ref-blue-deep);
    box-shadow: 0 0 0 3px rgba(11, 61, 145, 0.14);
  }
  .ref-submit-btn {
    color: #FFFFFF;
    background: linear-gradient(135deg, #0B3D91 0%, #0A9B4A 100%);
    border: none;
    border-radius: 12px;
    padding: 10px 18px;
    font-size: 13px;
    font-weight: 800;
    box-shadow: 0 6px 16px rgba(11, 61, 145, 0.24);
    transition: filter 0.15s ease, transform 0.12s ease;
  }
  .ref-submit-btn:hover {
    filter: brightness(1.06);
    color: #FFFFFF;
  }
  .ref-pill-action {
    border-radius: 999px;
    background-color: var(--ref-blue);
    color: #FFFFFF;
    border: none;
    padding: 10px 18px;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .ref-pill-action:hover {
    background-color: #083170;
    color: #FFFFFF;
  }
  .ref-reset-btn {
    border: 1.5px solid var(--ref-border);
    background-color: #FFFFFF;
    color: var(--ref-text);
    border-radius: 12px;
    padding: 9px 16px;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
  }
  .ref-reset-btn:hover {
    background-color: #F8FAFC;
    color: var(--ref-blue);
  }
  .ref-ad-slide {
    background-color: #F8FAFC;
    border: 1px solid #E5E7EB;
    border-radius: 12px;
  }
  .ref-footer {
    background-color: #FFFFFF;
    border-top: 1px solid #E5E7EB;
  }
  .ref-footer-box {
    border: 1px solid #F3F4F6;
    border-radius: 16px;
    background-color: rgba(249, 250, 251, 0.75);
    padding: 12px 16px;
  }
</style>

<?php if ($hasCentralHeader): ?>
<!-- Persistent Vendor Portal Navigation Bar (shown alongside Team A's main site header) -->
<div class="ref-subbar py-2">
  <div class="ref-container px-3 px-md-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
      <span class="ref-badge-blue">Vendor Code: <?php echo e($vendor['vendor_code']); ?></span>
      <span class="fw-semibold small text-dark text-break"><?php echo e($vendor['business_name']); ?></span>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-3">
      <a href="dashboard.php" class="ref-nav-link active">Dashboard</a>
      <a href="members.php" class="ref-nav-link">Members</a>
      <a href="ledger.php" class="ref-nav-link">Ledger</a>
      <a href="reports.php" class="ref-nav-link">Reports</a>
      <a href="profile.php" class="ref-nav-link">Profile</a>
      <form method="post" action="logout.php" class="d-inline">
        <?php echo csrf_input(); ?>
        <button type="submit" class="ref-logout-btn">Logout</button>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<main class="ref-container px-3 px-md-4 py-4 flex-grow-1">
  <!-- Vendor Overview Header Card -->
  <section class="ref-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
      <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <span class="ref-badge-blue">AUTHORISED VENDOR</span>
          <span class="ref-badge-green">Approved &amp; Active</span>
        </div>
        <h1 class="ref-section-h mb-1 text-break" style="font-size:24px;"><?php echo e($vendor['business_name']); ?></h1>
        <p class="mb-0" style="font-size:13px; color:var(--ref-muted);">
          Contact: <strong style="color:var(--ref-text);"><?php echo e($vendor['contact_person']); ?></strong> &bull;
          Pincode: <strong style="color:var(--ref-text);"><?php echo e($vendor['pincode']); ?></strong> &bull;
          Code: <strong style="color:var(--ref-text);"><?php echo e($vendor['vendor_code']); ?></strong>
        </p>
      </div>
      <div class="text-md-end flex-shrink-0">
        <div class="ref-readout d-inline-block">20% Verified Member Commission</div>
      </div>
    </div>
  </section>

  <!-- Central Advertisement Slider -->
  <section class="ref-card p-3 p-md-4 mb-4" aria-label="Central Advertisement Slider">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <span class="ref-eyebrow">Central Advertisement Slider</span>
      <span class="ref-badge-blue">Aapla Sarthi Partner Updates</span>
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
              <div class="ref-ad-slide p-3">
                <div class="row align-items-center g-3">
                  <?php if ($adImg !== null): ?>
                    <div class="col-md-4 text-center">
                      <img src="<?php echo e($adImg); ?>" alt="<?php echo e($ad['title']); ?>" class="img-fluid rounded-3 border" style="max-height:150px; object-fit:cover;">
                    </div>
                  <?php endif; ?>
                  <div class="<?php echo $adImg !== null ? 'col-md-8' : 'col-12'; ?> min-w-0">
                    <h2 class="fw-bold mb-1 text-break" style="font-size:16px; color:var(--ref-blue);"><?php echo e($ad['title']); ?></h2>
                    <p class="mb-2 text-break" style="font-size:13px; color:#4B5563;"><?php echo e($ad['description'] ?? ''); ?></p>
                    <?php if ($adUrl !== null): ?>
                      <a href="<?php echo e($adUrl); ?>" target="_blank" rel="noopener noreferrer" class="ref-submit-btn d-inline-block text-decoration-none" style="padding:7px 16px; font-size:12px;">
                        Open Link
                      </a>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if (count($centralAds) > 1): ?>
          <div class="d-flex justify-content-end gap-2 mt-2">
            <button class="ref-reset-btn" style="padding:6px 14px; font-size:12px;" type="button" data-bs-target="#vendorCentralAdSlider" data-bs-slide="prev">Prev</button>
            <button class="ref-reset-btn" style="padding:6px 14px; font-size:12px;" type="button" data-bs-target="#vendorCentralAdSlider" data-bs-slide="next">Next</button>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="ref-ad-slide p-3 text-center" style="font-size:13px; color:var(--ref-muted);">
        No active advertisements are scheduled for the Vendor Dashboard slot yet.
      </div>
    <?php endif; ?>
  </section>

  <!-- 9 Live KPI Cards -->
  <section class="mb-4" aria-label="Nine Live Vendor KPIs">
    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
      <div>
        <div class="ref-eyebrow mb-1">Overview Metrics</div>
        <h2 class="ref-section-h mb-0">Live Performance KPIs</h2>
      </div>
      <span style="font-size:12.5px; color:var(--ref-muted);">Sourced directly from MySQL</span>
    </div>

    <div class="row g-3">
      <!-- KPI 1: Daily Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">1. Daily Registered Members</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);"><?php echo e((string) ((int) $memberKpis['daily_members'])); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Registered today</div>
        </div>
      </div>

      <!-- KPI 2: Weekly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">2. Weekly Registered Members</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);"><?php echo e((string) ((int) $memberKpis['weekly_members'])); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Current week</div>
        </div>
      </div>

      <!-- KPI 3: Monthly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">3. Monthly Registered Members</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);"><?php echo e((string) ((int) $memberKpis['monthly_members'])); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Current month</div>
        </div>
      </div>

      <!-- KPI 4: Yearly Registered Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">4. Yearly Registered Members</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);"><?php echo e((string) ((int) $memberKpis['yearly_members'])); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Current year</div>
        </div>
      </div>

      <!-- KPI 5: Total Members -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">5. Total Members</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);"><?php echo e((string) ((int) $memberKpis['total_members'])); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">All approved/active members</div>
        </div>
      </div>

      <!-- KPI 6: Total Member Registration Revenue -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">6. Total Member Registration Revenue</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);">&#8377;<?php echo e(number_format($totalRevenue, 2)); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Verified successful payments</div>
        </div>
      </div>

      <!-- KPI 7: Total Commission -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">7. Total Commission</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-green-deep);">&#8377;<?php echo e(number_format($totalCommission, 2)); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">20% vendor share</div>
        </div>
      </div>

      <!-- KPI 8: Commission Paid -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">8. Commission Paid</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-blue);">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Settled payout</div>
        </div>
      </div>

      <!-- KPI 9: Commission Pending -->
      <div class="col-12 col-sm-6 col-lg-4">
        <div class="ref-card p-3 p-md-4 h-100">
          <div class="ref-kpi-label">9. Commission Pending</div>
          <div class="ref-kpi-value my-2" style="color:var(--ref-green-deep);">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></div>
          <div style="font-size:12px; color:var(--ref-muted);">Payable balance</div>
        </div>
      </div>
    </div>
  </section>

  <!-- Date Filter Bar for Visualizations -->
  <div class="ref-card p-3 p-md-4 mb-4">
    <?php if ($dateFilterError !== null): ?>
      <div class="alert alert-warning py-2 small mb-3"><?php echo e($dateFilterError); ?></div>
    <?php endif; ?>
    <form method="get" action="dashboard.php" class="row g-3 align-items-end">
      <div class="col-6 col-md-3">
        <label for="from_date" class="ref-field-label">Chart From Date</label>
        <input type="date" class="ref-field-input" id="from_date" name="from_date" value="<?php echo e($rawFrom); ?>">
      </div>
      <div class="col-6 col-md-3">
        <label for="to_date" class="ref-field-label">Chart To Date</label>
        <input type="date" class="ref-field-input" id="to_date" name="to_date" value="<?php echo e($rawTo); ?>">
      </div>
      <div class="col-12 col-md-6 d-flex flex-wrap align-items-center gap-2">
        <button type="submit" class="ref-submit-btn">Filter Charts</button>
        <a href="dashboard.php" class="ref-reset-btn">Reset</a>
        <a href="ledger.php" class="ref-pill-action ms-md-auto">Open Full Ledger &rarr;</a>
      </div>
    </form>
  </div>

  <!-- Dashboard Visualizations -->
  <section class="row g-3" aria-label="Dashboard Visualizations">
    <div class="col-12 col-lg-7">
      <div class="ref-card p-3 p-md-4 h-100">
        <h3 class="fw-extrabold mb-1" style="font-size:17px; color:var(--ref-blue); font-weight:800;">Monthly Member Registrations &amp; Revenue</h3>
        <p class="mb-3" style="font-size:12.5px; color:var(--ref-muted);">Live trend from successful registrations linked to your Vendor ID</p>
        <?php if ($trendRows === []): ?>
          <div class="ref-ad-slide text-center py-5" style="font-size:13px; color:var(--ref-muted);">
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
      <div class="ref-card p-3 p-md-4">
        <h3 class="mb-1" style="font-size:17px; color:var(--ref-blue); font-weight:800;">Card Mix Breakdown</h3>
        <p class="mb-3" style="font-size:12.5px; color:var(--ref-muted);">Health Card (H) vs. Gold Card (G)</p>
        <?php if (($cardCounts['health'] + $cardCounts['gold'] + $cardCounts['none']) === 0): ?>
          <div class="ref-ad-slide text-center py-4" style="font-size:13px; color:var(--ref-muted);">
            No card registrations recorded yet.
          </div>
        <?php else: ?>
          <div style="position:relative; height:190px;">
            <canvas id="vendorCardMixChart"></canvas>
          </div>
        <?php endif; ?>
      </div>

      <div class="ref-card p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h3 class="mb-0" style="font-size:16px; color:var(--ref-blue); font-weight:800;">Commission Settlement Progress</h3>
          <span class="ref-badge-blue"><?php echo e((string) $paidSharePercent); ?>% Paid</span>
        </div>
        <div class="progress mb-2" style="height:12px; border-radius:999px; background-color:#EEF4FF;" role="progressbar" aria-valuenow="<?php echo e((string) $paidSharePercent); ?>" aria-valuemin="0" aria-valuemax="100">
          <div class="progress-bar" style="width: <?php echo e((string) $paidSharePercent); ?>%; background:linear-gradient(90deg, #0B3D91 0%, #0A9B4A 100%); border-radius:999px;"></div>
        </div>
        <div class="d-flex justify-content-between" style="font-size:12.5px; color:var(--ref-muted); font-variant-numeric:tabular-nums;">
          <span>Paid: <strong style="color:var(--ref-text);">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></strong></span>
          <span>Pending: <strong style="color:var(--ref-green-deep);">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></strong></span>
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
            backgroundColor: '#0A3D8F',
            borderRadius: 6,
            yAxisID: 'y'
          },
          {
            label: 'Revenue (INR)',
            data: trendData.map(function (d) { return d.revenue; }),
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
          backgroundColor: ['#0A3D8F', '#D4A017', '#0A9B4A'],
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
<footer class="ref-footer mt-4">
  <div class="ref-container px-3 px-md-4 py-4">
    <div class="row g-3">
      <div class="col-12 col-md-4">
        <a href="members.php" class="ref-footer-box d-flex justify-content-between align-items-center text-decoration-none">
          <span class="fw-bold" style="font-size:12.5px; color:var(--ref-blue);">Registered Members</span>
          <span class="rounded-circle border bg-white d-inline-flex align-items-center justify-content-center" style="width:24px; height:24px; font-size:14px; color:#6B7280;">&rarr;</span>
        </a>
      </div>
      <div class="col-12 col-md-4">
        <a href="ledger.php" class="ref-footer-box d-flex justify-content-between align-items-center text-decoration-none">
          <span class="fw-bold" style="font-size:12.5px; color:var(--ref-blue);">12-Column Vendor Ledger</span>
          <span class="rounded-circle border bg-white d-inline-flex align-items-center justify-content-center" style="width:24px; height:24px; font-size:14px; color:#6B7280;">&rarr;</span>
        </a>
      </div>
      <div class="col-12 col-md-4">
        <a href="reports.php" class="ref-footer-box d-flex justify-content-between align-items-center text-decoration-none">
          <span class="fw-bold" style="font-size:12.5px; color:var(--ref-blue);">Date-Wise Reports</span>
          <span class="rounded-circle border bg-white d-inline-flex align-items-center justify-content-center" style="width:24px; height:24px; font-size:14px; color:#6B7280;">&rarr;</span>
        </a>
      </div>
    </div>
    <div class="mt-3 pt-3 border-top text-center" style="font-size:11px; color:#9CA3AF;">
      &copy; 2026 Aapla Sarthi - We Believe in Humanity &bull; &#x0928;&#x094B;&#x0902;&#x0926;&#x0923;&#x0940; &#x0915;&#x094D;&#x0930;.: MH-18-0002258 &bull; Authorised Vendor Portal
    </div>
  </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>
<?php
}
