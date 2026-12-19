<?php
declare(strict_types=1);

require_once __DIR__ . '/workflow/admin_page.php';
$discrepancies = \AaplaSarthi\Discounts\discount_discrepancies($records);
$total = count($discrepancies);
$pending = count(array_filter($records, static fn($r) => $r['missing'] === 'ASP'));
$memberPending = count(array_filter($records, static fn($r) => $r['missing'] === 'member'));
$mismatch = count(array_filter($records, static fn($r) => $r['financial_comparison'] === 'mismatch'));
$unresolved = count(array_filter($records, static fn($r) => $r['comparison'] === 'unresolved' && $r['differences']));
function difference_text(array $row, string $field): string {
    return $row['percentage'] ? $row[$field].' pp' : money($row[$field]);
}

$basePath = '../../';
$pageTitle = 'Discrepancy Management | Aapla Sarthi';
$activeNav = '';

require_once __DIR__ . '/../../includes/header.php';
?>

<style>
.layout{--blue:#0A3D8F;--blue-dark:#082f70;--blue-soft:#eaf1fc;--green:#0E9F6E;--mint:#7DE0B5;--mint-soft:#e8f8f1;--ink:#172b4d;--muted:#718096;--line:#e6edf5;--surface:#fff;--page:#f4f8fc;--amber:#b7791f;--amber-soft:#fff6e5}
.layout,
.layout * {
    box-sizing: border-box;
}

.layout{
    display:flex;
    min-height:100vh;
    font-family:Inter,"Segoe UI",Arial,sans-serif;
    background:var(--page);
    color:var(--ink);
    line-height:1.5;
}
.sidebar{width:258px;flex:0 0 258px;min-height:100vh;padding:28px 18px;color:#fff;background:linear-gradient(180deg,var(--blue),var(--blue-dark));position:relative;overflow:hidden}
.sidebar:after{content:"";position:absolute;width:220px;height:220px;border:1px solid rgba(125,224,181,.16);border-radius:50%;right:-130px;bottom:30px;box-shadow:0 0 0 28px rgba(125,224,181,.035),0 0 0 58px rgba(125,224,181,.025);pointer-events:none}
.discount-brand{padding:3px 12px 27px;border-bottom:1px solid rgba(255,255,255,.18)}.discount-brand h2{font-size:21px;font-weight:850;letter-spacing:.7px}.discount-brand h2 span{color:var(--mint)}.discount-brand p{margin-top:7px;color:#d4e2f6;font-size:11px;letter-spacing:.25px}
.menu-label{margin:29px 12px 12px;color:#a9c1e5;font-size:10px;font-weight:800;letter-spacing:1.5px}.sidebar nav{display:grid;gap:7px;position:relative;z-index:1}
.discount-nav-link{display:flex;align-items:center;gap:12px;padding:12px 13px;color:#e3edfb;text-decoration:none;font-size:13px;font-weight:550;border:1px solid transparent;border-radius:10px;transition:background .2s,border-color .2s,transform .2s}.discount-nav-link:hover{background:rgba(255,255,255,.10);transform:translateX(2px)}.discount-nav-link.active{color:#fff;background:rgba(255,255,255,.15);border-color:rgba(125,224,181,.34);box-shadow:inset 3px 0 0 var(--mint)}.nav-icon{width:21px;text-align:center;color:var(--mint);font-size:17px}
.sidebar-note{position:relative;z-index:1;margin:42px 3px 0;padding:15px;background:rgba(255,255,255,.09);border:1px solid rgba(255,255,255,.13);border-radius:12px;color:#dce9fa;font-size:11px;line-height:1.75}.sidebar-note strong{color:var(--mint);font-size:12px}
.main{flex:1;min-width:0;padding:30px 36px 24px}.topbar{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:23px}.eyebrow{color:var(--green);font-size:10px;font-weight:800;letter-spacing:1.45px;text-transform:uppercase}.topbar h1{margin-top:4px;color:var(--blue-dark);font-size:27px;line-height:1.2;font-weight:800}.subtitle{margin-top:6px;color:var(--muted);font-size:13px}.back{display:inline-flex;align-items:center;gap:7px;padding:9px 13px;background:#fff;border:1px solid var(--line);border-radius:9px;color:var(--blue);text-decoration:none;font-size:12px;font-weight:700;white-space:nowrap}.back:hover{background:var(--blue-soft)}
.review-banner{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;margin-bottom:21px;background:linear-gradient(110deg,#eaf1fc,#e8f8f1);border:1px solid #d8e9f5;border-radius:12px;color:#365477;font-size:12px;line-height:1.65}.review-icon{display:grid;place-items:center;flex:0 0 28px;width:28px;height:28px;border-radius:8px;background:#fff;color:var(--green);font-weight:800}.review-banner strong{color:var(--blue-dark)}
.stats{display:grid;grid-template-columns: repeat(5, minmax(0, 1fr));;gap:16px;margin-bottom:22px}.stat{position:relative;overflow:hidden;padding:19px 20px;background:var(--surface);border:1px solid var(--line);border-radius:13px;box-shadow:0 5px 18px rgba(28,65,110,.035)}.stat:after{content:"";position:absolute;width:75px;height:75px;right:-25px;top:-25px;border-radius:50%;background:var(--blue-soft)}.stat.warning:after{background:var(--amber-soft)}.stat.total:after{background:var(--mint-soft)}.stat-label{color:var(--muted);font-size:11px;font-weight:650}.stat-value{margin-top:8px;color:var(--blue-dark);font-size:26px;font-weight:800;letter-spacing:-.5px}.stat.warning .stat-value{color:var(--amber)}.stat.total .stat-value{color:var(--green)}.stat-foot{margin-top:3px;color:#91a0b3;font-size:10px}
.panel{overflow:hidden;background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 5px 18px rgba(28,65,110,.035)}.panel-header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:20px 22px;border-bottom:1px solid var(--line)}.panel-header h2{color:var(--blue-dark);font-size:16px;font-weight:800}.panel-header p{margin-top:4px;color:var(--muted);font-size:11px}.record-count{padding:6px 10px;border-radius:20px;background:var(--blue-soft);color:var(--blue);font-size:10px;font-weight:800;white-space:nowrap}
.filters{display:flex;gap:11px;flex-wrap:wrap;padding:16px 22px}.filters input,.filters select,textarea{padding:11px 13px;border:1px solid #dce5ef;border-radius:9px;background:#fff;color:var(--ink);font:inherit;font-size:12px;outline:none}.filters input{flex:1;min-width:220px}.filters select{min-width:160px}.filters input:focus,.filters select:focus,textarea:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(14,159,110,.10)}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:900px}th{padding:13px 15px;background:#f6f9fd;color:#71839c;text-align:left;font-size:9px;font-weight:800;letter-spacing:.65px;white-space:nowrap}td{padding:15px;border-top:1px solid #edf2f7;color:#53647b;font-size:11px;vertical-align:middle}tbody tr{transition:background .15s}tbody tr:hover{background:#f8fbff}.ref{color:var(--blue);font-weight:800;white-space:nowrap}.person{color:var(--ink);font-weight:700}.reason{max-width:190px}.amount{font-variant-numeric:tabular-nums;white-space:nowrap;font-weight:650}.difference{color:#b7791f;font-weight:800}.status{display:inline-block;padding:5px 9px;border:1px solid #f5dfb5;border-radius:20px;background:var(--amber-soft);color:#a66a13;font-size:9px;font-weight:800;white-space:nowrap}.status.pending {
    background: #fff3cd;
    color: #856404;
}

.status.verified {
    background: #d1fae5;
    color: #065f46;
}

.status.rejected {
    background: #fee2e2;
    color: #991b1b;
}.empty{text-align:center;padding:28px;color:#8292a8;font-size:12px}
.report-section{padding:21px 22px 23px;border-top:1px solid var(--line);background:linear-gradient(180deg,#fff,#fbfdff)}.report-heading{display:flex;align-items:center;gap:10px;margin-bottom:6px}.report-heading h3{color:var(--blue-dark);font-size:14px;font-weight:800}.report-heading span{display:grid;place-items:center;width:27px;height:27px;border-radius:8px;background:var(--mint-soft);color:var(--green)}.report-section p{margin-bottom:13px;color:var(--muted);font-size:11px;line-height:1.65}.report-section textarea{display:block;width:100%;min-height:92px;resize:vertical}.report-actions{display:flex;align-items:center;gap:13px;flex-wrap:wrap;margin-top:12px}.download-btn{display:inline-flex;align-items:center;gap:8px;padding:11px 16px;border:0;border-radius:9px;background:var(--blue);color:#fff;font-size:11px;font-weight:750;cursor:pointer;transition:background .2s,transform .2s}.download-btn:hover{background:var(--blue-dark);transform:translateY(-1px)}.download-btn:focus-visible{outline:3px solid var(--mint);outline-offset:3px}.feedback{color:var(--green);font-size:11px;font-weight:650}.footer{text-align:center;margin-top:20px;color:#96a5b8;font-size:10px}
@media(max-width:900px){.sidebar{width:230px;flex-basis:230px}.main{padding:25px 22px}.stats{gap:11px}.stat{padding:16px}}
@media(max-width:700px){.layout{display:block}.sidebar{width:100%;min-height:auto;padding:17px 16px}.discount-brand{padding-bottom:15px}.menu-label{display:none}.sidebar nav{display:flex;overflow-x:auto;padding-top:13px}.discount-nav-link{flex:0 0 auto;padding:10px 12px;margin-right:4px}.sidebar-note{display:none}.main{padding:22px 14px}.topbar{align-items:flex-start}.topbar h1{font-size:22px}.stats{grid-template-columns:1fr}.stat{padding:15px 17px}.panel-header,.filters,.report-section{padding-left:15px;padding-right:15px}}
@media (max-width: 1100px) {
    .stats {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

</style>

<div class="layout">
<aside class="sidebar">
<div class="discount-brand"><h2>AAPLA <span>SARTHI</span></h2><p>Discount Management System</p></div>    <p class="menu-label">MAIN MENU</p>
    <nav>
        <a href="dashboard.php" class="discount-nav-link"><span class="nav-icon">▦</span>Dashboard</a>
        <a href="transactions.php" class="discount-nav-link"><span class="nav-icon">▤</span>Transactions</a>
        <a href="comparison.php" class="discount-nav-link"><span class="nav-icon">⇄</span>Member vs ASP</a>
        <a href="discrepancies.php" class="discount-nav-link active" aria-current="page"><span class="nav-icon">⚑</span>Discrepancies</a>
   <a href="notifications.php" class="discount-nav-link">
    <span class="nav-icon">✉</span> Email Notifications
</a>

<a href="reports.php" class="discount-nav-link"">
    <span class="nav-icon">▥</span> Reports
</a>

    </nav>
    <div class="sidebar-note"><strong>Review workspace</strong><br>Identify differences between Member and ASP submissions and prepare a report for Admin review.</div>
</aside>
<div class="main">
<header class="topbar">
    <div><div class="eyebrow">Discount monitoring</div><h1>Discrepancy Management</h1><p class="subtitle">Review differences and prepare information for Admin.</p></div>
    <a href="dashboard.php" class="back">← <span>Dashboard</span></a>
</header>
<?php discount_page_controls($page, $hasMore, $reference, count($records)); ?>

<div class="review-banner"><span class="review-icon">i</span><div>Missing submissions are counted separately. A purchase with different financial amounts cannot be verified. Review or correct the affected submission individually once audited changes are available. Percentage differences use percentage points (pp).</div></div>

<section class="stats" aria-label="Discrepancy summary">
   <div class="stat-card">
    <span>Different fields</span>
    <strong><?= $total ?></strong>
</div>

<div class="stat-card">
    <span>Waiting for ASP</span>
    <strong><?= $pending ?></strong>
</div>

<div class="stat-card">
    <span>Waiting for Member</span>
    <strong><?= $memberPending ?></strong>
</div>

<div class="stat-card">
    <span>Purchases with differences</span>
    <strong><?= $mismatch ?></strong>
</div>

<div class="stat-card">
    <span>Differences awaiting clearance</span>
    <strong><?= $unresolved ?></strong>
</div>
</section>

<section class="panel">
    <div class="panel-header"><div><h2>Identified Discrepancies</h2><p>Financial differences found during the current comparison.</p></div><span class="record-count"><?= $total ?> records</span></div>
    <div class="filters">
        <input type="search" id="search" placeholder="Search reference, Member or ASP..." aria-label="Search discrepancies">
       <select id="statusFilter" aria-label="Filter by status">
    <option value="">All Statuses</option>
    <option value="mismatch">Clearance confirmed</option><option value="unresolved">Clearance unresolved</option>
</select>
    </div>
    <div class="table-wrap">
    <table>
        <thead><tr><th>REFERENCE</th><th>MEMBER</th><th>ASP</th><th>DISCREPANCY REASON</th><th>MEMBER VALUE</th><th>ASP VALUE</th><th>DIFFERENCE</th><th>STATUS</th></tr></thead>
        <tbody id="rows">
        <?php foreach ($discrepancies as $d): ?>
            <tr data-status="<?= h($d['comparison']) ?>">
                <td class="ref"><a href="comparison.php?reference=<?= h(rawurlencode($d['ref'])) ?>"><?= h($d['ref']) ?></a></td><td class="person"><?= h($d['member']) ?></td><td><?= h($d['asp']) ?></td>
                <td class="reason"><?= h($d['reason']) ?></td><td class="amount"><?= h(difference_text($d, 'member_amount')) ?></td>
                <td class="amount"><?= h(difference_text($d, 'asp_amount')) ?></td><td class="amount difference"><?= h(difference_text($d, 'difference')) ?></td>
                <td><span class="status <?= strtolower(h($d['comparison'])) ?>"><?= h($d['review']) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div id="empty" class="empty" hidden>No matching discrepancies found.</div>
    </div>

    <div class="report-section">
        <div class="report-heading"><span>↗</span><h3>Prepare Admin Review Report</h3></div>
        <p>Add any observations that may help Admin review the discrepancies. You can download a text report containing the visible records and your note.</p>
        <textarea id="adminNote" placeholder="Enter additional observations for Admin review..." aria-label="Additional observations"></textarea>
        <div class="report-actions"><button type="button" class="download-btn" id="downloadReport">↓ Download Discrepancy Report</button><div id="feedback" class="feedback" role="status" aria-live="polite"></div></div>
    </div>
</section>
<p class="footer">Aapla Sarthi · Discount Management System · Team D</p>
</div>
</div>

<script>
const search = document.getElementById('search');
const statusFilter = document.getElementById('statusFilter');
const rows = [...document.querySelectorAll('#rows tr')];
const empty = document.getElementById('empty');

function filterRows() {
    const query = search.value.toLowerCase().trim();
    const status = statusFilter.value;
    let visible = 0;
    rows.forEach(row => {
        const matchesSearch = row.textContent.toLowerCase().includes(query);
        const matchesStatus = !status || row.dataset.status === status;
        const show = matchesSearch && matchesStatus;
        row.hidden = !show;
        if (show) visible++;
    });
    empty.hidden = visible !== 0;
}
search.addEventListener('input', filterRows);
statusFilter.addEventListener('change', filterRows);
filterRows();

document.getElementById('downloadReport').addEventListener('click', () => {
    const note = document.getElementById('adminNote').value.trim();
    let report = 'AAPLA SARTHI - DISCREPANCY REVIEW REPORT\n';
    report += '========================================\n\nVISIBLE FIELDS ON THIS PAGE\n\n';
    rows.filter(row => !row.hidden).forEach(row => { report += row.innerText.replace(/\s+/g, ' | ') + '\n'; });
    report += '\nAdditional observations:\n' + (note || 'No additional observations provided.');
    report += '\n\nLocal export only. No message was sent.';

    const blob = new Blob([report], {type: 'text/plain;charset=utf-8'});
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'discrepancy-report.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
    document.getElementById('feedback').textContent = 'Report downloaded locally. No message was sent.';
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
