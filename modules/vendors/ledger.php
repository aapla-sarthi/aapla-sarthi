<?php
/**
 * 12-Column Vendor Commission Ledger & CSV Export (Team F + ledger_query.php)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/ledger_query.php';

require_role(['vendor'], 'login.php');

$pdo = get_db_connection();
$vendor = get_authenticated_vendor_record($pdo);
$periodRaw = (string) ($_GET['period'] ?? 'monthly');
$period = in_array($periodRaw, ['daily', 'weekly', 'monthly', 'yearly', 'custom', 'all'], true)
    ? $periodRaw
    : 'monthly';
$startDate = trim((string) ($_GET['start_date'] ?? ''));
$endDate   = trim((string) ($_GET['end_date'] ?? ''));
$payStatus = trim((string) ($_GET['payment_status'] ?? ''));
$page      = max(1, (int) ($_GET['page'] ?? 1));

if (($_GET['export'] ?? '') === 'csv') {
    $allRows = get_vendor_ledger_paginated($pdo, 1, 100, $period, $startDate ?: null, $endDate ?: null, $payStatus ?: null);
    log_audit($pdo, 'export_vendor_ledger', 'commission_ledger', (int) $vendor['id'], 'Rows=' . count($allRows['rows']));
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="vendor-ledger-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $vendor['vendor_code']) . '-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Date', 'Transaction ID', 'Member Name', 'Member ID', 'Card Type', 'Registration Amount', 'Member Revenue', 'Commission %', 'Total Commission', 'Paid', 'Pending', 'Payment Status']);
        $safeCell = static function (mixed $val): string {
            $s = (string) ($val ?? '');
            return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
        };
        foreach ($allRows['rows'] as $r) {
            fputcsv($out, array_map($safeCell, [
                $r['ledger_date'], $r['transaction_id'], $r['member_name'], $r['member_id'],
                $r['card_type'], $r['registration_amount'], $r['member_revenue'], $r['commission_percentage'],
                $r['total_commission'], $r['commission_paid'], $r['commission_pending'], $r['payment_status'],
            ]));
        }
        fclose($out);
    }
    exit;
}

$ledger = get_vendor_ledger_paginated($pdo, $page, 20, $period, $startDate ?: null, $endDate ?: null, $payStatus ?: null);

$basePath = '../../';
$pageTitle = 'Vendor Commission Ledger | Aapla Sarthi';
$activeNav = '';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:28px 0;background:#EDF1F8;min-height:70vh;">
  <div class="container">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;">
      <div>
        <h1 style="margin:0;color:#173A8A;font-size:1.55rem;">12-Column Vendor Ledger</h1>
        <p style="margin:4px 0 0;color:#5A6478;"><?php echo e($vendor['business_name']); ?> (<strong><?php echo e($vendor['vendor_code']); ?></strong>)</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="dashboard.php" class="btn btn-outline">Dashboard</a>
        <a href="members.php" class="btn btn-outline">Members</a>
        <a href="reports.php" class="btn btn-outline">Reports</a>
        <a href="profile.php" class="btn btn-outline">Profile</a>
      </div>
    </div>

    <form method="get" action="ledger.php" style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;margin-bottom:18px;display:flex;flex-wrap:wrap;gap:12px;align-items:end;">
      <div>
        <label for="period" style="display:block;font-weight:700;font-size:.82rem;">Period</label>
        <select id="period" name="period" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
          <?php foreach (['daily' => 'Today', 'weekly' => 'This Week', 'monthly' => 'This Month', 'yearly' => 'This Year', 'all' => 'All Time', 'custom' => 'Custom'] as $pk => $pl): ?>
            <option value="<?php echo e($pk); ?>" <?php echo $period === $pk ? 'selected' : ''; ?>><?php echo e($pl); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="start_date" style="display:block;font-weight:700;font-size:.82rem;">From</label>
        <input id="start_date" name="start_date" type="date" value="<?php echo e($startDate); ?>" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;">
      </div>
      <div>
        <label for="end_date" style="display:block;font-weight:700;font-size:.82rem;">To</label>
        <input id="end_date" name="end_date" type="date" value="<?php echo e($endDate); ?>" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;">
      </div>
      <div>
        <label for="payment_status" style="display:block;font-weight:700;font-size:.82rem;">Payment Status</label>
        <select id="payment_status" name="payment_status" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
          <option value="">All</option>
          <?php foreach (['pending', 'partially_paid', 'paid', 'cancelled'] as $ps): ?>
            <option value="<?php echo e($ps); ?>" <?php echo $payStatus === $ps ? 'selected' : ''; ?>><?php echo e(ucfirst(str_replace('_', ' ', $ps))); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit" class="btn btn-primary">Filter</button>
      <a href="?period=<?php echo e(urlencode($period)); ?>&start_date=<?php echo e(urlencode($startDate)); ?>&end_date=<?php echo e(urlencode($endDate)); ?>&payment_status=<?php echo e(urlencode($payStatus)); ?>&export=csv" class="btn btn-accent">Export CSV</a>
    </form>

    <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;overflow-x:auto;">
      <?php if (!$ledger['rows']): ?>
        <p style="padding:28px;text-align:center;color:#5A6478;margin:0;">No commission ledger entries match the selected filter.</p>
      <?php else: ?>
        <table style="width:100%;border-collapse:collapse;font-size:.88rem;">
          <thead style="background:#F4F7FC;color:#173A8A;">
            <tr>
              <th style="padding:10px;text-align:left;">Date</th>
              <th style="padding:10px;text-align:left;">Transaction ID</th>
              <th style="padding:10px;text-align:left;">Member</th>
              <th style="padding:10px;text-align:left;">Member ID</th>
              <th style="padding:10px;text-align:left;">Card</th>
              <th style="padding:10px;text-align:right;">Reg Amt</th>
              <th style="padding:10px;text-align:right;">Revenue</th>
              <th style="padding:10px;text-align:right;">Rate %</th>
              <th style="padding:10px;text-align:right;">Commission</th>
              <th style="padding:10px;text-align:right;">Paid</th>
              <th style="padding:10px;text-align:right;">Pending</th>
              <th style="padding:10px;text-align:left;">Payment Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($ledger['rows'] as $row): ?>
              <tr style="border-top:1px solid #E2E8F0;">
                <td style="padding:10px;white-space:nowrap;"><?php echo e(date('d M Y', strtotime((string) $row['ledger_date']))); ?></td>
                <td style="padding:10px;"><code><?php echo e((string) ($row['transaction_id'] ?? '—')); ?></code></td>
                <td style="padding:10px;"><?php echo e((string) ($row['member_name'] ?? '—')); ?></td>
                <td style="padding:10px;"><code><?php echo e((string) ($row['member_id'] ?? '—')); ?></code></td>
                <td style="padding:10px;"><?php echo e(ucfirst((string) ($row['card_type'] ?? '—'))); ?></td>
                <td style="padding:10px;text-align:right;">₹<?php echo e(number_format((float) ($row['registration_amount'] ?? 0), 2)); ?></td>
                <td style="padding:10px;text-align:right;">₹<?php echo e(number_format((float) $row['member_revenue'], 2)); ?></td>
                <td style="padding:10px;text-align:right;"><?php echo e(number_format((float) $row['commission_percentage'], 2)); ?>%</td>
                <td style="padding:10px;text-align:right;font-weight:700;">₹<?php echo e(number_format((float) $row['total_commission'], 2)); ?></td>
                <td style="padding:10px;text-align:right;color:#0E9F6E;">₹<?php echo e(number_format((float) $row['commission_paid'], 2)); ?></td>
                <td style="padding:10px;text-align:right;color:#B45309;">₹<?php echo e(number_format((float) $row['commission_pending'], 2)); ?></td>
                <td style="padding:10px;"><?php echo e(ucfirst(str_replace('_', ' ', (string) $row['payment_status']))); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php';
