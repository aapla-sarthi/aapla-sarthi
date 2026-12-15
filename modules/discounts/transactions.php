<?php
declare(strict_types=1);

// Load the central Admin database connection and access control.
require_once __DIR__ . '/../admin/includes/bootstrap.php';
require_once __DIR__ . '/../admin/includes/discounts_lib.php';

// Only authenticated administrators can view these records.
$me = require_admin();

// Load actual discount purchase records.
$transactions = [];

$sql = 'SELECT d.*
        FROM ' . DISCOUNT_PURCHASES_SQL . '
        ORDER BY d.created_at DESC, d.purchase_id DESC';

$stmt = $pdo->query($sql);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $purchase) {

    // Member submission
    if (!empty($purchase['me_id'])) {
        $transactions[] = [
            'ref'      => $purchase['purchase_reference'],
            'person'   => $purchase['full_name'] ?: 'Member',
            'type'     => 'Member',
            'bill'     => (float) $purchase['me_bill'],
            'discount' => (float) $purchase['me_disc'],
            'status'   => ucfirst((string)($purchase['me_status'] ?? 'pending')),
        ];
    }

    // ASP submission
    if (!empty($purchase['ae_id'])) {
        $transactions[] = [
            'ref'      => $purchase['purchase_reference'],
            'person'   => $purchase['business_name'] ?: 'ASP',
            'type'     => 'ASP',
            'bill'     => (float) $purchase['ae_bill'],
            'discount' => (float) $purchase['ae_disc'],
            'status'   => ucfirst((string)($purchase['ae_status'] ?? 'pending')),
        ];
    }
}

function h(string|int|float|null $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(float|int $amount): string {
    return '₹' . number_format((float)$amount, 2);
}

$basePath = '../../';
$pageTitle = 'Discount Transactions | Aapla Sarthi';
$activeNav = '';

require_once __DIR__ . '/../../includes/header.php';
?>

<style>
.layout{
 --blue:#0A3D8F;--blue-dark:#082f70;--blue-soft:#eaf1fc;
 --green:#0E9F6E;--mint:#7DE0B5;--mint-soft:#e8f8f1;
 --ink:#172b4d;--muted:#718096;--line:#e6edf5;
 --surface:#fff;--page:#f4f8fc;
}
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
.sidebar{width:258px;flex:0 0 258px;min-height:100vh;padding:28px 18px;color:#fff;background:linear-gradient(180deg,var(--blue) 0%,var(--blue-dark) 100%);position:relative;overflow:hidden}
.sidebar:after{content:"";position:absolute;width:220px;height:220px;border:1px solid rgba(125,224,181,.16);border-radius:50%;right:-130px;bottom:30px;box-shadow:0 0 0 28px rgba(125,224,181,.035),0 0 0 58px rgba(125,224,181,.025);pointer-events:none}
.discount-brand{padding:3px 12px 27px;border-bottom:1px solid rgba(255,255,255,.18)}
	.discount-brand h2{font-size:21px;font-weight:850;letter-spacing:.7px}
	.discount-brand h2 span{color:var(--mint)}
	.discount-brand p{margin-top:7px;color:#d4e2f6;font-size:11px;letter-spacing:.25px}
.menu-label{margin:29px 12px 12px;color:#a9c1e5;font-size:10px;font-weight:800;letter-spacing:1.5px}
.sidebar nav{display:grid;gap:7px}
	.discount-nav-link{display:flex;align-items:center;gap:12px;padding:12px 13px;color:#e3edfb;text-decoration:none;font-size:13px;font-weight:550;border:1px solid transparent;border-radius:10px;transition:background .2s,border-color .2s,transform .2s}
	.discount-nav-link:hover{background:rgba(255,255,255,.10);transform:translateX(2px)}
.discount-nav-link.active{color:#fff;background:rgba(255,255,255,.15);border-color:rgba(125,224,181,.34);box-shadow:inset 3px 0 0 var(--mint)}
.nav-icon{width:21px;text-align:center;color:var(--mint);font-size:17px}
.sidebar-note{position:relative;z-index:1;margin:42px 3px 0;padding:15px;background:rgba(255,255,255,.09);border:1px solid rgba(255,255,255,.13);border-radius:12px;color:#dce9fa;font-size:11px;line-height:1.75}
.sidebar-note strong{color:var(--mint);font-size:12px}
.main{flex:1;min-width:0;padding:30px 36px 24px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:24px}
.eyebrow{color:var(--green);font-size:10px;font-weight:800;letter-spacing:1.45px;text-transform:uppercase}
.topbar h1{margin-top:4px;color:var(--blue-dark);font-size:27px;line-height:1.2;font-weight:800}
.topbar p{margin-top:6px;color:var(--muted);font-size:13px}
.back-link{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;color:var(--blue);background:#fff;border:1px solid var(--line);border-radius:9px;text-decoration:none;font-size:12px;font-weight:700;box-shadow:0 4px 14px rgba(22,54,94,.04)}
.back-link:hover{background:var(--blue-soft)}
.notice{display:flex;gap:12px;align-items:flex-start;margin-bottom:20px;padding:14px 17px;background:#eef8ff;border:1px solid #d5e9fb;border-left:4px solid var(--green);border-radius:11px;color:#42617f;font-size:12px}
.notice-icon{display:grid;place-items:center;flex:0 0 25px;width:25px;height:25px;border-radius:50%;background:var(--mint-soft);color:var(--green);font-weight:800}
.notice strong{display:block;color:var(--blue-dark);font-size:12px;margin-bottom:2px}
.panel{background:var(--surface);border:1px solid var(--line);border-radius:15px;overflow:hidden;box-shadow:0 7px 24px rgba(28,60,100,.045)}
.panel-header{display:flex;justify-content:space-between;align-items:center;gap:15px;padding:21px 23px 17px;border-bottom:1px solid var(--line)}
.panel-header h2{color:var(--blue-dark);font-size:16px;font-weight:800}
.panel-header p{margin-top:4px;color:var(--muted);font-size:11px}
.record-count{padding:6px 10px;border-radius:20px;background:var(--blue-soft);color:var(--blue);font-size:10px;font-weight:800;white-space:nowrap}
.filters{display:flex;gap:11px;padding:18px 23px;flex-wrap:wrap;background:#fbfdff;border-bottom:1px solid var(--line)}
.search-wrap{position:relative;flex:1;min-width:230px}
.search-wrap span{position:absolute;left:13px;top:9px;color:#8a9ab0;font-size:16px}
input,select{height:39px;padding:9px 12px;border:1px solid #dce5f0;border-radius:8px;font:inherit;font-size:12px;color:var(--ink);outline:none;background:#fff}
input{width:100%;padding-left:36px}
select{min-width:150px;cursor:pointer}
input:focus,select:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(14,159,110,.09)}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:850px}
th{background:#f7faff;color:#8090a6;font-size:10px;font-weight:800;letter-spacing:.65px;text-align:left;padding:14px 16px;white-space:nowrap}
td{padding:15px 16px;border-top:1px solid #edf1f6;font-size:12px;color:#5b6b82;white-space:nowrap}
tbody tr{transition:background .15s}
tbody tr:hover{background:#f8fbff}
.ref{color:var(--blue);font-weight:800}
.person{color:var(--ink);font-weight:700}
.type-pill{display:inline-block;padding:5px 9px;border-radius:6px;background:#edf3fc;color:var(--blue);font-size:10px;font-weight:800}
.type-pill.asp{background:#e9f8f1;color:#13845f}
.amount{font-variant-numeric:tabular-nums;font-weight:600;color:#43546c}
.status{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:20px;font-size:10px;font-weight:800}
.status:before{content:"";width:6px;height:6px;border-radius:50%;background:currentColor}
.pending{background:#fff5e5;color:#b7791f}
.verified{background:#e7f8ef;color:#16865b}
.rejected{background:#ffeded;color:#c64e58}
.view-btn{padding:7px 11px;background:var(--blue);color:#fff;border:0;border-radius:7px;font-size:10px;font-weight:750;cursor:pointer;transition:background .2s,transform .2s}
.view-btn:hover{background:var(--blue-dark);transform:translateY(-1px)}
.empty{text-align:center;padding:34px;color:var(--muted);font-size:12px}
.footer{text-align:center;color:#98a8ba;font-size:10px;margin-top:22px}
.modal{display:none;position:fixed;inset:0;background:rgba(8,31,68,.58);z-index:10;align-items:center;justify-content:center;padding:18px}
.modal.show{display:flex}
.modal-box{background:#fff;width:100%;max-width:490px;border-radius:16px;padding:25px;box-shadow:0 20px 60px rgba(0,0,0,.2);animation:pop .18s ease-out}
@keyframes pop{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:18px}
.modal-head h2{font-size:18px;color:var(--blue-dark)}
.close-btn{border:0;background:#edf3fa;color:#526178;width:32px;height:32px;border-radius:50%;cursor:pointer;font-size:19px}
.detail-row{display:flex;justify-content:space-between;gap:15px;padding:12px 0;border-bottom:1px solid var(--line);font-size:12px}
.detail-row span{color:var(--muted)}
.detail-row strong{text-align:right;color:var(--ink)}
.modal-note{background:var(--mint-soft);padding:12px 13px;border-radius:8px;margin-top:17px;font-size:11px;color:#187653;line-height:1.6}
@media(max-width:850px){.sidebar{width:225px;flex-basis:225px}.main{padding:26px 22px}}
@media(max-width:650px){.layout{display:block}.sidebar{width:100%;min-height:auto;padding:18px}.discount-brand{padding-bottom:15px}.menu-label{display:none}.sidebar nav{display:flex;overflow-x:auto;padding-top:14px}.discount-nav-link{flex:0 0 auto;padding:10px 12px}.sidebar-note{display:none}.main{padding:22px 14px}.topbar{align-items:flex-start}.topbar h1{font-size:23px}.panel-header{padding:18px}.filters{padding:15px}.search-wrap{flex-basis:100%}.filters select{flex:1;min-width:0}.notice{font-size:11px}}
</style>


<div class="layout">
<aside class="sidebar">
 <div class="discount-brand"><h2>AAPLA <span>SARTHI</span></h2><p>Discount Management System</p></div>
 <p class="menu-label">MAIN MENU</p>
 <nav>
  <a href="index.php" class="discount-nav-link"><span class="nav-icon">▦</span>Dashboard</a>
  <a href="transactions.php" class="discount-nav-link active"><span class="nav-icon">▤</span>Transactions</a>
  <a href="comparison.php" class="discount-nav-link"><span class="nav-icon">⇄</span>Member vs ASP</a>
  <a href="discrepancies.php" class="discount-nav-link"><span class="nav-icon">⚑</span>Discrepancies</a>
<a href="notifications.php" class="discount-nav-link">
    <span class="nav-icon">✉</span> Email Notifications
</a>

<a href="reports.php" class="discount-nav-link">
    <span class="nav-icon">▥</span> Reports
</a>

</nav>
 <div class="sidebar-note"><strong>TRANSACTION MONITORING</strong><br>Review submitted discount records and compare Member and ASP entries.</div>
</aside>
<div class="main">
 <header class="topbar">
  <div><div class="eyebrow">DISCOUNT MANAGEMENT / RECORDS</div><h1>Transactions</h1><p>Monitor, search and review discount submissions.</p></div>
  <a href="index.php" class="back-link">← <span>Dashboard</span></a>
 </header>

 <div class="notice">
    <div>
        <strong>Submission Tracking</strong>
        Purchase and submission details are loaded from the central database.
    </div>
</div>
 <section class="panel">
  <div class="panel-header"><div><h2>All Discount Transactions</h2><p>Search by reference or name, then narrow the list by status or entry type.</p></div><span class="record-count" id="recordCount"><?= count($transactions) ?> RECORDS</span></div>
  <div class="filters">
   <div class="search-wrap"><span>⌕</span><input type="search" id="search" placeholder="Search reference ID or Member / ASP name..." aria-label="Search transactions"></div>
   <select id="statusFilter" aria-label="Filter by status">
<option value="">All Statuses</option>
<option value="Pending">Pending</option>
<option value="Verified">Verified</option>
<option value="Rejected">Rejected</option>
</select>
   <select id="typeFilter" aria-label="Filter by entry type"><option value="">All Entry Types</option><option value="Member">Member</option><option value="ASP">ASP</option></select>
  </div>
  <div class="table-wrap">
   <table>
    <thead><tr><th>REFERENCE ID</th><th>MEMBER / ASP</th><th>ENTRY TYPE</th><th>BILL AMOUNT</th><th>DISCOUNT</th><th>PAYABLE</th><th>STATUS</th><th>ACTION</th></tr></thead>
    <tbody id="transactionRows">
    <?php foreach ($transactions as $t): ?>
     <tr data-status="<?= h($t['status']) ?>" data-type="<?= h($t['type']) ?>">
      <td class="ref"><?= h($t['ref']) ?></td><td class="person"><?= h($t['person']) ?></td>
      <td><span class="type-pill <?= strtolower(h($t['type'])) ?>"><?= h($t['type']) ?></span></td>
      <td class="amount"><?= h(money($t['bill'])) ?></td><td class="amount"><?= h(money($t['discount'])) ?></td><td class="amount"><?= h(money($t['bill']-$t['discount'])) ?></td>
      <td><span class="status <?= strtolower(h($t['status'])) ?>"><?= h($t['status']) ?></span></td>
      <td><button type="button" class="view-btn" data-ref="<?= h($t['ref']) ?>" data-person="<?= h($t['person']) ?>" data-type="<?= h($t['type']) ?>" data-bill="<?= h(money($t['bill'])) ?>" data-discount="<?= h(money($t['discount'])) ?>" data-payable="<?= h(money($t['bill']-$t['discount'])) ?>" data-status="<?= h($t['status']) ?>">View Details</button></td>
     </tr>
    <?php endforeach; ?>
    </tbody>
   </table>
   <div id="emptyMessage" class="empty" hidden>No matching transactions found. Try changing your search or filters.</div>
  </div>
 </section>
 <p class="footer">Aapla Sarthi · Discount Management System · Team D</p>
</div>
</div>
<div class="modal" id="detailsModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
 <div class="modal-box">
  <div class="modal-head"><h2 id="modalTitle">Transaction Details</h2><button type="button" class="close-btn" id="closeModal" aria-label="Close">×</button></div>
  <div class="detail-row"><span>Reference ID</span><strong id="dRef"></strong></div>
  <div class="detail-row"><span>Member / ASP</span><strong id="dPerson"></strong></div>
  <div class="detail-row"><span>Entry Type</span><strong id="dType"></strong></div>
  <div class="detail-row"><span>Bill Amount</span><strong id="dBill"></strong></div>
  <div class="detail-row"><span>Discount Amount</span><strong id="dDiscount"></strong></div>
  <div class="detail-row"><span>Payable Amount</span><strong id="dPayable"></strong></div>
  <div class="detail-row"><span>Status</span><strong id="dStatus"></strong></div>
  <div class="modal-note">Demo record only. This view is read-only and does not verify, reject or modify the transaction.</div>
 </div>
</div>
<script>
const search = document.getElementById('search');
const statusFilter = document.getElementById('statusFilter');
const typeFilter = document.getElementById('typeFilter');
const rows = [...document.querySelectorAll('#transactionRows tr')];
const emptyMessage = document.getElementById('emptyMessage');
const recordCount = document.getElementById('recordCount');

function filterTransactions() {
 const query = search.value.toLowerCase().trim();
 const status = statusFilter.value;
 const type = typeFilter.value;
 let visible = 0;
 rows.forEach(row => {
  const matchesSearch = row.textContent.toLowerCase().includes(query);
  const matchesStatus = !status || row.dataset.status === status;
  const matchesType = !type || row.dataset.type === type;
  const show = matchesSearch && matchesStatus && matchesType;
  row.hidden = !show;
  if (show) visible++;
 });
 emptyMessage.hidden = visible !== 0;
 recordCount.textContent = visible + (visible === 1 ? ' RECORD' : ' RECORDS');
}
search.addEventListener('input', filterTransactions);
statusFilter.addEventListener('change', filterTransactions);
typeFilter.addEventListener('change', filterTransactions);

const modal = document.getElementById('detailsModal');
const closeButton = document.getElementById('closeModal');
document.querySelectorAll('.view-btn').forEach(button => {
 button.addEventListener('click', () => {
  document.getElementById('dRef').textContent = button.dataset.ref;
  document.getElementById('dPerson').textContent = button.dataset.person;
  document.getElementById('dType').textContent = button.dataset.type;
  document.getElementById('dBill').textContent = button.dataset.bill;
  document.getElementById('dDiscount').textContent = button.dataset.discount;
  document.getElementById('dPayable').textContent = button.dataset.payable;
  document.getElementById('dStatus').textContent = button.dataset.status;
  modal.classList.add('show');
  closeButton.focus();
 });
});
function closeModal(){modal.classList.remove('show');}
closeButton.addEventListener('click', closeModal);
modal.addEventListener('click', event => {if(event.target === modal) closeModal();});
document.addEventListener('keydown', event => {if(event.key === 'Escape') closeModal();});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
