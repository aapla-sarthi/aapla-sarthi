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

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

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
       AND u.status = "active"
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

// Build shareable customer registration referral link for this vendor
$refBase = function_exists('app_config') ? rtrim((string) app_config('url', ''), '/') : '';
if ($refBase !== '') {
    $vendorReferralUrl = $refBase . '/modules/home/index.php?ref=' . rawurlencode((string) $vendor['vendor_code']) . '#cards';
} else {
    $refRelative = function_exists('app_url') ? app_url('modules/home/index.php') : '/modules/home/index.php';
    if (preg_match('#^https?://#i', $refRelative)) {
        $vendorReferralUrl = $refRelative . '?ref=' . rawurlencode((string) $vendor['vendor_code']) . '#cards';
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $vendorReferralUrl = $scheme . '://' . $host . '/' . ltrim($refRelative, '/') . '?ref=' . rawurlencode((string) $vendor['vendor_code']) . '#cards';
    }
}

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
$rawFrom = isset($_GET['from_date']) && is_string($_GET['from_date']) ? trim($_GET['from_date']) : '';
$rawTo = isset($_GET['to_date']) && is_string($_GET['to_date']) ? trim($_GET['to_date']) : '';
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
        $conditions[] = 'mr.registration_date >= :from_date';
        $params[':from_date'] = $from;
    } elseif ($defaultSixMonths) {
        $conditions[] = 'mr.registration_date >= DATE_SUB(DATE_FORMAT(CURDATE(), "%Y-%m-01"), INTERVAL 5 MONTH)';
    }
    if ($to !== '') {
        $conditions[] = 'mr.registration_date < DATE_ADD(:to_date, INTERVAL 1 DAY)';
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
     ORDER BY ym DESC
     LIMIT 12'
);
$trendStmt->execute($trendParams);
// Newest 12 months fetched (DESC) so long ranges keep the latest data; flip back for display.
$trendRows = array_reverse($trendStmt->fetchAll());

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
$centralAds = [];
if ($centralSliderAds === [] || !function_exists('as_render_ad_slider')) {
    $adStmt->execute();
    $centralAds = $adStmt->fetchAll();
}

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
    // Plain relative paths only: reject protocol-relative ("//evil.com") and backslash tricks.
    if (
        !preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $url)
        && !str_starts_with($url, '//')
        && !str_contains($url, '\\')
        && !str_contains($url, '..')
    ) {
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
  <meta name="theme-color" content="#0B3D91">
  <title><?php echo e($pageTitle); ?> | Aapla Sarthi</title>
  <?php if (is_file(__DIR__ . '/../../assets/images/favicon.png')): ?>
    <link rel="icon" type="image/png" href="../../assets/images/favicon.png">
  <?php endif; ?>
</head>
<body class="vd-fallback-body">
<header class="vd-fallback-header">
  <div class="vd-container vd-fallback-header-inner">
    <a href="dashboard.php" class="vd-fallback-brand">
      <div class="vd-fallback-logo">
        <?php if (is_file(__DIR__ . '/../../assets/images/logo.png')): ?>
          <img src="../../assets/images/logo.png" alt="Aapla Sarthi" draggable="false">
        <?php endif; ?>
      </div>
      <div>
        <div class="vd-fallback-wordmark">
          <span style="color:#0A3D8F;">Aapla</span>
          <span style="color:#0E9F6E;">Sarthi</span>
        </div>
        <div class="vd-fallback-humanity">WE BELIEVE IN HUMANITY</div>
        <div class="vd-fallback-regno">&#x0928;&#x094B;&#x0902;&#x0926;&#x0923;&#x0940; &#x0915;&#x094D;&#x0930;.: MH-18-0002258</div>
      </div>
    </a>

    <div class="vd-fallback-nav-group">
      <nav class="vd-fallback-nav" aria-label="Vendor Navigation">
        <a href="dashboard.php" class="vd-nav-link is-active">Dashboard</a>
        <a href="members.php" class="vd-nav-link">Members</a>
        <a href="ledger.php" class="vd-nav-link">Ledger</a>
        <a href="reports.php" class="vd-nav-link">Reports</a>
        <a href="profile.php" class="vd-nav-link">Profile</a>
      </nav>
      <div style="display:flex; align-items:center; gap:8px;">
        <span class="vd-code-pill"><?php echo e($vendor['vendor_code']); ?></span>
        <form method="post" action="logout.php" class="vd-logout-form">
          <?php echo csrf_input(); ?>
          <button type="submit" class="vd-logout-btn">Logout</button>
        </form>
      </div>
    </div>
  </div>
</header>
<main class="site-main" id="main">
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
  .vd-fallback-body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  .vd-fallback-body *, .vd-workspace * {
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
  .vd-fallback-header {
    position: sticky;
    top: 0;
    z-index: 100;
    background-color: rgba(255, 255, 255, 0.96);
    backdrop-filter: blur(8px);
    border-bottom: 1px solid #F3F4F6;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
    min-height: 82px;
  }
  .vd-fallback-header-inner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding-top: 10px;
    padding-bottom: 10px;
  }
  .vd-fallback-brand {
    display: flex;
    align-items: center;
    gap: 12px;
    text-decoration: none;
  }
  .vd-fallback-logo {
    width: 60px;
    height: 60px;
    border-radius: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    overflow: hidden;
  }
  .vd-fallback-logo img {
    max-height: 58px;
    width: auto;
    object-fit: contain;
    display: block;
  }
  .vd-fallback-wordmark {
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.025em;
    line-height: 1;
    display: flex;
    gap: 4px;
  }
  .vd-fallback-humanity {
    color: #DC2626;
    font-size: 9px;
    font-weight: 700;
    letter-spacing: 0.18em;
    margin-top: 5px;
  }
  .vd-fallback-regno {
    color: #9CA3AF;
    font-size: 10px;
    font-weight: 500;
    margin-top: 3px;
  }
  .vd-fallback-nav-group {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
  }
  .vd-fallback-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 18px;
  }
  .vd-workspace {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, "Noto Sans", "Noto Sans Devanagari", -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
    min-height: 70vh;
    padding-bottom: 48px;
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
  .vd-code-pill {
    border: 1px solid #E5E7EB;
    border-radius: 999px;
    padding: 5px 12px;
    font-size: 12px;
    font-weight: 700;
    color: var(--ref-blue);
    background-color: #FFFFFF;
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
  .vd-main-pad {
    padding-top: 26px;
    display: grid;
    gap: 22px;
  }
  .vd-card {
    background-color: var(--ref-card);
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    box-shadow: var(--ref-shadow);
    padding: 22px 24px;
    min-width: 0;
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
    margin-bottom: 10px;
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
  .vd-badge-green {
    color: #FFFFFF;
    background: linear-gradient(135deg, #3BD984 0%, #0A9B4A 55%, #066B33 100%);
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.4), 0 2px 6px rgba(0, 0, 0, 0.14);
  }
  .vd-hero-title {
    margin: 0 0 6px;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.025em;
    color: var(--ref-blue);
    overflow-wrap: anywhere;
  }
  .vd-hero-sub {
    margin: 0;
    font-size: 13px;
    color: var(--ref-muted);
  }
  .vd-readout {
    display: inline-flex;
    align-items: center;
    border: 1.5px dashed var(--ref-green-deep);
    background-color: var(--ref-readout-bg);
    color: var(--ref-green-deep);
    border-radius: 12px;
    padding: 10px 16px;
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
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--ref-blue);
    margin: 0 0 4px;
  }
  .vd-h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 800;
    letter-spacing: -0.025em;
    color: var(--ref-blue);
    line-height: 1.3;
  }
  .vd-muted-note {
    font-size: 12.5px;
    color: var(--ref-muted);
    margin: 0;
  }
  .vd-ad-wrapper.section {
    padding: 0;
    background: transparent;
  }
  .vd-ad-wrapper .ad-caption strong {
    color: #FFFFFF;
  }
  .vd-ad-wrapper .slider-btn {
    border-color: var(--ref-blue);
    color: var(--ref-blue);
  }
  .vd-ad-wrapper .slider-btn:hover {
    background-color: var(--ref-blue);
    color: #FFFFFF;
  }
  .vd-ad-wrapper .slider-dot.is-active {
    background-color: var(--ref-blue);
  }
  .vd-ad-fallback-stage {
    position: relative;
    overflow: hidden;
    border-radius: 12px;
    background-color: #F8FAFC;
    border: 1px solid #E5E7EB;
    padding: 16px 18px;
  }
  .vd-ad-fallback-item {
    display: none;
    gap: 16px;
    align-items: center;
  }
  .vd-ad-fallback-item.is-active {
    display: flex;
    flex-wrap: wrap;
  }
  .vd-ad-fallback-img {
    max-height: 150px;
    width: auto;
    border-radius: 10px;
    border: 1px solid #E5E7EB;
    object-fit: cover;
  }
  .vd-ad-fallback-body {
    flex: 1 1 260px;
    min-width: 0;
  }
  .vd-ad-fallback-title {
    margin: 0 0 4px;
    font-size: 16px;
    font-weight: 800;
    color: var(--ref-blue);
    overflow-wrap: anywhere;
  }
  .vd-ad-fallback-desc {
    margin: 0 0 12px;
    font-size: 13px;
    color: #4B5563;
    overflow-wrap: anywhere;
  }
  .vd-kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
  }
  .vd-kpi-card {
    background-color: var(--ref-card);
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    box-shadow: var(--ref-shadow);
    padding: 20px 22px;
    min-width: 0;
  }
  .vd-kpi-label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #374151;
    margin: 0 0 8px;
  }
  .vd-kpi-value {
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -0.02em;
    color: var(--ref-blue);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
    margin: 0 0 6px;
    overflow-wrap: anywhere;
  }
  .vd-kpi-card.is-commission .vd-kpi-value {
    color: var(--ref-green-deep);
  }
  .vd-kpi-sub {
    font-size: 12px;
    color: var(--ref-muted);
    margin: 0;
  }
  .vd-alert-warn {
    background-color: #FFFBEB;
    border: 1px solid #FDE68A;
    color: #92400E;
    border-radius: 10px;
    padding: 10px 14px;
    font-size: 13px;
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
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #374151;
    margin-bottom: 6px;
  }
  .vd-field-input {
    width: 100%;
    min-height: 44px;
    padding: 9px 12px;
    border: 1.5px solid var(--ref-border);
    border-radius: 12px;
    background-color: #FFFFFF;
    color: var(--ref-text);
    font: inherit;
    font-size: 13.5px;
    outline: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
  }
  .vd-field-input:focus {
    border-color: var(--ref-blue-deep);
    box-shadow: 0 0 0 3px rgba(11, 61, 145, 0.14);
  }
  .vd-filter-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }
  .vd-btn-gradient {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: #FFFFFF;
    background: linear-gradient(135deg, #0B3D91 0%, #0A9B4A 100%);
    border: none;
    border-radius: 12px;
    padding: 11px 18px;
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    text-decoration: none;
    cursor: pointer;
    box-shadow: 0 6px 16px rgba(11, 61, 145, 0.24);
    transition: filter 0.15s ease;
  }
  .vd-btn-gradient:hover {
    filter: brightness(1.06);
    color: #FFFFFF;
  }
  .vd-btn-reset {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1.5px solid var(--ref-border);
    background-color: #FFFFFF;
    color: var(--ref-text);
    border-radius: 12px;
    padding: 10px 16px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
  }
  .vd-btn-reset:hover {
    background-color: #F8FAFC;
    color: var(--ref-blue);
  }
  .vd-btn-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 999px;
    background-color: var(--ref-blue);
    color: #FFFFFF;
    border: none;
    padding: 11px 18px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
  }
  .vd-btn-pill:hover {
    background-color: #083170;
    color: #FFFFFF;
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
    font-size: 17px;
    font-weight: 800;
    color: var(--ref-blue);
  }
  .vd-empty-box {
    text-align: center;
    padding: 36px 16px;
    background-color: #F8FAFC;
    border: 1px solid #E5E7EB;
    border-radius: 12px;
    color: var(--ref-muted);
    font-size: 13px;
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
    height: 12px;
    background-color: #EEF4FF;
    border-radius: 999px;
    overflow: hidden;
    margin-bottom: 10px;
  }
  .vd-progress-fill {
    height: 100%;
    background: linear-gradient(90deg, #0B3D91 0%, #0A9B4A 100%);
    border-radius: 999px;
  }
  .vd-progress-meta {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
    font-size: 12.5px;
    color: var(--ref-muted);
    font-variant-numeric: tabular-nums;
  }
  .vd-fallback-footer {
    background-color: #FFFFFF;
    border-top: 1px solid #E5E7EB;
    padding: 28px 0;
    margin-top: auto;
  }
  .vd-footer-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
  }
  .vd-footer-box {
    border: 1px solid #F3F4F6;
    border-radius: 16px;
    background-color: rgba(249, 250, 251, 0.75);
    padding: 12px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    text-decoration: none;
    color: var(--ref-blue);
    font-size: 12.5px;
    font-weight: 700;
  }
  .vd-footer-arrow {
    width: 24px;
    height: 24px;
    border-radius: 999px;
    border: 1px solid #E5E7EB;
    background-color: #FFFFFF;
    color: #6B7280;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
  }
  .vd-footer-copy {
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid #F3F4F6;
    text-align: center;
    font-size: 11px;
    color: #9CA3AF;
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
    .vd-footer-grid {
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
  <?php if ($hasCentralHeader): ?>
  <!-- Persistent Vendor Portal Navigation (shown under Team A site header) -->
  <div class="vd-subbar">
    <div class="vd-container vd-subbar-inner">
      <div class="vd-vendor-id-group">
        <span class="vd-badge vd-badge-blue">Vendor Code: <?php echo e($vendor['vendor_code']); ?></span>
        <span class="vd-vendor-name"><?php echo e($vendor['business_name']); ?></span>
      </div>
      <nav class="vd-portal-nav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php" class="vd-nav-link is-active">Dashboard</a>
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
  <?php endif; ?>

  <div class="vd-container vd-main-pad">
    <!-- Vendor Overview Header Card -->
    <section class="vd-card" aria-label="Authorised Vendor Summary">
      <div class="vd-hero-flex">
        <div class="vd-hero-meta">
          <div class="vd-badge-row">
            <span class="vd-badge vd-badge-blue">AUTHORISED VENDOR</span>
            <span class="vd-badge vd-badge-green">Approved &amp; Active</span>
          </div>
          <h1 class="vd-hero-title"><?php echo e($vendor['business_name']); ?></h1>
          <p class="vd-hero-sub">
            Contact: <strong style="color:var(--ref-text);"><?php echo e($vendor['contact_person']); ?></strong> &bull;
            Pincode: <strong style="color:var(--ref-text);"><?php echo e($vendor['pincode']); ?></strong> &bull;
            Code: <strong style="color:var(--ref-text);"><?php echo e($vendor['vendor_code']); ?></strong>
          </p>
        </div>
        <div class="vd-readout">
          <?php echo e($activeCommissionLabel); ?> Verified Member Commission
        </div>
      </div>
    </section>

    <!-- Shareable Customer Registration Link -->
    <section class="vd-card" aria-label="Vendor Referral Registration Link">
      <div class="vd-section-head" style="margin-bottom:10px;">
        <div>
          <p class="vd-eyebrow">Customer Referral Link</p>
          <h2 class="vd-h2" style="font-size:18px;">Share Registration Link for Automatic Commission</h2>
        </div>
        <span class="vd-badge vd-badge-blue">Vendor Code: <?php echo e($vendor['vendor_code']); ?></span>
      </div>
      <p class="vd-muted-note" style="margin-bottom:12px;">
        Share this link with customers. When they register and complete payment through your link, your <?php echo e($activeCommissionLabel); ?> vendor commission is credited automatically.
      </p>
      <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
        <input
          type="text"
          id="vendorReferralLink"
          class="vd-field-input"
          style="flex:1 1 280px;"
          value="<?php echo e($vendorReferralUrl); ?>"
          readonly
        >
        <button type="button" id="copyVendorReferralBtn" class="vd-btn-gradient">Copy Link</button>
      </div>
    </section>

    <!-- Central Advertisement Slider -->
    <section class="vd-card" aria-label="Central Advertisement Slider">
      <div class="vd-section-head">
        <div>
          <p class="vd-eyebrow">Central Advertisement Slider</p>
          <h2 class="vd-h2" style="font-size:18px;">Partner Updates</h2>
        </div>
        <span class="vd-badge vd-badge-blue">Aapla Sarthi Partner Updates</span>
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
                  <a href="<?php echo e($clickHref); ?>" target="_blank" rel="noopener noreferrer" class="vd-btn-gradient" style="padding:7px 16px; font-size:12px;">
                    Open Link
                  </a>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
          <?php if (count($centralAds) > 1): ?>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:12px;">
              <button type="button" class="vd-btn-reset" style="padding:6px 14px; font-size:12px;" data-fallback-prev>Prev</button>
              <button type="button" class="vd-btn-reset" style="padding:6px 14px; font-size:12px;" data-fallback-next>Next</button>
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
          <input type="date" class="vd-field-input" id="from_date" name="from_date" value="<?php echo e($rawFrom); ?>">
        </div>
        <div>
          <label for="to_date" class="vd-field-label">Chart To Date</label>
          <input type="date" class="vd-field-input" id="to_date" name="to_date" value="<?php echo e($rawTo); ?>">
        </div>
        <div class="vd-filter-actions">
          <button type="submit" class="vd-btn-gradient">Filter Charts</button>
          <a href="dashboard.php" class="vd-btn-reset">Reset</a>
          <a href="offline_sync.php" class="vd-btn-reset">Offline Sync</a>
          <a href="ledger.php" class="vd-btn-pill">Open Full Ledger &rarr;</a>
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
            <h3 class="vd-chart-title" style="margin:0; font-size:16px;">Commission Settlement Progress</h3>
            <span class="vd-badge vd-badge-blue"><?php echo e((string) $paidSharePercent); ?>% Paid</span>
          </div>
          <div class="vd-progress-track" role="progressbar" aria-valuenow="<?php echo e((string) $paidSharePercent); ?>" aria-valuemin="0" aria-valuemax="100">
            <div class="vd-progress-fill" style="width: <?php echo e((string) $paidSharePercent); ?>%;"></div>
          </div>
          <div class="vd-progress-meta">
            <span>Paid: <strong style="color:var(--ref-text);">&#8377;<?php echo e(number_format($commissionPaid, 2)); ?></strong></span>
            <span>Pending: <strong style="color:var(--ref-green-deep);">&#8377;<?php echo e(number_format($commissionPending, 2)); ?></strong></span>
          </div>
        </div>
      </div>
    </section>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  var refInput = document.getElementById('vendorReferralLink');
  var refBtn = document.getElementById('copyVendorReferralBtn');
  if (refInput && refBtn) {
    refBtn.addEventListener('click', function () {
      var orig = refBtn.textContent;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(refInput.value).then(function () {
          refBtn.textContent = 'Copied!';
          setTimeout(function () { refBtn.textContent = orig; }, 1500);
        });
      } else {
        refInput.select();
        document.execCommand('copy');
        refBtn.textContent = 'Copied!';
        setTimeout(function () { refBtn.textContent = orig; }, 1500);
      }
    });
  }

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
        labels: ['Health Card', 'Gold Card', 'Other / Unassigned'],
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
</main>
<footer class="vd-fallback-footer">
  <div class="vd-container">
    <div class="vd-footer-grid">
      <a href="members.php" class="vd-footer-box">
        <span>Registered Members</span>
        <span class="vd-footer-arrow">&rarr;</span>
      </a>
      <a href="ledger.php" class="vd-footer-box">
        <span>12-Column Vendor Ledger</span>
        <span class="vd-footer-arrow">&rarr;</span>
      </a>
      <a href="reports.php" class="vd-footer-box">
        <span>Date-Wise Reports</span>
        <span class="vd-footer-arrow">&rarr;</span>
      </a>
    </div>
    <div class="vd-footer-copy">
      &copy; <?php echo date('Y'); ?> Aapla Sarthi - We Believe in Humanity &bull; &#x0928;&#x094B;&#x0902;&#x0926;&#x0923;&#x0940; &#x0915;&#x094D;&#x0930;.: MH-18-0002258 &bull; Authorised Vendor Portal
    </div>
  </div>
</footer>
</body>
</html>
<?php
}