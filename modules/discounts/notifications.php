<?php
declare(strict_types=1);

// Illustrative sample notification records.
// No real emails are sent or database records changed.

$notifications = [
    [
        'ref' => 'PUR-002',
        'member' => 'Sneha Joshi',
        'asp' => 'Shree Medical',
        'missing' => 'ASP',
        'status' => 'Pending',
        'last_sent' => 'Not sent'
    ],
    [
        'ref' => 'PUR-003',
        'member' => 'Amit Desai',
        'asp' => 'Green Life Hospital',
        'missing' => 'ASP',
        'status' => 'Sent',
        'last_sent' => '14 Dec 2026'
    ],
    [
        'ref' => 'PUR-004',
        'member' => 'Priya Shah',
        'asp' => 'Sunrise Diagnostics',
        'missing' => 'Member',
        'status' => 'Pending',
        'last_sent' => 'Not sent'
    ],
];
$reminderHistory = [
    [
        'ref' => 'PUR-003',
        'recipient' => 'ASP',
        'date' => '14 Dec 2026',
        'status' => 'Sent'
    ],
    [
        'ref' => 'PUR-002',
        'recipient' => 'ASP',
        'date' => 'Not sent',
        'status' => 'Pending'
    ],
    [
        'ref' => 'PUR-004',
        'recipient' => 'Member',
        'date' => 'Not sent',
        'status' => 'Pending'
    ],
];

function h(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$total = count($notifications);
$pending = count(array_filter($notifications, fn($n) => $n['status'] === 'Pending'));
$sent = count(array_filter($notifications, fn($n) => $n['status'] === 'Sent'));
$previewData = json_encode(
    $notifications,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
);

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Email Notifications | Aapla Sarthi</title>

<style>
:root {
    --blue:#0A3D8F;
    --blue-dark:#082f70;
    --blue-soft:#eaf1fc;
    --green:#0E9F6E;
    --mint:#7DE0B5;
    --mint-soft:#e8f8f1;
    --ink:#172b4d;
    --muted:#718096;
    --line:#e6edf5;
    --surface:#fff;
    --page:#f4f8fc;
}

* {margin:0;padding:0;box-sizing:border-box;}

body {
    font-family:Inter,"Segoe UI",Arial,sans-serif;
    background:var(--page);
    color:var(--ink);
    line-height:1.5;
}

.layout {display:flex;min-height:100vh;}

.sidebar {
    width:258px;
    flex:0 0 258px;
    min-height:100vh;
    padding:28px 18px;
    color:#fff;
    background:linear-gradient(180deg,var(--blue),var(--blue-dark));
}

.brand {
    padding:3px 12px 27px;
    border-bottom:1px solid rgba(255,255,255,.18);
}

.brand h2 {font-size:21px;font-weight:850;letter-spacing:.7px;}
.brand h2 span {color:var(--mint);}
.brand p {margin-top:7px;color:#d4e2f6;font-size:11px;}

.menu-label {
    margin:29px 12px 12px;
    color:#a9c1e5;
    font-size:10px;
    font-weight:800;
    letter-spacing:1.5px;
}

.sidebar nav {display:grid;gap:7px;}

.nav-link {
    display:flex;
    align-items:center;
    gap:12px;
    padding:12px 13px;
    color:#e3edfb;
    text-decoration:none;
    font-size:13px;
    border:1px solid transparent;
    border-radius:10px;
}

.nav-link:hover {background:rgba(255,255,255,.10);}

.nav-link.active {
    color:#fff;
    background:rgba(255,255,255,.15);
    border-color:rgba(125,224,181,.34);
    box-shadow:inset 3px 0 0 var(--mint);
}

.nav-icon {width:21px;text-align:center;color:var(--mint);font-size:17px;}

.sidebar-note {
    margin:42px 3px 0;
    padding:15px;
    background:rgba(255,255,255,.09);
    border:1px solid rgba(255,255,255,.13);
    border-radius:12px;
    color:#dce9fa;
    font-size:11px;
    line-height:1.75;
}

.sidebar-note strong {color:var(--mint);font-size:12px;}

.main {flex:1;min-width:0;padding:30px 36px 24px;}

.topbar {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:18px;
    margin-bottom:24px;
}

.eyebrow {
    color:var(--green);
    font-size:10px;
    font-weight:800;
    letter-spacing:1.45px;
    text-transform:uppercase;
}

.topbar h1 {
    margin-top:4px;
    color:var(--blue-dark);
    font-size:27px;
    font-weight:800;
}

.topbar p {margin-top:6px;color:var(--muted);font-size:13px;}

.user-profile {
    display:flex;
    align-items:center;
    gap:10px;
    padding:8px 13px 8px 8px;
    background:var(--surface);
    border:1px solid var(--line);
    border-radius:30px;
    font-size:12px;
    font-weight:700;
}

.avatar {
    width:35px;height:35px;
    display:grid;place-items:center;
    border-radius:50%;
    background:var(--mint-soft);
    color:var(--green);
    font-weight:800;
}

.welcome-strip {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:20px;
    margin-bottom:22px;
    padding:20px 23px;
    color:#fff;
    background:linear-gradient(110deg,var(--blue),#1455a5 72%,#0e8c70 140%);
    border-radius:15px;
    box-shadow:0 9px 22px rgba(10,61,143,.13);
}

.welcome-strip h2 {font-size:17px;font-weight:750;}
.welcome-strip p {margin-top:5px;color:#dceafb;font-size:12px;}
.welcome-mark {color:var(--mint);font-size:27px;font-weight:800;}

.sample-notice {
    margin-bottom:22px;
    padding:12px 15px;
    border:1px solid #c9ecdc;
    border-left:4px solid var(--green);
    border-radius:9px;
    background:#effaf5;
    color:#286b52;
    font-size:11px;
    line-height:1.6;
}

.stats-grid {
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:16px;
    margin-bottom:25px;
}

.stat-card {
    padding:19px;
    background:var(--surface);
    border:1px solid var(--line);
    border-radius:13px;
    box-shadow:0 4px 14px rgba(22,54,94,.035);
    position:relative;
}

.stat-card::before {
    content:"";
    position:absolute;
    top:0;left:18px;right:18px;
    height:3px;
    border-radius:0 0 5px 5px;
    background:var(--blue);
}

.stat-card.orange::before {background:#e6a23c;}
.stat-card.green::before {background:var(--green);}

.stat-top {display:flex;justify-content:space-between;align-items:center;gap:8px;}
.stat-label {color:var(--muted);font-size:11px;font-weight:650;}

.stat-icon {
    width:37px;height:37px;
    display:grid;place-items:center;
    border-radius:11px;
    background:var(--blue-soft);
    color:var(--blue);
    font-size:18px;
    font-weight:800;
}

.orange .stat-icon {background:#fff5e5;color:#c48625;}
.green .stat-icon {background:var(--mint-soft);color:var(--green);}

.stat-value {
    margin-top:12px;
    color:var(--blue-dark);
    font-size:29px;
    font-weight:800;
}

.stat-caption {margin-top:5px;color:#9aa8b8;font-size:10px;}

.panel {
    overflow:hidden;
    background:var(--surface);
    border:1px solid var(--line);
    border-radius:14px;
    box-shadow:0 4px 16px rgba(22,54,94,.04);
    margin-bottom:22px;
}

.panel-header {
    padding:19px 22px;
    border-bottom:1px solid var(--line);
}

.panel-header h2 {color:var(--blue-dark);font-size:15px;font-weight:800;}
.panel-header p {margin-top:4px;color:var(--muted);font-size:11px;}

.table-wrap {overflow-x:auto;}

table {width:100%;min-width:850px;border-collapse:collapse;}

th {
    padding:13px 18px;
    color:#73849a;
    background:#f7faff;
    text-align:left;
    font-size:9px;
    font-weight:800;
    letter-spacing:.75px;
}

td {
    padding:15px 18px;
    border-top:1px solid #edf2f8;
    color:#64748b;
    font-size:11px;
}

tbody tr:hover {background:#f8fbff;}
td:first-child {color:var(--blue);font-weight:750;}
.person-name {color:var(--ink);font-weight:700;}

.status {
    display:inline-block;
    padding:5px 10px;
    border-radius:20px;
    font-size:9px;
    font-weight:800;
}

.pending {color:#a96b13;background:#fff4df;}
.sent {color:#087b55;background:#e4f7ee;}

.missing {
    color:#bd4853;
    background:#ffeded;
    padding:5px 10px;
    border-radius:20px;
    font-size:9px;
    font-weight:800;
}

.preview {
    padding:20px 22px;
    color:#64748b;
    font-size:12px;
    line-height:1.8;
}

.preview h3 {color:var(--blue-dark);font-size:14px;margin-bottom:10px;}
.preview strong {color:var(--ink);}

.footer-note {margin-top:22px;color:#9aa8b8;text-align:center;font-size:10px;}

@media(max-width:1100px) {
    .main {padding:26px 24px;}
    .stats-grid {grid-template-columns:repeat(2,minmax(0,1fr));}
}

@media(max-width:700px) {
    .layout {display:block;}
    .sidebar {width:100%;min-height:auto;padding:17px;}
    .brand {padding:0 7px 14px;}
    .menu-label,.sidebar-note {display:none;}
    .sidebar nav {display:flex;overflow-x:auto;gap:6px;padding-top:13px;}
    .nav-link {flex:0 0 auto;padding:9px 11px;font-size:11px;}
    .main {padding:21px 15px;}
    .topbar h1 {font-size:23px;}
    .user-profile {padding:5px;}
    .user-profile>span:last-child {display:none;}
    .welcome-strip {padding:17px;}
    .welcome-mark {display:none;}
}

@media(max-width:380px) {
    .stats-grid {grid-template-columns:1fr;}
}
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
        <a href="index.php" class="nav-link"><span class="nav-icon">▦</span> Dashboard</a>
        <a href="transactions.php" class="nav-link"><span class="nav-icon">▤</span> Transactions</a>
        <a href="comparison.php" class="nav-link"><span class="nav-icon">⇄</span> Member vs ASP</a>
        <a href="discrepancies.php" class="nav-link"><span class="nav-icon">⚑</span> Discrepancies</a>
        <a href="notifications.php" class="nav-link active"><span class="nav-icon">✉</span> Email Notifications</a>
    <a href="reports.php" class="nav-link"><span class="nav-icon">▥</span> Reports</a>
    </nav>

    <div class="sidebar-note">
        <strong>Team D</strong><br>
        Discount Management Module<br><br>
        Monitor submissions and prepare reminders for missing entries.
    </div>
</aside>

<main class="main">

<header class="topbar">
    <div>
        <div class="eyebrow">Aapla Sarthi · Admin Panel</div>
        <h1>Email Notifications</h1>
        <p>Manage reminders for incomplete Member and ASP submissions.</p>
    </div>

    <div class="user-profile">
        <div class="avatar">D</div>
        <span>Team D</span>
    </div>
</header>

<section class="welcome-strip">
    <div>
        <h2>Reminder Management</h2>
        <p>Identify missing submissions and monitor reminder activity.</p>
    </div>
    <div class="welcome-mark" aria-hidden="true">✉</div>
</section>

<div class="sample-notice">
    <strong>Demo Mode:</strong>
    These are illustrative reminder records. Actual email delivery and reminder history
    will be enabled after workflow and database integration.
</div>

<section class="stats-grid">
    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Total Reminder Records</span>
            <span class="stat-icon">▤</span>
        </div>
        <div class="stat-value"><?= $total ?></div>
        <div class="stat-caption">Illustrative sample records</div>
    </div>

    <div class="stat-card orange">
        <div class="stat-top">
            <span class="stat-label">Pending Reminders</span>
            <span class="stat-icon">◷</span>
        </div>
        <div class="stat-value"><?= $pending ?></div>
        <div class="stat-caption">Awaiting reminder processing</div>
    </div>

    <div class="stat-card green">
        <div class="stat-top">
            <span class="stat-label">Sent Reminders</span>
            <span class="stat-icon">✓</span>
        </div>
        <div class="stat-value"><?= $sent ?></div>
        <div class="stat-caption">Illustrative sent records</div>
    </div>
</section>


<section class="panel">
    <div class="panel-header">
        <h2>Reminder Email Preview</h2>
        <p>Select a purchase to prepare its reminder email.</p>
    </div>

    <div class="preview">

        <label for="purchaseSelect"><strong>Select Purchase Reference</strong></label>

        <select id="purchaseSelect" style="display:block;width:100%;max-width:400px;padding:11px;margin:10px 0 20px;border:1px solid #e6edf5;border-radius:8px;color:#172b4d;background:#f7faff;">
            <?php foreach ($notifications as $index => $notification): ?>
                <option value="<?= $index ?>">
                    <?= h($notification['ref']) ?> — Missing: <?= h($notification['missing']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <div style="padding:15px;background:#f7faff;border:1px solid #e6edf5;border-radius:10px;margin-bottom:18px;">
            <p><strong>Recipient:</strong> <span id="recipient"></span></p>
            <p><strong>Missing submission:</strong> <span id="missingParty"></span></p>
            <p><strong>Reminder status:</strong> <span id="reminderStatus"></span></p>
            <p><strong>Last sent:</strong> <span id="lastSent"></span></p>
        </div>

        <h3 id="emailSubject"></h3>

        <div style="padding:18px;background:#fff;border:1px solid #e6edf5;border-radius:10px;">
            <p id="emailGreeting"></p>
            <p id="emailMessage" style="margin-top:12px;"></p>
            <p id="emailRequest" style="margin-top:12px;"></p>
            <p style="margin-top:18px;">
                Thank you,<br>
                <strong>Aapla Sarthi Admin Team</strong>
            </p>
        </div>

        <button type="button" id="copyEmail" style="margin-top:16px;padding:11px 18px;background:#0A3D8F;color:white;border:0;border-radius:8px;font-weight:700;cursor:pointer;">
            Copy Email
        </button>

        <span id="copyMessage" style="margin-left:10px;color:#0E9F6E;font-size:12px;" aria-live="polite"></span>

    </div>
</section>


<section class="panel">
    <div class="panel-header">
        <h2>Reminder Email Preview</h2>
        <p>Example of the email prepared for a missing submission.</p>
    </div>
    <div style="display:flex;gap:12px;flex-wrap:wrap;padding:16px 22px;">
    <input
        type="text"
        id="reminderSearch"
        placeholder="Search purchase reference or recipient..."
        style="flex:1;min-width:220px;padding:11px;border:1px solid #e6edf5;border-radius:8px;"
    >

    <select
        id="statusFilter"
        style="padding:11px;border:1px solid #e6edf5;border-radius:8px;"
    >
        <option value="all">All Statuses</option>
        <option value="pending">Pending</option>
        <option value="sent">Sent</option>
    </select>
</div>

    <div class="preview">
        <h3>Subject: Reminder – Pending Discount Submission (PUR-002)</h3>
        <p><strong>Dear ASP,</strong></p>
        <p>
            Our records indicate that your submission for purchase reference
            <strong>PUR-002</strong> is still pending.
        </p>
        <p>
            Please submit your discount details so that the Member and ASP
            entries can be compared and reviewed.
        </p>
        <p>Thank you,<br><strong>Aapla Sarthi Admin Team</strong></p>
    </div>
</section>

<section class="panel">
    <div class="panel-header">
        <h2>Reminder Records</h2>
        <p>Track pending and previously sent reminder records.</p>
    </div>

    <div style="display:flex;gap:12px;flex-wrap:wrap;padding:16px 22px;">
        <input
            type="text"
            id="reminderSearch"
            placeholder="Search purchase reference or recipient..."
            style="flex:1;min-width:220px;padding:11px;border:1px solid #e6edf5;border-radius:8px;"
        >

        <select
            id="statusFilter"
            style="padding:11px;border:1px solid #e6edf5;border-radius:8px;"
        >
            <option value="all">All Statuses</option>
            <option value="pending">Pending</option>
            <option value="sent">Sent</option>
        </select>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>PURCHASE REFERENCE</th>
                    <th>MEMBER</th>
                    <th>ASP</th>
                    <th>MISSING SUBMISSION</th>
                    <th>STATUS</th>
                    <th>LAST SENT</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($notifications as $notification): ?>
                <tr class="reminder-row"
                    data-search="<?= h($notification['ref'] . ' ' . $notification['missing'] . ' ' . $notification['member'] . ' ' . $notification['asp']) ?>"
                    data-status="<?= strtolower(h($notification['status'])) ?>">

                    <td><?= h($notification['ref']) ?></td>
                    <td><span class="person-name"><?= h($notification['member']) ?></span></td>
                    <td><span class="person-name"><?= h($notification['asp']) ?></span></td>
                    <td><span class="missing"><?= h($notification['missing']) ?></span></td>
                    <td>
                        <span class="status <?= strtolower(h($notification['status'])) ?>">
                            <?= h($notification['status']) ?>
                        </span>
                    </td>
                    <td><?= h($notification['last_sent']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>


    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>PURCHASE REFERENCE</th>
                    <th>RECIPIENT</th>
                    <th>DATE</th>
                    <th>STATUS</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($reminderHistory as $history): ?>
                <tr>
                    <td><?= h($history['ref']) ?></td>
                    <td><?= h($history['recipient']) ?></td>
                    <td><?= h($history['date']) ?></td>
                    <td>
                        <span class="status <?= strtolower(h($history['status'])) ?>">
                            <?= h($history['status']) ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<p class="footer-note">Aapla Sarthi · Discount Management System · Team D</p>

</main>
</div>

<script>

const notifications = <?= $previewData ?>;

const purchaseSelect = document.getElementById('purchaseSelect');

function updateEmailPreview() {
    const selected = notifications[Number(purchaseSelect.value)];

    const recipient = selected.missing;
    const reference = selected.ref;
    const recipientName = recipient === 'ASP' ? 'ASP' : 'Member';

    let message;
    let request;

    if (recipient === 'ASP') {
        message = 'Our records indicate that the ASP submission for purchase reference ' +
            reference + ' is still pending.';

        request = 'Please submit the ASP bill and discount details so that the Admin can compare them with the Member submission.';
    } else {
        message = 'Our records indicate that the Member submission for purchase reference ' +
            reference + ' is still pending.';

        request = 'Please submit your bill and discount details so that the Admin can compare them with the ASP submission.';
    }

    document.getElementById('recipient').textContent = recipientName;
    document.getElementById('missingParty').textContent = recipientName;
    document.getElementById('reminderStatus').textContent = selected.status;
    document.getElementById('lastSent').textContent = selected.last_sent;

    document.getElementById('emailSubject').textContent =
        'Subject: Reminder – Pending Discount Submission (' + reference + ')';

    document.getElementById('emailGreeting').textContent =
        'Dear ' + recipientName + ',';

    document.getElementById('emailMessage').textContent = message;
    document.getElementById('emailRequest').textContent = request;

    document.getElementById('copyMessage').textContent = '';
}

purchaseSelect.addEventListener('change', updateEmailPreview);

document.getElementById('copyEmail').addEventListener('click', async function () {
    const selected = notifications[Number(purchaseSelect.value)];
    const recipient = selected.missing;
    const recipientName = recipient === 'ASP' ? 'ASP' : 'Member';

    let message;
    let request;

    if (recipient === 'ASP') {
        message = 'Our records indicate that the ASP submission for purchase reference ' +
            selected.ref + ' is still pending.';

        request = 'Please submit the ASP bill and discount details so that the Admin can compare them with the Member submission.';
    } else {
        message = 'Our records indicate that the Member submission for purchase reference ' +
            selected.ref + ' is still pending.';

        request = 'Please submit your bill and discount details so that the Admin can compare them with the ASP submission.';
    }

    const emailText =
        'Subject: Reminder – Pending Discount Submission (' + selected.ref + ')\n\n' +
        'Dear ' + recipientName + ',\n\n' +
        message + '\n\n' +
        request + '\n\n' +
        'Thank you,\nAapla Sarthi Admin Team';

    try {
        await navigator.clipboard.writeText(emailText);
        document.getElementById('copyMessage').textContent = 'Email copied!';
    } catch (error) {
        document.getElementById('copyMessage').textContent =
            'Copy unavailable. Please copy the preview manually.';
    }
});

updateEmailPreview();

// Reminder search and status filters
const reminderSearch = document.getElementById('reminderSearch');
const statusFilter = document.getElementById('statusFilter');

function filterReminders() {
    const searchValue = reminderSearch.value.toLowerCase().trim();
    const selectedStatus = statusFilter.value;

    document.querySelectorAll('.reminder-row').forEach(row => {
        const searchText = row.dataset.search.toLowerCase();
        const rowStatus = row.dataset.status;

        const matchesSearch = searchText.includes(searchValue);
        const matchesStatus =
            selectedStatus === 'all' || rowStatus === selectedStatus;

        row.style.display =
            matchesSearch && matchesStatus ? '' : 'none';
    });
}

reminderSearch.addEventListener('input', filterReminders);
statusFilter.addEventListener('change', filterReminders);

</script>

</body>
</html>
