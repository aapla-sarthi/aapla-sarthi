<?php
declare(strict_types=1);

// Illustrative report data. Not connected to the database.
$reports = [
    ['ref'=>'PUR-001','member'=>'Rahul Patil','asp'=>'City Care Clinic','date'=>'2026-12-10','bill'=>2500,'discount'=>250,'status'=>'Verified'],
    ['ref'=>'PUR-002','member'=>'Sneha Joshi','asp'=>'Shree Medical','date'=>'2026-12-11','bill'=>1800,'discount'=>180,'status'=>'Pending'],
    ['ref'=>'PUR-003','member'=>'Amit Desai','asp'=>'Green Life Hospital','date'=>'2026-12-12','bill'=>5000,'discount'=>500,'status'=>'Pending'],
    ['ref'=>'PUR-004','member'=>'Priya Shah','asp'=>'Sunrise Diagnostics','date'=>'2026-12-13','bill'=>3000,'discount'=>300,'status'=>'Pending'],
    ['ref'=>'PUR-005','member'=>'Neha Kulkarni','asp'=>'Wellness Centre','date'=>'2026-12-14','bill'=>2200,'discount'=>220,'status'=>'Verified'],
];

function h(string|int|float|null $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$total = count($reports);
$totalBill = array_sum(array_column($reports, 'bill'));
$totalDiscount = array_sum(array_column($reports, 'discount'));
$verified = count(array_filter($reports, fn($r) => $r['status'] === 'Verified'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports | Aapla Sarthi</title>

<style>
:root {
    --blue:#0A3D8F;
    --dark:#082f70;
    --green:#0E9F6E;
    --mint:#7DE0B5;
    --ink:#172b4d;
    --muted:#718096;
    --line:#e6edf5;
    --page:#f4f8fc;
}
* {margin:0;padding:0;box-sizing:border-box;}
body {font-family:Inter,"Segoe UI",Arial,sans-serif;background:var(--page);color:var(--ink);}
.layout {display:flex;min-height:100vh;}
.sidebar {
    width:258px;flex:0 0 258px;min-height:100vh;padding:28px 18px;
    color:white;background:linear-gradient(180deg,var(--blue),var(--dark));
}
.brand {padding:3px 12px 27px;border-bottom:1px solid #ffffff30;}
.brand h2 {font-size:21px;letter-spacing:.7px;}
.brand h2 span {color:var(--mint);}
.brand p {margin-top:7px;color:#d4e2f6;font-size:11px;}
.menu-label {margin:29px 12px 12px;color:#a9c1e5;font-size:10px;font-weight:800;letter-spacing:1.5px;}
.sidebar nav {display:grid;gap:7px;}
.nav-link {display:flex;gap:12px;padding:12px 13px;color:#e3edfb;text-decoration:none;font-size:13px;border-radius:10px;}
.nav-link:hover,.nav-link.active {background:#ffffff20;color:white;}
.nav-link.active {box-shadow:inset 3px 0 var(--mint);}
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
button {padding:11px 17px;border:0;border-radius:8px;background:var(--blue);color:white;font-weight:700;cursor:pointer;}
button:hover {background:var(--dark);}
.table-wrap {overflow-x:auto;}
table {width:100%;min-width:800px;border-collapse:collapse;}
th {padding:13px 16px;background:#f7faff;color:#73849a;text-align:left;font-size:9px;letter-spacing:.7px;}
td {padding:14px 16px;border-top:1px solid #edf2f8;color:#64748b;font-size:11px;}
td:first-child {color:var(--blue);font-weight:750;}
.status {padding:5px 10px;border-radius:20px;font-size:9px;font-weight:800;}
.verified {background:#e4f7ee;color:#087b55;}
.pending {background:#fff4df;color:#a96b13;}
.footer {margin-top:22px;color:#9aa8b8;text-align:center;font-size:10px;}
@media(max-width:1100px) {.stats {grid-template-columns:repeat(2,1fr);}}
@media(max-width:700px) {
    .layout {display:block;}
    .sidebar {width:100%;min-height:auto;padding:17px;}
    .brand {padding:0 7px 14px;}
    .menu-label,.sidebar-note {display:none;}
    .sidebar nav {display:flex;overflow-x:auto;padding-top:13px;}
    .nav-link {flex:0 0 auto;padding:9px;font-size:11px;}
    .main {padding:21px 15px;}
}
@media(max-width:380px) {.stats {grid-template-columns:1fr;}}
</style>
</head>

<body>
<div class="layout">

<aside class="sidebar">
    <div class="brand">
        <h2>AAPLA <span>SARTHI</span></h2>
        <p>Discount Management System</p>
    </div>

    <p class="menu-label">MAIN MENU</p>
    <nav>
        <a href="index.php" class="nav-link"><span class="nav-icon">▦</span>Dashboard</a>
        <a href="transactions.php" class="nav-link"><span class="nav-icon">▤</span>Transactions</a>
        <a href="comparison.php" class="nav-link"><span class="nav-icon">⇄</span>Member vs ASP</a>
        <a href="discrepancies.php" class="nav-link"><span class="nav-icon">⚑</span>Discrepancies</a>
        <a href="notifications.php" class="nav-link"><span class="nav-icon">✉</span>Email Notifications</a>
        <a href="reports.php" class="nav-link active"><span class="nav-icon">▥</span>Reports</a>
    </nav>

    <div class="sidebar-note">
        <strong>Team D</strong><br>
        Discount Management Module<br><br>
        Review Member-wise, ASP-wise and date-wise reports.
    </div>
</aside>

<main class="main">

<header class="topbar">
    <div>
        <div class="eyebrow">Aapla Sarthi · Admin Panel</div>
        <h1>Reports & Analytics</h1>
        <p>View discount activity and submission summaries.</p>
    </div>
    <div class="profile">Team D · Admin</div>
</header>

<section class="welcome">
    <h2>Discount Management Reports</h2>
    <p>Analyse purchase records by Member, ASP and transaction date.</p>
</section>

<div class="notice">
    <strong>Demo Mode:</strong> These reports use illustrative sample data.
    Live database reporting will be connected after integration with Member 3 and Team G.
</div>

<section class="stats">
    <div class="stat"><small>Total Purchase Records</small><strong><?= $total ?></strong></div>
    <div class="stat"><small>Total Bill Amount</small><strong>₹<?= number_format($totalBill, 2) ?></strong></div>
    <div class="stat"><small>Total Discount</small><strong>₹<?= number_format($totalDiscount, 2) ?></strong></div>
    <div class="stat"><small>Verified Records</small><strong><?= $verified ?></strong></div>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Purchase Reports</h2>
        <p>Filter records by report type, Member, ASP or date.</p>
    </div>

    <div class="filters">
        <select id="reportType">
            <option value="all">All Reports</option>
            <option value="member">Member-wise</option>
            <option value="asp">ASP-wise</option>
            <option value="date">Date-wise</option>
        </select>

        <input type="text" id="reportSearch" placeholder="Search Member, ASP or reference...">

        <input type="date" id="dateFilter" aria-label="Filter by date">

        <select id="reportStatus">
            <option value="all">All Statuses</option>
            <option value="verified">Verified</option>
            <option value="pending">Pending</option>
        </select>

        <button type="button" id="exportCsv">Export CSV</button>
    </div>

    <div class="table-wrap">
        <table id="reportTable">
            <thead>
                <tr>
                    <th>PURCHASE REFERENCE</th>
                    <th>MEMBER</th>
                    <th>ASP</th>
                    <th>DATE</th>
                    <th>BILL AMOUNT</th>
                    <th>DISCOUNT</th>
                    <th>STATUS</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reports as $report): ?>
                <tr class="report-row"
                    data-member="<?= h(strtolower($report['member'])) ?>"
                    data-asp="<?= h(strtolower($report['asp'])) ?>"
                    data-date="<?= h($report['date']) ?>"
                    data-status="<?= h(strtolower($report['status'])) ?>">
                    <td><?= h($report['ref']) ?></td>
                    <td><?= h($report['member']) ?></td>
                    <td><?= h($report['asp']) ?></td>
                    <td><?= h($report['date']) ?></td>
                    <td>₹<?= number_format($report['bill'], 2) ?></td>
                    <td>₹<?= number_format($report['discount'], 2) ?></td>
                    <td><span class="status <?= strtolower(h($report['status'])) ?>"><?= h($report['status']) ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<p class="footer">Aapla Sarthi · Discount Management System · Team D</p>

</main>
</div>

<script>

const reportType = document.getElementById('reportType');
const reportSearch = document.getElementById('reportSearch');
const dateFilter = document.getElementById('dateFilter');
const reportStatus = document.getElementById('reportStatus');
const reportBody = document.querySelector('#reportTable tbody');

const reportRows = [...document.querySelectorAll('.report-row')];

function filterReports() {
    const type = reportType.value;
    const search = reportSearch.value.toLowerCase().trim();
    const date = dateFilter.value;
    const status = reportStatus.value;

    const visibleRows = reportRows.filter(row => {
        const text = row.textContent.toLowerCase();

        return text.includes(search) &&
            (!date || row.dataset.date === date) &&
            (status === 'all' || row.dataset.status === status);
    });

    const groupKeys = {
        member: 'member',
        asp: 'asp',
        date: 'date'
    };

    const groupLabels = {
        member: 'Member',
        asp: 'ASP',
        date: 'Date'
    };

    const key = groupKeys[type];

    visibleRows.sort((a, b) => {
        if (!key) return 0;
        return a.dataset[key].localeCompare(b.dataset[key]);
    });

    reportBody.innerHTML = '';

    if (visibleRows.length === 0) {
        const emptyRow = document.createElement('tr');
        const cell = document.createElement('td');

        cell.colSpan = 7;
        cell.textContent = 'No matching report records found.';
        cell.style.textAlign = 'center';

        emptyRow.appendChild(cell);
        reportBody.appendChild(emptyRow);
        return;
    }

    let previousGroup = '';

    visibleRows.forEach(row => {
        if (key) {
            const currentGroup = row.dataset[key];

            if (currentGroup !== previousGroup) {
                const groupRow = document.createElement('tr');
                const groupCell = document.createElement('td');

                groupCell.colSpan = 7;
                groupCell.textContent =
                    groupLabels[type] + ': ' + currentGroup;

                groupCell.style.background = '#eaf1fc';
                groupCell.style.color = '#0A3D8F';
                groupCell.style.fontWeight = '800';

                groupRow.appendChild(groupCell);
                reportBody.appendChild(groupRow);

                previousGroup = currentGroup;
            }
        }

        reportBody.appendChild(row);
    });
}

reportType.addEventListener('change', filterReports);
reportSearch.addEventListener('input', filterReports);
dateFilter.addEventListener('change', filterReports);
reportStatus.addEventListener('change', filterReports);

document.getElementById('exportCsv').addEventListener('click', function () {
    const rows = [
        ...document.querySelectorAll('#reportTable thead tr'),
        ...document.querySelectorAll('#reportTable tbody tr.report-row')
    ].filter(row => row.style.display !== 'none');

    const csv = rows.map(row =>
        [...row.querySelectorAll('th,td')].map(cell =>
            '"' + cell.innerText.replace(/"/g, '""') + '"'
        ).join(',')
    ).join('\r\n');

    const blob = new Blob([csv], {
        type: 'text/csv;charset=utf-8;'
    });

    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = 'aapla-sarthi-reports.csv';
    link.click();

    URL.revokeObjectURL(url);
});

filterReports();

</script>

</body>
</html>
