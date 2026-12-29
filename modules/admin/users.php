<?php
require __DIR__ . '/includes/bootstrap.php';
require_once PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
require_once __DIR__ . '/includes/email_templates_lib.php';
$me = require_admin();

/*
 * User, Role & Account Management (central users, roles, user_roles tables).
 * Allows admins to inspect accounts across all 5 roles, create accounts,
 * update account status, assign/remove roles, and issue password reset links.
 */
const USER_STATUSES = ['pending', 'active', 'inactive', 'rejected', 'blocked'];

$rolesList = $pdo->query('SELECT id, name, display_name, is_active FROM roles ORDER BY id')->fetchAll();
$rolesById = array_column($rolesList, null, 'id');
$rolesByName = array_column($rolesList, null, 'name');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $uid = (int) post('user_id');
    $back = 'users.php' . (post('return') !== '' && preg_match('/^\?[\w=&%.+-]*$/', post('return')) ? post('return') : '');

    try {
        switch ($action) {
            case 'create_user':
                $email = strtolower(post('email'));
                $mobile = preg_replace('/\D+/', '', post('mobile')) ?? '';
                $password = (string) ($_POST['password'] ?? '');
                $status = in_array(post('status'), USER_STATUSES, true) ? post('status') : 'active';
                $pickedRoles = array_map('intval', (array) ($_POST['role_ids'] ?? []));
                $validRoleIds = array_values(array_intersect($pickedRoles, array_map('intval', array_keys($rolesById))));

                if ($email === '' && $mobile === '') {
                    throw new RuntimeException('Enter an email address or a 10-digit mobile number.');
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Enter a valid email address.');
                }
                if ($mobile !== '' && !preg_match('/^[6-9]\d{9}$/', $mobile)) {
                    throw new RuntimeException('Mobile number must be a valid 10-digit Indian mobile number.');
                }
                if (strlen($password) < 8) {
                    throw new RuntimeException('Password must be at least 8 characters long.');
                }
                if ($validRoleIds === []) {
                    throw new RuntimeException('Select at least one role for the user.');
                }

                $assignedNames = [];
                foreach ($validRoleIds as $rid) {
                    $assignedNames[] = (string) $rolesById[$rid]['name'];
                }
                if (in_array('member', $assignedNames, true)) {
                    throw new RuntimeException('Member accounts cannot be created as bare user logins without a Member profile and verified registration. Use Self Registration, Free Diagnostic Registration, or Vendor Customer Registration instead.');
                }

                $pdo->beginTransaction();
                $dupChecks = [];
                $dupParams = [];
                if ($email !== '') {
                    $dupChecks[] = 'LOWER(email) = ?';
                    $dupParams[] = $email;
                }
                if ($mobile !== '') {
                    $dupChecks[] = 'mobile = ?';
                    $dupParams[] = $mobile;
                }
                $dup = $pdo->prepare('SELECT id FROM users WHERE ' . implode(' OR ', $dupChecks) . ' LIMIT 1 FOR UPDATE');
                $dup->execute($dupParams);
                if ($dup->fetchColumn() !== false) {
                    throw new RuntimeException('A user with this email or mobile number already exists.');
                }

                $pdo->prepare('INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, ?)')
                    ->execute([$email !== '' ? $email : null, $mobile !== '' ? $mobile : null, hash_user_password($password), $status]);
                $newUid = (int) $pdo->lastInsertId();

                $insRole = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                $assignedNames = [];
                foreach ($validRoleIds as $rid) {
                    $insRole->execute([$newUid, $rid]);
                }

                admin_audit($pdo, 'create_user', 'users', $newUid,
                    ($email ?: $mobile) . ' | Roles: ' . implode(', ', $assignedNames),
                    null, ['Status' => $status, 'Roles' => implode(', ', $assignedNames)]);
                $pdo->commit();
                flash('success', 'User #' . $newUid . ' created.');
                redirect('users.php?id=' . $newUid);

            case 'update_status':
                $newStatus = post('status');
                if ($uid <= 0 || !in_array($newStatus, USER_STATUSES, true)) {
                    throw new RuntimeException('Invalid user or status.');
                }
                if ($uid === (int) $me['id'] && $newStatus !== 'active') {
                    throw new RuntimeException('You cannot deactivate or block your own active admin account.');
                }

                $assignedNames = [];
                foreach ($validRoleIds as $rid) {
                    $assignedNames[] = (string) $rolesById[$rid]['name'];
                }
                if (in_array('member', $assignedNames, true)) {
                    throw new RuntimeException('Member accounts cannot be created as bare user logins without a Member profile and verified registration. Use Self Registration, Free Diagnostic Registration, or Vendor Customer Registration instead.');
                }

                $pdo->beginTransaction();
                $s = $pdo->prepare('SELECT id, email, mobile, status FROM users WHERE id = ? FOR UPDATE');
                $s->execute([$uid]);
                $u = $s->fetch() ?: throw new RuntimeException('User not found.');
                if ($u['status'] === $newStatus) {
                    $pdo->rollBack();
                    flash('info', 'Status is already ' . $newStatus . '.');
                    redirect('users.php?id=' . $uid);
                }

                $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$newStatus, $uid]);
                if ($newStatus === 'blocked') {
                    $pdo->prepare("UPDATE members SET status = 'blocked' WHERE user_id = ? AND status IN ('approved', 'active')")->execute([$uid]);
                }
                if ($newStatus !== 'active') {
                    revoke_all_user_login_instances($uid, null, $pdo);
                    if (function_exists('log_system_event')) {
                        log_system_event($pdo, 'admin_user_status_revoked_sessions', 'admin', 'Updated user #' . $uid . ' status to ' . $newStatus, (int) $me['id']);
                    }
                }
                admin_audit($pdo, 'update_user_status', 'users', $uid,
                    ($u['email'] ?: $u['mobile'] ?: ('User #' . $uid)),
                    ['Status' => $u['status']], ['Status' => $newStatus]);
                $pdo->commit();
                flash('success', 'User status updated to ' . $newStatus . '.');
                redirect('users.php?id=' . $uid);

            case 'update_roles':
                if ($uid <= 0) {
                    throw new RuntimeException('Invalid user.');
                }
                $pickedRoles = array_map('intval', (array) ($_POST['role_ids'] ?? []));
                $validRoleIds = array_values(array_unique(array_intersect($pickedRoles, array_map('intval', array_keys($rolesById)))));
                if ($validRoleIds === []) {
                    throw new RuntimeException('A user must have at least one role.');
                }
                $adminRoleId = isset($rolesByName['admin']) ? (int) $rolesByName['admin']['id'] : 0;
                if ($uid === (int) $me['id'] && $adminRoleId > 0 && !in_array($adminRoleId, $validRoleIds, true)) {
                    throw new RuntimeException('You cannot remove the Admin role from your own account.');
                }

                $assignedNames = [];
                foreach ($validRoleIds as $rid) {
                    $assignedNames[] = (string) $rolesById[$rid]['name'];
                }
                if (in_array('member', $assignedNames, true)) {
                    throw new RuntimeException('Member accounts cannot be created as bare user logins without a Member profile and verified registration. Use Self Registration, Free Diagnostic Registration, or Vendor Customer Registration instead.');
                }

                $pdo->beginTransaction();
                $s = $pdo->prepare('SELECT id, email, mobile FROM users WHERE id = ? FOR UPDATE');
                $s->execute([$uid]);
                $u = $s->fetch() ?: throw new RuntimeException('User not found.');

                $cur = $pdo->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.id');
                $cur->execute([$uid]);
                $oldRoles = $cur->fetchAll(PDO::FETCH_COLUMN) ?: [];

                $newRoles = array_map(fn($rid) => (string) $rolesById[$rid]['name'], $validRoleIds);
                sort($oldRoles);
                $sortedNew = $newRoles;
                sort($sortedNew);
                if ($oldRoles === $sortedNew) {
                    $pdo->rollBack();
                    flash('info', 'No role changes to save.');
                    redirect('users.php?id=' . $uid);
                }

                if (in_array('member', $newRoles, true) && !in_array('member', $oldRoles, true)) {
                    $hasMemberProfile = $pdo->prepare('SELECT id FROM members WHERE user_id = ? LIMIT 1');
                    $hasMemberProfile->execute([$uid]);
                    if ($hasMemberProfile->fetchColumn() === false) {
                        throw new RuntimeException('Cannot assign the Member role to a user without a Member profile and registration record.');
                    }
                }
                $pdo->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$uid]);
                $ins = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                foreach ($validRoleIds as $rid) {
                    $ins->execute([$uid, $rid]);
                }

                revoke_all_user_login_instances($uid, null, $pdo);

                admin_audit($pdo, 'update_user_roles', 'user_roles', $uid,
                    ($u['email'] ?: $u['mobile'] ?: ('User #' . $uid)),
                    ['Roles' => implode(', ', $oldRoles)],
                    ['Roles' => implode(', ', $sortedNew)]);
                $pdo->commit();
                flash('success', 'User roles updated.');
                redirect('users.php?id=' . $uid);

            case 'send_reset':
                if ($uid <= 0) {
                    throw new RuntimeException('Invalid user.');
                }
                $s = $pdo->prepare('SELECT id, email, mobile, status FROM users WHERE id = ? LIMIT 1');
                $s->execute([$uid]);
                $u = $s->fetch() ?: throw new RuntimeException('User not found.');
                if (in_array($u['status'], ['blocked', 'rejected'], true)) {
                    throw new RuntimeException('Blocked or rejected accounts cannot receive a password reset link.');
                }

                $rawToken = create_password_reset_token($pdo, $uid, 3600);
                $baseUrl = app_config('url');
                $relPath = app_url('reset_password.php?token=' . urlencode($rawToken));
                $resetUrl = is_string($baseUrl) && $baseUrl !== ''
                    ? rtrim($baseUrl, '/') . '/reset_password.php?token=' . urlencode($rawToken)
                    : $relPath;

                $emailSent = false;
                $email = trim((string) ($u['email'] ?? ''));
                if ($email !== '') {
                    $mail = email_template($pdo, 'password_reset', [
                        'name'       => $email,
                        'reset_link' => $resetUrl,
                        'expires_in' => '60 minutes',
                    ]);
                    if ($mail !== null) {
                        $emailSent = send_logged_email($pdo, $email, $email, $mail['subject'], $mail['body'], 'password_reset', $uid);
                    }
                }

                admin_audit($pdo, 'admin_issue_password_reset', 'password_resets', $uid,
                    ($email !== '' ? 'Sent to ' . $email . ' (' . ($emailSent ? 'SMTP sent' : 'email not sent') . ')' : 'Token generated (no email on file)'));

                if ($emailSent) {
                    flash('success', 'Password reset email sent to ' . $email . '.');
                } else {
                    $hint = app_config('is_development')
                        ? ' Reset path: ' . $relPath
                        : ' (SMTP not configured or user has no email; check Email Logs.)';
                    flash('info', 'Password reset token created (valid 60 minutes).' . $hint);
                }
                redirect('users.php?id=' . $uid);

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (RuntimeException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $ex->getMessage());
        redirect($uid > 0 ? 'users.php?id=' . $uid : $back);
    }
}

// ------------------------------------------------------------ detail view
$viewId = (int) get('id');
if ($viewId > 0) {
    $s = $pdo->prepare(
        'SELECT u.*,
                GROUP_CONCAT(DISTINCT r.name ORDER BY r.id SEPARATOR ",") AS role_names,
                GROUP_CONCAT(DISTINCT r.id ORDER BY r.id SEPARATOR ",") AS role_ids
         FROM users u
         LEFT JOIN user_roles ur ON ur.user_id = u.id
         LEFT JOIN roles r ON r.id = ur.role_id
         WHERE u.id = ?
         GROUP BY u.id'
    );
    $s->execute([$viewId]);
    $u = $s->fetch();
    if (!$u) {
        flash('error', 'User not found.');
        redirect('users.php');
    }
    $userRoleIds = array_map('intval', array_filter(explode(',', (string) ($u['role_ids'] ?? ''))));

    $profiles = [];
    foreach ([
        'Member'       => 'SELECT id, member_code AS code, full_name AS name, status FROM members WHERE user_id = ?',
        'Vendor'       => 'SELECT id, vendor_code AS code, business_name AS name, approval_status AS status FROM vendors WHERE user_id = ?',
        'Distributor'  => 'SELECT id, distributor_code AS code, name, approval_status AS status FROM distributors WHERE user_id = ?',
        'ASP Partner'  => 'SELECT id, asp_code AS code, business_name AS name, approval_status AS status FROM service_providers WHERE user_id = ?',
    ] as $label => $sql) {
        $ps = $pdo->prepare($sql);
        $ps->execute([$viewId]);
        if ($pr = $ps->fetch()) {
            $profiles[$label] = $pr;
        }
    }

    $pageTitle = 'User #' . $viewId;
    $active = 'users';
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="users.php">← All users</a></p>
    <div class="grid-2">
      <section class="card">
        <h2>Account #<?= (int) $u['id'] ?></h2>
        <dl class="kv">
          <dt>Email</dt><dd><?= e($u['email'] ?: '—') ?></dd>
          <dt>Mobile</dt><dd><?= e($u['mobile'] ?: '—') ?></dd>
          <dt>Status</dt><dd><?= status_badge((string) $u['status']) ?></dd>
          <dt>Roles</dt><dd><?= e($u['role_names'] ?: 'None') ?></dd>
          <dt>Created</dt><dd><?= e(date('d M Y, H:i', strtotime((string) $u['created_at']))) ?></dd>
          <dt>Updated</dt><dd><?= e(date('d M Y, H:i', strtotime((string) $u['updated_at']))) ?></dd>
        </dl>

        <?php if ($profiles): ?>
          <h3 style="margin:1.1rem 0 .4rem;font-size:1rem">Linked Profiles</h3>
          <dl class="kv">
            <?php foreach ($profiles as $label => $pr): ?>
              <dt><?= e($label) ?></dt>
              <dd><code><?= e($pr['code'] ?? ('#' . $pr['id'])) ?></code> · <?= e($pr['name']) ?> (<?= e($pr['status']) ?>)</dd>
            <?php endforeach; ?>
          </dl>
        <?php endif; ?>

        <form method="post" style="margin-top:1.1rem">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="send_reset">
          <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
          <button type="submit" class="btn btn-light btn-sm">Issue Password Reset Link</button>
        </form>
      </section>

      <section class="card">
        <h2>Account Status &amp; Roles</h2>
        <form method="post" style="margin-bottom:1.25rem">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_status">
          <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
          <label for="status">Account status</label>
          <div class="actions">
            <select id="status" name="status" style="max-width:200px">
              <?php foreach (USER_STATUSES as $st): ?>
                <option value="<?= e($st) ?>" <?= $u['status'] === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-blue btn-sm">Update status</button>
          </div>
        </form>

        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_roles">
          <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
          <label>Assigned roles</label>
          <div class="check-grid" style="margin:.4rem 0 .8rem">
            <?php foreach ($rolesList as $r): ?>
              <label class="check">
                <input type="checkbox" name="role_ids[]" value="<?= (int) $r['id'] ?>" <?= in_array((int) $r['id'], $userRoleIds, true) ? 'checked' : '' ?>>
                <?= e($r['display_name']) ?> (<code><?= e($r['name']) ?></code>)
              </label>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="btn btn-primary btn-sm">Save roles</button>
        </form>
      </section>
    </div>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ list view
$roleFilter = get('role');
$statusFilter = get('status');
$q = get('q');

$where = [];
$params = [];
if ($roleFilter !== '' && isset($rolesByName[$roleFilter])) {
    $where[] = 'EXISTS (SELECT 1 FROM user_roles urf JOIN roles rf ON rf.id = urf.role_id WHERE urf.user_id = u.id AND rf.name = ?)';
    $params[] = $roleFilter;
}
if ($statusFilter !== '' && in_array($statusFilter, USER_STATUSES, true)) {
    $where[] = 'u.status = ?';
    $params[] = $statusFilter;
}
if ($q !== '') {
    $where[] = '(u.email LIKE ? OR u.mobile LIKE ? OR CAST(u.id AS CHAR) = ?)';
    array_push($params, "%{$q}%", "%{$q}%", $q);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM users u {$whereSql}");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
[$offset, $page, $pages] = paginate($total, (int) get('page', '1'));

$stmt = $pdo->prepare(
    "SELECT u.*, GROUP_CONCAT(DISTINCT r.name ORDER BY r.id SEPARATOR ', ') AS role_names
     FROM users u
     LEFT JOIN user_roles ur ON ur.user_id = u.id
     LEFT JOIN roles r ON r.id = ur.role_id
     {$whereSql}
     GROUP BY u.id
     ORDER BY u.id DESC
     LIMIT " . ADMIN_PAGE_SIZE . " OFFSET {$offset}"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$statusCounts = $pdo->query('SELECT status, COUNT(*) FROM users GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

$pageTitle = 'Users & Roles';
$active = 'users';
require __DIR__ . '/includes/layout_top.php';
?>
<div class="stats">
  <?php foreach (['active' => 'Active', 'pending' => 'Pending', 'blocked' => 'Blocked', 'inactive' => 'Inactive'] as $st => $label): ?>
    <a class="stat<?= $st === 'pending' && !empty($statusCounts[$st]) ? ' attn' : '' ?>" href="users.php?status=<?= e($st) ?>">
      <b><?= (int) ($statusCounts[$st] ?? 0) ?></b><span><?= e($label) ?> users</span>
    </a>
  <?php endforeach; ?>
</div>

<form class="filters" method="get">
  <div>
    <label for="role">Role</label>
    <select id="role" name="role">
      <option value="">All roles</option>
      <?php foreach ($rolesList as $r): ?>
        <option value="<?= e($r['name']) ?>" <?= $roleFilter === $r['name'] ? 'selected' : '' ?>><?= e($r['display_name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label for="status">Status</label>
    <select id="status" name="status">
      <option value="">All statuses</option>
      <?php foreach (USER_STATUSES as $st): ?>
        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="flex:1;min-width:200px">
    <label for="q">Search</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Email, mobile or user ID">
  </div>
  <button class="btn btn-blue" type="submit">Filter</button>
  <?php if ($whereSql): ?><a class="btn btn-light" href="users.php">Clear</a><?php endif; ?>
</form>

<details class="card" style="margin-bottom:1rem">
  <summary style="cursor:pointer;font-weight:700;color:var(--blue)">+ Create new user / admin account</summary>
  <form method="post" style="margin-top:.85rem">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create_user">
    <div class="form-grid">
      <div><label for="new_email">Email</label><input id="new_email" name="email" type="email" maxlength="190" placeholder="user@example.com"></div>
      <div><label for="new_mobile">Mobile (10 digits)</label><input id="new_mobile" name="mobile" type="tel" maxlength="10" placeholder="9876543210"></div>
      <div><label for="new_pw">Password (min 8 chars) <span class="req">*</span></label><input id="new_pw" name="password" type="password" minlength="8" required autocomplete="new-password"></div>
      <div>
        <label for="new_status">Initial status</label>
        <select id="new_status" name="status">
          <?php foreach (USER_STATUSES as $st): ?>
            <option value="<?= e($st) ?>" <?= $st === 'active' ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="full">
        <label>Roles <span class="req">*</span></label>
        <div class="check-grid">
          <?php foreach ($rolesList as $r): $isMemberRole = ($r['name'] === 'member'); ?>
            <label class="check"><input type="checkbox" name="role_ids[]" value="<?= (int) $r['id'] ?>"<?= $isMemberRole ? ' disabled title="Member accounts must be registered through Member/Vendor registration"' : '' ?>> <?= e($r['display_name']) ?><?= $isMemberRole ? ' (use registration flow)' : '' ?></label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="actions" style="margin-top:1rem">
      <button type="submit" class="btn btn-primary">Create user</button>
    </div>
  </form>
</details>

<div class="table-wrap">
  <?php if (!$rows): ?>
    <p class="empty">No user accounts found.</p>
  <?php else: ?>
    <table class="stack">
      <thead><tr><th>ID</th><th>Email / Mobile</th><th>Roles</th><th>Status</th><th>Created</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td data-label="ID"><b>#<?= (int) $r['id'] ?></b></td>
          <td data-label="User"><?= e($r['email'] ?: '—') ?><span class="sub"><?= e($r['mobile'] ?: '') ?></span></td>
          <td data-label="Roles"><?= e($r['role_names'] ?: 'None') ?></td>
          <td data-label="Status"><?= status_badge((string) $r['status']) ?></td>
          <td data-label="Created"><?= e(date('d M Y', strtotime((string) $r['created_at']))) ?></td>
          <td data-label=""><a class="btn btn-sm btn-light" href="users.php?id=<?= (int) $r['id'] ?>">Manage</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?> · <?= $total ?> users</span>
  <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_bottom.php';
