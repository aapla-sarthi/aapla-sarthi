<?php
/**
 * Team D – Member & Authorised Service Provider Discount Portal
 *
 * Uses central authentication (config/auth.php), central DB (config/db.php),
 * central CSRF (config/security.php), and shared Team A header/footer.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/discount_lib.php';

start_secure_session();
require_role(['member', 'asp', 'admin'], '../cards/login.php');

$role = (string) current_user_role();
if ($role === 'admin') {
    header('Location: ../admin/discounts.php', true, 302);
    exit;
}

header('Location: entry.php', true, 303);
exit;

$pdo = get_db_connection();
$uid = (int) current_user_id();
$actor = discounts_resolve_actor($pdo, $uid, $role);
$asps = ($role === 'member') ? discounts_active_asps($pdo) : [];
$history = !empty($actor['actor_id']) ? discounts_fetch_history($pdo, $actor) : [];

$prefillRef = strtoupper(trim((string) ($_GET['ref'] ?? '')));
$flash = $_SESSION['discounts_flash'] ?? null;
unset($_SESSION['discounts_flash']);

$formToken = bin2hex(random_bytes(24));

$basePath = '../../';
$pageTitle = 'Discounts & Claims';
$activeNav = 'discounts';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section section-tint" style="padding:32px 0 48px;">
  <div class="container">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:20px;">
      <div>
        <h1 style="margin:0;color:#173A8A;font-size:1.7rem;">Discount Claims &amp; History</h1>
        <p style="margin:4px 0 0;color:#475569;">
          <?= $role === 'member'
              ? 'Submit your bill & discount received from an Authorised Service Provider or confirm a provider entry.'
              : 'Record a discount provided to an active Aapla Sarthi Member or confirm a member\'s submission.' ?>
        </p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a class="btn btn-outline" href="<?= $role === 'member' ? '../cards/dashboard.php' : '../asp/dashboard.php' ?>">← Back to Dashboard</a>
        <a class="btn btn-secondary" href="../notifications/index.php">Notifications</a>
      </div>
    </div>

    <?php if (is_array($flash) && !empty($flash['message'])): ?>
      <div style="padding:12px 16px;border-radius:10px;margin-bottom:18px;font-weight:600;
                  background:<?= ($flash['type'] ?? '') === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
                  color:<?= ($flash['type'] ?? '') === 'success' ? '#166534' : '#991B1B' ?>;
                  border:1px solid <?= ($flash['type'] ?? '') === 'success' ? '#86EFAC' : '#FCA5A5' ?>;">
        <?= e((string) $flash['message']) ?>
      </div>
    <?php endif; ?>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;align-items:start;">
      <div class="card" style="background:#fff;border-radius:14px;padding:22px;border:1px solid #E2E8F0;box-shadow:0 4px 16px rgba(15,23,42,.04);">
        <h2 style="margin:0 0 8px;color:#173A8A;font-size:1.2rem;">Submit Discount Entry</h2>
        <?php if (!empty($actor['actor_code'])): ?>
          <p style="margin:0 0 14px;font-size:.9rem;color:#475569;">
            Account: <strong><?= e((string) $actor['actor_code']) ?></strong> – <?= e((string) $actor['actor_name']) ?>
          </p>
        <?php endif; ?>

        <?php if (empty($actor['ok'])): ?>
          <div style="padding:12px;border-radius:10px;background:#FEF3C7;color:#92400E;border:1px solid #FDE68A;">
            <?= e((string) ($actor['error'] ?? 'Your profile is not active yet.')) ?>
          </div>
        <?php else: ?>
          <form method="post" action="process_submission.php" id="discountSubmitForm" style="display:grid;gap:14px;">
            <?= csrf_input() ?>
            <input type="hidden" name="form_token" value="<?= e($formToken) ?>">

            <div>
              <label for="purchase_reference" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">
                Existing Purchase Reference <small style="font-weight:400;color:#64748B;">(leave blank for a new purchase)</small>
              </label>
              <input type="text" id="purchase_reference" name="purchase_reference" value="<?= e($prefillRef) ?>"
                     placeholder="e.g. PUR-20261218-AB12CD34"
                     style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
            </div>

            <?php if ($role === 'member'): ?>
              <div id="newPurchasePartyField">
                <label for="asp_id" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">Authorised Service Provider (ASP)</label>
                <select id="asp_id" name="asp_id" style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
                  <option value="">-- Select Partner (for new purchase) --</option>
                  <?php foreach ($asps as $partner): ?>
                    <option value="<?= (int) $partner['id'] ?>">
                      <?= e((string) $partner['business_name']) ?> (<?= e((string) $partner['asp_code']) ?>)
                      <?= !empty($partner['city']) ? ' · ' . e((string) $partner['city']) : '' ?>
                      <?= !empty($partner['discount_text']) ? ' [' . e((string) $partner['discount_text']) . ']' : '' ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php else: ?>
              <div id="newPurchasePartyField">
                <label for="member_lookup" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">Member Code or Mobile Number</label>
                <input type="text" id="member_lookup" name="member_lookup" placeholder="e.g. AS-HC-0001 or 98XXXXXXXX"
                       style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
              </div>
            <?php endif; ?>

            <div>
              <label for="invoice_number" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">Invoice / Receipt Number <small style="font-weight:400;color:#64748B;">(optional)</small></label>
              <input type="text" id="invoice_number" name="invoice_number" maxlength="100" placeholder="INV-1001"
                     style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
              <div>
                <label for="bill_amount" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">Total Bill (₹) *</label>
                <input type="number" id="bill_amount" name="bill_amount" step="0.01" min="0.01" required
                       style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
              </div>
              <div>
                <label for="discount_amount" style="display:block;font-weight:600;margin-bottom:4px;color:#1E293B;">Discount Given (₹) *</label>
                <input type="number" id="discount_amount" name="discount_amount" step="0.01" min="0" required
                       style="width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;">
              </div>
            </div>

            <div style="display:flex;justify-content:space-between;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:10px 14px;font-size:.92rem;">
              <span>Payable: <strong id="calcPayable" style="color:#173A8A;">₹0.00</strong></span>
              <span>Discount %: <strong id="calcPercent" style="color:#0F766E;">0.00%</strong></span>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;padding:11px;font-weight:700;">Submit Discount Entry</button>
          </form>
        <?php endif; ?>
      </div>

      <div class="card" style="background:#fff;border-radius:14px;padding:22px;border:1px solid #E2E8F0;box-shadow:0 4px 16px rgba(15,23,42,.04);overflow-x:auto;">
        <h2 style="margin:0 0 12px;color:#173A8A;font-size:1.2rem;">Your Discount Purchases (<?= count($history) ?>)</h2>
        <?php if (!$history): ?>
          <p style="color:#64748B;">No discount submissions yet.</p>
        <?php else: ?>
          <table style="width:100%;border-collapse:collapse;font-size:.9rem;">
            <thead>
              <tr style="background:#F1F5F9;text-align:left;color:#334155;">
                <th style="padding:10px;border-bottom:1px solid #CBD5E1;">Purchase Ref</th>
                <th style="padding:10px;border-bottom:1px solid #CBD5E1;"><?= $role === 'member' ? 'Service Provider' : 'Member' ?></th>
                <th style="padding:10px;border-bottom:1px solid #CBD5E1;">Your Entry</th>
                <th style="padding:10px;border-bottom:1px solid #CBD5E1;">Counterparty</th>
                <th style="padding:10px;border-bottom:1px solid #CBD5E1;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($history as $row): ?>
                <?php
                  $myDone = ($role === 'member') ? !empty($row['me_id']) : !empty($row['ae_id']);
                  $otherDone = ($role === 'member') ? !empty($row['ae_id']) : !empty($row['me_id']);
                  $myBill = ($role === 'member') ? $row['me_bill'] : $row['ae_bill'];
                  $myDisc = ($role === 'member') ? $row['me_disc'] : $row['ae_disc'];
                  $myStatus = ($role === 'member') ? $row['me_status'] : $row['ae_status'];
                  $otherStatus = ($role === 'member') ? $row['ae_status'] : $row['me_status'];
                  $overall = ($myStatus === 'rejected' || $otherStatus === 'rejected') ? 'Rejected'
                      : (($myStatus === 'verified' && $otherStatus === 'verified') ? 'Verified'
                      : (($myDone && $otherDone) ? 'Pending Admin Verification' : ($myDone ? 'Awaiting Counterparty' : 'Action Required')));
                  $partyText = ($role === 'member')
                      ? trim((string) ($row['asp_name'] ?? 'Pending ASP') . (!empty($row['asp_code']) ? ' (' . $row['asp_code'] . ')' : ''))
                      : trim((string) ($row['member_name'] ?? 'Pending Member') . (!empty($row['member_code']) ? ' (' . $row['member_code'] . ')' : ''));
                ?>
                <tr style="border-bottom:1px solid #E2E8F0;">
                  <td style="padding:10px;">
                    <code><?= e((string) $row['purchase_reference']) ?></code><br>
                    <small style="color:#64748B;"><?= e(date('d M Y H:i', strtotime((string) $row['created_at']))) ?></small>
                  </td>
                  <td style="padding:10px;"><?= e($partyText) ?></td>
                  <td style="padding:10px;">
                    <?php if ($myDone): ?>
                      Bill ₹<?= e(number_format((float) $myBill, 2)) ?><br>
                      <small style="color:#0F766E;">Disc ₹<?= e(number_format((float) $myDisc, 2)) ?></small>
                    <?php else: ?>
                      <a class="btn btn-sm btn-primary" href="?ref=<?= urlencode((string) $row['purchase_reference']) ?>">Confirm Now</a>
                    <?php endif; ?>
                  </td>
                  <td style="padding:10px;">
                    <?= $otherDone ? '<span style="color:#166534;font-weight:600;">Submitted</span>' : '<span style="color:#B45309;">Pending</span>' ?>
                  </td>
                  <td style="padding:10px;font-weight:600;color:<?= $overall === 'Verified' ? '#166534' : ($overall === 'Rejected' ? '#991B1B' : '#173A8A') ?>;">
                    <?= e($overall) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<script>
(function () {
  var bill = document.getElementById('bill_amount');
  var disc = document.getElementById('discount_amount');
  var payOut = document.getElementById('calcPayable');
  var pctOut = document.getElementById('calcPercent');
  if (!bill || !disc || !payOut || !pctOut) return;
  function updateCalc() {
    var b = parseFloat(bill.value || '0') || 0;
    var d = parseFloat(disc.value || '0') || 0;
    var p = Math.max(0, b - d);
    var pct = b > 0 ? Math.min(100, Math.max(0, (d * 100) / b)) : 0;
    payOut.textContent = '₹' + p.toFixed(2);
    pctOut.textContent = pct.toFixed(2) + '%';
  }
  bill.addEventListener('input', updateCalc);
  disc.addEventListener('input', updateCalc);
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
