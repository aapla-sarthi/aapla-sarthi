<?php
declare(strict_types=1);

$loadReport = true;
require_once __DIR__ . '/workflow/admin_page.php';
$reports = \AaplaSarthi\Discounts\discount_report_rows($records);
$summary = $reportSummary;
$financialReportingAvailable = $summary['financial_reporting_available'];
$group = $reportFilters['group'];
$groupNames = ['member'=>'Member','asp'=>'ASP','date'=>'Date'];
$previousGroup = null;
if (isset($groupNames[$group])) {
    usort($reports, static fn(array $a, array $b): int => strcasecmp($a[$group], $b[$group]));
}

if (($_GET['export'] ?? '') === 'csv') {
    if (!$financialReportingAvailable) {
        http_response_code(503);
        exit('Financial export is unavailable until reconciliation holds can be checked.');
    }
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(503);
        exit('Financial export is temporarily unavailable.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="aapla-sarthi-reports.csv"');
    if (function_exists('log_audit')) {
        log_audit(get_db_connection(), 'export_discount_reports_csv', 'discount_transactions', 'csv', 'Exported verified discount reports CSV (' . count($reports) . ' rows)');
    }
    fputcsv($output, ['PURCHASE REFERENCE', 'MEMBER', 'ASP', 'DATE', 'BILL AMOUNT', 'DISCOUNT', 'STATUS'], ',', '"', '', "\r\n");
    foreach ($reports as $report) {
        if ($report['status'] !== 'Verified') {
            continue;
        }
        $cells = [];
        foreach (['ref', 'member', 'asp', 'date'] as $column) {
            $cells[] = function_exists('sanitize_csv_cell')
                ? sanitize_csv_cell($report[$column])
                : (preg_match('/\A(?:[\x00-\x1f]|[\s\p{Cf}]*[=+@-])/u', (string) $report[$column]) === 1 ? "'" . $report[$column] : (string) $report[$column]);
        }
        $billCell = function_exists('sanitize_csv_cell') ? sanitize_csv_cell($report['bill']) : $report['bill'];
        $discCell = function_exists('sanitize_csv_cell') ? sanitize_csv_cell($report['discount']) : $report['discount'];
        $statCell = function_exists('sanitize_csv_cell') ? sanitize_csv_cell($report['status']) : $report['status'];
        fputcsv($output, [...$cells, $billCell, $discCell, $statCell], ',', '"', '', "\r\n");
    }
    fclose($output);
    exit;
}
$exportQuery = http_build_query($reportFilters + ['reference'=>$reference, 'page'=>$page, 'export'=>'csv']);

$basePath = '../../';
$pageTitle = 'Reports | Aapla Sarthi';
$activeNav = '';

require_once __DIR__ . '/../../includes/header.php';
?>


<style>
.layout {
    --blue:#0A3D8F;
    --dark:#082f70;
    --green:#0E9F6E;
    --mint:#7DE0B5;
    --ink:#172b4d;
    --muted:#718096;
    --line:#e6edf5;
    --page:#f4f8fc;
}
.layout,
.layout * {
    box-sizing: border-box;
}

.layout {
    display:flex;
    min-height:100vh;
    font-family:Inter,"Segoe UI",Arial,sans-serif;
    background:var(--page);
    color:var(--ink);
    line-height:1.5;
}
.sidebar {
    width:258px;flex:0 0 258px;min-height:100vh;padding:28px 18px;
    color:white;background:linear-gradient(180deg,var(--blue),var(--dark));
}
.discount-brand {padding:3px 12px 27px;border-bottom:1px solid #ffffff30;}
.discount-brand h2 {font-size:21px;letter-spacing:.7px;}
.discount-brand h2 span {color:var(--mint);}
.discount-brand p {margin-top:7px;color:#d4e2f6;font-size:11px;}
.menu-label {margin:29px 12px 12px;color:#a9c1e5;font-size:10px;font-weight:800;letter-spacing:1.5px;}
.sidebar nav {display:grid;gap:7px;}
.discount-nav-link{display:flex;gap:12px;padding:12px 13px;color:#e3edfb;text-decoration:none;font-size:13px;border-radius:10px;}
.discount-nav-link:hover,.discount-nav-link.active {background:#ffffff20;color:white;}
.discount-nav-link.active {box-shadow:inset 3px 0 var(--mint);}
.nav-icon {width:21px;color:var(--mint);}
.sidebar-note {margin-top:42px;padding:15px;background:#ffffff15;border-radius:12px;color:#dce9fa;font-size:11px;line-height:1.75;}
.sidebar-note strong {color:var(--mint);}
.main {flex:1;min-width:0;padding:30px 36px 24px;}
.topbar {display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:24px;}
.eyebrow {color:var(--green);font-size:10px;font-weight:800;letter-spacing:1.4px;}
h1 {margin-top:4px;color:var(--dark);font-size:27px;}
.topbar p {margin-top:6px;color:var(--muted);font-size:13px;}
.profile {padding:10px 15px;background:white;border:1px solid var(--line);border-radius:25px;font-size:12px;font-weight:700;}
.welcome {margin-bottom:22px;padding:21px 23px;color:white;background:linear-gradient(110deg,var(--blue),#1455a5 72%,#0e8c70 140%);border-radius:15px;}
.welcome h2 {font-size:17px;}
.welcome p {margin-top:5px;color:#dceafb;font-size:12px;}
.notice {margin-bottom:22px;padding:12px 15px;background:#effaf5;border:1px solid #c9ecdc;border-left:4px solid var(--green);border-radius:9px;color:#286b52;font-size:11px;line-height:1.6;}
.stats {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin-bottom:24px;}
.stat {padding:19px;background:white;border:1px solid var(--line);border-radius:13px;}
.stat small {color:var(--muted);font-size:11px;font-weight:650;}
.stat strong {display:block;margin-top:10px;color:var(--dark);font-size:25px;}
.panel {margin-bottom:22px;overflow:hidden;background:white;border:1px solid var(--line);border-radius:14px;box-shadow:0 4px 16px #16365e08;}
.panel-head {padding:19px 22px;border-bottom:1px solid var(--line);}
.panel-head h2 {color:var(--dark);font-size:15px;}
.panel-head p {margin-top:4px;color:var(--muted);font-size:11px;}
.filters {display:flex;gap:12px;flex-wrap:wrap;padding:17px 22px;}
input,select {padding:11px;border:1px solid var(--line);border-radius:8px;background:#f7faff;color:var(--ink);}
input {flex:1;min-width:180px;}
button,#exportCsv {padding:11px 17px;border:0;border-radius:8px;background:var(--blue);color:white;font-weight:700;cursor:pointer;}
#exportCsv {text-decoration:none;}
button:hover,#exportCsv:hover {background:var(--dark);}
.table-wrap {overflow-x:auto;}
table {width:100%;min-width:800px;border-collapse:collapse;}
th {padding:13px 16px;background:#f7faff;color:#73849a;text-align:left;font-size:9px;letter-spacing:.7px;}
td {padding:14px 16px;border-top:1px solid #edf2f8;color:#64748b;font-size:11px;}
td:first-child {color:var(--blue);font-weight:750;}
.status {padding:5px 10px;border-radius:20px;font-size:9px;font-weight:800;}
.verified {background:#e4f7ee;color:#087b55;}
.pending {background:#fff4df;color:#a96b13;}
.rejected {background:#fee2e2;color:#991b1b;}
.footer {margin-top:22px;color:#9aa8b8;text-align:center;font-size:10px;}
@media(max-width:1100px) {.stats {grid-template-columns:repeat(2,1fr);}}
@media(max-width:700px) {
    .layout {display:block;}
    .sidebar {width:100%;min-height:auto;padding:17px;}
    .discount-brand {padding:0 7px 14px;}
    .menu-label,.sidebar-note {display:none;}
    .sidebar nav {display:flex;overflow-x:auto;padding-top:13px;}
    .discount-nav-link {flex:0 0 auto;padding:9px;font-size:11px;}
    .main {padding:21px 15px;}
}
@media(max-width:380px) {.stats {grid-template-columns:1fr;}}
</style>

<div class="layout">

<aside class="sidebar">
    <div class="discount-brand">
        <h2>AAPLA <span>SARTHI</span></h2>
        <p>Discount Management System</p>
    </div>

    <p class="menu-label">MAIN MENU</p>
    <nav>
        <a href="dashboard.php" class="discount-nav-link"><span class="nav-icon">▦</span>Dashboard</a>
        <a href="transactions.php" class="discount-nav-link"><span class="nav-icon">▤</span>Transactions</a>
        <a href="comparison.php" class="discount-nav-link"><span class="nav-icon">⇄</span>Member vs ASP</a>
        <a href="discrepancies.php" class="discount-nav-link"><span class="nav-icon">⚑</span>Discrepancies</a>
        <a href="notifications.php" class="discount-nav-link"><span class="nav-icon">✉</span>Email Notifications</a>
        <a href="reports.php" class="discount-nav-link active"><span class="nav-icon">▥</span>Reports</a>
    </nav>

    <div class="sidebar-note">
        <strong>Team D</strong><br>
        Discount Management Module<br><br>
        Review Member-wise, ASP-wise and date-wise reports.
    </div>
</aside>
<div class="main">

<header class="topbar">
    <div>
        <div class="eyebrow">Aapla Sarthi · Admin Panel</div>
        <h1>Reports & Analytics</h1>
        <p>View discount activity and submission summaries.</p>
    </div>
    <div class="profile">Team D · Admin</div>
</header>
<?php discount_page_controls($page, $hasMore, $reference, count($records), $reportFilters); ?>

<section class="welcome">
    <h2>Discount Management Reports</h2>
    <p>Analyse purchase records by Member, ASP and transaction date.</p>
</section>

<div class="notice">
    <?php if ($reportFilters['financial_scope'] === 'cleared'): ?>
        This view includes only cleared, verified purchases. Held and unresolved purchases remain available in the full report.
    <?php elseif ($financialReportingAvailable): ?>
        Totals cover all pages for the selected filters. Each purchase counts once when both submissions match and share the same recorded Admin verification.
    <?php else: ?>
        <p role="status">Financial totals and CSV export are unavailable until reconciliation holds can be checked. Purchase records remain available for review.</p>
    <?php endif; ?>
</div>

<section class="stats">
    <div class="stat"><small>Purchases across all pages</small><strong id="countTotal"><?= $summary['purchases'] ?></strong></div>
    <?php if ($financialReportingAvailable): ?>
    <div class="stat"><small>Verified bill</small><strong id="billTotal"><?= h(money($summary['bill_total'])) ?></strong></div>
    <div class="stat"><small>Verified discount</small><strong id="discountTotal"><?= h(money($summary['discount_total'])) ?></strong></div>
    <div class="stat"><small>Verified purchases</small><strong id="verifiedCount"><?= $summary['verified_count'] ?></strong></div>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Purchase Reports</h2>
        <p>Filter records by report type, Member, ASP or date.</p>
    </div>

    <form class="filters" method="get">
        <input type="hidden" name="reference" value="<?= h($reference) ?>">
        <select name="group" aria-label="Group rows on this page">
            <?php foreach (['all'=>'No grouping','member'=>'Member-wise','asp'=>'ASP-wise','date'=>'Date-wise'] as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $group === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <input type="search" name="q" maxlength="120" aria-label="Search Member, ASP or reference"
            placeholder="Search Member, ASP or reference" value="<?= h($reportFilters['q']) ?>">
        <input type="date" name="date" aria-label="Filter by date" value="<?= h($reportFilters['date']) ?>">
        <select name="status" aria-label="Filter by status">
            <?php foreach (['all'=>'All statuses','verified'=>'Verified','held'=>'Held','pending'=>'Pending','rejected'=>'Rejected','incomplete'=>'Incomplete','disputed'=>'Disputed'] as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $reportFilters['status'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($reviewStorage !== null): ?>
        <select name="financial_scope" aria-label="Financial report scope">
            <option value="all">All purchase records</option>
            <option value="cleared"<?= $reportFilters['financial_scope'] === 'cleared' ? ' selected' : '' ?>>Cleared, verified purchases only</option>
        </select>
        <?php endif; ?>

        <button type="submit">Apply filters</button>
        <?php if ($financialReportingAvailable): ?>
        <a id="exportCsv" href="?<?= h($exportQuery) ?>">Export verified rows on this page</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap">
        <table id="reportTable">
            <thead>
                <tr>
                    <th>PURCHASE REFERENCE</th>
                    <th>MEMBER</th>
                    <th>ASP</th>
                    <th>DATE</th>
                    <?php if ($financialReportingAvailable): ?>
                    <th>BILL AMOUNT</th>
                    <th>DISCOUNT</th>
                    <?php endif; ?>
                    <th>STATUS</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reports as $report): ?>
                <?php if (isset($groupNames[$group]) && $previousGroup !== $report[$group]): ?>
                    <tr class="report-group"><th colspan="<?= $financialReportingAvailable ? 7 : 5 ?>" scope="colgroup"><?= h($groupNames[$group]) ?> · <?= h($report[$group]) ?></th></tr>
                    <?php $previousGroup = $report[$group]; ?>
                <?php endif; ?>
                <tr class="report-row" data-status="<?= h(strtolower($report['status'])) ?>">
                    <td><?= h($report['ref']) ?></td>
                    <td><?= h($report['member']) ?></td>
                    <td><?= h($report['asp']) ?></td>
                    <td><?= h($report['date']) ?></td>
                    <?php if ($financialReportingAvailable): ?>
                    <td><?= h(money($report['bill'])) ?></td>
                    <td><?= h(money($report['discount'])) ?></td>
                    <?php endif; ?>
                    <td><span class="status <?= strtolower(h($report['status'])) ?>"><?= h($report['status']) ?></span></td>
                </tr>
                <?php endforeach; ?>
                <?php if ($reports === []): ?>
                    <tr><td colspan="<?= $financialReportingAvailable ? 7 : 5 ?>">No matching report records found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<p class="footer">Aapla Sarthi · Discount Management System · Team D</p>

</div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
