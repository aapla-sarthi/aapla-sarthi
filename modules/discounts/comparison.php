<?php
declare(strict_types=1);

require_once __DIR__ . '/workflow/status.php';

// Illustrative comparison data only.
// These pairs are not connected to real database transactions.

$comparisons = [
    [
        'ref' => 'PUR-001',
        'member' => 'Rahul Patil',
        'asp' => 'City Care Clinic',
        'member_entry' => [
            'bill' => 2500,
            'discount' => 250,
            'payable' => 2250,
        ],
        'asp_entry' => [
            'bill' => 2500,
            'discount' => 250,
            'payable' => 2250,
        ],
    ],
    [
        'ref' => 'PUR-002',
        'member' => 'Sneha Joshi',
        'asp' => 'Shree Medical',
        'member_entry' => [
            'bill' => 1800,
            'discount' => 180,
            'payable' => 1620,
        ],
        'asp_entry' => [
            'bill' => 1800,
            'discount' => 150,
            'payable' => 1650,
        ],
    ],
    [
        'ref' => 'PUR-003',
        'member' => 'Amit Desai',
        'asp' => 'Green Life Hospital',
        'member_entry' => [
            'bill' => 5000,
            'discount' => 500,
            'payable' => 4500,
        ],
        'asp_entry' => null,
    ],
    [
        'ref' => 'PUR-004',
        'member' => 'Priya Shah',
        'asp' => 'Sunrise Diagnostics',
        'member_entry' => null,
        'asp_entry' => [
            'bill' => 3000,
            'discount' => 300,
            'payable' => 2700,
        ],
    ],
    [
        'ref' => 'PUR-005',
        'member' => 'Neha Kulkarni',
        'asp' => 'Wellness Centre',
        'member_entry' => null,
        'asp_entry' => null,
    ],
];

function h(string|int|float|null $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(float|int $amount): string {
    return '₹' . number_format((float)$amount, 2);
}

function getSubmissionStatus(array $record): string {
    return determine_submission_status(
        $record['member_entry'] !== null,
        $record['asp_entry'] !== null
    );
}

function hasMismatch(array $record): bool {
    if (
        $record['member_entry'] === null ||
        $record['asp_entry'] === null
    ) {
        return false;
    }

    return
        $record['member_entry']['bill'] !== $record['asp_entry']['bill'] ||
        $record['member_entry']['discount'] !== $record['asp_entry']['discount'] ||
        $record['member_entry']['payable'] !== $record['asp_entry']['payable'];
}

$total = count($comparisons);

$matched = 0;
$mismatches = 0;
$pending = 0;

foreach ($comparisons as $record) {
    $submissionStatus = getSubmissionStatus($record);

    if ($submissionStatus !== 'both_submitted') {
        $pending++;
    } elseif (hasMismatch($record)) {
        $mismatches++;
    } else {
        $matched++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Member vs ASP Comparison | Aapla Sarthi</title>

<style>
:root{
    --blue:#0A3D8F;--blue-dark:#082f70;--blue-soft:#eaf1fc;
    --green:#0E9F6E;--mint:#7DE0B5;--mint-soft:#e8f8f1;
    --ink:#172b4d;--muted:#718096;--line:#e6edf5;
    --surface:#fff;--page:#f4f8fc;
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:Inter,"Segoe UI",Arial,sans-serif;background:var(--page);color:var(--ink);line-height:1.5}
.layout{display:flex;min-height:100vh}
.sidebar{width:258px;flex:0 0 258px;min-height:100vh;padding:28px 18px;color:#fff;background:linear-gradient(180deg,var(--blue) 0%,var(--blue-dark) 100%);position:relative;overflow:hidden}
.sidebar:after{content:"";position:absolute;width:220px;height:220px;border:1px solid rgba(125,224,181,.16);border-radius:50%;right:-130px;bottom:30px;box-shadow:0 0 0 28px rgba(125,224,181,.035),0 0 0 58px rgba(125,224,181,.025);pointer-events:none}
.brand{padding:3px 12px 27px;border-bottom:1px solid rgba(255,255,255,.18)}
.brand h2{font-size:21px;font-weight:850;letter-spacing:.7px}.brand h2 span{color:var(--mint)}
.brand p{margin-top:7px;color:#d4e2f6;font-size:11px;letter-spacing:.25px}
.menu-label{margin:29px 12px 12px;color:#a9c1e5;font-size:10px;font-weight:800;letter-spacing:1.5px}
.sidebar nav{display:grid;gap:7px}
.nav-link{display:flex;align-items:center;gap:10px;padding:12px 13px;color:#e3edfb;text-decoration:none;font-size:13px;font-weight:550;border:1px solid transparent;border-radius:10px;transition:background .2s,border-color .2s,transform .2s}
.nav-link:hover{background:rgba(255,255,255,.10);transform:translateX(2px)}
.nav-link.active{color:#fff;background:rgba(255,255,255,.15);border-color:rgba(125,224,181,.34);box-shadow:inset 3px 0 0 var(--mint)}
.main{flex:1;min-width:0;padding:30px 36px 28px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:23px}
.eyebrow{color:var(--green);font-size:10px;font-weight:800;letter-spacing:1.45px;text-transform:uppercase}
h1{margin-top:4px;color:var(--blue-dark);font-size:27px;line-height:1.2;font-weight:800}
.subtitle{margin-top:6px;color:var(--muted);font-size:13px}
.back{display:inline-flex;align-items:center;gap:7px;padding:10px 15px;background:#fff;border:1px solid var(--line);border-radius:9px;color:var(--blue);text-decoration:none;font-size:12px;font-weight:700;box-shadow:0 4px 14px rgba(22,54,94,.05);transition:.2s}
.back:hover{border-color:var(--mint);background:var(--mint-soft);transform:translateY(-1px)}
.notice{position:relative;overflow:hidden;margin-bottom:22px;padding:15px 18px 15px 20px;border:1px solid #cfe8fb;border-left:4px solid var(--green);border-radius:12px;background:linear-gradient(105deg,#edf5ff 0%,#effbf6 100%);color:#315777;font-size:12px;line-height:1.7}
.notice strong{color:var(--blue-dark)}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:17px;margin-bottom:24px}
.stat{position:relative;overflow:hidden;min-height:112px;padding:20px 21px;background:var(--surface);border:1px solid var(--line);border-radius:14px;box-shadow:0 5px 18px rgba(22,54,94,.045);transition:transform .2s,box-shadow .2s}
.stat:hover{transform:translateY(-3px);box-shadow:0 10px 24px rgba(22,54,94,.08)}
.stat:after{content:"";position:absolute;width:85px;height:85px;right:-27px;top:-28px;border-radius:50%;background:var(--blue-soft)}
.stat:nth-child(2):after{background:var(--mint-soft)}.stat:nth-child(3):after{background:#fff0ef}
.stat p{position:relative;z-index:1;color:var(--muted);font-size:12px;font-weight:600}
.stat h2{position:relative;z-index:1;margin-top:9px;color:var(--blue);font-size:29px;line-height:1.1;font-weight:800;font-variant-numeric:tabular-nums}
.stat.good h2{color:var(--green)}.stat.bad h2{color:#d65b62}
.panel{overflow:hidden;margin-bottom:20px;background:var(--surface);border:1px solid var(--line);border-radius:15px;box-shadow:0 6px 22px rgba(22,54,94,.045)}
.panel-header{padding:21px 23px 17px;border-bottom:1px solid var(--line);background:linear-gradient(100deg,#fff 0%,#f8fbff 100%)}
.panel-header h2{color:var(--blue-dark);font-size:17px;font-weight:800}
.panel-header p{margin-top:5px;color:var(--muted);font-size:12px}
.filters{display:flex;gap:12px;flex-wrap:wrap;padding:17px 22px;background:#fbfdff;border-bottom:1px solid var(--line)}
input,select{min-height:42px;padding:10px 13px;border:1px solid #dce6f1;border-radius:9px;background:#fff;color:var(--ink);font:inherit;font-size:12px;outline:none;transition:border-color .2s,box-shadow .2s}
input{flex:1;min-width:220px}select{min-width:155px;cursor:pointer}
input:focus,select:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(14,159,110,.10)}
.compare-card{padding:22px 23px;border-top:1px solid var(--line);transition:background .2s}
.compare-card:first-child{border-top:0}.compare-card:hover{background:#fcfdff}
.compare-title{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:16px}
.compare-title h3{color:var(--blue-dark);font-size:14px;font-weight:800;letter-spacing:.2px}
.result{display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border-radius:30px;font-size:10px;font-weight:800;letter-spacing:.35px}
.match{background:var(--mint-soft);color:#08794f;border:1px solid #c9efdd}
.mismatch{background:#fff0ef;color:#c44950;border:1px solid #f8d7d6}
.pending{background:#fff8e8;color:#9a6815;border:1px solid #f3dfad}
.awaiting{color:#b07818!important;font-weight:700!important}
.pending-note{margin-top:15px;padding:13px 15px;border:1px solid #f3dfad;border-left:3px solid #e6a23c;border-radius:9px;background:#fff9ed;color:#8e621d;font-size:12px;line-height:1.8}
.columns{display:grid;grid-template-columns:1fr 1fr;gap:15px}
.entry{padding:17px;border:1px solid var(--line);border-radius:11px;background:#fbfdff}
.entry:first-child{border-top:3px solid var(--blue)}.entry:last-child{border-top:3px solid var(--green)}
.entry h4{margin-bottom:13px;color:var(--blue);font-size:13px;font-weight:800}
.entry:last-child h4{color:var(--green)}
.entry p{display:flex;justify-content:space-between;gap:10px;margin:10px 0;color:var(--muted);font-size:12px}
.entry strong{color:var(--ink);text-align:right;font-weight:700;font-variant-numeric:tabular-nums}
.difference{margin-top:15px;padding:13px 15px;border:1px solid #f5e2bd;border-left:3px solid #e6a23c;border-radius:9px;background:#fff9ed;color:#8e621d;font-size:12px;line-height:1.8}
.no-difference{margin-top:15px;padding:13px 15px;border:1px solid #cceedd;border-left:3px solid var(--green);border-radius:9px;background:#effaf4;color:#14784f;font-size:12px}
.empty{text-align:center;padding:28px;color:var(--muted);font-size:13px}
@media(max-width:900px){.main{padding:24px 20px}.stats{gap:12px}.stat{padding:17px}}
@media(max-width:650px){.layout{display:block}.sidebar{width:100%;min-height:auto;padding:17px}.brand{padding-bottom:15px}.menu-label{display:none}.sidebar nav{display:flex;overflow-x:auto;padding-top:14px}.nav-link{flex-shrink:0;white-space:nowrap}.main{padding:22px 14px}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.topbar{align-items:flex-start}.topbar h1{font-size:22px}.columns{grid-template-columns:1fr}.compare-card{padding:18px 15px}.filters{padding:15px}.filters input,.filters select{width:100%;min-width:0}}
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
        <a href="index.php" class="nav-link">▦ Dashboard</a>
        <a href="transactions.php" class="nav-link">▤ Transactions</a>
        <a href="comparison.php" class="nav-link active">⇄ Member vs ASP</a>
        <a href="discrepancies.php" class="nav-link">⚑ Discrepancies</a>
        <a href="notifications.php" class="nav-link">
            <span class="nav-icon">✉</span> Email Notifications
        </a>
        <a href="reports.php" class="nav-link">
            <span class="nav-icon">▥</span> Reports
        </a>
    </nav>
</aside>

<main class="main">

<header class="topbar">
    <div>
        <p class="eyebrow">Discount monitoring</p>
        <h1>Member vs ASP Comparison</h1>
        <p class="subtitle">Compare discount entries and identify discrepancies.</p>
    </div>
    <a href="index.php" class="back">← Dashboard</a>
</header>

<div class="notice">
    <strong>Demo Mode:</strong> All comparison records are illustrative.
    Actual Member and ASP matching will be implemented after the database
    schema and common transaction reference are finalized by Team G.
</div>

<section class="stats">
    <div class="stat">
        <p>Total Purchase Records</p>
        <h2><?= $total ?></h2>
    </div>

    <div class="stat good">
        <p>Matching Records</p>
        <h2><?= $matched ?></h2>
    </div>

    <div class="stat bad">
        <p>Records with Differences</p>
        <h2><?= $mismatches ?></h2>
    </div>

    <div class="stat">
        <p>Awaiting Submission</p>
        <h2><?= $pending ?></h2>
    </div>
</section>

<section class="panel">
    <div class="panel-header">
        <h2>Comparison Records</h2>
        <p>Review the values submitted in each illustrative entry.</p>
    </div>

    <div class="filters">
        <input type="search" id="search" placeholder="Search Member, ASP or reference ID...">
        <select id="filter">
            <option value="">All Records</option>
            <option value="match">Matching</option>
            <option value="mismatch">Discrepancies</option>
            <option value="pending">Pending Submissions</option>
        </select>
    </div>

    <div id="comparisonList">
    <?php foreach ($comparisons as $record): ?>
        <?php
        $submissionStatus = getSubmissionStatus($record);

        // Determine the missing party separately for each purchase.
        $missingParty = missing_submission(
            $record['member_entry'] !== null,
            $record['asp_entry'] !== null
        );

        $bothSubmitted = $submissionStatus === 'both_submitted';
        $different = $bothSubmitted && hasMismatch($record);

        if (!$bothSubmitted) {
            $status = 'pending';
            $statusLabel = 'SUBMISSION PENDING';
        } elseif ($different) {
            $status = 'mismatch';
            $statusLabel = 'DIFFERENCE FOUND';
        } else {
            $status = 'match';
            $statusLabel = 'VALUES MATCH';
        }
        ?>

        <article class="compare-card"
            data-status="<?= h($status) ?>"
            data-search="<?= h(strtolower($record['ref'].' '.$record['member'].' '.$record['asp'])) ?>">

            <div class="compare-title">
                <h3><?= h($record['ref']) ?></h3>
                <span class="result <?= h($status) ?>">
                    <?= h($statusLabel) ?>
                </span>
            </div>

            <div class="columns">

                <div class="entry">
                    <h4>Member Entry</h4>
                    <p>Name <strong><?= h($record['member']) ?></strong></p>

                    <?php if ($record['member_entry'] !== null): ?>
                        <p>Bill Amount <strong><?= h(money($record['member_entry']['bill'])) ?></strong></p>
                        <p>Discount <strong><?= h(money($record['member_entry']['discount'])) ?></strong></p>
                        <p>Payable <strong><?= h(money($record['member_entry']['payable'])) ?></strong></p>
                        <p>Submission Status <strong>Submitted</strong></p>
                    <?php else: ?>
                        <p class="awaiting">Awaiting Member submission</p>
                    <?php endif; ?>
                </div>

                <div class="entry">
                    <h4>ASP Entry</h4>
                    <p>Name <strong><?= h($record['asp']) ?></strong></p>

                    <?php if ($record['asp_entry'] !== null): ?>
                        <p>Bill Amount <strong><?= h(money($record['asp_entry']['bill'])) ?></strong></p>
                        <p>Discount <strong><?= h(money($record['asp_entry']['discount'])) ?></strong></p>
                        <p>Payable <strong><?= h(money($record['asp_entry']['payable'])) ?></strong></p>
                        <p>Submission Status <strong>Submitted</strong></p>
                    <?php else: ?>
                        <p class="awaiting">Awaiting ASP submission</p>
                    <?php endif; ?>
                </div>

            </div>

            <?php if (!$bothSubmitted): ?>
                <div class="pending-note">
                    <strong>Pending:</strong>

                    <?php if ($missingParty === 'ASP'): ?>
                        Waiting for the ASP to submit its purchase details.
                    <?php elseif ($missingParty === 'member'): ?>
                        Waiting for the Member to submit their purchase details.
                    <?php else: ?>
                        Neither party has submitted their purchase details.
                    <?php endif; ?>
                </div>

            <?php elseif ($different): ?>
                <div class="difference">
                    <strong>Discrepancy details:</strong>

                    <?php if ($record['member_entry']['bill'] !== $record['asp_entry']['bill']): ?>
                        <br>• Bill amount difference:
                        <?= h(money(abs($record['member_entry']['bill'] - $record['asp_entry']['bill']))) ?>
                    <?php endif; ?>

                    <?php if ($record['member_entry']['discount'] !== $record['asp_entry']['discount']): ?>
                        <br>• Discount difference:
                        <?= h(money(abs($record['member_entry']['discount'] - $record['asp_entry']['discount']))) ?>
                    <?php endif; ?>

                    <?php if ($record['member_entry']['payable'] !== $record['asp_entry']['payable']): ?>
                        <br>• Payable amount difference:
                        <?= h(money(abs($record['member_entry']['payable'] - $record['asp_entry']['payable']))) ?>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <div class="no-difference">
                    ✓ All three financial values match in this sample pair.
                </div>
            <?php endif; ?>

        </article>
    <?php endforeach; ?>
    </div>

    <div id="empty" class="empty" hidden>No matching comparison records found.</div>
</section>

</main>
</div>

<script>
const searchBox = document.getElementById('search');
const filterBox = document.getElementById('filter');
const cards = [...document.querySelectorAll('.compare-card')];
const empty = document.getElementById('empty');

function filterRecords() {
    const query = searchBox.value.toLowerCase().trim();
    const filter = filterBox.value;
    let visible = 0;

    cards.forEach(card => {
        const matchesSearch = card.dataset.search.includes(query);
        const matchesStatus = !filter || card.dataset.status === filter;
        const show = matchesSearch && matchesStatus;

        card.hidden = !show;
        if (show) visible++;
    });

    empty.hidden = visible !== 0;
}

searchBox.addEventListener('input', filterRecords);
filterBox.addEventListener('change', filterRecords);
</script>

</body>
</html>
