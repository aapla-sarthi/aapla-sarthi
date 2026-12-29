<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/payments_lib.php';
$me = require_admin();

/*
 * Payment Management (brief 13-B, 19 and NEW-SEC-02 Option B): successful / failed / pending
 * payments, transaction IDs, verification and refund status, revenue reports,
 * reconciliation, and independent Admin approval for pending Vendor cash payments.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $payId  = (int) post('payment_id');
    $returnTo = post('return_to') === 'detail' && $payId > 0
        ? "payments.php?id={$payId}"
        : 'payments.php?tab=cash_pending';

    if ($action === 'approve_cash') {
        try {
            $res = admin_approve_cash_payment($pdo, $payId, (int) $me['id']);
            flash(
                'success',
                'Cash payment #' . $res['payment_id'] . ' (' . $res['transaction_id'] . ', ' . rupees($res['amount']) . ') verified. Member card activated and vendor commission recorded.'
            );
        } catch (DomainException $e) {
            if (function_exists('security_log_event')) {
                security_log_event('admin_cash_approval_rejected', 'payments', 'MEDIUM', 'Admin cash approval rejected: ' . $e->getMessage(), (int) $me['id'], ['payment_id' => $payId]);
            }
            flash('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('[Admin Payments] Cash approval failed: ' . $e->getMessage());
            if (function_exists('security_log_event')) {
                security_log_event('admin_cash_approval_error', 'payments', 'HIGH', 'Admin cash approval failed (' . get_class($e) . ')', (int) $me['id'], ['payment_id' => $payId], true);
            }
            flash('error', 'Could not verify cash payment due to a system error. Changes were rolled back.');
        }
        redirect($returnTo);
    }

    flash('error', 'Unsupported payment action.');
    redirect('payments.php');
}

$tab = in_array(get('tab'), ['list', 'cash_pending', 'reconcile', 'revenue'], true) ? get('tab') : 'list';
$id  = (int) get('id');

// ------------------------------------------------------------ detail
if ($id > 0) {
    $s = $pdo->prepare('SELECT p.*, r.card_type, r.registration_type, r.status AS registration_status, r.amount AS registration_amount,
                               r.registration_date, r.vendor_id, m.id AS member_db_id, m.member_code, m.full_name, m.mobile, m.email,
                               v.vendor_code, v.business_name AS vendor_business_name '
                       . PAYMENT_FROM . ' LEFT JOIN vendors v ON v.id = r.vendor_id WHERE p.id = ?');
    $s->execute([$id]);
    $p = $s->fetch();
    if (!$p) {
        flash('error', 'Payment not found.');
        redirect('payments.php');
    }
    admin_audit($pdo, 'view_payment_detail', 'payments', $id, 'Viewed payment #' . $id . ' details');
    $cashMeta = is_vendor_cash_payment($p) ? admin_cash_approval_meta($pdo, $id) : null;
    $canApproveCash = is_vendor_cash_payment($p)
        && $p['status'] === 'pending'
        && $p['verification_status'] === 'unverified'
        && $p['refund_status'] === 'none'
        && (float) $p['refunded_amount'] === 0.0;
    $refunds = $pdo->prepare('SELECT * FROM payment_refunds WHERE payment_id = ? ORDER BY requested_at DESC');
    $refunds->execute([$id]);
    $refunds = $refunds->fetchAll();
    $flags = [];
    foreach (reconciliation_checks() as [$title, $why, $cond]) {
        $c = $pdo->prepare('SELECT COUNT(*) ' . PAYMENT_FROM . " WHERE p.id = ? AND ({$cond})");
        $c->execute([$id]);
        if ($c->fetchColumn()) {
            $flags[] = [$title, $why];
        }
    }
    $pageTitle = 'Payment #' . $id;
    $active = 'payments';
    require __DIR__ . '/includes/layout_top.php';
    $dt = fn($v) => $v ? date('d M Y, H:i', strtotime($v)) : '—';
    ?>
    <p><a href="payments.php">← All payments</a></p>
    <?php foreach ($flags as [$title, $why]): ?>
      <div class="alert alert-error"><b><?= e($title) ?>.</b> <?= e($why) ?></div>
    <?php endforeach; ?>
    <div class="grid-2">
      <section class="card">
        <h2>Payment</h2>
        <dl class="kv">
          <dt>Amount</dt><dd><b><?= e(rupees($p['amount'])) ?></b></dd>
          <dt>Status</dt><dd><?= payment_status_badge($p['status']) ?></dd>
          <dt>Verification status</dt><dd><?= payment_status_badge($p['verification_status']) ?> <?= e($dt($p['verification_date'])) ?></dd>
          <?php if ($cashMeta): ?>
            <dt>Verified by Admin</dt>
            <dd>
              <?= $cashMeta['admin_email'] !== '' ? e($cashMeta['admin_email']) . ' ' : '' ?>
              (User #<?= (int) $cashMeta['admin_user_id'] ?>)
              on <?= e($dt($cashMeta['verification_date'])) ?>
            </dd>
          <?php endif; ?>
          <dt>Gateway</dt><dd><?= e($p['gateway'] ?? '—') ?></dd>
          <dt>Order ID</dt><dd><code><?= e($p['gateway_order_id'] ?? '—') ?></code></dd>
          <dt>Transaction ID</dt><dd><code><?= e($p['gateway_transaction_id'] ?? '—') ?></code></dd>
          <dt>Method</dt><dd><?= e($p['payment_method'] ?? '—') ?></dd>
          <dt>Paid on</dt><dd><?= e($dt($p['payment_date'])) ?></dd>
          <dt>Created</dt><dd><?= e($dt($p['created_at'])) ?></dd>
          <dt>Refund status</dt><dd><?= payment_status_badge($p['refund_status']) ?> <?= (float) $p['refunded_amount'] > 0 ? e(rupees($p['refunded_amount'])) : '' ?></dd>
        </dl>
      </section>
      <section class="card">
        <h2>Member &amp; registration</h2>
        <dl class="kv">
          <dt>Member</dt><dd><?= $p['member_code'] ? e($p['member_code'] . ' – ' . $p['full_name']) : '—' ?></dd>
          <dt>Mobile</dt><dd><?= e($p['mobile'] ?? '—') ?></dd>
          <dt>Email</dt><dd><?= e($p['email'] ?? '—') ?></dd>
          <dt>Card</dt><dd><?= e(ucfirst((string) ($p['card_type'] ?? '—'))) ?> card</dd>
          <dt>Registered via</dt><dd><?= e(ucfirst(str_replace('_', ' ', (string) ($p['registration_type'] ?? '—')))) ?></dd>
          <dt>Registration</dt><dd>#<?= (int) $p['registration_id'] ?> · <?= payment_status_badge((string) ($p['registration_status'] ?? 'none')) ?></dd>
          <dt>Registration amount</dt><dd><?= $p['registration_amount'] !== null ? e(rupees($p['registration_amount'])) : '—' ?></dd>
          <dt>Registered on</dt><dd><?= e($dt($p['registration_date'])) ?></dd>
          <?php if (!empty($p['vendor_code']) || !empty($p['vendor_business_name'])): ?>
            <dt>Vendor</dt><dd><?= e(trim(($p['vendor_code'] ?? '') . ' – ' . ($p['vendor_business_name'] ?? ''), ' –')) ?></dd>
          <?php endif; ?>
        </dl>
      </section>
    </div>
    <?php if ($canApproveCash): ?>
      <section class="card" style="border-left:4px solid #d97706;">
        <h2>Independent Admin Cash Verification</h2>
        <p class="hint">Confirm that cash of <strong><?= e(rupees($p['amount'])) ?></strong> has been received and reconciled before activating the member card and accruing vendor commission.</p>
        <form method="post" action="payments.php" onsubmit="return confirm('Approve this cash payment of <?= e(rupees($p['amount'])) ?> and activate the member card?');">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="approve_cash">
          <input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
          <input type="hidden" name="return_to" value="detail">
          <button type="submit" class="btn btn-blue">Approve Cash Payment</button>
        </form>
      </section>
    <?php endif; ?>
    <section class="card">
      <h2>Refunds</h2>
      <?php if (!$refunds): ?>
        <p class="empty">No refunds for this payment.</p>
      <?php else: ?>
        <div class="table-wrap"><table class="stack">
          <thead><tr><th>Requested</th><th>Amount</th><th>Status</th><th>Gateway refund ID</th><th>Processed</th><th>Reason</th></tr></thead>
          <tbody><?php foreach ($refunds as $rf): ?>
            <tr><td data-label="Requested"><?= e($dt($rf['requested_at'])) ?></td><td data-label="Amount" class="num"><?= e(rupees($rf['amount'])) ?></td>
              <td data-label="Status"><?= payment_status_badge($rf['status']) ?></td><td data-label="Refund ID"><code><?= e($rf['gateway_refund_id'] ?? '—') ?></code></td>
              <td data-label="Processed"><?= e($dt($rf['processed_at'])) ?></td><td data-label="Reason"><?= e($rf['reason'] ?? '') ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
      <p class="hint">Refunds are made through the payment gateway by the card module; their status is shown here.</p>
    </section>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ list
if ($tab === 'list') {
    [$where, $params] = payment_filters();
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    if (get('export') === 'csv') {
        $s = $pdo->prepare('SELECT COALESCE(p.payment_date, p.created_at) AS date, p.id, m.member_code, m.full_name, r.card_type, p.amount,
                                   p.gateway, p.gateway_order_id, p.gateway_transaction_id, p.payment_method, p.status,
                                   p.verification_status, p.refund_status, p.refunded_amount '
                           . PAYMENT_FROM . " {$whereSql} ORDER BY p.id DESC");
        $s->execute($params);
        admin_audit($pdo, 'export_payments', 'payments', null, $whereSql ? 'Filtered export' : 'Full export');
        send_csv('aapla-sarthi-payments-' . date('Y-m-d') . '.csv',
            ['Date', 'Payment ID', 'Member ID', 'Member name', 'Card', 'Amount', 'Gateway', 'Order ID', 'Transaction ID',
             'Method', 'Status', 'Verification', 'Refund status', 'Refunded amount'], $s);
    }

    // Totals for the same filters, by status.
    $sum = $pdo->prepare('SELECT p.status, COUNT(*) AS n, COALESCE(SUM(p.amount), 0) AS total ' . PAYMENT_FROM . " {$whereSql} GROUP BY p.status");
    $sum->execute($params);
    $byStatus = array_column($sum->fetchAll(), null, 'status');
    $net = $pdo->prepare('SELECT COALESCE(SUM(p.amount - p.refunded_amount), 0) ' . PAYMENT_FROM . ' WHERE ' . PAYMENT_COUNTED_SQL
                         . ($where ? ' AND ' . implode(' AND ', $where) : ''));
    $net->execute($params);
    $netRevenue = $net->fetchColumn();

    $cnt = $pdo->prepare('SELECT COUNT(*) ' . PAYMENT_FROM . " {$whereSql}");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();
    [$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
    $list = $pdo->prepare('SELECT p.*, r.card_type, m.member_code, m.full_name ' . PAYMENT_FROM
                          . " {$whereSql} ORDER BY p.id DESC LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}");
    $list->execute($params);
    $rows = $list->fetchAll();
}

// ------------------------------------------------------------ reconciliation
if ($tab === 'reconcile') {
    $results = [];
    foreach (reconciliation_checks() as $key => [$title, $why, $cond]) {
        $s = $pdo->query('SELECT p.id, p.amount, p.status, p.verification_status, p.gateway_order_id, p.gateway_transaction_id,
                                 COALESCE(p.payment_date, p.created_at) AS date, m.member_code, m.full_name ' . PAYMENT_FROM
                         . " WHERE {$cond} ORDER BY p.id DESC LIMIT 50");
        $results[$key] = [$title, $why, $s->fetchAll()];
    }
    $regsWithoutPayment = $pdo->query(REGISTRATION_WITHOUT_PAYMENT_SQL)->fetchAll();
}

// ------------------------------------------------------------ revenue
if ($tab === 'revenue') {
    $group = in_array(get('group'), ['day', 'month', 'year'], true) ? get('group') : 'month';
    $fmt = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'][$group];
    $from = get('from') !== '' && DateTime::createFromFormat('!Y-m-d', get('from')) ? get('from') : date('Y-01-01');
    $to   = get('to') !== '' && DateTime::createFromFormat('!Y-m-d', get('to')) ? get('to') : date('Y-m-d');
    // One count and amount column per card series (from the Card Plans).
    $seriesCols = [];
    foreach (card_series($pdo) as $type => $label) {
        $q = $pdo->quote($type);
        $k = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($type)), 0, 30);
        $seriesCols[$k] = [$label, "SUM(r.card_type = {$q}) AS `c_{$k}`, COALESCE(SUM(CASE WHEN r.card_type = {$q} THEN p.amount END), 0) AS `a_{$k}`"];
    }
    $s = $pdo->prepare(
        "SELECT DATE_FORMAT(COALESCE(p.payment_date, p.created_at), '{$fmt}') AS period,
                " . implode(', ', array_column($seriesCols, 1)) . ",
                COUNT(*) AS payments, COALESCE(SUM(p.amount), 0) AS gross, COALESCE(SUM(p.refunded_amount), 0) AS refunds,
                COALESCE(SUM(p.amount - p.refunded_amount), 0) AS net
         " . PAYMENT_FROM . ' WHERE ' . PAYMENT_COUNTED_SQL . '
           AND COALESCE(p.payment_date, p.created_at) BETWEEN ? AND ?
         GROUP BY period ORDER BY period'
    );
    $s->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
    $revenue = $s->fetchAll();
    if (get('export') === 'csv') {
        admin_audit($pdo, 'export_revenue', 'payments', null, "Revenue by {$group}, {$from} to {$to}");
        send_csv("aapla-sarthi-revenue-{$from}-to-{$to}.csv",
            ['Period', ...array_merge(...array_map(fn($c) => [$c[0] . ' cards', $c[0] . ' amount'], array_values($seriesCols))), 'Payments', 'Gross', 'Refunds', 'Net'], $revenue);
    }
}

$pendingCashRows = [];
if ($tab === 'cash_pending') {
    $pendingCashRows = admin_pending_cash_payments($pdo);
}
$pendingCashCount = admin_pending_cash_count($pdo);

$recCount = 0;
foreach (reconciliation_checks() as [, , $cond]) {
    $recCount += (int) $pdo->query('SELECT COUNT(*) ' . PAYMENT_FROM . " WHERE {$cond}")->fetchColumn();
}
$recCount += count($pdo->query(REGISTRATION_WITHOUT_PAYMENT_SQL)->fetchAll());

$pageTitle = 'Payments';
$active = 'payments';
require __DIR__ . '/includes/layout_top.php';
?>
<nav class="tabs" aria-label="Payments">
  <a href="payments.php" class="<?= $tab === 'list' ? 'active' : '' ?>">Payments</a>
  <a href="payments.php?tab=cash_pending" class="<?= $tab === 'cash_pending' ? 'active' : '' ?>">Cash Approvals
    <?php if ($pendingCashCount): ?><span class="count"><?= $pendingCashCount ?></span><?php endif; ?></a>
  <a href="payments.php?tab=reconcile" class="<?= $tab === 'reconcile' ? 'active' : '' ?>">Reconciliation
    <?php if ($recCount): ?><span class="count"><?= $recCount ?> to check</span><?php endif; ?></a>
  <a href="payments.php?tab=revenue" class="<?= $tab === 'revenue' ? 'active' : '' ?>">Revenue</a>
</nav>

<?php if ($tab === 'list'): ?>
<p class="hint" style="margin-top:-.5rem">Online Razorpay payments are verified automatically with the gateway. Vendor Cash and Cash-Vendor payments remain pending until independently verified by an Admin under <a href="payments.php?tab=cash_pending">Cash Approvals</a>.</p>
<div class="stats">
  <?php foreach (['successful' => 'Successful', 'pending' => 'Pending', 'failed' => 'Failed', 'refunded' => 'Refunded'] as $st => $label): $b = $byStatus[$st] ?? ['n' => 0, 'total' => 0]; ?>
    <a class="stat<?= $st === 'pending' && $b['n'] ? ' attn' : '' ?>" href="<?= e(qs(['status' => $st, 'page' => null])) ?>"><b><?= (int) $b['n'] ?></b><span><?= e($label) ?> · <?= e(rupees($b['total'])) ?></span></a>
  <?php endforeach; ?>
  <div class="stat"><b><?= e(rupees($netRevenue)) ?></b><span>Net revenue (verified, after refunds)</span></div>
</div>

<form class="filters" method="get">
  <div><label for="status">Status</label><select id="status" name="status"><option value="">All</option>
    <?php foreach (PAYMENT_STATUSES as $s): ?><option value="<?= e($s) ?>" <?= get('status') === $s ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_', ' ', $s))) ?></option><?php endforeach; ?></select></div>
  <div><label for="verification">Verification</label><select id="verification" name="verification"><option value="">All</option>
    <?php foreach (VERIFICATION_STATUSES as $s): ?><option value="<?= e($s) ?>" <?= get('verification') === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option><?php endforeach; ?></select></div>
  <div><label for="refund">Refund</label><select id="refund" name="refund"><option value="">All</option>
    <?php foreach (REFUND_STATUSES as $s): ?><option value="<?= e($s) ?>" <?= get('refund') === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option><?php endforeach; ?></select></div>
  <div><label for="card">Card</label><select id="card" name="card"><option value="">All</option>
    <?php foreach (card_series($pdo) as $type => $label): ?><option value="<?= e($type) ?>" <?= get('card') === $type ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e(get('from')) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e(get('to')) ?>"></div>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e(get('q')) ?>" placeholder="Order / transaction ID, member"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No payments found.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Date</th><th>Member</th><th>Card</th><th>Amount</th><th>Order / Transaction</th><th>Status</th><th>Verification</th><th>Refund</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $p): ?>
      <tr>
        <td data-label="Date"><?= e(date('d M Y, H:i', strtotime($p['payment_date'] ?? $p['created_at']))) ?></td>
        <td data-label="Member"><?= $p['member_code'] ? e($p['member_code']) . '<span class="sub">' . e($p['full_name']) . '</span>' : '—' ?></td>
        <td data-label="Card"><?= e(ucfirst((string) ($p['card_type'] ?? '—'))) ?></td>
        <td data-label="Amount" class="num"><?= e(rupees($p['amount'])) ?></td>
        <td data-label="Order / Txn"><code style="font-size:.78rem"><?= e($p['gateway_order_id'] ?? '—') ?></code><span class="sub"><?= e($p['gateway_transaction_id'] ?? 'no transaction ID') ?></span></td>
        <td data-label="Status"><?= payment_status_badge($p['status']) ?></td>
        <td data-label="Verification"><?= payment_status_badge($p['verification_status']) ?></td>
        <td data-label="Refund"><?= payment_status_badge($p['refund_status']) ?></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="payments.php?id=<?= (int) $p['id'] ?>">Details</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> payments</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'cash_pending'): ?>
<p class="hint" style="margin-top:-.5rem">Pending Vendor Cash and Cash-Vendor payments stay unverified (and cards inactive with zero commission) until independently verified and approved below by an authorized Admin.</p>
<div class="table-wrap">
  <?php if (!$pendingCashRows): ?>
    <div class="alert alert-success">No pending Vendor cash payments require approval.</div>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Submitted</th><th>Member / Reg</th><th>Vendor</th><th>Card &amp; Amount</th><th>Reference</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($pendingCashRows as $cp): ?>
      <tr>
        <td data-label="Submitted"><?= e(date('d M Y, H:i', strtotime((string) ($cp['registration_date'] ?: $cp['created_at'])))) ?></td>
        <td data-label="Member / Reg">
          <strong><?= e((string) $cp['member_code']) ?></strong> · <?= e((string) $cp['full_name']) ?>
          <span class="sub">Reg #<?= (int) $cp['registration_id'] ?> · <?= e((string) ($cp['mobile'] ?? '')) ?></span>
        </td>
        <td data-label="Vendor">
          <?= !empty($cp['vendor_code']) ? e((string) $cp['vendor_code']) : ('Vendor #' . (int) ($cp['vendor_id'] ?? 0)) ?>
          <?php if (!empty($cp['vendor_business_name'])): ?><span class="sub"><?= e((string) $cp['vendor_business_name']) ?></span><?php endif; ?>
        </td>
        <td data-label="Card &amp; Amount">
          <?= e(ucfirst((string) $cp['card_type'])) ?> card · <strong><?= e(rupees($cp['amount'])) ?></strong>
        </td>
        <td data-label="Reference">
          <code style="font-size:.78rem"><?= e((string) ($cp['gateway_order_id'] ?? '—')) ?></code>
          <span class="sub"><?= e((string) $cp['gateway']) ?><?= !empty($cp['gateway_transaction_id']) ? (' · ' . (string) $cp['gateway_transaction_id']) : '' ?></span>
        </td>
        <td data-label="Status"><?= payment_status_badge((string) $cp['status']) ?> <?= payment_status_badge((string) $cp['verification_status']) ?></td>
        <td data-label="Action" style="white-space:nowrap;">
          <form method="post" action="payments.php" style="display:inline;" onsubmit="return confirm('Approve cash payment of <?= e(rupees($cp['amount'])) ?> for <?= e((string) $cp['member_code']) ?>?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="approve_cash">
            <input type="hidden" name="payment_id" value="<?= (int) $cp['id'] ?>">
            <button type="submit" class="btn btn-sm btn-blue">Approve Cash Payment</button>
          </form>
          <a class="btn btn-sm btn-light" href="payments.php?id=<?= (int) $cp['id'] ?>">Details</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'reconcile'): ?>
<p class="hint" style="margin-top:-.5rem">Automatic checks that compare payments, gateway verification, registrations and refunds. Anything listed here needs checking with the gateway dashboard.</p>
<?php if (!$recCount): ?><div class="alert alert-success">Everything matches. No payments need attention.</div><?php endif; ?>
<?php foreach ($results as [$title, $why, $items]): if (!$items) continue; ?>
  <section class="card">
    <h2><?= e($title) ?> <span class="badge badge-pending"><?= count($items) ?></span></h2>
    <p class="hint"><?= e($why) ?></p>
    <div class="table-wrap"><table class="stack">
      <thead><tr><th>Date</th><th>Member</th><th>Amount</th><th>Order / Transaction</th><th>Status</th><th>Verification</th><th></th></tr></thead>
      <tbody><?php foreach ($items as $p): ?>
        <tr><td data-label="Date"><?= e(date('d M Y, H:i', strtotime($p['date']))) ?></td>
          <td data-label="Member"><?= $p['member_code'] ? e($p['member_code'] . ' – ' . $p['full_name']) : '—' ?></td>
          <td data-label="Amount" class="num"><?= e(rupees($p['amount'])) ?></td>
          <td data-label="Order / Txn"><code style="font-size:.78rem"><?= e($p['gateway_order_id'] ?? '—') ?></code><span class="sub"><?= e($p['gateway_transaction_id'] ?? 'no transaction ID') ?></span></td>
          <td data-label="Status"><?= payment_status_badge($p['status']) ?></td><td data-label="Verification"><?= payment_status_badge($p['verification_status']) ?></td>
          <td data-label=""><a class="btn btn-sm btn-light" href="payments.php?id=<?= (int) $p['id'] ?>">Details</a></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
<?php endforeach; ?>
<?php if ($regsWithoutPayment): ?>
  <section class="card">
    <h2>Registration successful without a verified payment <span class="badge badge-pending"><?= count($regsWithoutPayment) ?></span></h2>
    <p class="hint">A paid registration was completed, but no verified successful payment is linked to it.</p>
    <div class="table-wrap"><table class="stack">
      <thead><tr><th>Registered</th><th>Member</th><th>Card</th><th>Amount</th><th>Registration</th></tr></thead>
      <tbody><?php foreach ($regsWithoutPayment as $r): ?>
        <tr><td data-label="Registered"><?= e(date('d M Y, H:i', strtotime($r['registration_date']))) ?></td>
          <td data-label="Member"><?= $r['member_code'] ? e($r['member_code'] . ' – ' . $r['full_name']) : '—' ?></td>
          <td data-label="Card"><?= e(ucfirst($r['card_type'])) ?></td><td data-label="Amount" class="num"><?= e(rupees($r['amount'])) ?></td>
          <td data-label="Registration">#<?= (int) $r['id'] ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'revenue'): ?>
<p class="hint" style="margin-top:-.5rem">Registration revenue from verified payments only. Refunds are subtracted.</p>
<form class="filters" method="get">
  <input type="hidden" name="tab" value="revenue">
  <div><label for="group">Show by</label><select id="group" name="group">
    <?php foreach (['day' => 'Day', 'month' => 'Month', 'year' => 'Year'] as $g => $label): ?><option value="<?= $g ?>" <?= $group === $g ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
  <div><label for="rfrom">From</label><input id="rfrom" name="from" type="date" value="<?= e($from) ?>"></div>
  <div><label for="rto">To</label><input id="rto" name="to" type="date" value="<?= e($to) ?>"></div>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['tab' => 'revenue', 'group' => $group, 'from' => $from, 'to' => $to, 'export' => 'csv'])) ?>">Export CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$revenue): ?>
    <p class="empty">No verified payments in this period.</p>
  <?php else: $t = array_fill_keys(array_diff(array_keys($revenue[0]), ['period']), 0); ?>
  <table class="stack">
    <thead><tr><th>Period</th><?php foreach ($seriesCols as [$label]): ?><th><?= e($label) ?></th><?php endforeach; ?><th>Payments</th><th>Gross</th><th>Refunds</th><th>Net</th></tr></thead>
    <tbody>
    <?php foreach ($revenue as $r): foreach ($t as $k => $_) { $t[$k] += $r[$k]; } ?>
      <tr><td data-label="Period"><b><?= e($r['period']) ?></b></td>
        <?php foreach ($seriesCols as $k => [$label]): ?><td data-label="<?= e($label) ?>" class="num"><?= (int) $r["c_{$k}"] ?> · <?= e(rupees($r["a_{$k}"])) ?></td><?php endforeach; ?>
        <td data-label="Payments" class="num"><?= (int) $r['payments'] ?></td>
        <td data-label="Gross" class="num"><?= e(rupees($r['gross'])) ?></td>
        <td data-label="Refunds" class="num"><?= e(rupees($r['refunds'])) ?></td>
        <td data-label="Net" class="num"><b><?= e(rupees($r['net'])) ?></b></td></tr>
    <?php endforeach; ?>
      <tr style="background:var(--blue-soft)"><td data-label="Period"><b>Total</b></td>
        <?php foreach ($seriesCols as $k => [$label]): ?><td data-label="<?= e($label) ?>" class="num"><?= (int) $t["c_{$k}"] ?> · <?= e(rupees($t["a_{$k}"])) ?></td><?php endforeach; ?>
        <td data-label="Payments" class="num"><?= (int) $t['payments'] ?></td>
        <td data-label="Gross" class="num"><?= e(rupees($t['gross'])) ?></td>
        <td data-label="Refunds" class="num"><?= e(rupees($t['refunds'])) ?></td>
        <td data-label="Net" class="num"><b><?= e(rupees($t['net'])) ?></b></td></tr>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
