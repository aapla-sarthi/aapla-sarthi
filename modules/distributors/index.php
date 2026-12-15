<?php
/**
 * Protected Distributor Dashboard & 16-Column Ledger (§9.B, §9.C, §9.D, §9.E, §21).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// Strictly resolves Distributor from authenticated session (IDOR-safe).
$distributor = dist_require_distributor($pdo, $distSchema);
$distributorId = (int) $distributor['id'];

$preset      = dist_get('range', 'monthly');
$customStart = dist_get('start_date', '');
$customEnd   = dist_get('end_date', '');
$statusFilter = strtolower(dist_get('status', ''));
if ($statusFilter !== '' && !in_array($statusFilter, CommissionCalculator::VALID_STATUSES, true)) {
    $statusFilter = '';
}
$page = max(1, (int) dist_get('page', '1'));

$range = DateRangeFilter::resolve($preset, $customStart, $customEnd);
$rates = dist_get_commission_rates($pdo, $distSchema, dist_config());

if ($range['valid']) {
    $metrics = dist_dashboard_metrics($pdo, $distributorId, $range, $distSchema);
    $offset  = ($page - 1) * DIST_PAGE_SIZE;
    $ledger  = dist_ledger_rows($pdo, $distributorId, $range, $distSchema, DIST_PAGE_SIZE, $offset, $statusFilter);
    $vendors = dist_linked_vendors($pdo, $distributorId, $range, $distSchema, 10);
    $members = dist_linked_members($pdo, $distributorId, $range, $distSchema, 10);
} else {
    $metrics = [
        'total_vendors'            => 0,
        'total_members'            => 0,
        'vendor_revenue_paise'     => 0,
        'member_revenue_paise'     => 0,
        'total_commission_paise'   => 0,
        'paid_commission_paise'    => 0,
        'pending_commission_paise' => 0,
        'capabilities'             => [
            'vendors_linked'  => true,
            'members_linked'  => true,
            'payments_linked' => true,
            'ledger_linked'   => true,
        ],
    ];
    $ledger  = ['total' => 0, 'rows' => []];
    $vendors = [];
    $members = [];
}

$payouts = dist_payout_history($pdo, $distributorId, $distSchema);
$totalPages = max(1, (int) ceil($ledger['total'] / DIST_PAGE_SIZE));
$page = min($page, $totalPages);

$missingIntegrations = [];
if (!$metrics['capabilities']['vendors_linked']) {
    $missingIntegrations[] = 'vendors.distributor_id';
}
if (!$metrics['capabilities']['members_linked']) {
    $missingIntegrations[] = 'members.distributor_id';
}
if (!$metrics['capabilities']['payments_linked']) {
    $missingIntegrations[] = 'payments';
}
if (!$metrics['capabilities']['ledger_linked']) {
    $missingIntegrations[] = 'commission_ledger';
}

function dist_build_query(array $overrides = []): string
{
    $base = [
        'range'      => dist_get('range', 'monthly'),
        'start_date' => dist_get('start_date', ''),
        'end_date'   => dist_get('end_date', ''),
        'status'     => dist_get('status', ''),
        'page'       => dist_get('page', ''),
    ];
    $merged = array_merge($base, $overrides);
    $clean = array_filter($merged, static fn ($v): bool => $v !== '' && $v !== null);
    return '?' . http_build_query($clean);
}

dist_render_public_top('Distributor Dashboard', 'dashboard', $pdo, $distSchema, $distributor);
?>
<section class="dist-hero">
  <div>
    <h1>Welcome, <?= e($distributor['full_name']) ?></h1>
    <p>
      Distributor ID: <strong><?= e($distributor['distributor_code']) ?></strong> ·
      Active Period: <strong><?= e($range['label']) ?></strong>
    </p>
  </div>
  <div class="dist-hero-badges">
    <a class="btn btn-primary btn-sm" href="vendor_register.php">+ Register Vendor</a>
    <span class="dist-pill-yellow">Distributor Rate: <?= e($rates['distributor_vendor_registration']) ?>% (Vendor &amp; Member)</span>
    <span class="dist-pill-yellow">Vendor Rate: <?= e($rates['vendor_member_registration']) ?>%</span>
  </div>
</section>

<?php $kycSummary = dist_read_kyc_summary((int) $distributor['id']); ?>
<section class="card" style="padding:.85rem 1rem">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem">
    <div>
      <strong>Direct Referral Code:</strong> <code><?= e($distributor['distributor_code']) ?></code>
      <span class="sub">Direct Vendor Registration: <strong>Allowed</strong> (<a href="vendor_register.php">Register Vendor</a>) · Direct Member Registration: <strong>Not Allowed</strong> (share your referral code)</span>
    </div>
    <div style="text-align:right">
      <?php if ($kycSummary): ?>
        <span class="badge badge-approved">Aadhaar KYC: <?= e((string) ($kycSummary['aadhaar_masked'] ?? 'Submitted')) ?></span>
        <?php if (!empty($kycSummary['upi_id'])): ?>
          <span class="badge">UPI: <?= e((string) $kycSummary['upi_id']) ?></span>
        <?php endif; ?>
        <?php if (!empty($kycSummary['bank_account_masked'])): ?>
          <span class="badge">Bank: <?= e((string) $kycSummary['bank_account_masked']) ?></span>
        <?php endif; ?>
      <?php else: ?>
        <span class="badge">KYC: Aadhaar Only (PAN not required)</span>
      <?php endif; ?>
    </div>
  </div>
  <?php dist_render_section_tutorial('referral_tracking'); ?>
</section>

<?php if (!$range['valid']): ?>
  <div class="alert alert-error" role="alert"><?= e((string) $range['error']) ?></div>
<?php endif; ?>

<?php if ($missingIntegrations !== []): ?>
  <div class="alert alert-warn" role="status">
    <strong>Integration pending:</strong> Some shared tables/columns are not present in this local database yet
    (<code><?= e(implode(', ', $missingIntegrations)) ?></code>). Metrics depending on missing tables display <code>0</code> until linked.
  </div>
<?php endif; ?>

<section class="card">
  <form method="get" action="index.php" class="filter-bar">
    <div>
      <label for="rangePreset">Date Range (§9.C)</label>
      <select id="rangePreset" name="range">
        <option value="daily" <?= $preset === 'daily' ? 'selected' : '' ?>>Daily (Today)</option>
        <option value="weekly" <?= $preset === 'weekly' ? 'selected' : '' ?>>Weekly (This Week)</option>
        <option value="monthly" <?= $preset === 'monthly' ? 'selected' : '' ?>>Monthly (This Month)</option>
        <option value="yearly" <?= $preset === 'yearly' ? 'selected' : '' ?>>Yearly (This Year)</option>
        <option value="custom" <?= $preset === 'custom' ? 'selected' : '' ?>>Custom Date Range</option>
        <option value="all" <?= $preset === 'all' ? 'selected' : '' ?>>All Time</option>
      </select>
    </div>

    <div id="customDateFields" class="<?= $preset === 'custom' ? '' : 'is-hidden' ?>" style="display:flex;gap:.5rem;flex-wrap:wrap">
      <div>
        <label for="start_date">Start Date</label>
        <input id="start_date" name="start_date" type="date" value="<?= e($customStart) ?>">
      </div>
      <div>
        <label for="end_date">End Date</label>
        <input id="end_date" name="end_date" type="date" value="<?= e($customEnd) ?>">
      </div>
    </div>

    <div>
      <label for="status">Ledger Status</label>
      <select id="status" name="status">
        <option value="">All Statuses</option>
        <?php foreach (CommissionCalculator::VALID_STATUSES as $st): ?>
          <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="actions">
      <button type="submit" class="btn btn-primary">Apply Filter</button>
      <a href="index.php" class="btn btn-light">Reset</a>
      <?php if ($range['valid']): ?>
        <a href="export.php<?= e(dist_build_query(['page' => null])) ?>" class="btn btn-blue">Export Ledger CSV</a>
      <?php endif; ?>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Distributor metrics">
  <article class="kpi-card">
    <span class="kpi-value"><?= (int) $metrics['total_vendors'] ?></span>
    <span class="kpi-label">Total Authorised Vendors</span>
  </article>
  <article class="kpi-card">
    <span class="kpi-value"><?= (int) $metrics['total_members'] ?></span>
    <span class="kpi-label">Total Members</span>
  </article>
  <article class="kpi-card">
    <span class="kpi-value"><?= e(CommissionCalculator::formatInr((int) $metrics['vendor_revenue_paise'])) ?></span>
    <span class="kpi-label">Total Vendor Revenue</span>
  </article>
  <article class="kpi-card">
    <span class="kpi-value"><?= e(CommissionCalculator::formatInr((int) $metrics['member_revenue_paise'])) ?></span>
    <span class="kpi-label">Total Member Revenue</span>
  </article>
  <article class="kpi-card is-highlight">
    <span class="kpi-value"><?= e(CommissionCalculator::formatInr((int) $metrics['total_commission_paise'])) ?></span>
    <span class="kpi-label">Total Commission</span>
  </article>
  <article class="kpi-card">
    <span class="kpi-value"><?= e(CommissionCalculator::formatInr((int) $metrics['paid_commission_paise'])) ?></span>
    <span class="kpi-label">Commission Paid</span>
  </article>
  <article class="kpi-card is-highlight">
    <span class="kpi-value"><?= e(CommissionCalculator::formatInr((int) $metrics['pending_commission_paise'])) ?></span>
    <span class="kpi-label">Commission Pending</span>
  </article>
</section>

<div class="alert alert-info" style="margin-bottom:1rem">
  <strong>Commission &amp; Refund Policy (§9.D &amp; §21):</strong>
  Commission is paid <strong>only once on eligible first-time direct registrations</strong> (no commission on 365-day renewals;
  if an onboarded Vendor registers Members, commission goes directly to that Vendor). Registration fees are strictly
  <strong>non-refundable</strong>; exceptional refunds are handled separately by Admin.
  (Rate source: <code><?= e($rates['source']) ?></code>)
</div>

<section class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem;margin-bottom:.75rem">
    <h2 style="margin:0">Distributor Ledger (§9.E) — <?= (int) $ledger['total'] ?> records</h2>
    <span class="hint" style="margin:0">Showing only records linked to <?= e($distributor['distributor_code']) ?></span>
  </div>

  <div class="table-wrap">
    <?php if (!$ledger['rows']): ?>
      <p class="empty">No commission ledger transactions found for the selected filter.</p>
    <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>Date</th>
            <th>Transaction ID</th>
            <th>Vendor Name</th>
            <th>Vendor ID</th>
            <th>Member Name</th>
            <th>Member ID</th>
            <th>Registration Type</th>
            <th>Registration Amount</th>
            <th>Vendor Revenue</th>
            <th>Member Revenue</th>
            <th>Vendor Commission</th>
            <th>Member Commission</th>
            <th>Total Commission</th>
            <th>Commission Paid</th>
            <th>Commission Pending</th>
            <th>Payment Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ledger['rows'] as $row): ?>
            <?php $stSlug = strtolower((string) $row['payment_status']); ?>
            <tr>
              <td><?= e(date('d M Y H:i', strtotime($row['date']))) ?></td>
              <td><code><?= e($row['transaction_id']) ?></code></td>
              <td><?= $row['vendor_name'] !== '' ? e($row['vendor_name']) : '—' ?></td>
              <td><?= $row['vendor_id'] !== '' ? '<code>' . e($row['vendor_id']) . '</code>' : '—' ?></td>
              <td><?= $row['member_name'] !== '' ? e($row['member_name']) : '—' ?></td>
              <td><?= $row['member_id'] !== '' ? '<code>' . e($row['member_id']) . '</code>' : '—' ?></td>
              <td><?= e($row['registration_type']) ?></td>
              <td class="num">₹<?= e($row['registration_amount']) ?></td>
              <td class="num"><?= $row['vendor_revenue'] !== '' ? '₹' . e($row['vendor_revenue']) : '—' ?></td>
              <td class="num"><?= $row['member_revenue'] !== '' ? '₹' . e($row['member_revenue']) : '—' ?></td>
              <td class="num"><?= $row['vendor_commission'] !== '' ? '₹' . e($row['vendor_commission']) : '—' ?></td>
              <td class="num"><?= $row['member_commission'] !== '' ? '₹' . e($row['member_commission']) : '—' ?></td>
              <td class="num"><strong>₹<?= e($row['total_commission']) ?></strong></td>
              <td class="num">₹<?= e($row['commission_paid']) ?></td>
              <td class="num">₹<?= e($row['commission_pending']) ?></td>
              <td><span class="badge badge-<?= e($stSlug) ?>"><?= e($row['payment_status']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <?php if ($totalPages > 1): ?>
    <nav class="pager" aria-label="Ledger pagination">
      <span>Page <?= $page ?> of <?= $totalPages ?></span>
      <?php if ($page > 1): ?>
        <a class="btn btn-light btn-sm" href="index.php<?= e(dist_build_query(['page' => $page - 1])) ?>">← Prev</a>
      <?php endif; ?>
      <?php if ($page < $totalPages): ?>
        <a class="btn btn-light btn-sm" href="index.php<?= e(dist_build_query(['page' => $page + 1])) ?>">Next →</a>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
  <?php dist_render_section_tutorial('commission_ledger'); ?>
</section>

<div class="grid-2">
  <section class="card">
    <h2>Linked Authorised Vendors (Latest 10)</h2>
    <div class="table-wrap">
      <?php if (!$vendors): ?>
        <p class="empty">No Authorised Vendors linked in this period.</p>
      <?php else: ?>
        <table>
          <thead><tr><th>Vendor ID</th><th>Business</th><th>Pincode</th><th>Status</th></tr></thead>
          <tbody>
            <?php foreach ($vendors as $v): ?>
              <tr>
                <td><?= !empty($v['vendor_code']) ? '<code>' . e($v['vendor_code']) . '</code>' : '#' . (int) $v['id'] ?></td>
                <td><?= e($v['business_name']) ?><span class="sub"><?= e($v['contact_person']) ?></span></td>
                <td><?= e($v['pincode']) ?></td>
                <td><span class="badge badge-<?= e(strtolower((string) $v['status'])) ?>"><?= e(ucfirst((string) $v['status'])) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php dist_render_section_tutorial('vendor_network'); ?>
  </section>

  <section class="card">
    <h2>Linked Members (Latest 10)</h2>
    <div class="table-wrap">
      <?php if (!$members): ?>
        <p class="empty">No Members linked in this period.</p>
      <?php else: ?>
        <table>
          <thead><tr><th>Member ID</th><th>Name</th><th>Card</th><th>Status</th></tr></thead>
          <tbody>
            <?php foreach ($members as $m): ?>
              <tr>
                <td><?= !empty($m['member_code']) ? '<code>' . e($m['member_code']) . '</code>' : '#' . (int) $m['id'] ?></td>
                <td><?= e($m['full_name']) ?><?php if (!empty($m['vendor_code'])): ?><span class="sub">Via <?= e($m['vendor_code']) ?></span><?php endif; ?></td>
                <td><?= e(ucfirst((string) $m['card_type'])) ?></td>
                <td><span class="badge badge-<?= e(strtolower((string) $m['status'])) ?>"><?= e(ucfirst((string) $m['status'])) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php dist_render_section_tutorial('member_referrals'); ?>
  </section>
</div>

<section class="card">
  <h2>Commission Payout &amp; Settlement References (§21 — Read Only)</h2>
  <div class="table-wrap">
    <?php if (!$payouts): ?>
      <p class="empty">No commission payouts recorded yet.</p>
    <?php else: ?>
      <table>
        <thead><tr><th>Payout Date</th><th>Source</th><th>Amount</th><th>Reference</th><th>Status</th><th>Notes</th></tr></thead>
        <tbody>
          <?php foreach ($payouts as $p): ?>
            <tr>
              <td><?= $p['payout_date'] ? e(date('d M Y H:i', strtotime((string) $p['payout_date']))) : '—' ?></td>
              <td><?= e(ucwords(str_replace('_', ' ', (string) $p['source_type']))) ?> (<?= e($p['commission_percent']) ?>%)</td>
              <td class="num">₹<?= e($p['payout_amount']) ?></td>
              <td><code><?= e((string) ($p['payout_reference'] ?? '—')) ?></code></td>
              <td><span class="badge badge-<?= e(strtolower((string) $p['payout_status'])) ?>"><?= e(ucfirst((string) $p['payout_status'])) ?></span></td>
              <td><?= e((string) ($p['notes'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?php dist_render_section_tutorial('payout_settlements'); ?>
</section>

<section class="card">
  <div class="page-head" style="margin-bottom:.75rem">
    <div>
      <h2 style="margin:0">Help &amp; Tutorials</h2>
      <p class="hint" style="margin:.2rem 0 0">Watch mobile-friendly video guides anytime for Distributor, Vendor, and Member workflows.</p>
    </div>
    <a class="btn btn-blue btn-sm" href="tutorials.php">Open All Tutorials →</a>
  </div>
  <div class="tutorial-grid">
    <article class="tutorial-card">
      <div class="tutorial-body">
        <div class="tutorial-meta"><span class="badge">Distributor Tutorials</span><span class="hint" style="margin:0">04:20</span></div>
        <h3>Dashboard, Ledger &amp; CSV Export</h3>
        <p>Track linked Vendors, Members, IST date filters, and commission payouts.</p>
        <a class="btn btn-light btn-sm" href="tutorials.php?category=distributor">Watch Guide</a>
      </div>
    </article>
    <article class="tutorial-card">
      <div class="tutorial-body">
        <div class="tutorial-meta"><span class="badge">Vendor Tutorials</span><span class="hint" style="margin:0">03:10</span></div>
        <h3>Vendor Registration &amp; Referral Linking</h3>
        <p>Understand how Authorised Vendors link to your Distributor code.</p>
        <a class="btn btn-light btn-sm" href="tutorials.php?category=vendor">Watch Guide</a>
      </div>
    </article>
    <article class="tutorial-card">
      <div class="tutorial-body">
        <div class="tutorial-meta"><span class="badge">Member Tutorials</span><span class="hint" style="margin:0">03:45</span></div>
        <h3>Member, Health Card &amp; Gold Card Flow</h3>
        <p>Help Members with registration, Health Cards (H), and Gold Cards (G).</p>
        <a class="btn btn-light btn-sm" href="tutorials.php?category=member">Watch Guide</a>
      </div>
    </article>
  </div>
</section>
<?php
dist_render_public_bottom();
