<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/reports_lib.php';
$me = require_admin();

/*
 * Reports and Export (brief 13-L): registrations, payments, members, vendors, distributors,
 * Authorised Service Providers, discounts, commissions and advertising performance.
 * Each report can be filtered by date and status, downloaded as CSV (opens in Excel)
 * or opened as a print view and saved as PDF from the browser's print dialog.
 * Every download and print is recorded in the activity log.
 */
const REPORT_PRINT_LIMIT = 2000;

$defs = report_definitions();
$key = isset($defs[get('report')]) ? get('report') : 'registrations';
$R = $defs[$key];
$filterKey = isset($R['filters'][get('filter')]) ? get('filter') : '';
$from = valid_ymd(get('from'));
$to = valid_ymd(get('to'));
if ($from && $to && $to < $from) {
    [$from, $to] = [$to, $from];
}

// ------------------------------------------------------------ WHERE (fixed SQL + bound dates)
$where = [];
$params = [];
if (isset($R['date_overlap'])) {
    [$startCol, $endCol] = $R['date_overlap'];
    if ($from) { $where[] = "({$endCol} IS NULL OR {$endCol} >= ?)"; $params[] = $from . ' 00:00:00'; }
    if ($to)   { $where[] = "({$startCol} IS NULL OR {$startCol} <= ?)"; $params[] = $to . ' 23:59:59'; }
} else {
    if ($from) { $where[] = "{$R['date']} >= ?"; $params[] = $from . ' 00:00:00'; }
    if ($to)   { $where[] = "{$R['date']} <= ?"; $params[] = $to . ' 23:59:59'; }
}
if ($filterKey !== '') {
    $where[] = '(' . $R['filters'][$filterKey][1] . ')';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$labels = array_keys($R['cols']);
$types = array_column($R['cols'], 1);
$select = 'SELECT ' . implode(', ', array_map(fn($c, $i) => "{$c[0]} AS c{$i}", $R['cols'], array_keys(array_values($R['cols']))));

$filterLabel = $filterKey !== '' ? ($R['filters'][$filterKey][0] ?? ucfirst($filterKey)) : 'All';
$period = ($from ? date('d M Y', strtotime($from)) : 'Start') . ' to ' . ($to ? date('d M Y', strtotime($to)) : 'today');
$describe = "{$R['label']}: {$filterLabel}, {$period}";

// ------------------------------------------------------------ CSV download (all rows)
if (get('export') === 'csv') {
    $s = $pdo->prepare("{$select} {$R['from']}{$whereSql} ORDER BY {$R['order']}");
    $s->execute($params);
    admin_audit($pdo, 'export_report', 'reports', $key, "CSV. {$describe}");
    send_csv('aapla-sarthi-' . $key . '-report-' . date('Y-m-d') . '.csv', $labels, $s);
}

// ------------------------------------------------------------ summary
$sumSql = 'SELECT ' . implode(', ', array_map(fn($v, $i) => "{$v[0]} AS s{$i}", $R['summary'], array_keys(array_values($R['summary']))));
$s = $pdo->prepare("{$sumSql} {$R['from']}{$whereSql}");
$s->execute($params);
$sumRow = array_values($s->fetch() ?: []);
$summary = [];
foreach (array_keys($R['summary']) as $i => $label) {
    $summary[$label] = report_cell($sumRow[$i] ?? 0, $R['summary'][$label][1]) ?: '0';
}
$total = (int) ($sumRow[0] ?? 0);   // first summary item is always COUNT(*)

// ------------------------------------------------------------ print / PDF view
if (get('format') === 'print') {
    $s = $pdo->prepare("{$select} {$R['from']}{$whereSql} ORDER BY {$R['order']} LIMIT " . REPORT_PRINT_LIMIT);
    $s->execute($params);
    $rows = $s->fetchAll(PDO::FETCH_NUM);
    admin_audit($pdo, 'print_report', 'reports', $key, "Print / PDF. {$describe}");
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($R['label']) ?> report · Aapla Sarthi</title>
<link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-area print-report">
  <div class="print-actions no-print">
    <button class="btn btn-primary" type="button" data-print>Print / Save as PDF</button>
    <a class="btn btn-light" href="reports.php<?= e(qs(['format' => null])) ?>">← Back to reports</a>
    <span class="hint">In the print dialog choose “Save as PDF”. Landscape fits more columns.</span>
  </div>
  <header class="print-head">
    <img src="assets/logo.jpg" alt="" width="48" height="48">
    <div>
      <h1>Aapla Sarthi — <?= e($R['label']) ?> report</h1>
      <p><?= e($filterLabel) ?> · <?= e($period) ?> · generated <?= e(date('d M Y, H:i')) ?> by <?= e($me['name']) ?></p>
    </div>
  </header>
  <p class="print-summary">
    <?php foreach ($summary as $label => $value): ?><span><b><?= e($value) ?></b> <?= e($label) ?></span><?php endforeach; ?>
  </p>
  <?php if (!empty($R['hint'])): ?><p class="hint"><?= e($R['hint']) ?></p><?php endif; ?>
  <?php if ($total > REPORT_PRINT_LIMIT): ?><p class="hint">Showing the first <?= REPORT_PRINT_LIMIT ?> of <?= $total ?> rows. Download the CSV for all rows.</p><?php endif; ?>
  <?php if (!$rows): ?>
    <p class="empty">No records for these filters.</p>
  <?php else: ?>
  <table class="print-table">
    <thead><tr><?php foreach ($labels as $l): ?><th><?= e($l) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
      <tr><?php foreach ($row as $i => $v): ?><td<?= in_array($types[$i], ['money', 'num'], true) ? ' class="num"' : '' ?>><?= e(report_cell($v, $types[$i])) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
<script src="assets/admin.js"></script>
</body>
</html>
<?php
    exit;
}

// ------------------------------------------------------------ screen
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
$s = $pdo->prepare("{$select} {$R['from']}{$whereSql} ORDER BY {$R['order']} LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}");
$s->execute($params);
$rows = $s->fetchAll(PDO::FETCH_NUM);

$pageTitle = 'Reports';
$active = 'reports';
require __DIR__ . '/includes/layout_top.php';
?>
<form class="filters" method="get">
  <div><label for="report">Report</label><select id="report" name="report" data-autosubmit>
    <?php foreach ($defs as $k => $d): ?><option value="<?= e($k) ?>" <?= $k === $key ? 'selected' : '' ?>><?= e($d['label']) ?></option><?php endforeach; ?></select></div>
  <div><label for="filter">Show</label><select id="filter" name="filter"><option value="">All</option>
    <?php foreach ($R['filters'] as $k => $f): ?><option value="<?= e($k) ?>" <?= $k === $filterKey ? 'selected' : '' ?>><?= e($f[0] ?? ucfirst($k)) ?></option><?php endforeach; ?></select></div>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e((string) $from) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e((string) $to) ?>"></div>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['report' => $key, 'export' => 'csv', 'page' => null])) ?>">Download CSV (Excel)</a>
  <a class="btn btn-light" href="<?= e(qs(['report' => $key, 'format' => 'print', 'page' => null])) ?>">Print / PDF</a>
</form>
<?php if (!empty($R['hint'])): ?><p class="hint" style="margin-top:-.5rem"><?= e($R['hint']) ?></p><?php endif; ?>
<div class="stats">
  <?php foreach ($summary as $label => $value): ?><div class="stat"><b><?= e($value) ?></b><span><?= e($label) ?></span></div><?php endforeach; ?>
</div>
<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No records for these filters.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><?php foreach ($labels as $l): ?><th><?= e($l) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
      <tr><?php foreach ($row as $i => $v): ?><td data-label="<?= e($labels[$i]) ?>"<?= in_array($types[$i], ['money', 'num'], true) ? ' class="num"' : '' ?>><?= e(report_cell($v, $types[$i])) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> rows</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
