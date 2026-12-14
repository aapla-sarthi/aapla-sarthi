<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/cards_lib.php';
require __DIR__ . '/includes/payments_lib.php';
$me = require_admin();

/*
 * Card Management (brief 13-C, 6-E/F and 20): member IDs, digital PDF cards,
 * QR code verification, activation date, expiry and status, renewals.
 */

// ------------------------------------------------------------ PDF / QR file (admin only)
if (in_array(get('file'), ['pdf', 'qr'], true)) {
    $s = $pdo->prepare('SELECT card_number, pdf_path, qr_code_path FROM member_cards WHERE id = ?');
    $s->execute([(int) get('id')]);
    $c = $s->fetch();
    $rel = $c ? (get('file') === 'pdf' ? $c['pdf_path'] : $c['qr_code_path']) : null;
    $root = realpath(PROJECT_ROOT);
    $abs = $rel ? realpath(PROJECT_ROOT . '/' . ltrim($rel, '/')) : false;
    $allowed = $abs && (str_starts_with($abs, $root . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR)
                     || str_starts_with($abs, $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR));
    if (!$allowed || !is_file($abs)) {
        flash('error', 'That file is not available.');
        redirect('cards.php?id=' . (int) get('id'));
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($abs);
    if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/svg+xml', 'image/webp'], true)) {
        flash('error', 'That file is not a card PDF or QR image.');
        redirect('cards.php?id=' . (int) get('id'));
    }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $c['card_number']) . '-' . get('file') . '.' . pathinfo($abs, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($abs);
    exit;
}

// ------------------------------------------------------------ actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $id = (int) post('id');
    $reason = mb_substr(post('reason'), 0, 300);
    $back = $id ? "cards.php?id={$id}" : 'cards.php';

    try {
        if ($action === 'apply_rules') {
            [$act, $exp] = apply_card_rules($pdo);
            admin_audit($pdo, 'apply_card_rules', 'member_cards', null, "Activated {$act}, expired {$exp}");
            flash('success', "Rules applied: {$act} card(s) activated, {$exp} card(s) marked expired.");
            redirect('cards.php');
        }

        $s = $pdo->prepare('SELECT * FROM member_cards WHERE id = ?');
        $s->execute([$id]);
        $c = $s->fetch();
        if (!$c) {
            throw new RuntimeException('Card not found.');
        }
        if ($reason === '') {
            throw new RuntimeException('Enter a reason. It is saved in the activity log.');
        }

        switch ($action) {
            case 'suspend':
                if (!in_array($c['status'], ['active', 'inactive'], true)) {
                    throw new RuntimeException('Only active or waiting cards can be suspended.');
                }
                $new = 'blocked';
                break;
            case 'unsuspend':
                if ($c['status'] !== 'blocked') {
                    throw new RuntimeException('This card is not suspended.');
                }
                $new = card_status_by_dates($c);
                break;
            case 'cancel':
                if ($c['status'] === 'cancelled') {
                    throw new RuntimeException('This card is already cancelled.');
                }
                $new = 'cancelled';
                break;
            case 'dates':
                $act = post('activation_date');
                $exp = post('expiry_date');
                if (!DateTime::createFromFormat('!Y-m-d', $act)) {
                    throw new RuntimeException('Enter a valid activation date.');
                }
                if ($exp !== '' && !DateTime::createFromFormat('!Y-m-d', $exp)) {
                    throw new RuntimeException('Enter a valid expiry date.');
                }
                if ($exp !== '' && $exp <= $act) {
                    throw new RuntimeException('Expiry date must be after the activation date.');
                }
                $newRow = $c;
                $newRow['activation_date'] = $act . ' 00:00:00';
                $newRow['expiry_date'] = $exp ?: null;
                [$before, $after] = changed_fields(
                    ['act' => substr((string) $c['activation_date'], 0, 10), 'exp' => (string) $c['expiry_date']],
                    ['act' => $act, 'exp' => $exp],
                    ['act' => 'Activation date', 'exp' => 'Expiry date']
                );
                if (!$after) {
                    flash('info', 'No changes to save.');
                    redirect($back);
                }
                // A suspended or cancelled card keeps its status; otherwise the status follows the new dates.
                $status = in_array($c['status'], ['blocked', 'cancelled'], true) ? $c['status'] : card_status_by_dates($newRow);
                if ($status !== $c['status']) {
                    $before['Status'] = $c['status'];
                    $after['Status'] = $status;
                }
                $pdo->prepare('UPDATE member_cards SET activation_date = ?, expiry_date = ?, status = ? WHERE id = ?')
                    ->execute([$newRow['activation_date'], $newRow['expiry_date'], $status, $id]);
                admin_audit($pdo, 'update_card_dates', 'member_cards', $id, "{$c['card_number']}. Reason: {$reason}", $before, $after);
                flash('success', "Dates for card {$c['card_number']} saved.");
                redirect($back);
            default:
                throw new RuntimeException('Unknown action.');
        }

        $pdo->prepare('UPDATE member_cards SET status = ? WHERE id = ?')->execute([$new, $id]);
        admin_audit($pdo, "{$action}_card", 'member_cards', $id, "{$c['card_number']}. Reason: {$reason}",
            ['Status' => $c['status']], ['Status' => $new]);
        flash('success', "Card {$c['card_number']}: " . CARD_STATUS_LABELS[$new] . '.');
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect($back);
}

$dt = fn($v) => $v ? date('d M Y', strtotime($v)) : '—';

// ------------------------------------------------------------ detail
$id = (int) get('id');
if ($id > 0) {
    $s = $pdo->prepare('SELECT c.*, m.member_code, m.full_name, m.mobile, m.email, m.status AS member_status,
                               r.registration_type, r.amount AS registration_amount ' . CARD_FROM . '
                        LEFT JOIN member_registrations r ON r.id = c.registration_id WHERE c.id = ?');
    $s->execute([$id]);
    $c = $s->fetch();
    if (!$c) {
        flash('error', 'Card not found.');
        redirect('cards.php');
    }
    $ren = $pdo->prepare('SELECT * FROM card_renewals WHERE card_id = ? ORDER BY created_at DESC');
    $ren->execute([$id]);
    $renewals = $ren->fetchAll();
    $pay = $pdo->prepare("SELECT id, amount, status, verification_status, payment_date FROM payments WHERE registration_id = ? ORDER BY id DESC");
    $pay->execute([$c['registration_id']]);
    $payments = $pay->fetchAll();
    $byDates = card_status_by_dates($c);

    $pageTitle = 'Card ' . $c['card_number'];
    $active = 'cards';
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="cards.php">← All cards</a></p>
    <?php if (!in_array($c['status'], ['blocked', 'cancelled'], true) && $byDates !== $c['status']): ?>
      <div class="alert alert-info">By its dates this card should be <b><?= e(CARD_STATUS_LABELS[$byDates]) ?></b>. Use “Apply activation &amp; expiry rules” on the card list to update it.</div>
    <?php endif; ?>
    <div class="grid-2">
      <section class="card">
        <h2><?= e(ucfirst($c['card_type'])) ?> Card <?= e($c['card_number']) ?></h2>
        <dl class="kv">
          <dt>Status</dt><dd><?= card_badge($c['status']) ?></dd>
          <dt>Registration date</dt><dd><?= e($dt($c['registration_date'])) ?></dd>
          <dt>Payment date</dt><dd><?= e($dt($c['payment_date'])) ?></dd>
          <dt>Activation date</dt><dd><?= e($dt($c['activation_date'])) ?></dd>
          <dt>Expiry date</dt><dd><?= e($dt($c['expiry_date'])) ?></dd>
          <dt>PDF / QR</dt><dd><?= e(ucfirst($c['generation_status'])) ?><?= $c['generated_at'] ? ' on ' . e($dt($c['generated_at'])) : '' ?></dd>
        </dl>
        <div class="actions" style="margin-top:.75rem">
          <?php if ($c['pdf_path']): ?><a class="btn btn-sm btn-light" href="cards.php?file=pdf&id=<?= (int) $c['id'] ?>" target="_blank" rel="noopener">Open PDF card</a><?php endif; ?>
          <?php if ($c['qr_code_path']): ?><a class="btn btn-sm btn-light" href="cards.php?file=qr&id=<?= (int) $c['id'] ?>" target="_blank" rel="noopener">Open QR code</a><?php endif; ?>
        </div>
      </section>
      <section class="card">
        <h2>Member</h2>
        <dl class="kv">
          <dt>Member ID</dt><dd><?= e($c['member_code'] ?? '—') ?></dd>
          <dt>Name</dt><dd><?= e($c['full_name'] ?? '—') ?></dd>
          <dt>Mobile</dt><dd><?= e($c['mobile'] ?? '—') ?></dd>
          <dt>Email</dt><dd><?= e($c['email'] ?? '—') ?></dd>
          <dt>Member status</dt><dd><?= e(ucfirst((string) ($c['member_status'] ?? '—'))) ?></dd>
          <dt>Registered via</dt><dd><?= e(ucfirst(str_replace('_', ' ', (string) ($c['registration_type'] ?? '—')))) ?></dd>
        </dl>
        <?php foreach ($payments as $p): ?>
          <p class="hint">Payment <a href="payments.php?id=<?= (int) $p['id'] ?>">#<?= (int) $p['id'] ?></a>: <?= e(rupees($p['amount'])) ?> · <?= payment_status_badge($p['status']) ?> <?= payment_status_badge($p['verification_status']) ?></p>
        <?php endforeach; ?>
      </section>
    </div>

    <section class="card">
      <h2>Manage card</h2>
      <div class="grid-2">
        <form method="post"><?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="action" value="dates">
          <h3 style="margin:0 0 .25rem;font-size:1rem">Activation and expiry dates</h3>
          <div class="form-grid">
            <div><label for="activation_date">Activation date</label><input id="activation_date" name="activation_date" type="date" required value="<?= e(substr((string) $c['activation_date'], 0, 10)) ?>"></div>
            <div><label for="expiry_date">Expiry date</label><input id="expiry_date" name="expiry_date" type="date" value="<?= e((string) $c['expiry_date']) ?>"></div>
          </div>
          <label for="reason_dates">Reason <span class="req">*</span></label>
          <input id="reason_dates" name="reason" type="text" maxlength="300" required placeholder="Why the dates are being changed">
          <p class="hint">By default the card activates 30 days after registration.</p>
          <button class="btn btn-primary btn-sm" type="submit">Save dates</button>
        </form>
        <div>
          <h3 style="margin:0 0 .25rem;font-size:1rem">Status</h3>
          <?php
          $acts = [];
          if (in_array($c['status'], ['active', 'inactive'], true)) $acts['suspend'] = ['Suspend card', 'btn-bad'];
          if ($c['status'] === 'blocked') $acts['unsuspend'] = ['Remove suspension', 'btn-ok'];
          if ($c['status'] !== 'cancelled') $acts['cancel'] = ['Cancel card', 'btn-bad'];
          foreach ($acts as $act => [$label, $cls]): ?>
            <form method="post" style="margin-bottom:.6rem"<?= $act === 'cancel' ? ' data-confirm="Cancel card ' . e($c['card_number']) . '? It stops working permanently."' : '' ?>><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="action" value="<?= e($act) ?>">
              <div class="actions">
                <input name="reason" type="text" maxlength="300" required placeholder="Reason" aria-label="Reason" style="flex:1;min-width:160px">
                <button class="btn btn-sm <?= $cls ?>" type="submit"><?= e($label) ?></button>
              </div>
            </form>
          <?php endforeach; ?>
          <?php if (!$acts): ?><p class="hint">This card is cancelled.</p><?php endif; ?>
        </div>
      </div>
    </section>

    <section class="card">
      <h2>Renewals</h2>
      <?php if (!$renewals): ?>
        <p class="empty">No renewals for this card yet.</p>
      <?php else: ?>
        <div class="table-wrap"><table class="stack">
          <thead><tr><th>Requested</th><th>Old expiry</th><th>New expiry</th><th>Status</th><th>Renewed on</th></tr></thead>
          <tbody><?php foreach ($renewals as $rn): ?>
            <tr><td data-label="Requested"><?= e($dt($rn['created_at'])) ?></td><td data-label="Old expiry"><?= e($dt($rn['old_expiry_date'])) ?></td>
              <td data-label="New expiry"><?= e($dt($rn['new_expiry_date'])) ?></td><td data-label="Status"><?= payment_status_badge($rn['renewal_status']) ?></td>
              <td data-label="Renewed on"><?= e($dt($rn['renewed_at'])) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
      <p class="hint">Renewals are paid through the Health/Gold Card module; their history is shown here.</p>
    </section>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ list
$verify = get('verify');
$verified = null;
if ($verify !== '') {
    $s = $pdo->prepare('SELECT c.*, m.member_code, m.full_name ' . CARD_FROM . ' WHERE c.card_number = ? OR c.verification_token = ? LIMIT 1');
    $s->execute([strtoupper($verify), $verify]);
    $verified = $s->fetch() ?: false;
}

$where = [];
$params = [];
$view = get('view');
if (in_array(get('status'), CARD_STATUSES, true)) {
    $where[] = 'c.status = ?';
    $params[] = get('status');
}
if (in_array(get('card'), ['health', 'gold'], true)) {
    $where[] = 'c.card_type = ?';
    $params[] = get('card');
}
if ($view === 'due_activation') {
    $where[] = CARD_DUE_ACTIVATION_SQL;
} elseif ($view === 'due_expiry') {
    $where[] = CARD_DUE_EXPIRY_SQL;
} elseif ($view === 'expiring') {
    $where[] = "c.status = 'active' AND c.expiry_date BETWEEN CURDATE() AND (CURDATE() + INTERVAL 30 DAY)";
}
if (get('q') !== '') {
    $where[] = '(c.card_number LIKE ? OR m.member_code LIKE ? OR m.full_name LIKE ? OR m.mobile LIKE ?)';
    array_push($params, ...array_fill(0, 4, '%' . get('q') . '%'));
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

if (get('export') === 'csv') {
    $s = $pdo->prepare('SELECT c.card_number, c.card_type, m.member_code, m.full_name, m.mobile, c.status, c.registration_date,
                               c.payment_date, c.activation_date, c.expiry_date, c.generation_status ' . CARD_FROM . " {$whereSql} ORDER BY c.id DESC");
    $s->execute($params);
    admin_audit($pdo, 'export_cards', 'member_cards', null, $whereSql ? 'Filtered export' : 'Full export');
    send_csv('aapla-sarthi-cards-' . date('Y-m-d') . '.csv',
        ['Card number', 'Card', 'Member ID', 'Name', 'Mobile', 'Status', 'Registered', 'Paid', 'Activation', 'Expiry', 'PDF/QR'], $s);
}

$cnt = $pdo->prepare('SELECT COUNT(*) ' . CARD_FROM . " {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));
$list = $pdo->prepare('SELECT c.*, m.member_code, m.full_name ' . CARD_FROM . " {$whereSql} ORDER BY c.id DESC LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}");
$list->execute($params);
$rows = $list->fetchAll();

$stats = $pdo->query('SELECT status, COUNT(*) FROM member_cards GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$dueAct = (int) $pdo->query('SELECT COUNT(*) FROM member_cards c WHERE ' . CARD_DUE_ACTIVATION_SQL)->fetchColumn();
$dueExp = (int) $pdo->query('SELECT COUNT(*) FROM member_cards c WHERE ' . CARD_DUE_EXPIRY_SQL)->fetchColumn();
$expiring = (int) $pdo->query("SELECT COUNT(*) FROM member_cards c WHERE c.status = 'active' AND c.expiry_date BETWEEN CURDATE() AND (CURDATE() + INTERVAL 30 DAY)")->fetchColumn();

$pageTitle = 'Cards';
$active = 'cards';
require __DIR__ . '/includes/layout_top.php';
?>
<div class="stats">
  <a class="stat" href="cards.php?status=active"><b><?= (int) ($stats['active'] ?? 0) ?></b><span>Active cards</span></a>
  <a class="stat" href="cards.php?status=inactive"><b><?= (int) ($stats['inactive'] ?? 0) ?></b><span>Waiting for activation</span></a>
  <a class="stat<?= $expiring ? ' attn' : '' ?>" href="cards.php?view=expiring"><b><?= $expiring ?></b><span>Expiring in 30 days</span></a>
  <a class="stat" href="cards.php?status=expired"><b><?= (int) ($stats['expired'] ?? 0) ?></b><span>Expired</span></a>
  <a class="stat" href="cards.php?status=blocked"><b><?= (int) ($stats['blocked'] ?? 0) ?></b><span>Suspended</span></a>
</div>

<div class="grid-2">
  <section class="card">
    <h2>Verify a card</h2>
    <form class="filters" method="get" style="margin:0">
      <div style="flex:1;min-width:180px"><label for="verify">Card number</label><input id="verify" name="verify" type="text" value="<?= e($verify) ?>" placeholder="e.g. H0001"></div>
      <button class="btn btn-blue" type="submit">Verify</button>
    </form>
    <?php if ($verified === false): ?>
      <div class="alert alert-error" style="margin-top:.75rem">No card found with that number.</div>
    <?php elseif ($verified): ?>
      <div class="alert alert-<?= $verified['status'] === 'active' ? 'success' : 'error' ?>" style="margin-top:.75rem">
        <b><?= e($verified['card_number']) ?></b> · <?= e($verified['full_name'] ?? '') ?> (<?= e($verified['member_code'] ?? '') ?>) ·
        <?= e(CARD_STATUS_LABELS[$verified['status']] ?? $verified['status']) ?><?= $verified['expiry_date'] ? ' · valid till ' . e($dt($verified['expiry_date'])) : '' ?>
        · <a href="cards.php?id=<?= (int) $verified['id'] ?>">Open</a>
      </div>
    <?php endif; ?>
    <p class="hint">Shows the same result as scanning the card's QR code.</p>
  </section>
  <section class="card">
    <h2>Activation &amp; expiry rules</h2>
    <p><a href="cards.php?view=due_activation"><?= $dueAct ?> card(s)</a> have reached their activation date. <a href="cards.php?view=due_expiry"><?= $dueExp ?> card(s)</a> are past their expiry date.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="apply_rules">
      <button class="btn btn-primary" type="submit" <?= $dueAct + $dueExp ? '' : 'disabled' ?>>Apply activation &amp; expiry rules</button>
    </form>
    <p class="hint">Activates paid cards whose activation date (30 days after registration) has come, and marks cards past their expiry date as expired. Suspended and cancelled cards are not changed.</p>
  </section>
</div>

<form class="filters" method="get">
  <div><label for="status">Status</label><select id="status" name="status"><option value="">All</option>
    <?php foreach (CARD_STATUSES as $st): ?><option value="<?= e($st) ?>" <?= get('status') === $st ? 'selected' : '' ?>><?= e(CARD_STATUS_LABELS[$st]) ?></option><?php endforeach; ?></select></div>
  <div><label for="card">Card</label><select id="card" name="card"><option value="">All</option>
    <option value="health" <?= get('card') === 'health' ? 'selected' : '' ?>>Health</option><option value="gold" <?= get('card') === 'gold' ? 'selected' : '' ?>>Gold</option></select></div>
  <div style="flex:1;min-width:180px"><label for="q">Search</label><input id="q" name="q" type="search" value="<?= e(get('q')) ?>" placeholder="Card number, member ID, name, mobile"></div>
  <?php if ($view): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($whereSql): ?><a class="btn btn-light" href="cards.php">Clear</a><?php endif; ?>
  <a class="btn btn-light" href="<?= e(qs(['export' => 'csv', 'page' => null, 'verify' => null])) ?>">Export CSV</a>
</form>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No cards found.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr><th>Card</th><th>Member</th><th>Registered</th><th>Activation</th><th>Expiry</th><th>Status</th><th>PDF/QR</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): ?>
      <tr>
        <td data-label="Card"><b><?= e($c['card_number']) ?></b><span class="sub"><?= e(ucfirst($c['card_type'])) ?> card</span></td>
        <td data-label="Member"><?= e($c['member_code'] ?? '—') ?><span class="sub"><?= e($c['full_name'] ?? '') ?></span></td>
        <td data-label="Registered"><?= e($dt($c['registration_date'])) ?></td>
        <td data-label="Activation"><?= e($dt($c['activation_date'])) ?></td>
        <td data-label="Expiry"><?= e($dt($c['expiry_date'])) ?></td>
        <td data-label="Status"><?= card_badge($c['status']) ?></td>
        <td data-label="PDF/QR"><?= e(ucfirst($c['generation_status'])) ?></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="cards.php?id=<?= (int) $c['id'] ?>">Manage</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> cards</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
