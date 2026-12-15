<?php
declare(strict_types=1);

require_once __DIR__ . '/../admin/includes/bootstrap.php';
require_once __DIR__ . '/../admin/includes/discounts_lib.php';

$me = require_admin();

// Load purchases and compare Member and ASP submissions.
$sql = 'SELECT d.*
        FROM ' . DISCOUNT_PURCHASES_SQL . '
        ORDER BY d.created_at DESC, d.purchase_id DESC';

$stmt = $pdo->query($sql);
$discrepancies = [];

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $purchase) {

    $memberBill = $purchase['me_id'] !== null ? (float)$purchase['me_bill'] : null;
    $aspBill = $purchase['ae_id'] !== null ? (float)$purchase['ae_bill'] : null;

    $memberDiscount = $purchase['me_id'] !== null ? (float)$purchase['me_disc'] : null;
    $aspDiscount = $purchase['ae_id'] !== null ? (float)$purchase['ae_disc'] : null;

    $reason = '';
    $memberAmount = 0.0;
    $aspAmount = 0.0;

    if ($memberBill !== null && $aspBill !== null) {
        if ($memberBill !== $aspBill) {
            $reason = 'Bill amount mismatch';
            $memberAmount = $memberBill;
            $aspAmount = $aspBill;
        } elseif ($memberDiscount !== $aspDiscount) {
            $reason = 'Discount amount mismatch';
            $memberAmount = $memberDiscount;
            $aspAmount = $aspDiscount;
        }
    } elseif ($memberBill !== null || $aspBill !== null) {
        $reason = $memberBill !== null
            ? 'ASP submission missing'
            : 'Member submission missing';

        $memberAmount = $memberBill ?? 0.0;
        $aspAmount = $aspBill ?? 0.0;
    }

    if ($reason === '') {
        continue;
    }

    $discrepancies[] = [
        'ref' => $purchase['purchase_reference'],
        'member' => $purchase['full_name'] ?: 'Member',
        'asp' => $purchase['business_name'] ?: 'ASP',
        'reason' => $reason,
        'member_amount' => $memberAmount,
        'asp_amount' => $aspAmount,
        'difference' => abs($memberAmount - $aspAmount),
        'status' => ucfirst((string)$purchase['overall_status']),
    ];
}



function h(string|int|float|null $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(float|int $amount): string
{
    return '₹' . number_format((float)$amount, 2);
}

$total = count($discrepancies);
$pending = count(array_filter($discrepancies, static fn(array $d): bool => $d['status'] === 'Pending'));
$verified = count(array_filter($discrepancies, static fn(array $d): bool => $d['status'] === 'Verified'));
$rejected = count(array_filter($discrepancies, static fn(array $d): bool => $d['status'] === 'Rejected'));
$totalDifference = array_sum(array_column($discrepancies, 'difference'));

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
.demo-banner{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;margin-bottom:21px;background:linear-gradient(110deg,#eaf1fc,#e8f8f1);border:1px solid #d8e9f5;border-radius:12px;color:#365477;font-size:12px;line-height:1.65}.demo-icon{display:grid;place-items:center;flex:0 0 28px;width:28px;height:28px;border-radius:8px;background:#fff;color:var(--green);font-weight:800}.demo-banner strong{color:var(--blue-dark)}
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

<body>
<div class="layout">
<aside class="sidebar">
<div class="discount-brand"><h2>AAPLA <span>SARTHI</span></h2><p>Discount Management System</p></div>    <p class="menu-label">MAIN MENU</p>
    <nav>
        <a href="index.php" class="discount-nav-link"><span class="nav-icon">▦</span>Dashboard</a>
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
    <a href="index.php" class="back">← <span>Dashboard</span></a>
</header>

<div class="demo-banner"><span class="demo-icon">i</span><div><strong>Live Database:</strong> Discrepancies and missing submissions are identified from actual purchase records in the central database. Admin verification and correction actions are subject to workflow integration.</div></div>

<section class="stats" aria-label="Discrepancy summary">
   <div class="stat-card">
    <span>Total Discrepancies</span>
    <strong><?= $total ?></strong>
</div>

<div class="stat-card">
    <span>Pending</span>
    <strong><?= $pending ?></strong>
</div>

<div class="stat-card">
    <span>Verified</span>
    <strong><?= $verified ?></strong>
</div>

<div class="stat-card">
    <span>Rejected</span>
    <strong><?= $rejected ?></strong>
</div>

<div class="stat-card">
    <span>Total Difference</span>
    <strong><?= money($totalDifference) ?></strong>
</div>
</section>

<section class="panel">
    <div class="panel-header"><div><h2>Identified Discrepancies</h2><p>Financial differences found during the sample comparison.</p></div><span class="record-count"><?= $total ?> records</span></div>
    <div class="filters">
        <input type="search" id="search" placeholder="Search reference, Member or ASP..." aria-label="Search discrepancies">
       <select id="statusFilter" aria-label="Filter by status">
    <option value="">All Statuses</option>
    <option value="Pending">Pending</option>
    <option value="Verified">Verified</option>
    <option value="Rejected">Rejected</option>
</select>
    </div>
    <div class="table-wrap">
    <table>
        <thead><tr><th>REFERENCE</th><th>MEMBER</th><th>ASP</th><th>DISCREPANCY REASON</th><th>MEMBER VALUE</th><th>ASP VALUE</th><th>DIFFERENCE</th><th>STATUS</th></tr></thead>
        <tbody id="rows">
        <?php foreach ($discrepancies as $d): ?>
            <tr data-status="<?= h($d['status']) ?>">
                <td class="ref"><?= h($d['ref']) ?></td><td class="person"><?= h($d['member']) ?></td><td><?= h($d['asp']) ?></td>
                <td class="reason"><?= h($d['reason']) ?></td><td class="amount"><?= h(money($d['member_amount'])) ?></td>
                <td class="amount"><?= h(money($d['asp_amount'])) ?></td><td class="amount difference"><?= h(money($d['difference'])) ?></td>
                <td><span class="status <?= strtolower(h($d['status'])) ?>"><?= h($d['status']) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div id="empty" class="empty" hidden>No matching discrepancies found.</div>
    </div>

    <div class="report-section">
        <div class="report-heading"><span>↗</span><h3>Prepare Admin Review Report</h3></div>
        <p>Add any observations that may help Admin review the discrepancies. You can download a text report containing the sample records and your note.</p>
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

document.getElementById('downloadReport').addEventListener('click', () => {
    const note = document.getElementById('adminNote').value.trim();
    let report = 'AAPLA SARTHI - DISCREPANCY REVIEW REPORT\n';
    report += '========================================\n\nDEMO REPORT - SAMPLE DATA ONLY\n\n';
    rows.forEach(row => { report += row.innerText.replace(/\s+/g, ' | ') + '\n'; });
    report += '\nAdditional observations:\n' + (note || 'No additional observations provided.');
    report += '\n\nThis report is for demonstration only. It has not been sent to Admin.';

    const blob = new Blob([report], {type: 'text/plain;charset=utf-8'});
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'discrepancy-report.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
    document.getElementById('feedback').textContent = 'Demo report downloaded. It has not been sent to Admin.';
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
