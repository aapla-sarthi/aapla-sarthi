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
  <meta name="theme-color" content="#0B3D91">
  <title><?php echo e($pageTitle); ?></title>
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
          <svg viewBox="0 0 64 64" width="56" height="56" aria-hidden="true">
            <circle cx="32" cy="32" r="28" fill="none" stroke="#0A3D8F" stroke-width="5" stroke-dasharray="115 65" stroke-dashoffset="20"/>
            <circle cx="32" cy="32" r="28" fill="none" stroke="#0E9F6E" stroke-width="5" stroke-dasharray="60 120" stroke-dashoffset="-40"/>
            <circle cx="32" cy="32" r="22" fill="#F8D34E" opacity="0.22"/>
            <circle cx="25" cy="24" r="5" fill="#0A3D8F"/>
            <path d="M16 41c0-6 4-10 9-10s9 4 9 10" fill="#0A3D8F"/>
            <circle cx="40" cy="27" r="4" fill="#0E9F6E"/>
            <path d="M33 41c0-4.5 3-7.5 7-7.5s7 3 7 7.5" fill="#0E9F6E"/>
            <path d="M29 18h6v4h4v6h-4v4h-6v-4h-4v-6h4z" fill="#0E9F6E" opacity="0.9"/>
          </svg>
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
          <span class="ref-badge-blue">TEAM F &bull; AUTHORISED VENDOR</span>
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
