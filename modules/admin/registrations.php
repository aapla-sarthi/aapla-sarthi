<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_admin();

/*
 * Registration management for Vendors, Distributors and Members (Health / Gold Card)
 * (central tables in database/schema.sql). Tie-up / ASP applications are on partners.php.
 * Table and column names come only from this whitelist, never from input.
 *
 * Vendors and distributors use approval_status + activation_status, shown as:
 *   pending, approved, rejected, suspended (= activation_status 'blocked').
 * Members use members.status.
 */
const APPROVAL_STATE_SQL = [
    'pending'   => "approval_status = 'pending'",
    'approved'  => "approval_status = 'approved' AND activation_status <> 'blocked'",
    'rejected'  => "approval_status = 'rejected'",
    'suspended' => "activation_status = 'blocked'",
];
const MEMBER_STATUSES = ['pending', 'approved', 'active', 'inactive', 'rejected', 'blocked'];
require_once __DIR__ . '/includes/card_plans_lib.php';
$cardTypes = card_series($pdo) + ['none' => 'No card'];
// A member's card type comes from their latest registration (member_registrations).
const MEMBER_CARD_SQL = '(SELECT r.card_type FROM member_registrations r WHERE r.member_id = members.id ORDER BY r.id DESC LIMIT 1)';

$types = [
    'vendors' => [
        'label' => 'Vendors', 'code' => 'vendor_code', 'name' => 'business_name', 'person' => 'contact_person',
        'phone' => 'contact_number', 'extra' => 'business_category', 'extra_label' => 'Category',
        'date' => 'application_date', 'model' => 'approval',
        // Approval also creates the vendor's login and emails it, so it stays in the Vendor module.
        'managed_by' => '../vendors/admin_vendors.php', 'managed_label' => 'Vendor management page',
    ],
    'distributors' => [
        'label' => 'Distributors', 'code' => 'distributor_code', 'name' => 'name', 'person' => null,
        'phone' => 'mobile', 'extra' => null, 'extra_label' => null,
        'date' => 'registered_at', 'model' => 'approval',
        // Approval also creates the distributor's login, so it stays in the Distributor module.
        'managed_by' => '../distributors/admin/approvals.php', 'managed_label' => 'Distributor approvals page',
    ],
    'members' => [
        'label' => 'Members', 'code' => 'member_code', 'name' => 'full_name', 'person' => null,
        'phone' => 'mobile', 'extra' => 'registration_type', 'extra_label' => 'Registered via',
        'date' => 'registered_at', 'model' => 'member',
    ],
];

// action => [allowed current states, columns to set]
$transitions = [
    'vendors'      => [],
    'distributors' => [],
    'members' => [
        'approve'  => [['pending', 'rejected'], ['status' => 'approved']],
        'reject'   => [['pending'], ['status' => 'rejected']],
        // Card eligibility still depends on verified payment + activation rule (Team B).
        'suspend'  => [['approved', 'active'], ['status' => 'blocked']],
        'activate' => [['blocked'], ['status' => 'active']],
    ],
];

function reg_state(array $row, string $model): string
{
    if ($model === 'member') {
        return $row['status'];
    }
    return $row['activation_status'] === 'blocked' ? 'suspended' : $row['approval_status'];
}

function reg_states(string $model): array
{
    return $model === 'member' ? MEMBER_STATUSES : array_keys(APPROVAL_STATE_SQL);
}

/**
 * Every filled-in field of an application, so the admin can verify it
 * before approving. Columns other teams add later appear automatically.
 * Returns [[label, value], ...].
 */
function registration_details(array $row): array
{
    $labels = [
        'vendor_code' => 'Vendor ID', 'distributor_code' => 'Distributor ID', 'member_code' => 'Member ID',
        'business_name' => 'Business name', 'name' => 'Name', 'full_name' => 'Name', 'business_category' => 'Category',
        'contact_person' => 'Contact person', 'contact_number' => 'Contact number', 'mobile' => 'Mobile',
        'alternate_number' => 'Alternate number', 'alternate_mobile' => 'Alternate mobile', 'email' => 'Email',
        'address' => 'Address', 'landmark' => 'Landmark', 'district' => 'District', 'pincode' => 'Pincode',
        'date_of_birth' => 'Date of birth', 'gender' => 'Gender', 'registration_type' => 'Registered via', 'card_type' => 'Card',
        'application_date' => 'Applied on', 'registered_at' => 'Registered on', 'approved_at' => 'Approved on',
        'approval_status' => 'Approval', 'activation_status' => 'Activation', 'status' => 'Status',
        'rejection_reason' => 'Rejection reason', 'terms_accepted_at' => 'Terms accepted on',
    ];
    $skip = ['id', 'user_id', 'approved_by', 'created_at', 'updated_at', 'terms_accepted', 'photograph_path'];
    $out = [];
    foreach ($row as $col => $value) {
        if (in_array($col, $skip, true) || $value === null || $value === ''
            || str_contains($col, 'password') || str_ends_with($col, '_hash')) {
            continue;
        }
        if ((str_ends_with($col, '_at') || str_ends_with($col, '_date') || $col === 'date_of_birth') && strtotime((string) $value)) {
            $value = date(str_ends_with($col, '_at') || $col === 'application_date' ? 'd M Y, H:i' : 'd M Y', strtotime((string) $value));
        }
        $out[] = [$labels[$col] ?? ucfirst(str_replace('_', ' ', $col)), (string) $value];
    }
    return $out;
}

$type = get('type', 'vendors');
if (!isset($types[$type])) {
    $type = 'vendors';
}
$T = $types[$type];

// ------------------------------------------------------------ POST: action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $ptype  = post('type');
    $action = post('action');
    $id     = filter_var(post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $note   = mb_substr(post('note'), 0, 500);

    if (!isset($types[$ptype], $transitions[$ptype][$action])) {
        flash('error', 'Unknown action.');
        redirect('registrations.php');
    }
    if ($id === false) {
        flash('error', $ptype === 'members' ? 'Invalid member ID.' : 'Invalid record ID.');
        redirect('registrations.php' . qs(['type' => $ptype]));
    }
    [$from, $sets] = $transitions[$ptype][$action];
    $model = $types[$ptype]['model'];

    $pdo->beginTransaction();
    try {
        $row = $pdo->prepare("SELECT * FROM {$ptype} WHERE id = ? FOR UPDATE");
        $row->execute([$id]);
        $rec = $row->fetch();
        if (!$rec) {
            throw new RuntimeException('Record not found.');
        }
        $state = reg_state($rec, $model);
        if (!in_array($state, $from, true)) {
            throw new RuntimeException("Cannot {$action}: record is already {$state}.");
        }

        $cols = [];
        $vals = [];
        foreach ($sets as $col => $val) {
            $cols[] = "{$col} = ?";
            $vals[] = $val;
        }
        if ($action === 'approve' && $model !== 'member') {
            $cols[] = 'approved_at = NOW()';
            $cols[] = 'approved_by = ?';
            $cols[] = 'rejection_reason = NULL';
            $vals[] = $me['id'];
        }
        if ($action === 'reject' && $model !== 'member' && $note !== '') {
            $cols[] = 'rejection_reason = ?';
            $vals[] = $note;
        }
        $vals[] = $id;
        $pdo->prepare("UPDATE {$ptype} SET " . implode(', ', $cols) . ' WHERE id = ?')->execute($vals);

        $auditBefore = ['Status' => $state];
        $auditAfter  = ['Status' => reg_state(array_merge($rec, $sets), $model)];
        $revokedCount = 0;
        $linkedUserId = (int) ($rec['user_id'] ?? 0);

        if ($ptype === 'members' && $linkedUserId > 0) {
            $uStmt = $pdo->prepare('SELECT status FROM users WHERE id = ? FOR UPDATE');
            $uStmt->execute([$linkedUserId]);
            $prevUserStatus = $uStmt->fetchColumn();
            if ($prevUserStatus !== false) {
                $prevUserStatusStr = (string) $prevUserStatus;
                $auditBefore['UserStatus'] = $prevUserStatusStr;

                if ($action === 'suspend') {
                    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM login_instances WHERE user_id = ? AND revoked_at IS NULL');
                    $cntStmt->execute([$linkedUserId]);
                    $revokedCount = (int) $cntStmt->fetchColumn();

                    $pdo->prepare("UPDATE users SET status = 'blocked' WHERE id = ?")->execute([$linkedUserId]);
                    $revoked = function_exists('revoke_all_user_login_instances')
                        ? revoke_all_user_login_instances($linkedUserId, null, $pdo)
                        : false;
                    if (!$revoked) {
                        throw new RuntimeException('Unable to revoke active login sessions for this member.');
                    }
                    $auditAfter['UserStatus'] = 'blocked';
                    $auditAfter['RevokedSessions'] = $revokedCount;
                } elseif ($action === 'activate') {
                    if ($prevUserStatusStr === 'rejected') {
                        throw new RuntimeException('Cannot reactivate a rejected user account.');
                    }
                    if (in_array($prevUserStatusStr, ['blocked', 'inactive'], true)) {
                        $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ? AND status IN ('blocked', 'inactive')")
                            ->execute([$linkedUserId]);
                        $auditAfter['UserStatus'] = 'active';
                    } else {
                        $auditAfter['UserStatus'] = $prevUserStatusStr;
                    }
                }
            }
        }

        $newState = $auditAfter['Status'];
        $code = $rec[$types[$ptype]['code']];
        $auditDesc = trim(
            $rec[$types[$ptype]['name']] . " ({$code})"
            . ($linkedUserId > 0 ? " | User #{$linkedUserId}" : '')
            . ($action === 'suspend' ? " | Revoked {$revokedCount} active session(s)" : '')
            . ($note !== '' ? ". Reason: {$note}" : '')
        );
        admin_audit($pdo, "{$action}_" . rtrim($ptype, 's'), $ptype, $id, $auditDesc, $auditBefore, $auditAfter);
        if (function_exists('log_system_event')) {
            log_system_event($pdo, "{$action}_" . rtrim($ptype, 's'), 'admin', $auditDesc, (int) $me['id']);
        }
        $pdo->commit();

        flash('success', $rec[$types[$ptype]['name']] . " ({$code}): {$newState}.");
    } catch (RuntimeException $ex) {
        $pdo->rollBack();
        flash('error', $ex->getMessage());
    }
    redirect('registrations.php' . qs(['type' => $ptype]));
}

// ------------------------------------------------------------ GET: list
$status = get('status');
$q      = get('q');
$where  = [];
$params = [];
if ($T['model'] === 'member' && in_array($status, MEMBER_STATUSES, true)) {
    $where[]  = 'status = ?';
    $params[] = $status;
} elseif ($T['model'] === 'approval' && isset(APPROVAL_STATE_SQL[$status])) {
    $where[] = APPROVAL_STATE_SQL[$status];
}
$card = $T['model'] === 'member' && isset($cardTypes[get('card')]) ? get('card') : '';
if ($card !== '') {
    $where[]  = MEMBER_CARD_SQL . ' = ?';
    $params[] = $card;
}
if ($q !== '') {
    $cols = array_filter([$T['code'], $T['name'], $T['person'], $T['phone'], 'pincode']);
    $where[] = '(' . implode(' OR ', array_map(fn($c) => "{$c} LIKE ?", $cols)) . ')';
    array_push($params, ...array_fill(0, count($cols), '%' . $q . '%'));
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM {$type} {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$pendingCol = $T['model'] === 'member' ? 'status' : 'approval_status';
$list = $pdo->prepare(
    'SELECT *' . ($T['model'] === 'member' ? ', ' . MEMBER_CARD_SQL . ' AS card_type' : '') . " FROM {$type} {$whereSql}
     ORDER BY ({$pendingCol} = 'pending') DESC, {$T['date']} DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$list->execute($params);
$rows = $list->fetchAll();

$pendingCounts = [
    'vendors'      => (int) $pdo->query("SELECT COUNT(*) FROM vendors WHERE approval_status = 'pending'")->fetchColumn(),
    'distributors' => (int) $pdo->query("SELECT COUNT(*) FROM distributors WHERE approval_status = 'pending'")->fetchColumn(),
    'members'      => (int) $pdo->query("SELECT COUNT(*) FROM members WHERE status = 'pending'")->fetchColumn(),
    'asp'          => (int) $pdo->query("SELECT COUNT(*) FROM service_providers WHERE approval_status = 'pending'")->fetchColumn(),
];

$pageTitle = 'Registrations';
$active = 'registrations';
require __DIR__ . '/includes/layout_top.php';
?>
<nav class="tabs" aria-label="Registration type">
  <?php foreach ($types as $key => $def): ?>
    <a href="?type=<?= e($key) ?>" class="<?= $key === $type ? 'active' : '' ?>"><?= e($def['label']) ?>
      <?php if ($pendingCounts[$key]): ?><span class="count"><?= $pendingCounts[$key] ?> pending</span><?php endif; ?></a>
  <?php endforeach; ?>
  <a href="partners.php?status=pending">Tie-up / ASP applications
    <?php if ($pendingCounts['asp']): ?><span class="count"><?= $pendingCounts['asp'] ?> pending</span><?php endif; ?></a>
</nav>

<form class="filters" method="get">
  <input type="hidden" name="type" value="<?= e($type) ?>">
  <div>
    <label for="status">Status</label>
    <select id="status" name="status">
      <option value="">All</option>
      <?php foreach (reg_states($T['model']) as $s): ?>
        <option value="<?= e($s) ?>" <?= $s === $status ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($T['model'] === 'member'): ?>
  <div>
    <label for="card">Card</label>
    <select id="card" name="card">
      <option value="">All</option>
      <?php foreach ($cardTypes as $k => $label): ?>
        <option value="<?= e($k) ?>" <?= $k === $card ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php endif; ?>
  <div style="flex:1;min-width:200px">
    <label for="q">Search</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Name, ID, mobile or pincode">
  </div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($status !== '' || $q !== '' || $card !== ''): ?><a class="btn btn-light" href="?type=<?= e($type) ?>">Clear</a><?php endif; ?>
</form>

<?php if ($type === 'members'): ?>
  <p class="hint">Approve or reject pending member applications here. Approval does not verify payment or activate a card; card benefits remain subject to verified payment and the card activation rule. Approved or active members can be suspended or re-activated.</p>
<?php elseif (!empty($T['managed_by'])): ?>
  <p class="hint">Approving <?= $type === 'vendors' ? 'a vendor' : 'a distributor' ?> also creates their login, so approve, reject, suspend and activate are done in the
    <a href="<?= e($T['managed_by']) ?>"><?= e($T['managed_label']) ?></a>.</p>
<?php endif; ?>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No <?= e(strtolower($T['label'])) ?> found.</p>
  <?php else: ?>
  <table class="stack">
    <thead><tr>
      <th>ID</th><th>Name</th><th>Contact</th>
      <?php if ($T['extra']): ?><th><?= e($T['extra_label']) ?></th><?php endif; ?>
      <th>Pincode</th><th>Applied</th><th>Status</th><th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $state = reg_state($r, $T['model']); ?>
      <tr>
        <td data-label="ID"><b><?= e($r[$T['code']]) ?></b></td>
        <td data-label="Name"><?= e($r[$T['name']]) ?>
          <?php if ($T['person']): ?><span class="sub"><?= e($r[$T['person']]) ?></span><?php endif; ?>
          <?php if (!empty($r['rejection_reason'])): ?><span class="sub">Reason: <?= e($r['rejection_reason']) ?></span><?php endif; ?>
          <details class="more">
            <summary>Full details</summary>
            <dl class="kv">
              <?php foreach (registration_details($r) as [$label, $value]): ?>
                <dt><?= e($label) ?></dt><dd><?= e($value) ?></dd>
              <?php endforeach; ?>
            </dl>
          </details></td>
        <td data-label="Contact"><a href="tel:<?= e($r[$T['phone']]) ?>"><?= e($r[$T['phone']]) ?></a>
          <?php if (!empty($r['email'])): ?><span class="sub"><?= e($r['email']) ?></span><?php endif; ?></td>
        <?php if ($T['extra']): ?><td data-label="<?= e($T['extra_label']) ?>"><?= e(ucfirst(str_replace('_', ' ', (string) $r[$T['extra']]))) ?>
          <?php if (!empty($r['card_type'])): ?><span class="sub"><?= e($cardTypes[$r['card_type']] ?? $r['card_type']) ?></span><?php endif; ?></td><?php endif; ?>
        <td data-label="Pincode"><?= e($r['pincode'] ?? '') ?></td>
        <td data-label="Applied"><?= e(date('d M Y', strtotime($r[$T['date']]))) ?></td>
        <td data-label="Status"><?= status_badge($state) ?></td>
        <td data-label="">
          <div class="actions">
          <?php if (!empty($T['managed_by'])): ?>
            <a class="btn btn-sm btn-light" href="<?= e($T['managed_by']) ?>">Manage</a>
          <?php endif; ?>
          <?php foreach ($transitions[$type] as $act => [$from, $sets]):
              if (!in_array($state, $from, true)) continue;
              $btn = ['approve' => 'btn-ok', 'activate' => 'btn-ok', 'reject' => 'btn-bad', 'suspend' => 'btn-bad'][$act];
              $confirm = in_array($act, ['reject', 'suspend'], true) ? ' data-confirm="' . e(ucfirst($act) . ' ' . $r[$T['name']] . '?') . '"' : ''; ?>
            <form method="post" class="inline"<?= $confirm ?>>
              <?= csrf_field() ?>
              <input type="hidden" name="type" value="<?= e($type) ?>">
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <input type="hidden" name="action" value="<?= e($act) ?>">
              <?php if (($act === 'reject' && $T['model'] !== 'member') || $act === 'suspend'): ?>
                <input type="text" name="note" placeholder="Reason (optional)" maxlength="500" aria-label="Reason" style="width:150px;padding:.25rem .5rem;font-size:.82rem">
              <?php endif; ?>
              <button class="btn btn-sm <?= $btn ?>" type="submit"><?= e(ucfirst($act)) ?></button>
            </form>
          <?php endforeach; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> records</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
