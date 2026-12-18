<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/commissions_lib.php';
require __DIR__ . '/includes/payments_lib.php';   // rupees(), payment_status_badge(), send_csv()
$me = require_admin();

/*
 * Commission Management (brief 13-E and section 21): distributor and vendor commission,
 * the rates used to calculate them, the commission ledger, paid / pending amounts and
 * payment status, payouts with date and reference, adjustments with an audit trail,
 * and date-wise reports with export.
 * Central tables: commission_rules, commission_ledger, commission_payouts.
 */
$tab = in_array(get('tab'), ['ledger', 'distributors', 'vendors', 'rules', 'reports'], true) ? get('tab') : 'ledger';
$statuses = commission_statuses($pdo);

// ------------------------------------------------------------ actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $id = (int) post('id');
    $reason = mb_substr(post('reason'), 0, 300);
    $back = 'commissions.php?id=' . $id;
    $notifyEvent = null;
    try {
        // ---- commission rates
        if ($action === 'add_rule' || $action === 'edit_rule') {
            $back = 'commissions.php?tab=rules';
            $percent = post('commission_percent');
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) || (float) $percent > 100) {
                throw new RuntimeException('Commission % must be between 0 and 100, with up to 2 decimals.');
            }
            $percent = number_format((float) $percent, 2, '.', '');
            $from = valid_ymd(post('effective_from')) ?? throw new RuntimeException('Enter a valid "effective from" date.');
            $to = post('effective_to') === '' ? null : (valid_ymd(post('effective_to')) ?? throw new RuntimeException('Enter a valid "effective to" date.'));
            if ($to !== null && $to < $from) {
                throw new RuntimeException('"Effective to" cannot be before "effective from".');
            }
            $activeFlag = post('is_active') === '1' ? 1 : 0;

            if ($action === 'add_rule') {
                $recipient = post('recipient_type');
                $txn = post('transaction_type');
                if (!isset(COMMISSION_RECIPIENTS[$recipient], COMMISSION_TRANSACTIONS[$txn])) {
                    throw new RuntimeException('Choose who earns the commission and on which transaction.');
                }
                $pdo->prepare('INSERT INTO commission_rules (recipient_type, transaction_type, commission_percent, is_active, effective_from, effective_to)
                               VALUES (?, ?, ?, ?, ?, ?)')->execute([$recipient, $txn, $percent, $activeFlag, $from, $to]);
                $ruleId = (int) $pdo->lastInsertId();
                admin_audit($pdo, 'add_commission_rule', 'commission_rules', $ruleId,
                    COMMISSION_RECIPIENTS[$recipient] . ' commission on ' . strtolower(COMMISSION_TRANSACTIONS[$txn]), null,
                    ['Commission %' => $percent, 'Effective from' => $from, 'Effective to' => $to ?? '', 'Active' => $activeFlag ? 'Yes' : 'No']);
                flash('success', 'Commission rate added.');
            } else {
                $s = $pdo->prepare('SELECT r.*, (SELECT COUNT(*) FROM commission_ledger c WHERE c.commission_rule_id = r.id) AS used
                                    FROM commission_rules r WHERE r.id = ?');
                $s->execute([(int) post('rule_id')]);
                $rule = $s->fetch() ?: throw new RuntimeException('Rate not found.');
                if ($rule['used'] > 0 && ((float) $rule['commission_percent'] !== (float) $percent || $rule['effective_from'] !== $from)) {
                    throw new RuntimeException('This rate is already used by ' . $rule['used'] . ' ledger entries, so its % and start date cannot change. Set an end date and add a new rate instead.');
                }
                [$before, $after] = changed_fields(
                    ['p' => $rule['commission_percent'], 'f' => $rule['effective_from'], 't' => (string) $rule['effective_to'], 'a' => $rule['is_active'] ? 'Yes' : 'No'],
                    ['p' => $percent, 'f' => $from, 't' => (string) $to, 'a' => $activeFlag ? 'Yes' : 'No'],
                    ['p' => 'Commission %', 'f' => 'Effective from', 't' => 'Effective to', 'a' => 'Active']
                );
                if (!$after) {
                    flash('info', 'No changes to save.');
                } else {
                    $pdo->prepare('UPDATE commission_rules SET commission_percent = ?, effective_from = ?, effective_to = ?, is_active = ? WHERE id = ?')
                        ->execute([$percent, $from, $to, $activeFlag, $rule['id']]);
                    admin_audit($pdo, 'edit_commission_rule', 'commission_rules', $rule['id'],
                        COMMISSION_RECIPIENTS[$rule['recipient_type']] . ' commission on ' . strtolower(COMMISSION_TRANSACTIONS[$rule['transaction_type']]),
                        $before, $after);
                    flash('success', 'Commission rate updated.');
                }
            }
            redirect($back);
        }

        // ---- ledger entries (each change locks the entry so two admins cannot pay it twice)
        $pdo->beginTransaction();
        if ($action === 'cancel_payout') {
            $ps = $pdo->prepare('SELECT * FROM commission_payouts WHERE id = ? FOR UPDATE');
            $ps->execute([(int) post('payout_id')]);
            $payout = $ps->fetch() ?: throw new RuntimeException('Payout not found.');
            $id = (int) $payout['commission_id'];
            $back = 'commissions.php?id=' . $id;
        }
        $ls = $pdo->prepare('SELECT * FROM commission_ledger WHERE id = ? FOR UPDATE');
        $ls->execute([$id]);
        $c = $ls->fetch() ?: throw new RuntimeException('Commission entry not found.');
        $amount = (float) $c['commission_amount'];
        $paid = (float) $c['paid_amount'];
        $pending = (float) $c['pending_amount'];
        $closed = in_array($c['status'], ['cancelled', 'reversed'], true);

        switch ($action) {
            case 'status':
                $to = post('to');
                if (!in_array($to, commission_next_statuses($pdo, $c['status'], $paid), true)) {
                    throw new RuntimeException('That status change is not allowed for this entry.');
                }
                if (in_array($to, ['cancelled', 'reversed'], true) && $reason === '') {
                    throw new RuntimeException('Enter a reason. It is saved in the audit trail.');
                }
                $payState = $to === 'cancelled' ? 'cancelled' : $c['payment_status'];
                $pdo->prepare('UPDATE commission_ledger SET status = ?, payment_status = ? WHERE id = ?')->execute([$to, $payState, $id]);
                [$before, $after] = changed_fields(['s' => $c['status'], 'p' => $c['payment_status']], ['s' => $to, 'p' => $payState],
                    ['s' => 'Status', 'p' => 'Payment status']);
                admin_audit($pdo, 'commission_status', 'commission_ledger', $id, $reason !== '' ? "Reason: {$reason}" : null, $before, $after);
                $notifyEvent = [
                    'title' => 'Commission Status Updated',
                    'msg'   => 'Commission entry ' . ($c['commission_key'] ?: ('#' . $id)) . ' (₹' . number_format($amount, 2) . ') status changed to ' . ucfirst($to) . ($reason !== '' ? ". Reason: {$reason}" : '.'),
                    'email_type' => 'commission_status',
                    'ref'   => (string) ($c['commission_key'] ?: ('COM-' . $id)),
                ];
                flash('success', 'Status changed to ' . ucfirst($to) . '.');
                break;

            case 'payout':
                if (!in_array($c['status'], ['approved', 'payable'], true)) {
                    throw new RuntimeException('Only approved entries can be paid. Approve the entry first.');
                }
                $pay = money_input(post('amount')) ?? throw new RuntimeException('Enter a valid payout amount.');
                if ((float) $pay <= 0) throw new RuntimeException('Payout amount must be more than zero.');
                if ((float) $pay > $pending + 0.001) {
                    throw new RuntimeException('Payout cannot be more than the pending amount (' . rupees($pending) . ').');
                }
                $date = valid_ymd(post('payout_date')) ?? throw new RuntimeException('Enter the payout date.');
                if ($date > date('Y-m-d')) throw new RuntimeException('Payout date cannot be in the future.');
                $ref = mb_substr(trim(post('payout_reference')), 0, 100);
                if ($ref === '') throw new RuntimeException('Enter the payment reference (UTR, cheque or transaction number).');
                $dup = $pdo->prepare("SELECT COUNT(*) FROM commission_payouts WHERE commission_id = ? AND payout_reference = ? AND payout_status = 'paid'");
                $dup->execute([$id, $ref]);
                if ($dup->fetchColumn() > 0) {
                    throw new RuntimeException("A payout with reference {$ref} is already recorded for this entry.");
                }
                $pdo->prepare("INSERT INTO commission_payouts (commission_id, payout_amount, payout_status, payout_reference, payout_date, processed_by, notes)
                               VALUES (?, ?, 'paid', ?, ?, ?, ?)")
                    ->execute([$id, $pay, $ref, $date . ' 00:00:00', $me['id'], mb_substr(post('notes'), 0, 500) ?: null]);
                $payoutId = (int) $pdo->lastInsertId();
                $newPaid = number_format($paid + (float) $pay, 2, '.', '');
                $payState = commission_payment_state($amount, (float) $newPaid);
                $newStatus = $payState === 'paid' ? 'paid' : $c['status'];
                $pdo->prepare('UPDATE commission_ledger SET paid_amount = ?, payment_status = ?, status = ?, payment_reference = ? WHERE id = ?')
                    ->execute([$newPaid, $payState, $newStatus, $ref, $id]);
                [$before, $after] = changed_fields(
                    ['paid' => $c['paid_amount'], 'ps' => $c['payment_status'], 's' => $c['status']],
                    ['paid' => $newPaid, 'ps' => $payState, 's' => $newStatus],
                    ['paid' => 'Paid amount', 'ps' => 'Payment status', 's' => 'Status']);
                admin_audit($pdo, 'commission_payout', 'commission_ledger', $id,
                    "Payout #{$payoutId} of " . rupees($pay) . " on {$date}, reference {$ref}", $before, $after);
                $notifyEvent = [
                    'title' => 'Commission Payout Recorded',
                    'msg'   => 'A payout of ' . rupees($pay) . " (Ref: {$ref}, Date: {$date}) has been recorded for commission entry " . ($c['commission_key'] ?: ('#' . $id)) . '.',
                    'email_type' => 'commission_payout',
                    'ref'   => (string) ($c['commission_key'] ?: $ref),
                ];
                flash('success', 'Payout of ' . rupees($pay) . ' recorded.');
                break;

            case 'cancel_payout':
                if ($payout['payout_status'] !== 'paid') throw new RuntimeException('Only a recorded (paid) payout can be cancelled.');
                if ($closed) throw new RuntimeException('This entry is ' . $c['status'] . '. Its payouts cannot be changed.');
                if ($reason === '') throw new RuntimeException('Enter a reason for cancelling the payout.');
                $pdo->prepare("UPDATE commission_payouts SET payout_status = 'cancelled', notes = CONCAT_WS('\n', notes, ?) WHERE id = ?")
                    ->execute(['Cancelled: ' . $reason, $payout['id']]);
                $newPaid = number_format(max(0, $paid - (float) $payout['payout_amount']), 2, '.', '');
                $payState = commission_payment_state($amount, (float) $newPaid);
                $newStatus = $c['status'] === 'paid' ? commission_open_status($pdo) : $c['status'];
                $lastRef = $pdo->prepare("SELECT payout_reference FROM commission_payouts WHERE commission_id = ? AND payout_status = 'paid' ORDER BY payout_date DESC, id DESC LIMIT 1");
                $lastRef->execute([$id]);
                $pdo->prepare('UPDATE commission_ledger SET paid_amount = ?, payment_status = ?, status = ?, payment_reference = ? WHERE id = ?')
                    ->execute([$newPaid, $payState, $newStatus, $lastRef->fetchColumn() ?: null, $id]);
                [$before, $after] = changed_fields(
                    ['paid' => $c['paid_amount'], 'ps' => $c['payment_status'], 's' => $c['status']],
                    ['paid' => $newPaid, 'ps' => $payState, 's' => $newStatus],
                    ['paid' => 'Paid amount', 'ps' => 'Payment status', 's' => 'Status']);
                admin_audit($pdo, 'commission_payout_cancelled', 'commission_ledger', $id,
                    "Payout #{$payout['id']} of " . rupees($payout['payout_amount']) . " (reference {$payout['payout_reference']}) cancelled. Reason: {$reason}",
                    $before, $after);
                $notifyEvent = [
                    'title' => 'Commission Payout Cancelled',
                    'msg'   => 'Payout of ' . rupees($payout['payout_amount']) . " (Ref: {$payout['payout_reference']}) for commission " . ($c['commission_key'] ?: ('#' . $id)) . " was cancelled. Reason: {$reason}",
                    'email_type' => 'commission_payout_cancelled',
                    'ref'   => (string) ($c['commission_key'] ?: ('COM-' . $id)),
                ];
                flash('success', 'Payout cancelled.');
                break;

            case 'adjust':
                if ($closed) throw new RuntimeException('This entry is ' . $c['status'] . ' and cannot be adjusted.');
                if ($reason === '') throw new RuntimeException('Enter a reason for the adjustment. It is saved in the audit trail.');
                $new = money_input(post('amount')) ?? throw new RuntimeException('Enter a valid commission amount.');
                if ((float) $new < $paid - 0.001) {
                    throw new RuntimeException('The commission cannot be less than the amount already paid (' . rupees($paid) . '). Cancel a payout first if it was wrong.');
                }
                if ((float) $new === $amount) {
                    $pdo->rollBack();
                    flash('info', 'No changes to save.');
                    redirect($back);
                }
                $payState = commission_payment_state((float) $new, $paid);
                $newStatus = $c['status'];
                if ($paid > 0 && $payState === 'paid') {
                    $newStatus = 'paid';
                } elseif ($c['status'] === 'paid') {
                    $newStatus = commission_open_status($pdo);
                }
                $pdo->prepare('UPDATE commission_ledger SET commission_amount = ?, payment_status = ?, status = ? WHERE id = ?')
                    ->execute([$new, $payState, $newStatus, $id]);
                [$before, $after] = changed_fields(
                    ['a' => $c['commission_amount'], 'ps' => $c['payment_status'], 's' => $c['status']],
                    ['a' => $new, 'ps' => $payState, 's' => $newStatus],
                    ['a' => 'Commission amount', 'ps' => 'Payment status', 's' => 'Status']);
                admin_audit($pdo, 'commission_adjustment', 'commission_ledger', $id, "Reason: {$reason}", $before, $after);
                $notifyEvent = [
                    'title' => 'Commission Amount Adjusted',
                    'msg'   => 'Commission entry ' . ($c['commission_key'] ?: ('#' . $id)) . ' was adjusted to ' . rupees($new) . ". Reason: {$reason}",
                    'email_type' => 'commission_adjustment',
                    'ref'   => (string) ($c['commission_key'] ?: ('COM-' . $id)),
                ];
                flash('success', 'Commission adjusted to ' . rupees($new) . '.');
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
        $pdo->commit();
        if ($notifyEvent !== null && isset($c)) {
            $recSql = $c['recipient_type'] === 'distributor'
                ? 'SELECT d.user_id, COALESCE(u.email, d.email) AS email, d.name AS name FROM distributors d LEFT JOIN users u ON u.id = d.user_id WHERE d.id = ? LIMIT 1'
                : 'SELECT v.user_id, COALESCE(u.email, v.email) AS email, COALESCE(v.business_name, v.contact_person) AS name FROM vendors v LEFT JOIN users u ON u.id = v.user_id WHERE v.id = ? LIMIT 1';
            $recId = $c['recipient_type'] === 'distributor' ? (int) ($c['distributor_id'] ?? 0) : (int) ($c['vendor_id'] ?? 0);
            if ($recId > 0) {
                $rs = $pdo->prepare($recSql);
                $rs->execute([$recId]);
                if ($rec = $rs->fetch()) {
                    $recUid = !empty($rec['user_id']) ? (int) $rec['user_id'] : null;
                    if ($recUid && function_exists('notifications_safe_notify')) {
                        notifications_safe_notify($pdo, $recUid, $notifyEvent['title'], $notifyEvent['msg'], 'commission', $notifyEvent['ref'], false);
                    }
                    if (!empty($rec['email']) && function_exists('send_logged_email')) {
                        send_logged_email($pdo, (string) $rec['email'], (string) ($rec['name'] ?? ''), $notifyEvent['title'] . ' - Aapla Sarthi', "Hello " . ($rec['name'] ?: 'Partner') . ",\n\n" . $notifyEvent['msg'] . "\n\nRegards,\nAapla Sarthi", $notifyEvent['email_type'], $recUid);
                    }
                }
            }
        }
    } catch (PDOException $ex) {   // before RuntimeException: PDOException is a RuntimeException
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($ex->getCode() !== '23000' && $ex->getCode() !== 'HY000') {
            throw $ex;
        }
        flash('error', str_contains($ex->getMessage(), 'uk_commission_rule')
            ? 'A rate for this recipient and transaction already starts on that date. Edit that rate instead.'
            : 'The database refused this change. Check the amounts.');
    } catch (RuntimeException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $ex->getMessage());
    }
    redirect($back);
}

$dt = fn($v) => $v ? date('d M Y, H:i', strtotime($v)) : '—';
$day = fn($v) => $v ? date('d M Y', strtotime($v)) : '—';
$recipientCell = fn(array $c) => '<b>' . e($c['recipient_code'] ?? '—') . '</b><span class="sub">' . e(COMMISSION_RECIPIENTS[$c['recipient_type']]) . ' · ' . e($c['recipient_name'] ?? '') . '</span>';

// ------------------------------------------------------------ entry detail
if (get('id') !== '') {
    $c = load_commission($pdo, (int) get('id'));
    if (!$c) {
        flash('error', 'Commission entry not found.');
        redirect('commissions.php');
    }
    $paid = (float) $c['paid_amount'];
    $closed = in_array($c['status'], ['cancelled', 'reversed'], true);
    $next = commission_next_statuses($pdo, $c['status'], $paid);
    $byRate = commission_by_rate($c['commissionable_amount'], $c['commission_percent']);
    $calcBy = null;
    if ($c['calculated_by']) {
        $u = $pdo->prepare('SELECT COALESCE(email, mobile) FROM users WHERE id = ?');
        $u->execute([$c['calculated_by']]);
        $calcBy = $u->fetchColumn() ?: null;
    }
    $ps = $pdo->prepare('SELECT * FROM commission_payouts WHERE commission_id = ? ORDER BY payout_date DESC, id DESC');
    $ps->execute([$c['id']]);
    $payouts = $ps->fetchAll();
    $hs = $pdo->prepare("SELECT a.*, COALESCE(u.email, u.mobile) AS who FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                         WHERE a.module = 'commission_ledger' AND a.record_id = ? ORDER BY a.id DESC");
    $hs->execute([(string) $c['id']]);
    $history = $hs->fetchAll();
    $sourceProblem = $c['source_payment_id'] && ($c['pay_verification'] !== 'verified'
        || !in_array($c['pay_status'], ['successful', 'partially_refunded'], true) || $c['pay_refund'] === 'completed');

    $pageTitle = 'Commission entry #' . $c['id'];
    $active = 'commissions';
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="commissions.php">← Commission ledger</a></p>
    <section class="card">
      <div style="display:flex;flex-wrap:wrap;gap:1rem;justify-content:space-between;align-items:center">
        <div><?= $recipientCell($c) ?></div>
        <div><?= commission_badge($c['status']) ?> · Payment <?= commission_badge($c['payment_status']) ?></div>
      </div>
      <?php if ($sourceProblem): ?>
        <div class="alert alert-error" style="margin:.75rem 0 0">The source payment is not a verified successful payment, or it was refunded. Check it before approving or paying this commission.</div>
      <?php endif; ?>
    </section>
    <div class="grid-2">
      <section class="card">
        <h2>Calculation</h2>
        <dl class="kv">
          <dt>Transaction</dt><dd><?= e(COMMISSION_SOURCES[$c['source_type']] ?? $c['source_type']) ?></dd>
          <?php if ($c['source_payment_id']): ?>
            <dt>Payment</dt><dd><a href="payments.php?id=<?= (int) $c['source_payment_id'] ?>"><?= e($c['gateway_transaction_id'] ?: '#' . $c['source_payment_id']) ?></a>
              <?= payment_status_badge((string) $c['pay_status']) ?> <?= payment_status_badge((string) $c['pay_verification']) ?></dd>
          <?php endif; ?>
          <?php if ($c['member_code']): ?><dt>Member</dt><dd><?= e($c['member_code'] . ' · ' . $c['member_name']) ?></dd><?php endif; ?>
          <?php if ($c['source_discount_id']): ?><dt>Discount entry</dt><dd>#<?= (int) $c['source_discount_id'] ?></dd><?php endif; ?>
          <dt>Commissionable amount</dt><dd><?= e(rupees($c['commissionable_amount'])) ?></dd>
          <dt>Rate</dt><dd><?= e($c['commission_percent']) ?>%<?= $c['commission_rule_id'] ? ' (rate #' . (int) $c['commission_rule_id'] . ')' : '' ?></dd>
          <dt>Commission</dt><dd><b><?= e(rupees($c['commission_amount'])) ?></b>
            <?php if (abs($byRate - (float) $c['commission_amount']) > 0.004): ?><span class="sub">Adjusted. By rate: <?= e(rupees($byRate)) ?></span><?php endif; ?></dd>
          <dt>Paid</dt><dd><?= e(rupees($c['paid_amount'])) ?></dd>
          <dt>Pending</dt><dd><b><?= e(rupees($c['pending_amount'])) ?></b></dd>
          <dt>Payment reference</dt><dd><?= e($c['payment_reference'] ?? '—') ?></dd>
          <dt>Calculated</dt><dd><?= e($dt($c['calculation_date'])) ?><?= $calcBy ? ' by ' . e($calcBy) : '' ?></dd>
        </dl>
      </section>
      <section class="card">
        <h2>Actions</h2>
        <?php if (!$next && $closed): ?><p class="empty">This entry is <?= e($c['status']) ?>. No further changes.</p><?php endif; ?>
        <?php if ($next): ?>
          <form method="post" style="margin-bottom:1rem"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <div class="form-grid">
              <div><label for="to">Change status to</label><select id="to" name="to">
                <?php foreach ($next as $n): ?><option value="<?= e($n) ?>"><?= e(ucfirst($n)) ?></option><?php endforeach; ?></select></div>
              <div><label for="reason">Reason <span class="hint">(needed to cancel or reverse)</span></label><input id="reason" name="reason" type="text" maxlength="300"></div>
            </div>
            <button class="btn btn-sm btn-primary" type="submit" style="margin-top:.6rem">Change status</button>
          </form>
        <?php endif; ?>
        <?php if (in_array($c['status'], ['approved', 'payable'], true) && (float) $c['pending_amount'] > 0): ?>
          <details class="more" open>
            <summary>Record a payout</summary>
            <form method="post" style="margin-top:.5rem"><?= csrf_field() ?><input type="hidden" name="action" value="payout"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <div class="form-grid">
                <div><label>Amount (₹) <span class="req">*</span></label><input name="amount" type="number" min="0.01" step="0.01" max="<?= e($c['pending_amount']) ?>" required value="<?= e($c['pending_amount']) ?>"></div>
                <div><label>Payout date <span class="req">*</span></label><input name="payout_date" type="date" max="<?= date('Y-m-d') ?>" required value="<?= date('Y-m-d') ?>"></div>
                <div class="full"><label>Payment reference <span class="req">*</span></label><input name="payout_reference" type="text" maxlength="100" required placeholder="UTR, cheque or transaction number"></div>
                <div class="full"><label>Notes</label><input name="notes" type="text" maxlength="500"></div>
              </div>
              <button class="btn btn-sm btn-ok" type="submit" style="margin-top:.6rem">Record payout</button>
            </form>
          </details>
        <?php elseif ($c['status'] === 'pending'): ?>
          <p class="hint">Approve the entry before recording a payout.</p>
        <?php endif; ?>
        <?php if (!$closed): ?>
          <details class="more" style="margin-top:1rem">
            <summary>Adjust commission amount</summary>
            <form method="post" style="margin-top:.5rem"><?= csrf_field() ?><input type="hidden" name="action" value="adjust"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <div class="form-grid">
                <div><label>New commission (₹) <span class="req">*</span></label><input name="amount" type="number" min="<?= e($c['paid_amount']) ?>" step="0.01" required value="<?= e($c['commission_amount']) ?>"></div>
                <div><label>Reason <span class="req">*</span></label><input name="reason" type="text" maxlength="300" required placeholder="Why the amount is changed"></div>
              </div>
              <button class="btn btn-sm btn-primary" type="submit" style="margin-top:.6rem">Save adjustment</button>
              <p class="hint">The old and new amounts and the reason are kept in the history below.</p>
            </form>
          </details>
        <?php endif; ?>
      </section>
    </div>
    <section class="card">
      <h2>Payouts</h2>
      <?php if (!$payouts): ?>
        <p class="empty">No payouts recorded.</p>
      <?php else: ?>
      <div class="table-wrap"><table class="stack">
        <thead><tr><th>Date</th><th>Amount</th><th>Reference</th><th>Status</th><th>Notes</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($payouts as $po): ?>
          <tr>
            <td data-label="Date"><?= e($day($po['payout_date'])) ?></td>
            <td data-label="Amount" class="num"><b><?= e(rupees($po['payout_amount'])) ?></b></td>
            <td data-label="Reference"><?= e($po['payout_reference'] ?? '—') ?></td>
            <td data-label="Status"><?= commission_badge($po['payout_status']) ?></td>
            <td data-label="Notes"><?= nl2br(e((string) $po['notes'])) ?></td>
            <td data-label="">
              <?php if ($po['payout_status'] === 'paid' && !$closed): ?>
              <details class="more"><summary>Cancel payout</summary>
                <form method="post" data-confirm="Cancel this payout? The paid amount goes back to pending."><?= csrf_field() ?>
                  <input type="hidden" name="action" value="cancel_payout"><input type="hidden" name="payout_id" value="<?= (int) $po['id'] ?>">
                  <input name="reason" type="text" maxlength="300" required placeholder="Reason" aria-label="Reason for cancelling the payout" style="width:170px;padding:.25rem .5rem;font-size:.82rem">
                  <button class="btn btn-sm btn-bad" type="submit">Cancel</button>
                </form>
              </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
    <section class="card">
      <h2>History (audit trail)</h2>
      <?php if (!$history): ?>
        <p class="empty">No changes made by Admin yet.</p>
      <?php else: ?>
      <div class="table-wrap"><table class="stack">
        <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
          <tr><td data-label="When"><?= e($dt($h['created_at'])) ?></td><td data-label="Who"><?= e($h['who'] ?? '—') ?></td>
            <td data-label="Action"><?= e(ucfirst(str_replace('_', ' ', $h['action']))) ?></td>
            <td data-label="Details"><?= e(describe_audit($h['previous_values'], $h['new_values'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ filters shared by tabs
$where = [];
$params = [];
foreach (['from' => '>=', 'to' => '<='] as $f => $op) {
    if (valid_ymd(get($f))) {
        $where[] = "c.calculation_date {$op} ?";
        $params[] = get($f) . ($f === 'from' ? ' 00:00:00' : ' 23:59:59');
    }
}

if ($tab === 'ledger') {
    if (isset(COMMISSION_RECIPIENTS[get('recipient')])) {
        $where[] = 'c.recipient_type = ?';
        $params[] = get('recipient');
        if ((int) get('rid') > 0) {
            $where[] = get('recipient') === 'distributor' ? 'c.distributor_id = ?' : 'c.vendor_id = ?';
            $params[] = (int) get('rid');
        }
    }
    if (in_array(get('status'), $statuses, true)) {
        $where[] = 'c.status = ?';
        $params[] = get('status');
    }
    if (in_array(get('pay'), COMMISSION_PAYMENT_STATUSES, true)) {
        $where[] = 'c.payment_status = ?';
        $params[] = get('pay');
    }
    if (isset(COMMISSION_SOURCES[get('source')])) {
        $where[] = 'c.source_type = ?';
        $params[] = get('source');
    }
    if (get('check') === 'source') {
        $where[] = COMMISSION_SOURCE_PROBLEM_SQL . ' AND ' . COMMISSION_COUNTED_SQL;
    }
    if (get('q') !== '') {
        $where[] = '(d.distributor_code LIKE ? OR d.name LIKE ? OR v.vendor_code LIKE ? OR v.business_name LIKE ?
                     OR p.gateway_transaction_id LIKE ? OR m.member_code LIKE ? OR m.full_name LIKE ? OR c.payment_reference LIKE ?)';
        array_push($params, ...array_fill(0, 8, '%' . get('q') . '%'));
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    if (get('export') === 'csv') {
        $s = $pdo->prepare("SELECT c.calculation_date, c.id, c.recipient_type, COALESCE(d.distributor_code, v.vendor_code),
                                   COALESCE(d.name, v.business_name), c.source_type, p.gateway_transaction_id, m.member_code, m.full_name,
                                   c.commissionable_amount, c.commission_percent, c.commission_amount, c.paid_amount, c.pending_amount,
                                   c.status, c.payment_status, c.payment_reference " . COMMISSION_FROM . " {$whereSql} ORDER BY c.id DESC");
        $s->execute($params);
        admin_audit($pdo, 'export_commissions', 'commission_ledger', null, $whereSql ? 'Filtered ledger export' : 'Full ledger export');
        send_csv('aapla-sarthi-commission-ledger-' . date('Y-m-d') . '.csv',
            ['Date', 'Entry', 'Recipient type', 'Recipient ID', 'Recipient', 'Transaction', 'Transaction ID', 'Member ID', 'Member',
             'Commissionable amount', 'Commission %', 'Commission', 'Paid', 'Pending', 'Status', 'Payment status', 'Payment reference'], $s);
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) ' . COMMISSION_FROM . " {$whereSql}");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();
    [$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
    $s = $pdo->prepare(COMMISSION_SELECT . ' ' . COMMISSION_FROM . " {$whereSql} ORDER BY c.id DESC LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}");
    $s->execute($params);
    $rows = $s->fetchAll();
    $sum = $pdo->query('SELECT COALESCE(SUM(c.commission_amount), 0) AS total, COALESCE(SUM(c.paid_amount), 0) AS paid,
                               COALESCE(SUM(c.pending_amount), 0) AS pending, SUM(c.status = \'pending\') AS waiting,
                               SUM(' . COMMISSION_SOURCE_PROBLEM_SQL . ') AS problems ' . COMMISSION_FROM . ' WHERE ' . COMMISSION_COUNTED_SQL)->fetch();
}

if ($tab === 'distributors' || $tab === 'vendors') {
    $isDist = $tab === 'distributors';
    $where[] = 'c.recipient_type = ?';
    $params[] = $isDist ? 'distributor' : 'vendor';
    $where[] = COMMISSION_COUNTED_SQL;
    $cols = $isDist ? 'c.distributor_id AS rid, d.distributor_code AS code, d.name AS name' : 'c.vendor_id AS rid, v.vendor_code AS code, v.business_name AS name';
    $s = $pdo->prepare("SELECT {$cols}, COUNT(*) AS entries, SUM(c.commissionable_amount) AS base, SUM(c.commission_amount) AS total,
                               SUM(c.paid_amount) AS paid, SUM(c.pending_amount) AS pending, MAX(c.calculation_date) AS last_at
                        " . COMMISSION_FROM . ' WHERE ' . implode(' AND ', $where) . '
                        GROUP BY ' . ($isDist ? 'c.distributor_id, d.distributor_code, d.name' : 'c.vendor_id, v.vendor_code, v.business_name') . '
                        ORDER BY pending DESC, total DESC');
    $s->execute($params);
    $groups = $s->fetchAll();
    if (get('export') === 'csv') {
        admin_audit($pdo, 'export_commissions', 'commission_ledger', null, $isDist ? 'Distributor-wise' : 'Vendor-wise');
        send_csv('aapla-sarthi-commission-' . ($isDist ? 'distributor' : 'vendor') . '-wise-' . date('Y-m-d') . '.csv',
            [$isDist ? 'Distributor ID' : 'Vendor ID', $isDist ? 'Distributor' : 'Vendor', 'Entries', 'Commissionable amount',
             'Total commission', 'Paid', 'Pending', 'Last entry'],
            array_map(fn($g) => [$g['code'], $g['name'], $g['entries'], $g['base'], $g['total'], $g['paid'], $g['pending'], $g['last_at']], $groups));
    }
}

if ($tab === 'rules') {
    $rules = $pdo->query('SELECT r.*, (SELECT COUNT(*) FROM commission_ledger c WHERE c.commission_rule_id = r.id) AS used
                          FROM commission_rules r ORDER BY r.recipient_type, r.transaction_type, r.effective_from DESC, r.id DESC')->fetchAll();
    // The rate in use today for each recipient + transaction (latest active rate that covers today).
    $today = date('Y-m-d');
    $inUse = [];
    foreach ($rules as $r) {
        $key = $r['recipient_type'] . '|' . $r['transaction_type'];
        if (!isset($inUse[$key]) && $r['is_active'] && $r['effective_from'] <= $today && ($r['effective_to'] === null || $r['effective_to'] >= $today)) {
            $inUse[$key] = $r;
        }
    }
}

if ($tab === 'reports') {
    $group = in_array(get('group'), ['day', 'week', 'month', 'year'], true) ? get('group') : 'month';
    $fmt = ['day' => '%Y-%m-%d', 'week' => '%x-W%v', 'month' => '%Y-%m', 'year' => '%Y'][$group];
    if (get('export') === 'payouts') {
        $pw = $pp = [];
        foreach (['from' => '>=', 'to' => '<='] as $f => $op) {
            if (valid_ymd(get($f))) {
                $pw[] = "po.payout_date {$op} ?";
                $pp[] = get($f) . ($f === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        $s = $pdo->prepare('SELECT po.payout_date, po.id AS payout_id, c.id AS entry_id, c.recipient_type, COALESCE(d.distributor_code, v.vendor_code) AS code,
                                   COALESCE(d.name, v.business_name) AS name, po.payout_amount, po.payout_reference, po.payout_status, po.notes
                            FROM commission_payouts po JOIN commission_ledger c ON c.id = po.commission_id
                            LEFT JOIN distributors d ON d.id = c.distributor_id LEFT JOIN vendors v ON v.id = c.vendor_id'
                           . ($pw ? ' WHERE ' . implode(' AND ', $pw) : '') . ' ORDER BY po.payout_date DESC, po.id DESC');
        $s->execute($pp);
        admin_audit($pdo, 'export_commissions', 'commission_payouts', null, 'Payouts export');
        send_csv('aapla-sarthi-commission-payouts-' . date('Y-m-d') . '.csv',
            ['Payout date', 'Payout', 'Entry', 'Recipient type', 'Recipient ID', 'Recipient', 'Amount', 'Reference', 'Status', 'Notes'], $s);
    }
    $where[] = COMMISSION_COUNTED_SQL;
    $s = $pdo->prepare("SELECT DATE_FORMAT(c.calculation_date, '{$fmt}') AS period, COUNT(*) AS entries,
                               SUM(IF(c.recipient_type = 'distributor', c.commission_amount, 0)) AS distributor,
                               SUM(IF(c.recipient_type = 'vendor', c.commission_amount, 0)) AS vendor,
                               SUM(c.commission_amount) AS total, SUM(c.paid_amount) AS paid, SUM(c.pending_amount) AS pending
                        " . COMMISSION_FROM . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY period ORDER BY period');
    $s->execute($params);
    $report = $s->fetchAll();
    if (get('export') === 'csv') {
        admin_audit($pdo, 'export_commissions', 'commission_ledger', null, "Report by {$group}");
        send_csv("aapla-sarthi-commission-report-by-{$group}.csv",
            ['Period', 'Entries', 'Distributor commission', 'Vendor commission', 'Total commission', 'Paid', 'Pending'], $report);
    }
}

$pageTitle = 'Commissions';
$active = 'commissions';
require __DIR__ . '/includes/layout_top.php';
$dateFilters = function () { ?>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e(get('from')) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e(get('to')) ?>"></div>
<?php };
?>
<nav class="tabs" aria-label="Commissions">
  <?php foreach (['ledger' => 'Ledger', 'distributors' => 'Distributor-wise', 'vendors' => 'Vendor-wise', 'rules' => 'Commission rates', 'reports' => 'Reports'] as $t => $label): ?>
    <a href="commissions.php?tab=<?= $t ?>" class="<?= $tab === $t ? 'active' : '' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'ledger'): ?>
<div class="stats">
  <div class="stat"><b><?= e(rupees($sum['total'])) ?></b><span>Total commission</span></div>
  <a class="stat" href="commissions.php?pay=paid"><b><?= e(rupees($sum['paid'])) ?></b><span>Commission paid</span></a>
  <div class="stat<?= (float) $sum['pending'] > 0 ? ' attn' : '' ?>"><b><?= e(rupees($sum['pending'])) ?></b><span>Commission pending</span></div>
  <a class="stat<?= $sum['waiting'] ? ' attn' : '' ?>" href="commissions.php?status=pending"><b><?= (int) $sum['waiting'] ?></b><span>Entries waiting for approval</span></a>
  <?php if ($sum['problems']): ?><a class="stat attn" href="commissions.php?check=source"><b><?= (int) $sum['problems'] ?></b><span>Source payment not verified or refunded</span></a><?php endif; ?>
</div>
<p class="hint" style="margin-top:-.5rem">Totals leave out cancelled and reversed entries.</p>
<form class="filters" method="get">
  <div><label for="recipient">Recipient</label><select id="recipient" name="recipient"><option value="">All</option>
    <?php foreach (COMMISSION_RECIPIENTS as $k => $label): ?><option value="<?= $k ?>" <?= get('recipient') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
  <?php if ((int) get('rid') > 0): ?><input type="hidden" name="rid" value="<?= (int) get('rid') ?>"><?php endif; ?>
  <div><label for="source">Transaction</label><select id="source" name="source"><option value="">All</option>
    <?php foreach (COMMISSION_SOURCES as $k => $label): ?><option value="<?= $k ?>" <?= get('source') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
  <div><label for="status">Status</label><select id="status" name="status"><option value="">All</option>
    <?php foreach ($statuses as $st): ?><option value="<?= e($st) ?>" <?= get('status') === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option><?php endforeach; ?></select></div>
  <div><label for="pay">Payment status</label><select id="pay" name="pay"><option value="">All</option>
    <?php foreach (COMMISSION_PAYMENT_STATUSES as $st): ?><option value="<?= $st ?>" <?= get('pay') === $st ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_', ' ', $st))) ?></option><?php endforeach; ?></select></div>
  <?php $dateFilters(); ?>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e(get('q')) ?>" placeholder="Distributor, vendor, member, transaction, reference"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>
<?php if ((int) get('rid') > 0): ?><p class="hint">Showing one <?= e(get('recipient')) ?> only. <a href="commissions.php">Show all</a></p><?php endif; ?>
<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No commission entries found. Entries are created by the Distributor and Vendor modules when a verified payment is recorded.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Entry</th><th>Recipient</th><th>Transaction</th><th>Calculation</th><th>Commission</th><th>Paid / Pending</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): ?>
      <tr>
        <td data-label="Entry"><b>#<?= (int) $c['id'] ?></b><span class="sub"><?= e($dt($c['calculation_date'])) ?></span></td>
        <td data-label="Recipient"><?= $recipientCell($c) ?></td>
        <td data-label="Transaction"><?= e(COMMISSION_SOURCES[$c['source_type']] ?? $c['source_type']) ?>
          <span class="sub"><?= e($c['gateway_transaction_id'] ?? '') ?><?= $c['member_code'] ? ' · ' . e($c['member_code']) : '' ?></span></td>
        <td data-label="Calculation" class="num"><?= e($c['commission_percent']) ?>%<span class="sub">of <?= e(rupees($c['commissionable_amount'])) ?></span></td>
        <td data-label="Commission" class="num"><b><?= e(rupees($c['commission_amount'])) ?></b></td>
        <td data-label="Paid / Pending" class="num"><?= e(rupees($c['paid_amount'])) ?><span class="sub"><?= e(rupees($c['pending_amount'])) ?> pending</span></td>
        <td data-label="Status"><?= commission_badge($c['status']) ?><span class="sub"><?= commission_badge($c['payment_status']) ?></span></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="commissions.php?id=<?= (int) $c['id'] ?>">Open</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> entries</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'distributors' || $tab === 'vendors'): ?>
<p class="hint" style="margin-top:-.5rem">Cancelled and reversed entries are left out.</p>
<form class="filters" method="get">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <?php $dateFilters(); ?>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv'])) ?>">Export CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$groups): ?>
    <p class="empty">No <?= $isDist ? 'distributor' : 'vendor' ?> commissions in this period.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th><?= $isDist ? 'Distributor' : 'Vendor' ?></th><th>Entries</th><th>Commissionable amount</th><th>Total commission</th><th>Paid</th><th>Pending</th><th>Last entry</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($groups as $g): ?>
      <tr>
        <td data-label="<?= $isDist ? 'Distributor' : 'Vendor' ?>"><b><?= e($g['code'] ?? '—') ?></b><span class="sub"><?= e($g['name'] ?? '') ?></span></td>
        <td data-label="Entries" class="num"><?= (int) $g['entries'] ?></td>
        <td data-label="Commissionable amount" class="num"><?= e(rupees($g['base'])) ?></td>
        <td data-label="Total commission" class="num"><b><?= e(rupees($g['total'])) ?></b></td>
        <td data-label="Paid" class="num"><?= e(rupees($g['paid'])) ?></td>
        <td data-label="Pending" class="num"><b><?= e(rupees($g['pending'])) ?></b></td>
        <td data-label="Last entry"><?= e($dt($g['last_at'])) ?></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="commissions.php?recipient=<?= $isDist ? 'distributor' : 'vendor' ?>&amp;rid=<?= (int) $g['rid'] ?>">Ledger</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'rules'): ?>
<section class="card">
  <h2>Rates in use today</h2>
  <p class="hint">The Distributor and Vendor modules calculate commission with these rates. Confirmed rates: <b>Distributor 10%</b> (vendor and member registration) and <b>Vendor 20%</b> (member registration). Enter them here from the date they start; until then the modules use these same rates as their built-in default.</p>
  <div class="table-wrap"><table class="stack">
    <thead><tr><th>Recipient</th><th>Transaction</th><th>Rate today</th><th>Since</th></tr></thead>
    <tbody>
    <?php foreach (COMMISSION_RECIPIENTS as $rk => $rl): foreach (COMMISSION_TRANSACTIONS as $tk => $tl):
        $r = $inUse[$rk . '|' . $tk] ?? null;
        if (!$r && !in_array($rk . '|' . $tk, COMMISSION_BRIEF_RATES, true)) continue; ?>
      <tr><td data-label="Recipient"><?= e($rl) ?></td><td data-label="Transaction"><?= e($tl) ?></td>
        <td data-label="Rate today"><?= $r ? '<b>' . e($r['commission_percent']) . '%</b>' : '<span class="badge badge-hidden">Not set</span>' ?></td>
        <td data-label="Since"><?= $r ? e($day($r['effective_from'])) . ($r['effective_to'] ? ' to ' . e($day($r['effective_to'])) : '') : '—' ?></td></tr>
    <?php endforeach; endforeach; ?>
    </tbody>
  </table></div>
</section>
<section class="card">
  <h2>Add a rate</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_rule">
    <div class="form-grid">
      <div><label for="recipient_type">Who earns it <span class="req">*</span></label><select id="recipient_type" name="recipient_type" required><option value="">Choose…</option>
        <?php foreach (COMMISSION_RECIPIENTS as $k => $label): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
      <div><label for="transaction_type">On which transaction <span class="req">*</span></label><select id="transaction_type" name="transaction_type" required><option value="">Choose…</option>
        <?php foreach (COMMISSION_TRANSACTIONS as $k => $label): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
      <div><label for="commission_percent">Commission % <span class="req">*</span></label><input id="commission_percent" name="commission_percent" type="number" min="0" max="100" step="0.01" required></div>
      <div><label for="is_active">Active</label><select id="is_active" name="is_active"><option value="1">Yes</option><option value="0">No</option></select></div>
      <div><label for="effective_from">Effective from <span class="req">*</span></label><input id="effective_from" name="effective_from" type="date" required value="<?= date('Y-m-d') ?>"></div>
      <div><label for="effective_to">Effective to</label><input id="effective_to" name="effective_to" type="date"><p class="hint">Leave empty for no end date.</p></div>
    </div>
    <button class="btn btn-primary" type="submit" style="margin-top:.6rem">Add rate</button>
    <p class="hint">To change a rate, add a new rate from the date it starts. Entries already calculated keep the rate they were calculated with.</p>
  </form>
</section>
<section class="card">
  <h2>All rates</h2>
  <?php if (!$rules): ?>
    <p class="empty">No commission rates set yet.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="stack">
    <thead><tr><th>Recipient / transaction</th><th>Commission %</th><th>Effective</th><th>Active</th><th>Used by</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rules as $r): $isToday = ($inUse[$r['recipient_type'] . '|' . $r['transaction_type']]['id'] ?? null) === $r['id']; ?>
      <tr>
        <td data-label="Recipient / transaction"><b><?= e(COMMISSION_RECIPIENTS[$r['recipient_type']]) ?></b><span class="sub"><?= e(COMMISSION_TRANSACTIONS[$r['transaction_type']]) ?></span></td>
        <td data-label="Commission %" class="num"><b><?= e($r['commission_percent']) ?>%</b><?= $isToday ? '<span class="sub"><span class="badge badge-live">In use today</span></span>' : '' ?></td>
        <td data-label="Effective"><?= e($day($r['effective_from'])) ?> to <?= $r['effective_to'] ? e($day($r['effective_to'])) : 'no end date' ?></td>
        <td data-label="Active"><?= status_badge($r['is_active'] ? 'active' : 'inactive') ?></td>
        <td data-label="Used by" class="num"><?= (int) $r['used'] ?> entries</td>
        <td data-label="">
          <details class="more"><summary>Edit</summary>
            <form method="post" style="margin-top:.5rem"><?= csrf_field() ?><input type="hidden" name="action" value="edit_rule"><input type="hidden" name="rule_id" value="<?= (int) $r['id'] ?>">
              <div class="form-grid">
                <div><label>Commission %</label><input name="commission_percent" type="number" min="0" max="100" step="0.01" required value="<?= e($r['commission_percent']) ?>" <?= $r['used'] ? 'readonly' : '' ?>></div>
                <div><label>Active</label><select name="is_active"><option value="1" <?= $r['is_active'] ? 'selected' : '' ?>>Yes</option><option value="0" <?= $r['is_active'] ? '' : 'selected' ?>>No</option></select></div>
                <div><label>Effective from</label><input name="effective_from" type="date" required value="<?= e($r['effective_from']) ?>" <?= $r['used'] ? 'readonly' : '' ?>></div>
                <div><label>Effective to</label><input name="effective_to" type="date" value="<?= e((string) $r['effective_to']) ?>"></div>
              </div>
              <button class="btn btn-sm btn-primary" type="submit" style="margin-top:.6rem">Save</button>
              <?php if ($r['used']): ?><p class="hint">Already used, so only the end date and active can change.</p><?php endif; ?>
            </form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($tab === 'reports'): ?>
<p class="hint" style="margin-top:-.5rem">By calculation date. Cancelled and reversed entries are left out.</p>
<form class="filters" method="get">
  <input type="hidden" name="tab" value="reports">
  <div><label for="group">Show by</label><select id="group" name="group">
    <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year'] as $g => $label): ?><option value="<?= $g ?>" <?= $group === $g ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
  <?php $dateFilters(); ?>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv'])) ?>">Export CSV</a>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'payouts'])) ?>">Export payouts CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$report): ?>
    <p class="empty">No commissions in this period.</p>
  <?php else: $t = ['entries' => 0, 'distributor' => 0, 'vendor' => 0, 'total' => 0, 'paid' => 0, 'pending' => 0]; ?>
  <table class="stack">
    <thead><tr><th>Period</th><th>Entries</th><th>Distributor commission</th><th>Vendor commission</th><th>Total commission</th><th>Paid</th><th>Pending</th></tr></thead>
    <tbody>
    <?php foreach ($report as $r): foreach ($t as $k => $_) { $t[$k] += $r[$k]; } ?>
      <tr><td data-label="Period"><b><?= e($r['period']) ?></b></td><td data-label="Entries" class="num"><?= (int) $r['entries'] ?></td>
        <td data-label="Distributor commission" class="num"><?= e(rupees($r['distributor'])) ?></td><td data-label="Vendor commission" class="num"><?= e(rupees($r['vendor'])) ?></td>
        <td data-label="Total commission" class="num"><b><?= e(rupees($r['total'])) ?></b></td><td data-label="Paid" class="num"><?= e(rupees($r['paid'])) ?></td>
        <td data-label="Pending" class="num"><?= e(rupees($r['pending'])) ?></td></tr>
    <?php endforeach; ?>
      <tr style="background:var(--blue-soft)"><td data-label="Period"><b>Total</b></td><td data-label="Entries" class="num"><?= (int) $t['entries'] ?></td>
        <td data-label="Distributor commission" class="num"><?= e(rupees($t['distributor'])) ?></td><td data-label="Vendor commission" class="num"><?= e(rupees($t['vendor'])) ?></td>
        <td data-label="Total commission" class="num"><b><?= e(rupees($t['total'])) ?></b></td><td data-label="Paid" class="num"><?= e(rupees($t['paid'])) ?></td>
        <td data-label="Pending" class="num"><?= e(rupees($t['pending'])) ?></td></tr>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
