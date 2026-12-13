<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_admin();

/*
 * Registration management for Vendors, Distributors and Members.
 * (Tie-up / ASP applications are managed on partners.php.)
 * Table and column names come only from this whitelist, never from input.
 */
$types = [
    'vendors' => [
        'label' => 'Vendors', 'code' => 'vendor_code', 'name' => 'business_name',
        'person' => 'contact_person', 'phone' => 'contact_number', 'extra' => 'business_category',
        'extra_label' => 'Category', 'statuses' => ['pending', 'approved', 'rejected', 'suspended'],
    ],
    'distributors' => [
        'label' => 'Distributors', 'code' => 'distributor_code', 'name' => 'full_name',
        'person' => null, 'phone' => 'contact_number', 'extra' => null,
        'extra_label' => null, 'statuses' => ['pending', 'approved', 'rejected', 'suspended'],
    ],
    'members' => [
        'label' => 'Members', 'code' => 'member_code', 'name' => 'full_name',
        'person' => null, 'phone' => 'mobile', 'extra' => 'card_type',
        'extra_label' => 'Card', 'statuses' => ['pending', 'active', 'suspended', 'expired'],
    ],
];

// action => [allowed current statuses, new status]
$transitions = [
    'vendors' => [
        'approve'  => [['pending', 'rejected'], 'approved'],
        'reject'   => [['pending'], 'rejected'],
        'suspend'  => [['approved'], 'suspended'],
        'activate' => [['suspended'], 'approved'],
    ],
    'members' => [
        // Members become active through verified payment + activation rule (Team B).
        'suspend'  => [['active'], 'suspended'],
        'activate' => [['suspended'], 'active'],
    ],
];
$transitions['distributors'] = $transitions['vendors'];

/**
 * Every filled-in field of an application, so the admin can verify it
 * before approving. Columns other teams add later appear automatically.
 * Returns [[label, value], ...].
 */
function registration_details(array $row): array
{
    $labels = [
        'vendor_code' => 'Vendor ID', 'distributor_code' => 'Distributor ID', 'member_code' => 'Member ID',
        'business_name' => 'Business name', 'full_name' => 'Name', 'business_category' => 'Category',
        'card_type' => 'Card type', 'contact_person' => 'Contact person', 'contact_number' => 'Contact number',
        'mobile' => 'Mobile', 'alt_contact' => 'Alternate number', 'email' => 'Email', 'address' => 'Address',
        'pincode' => 'Pincode', 'registered_at' => 'Registered on', 'activation_date' => 'Activation date',
        'expiry_date' => 'Expiry date', 'created_at' => 'Applied on', 'approved_at' => 'Approved on',
        'admin_note' => 'Admin note',
    ];
    $skip = ['id', 'status', 'approved_by', 'updated_at'];
    $out = [];
    foreach ($row as $col => $value) {
        if (in_array($col, $skip, true) || $value === null || $value === ''
            || str_contains($col, 'password') || str_ends_with($col, '_hash')) {
            continue;
        }
        if ((str_ends_with($col, '_at') || str_ends_with($col, '_date')) && strtotime((string) $value)) {
            $value = date(str_ends_with($col, '_at') ? 'd M Y, H:i' : 'd M Y', strtotime((string) $value));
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
    $id     = (int) post('id');
    $note   = mb_substr(post('note'), 0, 500);

    if (!isset($types[$ptype], $transitions[$ptype][$action]) || $id <= 0) {
        flash('error', 'Unknown action.');
        redirect('registrations.php');
    }
    [$from, $to] = $transitions[$ptype][$action];
    $codeCol = $types[$ptype]['code'];

    $pdo->beginTransaction();
    try {
        $row = $pdo->prepare("SELECT id, status, {$codeCol} AS code FROM {$ptype} WHERE id = ? FOR UPDATE");
        $row->execute([$id]);
        $rec = $row->fetch();

        if (!$rec) {
            throw new RuntimeException('Record not found.');
        }
        if (!in_array($rec['status'], $from, true)) {
            throw new RuntimeException("Cannot {$action}: record is already " . $rec['status'] . '.');
        }

        $sets = ['status = ?'];
        $vals = [$to];
        if ($note !== '') {
            $sets[] = 'admin_note = ?';
            $vals[] = $note;
        }
        $code = $rec['code'];
        if ($action === 'approve') {
            $sets[] = 'approved_at = NOW()';
            $sets[] = 'approved_by = ?';
            $vals[] = $me['id'];
            if (!$code && isset(ADMIN_CODE_PREFIX[$ptype])) {
                $code = make_code($ptype, $id);
                $sets[] = "{$codeCol} = ?";
                $vals[] = $code;
            }
        }
        $vals[] = $id;
        $pdo->prepare("UPDATE {$ptype} SET " . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);

        admin_audit($pdo, "{$action}_" . rtrim($ptype, 's'), $ptype, $id,
            trim(($code ? "Code {$code}. " : '') . "Status {$rec['status']} → {$to}. " . $note));
        $pdo->commit();

        $msg = ucfirst($types[$ptype]['label']) . " #{$id}: {$to}.";
        if ($action === 'approve' && $code) {
            $msg .= " ID {$code} generated.";
        }
        flash('success', $msg);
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
if (in_array($status, $T['statuses'], true)) {
    $where[]  = 'status = ?';
    $params[] = $status;
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $cols = array_filter([$T['code'], $T['name'], $T['person'], $T['phone'], 'pincode']);
    $where[] = '(' . implode(' OR ', array_map(fn($c) => "{$c} LIKE ?", $cols)) . ')';
    array_push($params, ...array_fill(0, count($cols), $like));
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM {$type} {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$list = $pdo->prepare(
    "SELECT * FROM {$type} {$whereSql}
     ORDER BY FIELD(status, 'pending') DESC, created_at DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$list->execute($params);
$rows = $list->fetchAll();

$pendingCounts = [];
foreach (array_keys($types) as $t) {
    $pendingCounts[$t] = (int) $pdo->query("SELECT COUNT(*) FROM {$t} WHERE status = 'pending'")->fetchColumn();
}
$pendingCounts['asp'] = (int) $pdo->query("SELECT COUNT(*) FROM service_providers WHERE status = 'pending'")->fetchColumn();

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
      <?php foreach ($T['statuses'] as $s): ?>
        <option value="<?= e($s) ?>" <?= $s === $status ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="flex:1;min-width:200px">
    <label for="q">Search</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Name, ID, mobile or pincode">
  </div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($status !== '' || $q !== ''): ?><a class="btn btn-light" href="?type=<?= e($type) ?>">Clear</a><?php endif; ?>
</form>

<?php if ($type === 'members'): ?>
  <p class="hint">Members become active automatically after verified payment and the activation rule (Health/Gold Card module). Here you can suspend or re-activate a member.</p>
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
    <?php foreach ($rows as $r): ?>
      <tr>
        <td data-label="ID"><?= $r[$T['code']] ? '<b>' . e($r[$T['code']]) . '</b>' : '<span class="sub">#' . (int) $r['id'] . '</span>' ?></td>
        <td data-label="Name"><?= e($r[$T['name']]) ?>
          <?php if ($T['person']): ?><span class="sub"><?= e($r[$T['person']]) ?></span><?php endif; ?>
          <?php if (!empty($r['admin_note'])): ?><span class="sub">Note: <?= e($r['admin_note']) ?></span><?php endif; ?>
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
        <?php if ($T['extra']): ?><td data-label="<?= e($T['extra_label']) ?>"><?= e(ucfirst((string) $r[$T['extra']])) ?></td><?php endif; ?>
        <td data-label="Pincode"><?= e($r['pincode'] ?? '') ?></td>
        <td data-label="Applied"><?= e(date('d M Y', strtotime($r['created_at']))) ?></td>
        <td data-label="Status"><?= status_badge($r['status']) ?></td>
        <td data-label="">
          <div class="actions">
          <?php foreach ($transitions[$type] as $act => [$from, $to]):
              if (!in_array($r['status'], $from, true)) continue;
              $btn = ['approve' => 'btn-ok', 'activate' => 'btn-ok', 'reject' => 'btn-bad', 'suspend' => 'btn-bad'][$act];
              $confirm = in_array($act, ['reject', 'suspend'], true) ? ' data-confirm="' . e(ucfirst($act) . ' ' . $r[$T['name']] . '?') . '"' : ''; ?>
            <form method="post" class="inline"<?= $confirm ?>>
              <?= csrf_field() ?>
              <input type="hidden" name="type" value="<?= e($type) ?>">
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <input type="hidden" name="action" value="<?= e($act) ?>">
              <?php if ($act === 'reject' || $act === 'suspend'): ?>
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
