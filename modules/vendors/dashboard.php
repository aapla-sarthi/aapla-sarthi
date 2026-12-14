<?php
declare(strict_types=1);

/**
 * Team F — Member 6: Authorised Vendor Dashboard (modules/vendors/dashboard.php)
 *
 * Implements:
 * - Central authentication & RBAC guard via config/auth.php & ledger_query.php
 * - Strict session-scoped vendor lookup (prevents IDOR across vendors)
 * - 9 Live KPI cards loaded via Member 1's get_vendor_dashboard_kpis($pdo)
 * - Interactive dashboard visualizations (monthly trend + card-type breakdown + payout bar)
 * - Optional date filter for trend/activity inspection
 * - Central Advertisement Slider wired to advertisements + advertisement_locations ('vendor_dashboard')
 * - Persistent navigation links to members.php, ledger.php, reports.php, profile.php, logout.php
 * - Automatic import of Team A's includes/header.php & footer.php when available
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/ledger_query.php';

$commissionHelper = __DIR__ . '/commission_helper.php';
if (is_file($commissionHelper)) {
    require_once $commissionHelper;
}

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

// ---------------------------------------------------------------------------
// 9 Live KPI Cards (Centralized via Member 1's ledger_query.php)
// ---------------------------------------------------------------------------
$kpis = get_vendor_dashboard_kpis($pdo);

$commissionRule = function_exists('get_active_vendor_commission_rule')
    ? get_active_vendor_commission_rule($pdo)
    : ['rule_id' => null, 'commission_percent' => 20.0];
$activeCommissionPercent = (float) ($commissionRule['commission_percent'] ?? 20.0);
$activeCommissionLabel = rtrim(rtrim(number_format($activeCommissionPercent, 2, '.', ''), '0'), '.') . '%';

$totalRevenue = (float) $kpis['total_member_revenue'];
$totalCommission = (float) $kpis['total_commission'];
$commissionPaid = (float) $kpis['commission_paid'];
$commissionPending = (float) $kpis['commission_pending'];
$paidSharePercent = $totalCommission > 0.0
    ? min(100.0, round(($commissionPaid / $totalCommission) * 100.0, 1))
    : 0.0;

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
// Visualization Data (Filtered cleanly by optional date range; uses mr.status = 'successful')
// ---------------------------------------------------------------------------
$buildRegDateFilter = static function (string $from, string $to, int $vId, bool $defaultSixMonths): array {
    $conditions = [
        'mr.vendor_id = :vendor_id',
        'mr.status = "successful"',
    ];
    $params = [':vendor_id' => $vId];
    if ($from !== '') {
        $conditions[] = 'DATE(mr.registration_date) >= :from_date';
        $params[':from_date'] = $from;
    } elseif ($defaultSixMonths) {
        $conditions[] = 'mr.registration_date >= DATE_SUB(DATE_FORMAT(CURDATE(), "%Y-%m-01"), INTERVAL 5 MONTH)';
    }
    if ($to !== '') {
        $conditions[] = 'DATE(mr.registration_date) <= :to_date';
        $params[':to_date'] = $to;
    }
    return [$conditions, $params];
};

[$trendConditions, $trendParams] = $buildRegDateFilter($rawFrom, $rawTo, $vendorId, true);

$trendStmt = $pdo->prepare(
    'SELECT
       DATE_FORMAT(mr.registration_date, "%Y-%m") AS ym,
       DATE_FORMAT(mr.registration_date, "%b %Y") AS month_label,
       COUNT(*) AS reg_count,
       COALESCE(SUM(mr.amount), 0.00) AS reg_revenue
     FROM member_registrations mr
     WHERE ' . implode(' AND ', $trendConditions) . '
     GROUP BY DATE_FORMAT(mr.registration_date, "%Y-%m"), DATE_FORMAT(mr.registration_date, "%b %Y")
     ORDER BY ym ASC
     LIMIT 12'
);
$trendStmt->execute($trendParams);
$trendRows = $trendStmt->fetchAll();

// Card Type Distribution (Health Card vs Gold Card vs Other / Unassigned)
[$cardConditions, $cardParams] = $buildRegDateFilter($rawFrom, $rawTo, $vendorId, false);

$cardDistStmt = $pdo->prepare(
    'SELECT
       mr.card_type,
       COUNT(*) AS card_count,
       COALESCE(SUM(mr.amount), 0.00) AS card_revenue
     FROM member_registrations mr
     WHERE ' . implode(' AND ', $cardConditions) . '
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
// Central Advertisement Slider (Team A helper + sanitized query fallback)
// ---------------------------------------------------------------------------
$centralAdSlider = __DIR__ . '/../../includes/ad_slider.php';
$centralSliderAds = [];
if (is_file($centralAdSlider)) {
    require_once $centralAdSlider;
    if (function_exists('as_get_ads')) {
        $centralSliderAds = as_get_ads('vendor_dashboard', '../../');
    }
}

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
// Render Shared Team A Header & CSS System (with Clean Standalone Fallback)
// ---------------------------------------------------------------------------
$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$basePath = '../../';
$pageTitle = 'Authorised Vendor Dashboard';
$activeNav = '';

if ($hasCentralHeader) {
    require_once $centralHeader;
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#173A8A">
  <title><?php echo e($pageTitle); ?> | Aapla Sarthi</title>
  <?php if (is_file(__DIR__ . '/../../assets/images/favicon.png')): ?>
    <link rel="icon" type="image/png" href="../../assets/images/favicon.png">
  <?php endif; ?>
  <?php if (is_file(__DIR__ . '/../../assets/css/style.css')): ?>
    <link rel="stylesheet" href="../../assets/css/style.css">
  <?php endif; ?>
</head>
<body>
<header class="site-header" id="siteHeader">
  <div class="container header-inner" style="display:flex; align-items:center; justify-content:space-between; gap:16px; min-height:76px;">
    <a href="dashboard.php" class="brand" style="display:flex; align-items:center; gap:10px; text-decoration:none;">
      <?php if (is_file(__DIR__ . '/../../assets/images/logo.png')): ?>
        <img src="../../assets/images/logo.png" alt="Aapla Sarthi" class="brand-logo" width="52" height="52">
      <?php endif; ?>
      <span class="brand-text" style="display:flex; flex-direction:column; line-height:1.1;">
        <span class="brand-name" style="font-weight:800; font-size:19px; color:#173A8A;">AAPLA SARTHI</span>
        <span class="brand-tagline" style="font-size:12px; color:#5A6478; font-weight:600;">One Card, Multiple Benefits</span>
      </span>
    </a>
    <span class="brand-marathi" style="font-weight:800; color:#173A8A; font-size:16px;">&#x0906;&#x092A;&#x0932;&#x093E; &#x0938;&#x093E;&#x0930;&#x0925;&#x0940;</span>
  </div>
</header>
<main class="site-main" id="main">
<?php
}
?>

<style>
  .vd-workspace {
    background-color: var(--bg-tint, #F4F7FC);
    min-height: 70vh;
    padding-bottom: 48px;
  }
  .vd-subbar {
    background-color: #FFFFFF;
    border-bottom: 1px solid var(--line, #DCE3F0);
    box-shadow: 0 2px 8px rgba(15, 42, 107, 0.05);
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
    color: var(--ink, #13213F);
    overflow-wrap: anywhere;
  }
  .vd-portal-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }
  .vd-nav-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 14px;
    border-radius: 999px;
    border: 1px solid var(--line, #DCE3F0);
    background-color: #FFFFFF;
    color: var(--blue, #173A8A);
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    transition: background-color 0.15s ease, color 0.15s ease, border-color 0.15s ease;
  }
  .vd-nav-pill:hover {
    background-color: var(--blue-soft, #E8EEFA);
    border-color: var(--blue, #173A8A);
    color: var(--blue, #173A8A);
  }
  .vd-nav-pill.is-active {
    background-color: var(--blue, #173A8A);
    border-color: var(--blue, #173A8A);
    color: #FFFFFF;
    box-shadow: inset 0 -3px 0 var(--yellow, #FFDF00);
  }
  .vd-logout-form {
    display: inline;
    margin: 0;
  }
  .vd-logout-btn {
    padding: 7px 14px;
    border-radius: 999px;
    border: 1.5px solid #DC2626;
    background-color: #FFFFFF;
    color: #B91C1C;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .vd-logout-btn:hover {
    background-color: #DC2626;
    color: #FFFFFF;
  }
  .vd-main-pad {
    padding-top: 26px;
    display: grid;
    gap: 22px;
  }
  .vd-card {
    background-color: #FFFFFF;
    border: 1px solid var(--line, #DCE3F0);
    border-radius: var(--radius, 14px);
    box-shadow: var(--shadow, 0 6px 24px rgba(15, 42, 107, 0.10));
    padding: 22px 24px;
    min-width: 0;
  }
  .vd-card-blue-top {
    border-top: 5px solid var(--blue, #173A8A);
  }
  .vd-card-gold-top {
    border-top: 5px solid var(--yellow, #FFDF00);
    background: linear-gradient(165deg, #FFFDF2 0%, #FFFFFF 55%);
  }
  .vd-hero-flex {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
  }
  .vd-hero-meta {
    min-width: 0;
    flex: 1 1 320px;
  }
  .vd-badge-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
  }
  .vd-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.03em;
  }
  .vd-badge-blue {
    background-color: var(--blue-soft, #E8EEFA);
    color: var(--blue, #173A8A);
    border: 1px solid #C9D7F2;
  }
  .vd-badge-green {
    background-color: #E6F4EA;
    color: #0B7A43;
    border: 1px solid #B7E4C7;
  }
  .vd-hero-title {
    margin: 0 0 6px;
    font-size: 24px;
    font-weight: 800;
    color: var(--blue, #173A8A);
    overflow-wrap: anywhere;
  }
  .vd-hero-sub {
    margin: 0;
    font-size: 13.5px;
    color: var(--muted, #5A6478);
  }
  .vd-commission-pill {
    display: inline-flex;
    align-items: center;
    padding: 11px 18px;
    background-color: #FFFBE0;
    border: 2px dashed var(--yellow-dark, #E6C800);
    border-radius: var(--radius-sm, 8px);
    color: var(--blue-deep, #0B1F52);
    font-size: 14px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
  }
  .vd-section-head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: flex-end;
    gap: 10px;
    margin-bottom: 14px;
  }
  .vd-eyebrow {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--blue, #173A8A);
    margin: 0 0 4px;
  }
  .vd-h2 {
    margin: 0;
    font-size: 22px;
    font-weight: 800;
    color: var(--blue, #173A8A);
  }
  .vd-muted-note {
    font-size: 13px;
    color: var(--muted, #5A6478);
    margin: 0;
  }
  .vd-ad-wrapper.section {
    padding: 0;
    background: transparent;
  }
  .vd-ad-fallback-stage {
    position: relative;
    overflow: hidden;
    border-radius: var(--radius-sm, 8px);
    background-color: var(--bg-tint, #F4F7FC);
    border: 1px solid var(--line, #DCE3F0);
    padding: 18px 20px;
  }
  .vd-ad-fallback-item {
    display: none;
    gap: 18px;
    align-items: center;
  }
  .vd-ad-fallback-item.is-active {
    display: flex;
    flex-wrap: wrap;
  }
  .vd-ad-fallback-img {
    max-height: 150px;
    width: auto;
    border-radius: var(--radius-sm, 8px);
    border: 1px solid var(--line, #DCE3F0);
    object-fit: cover;
  }
  .vd-ad-fallback-body {
    flex: 1 1 260px;
    min-width: 0;
  }
  .vd-ad-fallback-title {
    margin: 0 0 4px;
    font-size: 17px;
    font-weight: 800;
    color: var(--blue, #173A8A);
    overflow-wrap: anywhere;
  }
  .vd-ad-fallback-desc {
    margin: 0 0 12px;
    font-size: 14px;
    color: var(--muted, #5A6478);
    overflow-wrap: anywhere;
  }
  .vd-kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
  }
  .vd-kpi-card {
    background-color: #FFFFFF;
    border: 1px solid var(--line, #DCE3F0);
    border-top: 4px solid var(--blue, #173A8A);
    border-radius: var(--radius, 14px);
    box-shadow: var(--shadow, 0 6px 24px rgba(15, 42, 107, 0.10));
    padding: 18px 20px;
    min-width: 0;
  }
  .vd-kpi-card.is-commission {
    border-top-color: var(--yellow, #FFDF00);
    background: linear-gradient(165deg, #FFFDF2 0%, #FFFFFF 60%);
  }
  .vd-kpi-label {
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--muted, #5A6478);
    margin: 0 0 8px;
  }
  .vd-kpi-value {
    font-size: 27px;
    font-weight: 800;
    color: var(--blue, #173A8A);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
    margin: 0 0 6px;
    overflow-wrap: anywhere;
  }
  .vd-kpi-card.is-commission .vd-kpi-value {
    color: #0B7A43;
  }
  .vd-kpi-sub {
    font-size: 12.5px;
    color: var(--muted, #5A6478);
    margin: 0;
  }
  .vd-alert-warn {
    background-color: #FFFBEB;
    border: 1px solid #FDE68A;
    color: #92400E;
    border-radius: var(--radius-sm, 8px);
    padding: 10px 14px;
    font-size: 13.5px;
    font-weight: 600;
    margin-bottom: 14px;
  }
  .vd-filter-form {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
    gap: 14px;
    align-items: end;
  }
  .vd-field-label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--ink, #13213F);
    margin-bottom: 6px;
  }
  .vd-filter-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }
  .vd-filter-actions .btn {
    min-height: 44px;
    font-size: 14px;
    padding: 9px 18px;
  }
  .vd-charts-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr);
    gap: 20px;
    align-items: start;
  }
  .vd-right-stack {
    display: grid;
    gap: 20px;
    min-width: 0;
  }
  .vd-chart-title {
    margin: 0 0 4px;
    font-size: 18px;
    font-weight: 800;
    color: var(--blue, #173A8A);
  }
  .vd-empty-box {
    text-align: center;
    padding: 36px 16px;
    background-color: var(--bg-tint, #F4F7FC);
    border: 1px dashed var(--line, #DCE3F0);
    border-radius: var(--radius-sm, 8px);
    color: var(--muted, #5A6478);
    font-size: 14px;
  }
  .vd-progress-head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }
  .vd-progress-track {
    width: 100%;
    height: 14px;
    background-color: var(--blue-soft, #E8EEFA);
    border-radius: 999px;
    overflow: hidden;
    margin-bottom: 10px;
  }
  .vd-progress-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--blue, #173A8A) 0%, #0F9D58 100%);
    border-radius: 999px;
  }
  .vd-progress-meta {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
    font-size: 13px;
    color: var(--muted, #5A6478);
    font-variant-numeric: tabular-nums;
  }
  @media (max-width: 960px) {
    .vd-kpi-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .vd-filter-form {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .vd-filter-actions {
      grid-column: 1 / -1;
    }
    .vd-charts-grid {
      grid-template-columns: 1fr;
    }
  }
  @media (max-width: 580px) {
    .vd-kpi-grid {
      grid-template-columns: 1fr;
    }
    .vd-filter-form {
      grid-template-columns: 1fr;
    }
    .vd-card {
      padding: 16px;
    }
  }
</style>

<div class="vd-workspace">
  <!-- Persistent Vendor Portal Navigation -->
  <div class="vd-subbar">
    <div class="container vd-subbar-inner">
      <div class="vd-vendor-id-group">
        <span class="vd-badge vd-badge-blue">Vendor Code: <?php echo e($vendor['vendor_code']); ?></span>
        <span class="vd-vendor-name"><?php echo e($vendor['business_name']); ?></span>
      </div>
      <nav class="vd-portal-nav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php" class="vd-nav-pill is-active">Dashboard</a>
        <a href="members.php" class="vd-nav-pill">Members</a>
        <a href="ledger.php" class="vd-nav-pill">Ledger</a>
        <a href="reports.php" class="vd-nav-pill">Reports</a>
        <a href="profile.php" class="vd-nav-pill">Profile</a>
        <form method="post" action="logout.php" class="vd-logout-form">
          <?php echo csrf_input(); ?>
          <button type="submit" class="vd-logout-btn">Logout</button>
        </form>
      </nav>
    </div>
  </div>

  <div class="container vd-main-pad">
    <!-- Vendor Overview Header Card -->
    <section class="vd-card vd-card-blue-top" aria-label="Authorised Vendor Summary">
      <div class="vd-hero-flex">
        <div class="vd-hero-meta">
          <div class="vd-badge-row">
            <span class="vd-badge vd-badge-blue">AUTHORISED VENDOR</span>
            <span class="vd-badge vd-badge-green">Approved &amp; Active</span>
          </div>
          <h1 class="vd-hero-title"><?php echo e($vendor['business_name']); ?></h1>
          <p class="vd-hero-sub">
            Contact: <strong style="color:var(--ink, #13213F);"><?php echo e($vendor['contact_person']); ?></strong> &bull;
            Pincode: <strong style="color:var(--ink, #13213F);"><?php echo e($vendor['pincode']); ?></strong> &bull;
            Code: <strong style="color:var(--ink, #13213F);"><?php echo e($vendor['vendor_code']); ?></strong>
          </p>
        </div>
        <div class="vd-commission-pill">
          <?php echo e($activeCommissionLabel); ?> Verified Member Commission
        </div>
      </div>
    </section>

    <!-- Central Advertisement Slider -->
    <section class="vd-card" aria-label="Central Advertisement Slider">
      <div class="vd-section-head">
        <div>
          <p class="vd-eyebrow">Promotions &amp; Partner Updates</p>
          <h2 class="vd-h2" style="font-size:18px;">Central Advertisement Slider</h2>
        </div>
        <span class="vd-badge vd-badge-blue">Partner Slot</span>
      </div>

      <?php if ($centralSliderAds !== [] && function_exists('as_render_ad_slider')): ?>
        <div class="section vd-ad-wrapper">
          <?php as_render_ad_slider('vendor_dashboard'); ?>
        </div>
      <?php elseif ($centralAds !== []):
          $firstInterval = max(2000, ((int) ($centralAds[0]['sliding_interval_seconds'] ?? 5)) * 1000);
      ?>
        <div id="vendorCentralAdSlider" class="vd-ad-fallback-stage" data-fallback-interval="<?php echo e((string) $firstInterval); ?>">
          <?php foreach ($centralAds as $idx => $ad):
              $adImg = $resolveSafeAdImage($ad['image_path'] ?? null);
              $adUrl = $resolveSafeAdUrl($ad['destination_url'] ?? null);
              $clickHref = ($adUrl !== null && is_file(__DIR__ . '/../../includes/ad_click.php'))
                  ? '../../includes/ad_click.php?id=' . (int) $ad['id']
                  : $adUrl;
          ?>
            <div class="vd-ad-fallback-item<?php echo $idx === 0 ? ' is-active' : ''; ?>" data-fallback-slide>
              <?php if ($adImg !== null): ?>
                <img src="<?php echo e($adImg); ?>" alt="<?php echo e($ad['title']); ?>" class="vd-ad-fallback-img">
              <?php endif; ?>
              <div class="vd-ad-fallback-body">
                <h3 class="vd-ad-fallback-title"><?php echo e($ad['title']); ?></h3>
                <p class="vd-ad-fallback-desc"><?php echo e($ad['description'] ?? ''); ?></p>
                <?php if ($clickHref !== null): ?>
                  <a href="<?php echo e($clickHref); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary" style="min-height:38px; padding:7px 16px; font-size:13px;">
                    Open Link
                  </a>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
          <?php if (count($centralAds) > 1): ?>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:12px;">
              <button type="button" class="btn btn-outline" style="min-height:36px; padding:5px 14px; font-size:13px;" data-fallback-prev>Prev</button>
              <button type="button" class="btn btn-outline" style="min-height:36px; padding:5px 14px; font-size:13px;" data-fallback-next>Next</button>
            </div>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="vd-empty-box" style="padding:20px 16px;">
          No active advertisements are scheduled for the Vendor Dashboard slot yet.
        </div>
      <?php endif; ?>
    </section>

    <!-- 9 Live KPI Cards -->
    <section aria-label="Nine Live Vendor KPIs">
      <div class="vd-section-head">
        <div>
          <p class="vd-eyebrow">Overview Metrics</p>
          <h2 class="vd-h2">Live Performance KPIs</h2>
        </div>
        <p class="vd-muted-note">Sourced directly from MySQL</p>
      </div>

      <div class="vd-kpi-grid">
        <!-- KPI 1: Daily Registered Members -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">1. Daily Registered Members</div>
          <div class="vd-kpi-value"><?php echo e((string) ((int) $kpis['daily_members'])); ?></div>
          <p class="vd-kpi-sub">Registered today</p>
        </div>

        <!-- KPI 2: Weekly Registered Members -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">2. Weekly Registered Members</div>
          <div class="vd-kpi-value"><?php echo e((string) ((int) $kpis['weekly_members'])); ?></div>
          <p class="vd-kpi-sub">Current week</p>
        </div>

        <!-- KPI 3: Monthly Registered Members -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">3. Monthly Registered Members</div>
          <div class="vd-kpi-value"><?php echo e((string) ((int) $kpis['monthly_members'])); ?></div>
          <p class="vd-kpi-sub">Current month</p>
        </div>

        <!-- KPI 4: Yearly Registered Members -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">4. Yearly Registered Members</div>
          <div class="vd-kpi-value"><?php echo e((string) ((int) $kpis['yearly_members'])); ?></div>
          <p class="vd-kpi-sub">Current year</p>
        </div>

        <!-- KPI 5: Total Members -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">5. Total Members</div>
          <div class="vd-kpi-value"><?php echo e((string) ((int) $kpis['total_members'])); ?></div>
          <p class="vd-kpi-sub">All verified member registrations</p>
        </div>

        <!-- KPI 6: Total Member Registration Revenue -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">6. Total Member Registration Revenue</div>
          <div class="vd-kpi-value">&#8377;<?php echo e(number_format($totalRevenue, 2)); ?></div>
          <p class="vd-kpi-sub">Verified successful registrations</p>
        </div>

        <!-- KPI 7: Total Commission -->
        <div class="vd-kpi-card is-commission">
          <div class="vd-kpi-label">7. Total Commission</div>
          <div class="vd-kpi-value">&#8377;<?php echo e(number_format($totalCommission, 2)); ?></div>
          <p class="vd-kpi-sub"><?php echo e($activeCommissionLabel); ?> vendor share</p>
        </div>

        <!-- KPI 8: Commission Paid -->
        <div class="vd-kpi-card">
          <div class="vd-kpi-label">8. Commission Paid</div>
          <div class="vd-kpi-value">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></div>
          <p class="vd-kpi-sub">Settled payout</p>
        </div>

        <!-- KPI 9: Commission Pending -->
        <div class="vd-kpi-card is-commission">
          <div class="vd-kpi-label">9. Commission Pending</div>
          <div class="vd-kpi-value">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></div>
          <p class="vd-kpi-sub">Payable balance</p>
        </div>
      </div>
    </section>

    <!-- Date Filter Bar for Visualizations -->
    <section class="vd-card" aria-label="Chart Date Range Filter">
      <?php if ($dateFilterError !== null): ?>
        <div class="vd-alert-warn"><?php echo e($dateFilterError); ?></div>
      <?php endif; ?>
      <form method="get" action="dashboard.php" class="vd-filter-form">
        <div>
          <label for="from_date" class="vd-field-label">Chart From Date</label>
          <input type="date" class="form-control" id="from_date" name="from_date" value="<?php echo e($rawFrom); ?>">
        </div>
        <div>
          <label for="to_date" class="vd-field-label">Chart To Date</label>
          <input type="date" class="form-control" id="to_date" name="to_date" value="<?php echo e($rawTo); ?>">
        </div>
        <div class="vd-filter-actions">
          <button type="submit" class="btn btn-primary">Filter Charts</button>
          <a href="dashboard.php" class="btn btn-outline">Reset</a>
          <a href="ledger.php" class="btn btn-accent">Open Full Ledger &rarr;</a>
        </div>
      </form>
    </section>

    <!-- Dashboard Visualizations -->
    <section class="vd-charts-grid" aria-label="Dashboard Visualizations">
      <div class="vd-card">
        <h3 class="vd-chart-title">Monthly Member Registrations &amp; Revenue</h3>
        <p class="vd-muted-note" style="margin-bottom:16px;">Live trend from successful registrations linked to your Vendor ID</p>
        <?php if ($trendRows === []): ?>
          <div class="vd-empty-box">
            No successful member registrations found for this period.
          </div>
        <?php else: ?>
          <div style="position:relative; height:270px; width:100%;">
            <canvas id="vendorMonthlyTrendChart"></canvas>
          </div>
        <?php endif; ?>
      </div>

      <div class="vd-right-stack">
        <div class="vd-card">
          <h3 class="vd-chart-title">Card Mix Breakdown</h3>
          <p class="vd-muted-note" style="margin-bottom:16px;">Aapla Suvidha Health Card vs. Gold Card</p>
          <?php if (($cardCounts['health'] + $cardCounts['gold'] + $cardCounts['none']) === 0): ?>
            <div class="vd-empty-box" style="padding:26px 16px;">
              No card registrations recorded yet.
            </div>
          <?php else: ?>
            <div style="position:relative; height:200px; width:100%;">
              <canvas id="vendorCardMixChart"></canvas>
            </div>
          <?php endif; ?>
        </div>

        <div class="vd-card">
          <div class="vd-progress-head">
            <h3 class="vd-chart-title" style="margin:0; font-size:17px;">Commission Settlement Progress</h3>
            <span class="vd-badge vd-badge-blue"><?php echo e((string) $paidSharePercent); ?>% Paid</span>
          </div>
          <div class="vd-progress-track" role="progressbar" aria-valuenow="<?php echo e((string) $paidSharePercent); ?>" aria-valuemin="0" aria-valuemax="100">
            <div class="vd-progress-fill" style="width: <?php echo e((string) $paidSharePercent); ?>%;"></div>
          </div>
          <div class="vd-progress-meta">
            <span>Paid: <strong style="color:var(--ink, #13213F);">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></strong></span>
            <span>Pending: <strong style="color:#0B7A43;">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></strong></span>
          </div>
        </div>
      </div>
    </section>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  var fallbackSlider = document.getElementById('vendorCentralAdSlider');
  if (fallbackSlider) {
    var fSlides = fallbackSlider.querySelectorAll('[data-fallback-slide]');
    if (fSlides.length > 1) {
      var fIdx = 0;
      var fDelay = parseInt(fallbackSlider.getAttribute('data-fallback-interval'), 10) || 5000;
      var showFallbackSlide = function (nextIdx) {
        fIdx = (nextIdx + fSlides.length) % fSlides.length;
        fSlides.forEach(function (el, i) {
          el.classList.toggle('is-active', i === fIdx);
        });
      };
      var fPrev = fallbackSlider.querySelector('[data-fallback-prev]');
      var fNext = fallbackSlider.querySelector('[data-fallback-next]');
      if (fPrev) { fPrev.addEventListener('click', function () { showFallbackSlide(fIdx - 1); }); }
      if (fNext) { fNext.addEventListener('click', function () { showFallbackSlide(fIdx + 1); }); }
      setInterval(function () { showFallbackSlide(fIdx + 1); }, fDelay);
    }
  }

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
            borderColor: '#0F9D58',
            backgroundColor: '#0F9D58',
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
        labels: ['Health Card', 'Gold Card', 'Other / Unassigned'],
        datasets: [{
          data: cardCounts,
          backgroundColor: ['#173A8A', '#FFDF00', '#0F9D58'],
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
</main>
<footer class="site-footer" style="background:#173A8A; color:#fff; padding:24px 0; border-top:5px solid #FFDF00;">
  <div class="container" style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:10px; font-size:14px;">
    <div><strong style="color:#FFDF00;">AAPLA SARTHI</strong> &bull; One Card, Multiple Benefits</div>
    <div>Authorised Vendor Portal</div>
  </div>
</footer>
</body>
</html>
<?php
}