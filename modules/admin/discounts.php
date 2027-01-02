<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/discounts_lib.php';
require __DIR__ . '/includes/payments_lib.php';   // rupees(), send_csv()
$me = require_admin();

/*
 * Discount Management (brief 13-D): view all discount records, verify,
 * correct with an audit trail, member-wise and business-wise views,
 * daily / weekly / monthly / yearly reports. Central tables:
 * discount_purchases (one per purchase) + discount_transactions (member and ASP entries).
 */
$tab = in_array(get('tab'), ['records', 'members', 'business', 'reports'], true) ? get('tab') : 'records';

/** Loads one purchase row (both entries) or null. */
function load_purchase(PDO $pdo, int $purchaseId): ?array
{
    $s = $pdo->prepare('SELECT * FROM ' . DISCOUNT_PURCHASES_SQL . ' WHERE d.purchase_id = ?');
    $s->execute([$purchaseId]);
    return $s->fetch() ?: null;
}

/** Sends central notifications and logged emails to both member and ASP after verify/reject. */
function admin_notify_discount_parties(PDO $pdo, array $d, string $outcome, string $reason = ''): void
{
    $ref = (string) ($d['purchase_reference'] ?? ('#' . (int) ($d['purchase_id'] ?? 0)));
    $bill = number_format((float) ($d['bill'] ?? 0), 2);
    $disc = number_format((float) ($d['discount'] ?? 0), 2);
    $isVerified = ($outcome === 'verified');
    $title = $isVerified ? 'Discount Purchase Verified' : 'Discount Purchase Rejected';
    $msg = $isVerified
        ? "Discount purchase {$ref} (Bill ₹{$bill}, Discount ₹{$disc}) has been verified by Admin."
        : "Discount purchase {$ref} was rejected by Admin." . ($reason !== '' ? " Reason: {$reason}" : '');
    $emailType = $isVerified ? 'discount_verified' : 'discount_rejected';

    if (!empty($d['member_id'])) {
        $ms = $pdo->prepare('SELECT m.user_id, COALESCE(u.email, m.email) AS email, m.full_name FROM members m LEFT JOIN users u ON u.id = m.user_id WHERE m.id = ? LIMIT 1');
        $ms->execute([(int) $d['member_id']]);
        if ($mRow = $ms->fetch()) {
            $mUid = !empty($mRow['user_id']) ? (int) $mRow['user_id'] : null;
            if ($mUid && function_exists('notifications_safe_notify')) {
                notifications_safe_notify($pdo, $mUid, $title, $msg, 'discount', $ref, false);
            }
            if (!empty($mRow['email']) && function_exists('send_logged_email')) {
                send_logged_email($pdo, (string) $mRow['email'], (string) ($mRow['full_name'] ?? ''), "{$title} ({$ref}) - Aapla Sarthi", "Hello " . ($mRow['full_name'] ?: 'Member') . ",\n\n{$msg}\n\nRegards,\nAapla Sarthi", $emailType, $mUid);
            }
        }
    }

    if (!empty($d['asp_id'])) {
        $as = $pdo->prepare('SELECT sp.user_id, COALESCE(u.email, sp.email) AS email, sp.business_name FROM service_providers sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.id = ? LIMIT 1');
        $as->execute([(int) $d['asp_id']]);
        if ($aRow = $as->fetch()) {
            $aUid = !empty($aRow['user_id']) ? (int) $aRow['user_id'] : null;
            if ($aUid && function_exists('notifications_safe_notify')) {
                notifications_safe_notify($pdo, $aUid, $title, $msg, 'discount', $ref, false);
            }
            if (!empty($aRow['email']) && function_exists('send_logged_email')) {
                send_logged_email($pdo, (string) $aRow['email'], (string) ($aRow['business_name'] ?? ''), "{$title} ({$ref}) - Aapla Sarthi", "Hello " . ($aRow['business_name'] ?: 'Partner') . ",\n\n{$msg}\n\nRegards,\nAapla Sarthi", $emailType, $aUid);
            }
        }
    }
}

// ------------------------------------------------------------ actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pid = (int) post('purchase_id');
    $reason = mb_substr(post('reason'), 0, 300);
    try {
        $d = load_purchase($pdo, $pid) ?? throw new RuntimeException('Purchase not found.');
        $ids = array_values(array_filter([$d['me_id'], $d['ae_id']]));
        switch (post('action')) {
            case 'verify':
                if ($d['match_state'] === 'mismatch') {
                    throw new RuntimeException('The member and ASP amounts differ. Correct the wrong entry or reject the purchase first.');
                }
                if ($d['match_state'] !== 'matched') {
                    throw new RuntimeException('Only one entry is in. The purchase can be verified after both the member and the ASP have entered it.');
                }
                if ($d['overall_status'] === 'verified') {
                    throw new RuntimeException('This purchase is already verified.');
                }
                $in = implode(',', array_fill(0, count($ids), '?'));
                $pdo->prepare("UPDATE discount_transactions SET status = 'verified', verified_by = ?, verified_at = NOW() WHERE id IN ({$in})")
                    ->execute([$me['id'], ...$ids]);
                admin_audit($pdo, 'verify_discount', 'discount_purchases', $pid,
                    $d['purchase_reference'], ['Status' => $d['overall_status']], ['Status' => 'verified']);
                admin_notify_discount_parties($pdo, $d, 'verified');
                flash('success', "Purchase {$d['purchase_reference']} verified.");
                break;

            case 'reject':
                if ($reason === '') {
                    throw new RuntimeException('Enter a reason for rejecting.');
                }
                $in = implode(',', array_fill(0, count($ids), '?'));
                $pdo->prepare("UPDATE discount_transactions SET status = 'rejected', verified_by = ?, verified_at = NOW() WHERE id IN ({$in})")
                    ->execute([$me['id'], ...$ids]);
                admin_audit($pdo, 'reject_discount', 'discount_purchases', $pid, "{$d['purchase_reference']}. Reason: {$reason}",
                    ['Status' => $d['overall_status']], ['Status' => 'rejected']);
                admin_notify_discount_parties($pdo, $d, 'rejected', $reason);
                flash('success', "Purchase {$d['purchase_reference']} rejected.");
                break;

            case 'correct':
                $side = post('side') === 'ASP' ? 'ae' : 'me';
                $entryId = $d[$side . '_id'] ?? throw new RuntimeException('That entry has not been submitted.');
                if ($reason === '') {
                    throw new RuntimeException('Enter a reason for the correction. It is saved in the audit trail.');
                }
                $bill = post('bill_amount');
                $disc = post('discount_amount');
                $inv  = mb_substr(post('invoice_number'), 0, 100);
                if (!is_numeric($bill) || (float) $bill <= 0) throw new RuntimeException('Bill amount must be more than zero.');
                if (!is_numeric($disc) || (float) $disc < 0) throw new RuntimeException('Discount amount cannot be negative.');
                if ((float) $disc > (float) $bill) throw new RuntimeException('Discount cannot be more than the bill amount.');
                $bill = number_format((float) $bill, 2, '.', '');
                $disc = number_format((float) $disc, 2, '.', '');
                [$before, $after] = changed_fields(
                    ['bill' => $d[$side . '_bill'], 'disc' => $d[$side . '_disc'], 'inv' => (string) $d[$side . '_inv']],
                    ['bill' => $bill, 'disc' => $disc, 'inv' => $inv],
                    ['bill' => 'Bill amount', 'disc' => 'Discount amount', 'inv' => 'Invoice number']
                );
                if (!$after) {
                    flash('info', 'No changes to save.');
                    break;
                }
                // The database trigger recalculates payable amount and discount %.
                // A corrected entry goes back to pending so it is verified again.
                $pdo->prepare("UPDATE discount_transactions SET bill_amount = ?, discount_amount = ?, invoice_number = ?,
                               status = 'pending', verified_by = NULL, verified_at = NULL WHERE id = ?")
                    ->execute([$bill, $disc, $inv ?: null, $entryId]);
                $label = $side === 'ae' ? 'ASP' : 'Member';
                admin_audit($pdo, 'correct_discount', 'discount_transactions', $entryId,
                    "{$d['purchase_reference']} ({$label} entry). Reason: {$reason}", $before, $after);
                try {
                    $evRow = $pdo->prepare('SELECT id FROM discount_submission_evidence WHERE transaction_id = ? LIMIT 1');
                    $evRow->execute([(int) $entryId]);
                    $evId = $evRow->fetchColumn();
                    $recStmt = $pdo->prepare('SELECT reconciliation_status FROM discount_purchases WHERE purchase_id = ? LIMIT 1');
                    $recStmt->execute([$pid]);
                    $recStatus = $recStmt->fetchColumn();
                    $pdo->prepare(
                        'INSERT INTO discount_correction_history
                            (purchase_id, transaction_id, evidence_id, admin_user_id, previous_values, corrected_values,
                             correction_reason, previous_reconciliation_status, updated_reconciliation_status,
                             previous_verification_status, updated_verification_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $pid,
                        (int) $entryId,
                        $evId !== false ? (int) $evId : null,
                        (int) $me['id'],
                        json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        $reason,
                        $recStatus !== false ? (string) $recStatus : null,
                        $recStatus !== false ? (string) $recStatus : null,
                        (string) ($d[$side . '_status'] ?? 'pending'),
                        'pending',
                    ]);
                } catch (Throwable $ignored) {
                    // Keep admin correction resilient if optional history table is absent.
                }
                flash('success', "{$label} entry corrected. Verify the purchase again.");
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (PDOException $ex) {   // before RuntimeException: PDOException is a RuntimeException
        if ($ex->getCode() !== '23000' && $ex->getCode() !== 'HY000') {
            throw $ex;
        }
        flash('error', 'The database refused these amounts. Check the bill and discount.');
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('discounts.php?purchase=' . $pid);
}

$dt = fn($v) => $v ? date('d M Y, H:i', strtotime($v)) : '—';

// ------------------------------------------------------------ purchase detail
if (get('purchase') !== '') {
    $d = load_purchase($pdo, (int) get('purchase'));
    if (!$d) {
        flash('error', 'Purchase not found.');
        redirect('discounts.php');
    }
    $pageTitle = 'Purchase ' . $d['purchase_reference'];
    $active = 'discounts';
    require __DIR__ . '/includes/layout_top.php';
    $sides = ['me' => 'Member entry', 'ae' => 'ASP entry'];
    $diff = fn(string $f) => $d['match_state'] === 'mismatch' && $d['me_' . $f] !== $d['ae_' . $f] ? ' style="color:var(--bad);font-weight:700"' : '';
    $dpMeta = ['reconciliation_status' => 'pending'];
    $evByTx = [];
    try {
        $mStmt = $pdo->prepare('SELECT reconciliation_status FROM discount_purchases WHERE purchase_id = ? LIMIT 1');
        $mStmt->execute([(int) $d['purchase_id']]);
        $dpMeta = $mStmt->fetch() ?: $dpMeta;
        $eStmt = $pdo->prepare(
            'SELECT transaction_id, original_payload, receipt_filename, receipt_storage_reference,
                    receipt_mime_type, receipt_file_size_bytes, receipt_status, evidence_status
             FROM discount_submission_evidence
             WHERE purchase_id = ?'
        );
        $eStmt->execute([(int) $d['purchase_id']]);
        foreach ($eStmt->fetchAll() as $evRow) {
            $evByTx[(int) $evRow['transaction_id']] = $evRow;
        }
    } catch (Throwable $ignored) {
        $evByTx = [];
    }
    ?>
    <p><a href="discounts.php">← All discount records</a></p>
    <section class="card">
      <div style="display:flex;flex-wrap:wrap;gap:1rem;justify-content:space-between;align-items:center">
        <div><b><?= e($d['purchase_reference']) ?></b> · <?= match_badge($d['match_state']) ?> · <?= discount_status_badge($d['overall_status']) ?>
          <span class="sub">Reconciliation: <b><?= e((string) ($dpMeta['reconciliation_status'] ?? 'pending')) ?></b> · Member <?= e(($d['member_code'] ?? '—') . ' ' . ($d['full_name'] ?? '')) ?> · ASP <?= e(($d['asp_code'] ?? '—') . ' ' . ($d['business_name'] ?? '')) ?> · created <?= e($dt($d['created_at'])) ?></span></div>
        <div class="actions">
          <?php if ($d['overall_status'] !== 'verified' && $d['match_state'] === 'matched'): ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="purchase_id" value="<?= (int) $d['purchase_id'] ?>"><input type="hidden" name="action" value="verify">
              <button class="btn btn-sm btn-ok" type="submit">Verify</button></form>
          <?php endif; ?>
          <?php if ($d['overall_status'] !== 'rejected'): ?>
            <form method="post" class="inline" data-confirm="Reject this purchase?"><?= csrf_field() ?><input type="hidden" name="purchase_id" value="<?= (int) $d['purchase_id'] ?>"><input type="hidden" name="action" value="reject">
              <input name="reason" type="text" maxlength="300" required placeholder="Reason" aria-label="Reason for rejecting" style="width:170px;padding:.25rem .5rem;font-size:.82rem">
              <button class="btn btn-sm btn-bad" type="submit">Reject</button></form>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($d['match_state'] === 'mismatch'): ?><div class="alert alert-error" style="margin:.75rem 0 0">The member and the ASP entered different amounts (shown in red). Correct the wrong entry, then verify.</div>
      <?php elseif ($d['match_state'] !== 'matched'): ?><div class="alert alert-info" style="margin:.75rem 0 0"><?= e(MATCH_LABELS[$d['match_state']]) ?>. The purchase can be verified after both entries are in.</div><?php endif; ?>
    </section>
    <div class="grid-2">
      <?php foreach ($sides as $p => $title): ?>
      <section class="card">
        <h2><?= e($title) ?> <?= discount_status_badge($d[$p . '_status']) ?></h2>
        <?php if (!$d[$p . '_id']): ?>
          <p class="empty">Not submitted yet.</p>
        <?php else: ?>
          <?php
            $ev = $evByTx[(int) $d[$p . '_id']] ?? null;
            $evPayload = ($ev && is_string($ev['original_payload'] ?? null)) ? (json_decode($ev['original_payload'], true) ?: []) : [];
            $evCtx = is_array($evPayload['validated_context'] ?? null) ? $evPayload['validated_context'] : [];
          ?>
          <dl class="kv">
            <dt>Bill amount</dt><dd<?= $diff('bill') ?>><?= e(rupees($d[$p . '_bill'])) ?></dd>
            <dt>Discount</dt><dd<?= $diff('disc') ?>><?= e(rupees($d[$p . '_disc'])) ?> (<?= e(discount_percent_text($d[$p . '_bill'], $d[$p . '_disc'])) ?>)</dd>
            <dt>Payable</dt><dd><?= e(rupees((float) $d[$p . '_bill'] - (float) $d[$p . '_disc'])) ?></dd>
            <dt>Invoice number</dt><dd><?= e($d[$p . '_inv'] ?? '—') ?></dd>
            <?php if (!empty($evCtx['card_number'])): ?><dt>Card number</dt><dd><?= e((string) $evCtx['card_number']) ?></dd><?php endif; ?>
            <?php if (!empty($evCtx['service_category'])): ?><dt>Service category</dt><dd><?= e((string) $evCtx['service_category']) ?></dd><?php endif; ?>
            <?php if (!empty($evCtx['service_delivered'])): ?><dt>Service provided</dt><dd><?= e((string) $evCtx['service_delivered']) ?></dd><?php endif; ?>
            <?php if (!empty($evCtx['service_date'])): ?><dt>Service date</dt><dd><?= e((string) $evCtx['service_date']) ?></dd><?php endif; ?>
            <?php if (!empty($evCtx['service_description'])): ?><dt>Service description</dt><dd><?= e((string) $evCtx['service_description']) ?></dd><?php endif; ?>
            <?php if (!empty($evCtx['offer_id'])): ?><dt>Approved offer ID</dt><dd>#<?= e((string) $evCtx['offer_id']) ?></dd><?php endif; ?>
            <?php if ($ev): ?>
              <dt>Evidence status</dt><dd><?= e((string) ($ev['evidence_status'] ?? 'submitted')) ?> (Receipt: <?= e((string) ($ev['receipt_status'] ?? 'none')) ?>)</dd>
              <?php if (!empty($ev['receipt_storage_reference'])): ?>
                <dt>Invoice file</dt>
                <dd>
                  <a class="btn btn-sm btn-light" href="../discounts/evidence.php?transaction_id=<?= (int) $d[$p . '_id'] ?>" target="_blank" rel="noopener">
                    View <?= e((string) ($ev['receipt_filename'] ?: 'receipt')) ?>
                  </a>
                </dd>
              <?php endif; ?>
            <?php endif; ?>
            <dt>Submitted</dt><dd><?= e($dt($d[$p . '_at'])) ?></dd>
          </dl>
          <details class="more" style="margin-top:.75rem">
            <summary>Correct this entry</summary>
            <form method="post" style="margin-top:.5rem"><?= csrf_field() ?>
              <input type="hidden" name="purchase_id" value="<?= (int) $d['purchase_id'] ?>"><input type="hidden" name="action" value="correct">
              <input type="hidden" name="side" value="<?= $p === 'ae' ? 'ASP' : 'member' ?>">
              <div class="form-grid">
                <div><label>Bill amount (₹)</label><input name="bill_amount" type="number" min="0.01" step="0.01" required value="<?= e($d[$p . '_bill']) ?>"></div>
                <div><label>Discount amount (₹)</label><input name="discount_amount" type="number" min="0" step="0.01" required value="<?= e($d[$p . '_disc']) ?>"></div>
                <div class="full"><label>Invoice number</label><input name="invoice_number" type="text" maxlength="100" value="<?= e($d[$p . '_inv'] ?? '') ?>"></div>
                <div class="full"><label>Reason <span class="req">*</span></label><input name="reason" type="text" maxlength="300" required placeholder="Why this entry is being corrected"></div>
              </div>
              <button class="btn btn-sm btn-primary" type="submit" style="margin-top:.6rem">Save correction</button>
              <p class="hint">Payable amount and discount % are recalculated. The purchase must be verified again.</p>
            </form>
          </details>
        <?php endif; ?>
      </section>
      <?php endforeach; ?>
    </div>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ filters shared by tabs
$where = [];
$params = [];
foreach (['from' => '>=', 'to' => '<='] as $f => $op) {
    if (get($f) !== '' && DateTime::createFromFormat('!Y-m-d', get($f))) {
        $where[] = "d.created_at {$op} ?";
        $params[] = get($f) . ($f === 'from' ? ' 00:00:00' : ' 23:59:59');
    }
}

if ($tab === 'records') {
    if (in_array(get('status'), ['pending', 'verified', 'rejected'], true)) {
        $where[] = 'd.overall_status = ?';
        $params[] = get('status');
    }
    if (isset(MATCH_LABELS[get('match')])) {
        $where[] = 'd.match_state = ?';
        $params[] = get('match');
    }
    if (get('q') !== '') {
        $where[] = '(d.purchase_reference LIKE ? OR d.member_code LIKE ? OR d.full_name LIKE ? OR d.asp_code LIKE ? OR d.business_name LIKE ? OR d.me_inv LIKE ? OR d.ae_inv LIKE ?)';
        array_push($params, ...array_fill(0, 7, '%' . get('q') . '%'));
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    if (get('export') === 'csv') {
        $s = $pdo->prepare('SELECT d.created_at, d.purchase_reference, d.member_code, d.full_name, d.asp_code, d.business_name,
                                   d.me_bill, d.me_disc, d.ae_bill, d.ae_disc, d.match_state, d.overall_status FROM '
                           . DISCOUNT_PURCHASES_SQL . " {$whereSql} ORDER BY d.purchase_id DESC");
        $s->execute($params);
        admin_audit($pdo, 'export_discounts', 'discount_purchases', null, $whereSql ? 'Filtered export' : 'Full export');
        send_csv('aapla-sarthi-discounts-' . date('Y-m-d') . '.csv',
            ['Date', 'Reference', 'Member ID', 'Member', 'ASP code', 'Business', 'Member bill', 'Member discount',
             'ASP bill', 'ASP discount', 'Match', 'Status'], $s);
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM ' . DISCOUNT_PURCHASES_SQL . " {$whereSql}");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();
    [$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
    $s = $pdo->prepare('SELECT * FROM ' . DISCOUNT_PURCHASES_SQL . " {$whereSql}
                        ORDER BY (d.overall_status = 'pending') DESC, (d.match_state = 'mismatch') DESC, d.purchase_id DESC
                        LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}");
    $s->execute($params);
    $rows = $s->fetchAll();
    $counts = $pdo->query('SELECT
        SUM(d.overall_status = \'pending\') AS pending, SUM(d.match_state = \'mismatch\') AS mismatch,
        SUM(d.overall_status = \'verified\') AS verified, SUM(d.overall_status = \'rejected\') AS rejected FROM ' . DISCOUNT_PURCHASES_SQL)->fetch();
}

if ($tab === 'members' || $tab === 'business') {
    $byMember = $tab === 'members';
    $where[] = "d.overall_status = 'verified'";
    $whereSql = 'WHERE ' . implode(' AND ', $where);
    $groupCols = $byMember ? 'd.member_id, d.member_code AS code, d.full_name AS name' : 'd.asp_id, d.asp_code AS code, d.business_name AS name';
    $s = $pdo->prepare("SELECT {$groupCols}, COUNT(*) AS purchases, SUM(d.bill) AS bill, SUM(d.discount) AS discount, SUM(d.payable) AS payable,
                               MAX(d.created_at) AS last_at FROM " . DISCOUNT_PURCHASES_SQL . " {$whereSql}
                        GROUP BY " . ($byMember ? 'd.member_id, d.member_code, d.full_name' : 'd.asp_id, d.asp_code, d.business_name') . '
                        ORDER BY discount DESC');
    $s->execute($params);
    $groups = $s->fetchAll();
    if (get('export') === 'csv') {
        admin_audit($pdo, 'export_discounts', 'discount_purchases', null, $byMember ? 'Member-wise' : 'Business-wise');
        send_csv('aapla-sarthi-discounts-' . ($byMember ? 'member' : 'business') . '-wise-' . date('Y-m-d') . '.csv',
            [$byMember ? 'Member ID' : 'ASP code', $byMember ? 'Member' : 'Business', 'Purchases', 'Total bill', 'Total discount', 'Total payable', 'Last purchase'],
            array_map(fn($g) => [$g['code'], $g['name'], $g['purchases'], $g['bill'], $g['discount'], $g['payable'], $g['last_at']], $groups));
    }
}

if ($tab === 'reports') {
    $group = in_array(get('group'), ['day', 'week', 'month', 'year'], true) ? get('group') : 'month';
    $fmt = ['day' => '%Y-%m-%d', 'week' => '%x-W%v', 'month' => '%Y-%m', 'year' => '%Y'][$group];
    $where[] = "d.overall_status = 'verified'";
    $s = $pdo->prepare("SELECT DATE_FORMAT(d.created_at, '{$fmt}') AS period, COUNT(*) AS purchases, SUM(d.bill) AS bill,
                               SUM(d.discount) AS discount, SUM(d.payable) AS payable, COUNT(DISTINCT d.member_id) AS members,
                               COUNT(DISTINCT d.asp_id) AS businesses
                        FROM " . DISCOUNT_PURCHASES_SQL . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY period ORDER BY period');
    $s->execute($params);
    $report = $s->fetchAll();
    if (get('export') === 'csv') {
        admin_audit($pdo, 'export_discounts', 'discount_purchases', null, "Report by {$group}");
        send_csv("aapla-sarthi-discount-report-by-{$group}.csv",
            ['Period', 'Purchases', 'Total bill', 'Total discount', 'Total payable', 'Members', 'Businesses'], $report);
    }
}

$pageTitle = 'Discounts';
$active = 'discounts';
require __DIR__ . '/includes/layout_top.php';
$dateFilters = function () { ?>
  <div><label for="from">From</label><input id="from" name="from" type="date" value="<?= e(get('from')) ?>"></div>
  <div><label for="to">To</label><input id="to" name="to" type="date" value="<?= e(get('to')) ?>"></div>
<?php };
?>
<nav class="tabs" aria-label="Discounts">
  <?php foreach (['records' => 'All records', 'members' => 'Member-wise', 'business' => 'Business-wise', 'reports' => 'Reports'] as $t => $label): ?>
    <a href="discounts.php?tab=<?= $t ?>" class="<?= $tab === $t ? 'active' : '' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'records'): ?>
<div class="stats">
  <a class="stat<?= $counts['pending'] ? ' attn' : '' ?>" href="discounts.php?status=pending"><b><?= (int) $counts['pending'] ?></b><span>Waiting for verification</span></a>
  <a class="stat<?= $counts['mismatch'] ? ' attn' : '' ?>" href="discounts.php?match=mismatch"><b><?= (int) $counts['mismatch'] ?></b><span>Member and ASP amounts differ</span></a>
  <a class="stat" href="discounts.php?status=verified"><b><?= (int) $counts['verified'] ?></b><span>Verified</span></a>
  <a class="stat" href="discounts.php?status=rejected"><b><?= (int) $counts['rejected'] ?></b><span>Rejected</span></a>
</div>
<form class="filters" method="get">
  <div><label for="status">Status</label><select id="status" name="status"><option value="">All</option>
    <?php foreach (['pending', 'verified', 'rejected'] as $st): ?><option value="<?= $st ?>" <?= get('status') === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option><?php endforeach; ?></select></div>
  <div><label for="match">Member vs ASP</label><select id="match" name="match"><option value="">All</option>
    <?php foreach (MATCH_LABELS as $k => $label): ?><option value="<?= $k ?>" <?= get('match') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
  <?php $dateFilters(); ?>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e(get('q')) ?>" placeholder="Reference, member, ASP, invoice"></div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null])) ?>">Export CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No discount records found.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Purchase</th><th>Member</th><th>Business (ASP)</th><th>Member entry</th><th>ASP entry</th><th>Member vs ASP</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $d): ?>
      <tr>
        <td data-label="Purchase"><b><?= e($d['purchase_reference']) ?></b><span class="sub"><?= e($dt($d['created_at'])) ?></span></td>
        <td data-label="Member"><?= e($d['member_code'] ?? '—') ?><span class="sub"><?= e($d['full_name'] ?? '') ?></span></td>
        <td data-label="Business"><?= e($d['asp_code'] ?? '—') ?><span class="sub"><?= e($d['business_name'] ?? '') ?></span></td>
        <td data-label="Member entry" class="num"><?= $d['me_id'] ? e(rupees($d['me_bill'])) . '<span class="sub">−' . e(rupees($d['me_disc'])) . '</span>' : '—' ?></td>
        <td data-label="ASP entry" class="num"><?= $d['ae_id'] ? e(rupees($d['ae_bill'])) . '<span class="sub">−' . e(rupees($d['ae_disc'])) . '</span>' : '—' ?></td>
        <td data-label="Member vs ASP"><?= match_badge($d['match_state']) ?></td>
        <td data-label="Status"><?= discount_status_badge($d['overall_status']) ?></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="discounts.php?purchase=<?= (int) $d['purchase_id'] ?>">Open</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> purchases</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'members' || $tab === 'business'): ?>
<p class="hint" style="margin-top:-.5rem">Verified purchases only. Each purchase is counted once.</p>
<form class="filters" method="get">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <?php $dateFilters(); ?>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv'])) ?>">Export CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$groups): ?>
    <p class="empty">No verified discounts in this period.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th><?= $byMember ? 'Member' : 'Business (ASP)' ?></th><th>Purchases</th><th>Total bill</th><th>Total discount</th><th>Discount %</th><th>Total payable</th><th>Last purchase</th></tr></thead>
    <tbody>
    <?php foreach ($groups as $g): ?>
      <tr>
        <td data-label="<?= $byMember ? 'Member' : 'Business' ?>"><b><?= e($g['code'] ?? '—') ?></b><span class="sub"><?= e($g['name'] ?? '') ?></span></td>
        <td data-label="Purchases" class="num"><?= (int) $g['purchases'] ?></td>
        <td data-label="Total bill" class="num"><?= e(rupees($g['bill'])) ?></td>
        <td data-label="Total discount" class="num"><b><?= e(rupees($g['discount'])) ?></b></td>
        <td data-label="Discount %" class="num"><?= e(discount_percent_text($g['bill'], $g['discount'])) ?></td>
        <td data-label="Total payable" class="num"><?= e(rupees($g['payable'])) ?></td>
        <td data-label="Last purchase"><?= e($dt($g['last_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'reports'): ?>
<p class="hint" style="margin-top:-.5rem">Verified purchases only. Each purchase is counted once.</p>
<form class="filters" method="get">
  <input type="hidden" name="tab" value="reports">
  <div><label for="group">Show by</label><select id="group" name="group">
    <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year'] as $g => $label): ?><option value="<?= $g ?>" <?= $group === $g ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
  <?php $dateFilters(); ?>
  <button class="btn btn-blue" type="submit">Show</button>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv'])) ?>">Export CSV</a>
</form>
<div class="table-wrap">
  <?php if (!$report): ?>
    <p class="empty">No verified discounts in this period.</p>
  <?php else: $t = ['purchases' => 0, 'bill' => 0, 'discount' => 0, 'payable' => 0]; ?>
  <table class="stack">
    <thead><tr><th>Period</th><th>Purchases</th><th>Members</th><th>Businesses</th><th>Total bill</th><th>Total discount</th><th>Discount %</th><th>Total payable</th></tr></thead>
    <tbody>
    <?php foreach ($report as $r): foreach ($t as $k => $_) { $t[$k] += $r[$k]; } ?>
      <tr><td data-label="Period"><b><?= e($r['period']) ?></b></td><td data-label="Purchases" class="num"><?= (int) $r['purchases'] ?></td>
        <td data-label="Members" class="num"><?= (int) $r['members'] ?></td><td data-label="Businesses" class="num"><?= (int) $r['businesses'] ?></td>
        <td data-label="Total bill" class="num"><?= e(rupees($r['bill'])) ?></td><td data-label="Total discount" class="num"><b><?= e(rupees($r['discount'])) ?></b></td>
        <td data-label="Discount %" class="num"><?= e(discount_percent_text($r['bill'], $r['discount'])) ?></td><td data-label="Total payable" class="num"><?= e(rupees($r['payable'])) ?></td></tr>
    <?php endforeach; ?>
      <tr style="background:var(--blue-soft)"><td data-label="Period"><b>Total</b></td><td data-label="Purchases" class="num"><?= (int) $t['purchases'] ?></td><td></td><td></td>
        <td data-label="Total bill" class="num"><?= e(rupees($t['bill'])) ?></td><td data-label="Total discount" class="num"><b><?= e(rupees($t['discount'])) ?></b></td>
        <td data-label="Discount %" class="num"><?= e(discount_percent_text($t['bill'], $t['discount'])) ?></td><td data-label="Total payable" class="num"><?= e(rupees($t['payable'])) ?></td></tr>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';