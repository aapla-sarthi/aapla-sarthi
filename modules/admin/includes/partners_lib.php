<?php
/**
 * Tie-up partner (Authorised Service Provider) rules shared by
 * partners.php, partner_edit.php and partner_action.php.
 *
 * Central schema: service_providers.approval_status (pending/approved/rejected)
 * + activation_status (inactive/active/blocked). Shown in the admin as:
 *   pending, rejected, approved (= approved + active),
 *   suspended (= approved + blocked), cancelled (= approved + inactive).
 */

require_once __DIR__ . '/content_lib.php';

const PARTNER_STATES = ['pending', 'approved', 'rejected', 'suspended', 'cancelled'];

// SQL condition for each state (alias sp = service_providers).
const PARTNER_STATE_SQL = [
    'pending'   => "sp.approval_status = 'pending'",
    'rejected'  => "sp.approval_status = 'rejected'",
    'approved'  => "sp.approval_status = 'approved' AND sp.activation_status = 'active'",
    'suspended' => "sp.approval_status = 'approved' AND sp.activation_status = 'blocked'",
    'cancelled' => "sp.approval_status = 'approved' AND sp.activation_status = 'inactive'",
];

// Same rule as the public_partners view in database/schema.sql.
const PARTNER_LIVE_SQL = "sp.approval_status = 'approved' AND sp.activation_status = 'active' AND sp.is_published = 1
    AND (sp.tieup_start IS NULL OR sp.tieup_start <= CURDATE())
    AND (sp.tieup_end IS NULL OR sp.tieup_end >= CURDATE())";

// action => [allowed current states, columns to set]
const PARTNER_TRANSITIONS = [
    'approve'    => [['pending', 'rejected'], ['approval_status' => 'approved', 'activation_status' => 'active']],
    'reject'     => [['pending'], ['approval_status' => 'rejected', 'activation_status' => 'inactive']],
    'suspend'    => [['approved'], ['activation_status' => 'blocked']],
    'cancel'     => [['approved', 'suspended'], ['activation_status' => 'inactive']],
    'reactivate' => [['suspended', 'cancelled'], ['activation_status' => 'active']],
];

// Labels used in the audit trail when a partner is edited.
const PARTNER_FIELD_LABELS = [
    'business_name' => 'Business name', 'category_name' => 'Category', 'subcategory_name' => 'Subcategory',
    'contact_person' => 'Contact person', 'contact_number' => 'Contact number', 'alternate_number' => 'Alternate number',
    'email' => 'Email', 'address' => 'Address', 'city' => 'City', 'district' => 'District', 'pincode' => 'Pincode',
    'map_url' => 'Map link', 'logo_path' => 'Logo', 'discount_text' => 'Discount', 'discount_percent' => 'Discount %',
    'tieup_start' => 'Tie-up start', 'tieup_end' => 'Tie-up end',
];

function partner_state(array $p): string
{
    if ($p['approval_status'] !== 'approved') {
        return $p['approval_status'];
    }
    return ['active' => 'approved', 'blocked' => 'suspended', 'inactive' => 'cancelled'][$p['activation_status']] ?? 'cancelled';
}

function make_asp_code(int $id): string
{
    return 'ASP' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

/** Category and subcategory names, so the audit trail shows names instead of IDs. */
function category_names(PDO $pdo, $catId, $subId): array
{
    $get = function ($id) use ($pdo): string {
        if (!$id) {
            return '';
        }
        $s = $pdo->prepare('SELECT name FROM business_categories WHERE id = ?');
        $s->execute([(int) $id]);
        return (string) $s->fetchColumn();
    };
    return ['category_name' => $get($catId), 'subcategory_name' => $get($subId)];
}

/**
 * Existing partners that look like the same business: same contact
 * number, or same name at the same pincode (name match ignores case).
 */
function find_duplicate_partners(PDO $pdo, int $excludeId, string $name, string $pincode, string $contact): array
{
    $s = $pdo->prepare(
        'SELECT id, asp_code, business_name, city, pincode, contact_number, approval_status, activation_status
         FROM service_providers
         WHERE id <> ? AND (contact_number = ? OR (business_name = ? AND pincode = ?))
         ORDER BY id LIMIT 5'
    );
    $s->execute([$excludeId, $contact, $name, $pincode]);
    return $s->fetchAll();
}

/**
 * Fields that must be filled before a partner can go public
 * ("Galat ya incomplete information public na ho").
 * Returns a list of human-readable missing items.
 */
function partner_missing_fields(array $p): array
{
    $missing = [];
    if (trim((string) ($p['business_name'] ?? '')) === '') $missing[] = 'business name';
    if (empty($p['category_id']))                         $missing[] = 'category';
    if (!preg_match('/^[6-9]\d{9}$/', (string) ($p['contact_number'] ?? ''))) $missing[] = 'valid contact number';
    if (trim((string) ($p['address'] ?? '')) === '')       $missing[] = 'address';
    if (!preg_match('/^[1-9]\d{5}$/', (string) ($p['pincode'] ?? ''))) $missing[] = 'valid pincode';
    if (trim((string) ($p['city'] ?? '')) === '')          $missing[] = 'city / area';
    if (trim((string) ($p['discount_text'] ?? '')) === '') $missing[] = 'member discount';
    if (empty($p['tieup_end']))                            $missing[] = 'tie-up end date';
    return $missing;
}

/**
 * Whether the partner is visible on the public website right now,
 * using the same rules as the public_partners view.
 * Returns [badgeKey, label, reason].
 */
function partner_visibility(array $p): array
{
    $today = date('Y-m-d');
    $state = partner_state($p);
    if ($state !== 'approved') {
        return ['hidden', 'Hidden', 'Status is ' . $state];
    }
    if (!(int) $p['is_published']) {
        return ['hidden', 'Hidden', 'Hidden by admin'];
    }
    if ($p['tieup_start'] && $p['tieup_start'] > $today) {
        return ['pending', 'Scheduled', 'Goes live on ' . date('d M Y', strtotime($p['tieup_start']))];
    }
    if ($p['tieup_end'] && $p['tieup_end'] < $today) {
        return ['expired', 'Expired', 'Tie-up ended ' . date('d M Y', strtotime($p['tieup_end']))];
    }
    return ['live', 'Live', ''];
}

function valid_map_url(string $url): bool
{
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $parts = parse_url($url);
    if (($parts['scheme'] ?? '') !== 'https') return false;
    $host = strtolower($parts['host'] ?? '');
    foreach (['google.com', 'google.co.in', 'goo.gl'] as $ok) {
        if ($host === $ok || str_ends_with($host, '.' . $ok)) return true;
    }
    return false;
}

/** Validates and stores an uploaded logo (assets/uploads/partners/). */
function store_partner_logo(array $file): string
{
    return store_uploaded_image($file, 'partners');
}

function partner_logo_url(?string $path): ?string
{
    return $path ? '../../' . $path : null;
}

/**
 * Applies a status action inside a transaction. Throws RuntimeException
 * with a user-facing message when the action is not allowed.
 * Returns a success message.
 */
function apply_partner_action(PDO $pdo, int $adminId, int $id, string $action, string $note = ''): string
{
    $publishToggle = in_array($action, ['publish', 'unpublish'], true);
    if (!$publishToggle && !isset(PARTNER_TRANSITIONS[$action])) {
        throw new RuntimeException('Unknown action.');
    }

    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM service_providers WHERE id = ? FOR UPDATE');
        $s->execute([$id]);
        $p = $s->fetch();
        if (!$p) {
            throw new RuntimeException('Partner not found.');
        }
        $state = partner_state($p);

        if ($publishToggle) {
            $pub = $action === 'publish' ? 1 : 0;
            if ($pub && $state !== 'approved') {
                throw new RuntimeException('Approve the partner before publishing it.');
            }
            if ($pub && ($missing = partner_missing_fields($p))) {
                throw new RuntimeException('Cannot publish. Missing: ' . implode(', ', $missing) . '.');
            }
            $pdo->prepare('UPDATE service_providers SET is_published = ? WHERE id = ?')->execute([$pub, $id]);
            admin_audit($pdo, "{$action}_partner", 'service_providers', $id, $p['business_name'],
                ['Shown on website' => $p['is_published'] ? 'Yes' : 'No'], ['Shown on website' => $pub ? 'Yes' : 'No']);
            $pdo->commit();
            return $p['business_name'] . ($pub ? ' is published.' : ' is hidden from the website.');
        }

        [$from, $sets] = PARTNER_TRANSITIONS[$action];
        if (!in_array($state, $from, true)) {
            throw new RuntimeException("Cannot {$action}: partner is already {$state}.");
        }
        if ($action === 'approve' && ($missing = partner_missing_fields($p))) {
            throw new RuntimeException('Cannot approve. Missing: ' . implode(', ', $missing) . '. Edit the partner first.');
        }

        $cols = [];
        $vals = [];
        foreach ($sets as $col => $val) {
            $cols[] = "{$col} = ?";
            $vals[] = $val;
        }
        $code = $p['asp_code'];
        $linkedUserId = !empty($p['user_id']) ? (int) $p['user_id'] : null;
        $activationToken = null;
        if ($action === 'approve') {
            $cols[] = 'approved_at = NOW()';
            $cols[] = 'approved_by = ?';
            $cols[] = 'is_published = 1';
            $cols[] = 'rejection_reason = NULL';
            $vals[] = $adminId;
            if (!$code) {
                $code = make_asp_code($id);
                $cols[] = 'asp_code = ?';
                $vals[] = $code;
            }
            $email = strtolower(trim((string) ($p['email'] ?? '')));
            if ($linkedUserId === null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $uStmt = $pdo->prepare('SELECT id, status FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1 FOR UPDATE');
                $uStmt->execute([$email]);
                $existingUserRow = $uStmt->fetch();
                if ($existingUserRow) {
                    $candidateUid = (int) $existingUserRow['id'];
                    if (in_array((string) $existingUserRow['status'], ['blocked', 'rejected'], true)) {
                        throw new RuntimeException('Cannot approve: the matching user account is blocked or rejected.');
                    }
                    $otherPartner = $pdo->prepare('SELECT id FROM service_providers WHERE user_id = ? AND id <> ? LIMIT 1');
                    $otherPartner->execute([$candidateUid, $id]);
                    if ($otherPartner->fetchColumn() !== false) {
                        throw new RuntimeException('Cannot approve: an Authorised Service Provider is already linked to this email account.');
                    }
                    $otherRole = $pdo->prepare(
                        "SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1"
                    );
                    $otherRole->execute([$candidateUid]);
                    if ($otherRoleName = $otherRole->fetchColumn()) {
                        throw new RuntimeException('Cannot approve: this email belongs to an existing ' . $otherRoleName . ' account.');
                    }
                    $linkedUserId = $candidateUid;
                } else {
                    $pwHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
                    $pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, ?, 'pending')")
                        ->execute([$email, $p['contact_number'] ?: null, $pwHash]);
                    $linkedUserId = (int) $pdo->lastInsertId();
                    if (function_exists('create_password_reset_token')) {
                        $activationToken = create_password_reset_token($pdo, $linkedUserId, 48 * 3600, 'activation');
                    }
                }
                $rId = $pdo->query("SELECT id FROM roles WHERE name = 'asp' LIMIT 1")->fetchColumn();
                if ($rId !== false) {
                    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')
                        ->execute([$linkedUserId, (int) $rId]);
                }
                $cols[] = 'user_id = ?';
                $vals[] = $linkedUserId;
            } elseif ($linkedUserId !== null) {
                $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ? AND status IN ('pending','inactive')")->execute([$linkedUserId]);
            }
        } elseif ($action === 'reject' && $linkedUserId !== null) {
            $hasOtherRole = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1");
            $hasOtherRole->execute([$linkedUserId]);
            if ($hasOtherRole->fetchColumn() === false) {
                $pdo->prepare("UPDATE users SET status = 'rejected' WHERE id = ?")->execute([$linkedUserId]);
                if (function_exists('revoke_all_user_login_instances')) {
                    revoke_all_user_login_instances($linkedUserId, null, $pdo);
                }
            }
        } elseif ($action === 'suspend' && $linkedUserId !== null) {
            $hasOtherRole = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1");
            $hasOtherRole->execute([$linkedUserId]);
            if ($hasOtherRole->fetchColumn() === false) {
                $pdo->prepare("UPDATE users SET status = 'blocked' WHERE id = ?")->execute([$linkedUserId]);
                if (function_exists('revoke_all_user_login_instances')) {
                    revoke_all_user_login_instances($linkedUserId, null, $pdo);
                }
            }
        } elseif ($action === 'cancel' && $linkedUserId !== null) {
            $hasOtherRole = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1");
            $hasOtherRole->execute([$linkedUserId]);
            if ($hasOtherRole->fetchColumn() === false) {
                $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$linkedUserId]);
                if (function_exists('revoke_all_user_login_instances')) {
                    revoke_all_user_login_instances($linkedUserId, null, $pdo);
                }
            }
        } elseif ($action === 'reactivate' && $linkedUserId !== null) {
            $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$linkedUserId]);
        }
        if ($action === 'reject' && $note !== '') {
            $cols[] = 'rejection_reason = ?';
            $vals[] = mb_substr($note, 0, 500);
        }
        $vals[] = $id;
        $pdo->prepare('UPDATE service_providers SET ' . implode(', ', $cols) . ' WHERE id = ?')->execute($vals);

        $newState = partner_state(array_merge($p, $sets));
        admin_audit($pdo, "{$action}_partner", 'service_providers', $id,
            trim($p['business_name'] . ($code ? " ({$code})" : '') . ($note !== '' ? ". Reason: {$note}" : '')),
            ['Status' => $state], ['Status' => $newState]);
        $pdo->commit();

        $notifLib = PROJECT_ROOT . '/modules/notifications/includes/notifications_lib.php';
        if (is_file($notifLib)) {
            require_once $notifLib;
        }
        if ($linkedUserId !== null && function_exists('notifications_safe_notify')) {
            notifications_safe_notify(
                $pdo,
                $linkedUserId,
                'Authorised Service Provider Status: ' . ucfirst($newState),
                sprintf('%s is now %s.%s', $p['business_name'], $newState, $code ? " ASP Code: {$code}." : ''),
                'approval',
                "partner_status:{$id}:{$action}:{$newState}"
            );
        }
        $aspMailer = PROJECT_ROOT . '/modules/asp/includes/mailer.php';
        if (is_file($aspMailer)) {
            require_once $aspMailer;
            if (function_exists('asp_notify_applicant_status_update')) {
                asp_notify_applicant_status_update($pdo, $p, $newState, $code, $note !== '' ? $note : null, $linkedUserId, $activationToken);
            }
        }

        return $p['business_name'] . ": {$newState}" . ($action === 'approve' ? " and published. ASP code {$code}." : '.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/**
 * Permanently deletes a partner added by mistake. Returns the partner's name.
 * An approved partner must be cancelled first. A partner with a login or with discount entries is never deleted.
 */
function delete_partner(PDO $pdo, int $id): string
{
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM service_providers WHERE id = ? FOR UPDATE');
        $s->execute([$id]);
        $p = $s->fetch();
        if (!$p) {
            throw new RuntimeException('Partner not found.');
        }
        if (in_array(partner_state($p), ['approved', 'suspended'], true)) {
            throw new RuntimeException('Cancel the tie-up before deleting this partner.');
        }
        $s = $pdo->prepare('SELECT (SELECT COUNT(*) FROM discount_purchases WHERE asp_id = ?) + (SELECT COUNT(*) FROM discount_transactions WHERE asp_id = ?)');
        $s->execute([$id, $id]);
        if ($p['user_id'] || $s->fetchColumn() > 0) {
            throw new RuntimeException('This partner has a login or discount entries, so it cannot be deleted. Keep the tie-up cancelled instead; it stays hidden from the website.');
        }
        $pdo->prepare('DELETE FROM service_providers WHERE id = ?')->execute([$id]);
        admin_audit($pdo, 'delete_partner', 'service_providers', $id, $p['business_name'] . ($p['asp_code'] ? " ({$p['asp_code']})" : ''));
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    delete_uploaded_file($p['logo_path']);
    return $p['business_name'];
}
