<?php
/**
 * Vendor Date-Wise Reports (Team F + ledger_query.php)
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

$summary = get_vendor_report_summary($pdo, $period, $startDate ?: null, $endDate ?: null);
$trendStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(registration_date, '%b %Y') AS month_label,
            COUNT(id) AS reg_count,
            COALESCE(SUM(amount), 0.00) AS reg_revenue
     FROM member_registrations
     WHERE vendor_id = :vendor_id
       AND status = 'successful'
       AND registration_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
     GROUP BY DATE_FORMAT(registration_date, '%Y-%m'), DATE_FORMAT(registration_date, '%b %Y')
     ORDER BY DATE_FORMAT(registration_date, '%Y-%m') DESC"
);
$trendStmt->execute([':vendor_id' => (int) $vendor['id']]);
$trend = $trendStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$basePath = '../../';
$pageTitle = 'Vendor Reports | Aapla Sarthi';
$activeNav = '';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:28px 0;background:#EDF1F8;min-height:70vh;">
  <div class="container">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;">
      <div>
        <h1 style="margin:0;color:#173A8A;font-size:1.55rem;">Vendor Date-Wise Reports</h1>
        <p style="margin:4px 0 0;color:#5A6478;"><?php echo e($vendor['business_name']); ?> (<strong><?php echo e($vendor['vendor_code']); ?></strong>)</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="dashboard.php" class="btn btn-outline">Dashboard</a>
        <a href="members.php" class="btn btn-outline">Members</a>
        <a href="ledger.php" class="btn btn-outline">Ledger</a>
        <a href="profile.php" class="btn btn-outline">Profile</a>
      </div>
    </div>

    <form method="get" action="reports.php" style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;margin-bottom:18px;display:flex;flex-wrap:wrap;gap:12px;align-items:end;">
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
      <button type="submit" class="btn btn-primary">Apply</button>
    </form>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:20px;">
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;">
        <div style="font-size:.8rem;color:#5A6478;font-weight:700;">Transactions</div>
        <div style="font-size:1.5rem;font-weight:800;color:#173A8A;"><?php echo (int) $summary['total_transactions']; ?></div>
      </div>
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;">
        <div style="font-size:.8rem;color:#5A6478;font-weight:700;">Member Revenue</div>
        <div style="font-size:1.5rem;font-weight:800;color:#173A8A;">₹<?php echo e(number_format((float) $summary['total_revenue'], 2)); ?></div>
      </div>
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;">
        <div style="font-size:.8rem;color:#5A6478;font-weight:700;">Total Commission</div>
        <div style="font-size:1.5rem;font-weight:800;color:#173A8A;">₹<?php echo e(number_format((float) $summary['total_commission'], 2)); ?></div>
      </div>
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;">
        <div style="font-size:.8rem;color:#5A6478;font-weight:700;">Commission Paid</div>
        <div style="font-size:1.5rem;font-weight:800;color:#0E9F6E;">₹<?php echo e(number_format((float) $summary['commission_paid'], 2)); ?></div>
      </div>
      <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;padding:16px;">
        <div style="font-size:.8rem;color:#5A6478;font-weight:700;">Commission Pending</div>
        <div style="font-size:1.5rem;font-weight:800;color:#B45309;">₹<?php echo e(number_format((float) $summary['commission_pending'], 2)); ?></div>
      </div>
    </div>

    <div style="background:#fff;border:1px solid #DDE4F0;border-radius:12px;overflow-x:auto;">
      <h2 style="margin:0;padding:16px 18px;border-bottom:1px solid #E2E8F0;color:#173A8A;font-size:1.1rem;">Monthly Registration Trend (Last 12 Months)</h2>
      <?php if (!$trend): ?>
        <p style="padding:24px;text-align:center;color:#5A6478;margin:0;">No registration history available yet.</p>
      <?php else: ?>
        <table style="width:100%;border-collapse:collapse;font-size:.9rem;">
          <thead style="background:#F4F7FC;color:#173A8A;">
            <tr>
              <th style="padding:10px 14px;text-align:left;">Month</th>
              <th style="padding:10px 14px;text-align:right;">Registrations</th>
              <th style="padding:10px 14px;text-align:right;">Verified Revenue</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($trend as $tRow): ?>
              <tr style="border-top:1px solid #E2E8F0;">
                <td style="padding:10px 14px;"><?php echo e((string) $tRow['month_label']); ?></td>
                <td style="padding:10px 14px;text-align:right;"><?php echo (int) $tRow['reg_count']; ?></td>
                <td style="padding:10px 14px;text-align:right;">₹<?php echo e(number_format((float) $tRow['reg_revenue'], 2)); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php';
