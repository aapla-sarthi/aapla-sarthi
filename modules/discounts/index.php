<?php
declare(strict_types=1);

// Central database connection and Admin access control.
require_once __DIR__ . '/../admin/includes/bootstrap.php';
require_once __DIR__ . '/../admin/includes/discounts_lib.php';

$me = require_admin();

// Actual submission statistics.
$counts = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'pending'), 0) AS pending,
        COALESCE(SUM(status = 'verified'), 0) AS verified,
        COALESCE(SUM(status = 'rejected'), 0) AS rejected
    FROM discount_transactions
")->fetch(PDO::FETCH_ASSOC);

$stats = [
    ['label' => 'Total Submissions', 'value' => (int) $counts['total'], 'icon' => '▤', 'color' => 'blue'],
    ['label' => 'Pending Review', 'value' => (int) $counts['pending'], 'icon' => '◷', 'color' => 'orange'],
    ['label' => 'Verified', 'value' => (int) $counts['verified'], 'icon' => '✓', 'color' => 'green'],
    ['label' => 'Rejected', 'value' => (int) $counts['rejected'], 'icon' => '×', 'color' => 'red'],
];

// Load recent purchases using the shared Admin query.
$recentQuery = $pdo->query(
    'SELECT d.* FROM ' . DISCOUNT_PURCHASES_SQL .
    ' ORDER BY d.created_at DESC, d.purchase_id DESC LIMIT 10'
);

$transactions = [];

foreach ($recentQuery->fetchAll(PDO::FETCH_ASSOC) as $purchase) {

    if (!empty($purchase['me_id'])) {
        $transactions[] = [
            'ref' => $purchase['purchase_reference'],
            'person' => $purchase['full_name'] ?: 'Member',
            'type' => 'Member',
            'bill' => (float) $purchase['me_bill'],
            'discount' => (float) $purchase['me_disc'],
            'status' => ucfirst($purchase['me_status']),
        ];
    }

    if (!empty($purchase['ae_id'])) {
        $transactions[] = [
            'ref' => $purchase['purchase_reference'],
            'person' => $purchase['business_name'] ?: 'ASP',
            'type' => 'ASP',
            'bill' => (float) $purchase['ae_bill'],
            'discount' => (float) $purchase['ae_disc'],
            'status' => ucfirst($purchase['ae_status']),
        ];
    }
}

// Show at most five recent submissions.
$transactions = array_slice($transactions, 0, 5);

function h(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(float|int $amount): string
{
    return '₹' . number_format((float) $amount, 2);
}
$basePath = '../../';
$pageTitle = 'Discount Management | Aapla Sarthi';
$activeNav = '';

require_once __DIR__ . '/../../includes/header.php';
?>

    <style>
        .layout {
            --blue: #0A3D8F;
            --blue-dark: #082f70;
            --blue-soft: #eaf1fc;
            --green: #0E9F6E;
            --mint: #7DE0B5;
            --mint-soft: #e8f8f1;
            --ink: #172b4d;
            --muted: #718096;
            --line: #e6edf5;
            --surface: #ffffff;
            --page: #f4f8fc;
        }

     .layout,
.layout * {
    box-sizing: border-box;
}

        .layout {
    display: flex;
    min-height: 100vh;
    font-family: Inter, "Segoe UI", Arial, sans-serif;
    background: var(--page);
    color: var(--ink);
    line-height: 1.5;
}

        .sidebar {
            width: 258px;
            flex: 0 0 258px;
            min-height: 100vh;
            padding: 28px 18px;
            color: #fff;
            background: linear-gradient(180deg, var(--blue) 0%, var(--blue-dark) 100%);
            position: relative;
            overflow: hidden;
        }
        .sidebar::after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            border: 1px solid rgba(125,224,181,.16);
            border-radius: 50%;
            right: -130px;
            bottom: 30px;
            box-shadow: 0 0 0 28px rgba(125,224,181,.035), 0 0 0 58px rgba(125,224,181,.025);
            pointer-events: none;
        }
        .discount-brand { padding: 3px 12px 27px; border-bottom: 1px solid rgba(255,255,255,.18); }
.discount-brand h2 { font-size: 21px; font-weight: 850; letter-spacing: .7px; }
.discount-brand h2 span { color: var(--mint); }
.discount-brand p { margin-top: 7px; color: #d4e2f6; font-size: 11px; letter-spacing: .25px; }
        .menu-label {
            margin: 29px 12px 12px;
            color: #a9c1e5;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.5px;
        }
        .sidebar nav { display: grid; gap: 7px; }
        .discount-nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 13px;
            color: #e3edfb;
            text-decoration: none;
            font-size: 13px;
            font-weight: 550;
            border: 1px solid transparent;
            border-radius: 10px;
            transition: background .2s, border-color .2s, transform .2s;
        }
        .discount-nav-link:hover { background: rgba(255,255,255,.10); transform: translateX(2px); }
       .discount-nav-link.active{
            color: #fff;
            background: rgba(255,255,255,.15);
            border-color: rgba(125,224,181,.34);
            box-shadow: inset 3px 0 0 var(--mint);
        }
        .nav-icon { width: 21px; text-align: center; color: var(--mint); font-size: 17px; }
        .sidebar-note {
            position: relative;
            z-index: 1;
            margin: 42px 3px 0;
            padding: 15px;
            background: rgba(255,255,255,.09);
            border: 1px solid rgba(255,255,255,.13);
            border-radius: 12px;
            color: #dce9fa;
            font-size: 11px;
            line-height: 1.75;
        }
        .sidebar-note strong { color: var(--mint); font-size: 12px; }

        .main { flex: 1; min-width: 0; padding: 30px 36px 24px; }
        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 24px;
        }
        .eyebrow { color: var(--green); font-size: 10px; font-weight: 800; letter-spacing: 1.45px; text-transform: uppercase; }
        .topbar h1 { margin-top: 4px; color: var(--blue-dark); font-size: 27px; line-height: 1.2; font-weight: 800; }
        .topbar p { margin-top: 6px; color: var(--muted); font-size: 13px; }
        .user-profile {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 13px 8px 8px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 30px;
            box-shadow: 0 4px 14px rgba(22,54,94,.05);
            color: var(--ink);
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }
        .avatar {
            width: 35px; height: 35px; display: grid; place-items: center;
            border-radius: 50%; background: var(--mint-soft); color: var(--green); font-weight: 800;
        }
        .welcome-strip {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 22px;
            padding: 20px 23px;
            color: #fff;
            background: linear-gradient(110deg, var(--blue) 0%, #1455a5 72%, #0e8c70 140%);
            border-radius: 15px;
            box-shadow: 0 9px 22px rgba(10,61,143,.13);
            position: relative;
            overflow: hidden;
        }
        .welcome-strip::after {
            content: ""; position: absolute; width: 180px; height: 180px; right: 8%; top: -115px;
            border: 1px solid rgba(125,224,181,.4); border-radius: 50%;
            box-shadow: 0 0 0 24px rgba(125,224,181,.07), 0 0 0 49px rgba(125,224,181,.045);
        }
        .welcome-strip h2 { position: relative; z-index: 1; font-size: 17px; font-weight: 750; }
        .welcome-strip p { position: relative; z-index: 1; margin-top: 5px; color: #dceafb; font-size: 12px; }
        .welcome-mark { position: relative; z-index: 1; color: var(--mint); font-size: 27px; font-weight: 800; padding-right: 8px; }

        .sample-notice {
            margin-bottom: 22px;
            padding: 12px 15px;
            border: 1px solid #c9ecdc;
            border-left: 4px solid var(--green);
            border-radius: 9px;
            background: #effaf5;
            color: #286b52;
            font-size: 11px;
            line-height: 1.6;
        }
        .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 25px; }
        .stat-card {
            position: relative;
            min-width: 0;
            padding: 19px 19px 17px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 13px;
            box-shadow: 0 4px 14px rgba(22,54,94,.035);
            transition: transform .2s, box-shadow .2s;
        }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 9px 22px rgba(22,54,94,.08); }
        .stat-card::before { content: ""; position: absolute; top: 0; left: 18px; right: 18px; height: 3px; border-radius: 0 0 5px 5px; background: var(--blue); }
        .stat-card.orange::before { background: #e6a23c; }
        .stat-card.green::before { background: var(--green); }
        .stat-card.red::before { background: #dc6670; }
        .stat-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
        .stat-label { color: var(--muted); font-size: 11px; font-weight: 650; }
        .stat-icon { width: 37px; height: 37px; display: grid; place-items: center; border-radius: 11px; background: var(--blue-soft); color: var(--blue); font-size: 18px; font-weight: 800; }
        .orange .stat-icon { background: #fff5e5; color: #c48625; }
        .green .stat-icon { background: var(--mint-soft); color: var(--green); }
        .red .stat-icon { background: #fff0f0; color: #d45b65; }
        .stat-value { margin-top: 12px; color: var(--blue-dark); font-size: 29px; line-height: 1.2; font-weight: 800; letter-spacing: -.5px; }
        .stat-caption { margin-top: 5px; color: #9aa8b8; font-size: 10px; }

        .panel { overflow: hidden; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; box-shadow: 0 4px 16px rgba(22,54,94,.04); }
        .panel-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 19px 22px; border-bottom: 1px solid var(--line); }
        .panel-header h2 { color: var(--blue-dark); font-size: 15px; font-weight: 800; }
        .panel-header p { margin-top: 4px; color: var(--muted); font-size: 11px; }
        .view-all { padding: 8px 12px; color: var(--blue); background: var(--blue-soft); border-radius: 7px; text-decoration: none; font-size: 11px; font-weight: 750; white-space: nowrap; transition: .2s; }
        .view-all:hover { color: #fff; background: var(--green); }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; min-width: 720px; border-collapse: collapse; }
        th { padding: 13px 18px; color: #73849a; background: #f7faff; text-align: left; font-size: 9px; font-weight: 800; letter-spacing: .75px; }
        td { padding: 15px 18px; border-top: 1px solid #edf2f8; color: #64748b; font-size: 11px; }
        tbody tr { transition: background .15s; }
        tbody tr:hover { background: #f8fbff; }
        td:first-child { color: var(--blue); font-weight: 750; }
        .person-name { color: var(--ink); font-weight: 700; }
        .status { display: inline-block; padding: 5px 10px; border-radius: 20px; font-size: 9px; font-weight: 800; letter-spacing: .2px; }
        .pending { color: #a96b13; background: #fff4df; }
        .verified { color: #087b55; background: #e4f7ee; }
        .rejected { color: #bd4853; background: #ffeded; }
        .footer-note { margin-top: 22px; color: #9aa8b8; text-align: center; font-size: 10px; }

        @media (max-width: 1100px) {
            .main { padding: 26px 24px; }
            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 700px) {
            .layout { display: block; }
            .sidebar { width: 100%; min-height: auto; padding: 17px; }
            .discount-brand { padding: 0 7px 14px; }
            .menu-label, .sidebar-note { display: none; }
            .sidebar nav { display: flex; overflow-x: auto; gap: 6px; padding-top: 13px; }
           .discount-nav-link { flex: 0 0 auto; padding: 9px 11px; font-size: 11px; }
            .main { padding: 21px 15px; }
            .topbar { align-items: flex-start; }
            .topbar h1 { font-size: 23px; }
            .user-profile { padding: 5px; }
            .user-profile > span:last-child { display: none; }
            .welcome-strip { padding: 17px; }
            .welcome-mark { display: none; }
            .stats-grid { gap: 10px; }
            .stat-card { padding: 15px; }
            .stat-value { font-size: 25px; }
            .stat-label { font-size: 10px; }
            .stat-icon { width: 32px; height: 32px; }
            .panel-header { padding: 15px; }
        }
        @media (max-width: 380px) {
            .stats-grid { grid-template-columns: 1fr; }
            .topbar h1 { font-size: 21px; }
        }
    </style>




<div class="layout">

    <aside class="sidebar">

       <div class="discount-brand">
            <h2>AAPLA <span>SARTHI</span></h2>
            <p>Discount Management System</p>
        </div>

        <p class="menu-label">MAIN MENU</p>

        <nav>
           <a href="index.php" class="discount-nav-link active">
                <span class="nav-icon">▦</span> Dashboard
            </a>

            <a href="transactions.php" class="discount-nav-link">
                <span class="nav-icon">▤</span> Transactions
            </a>

            <a href="comparison.php" class="discount-nav-link">
                <span class="nav-icon">⇄</span> Member vs ASP
            </a>

            <a href="discrepancies.php" class="discount-nav-link">
                <span class="nav-icon">⚑</span> Discrepancies
            </a>

            <a href="notifications.php" class="discount-nav-link">
    <span class="nav-icon">✉</span> Email Notifications
</a>

<a href="reports.php" class="discount-nav-link">
    <span class="nav-icon">▥</span> Reports
</a>
        </nav>

        <div class="sidebar-note">
            <strong>Team D</strong><br>
            Discount Management Module<br><br>
            Monitor submissions, compare entries and prepare discrepancies for review.
        </div>

    </aside>

   <div class="main">

        <header class="topbar">
            <div>
                <div class="eyebrow">Aapla Sarthi · Admin Panel</div>
                <h1>Dashboard</h1>
                <p>Welcome to the Discount Management System.</p>
            </div>

            <div class="user-profile">
                <div class="avatar">D</div>
                <span>Team D</span>
            </div>
        </header>

        <section class="welcome-strip">
            <div>
                <h2>Discount Management Overview</h2>
                <p>Track submissions, monitor verification and review Member vs ASP entries.</p>
            </div>
            <div class="welcome-mark" aria-hidden="true">✦</div>
        </section>

        <div class="sample-notice">
            <strong>Live Database:</strong>
            Dashboard statistics and transactions are loaded from the central database.

        </div>

        <section class="stats-grid">

            <?php foreach ($stats as $stat): ?>
                <div class="stat-card <?= h($stat['color']) ?>">
                    <div class="stat-top">
                        <span class="stat-label"><?= h($stat['label']) ?></span>
                        <span class="stat-icon"><?= h($stat['icon']) ?></span>
                    </div>

                    <div class="stat-value"><?= h($stat['value']) ?></div>
                    <div class="stat-caption">Actual submission count</div>
                </div>
            <?php endforeach; ?>

        </section>

        <section class="panel">

            <div class="panel-header">
                <div>
                    <h2>Recent Transactions</h2>
                    <p>Latest discount submissions</p>
                </div>

                <a href="transactions.php" class="view-all">
                    View All →
                </a>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>REFERENCE ID</th>
                            <th>MEMBER / ASP</th>
                            <th>ENTRY TYPE</th>
                            <th>BILL AMOUNT</th>
                            <th>DISCOUNT</th>
                            <th>STATUS</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($transactions as $transaction): ?>
                            <tr>
                                <td><?= h($transaction['ref']) ?></td>

                                <td>
                                    <span class="person-name">
                                        <?= h($transaction['person']) ?>
                                    </span>
                                </td>

                                <td><?= h($transaction['type']) ?></td>

                                <td><?= h(money($transaction['bill'])) ?></td>

                                <td><?= h(money($transaction['discount'])) ?></td>

                                <td>
                                    <span class="status <?= strtolower(h($transaction['status'])) ?>">
                                        <?= h($transaction['status']) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>

                </table>
            </div>

        </section>

        <p class="footer-note">
            Aapla Sarthi · Discount Management System · Team D
        </p>

    </div>

</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>