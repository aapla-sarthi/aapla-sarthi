<?php
/**
 * Admin-only Distributor Commission Generation & §21 Settlement Management.
 * Enforces idempotent commission calculation on verified payments only and
 * strict transition rules (Pending -> Approved -> Payable -> Paid / Reversed / Cancelled).
 */
declare(strict_types=1);

define('DIST_ADMIN_AREA', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$admin = dist_require_admin();
$rates = dist_get_commission_rates($pdo, $distSchema, dist_config());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dist_csrf_check();
    $op = dist_post('op');

    try {
        if ($op === 'calculate_payment') {
            $paymentId = (int) dist_post('payment_id', '0');
            if ($paymentId <= 0) {
                throw new RuntimeException('Select a valid verified payment.');
            }
            $res = dist_admin_record_commission_for_payment($pdo, $paymentId, (int) $admin['id'], $distSchema, dist_config());
            dist_flash('success', $res['created']
                ? "Commission #{$res['ledger_id']} recorded at {$res['rate']}% (₹{$res['amount']})."
                : $res['message']);
        } elseif ($op === 'transition') {
            $ledgerId   = (int) dist_post('ledger_id', '0');
            $nextStatus = dist_post('next_status');
            $payoutRef  = dist_post('payout_reference');
            $notes      = dist_post('notes');
            dist_admin_transition_commission($pdo, $ledgerId, $nextStatus, (int) $admin['id'], $payoutRef, $notes, $distSchema);
            dist_flash('success', "Ledger #{$ledgerId} transitioned to {$nextStatus}.");
        } else {
            dist_flash('error', 'Unknown commission operation.');
        }
    } catch (Throwable $e) {
        dist_flash('error', $e->getMessage());
    }

    dist_redirect('commissions.php');
}

$pendingPayments = [];
if ($distSchema->hasTable('payments')) {
    $hasPayDist   = $distSchema->hasColumn('payments', 'distributor_id');
    $hasRegType   = $distSchema->hasColumn('payments', 'registration_type');
    $hasCommAmt   = $distSchema->hasColumn('payments', 'commissionable_amount');
    $regTypeExpr  = $hasRegType ? 'p.registration_type' : "'member_registration' AS registration_type";
    $commAmtExpr  = $hasCommAmt ? 'p.commissionable_amount' : 'p.amount AS commissionable_amount';
    $dateExpr     = $distSchema->hasColumn('payments', 'payment_date') ? 'p.payment_date' : 'p.created_at AS payment_date';

    if ($hasPayDist) {
        $hasVenDist = $distSchema->hasTable('vendors') && $distSchema->hasColumn('vendors', 'distributor_id');
        $venJoin = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = p.vendor_id' : '';
        $distMatch = $hasVenDist ? 'COALESCE(p.distributor_id, v.distributor_id)' : 'p.distributor_id';
        $pendingPayments = $pdo->query(
            "SELECT p.id, {$regTypeExpr}, p.amount, {$commAmtExpr}, p.gateway_transaction_id, {$dateExpr},
                    d.distributor_code
             FROM payments p
             {$venJoin}
             INNER JOIN distributors d ON d.id = {$distMatch}
             LEFT JOIN commission_ledger cl ON cl.source_payment_id = p.id AND cl.recipient_type = 'distributor'
             WHERE p.status = 'successful'
               AND p.verification_status = 'verified'
               AND cl.id IS NULL
             ORDER BY p.id DESC
             LIMIT 50"
        )->fetchAll();
    } elseif ($distSchema->hasTable('member_registrations') && $distSchema->hasColumn('member_registrations', 'distributor_id')) {
        $hasVenDist = $distSchema->hasTable('vendors') && $distSchema->hasColumn('vendors', 'distributor_id');
        $venJoin = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = mr.vendor_id' : '';
        $distMatch = $hasVenDist ? 'COALESCE(mr.distributor_id, v.distributor_id)' : 'mr.distributor_id';
        $pendingPayments = $pdo->query(
            "SELECT p.id, {$regTypeExpr}, p.amount, {$commAmtExpr}, p.gateway_transaction_id, {$dateExpr},
                    d.distributor_code
             FROM payments p
             INNER JOIN member_registrations mr ON mr.id = p.registration_id
             {$venJoin}
             INNER JOIN distributors d ON d.id = {$distMatch}
             LEFT JOIN commission_ledger cl ON cl.source_payment_id = p.id AND cl.recipient_type = 'distributor'
             WHERE p.status = 'successful'
               AND p.verification_status = 'verified'
               AND cl.id IS NULL
             ORDER BY p.id DESC
             LIMIT 50"
        )->fetchAll();
    }
}

$ledgerStatusEnum = $distSchema->enumValues('commission_ledger', 'status');

$ledgerRows = [];
if ($distSchema->hasTable('commission_ledger')) {
    $dNameCol = $distSchema->distributorMap()['name_col'];
    $ledgerRows = $pdo->query(
        "SELECT cl.*, d.distributor_code, d.{$dNameCol} AS distributor_name
         FROM commission_ledger cl
         LEFT JOIN distributors d ON d.id = cl.distributor_id
         WHERE cl.recipient_type = 'distributor'
         ORDER BY cl.id DESC
         LIMIT 100"
    )->fetchAll();
}

dist_render_admin_top('Distributor Commissions & Settlements', 'commissions', $admin);
?>
<section class="card">
  <h1>Distributor Commission Settlement (§9.D &amp; §21)</h1>
  <p class="hint">
    Configured rates (<code><?= e($rates['source']) ?></code>):
    <strong>Distributor <?= e($rates['distributor_vendor_registration']) ?>%</strong> ·
    <strong>Vendor <?= e($rates['vendor_member_registration']) ?>%</strong>.
    Only server-verified successful payments can generate commissions.
  </p>
  <?php if ($ledgerStatusEnum !== [] && !in_array('payable', $ledgerStatusEnum, true)): ?>
    <div class="alert alert-info" role="status">
      Central database compatibility notice: current <code>commission_ledger.status</code> supports
      <code><?= e(implode(', ', $ledgerStatusEnum)) ?></code> (<code>payable</code> and <code>reversed</code> are disabled until added to central schema).
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Verified Payments Ready for Distributor Commission</h2>
  <div class="table-wrap">
    <?php if (!$pendingPayments): ?>
      <p class="empty">No unposted verified distributor payments waiting.</p>
    <?php else: ?>
      <table>
        <thead><tr><th>Payment #</th><th>Distributor</th><th>Type</th><th>Gateway Txn</th><th>Amount</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($pendingPayments as $p): ?>
            <tr>
              <td>#<?= (int) $p['id'] ?></td>
              <td><code><?= e((string) $p['distributor_code']) ?></code></td>
              <td><?= e((string) $p['registration_type']) ?></td>
              <td><code><?= e((string) ($p['gateway_transaction_id'] ?? '—')) ?></code></td>
              <td class="num">₹<?= e((string) $p['amount']) ?></td>
              <td>
                <form method="post" action="commissions.php" class="inline">
                  <?= dist_csrf_field() ?>
                  <input type="hidden" name="op" value="calculate_payment">
                  <input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
                  <button type="submit" class="btn btn-primary btn-sm">Calculate &amp; Post Commission</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <h2>Distributor Commission Ledger (§21 Transitions)</h2>
  <div class="table-wrap">
    <?php if (!$ledgerRows): ?>
      <p class="empty">No distributor commission entries recorded yet.</p>
    <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Distributor</th>
            <th>Source</th>
            <th>Rate / Base</th>
            <th>Commission</th>
            <th>Paid / Pending</th>
            <th>Status</th>
            <th>Settlement Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ledgerRows as $row): ?>
            <?php
              $curr = (string) $row['status'];
              $allowedNext = CommissionCalculator::ALLOWED_TRANSITIONS[$curr] ?? [];
              if ($ledgerStatusEnum !== []) {
                  $allowedNext = array_values(array_intersect($allowedNext, $ledgerStatusEnum));
              }
            ?>
            <tr>
              <td>#<?= (int) $row['id'] ?></td>
              <td><code><?= e((string) ($row['distributor_code'] ?? '—')) ?></code><span class="sub"><?= e((string) ($row['distributor_name'] ?? '')) ?></span></td>
              <td><?= e((string) $row['source_type']) ?></td>
              <td><?= e((string) $row['commission_percent']) ?>% on ₹<?= e((string) $row['commissionable_amount']) ?></td>
              <td class="num"><strong>₹<?= e((string) $row['commission_amount']) ?></strong></td>
              <td class="num">₹<?= e((string) $row['paid_amount']) ?> / ₹<?= e((string) $row['pending_amount']) ?></td>
              <td><span class="badge badge-<?= e($curr) ?>"><?= e(ucfirst($curr)) ?></span></td>
              <td>
                <?php if (!$allowedNext): ?>
                  <span class="hint">Final state</span>
                <?php else: ?>
                  <form method="post" action="commissions.php" class="actions">
                    <?= dist_csrf_field() ?>
                    <input type="hidden" name="op" value="transition">
                    <input type="hidden" name="ledger_id" value="<?= (int) $row['id'] ?>">
                    <select name="next_status" aria-label="Next status" style="width:auto">
                      <?php foreach ($allowedNext as $ns): ?>
                        <option value="<?= e($ns) ?>"><?= e(ucfirst($ns)) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <input type="text" name="payout_reference" placeholder="Payout ref (required for Paid)" style="width:225px">
                    <button type="submit" class="btn btn-blue btn-sm">Update</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>
<?php
dist_render_admin_bottom();
