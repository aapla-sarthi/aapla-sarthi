<?php
/**
 * Team E (Distributor Module) Database Repository & Domain Services.
 *
 * Uses PDO prepared statements exclusively and scopes all distributor reads/exports
 * strictly to the authenticated distributor ID (IDOR / BOLA protection).
 */
declare(strict_types=1);

/**
 * Normalize distributor status cleanly across both schema designs.
 */
function dist_effective_status(array $row): string
{
    if (isset($row['status']) && $row['status'] !== '') {
        return strtolower((string) $row['status']);
    }
    $approval   = strtolower((string) ($row['approval_status'] ?? 'pending'));
    $activation = strtolower((string) ($row['activation_status'] ?? 'inactive'));
    if ($activation === 'blocked') {
        return 'suspended';
    }
    if ($approval === 'approved' && $activation === 'active') {
        return 'approved';
    }
    if ($approval === 'approved' && $activation === 'inactive') {
        return 'approved';
    }
    return $approval;
}

function dist_normalize_row(array $row, array $map): array
{
    $row['full_name']      = (string) ($row[$map['name_col']] ?? $row['full_name'] ?? $row['name'] ?? '');
    $row['contact_number'] = (string) ($row[$map['phone_col']] ?? $row['contact_number'] ?? $row['mobile'] ?? '');
    $row['admin_note']     = $map['note_col'] ? (string) ($row[$map['note_col']] ?? '') : '';
    $row['status']         = dist_effective_status($row);
    return $row;
}

/**
 * Read active commission rates from DB commission_rules, falling back to config (10% / 20%).
 *
 * @return array{
 *   source: string,
 *   distributor_vendor_registration: string,
 *   distributor_member_registration: string,
 *   vendor_member_registration: string
 * }
 */
function dist_get_commission_rates(PDO $pdo, SchemaAdapter $schema, array $cfg): array
{
    $rates = [
        'source'                          => 'config_fallback',
        'distributor_vendor_registration' => (string) $cfg['commission']['distributor_vendor_registration_percent'],
        'distributor_member_registration' => (string) $cfg['commission']['distributor_member_registration_percent'],
        'vendor_member_registration'      => (string) $cfg['commission']['vendor_member_registration_percent'],
    ];

    if (!$schema->hasTable('commission_rules')) {
        return $rates;
    }

    try {
        $stmt = $pdo->query(
            "SELECT recipient_type, transaction_type, commission_percent
             FROM commission_rules
             WHERE is_active = 1
               AND effective_from <= CURDATE()
               AND (effective_to IS NULL OR effective_to >= CURDATE())
             ORDER BY effective_from DESC, id DESC"
        );
        $seen = [];
        foreach ($stmt->fetchAll() as $row) {
            $key = $row['recipient_type'] . '_' . $row['transaction_type'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (isset($rates[$key])) {
                $rates[$key] = number_format((float) $row['commission_percent'], 2, '.', '');
                $rates['source'] = 'database';
            }
        }
    } catch (Throwable $e) {
        error_log('[aapla-distributors commission_rules] ' . $e->getMessage());
    }

    return $rates;
}

/**
 * Submit a new Distributor application (§9.A, §15, §26).
 */
function dist_register_application(PDO $pdo, array $cleanData, SchemaAdapter $schema, bool $deferNotification = false): array
{
    $map = $schema->distributorMap();
    if (!$map['exists']) {
        throw new RuntimeException('Distributors table is not initialized yet.');
    }

    $phoneCol = $map['phone_col'];
    $statusCheckSql = $map['has_status']
        ? "status <> 'rejected'"
        : "approval_status <> 'rejected'";

    $dupStmt = $pdo->prepare(
        "SELECT id FROM distributors
         WHERE ({$phoneCol} = ? OR email = ?) AND {$statusCheckSql}
         LIMIT 1"
    );
    $dupStmt->execute([$cleanData['contact_number'], $cleanData['email']]);
    if ($dupStmt->fetch()) {
        if (function_exists('log_system_event')) {
            log_system_event($pdo, 'distributor_duplicate_registration_attempt', 'distributors', 'Duplicate distributor registration attempt blocked', null);
        }
        return [
            'success' => false,
            'error'   => 'Unable to submit application with the provided details. Please contact support if you need assistance.',
        ];
    }

    $cols   = [$map['name_col'], $phoneCol, 'email', 'address', 'pincode'];
    $params = [
        $cleanData['full_name'],
        $cleanData['contact_number'],
        $cleanData['email'],
        $cleanData['address'],
        $cleanData['pincode'],
    ];

    if ($map['has_alt_contact']) {
        $cols[]   = 'alt_contact';
        $params[] = $cleanData['alt_contact'];
    }
    if ($map['has_terms_accepted']) {
        $cols[]   = 'terms_accepted';
        $params[] = $cleanData['terms_accepted'];
    }
    if ($map['has_terms_accepted_at']) {
        $cols[]   = 'terms_accepted_at';
        $params[] = date('Y-m-d H:i:s');
    }

    // Respect Team G schema if distributor_code was marked NOT NULL; otherwise keep NULL until approved.
    $cols[] = 'distributor_code';
    $params[] = $map['code_nullable'] ? null : ('PEND-' . strtoupper(bin2hex(random_bytes(5))));

    $placeholders = implode(', ', array_fill(0, count($cols), '?'));
    $sql = 'INSERT INTO distributors (' . implode(', ', $cols) . ') VALUES (' . $placeholders . ')';
    $pdo->prepare($sql)->execute($params);
    $newId = (int) $pdo->lastInsertId();

    dist_audit($pdo, 'distributor_applied', 'distributors', $newId, 'New distributor registration submitted');

    $adminEmail = dist_resolve_admin_email($pdo, $schema);
    $fallbackSub = 'New Aapla Sarthi Distributor Application #' . $newId;
    $fallbackBody = "A new Distributor application has been submitted.\n"
        . "Application ID: #{$newId}\n"
        . "Name: {$cleanData['full_name']}\n"
        . "Mobile: {$cleanData['contact_number']}\n"
        . "Email: {$cleanData['email']}\n"
        . "Pincode: {$cleanData['pincode']}\n"
        . 'Please review and approve or reject in the Admin Dashboard.';
    $notification = [
        'admin_email'    => $adminEmail,
        'template_event' => 'distributor_application',
        'values'         => [
            'name'           => $cleanData['full_name'],
            'contact_number' => $cleanData['contact_number'],
            'pincode'        => $cleanData['pincode'],
        ],
        'subject'        => $fallbackSub,
        'body'           => $fallbackBody,
        'in_app'         => [
            'title'     => 'New Distributor Application',
            'message'   => sprintf('%s (%s) applied to become a Distributor (#%d).', $cleanData['full_name'], $cleanData['pincode'], $newId),
            'type'      => 'approval',
            'reference' => 'distributor_application:' . $newId,
        ],
    ];
    if (!$deferNotification) {
        dist_send_templated_notification(
            $pdo,
            $schema,
            $notification['admin_email'],
            $notification['template_event'],
            $notification['values'],
            $notification['subject'],
            $notification['body']
        );
        if (function_exists('notifications_safe_notify_admins')) {
            notifications_safe_notify_admins(
                $pdo,
                $notification['in_app']['title'],
                $notification['in_app']['message'],
                $notification['in_app']['type'],
                $notification['in_app']['reference']
            );
        }
    }

    return ['success' => true, 'id' => $newId, 'notification' => $notification];
}

/**
 * Resolve an active, approved distributor strictly from authenticated user_id (§15, §18).
 */
function dist_find_active_distributor_by_user_id(PDO $pdo, int $userId, SchemaAdapter $schema): ?array
{
    $map = $schema->distributorMap();
    if (!$map['exists'] || !$map['has_user_id'] || $userId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM distributors WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $norm = dist_normalize_row($row, $map);
    if ($norm['status'] !== 'approved') {
        return null;
    }

    // Verify user account and active RBAC distributor role.
    if ($schema->userSchemaMode() === 'rbac_tables') {
        if (!dist_user_has_active_role($pdo, $schema, $userId, 'distributor')) {
            return null;
        }
    } elseif ($schema->hasTable('users')) {
        $uStmt = $pdo->prepare('SELECT status FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $uRow = $uStmt->fetch();
        if (!$uRow || strtolower((string) $uRow['status']) !== 'active') {
            return null;
        }
    }

    return $norm;
}

/**
 * Issue a single-use SHA-256 activation or password-reset token using
 * distributor_tokens (standalone/draft) or central password_resets (main).
 */
function dist_issue_user_token(
    PDO $pdo,
    int $userId,
    int $distId,
    string $purpose,
    int $ttlSeconds,
    SchemaAdapter $schema
): ?string {
    $allowedPurpose = in_array($purpose, ['activate', 'password_reset'], true) ? $purpose : 'activate';
    $rawToken  = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = date('Y-m-d H:i:s', time() + max(60, $ttlSeconds));

    if ($schema->hasTable('distributor_tokens')) {
        $pdo->prepare('UPDATE distributor_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL')
            ->execute([$userId, $allowedPurpose]);
        $pdo->prepare(
            'INSERT INTO distributor_tokens (user_id, distributor_id, purpose, token_hash, expires_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$userId, $distId, $allowedPurpose, $tokenHash, $expiresAt]);
        return $rawToken;
    }

    if ($schema->hasTable('password_resets')) {
        if ($schema->hasColumn('password_resets', 'purpose')) {
            $prPurposeEnum = $schema->enumValues('password_resets', 'purpose');
            $prPurpose = $allowedPurpose === 'activate'
                ? (in_array('activation', $prPurposeEnum, true) ? 'activation' : 'activate')
                : 'password_reset';
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL')
                ->execute([$userId, $prPurpose]);
            $pdo->prepare(
                'INSERT INTO password_resets (user_id, purpose, token_hash, expires_at) VALUES (?, ?, ?, ?)'
            )->execute([$userId, $prPurpose, $tokenHash, $expiresAt]);
        } else {
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$userId]);
            $pdo->prepare(
                'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)'
            )->execute([$userId, $tokenHash, $expiresAt]);
        }
        return $rawToken;
    }

    return null;
}

/**
 * Format generated Distributor ID (e.g., DIS0001).
 */
function dist_make_code(int $id): string
{
    return 'DIS' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

/**
 * Admin approval workflow: transactional lock, idempotent DISxxxx generation,
 * user account linkage, single-use hashed activation token, and audit log (§9.A, §13.A, §18).
 */
function dist_admin_approve(PDO $pdo, int $distId, int $adminUserId, string $note, SchemaAdapter $schema): array
{
    $map = $schema->distributorMap();
    if (!$map['exists']) {
        throw new RuntimeException('Distributors table missing.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM distributors WHERE id = ? FOR UPDATE');
        $stmt->execute([$distId]);
        $raw = $stmt->fetch();
        if (!$raw) {
            throw new RuntimeException('Distributor application not found.');
        }

        $rec = dist_normalize_row($raw, $map);
        if (!in_array($rec['status'], ['pending', 'rejected'], true)) {
            throw new RuntimeException('Cannot approve: record is already ' . $rec['status'] . '.');
        }

        $existingCode = trim((string) ($raw['distributor_code'] ?? ''));
        $isPendingPlaceholder = $existingCode === '' || str_starts_with($existingCode, 'PEND-');
        $code = $isPendingPlaceholder ? dist_make_code($distId) : $existingCode;

        // Ensure uniqueness even if rows were imported manually.
        if ($isPendingPlaceholder) {
            $suffix = 0;
            while (true) {
                $candidate = $suffix === 0 ? $code : dist_make_code($distId) . '-' . $suffix;
                $chk = $pdo->prepare('SELECT id FROM distributors WHERE distributor_code = ? AND id <> ? LIMIT 1');
                $chk->execute([$candidate, $distId]);
                if (!$chk->fetch()) {
                    $code = $candidate;
                    break;
                }
                $suffix++;
            }
        }

        // Link or create user account when schema supports password_hash.
        $linkedUserId = !empty($raw['user_id']) ? (int) $raw['user_id'] : null;
        $activationToken = null;
        $userMode = $schema->userSchemaMode();

        if (in_array($userMode, ['admin_draft', 'rbac_tables'], true) && $map['has_user_id']) {
            if ($linkedUserId === null) {
                $email = trim((string) ($raw['email'] ?? ''));
                if ($email !== '') {
                    $findU = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                    $findU->execute([$email]);
                    $uFound = $findU->fetch();
                    if ($uFound) {
                        if ($userMode === 'admin_draft' && ($uFound['role'] ?? '') !== 'distributor') {
                            throw new RuntimeException('Email already belongs to a non-distributor user account.');
                        }
                        if ($userMode === 'rbac_tables') {
                            $roleChk = $pdo->prepare(
                                "SELECT 1
                                 FROM user_roles ur
                                 INNER JOIN roles r ON r.id = ur.role_id
                                 WHERE ur.user_id = ? AND r.name = 'distributor'
                                 LIMIT 1"
                            );
                            $roleChk->execute([(int) $uFound['id']]);
                            if (!$roleChk->fetchColumn()) {
                                throw new RuntimeException('Email already belongs to a non-distributor user account.');
                            }
                        }
                        $linkedUserId = (int) $uFound['id'];
                    }
                }
            }

            if ($linkedUserId === null) {
                // Create pending user with random unusable password until user activates via token.
                $unusableHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                $uCols = ['email', 'password_hash', 'status'];
                $uVals = [$raw['email'] ?: null, $unusableHash, 'pending'];

                if ($schema->hasColumn('users', 'role')) {
                    $uCols[] = 'role';
                    $uVals[] = 'distributor';
                }
                if ($schema->hasColumn('users', 'username')) {
                    $uCols[] = 'username';
                    $uVals[] = strtolower($code);
                }
                if ($schema->hasColumn('users', 'name')) {
                    $uCols[] = 'name';
                    $uVals[] = $rec['full_name'];
                }
                if ($schema->hasColumn('users', 'mobile')) {
                    $uCols[] = 'mobile';
                    $uVals[] = $rec['contact_number'];
                }

                $uSql = 'INSERT INTO users (' . implode(', ', $uCols) . ') VALUES (' . implode(', ', array_fill(0, count($uCols), '?')) . ')';
                $pdo->prepare($uSql)->execute($uVals);
                $linkedUserId = (int) $pdo->lastInsertId();
            }

            if ($userMode === 'rbac_tables') {
                $rStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'distributor' LIMIT 1");
                $rStmt->execute();
                $roleId = $rStmt->fetchColumn();
                if ($roleId !== false) {
                    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')
                        ->execute([$linkedUserId, (int) $roleId]);
                }
            }

            $activationToken = dist_issue_user_token($pdo, $linkedUserId, $distId, 'activate', 48 * 3600, $schema);
        }

        $sets = ['distributor_code = ?', 'approved_at = NOW()', 'approved_by = ?'];
        $vals = [$code, $adminUserId];

        if ($map['has_status']) {
            $sets[] = 'status = ?';
            $vals[] = 'approved';
        }
        if ($map['has_approval_status']) {
            $sets[] = 'approval_status = ?';
            $vals[] = 'approved';
        }
        if ($map['has_activation_status']) {
            $sets[] = 'activation_status = ?';
            $vals[] = 'active';
        }
        if ($map['has_user_id'] && $linkedUserId !== null) {
            $sets[] = 'user_id = ?';
            $vals[] = $linkedUserId;
        }
        if ($note !== '' && $map['note_col'] === 'admin_note') {
            $sets[] = 'admin_note = ?';
            $vals[] = mb_substr($note, 0, 500);
        }

        $vals[] = $distId;
        $pdo->prepare('UPDATE distributors SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);

        dist_audit($pdo, 'approve_distributor', 'distributors', $distId, "Code {$code} approved. " . $note, $adminUserId);
        if ($ownTx) {
            $pdo->commit();
        }

        if ($linkedUserId !== null && function_exists('notifications_safe_notify')) {
            notifications_safe_notify(
                $pdo,
                $linkedUserId,
                "Distributor Application Approved ({$code})",
                "Congratulations {$rec['full_name']}, your Distributor account is approved with ID {$code}. Set your password using your activation link.",
                'approval',
                "distributor_approved:{$distId}"
            );
        }

        if (!empty($raw['email']) && $activationToken !== null) {
            $activationRelLink = 'modules/distributors/activate.php?token=' . $activationToken;
            dist_send_templated_notification(
                $pdo,
                $schema,
                (string) $raw['email'],
                'application_approved',
                [
                    'name'       => $rec['full_name'],
                    'role'       => 'Distributor',
                    'code'       => $code,
                    'login_link' => $activationRelLink,
                ],
                'Your Aapla Sarthi Distributor Application is Approved (' . $code . ')',
                "Congratulations {$rec['full_name']},\n\n"
                . "Your Aapla Sarthi Distributor account has been approved.\n"
                . "Distributor ID: {$code}\n"
                . "Set your password and activate your login using this one-time link (valid for 48 hours):\n"
                . "activate.php?token={$activationToken}\n\n"
                . 'Do not share this activation link with anyone.',
                $linkedUserId
            );
        }

        return [
            'success'          => true,
            'code'             => $code,
            'activation_token' => $activationToken,
            'email'            => (string) ($raw['email'] ?? ''),
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Admin reject / suspend / reactivate transition.
 */
function dist_admin_transition(PDO $pdo, int $distId, string $action, int $adminUserId, string $note, SchemaAdapter $schema): string
{
    $transitions = [
        'reject'   => [['pending'], 'rejected'],
        'suspend'  => [['approved'], 'suspended'],
        'activate' => [['suspended'], 'approved'],
    ];
    if (!isset($transitions[$action])) {
        throw new InvalidArgumentException('Unsupported distributor action.');
    }
    [$allowedFrom, $target] = $transitions[$action];
    $map = $schema->distributorMap();

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM distributors WHERE id = ? FOR UPDATE');
        $stmt->execute([$distId]);
        $raw = $stmt->fetch();
        if (!$raw) {
            throw new RuntimeException('Distributor record not found.');
        }

        $rec = dist_normalize_row($raw, $map);
        if (!in_array($rec['status'], $allowedFrom, true)) {
            throw new RuntimeException("Cannot {$action}: distributor is currently {$rec['status']}.");
        }

        $sets = [];
        $vals = [];
        if ($map['has_status']) {
            $sets[] = 'status = ?';
            $vals[] = $target;
        }
        if ($map['has_approval_status'] && in_array($target, ['rejected', 'approved'], true)) {
            $sets[] = 'approval_status = ?';
            $vals[] = $target;
        }
        if ($map['has_activation_status']) {
            $sets[] = 'activation_status = ?';
            $vals[] = $target === 'approved' ? 'active' : ($target === 'suspended' ? 'blocked' : 'inactive');
        }
        if ($note !== '' && $map['note_col'] !== null) {
            $sets[] = $map['note_col'] . ' = ?';
            $vals[] = mb_substr($note, 0, 500);
        }
        $vals[] = $distId;
        $pdo->prepare('UPDATE distributors SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);

        if ($map['has_user_id'] && !empty($raw['user_id']) && $schema->hasTable('users')) {
            $userStatusEnum = $schema->enumValues('users', 'status');
            if ($target === 'approved') {
                $uStatus = 'active';
            } elseif ($target === 'suspended') {
                $uStatus = ($userStatusEnum === [] || in_array('suspended', $userStatusEnum, true))
                    ? 'suspended'
                    : (in_array('blocked', $userStatusEnum, true) ? 'blocked' : 'inactive');
            } else {
                $uStatus = ($userStatusEnum === [] || in_array('rejected', $userStatusEnum, true))
                    ? 'rejected'
                    : 'inactive';
            }
            $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$uStatus, (int) $raw['user_id']]);
            if (in_array($target, ['suspended', 'rejected'], true)) {
                dist_revoke_user_login_instances($pdo, $schema, (int) $raw['user_id']);
            }
        }

        dist_audit($pdo, "{$action}_distributor", 'distributors', $distId, "Status {$rec['status']} -> {$target}. {$note}", $adminUserId);
        if ($ownTx) {
            $pdo->commit();
        }
        $targetUid = !empty($raw['user_id']) ? (int) $raw['user_id'] : null;
        if ($targetUid !== null && function_exists('notifications_safe_notify')) {
            notifications_safe_notify(
                $pdo,
                $targetUid,
                'Distributor Account ' . ucfirst($target),
                "Your Distributor account status changed from {$rec['status']} to {$target}." . ($note !== '' ? " Reason: {$note}" : ''),
                'approval',
                "distributor_status:{$distId}:{$action}:{$target}"
            );
        }
        if ($action === 'reject' && !empty($raw['email'])) {
            $reasonText = $note !== '' ? $note : 'Rejected after Admin review.';
            dist_send_templated_notification(
                $pdo,
                $schema,
                (string) $raw['email'],
                'application_rejected',
                [
                    'name'   => $rec['full_name'],
                    'role'   => 'Distributor',
                    'reason' => $reasonText,
                ],
                'Update on Your Aapla Sarthi Distributor Application',
                "Dear {$rec['full_name']},\n\nWe are unable to approve your Distributor application.\n\nReason: {$reasonText}\n",
                $targetUid
            );
        } elseif (!empty($raw['email'])) {
            dist_send_notification(
                (string) $raw['email'],
                'Aapla Sarthi Distributor Status Update: ' . ucfirst($target),
                "Hello {$rec['full_name']},\n\nYour Distributor account ({$rec['distributor_code']}) status is now: {$target}." . ($note !== '' ? "\nNotes: {$note}" : '') . "\n\nWarm regards,\nAapla Sarthi Team",
                $pdo,
                $schema,
                'distributor_status_' . $target,
                $targetUid
            );
        }
        return $target;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Update password hash (and optional status) while respecting optional lockout columns.
 */
function dist_update_user_password(PDO $pdo, int $userId, string $hash, ?string $status, SchemaAdapter $schema): void
{
    $sets = ['password_hash = ?'];
    $params = [$hash];
    if ($status !== null) {
        $sets[] = 'status = ?';
        $params[] = $status;
    }
    if ($schema->hasColumn('users', 'failed_logins')) {
        $sets[] = 'failed_logins = 0';
    }
    if ($schema->hasColumn('users', 'locked_until')) {
        $sets[] = 'locked_until = NULL';
    }
    $params[] = $userId;
    $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
}

/**
 * Consume a single-use hashed token to activate account or reset password (§18).
 */
function dist_consume_token_and_set_password(PDO $pdo, string $rawToken, string $newPassword, SchemaAdapter $schema): array
{
    if (!preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        return ['success' => false, 'error' => 'Invalid or malformed security link.'];
    }
    $hasDistTokens = $schema->hasTable('distributor_tokens');
    $hasPwResets   = $schema->hasTable('password_resets');
    if ((!$hasDistTokens && !$hasPwResets) || $schema->userSchemaMode() === 'no_password_hash') {
        return ['success' => false, 'error' => 'Activation tokens require a password reset token table and users.password_hash.'];
    }

    $tokenHash = hash('sha256', strtolower($rawToken));

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $tok = null;
        $tokenTable = '';
        if ($hasDistTokens) {
            $stmt = $pdo->prepare(
                'SELECT t.*, u.status AS user_status
                 FROM distributor_tokens t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE t.token_hash = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute([$tokenHash]);
            $tok = $stmt->fetch();
            $tokenTable = 'distributor_tokens';
        }
        if (!$tok && $hasPwResets) {
            $stmt = $pdo->prepare(
                'SELECT pr.*, u.status AS user_status
                 FROM password_resets pr
                 INNER JOIN users u ON u.id = pr.user_id
                 WHERE pr.token_hash = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute([$tokenHash]);
            $tok = $stmt->fetch();
            $tokenTable = 'password_resets';
        }

        if (!$tok || $tok['used_at'] !== null || strtotime((string) $tok['expires_at']) < time()) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'This activation/reset link is invalid or has expired.'];
        }

        $map = $schema->distributorMap();
        $dRow = null;
        if (!empty($tok['distributor_id'])) {
            $dStmt = $pdo->prepare('SELECT * FROM distributors WHERE id = ? LIMIT 1');
            $dStmt->execute([(int) $tok['distributor_id']]);
            $dRow = $dStmt->fetch();
        } elseif ($map['has_user_id']) {
            $dStmt = $pdo->prepare('SELECT * FROM distributors WHERE user_id = ? LIMIT 1');
            $dStmt->execute([(int) $tok['user_id']]);
            $dRow = $dStmt->fetch();
        }

        if (!$dRow || dist_normalize_row($dRow, $map)['status'] !== 'approved') {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'Distributor account is not approved for login.'];
        }

        // Validate user holds the distributor role.
        $userMode = $schema->userSchemaMode();
        if ($userMode === 'admin_draft') {
            $rChk = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
            $rChk->execute([(int) $tok['user_id']]);
            if (strtolower((string) $rChk->fetchColumn()) !== 'distributor') {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'error' => 'This link is not valid for this account role.'];
            }
        } elseif ($userMode === 'rbac_tables') {
            $roleActiveFilter = $schema->hasColumn('roles', 'is_active') ? ' AND r.is_active = 1' : '';
            $rChk = $pdo->prepare(
                "SELECT 1
                 FROM user_roles ur
                 INNER JOIN roles r ON r.id = ur.role_id AND r.name = 'distributor'{$roleActiveFilter}
                 WHERE ur.user_id = ?
                 LIMIT 1"
            );
            $rChk->execute([(int) $tok['user_id']]);
            if (!$rChk->fetchColumn()) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'error' => 'This link is not valid for this account role.'];
            }
        }

        // Enforce token purpose & never reactivate blocked, suspended, or rejected accounts.
        $userStatus = strtolower(trim((string) ($tok['user_status'] ?? '')));
        if (in_array($userStatus, ['blocked', 'suspended', 'rejected'], true)) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'This account is not eligible for activation or password reset.'];
        }

        $tokenPurpose = isset($tok['purpose']) ? strtolower(trim((string) $tok['purpose'])) : '';
        if ($tokenPurpose === '') {
            $tokenPurpose = ($userStatus === 'pending') ? 'activate' : 'password_reset';
        }

        $newUserStatus = null;
        $isActivationPurpose = in_array($tokenPurpose, ['activate', 'activation'], true);
        if ($isActivationPurpose) {
            if (!in_array($userStatus, ['pending', 'inactive'], true)) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'error' => 'This activation link is no longer valid for the current account status.'];
            }
            $newUserStatus = 'active';
        } else {
            if ($userStatus !== 'active') {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'error' => 'Password reset is only available for active accounts.'];
            }
        }

        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        dist_update_user_password($pdo, (int) $tok['user_id'], $hash, $newUserStatus, $schema);

        if ($tokenTable === 'password_resets') {
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ? OR (user_id = ? AND used_at IS NULL)')
                ->execute([(int) $tok['id'], (int) $tok['user_id']]);
        } else {
            $pdo->prepare('UPDATE distributor_tokens SET used_at = NOW() WHERE id = ?')
                ->execute([(int) $tok['id']]);
        }

        dist_revoke_user_login_instances($pdo, $schema, (int) $tok['user_id']);

        dist_audit($pdo, 'distributor_password_set', 'users', (int) $tok['user_id'], 'Password set via single-use token', (int) $tok['user_id']);
        if ($ownTx) {
            $pdo->commit();
        }

        if (function_exists('notifications_safe_notify')) {
            notifications_safe_notify(
                $pdo,
                (int) $tok['user_id'],
                $isActivationPurpose ? 'Distributor Account Activated' : 'Distributor Password Updated',
                $isActivationPurpose
                    ? 'Your Distributor password has been set and your account is active.'
                    : 'Your Distributor account password has been updated.',
                'account',
                'distributor_activated:' . (int) $tok['user_id']
            );
        }

        return ['success' => true];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Revoke active central login_instances for a user, optionally keeping one instance alive.
 */
function dist_revoke_user_login_instances(
    PDO $pdo,
    SchemaAdapter $schema,
    int $userId,
    ?string $preserveLoginInstanceId = null
): void {
    if ($userId <= 0 || !$schema->hasTable('login_instances')) {
        return;
    }

    $preserve = trim((string) $preserveLoginInstanceId);
    if ($preserve !== '') {
        $pdo->prepare(
            'UPDATE login_instances
             SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
             WHERE user_id = ? AND login_instance_id <> ? AND revoked_at IS NULL'
        )->execute([$userId, $preserve]);
        return;
    }

    $pdo->prepare(
        'UPDATE login_instances
         SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
         WHERE user_id = ? AND revoked_at IS NULL'
    )->execute([$userId]);
}

/**
 * Change password for an authenticated active distributor (§18).
 */
function dist_change_password(
    PDO $pdo,
    int $userId,
    string $currentPassword,
    string $newPassword,
    SchemaAdapter $schema,
    ?string $preserveLoginInstanceId = null
): array {
    if ($userId <= 0 || in_array($schema->userSchemaMode(), ['missing', 'no_password_hash'], true)) {
        return ['success' => false, 'error' => 'Password authentication schema is not available.'];
    }
    if ($currentPassword === '') {
        return ['success' => false, 'error' => 'Current password is required.'];
    }
    if ($currentPassword === $newPassword) {
        return ['success' => false, 'error' => 'New password must be different from your current password.'];
    }

    $cpIp = function_exists('auth_client_ip') ? auth_client_ip() : substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $cpBuckets = ['distcp_u:' . $userId];
    $cpDims = [['bucket' => 'distcp_u:' . $userId, 'max' => 5, 'progressive' => true]];
    if ($cpIp !== '') {
        $ipB = 'distcp_ip:' . substr(hash('sha256', $cpIp), 0, 28);
        $cpBuckets[] = $ipB;
        $cpDims[] = ['bucket' => $ipB, 'max' => 15, 'progressive' => true];
    }
    if ($schema->hasTable('audit_logs') && function_exists('auth_rate_limit_check')) {
        $cpRl = auth_rate_limit_check($pdo, 'dist_cp', $cpDims, 900);
        if (!$cpRl['allowed']) {
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'distributor_change_password_rate_limited', 'distributors', 'Distributor password-change throttled', $userId);
            }
            return ['success' => false, 'error' => $cpRl['reason']];
        }
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT id, password_hash, status FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user || strtolower((string) $user['status']) !== 'active') {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'Distributor user account is not active.'];
        }

        if (empty($user['password_hash']) || !password_verify($currentPassword, (string) $user['password_hash'])) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            if ($schema->hasTable('audit_logs') && function_exists('auth_rate_limit_hit')) {
                auth_rate_limit_hit($pdo, 'dist_cp', $cpBuckets, $userId);
            }
            if (function_exists('log_system_event')) {
                log_system_event($pdo, 'distributor_change_password_failed', 'distributors', 'Incorrect current password on distributor change-password', $userId);
            }
            return ['success' => false, 'error' => 'Current password is incorrect.'];
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        dist_update_user_password($pdo, $userId, $newHash, null, $schema);

        if ($schema->hasTable('distributor_tokens')) {
            $pdo->prepare('UPDATE distributor_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$userId]);
        }
        if ($schema->hasTable('password_resets')) {
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$userId]);
        }

        dist_revoke_user_login_instances($pdo, $schema, $userId, $preserveLoginInstanceId);
        if ($schema->hasTable('audit_logs') && function_exists('auth_rate_limit_reset')) {
            auth_rate_limit_reset($pdo, 'dist_cp', $cpBuckets, $userId);
        }
        dist_audit($pdo, 'distributor_password_changed', 'users', $userId, 'Password changed by authenticated distributor', $userId);
        if ($ownTx) {
            $pdo->commit();
        }
        return ['success' => true];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Build SQL WHERE fragments identifying verified, non-refunded, first-time
 * (non-renewal) payments eligible for revenue/commission calculations.
 *
 * @return list<string>
 */
function dist_eligible_payment_sql_conditions(SchemaAdapter $schema, string $payAlias = 'p', ?string $mrAlias = null): array
{
    $conds = [
        "{$payAlias}.status = 'successful'",
        "{$payAlias}.verification_status = 'verified'",
    ];
    if ($schema->hasColumn('payments', 'refund_status')) {
        $conds[] = "COALESCE({$payAlias}.refund_status, 'none') <> 'completed'";
    }
    if ($schema->hasColumn('payments', 'is_renewal')) {
        $conds[] = "COALESCE({$payAlias}.is_renewal, 0) = 0";
    }
    if ($schema->hasColumn('payments', 'renewal_id')) {
        $conds[] = "{$payAlias}.renewal_id IS NULL";
    }
    if ($schema->hasColumn('payments', 'registration_type')) {
        $conds[] = "LOWER(COALESCE({$payAlias}.registration_type, 'member_registration')) NOT IN ('renewal', 'card_renewal', 'member_renewal')";
    }
    if ($mrAlias !== null && $schema->hasColumn('member_registrations', 'registration_type')) {
        $conds[] = "LOWER(COALESCE({$mrAlias}.registration_type, 'self')) <> 'renewal'";
    }
    if (
        $schema->hasTable('card_renewals')
        && $schema->hasColumn('card_renewals', 'registration_id')
        && $schema->hasColumn('payments', 'registration_id')
    ) {
        $conds[] = "NOT EXISTS (SELECT 1 FROM card_renewals cr WHERE cr.registration_id = {$payAlias}.registration_id)";
    }

    return $conds;
}

/**
 * Fetch verified successful first-time payments ready for Distributor commission calculation.
 * Excludes 365-day card renewals and Vendor-registered Members (whose commission goes to Vendor).
 *
 * @return list<array<string, mixed>>
 */
function dist_fetch_pending_distributor_payments(PDO $pdo, SchemaAdapter $schema, int $limit = 50): array
{
    if (!$schema->hasTable('payments') || !$schema->hasTable('distributors') || !$schema->hasTable('commission_ledger')) {
        return [];
    }

    $limit = max(1, min(200, $limit));
    $hasPayDist   = $schema->hasColumn('payments', 'distributor_id');
    $hasPayVendor = $schema->hasColumn('payments', 'vendor_id');
    $hasPayRegId  = $schema->hasColumn('payments', 'registration_id');
    $hasRegType   = $schema->hasColumn('payments', 'registration_type');
    $hasCommAmt   = $schema->hasColumn('payments', 'commissionable_amount');
    $regTypeExpr  = $hasRegType ? 'p.registration_type' : "'member_registration' AS registration_type";
    $commAmtExpr  = $hasCommAmt ? 'p.commissionable_amount' : 'p.amount AS commissionable_amount';
    $dateExpr     = $schema->hasColumn('payments', 'payment_date') ? 'p.payment_date' : 'p.created_at AS payment_date';

    $hasMrTable  = $schema->hasTable('member_registrations');
    $hasMrDist   = $hasMrTable && $hasPayRegId && $schema->hasColumn('member_registrations', 'distributor_id');
    $hasMrVendor = $hasMrTable && $hasPayRegId && $schema->hasColumn('member_registrations', 'vendor_id');

    $eligibleConds = dist_eligible_payment_sql_conditions($schema, 'p', ($hasMrTable && $hasPayRegId) ? 'mr' : null);
    $clJoin = ($schema->hasColumn('commission_ledger', 'source_registration_id') && $hasPayRegId)
        ? "LEFT JOIN commission_ledger cl ON cl.recipient_type = 'distributor' AND (cl.source_payment_id = p.id OR (p.registration_id IS NOT NULL AND cl.source_registration_id = p.registration_id))"
        : "LEFT JOIN commission_ledger cl ON cl.recipient_type = 'distributor' AND cl.source_payment_id = p.id";

    if ($hasPayDist) {
        $hasVenDist = $hasPayVendor && $schema->hasTable('vendors') && $schema->hasColumn('vendors', 'distributor_id');
        $venJoin   = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = p.vendor_id' : '';
        $distMatch = $hasVenDist ? 'COALESCE(p.distributor_id, v.distributor_id)' : 'p.distributor_id';
        $mrJoin    = ($hasMrTable && $hasPayRegId) ? 'LEFT JOIN member_registrations mr ON mr.id = p.registration_id' : '';

        $conds = $eligibleConds;
        $conds[] = 'cl.id IS NULL';
        $noVendorCond = $hasMrVendor
            ? ($hasPayVendor ? 'COALESCE(p.vendor_id, mr.vendor_id) IS NULL' : 'mr.vendor_id IS NULL')
            : ($hasPayVendor ? 'p.vendor_id IS NULL' : null);

        if ($noVendorCond !== null) {
            if ($hasRegType) {
                $conds[] = "(LOWER(COALESCE(p.registration_type, 'member_registration')) = 'vendor_registration' OR {$noVendorCond})";
            } else {
                $conds[] = $noVendorCond;
            }
        }

        $sql = "SELECT p.id, {$regTypeExpr}, p.amount, {$commAmtExpr}, p.gateway_transaction_id, {$dateExpr},
                       d.distributor_code
                FROM payments p
                {$venJoin}
                {$mrJoin}
                INNER JOIN distributors d ON d.id = {$distMatch}
                {$clJoin}
                WHERE " . implode(' AND ', $conds) . "
                ORDER BY p.id DESC
                LIMIT {$limit}";

        return $pdo->query($sql)->fetchAll();
    }

    if ($hasMrDist) {
        $conds = $eligibleConds;
        if ($hasMrVendor) {
            $conds[] = 'mr.vendor_id IS NULL';
        }
        $conds[] = 'cl.id IS NULL';

        $sql = "SELECT p.id, {$regTypeExpr}, p.amount, {$commAmtExpr}, p.gateway_transaction_id, {$dateExpr},
                       d.distributor_code
                FROM payments p
                INNER JOIN member_registrations mr ON mr.id = p.registration_id
                INNER JOIN distributors d ON d.id = mr.distributor_id
                {$clJoin}
                WHERE " . implode(' AND ', $conds) . "
                ORDER BY p.id DESC
                LIMIT {$limit}";

        return $pdo->query($sql)->fetchAll();
    }

    return [];
}

/**
 * Compute all 7 live DB-backed Distributor Dashboard KPIs (§9.B, §9.C).
 * Scoped strictly to $distributorId.
 */
function dist_dashboard_metrics(PDO $pdo, int $distributorId, array $range, SchemaAdapter $schema): array
{
    $metrics = [
        'total_vendors'          => 0,
        'total_members'          => 0,
        'vendor_revenue_paise'   => 0,
        'member_revenue_paise'   => 0,
        'total_commission_paise' => 0,
        'paid_commission_paise'  => 0,
        'pending_commission_paise' => 0,
        'capabilities'           => [
            'vendors_linked'  => false,
            'members_linked'  => false,
            'payments_linked' => false,
            'ledger_linked'   => false,
        ],
    ];

    $hasRange = !empty($range['start_datetime']) && !empty($range['end_datetime']);
    $startDt  = $range['start_datetime'] ?? null;
    $endDt    = $range['end_datetime'] ?? null;

    // 1. Total Authorised Vendors linked to this distributor
    if ($schema->hasTable('vendors') && $schema->hasColumn('vendors', 'distributor_id')) {
        $metrics['capabilities']['vendors_linked'] = true;
        $dateCol = $schema->hasColumn('vendors', 'created_at') ? 'created_at' : 'approved_at';
        $sql = 'SELECT COUNT(*) FROM vendors WHERE distributor_id = ?';
        $params = [$distributorId];
        if ($hasRange && $dateCol !== '') {
            $sql .= " AND {$dateCol} BETWEEN ? AND ?";
            $params[] = $startDt;
            $params[] = $endDt;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $metrics['total_vendors'] = (int) $stmt->fetchColumn();
    }

    // 2. Total Members linked directly OR via this distributor's vendors
    if ($schema->hasTable('members')) {
        $hasMemDist = $schema->hasColumn('members', 'distributor_id');
        $hasVenDist = $schema->hasColumn('members', 'vendor_id')
            && $schema->hasTable('vendors')
            && $schema->hasColumn('vendors', 'distributor_id');

        if ($hasMemDist || $hasVenDist) {
            $metrics['capabilities']['members_linked'] = true;
            $dateCol = $schema->hasColumn('members', 'registered_at') ? 'm.registered_at' : 'm.created_at';
            $params = [];
            if ($hasMemDist && $hasVenDist) {
                $scopeWhere = '(m.distributor_id = ? OR v.distributor_id = ?)';
                $params[] = $distributorId;
                $params[] = $distributorId;
            } elseif ($hasMemDist) {
                $scopeWhere = 'm.distributor_id = ?';
                $params[] = $distributorId;
            } else {
                $scopeWhere = 'v.distributor_id = ?';
                $params[] = $distributorId;
            }

            $joinSql = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = m.vendor_id' : '';
            $sql = "SELECT COUNT(DISTINCT m.id) FROM members m {$joinSql} WHERE {$scopeWhere}";
            if ($hasRange) {
                $sql .= " AND {$dateCol} BETWEEN ? AND ?";
                $params[] = $startDt;
                $params[] = $endDt;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $metrics['total_members'] = (int) $stmt->fetchColumn();
        }
    }

    // 3 & 4. Vendor Revenue & Member Revenue from verified successful non-renewal payments ONLY.
    // Client rule: Vendor-registered Member payments earn Vendor commission, not Distributor commission.
    if ($schema->hasTable('payments')) {
        $hasPayDist     = $schema->hasColumn('payments', 'distributor_id');
        $hasPayRegType  = $schema->hasColumn('payments', 'registration_type');
        $hasPayVendorId = $schema->hasColumn('payments', 'vendor_id');
        $hasPayRegId    = $schema->hasColumn('payments', 'registration_id');
        $hasMrTable     = $schema->hasTable('member_registrations');
        $hasMrVendor    = $hasMrTable && $hasPayRegId && $schema->hasColumn('member_registrations', 'vendor_id');
        $hasVenDist     = $hasPayVendorId && $schema->hasTable('vendors') && $schema->hasColumn('vendors', 'distributor_id');
        $eligibleConds  = dist_eligible_payment_sql_conditions($schema, 'p', ($hasMrTable && $hasPayRegId) ? 'mr' : null);

        if ($hasPayDist || $hasVenDist) {
            $metrics['capabilities']['payments_linked'] = true;
            $typeExpr = $hasPayRegType
                ? 'p.registration_type'
                : ($hasPayVendorId ? "CASE WHEN p.vendor_id IS NOT NULL THEN 'vendor_registration' ELSE 'member_registration' END" : "'member_registration'");

            $joinVen = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = p.vendor_id' : '';
            $joinMr  = ($hasPayRegId && $hasMrTable) ? 'LEFT JOIN member_registrations mr ON mr.id = p.registration_id' : '';
            if ($hasPayVendorId && $hasMrVendor) {
                $vendorIdExpr = 'COALESCE(p.vendor_id, mr.vendor_id)';
            } elseif ($hasPayVendorId) {
                $vendorIdExpr = 'p.vendor_id';
            } elseif ($hasMrVendor) {
                $vendorIdExpr = 'mr.vendor_id';
            } else {
                $vendorIdExpr = 'NULL';
            }

            if ($hasPayDist && $hasVenDist) {
                $scopeWhere = '(p.distributor_id = ? OR v.distributor_id = ?)';
                $params = [$distributorId, $distributorId];
            } elseif ($hasPayDist) {
                $scopeWhere = 'p.distributor_id = ?';
                $params = [$distributorId];
            } else {
                $scopeWhere = 'v.distributor_id = ?';
                $params = [$distributorId];
            }

            $conds = array_merge([$scopeWhere], $eligibleConds);
            if ($hasRange) {
                $conds[] = 'COALESCE(p.payment_date, p.created_at) BETWEEN ? AND ?';
                $params[] = $startDt;
                $params[] = $endDt;
            }
            $sql = "SELECT DISTINCT p.id, {$typeExpr} AS rtype, {$vendorIdExpr} AS effective_vendor_id, p.amount
                    FROM payments p
                    {$joinVen}
                    {$joinMr}
                    WHERE " . implode(' AND ', $conds);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $p) {
                $paise = CommissionCalculator::rupeesToPaise((string) $p['amount']);
                if (strtolower((string) $p['rtype']) === 'vendor_registration') {
                    $metrics['vendor_revenue_paise'] += $paise;
                } elseif (empty($p['effective_vendor_id'])) {
                    $metrics['member_revenue_paise'] += $paise;
                }
            }
        } elseif ($hasMrTable && $hasPayRegId && $schema->hasColumn('member_registrations', 'distributor_id')) {
            // Team G central schema fallback where payments joins through member_registrations.
            $metrics['capabilities']['payments_linked'] = true;
            $conds = ['mr.distributor_id = ?'];
            if ($hasMrVendor) {
                $conds[] = 'mr.vendor_id IS NULL';
            }
            $conds = array_merge($conds, $eligibleConds);
            $params = [$distributorId];
            if ($hasRange) {
                $conds[] = 'COALESCE(p.payment_date, p.created_at) BETWEEN ? AND ?';
                $params[] = $startDt;
                $params[] = $endDt;
            }
            $sql = 'SELECT p.amount
                    FROM payments p
                    INNER JOIN member_registrations mr ON mr.id = p.registration_id
                    WHERE ' . implode(' AND ', $conds);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $p) {
                $metrics['member_revenue_paise'] += CommissionCalculator::rupeesToPaise((string) $p['amount']);
            }
        }
    }

    // 5, 6, 7. Commission Earned, Paid & Pending from commission_ledger
    if ($schema->hasTable('commission_ledger') && $schema->hasColumn('commission_ledger', 'distributor_id')) {
        $metrics['capabilities']['ledger_linked'] = true;
        $sql = "SELECT commission_amount, paid_amount, pending_amount, status, payment_status
                FROM commission_ledger
                WHERE recipient_type = 'distributor'
                  AND distributor_id = ?
                  AND status NOT IN ('cancelled', 'reversed')";
        $params = [$distributorId];
        if ($hasRange) {
            $sql .= ' AND calculation_date BETWEEN ? AND ?';
            $params[] = $startDt;
            $params[] = $endDt;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $row) {
            $metrics['total_commission_paise']   += CommissionCalculator::rupeesToPaise((string) $row['commission_amount']);
            $metrics['paid_commission_paise']    += CommissionCalculator::rupeesToPaise((string) $row['paid_amount']);
            $metrics['pending_commission_paise'] += CommissionCalculator::rupeesToPaise((string) $row['pending_amount']);
        }
    }

    return $metrics;
}

/**
 * Fetch 16-column Distributor Ledger rows (§9.E) scoped strictly to $distributorId.
 *
 * @return array{total: int, rows: array<int, array<string, mixed>>}
 */
function dist_ledger_rows(
    PDO $pdo,
    int $distributorId,
    array $range,
    SchemaAdapter $schema,
    int $limit = DIST_PAGE_SIZE,
    int $offset = 0,
    string $statusFilter = ''
): array {
    if (!$schema->hasTable('commission_ledger') || !$schema->hasColumn('commission_ledger', 'distributor_id')) {
        return ['total' => 0, 'rows' => []];
    }

    $where  = ["cl.recipient_type = 'distributor'", 'cl.distributor_id = ?'];
    $params = [$distributorId];

    if (!empty($range['start_datetime']) && !empty($range['end_datetime'])) {
        $where[]  = 'cl.calculation_date BETWEEN ? AND ?';
        $params[] = $range['start_datetime'];
        $params[] = $range['end_datetime'];
    }

    if ($statusFilter !== '' && in_array($statusFilter, CommissionCalculator::VALID_STATUSES, true)) {
        $where[]  = 'cl.status = ?';
        $params[] = $statusFilter;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $hasPayments = $schema->hasTable('payments');
    $hasVendors  = $schema->hasTable('vendors');
    $hasMembers  = $schema->hasTable('members');
    $hasMemberRegs = $schema->hasTable('member_registrations');
    $hasClMemberId = $schema->hasColumn('commission_ledger', 'member_id');
    $hasClRegId    = $schema->hasColumn('commission_ledger', 'source_registration_id');

    $joins = [];
    if ($hasPayments) {
        $joins[] = 'LEFT JOIN payments p ON p.id = cl.source_payment_id';
    }
    if ($hasMemberRegs && $hasClRegId) {
        $joins[] = 'LEFT JOIN member_registrations mr ON mr.id = cl.source_registration_id';
    }
    if ($hasVendors) {
        $joins[] = 'LEFT JOIN vendors v ON v.id = cl.vendor_id';
    }
    if ($hasMembers) {
        $memberRefs = [];
        if ($hasClMemberId) {
            $memberRefs[] = 'cl.member_id';
        }
        if ($hasMemberRegs && $hasClRegId && $schema->hasColumn('member_registrations', 'member_id')) {
            $memberRefs[] = 'mr.member_id';
        }
        if ($hasPayments && $schema->hasColumn('payments', 'member_id')) {
            $memberRefs[] = 'p.member_id';
        }
        if ($memberRefs !== []) {
            $memberRefExpr = count($memberRefs) === 1 ? $memberRefs[0] : 'COALESCE(' . implode(', ', $memberRefs) . ')';
            $joins[] = "LEFT JOIN members m ON m.id = {$memberRefExpr}";
        }
    }

    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM commission_ledger cl {$whereSql}");
    $cntStmt->execute($params);
    $total = (int) $cntStmt->fetchColumn();

    $selectCols = [
        'cl.id AS ledger_id',
        'cl.calculation_date AS entry_date',
        'cl.source_type',
        'cl.commission_percent',
        'cl.commissionable_amount',
        'cl.commission_amount',
        'cl.paid_amount',
        'cl.pending_amount',
        'cl.status AS commission_status',
        'cl.payment_status AS ledger_payment_status',
        'cl.payment_reference',
        ($hasPayments ? 'p.gateway_transaction_id AS txn_id' : 'NULL AS txn_id'),
        ($hasPayments ? 'COALESCE(p.amount, cl.commissionable_amount) AS registration_amount' : 'cl.commissionable_amount AS registration_amount'),
        ($hasPayments ? 'COALESCE(p.status, cl.payment_status) AS gateway_payment_status' : 'cl.payment_status AS gateway_payment_status'),
        ($hasVendors ? 'v.business_name AS vendor_name' : 'NULL AS vendor_name'),
        ($hasVendors ? 'v.vendor_code AS vendor_code' : 'NULL AS vendor_code'),
        ($hasMembers ? 'm.full_name AS member_name' : 'NULL AS member_name'),
        ($hasMembers ? 'm.member_code AS member_code' : 'NULL AS member_code'),
    ];

    $joinSql = implode("\n", $joins);
    $sql = 'SELECT ' . implode(', ', $selectCols) . "
            FROM commission_ledger cl
            {$joinSql}
            {$whereSql}
            ORDER BY cl.calculation_date DESC, cl.id DESC
            LIMIT ? OFFSET ?";

    $stmt = $pdo->prepare($sql);
    $idx = 1;
    foreach ($params as $p) {
        $stmt->bindValue($idx++, $p);
    }
    $stmt->bindValue($idx++, max(1, $limit), PDO::PARAM_INT);
    $stmt->bindValue($idx, max(0, $offset), PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $isVendorReg = $r['source_type'] === 'vendor_registration';
        $regAmount   = (string) ($r['registration_amount'] ?? $r['commissionable_amount']);
        $commAmount  = (string) $r['commission_amount'];

        $rows[] = [
            'ledger_id'          => (int) $r['ledger_id'],
            'date'               => (string) $r['entry_date'],
            'transaction_id'     => (string) ($r['txn_id'] ?: ('CL-' . $r['ledger_id'])),
            'vendor_name'        => (string) ($r['vendor_name'] ?? ''),
            'vendor_id'          => (string) ($r['vendor_code'] ?? ''),
            'member_name'        => (string) ($r['member_name'] ?? ''),
            'member_id'          => (string) ($r['member_code'] ?? ''),
            'registration_type'  => $isVendorReg ? 'Authorised Vendor Registration' : 'Member Registration',
            'registration_amount'=> $regAmount,
            'vendor_revenue'     => $isVendorReg ? $regAmount : '',
            'member_revenue'     => $isVendorReg ? '' : $regAmount,
            'vendor_commission'  => $isVendorReg ? $commAmount : '',
            'member_commission'  => $isVendorReg ? '' : $commAmount,
            'total_commission'   => $commAmount,
            'commission_paid'    => (string) $r['paid_amount'],
            'commission_pending' => (string) $r['pending_amount'],
            'payment_status'     => ucfirst((string) ($r['commission_status'] ?: $r['ledger_payment_status'])),
            'payment_reference'  => (string) ($r['payment_reference'] ?? ''),
        ];
    }

    return ['total' => $total, 'rows' => $rows];
}

/**
 * List Authorised Vendors linked strictly to $distributorId.
 */
function dist_linked_vendors(PDO $pdo, int $distributorId, array $range, SchemaAdapter $schema, int $limit = 10): array
{
    if (!$schema->hasTable('vendors') || !$schema->hasColumn('vendors', 'distributor_id')) {
        return [];
    }
    $phoneCol = $schema->hasColumn('vendors', 'contact_number') ? 'contact_number' : 'mobile';
    $statCol  = $schema->hasColumn('vendors', 'status') ? 'status' : 'approval_status';
    $dateCol  = $schema->hasColumn('vendors', 'created_at') ? 'created_at' : 'approved_at';

    $sql = "SELECT id, vendor_code, business_name, contact_person, {$phoneCol} AS contact_number, pincode, {$statCol} AS status, {$dateCol} AS joined_at
            FROM vendors
            WHERE distributor_id = ?";
    $params = [$distributorId];
    if (!empty($range['start_datetime']) && !empty($range['end_datetime'])) {
        $sql .= " AND {$dateCol} BETWEEN ? AND ?";
        $params[] = $range['start_datetime'];
        $params[] = $range['end_datetime'];
    }
    $sql .= ' ORDER BY id DESC LIMIT ?';

    $stmt = $pdo->prepare($sql);
    $idx = 1;
    foreach ($params as $p) {
        $stmt->bindValue($idx++, $p);
    }
    $stmt->bindValue($idx, max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * List Members linked strictly to $distributorId (directly or via distributor's vendors).
 */
function dist_linked_members(PDO $pdo, int $distributorId, array $range, SchemaAdapter $schema, int $limit = 10): array
{
    if (!$schema->hasTable('members')) {
        return [];
    }
    $hasMemDist = $schema->hasColumn('members', 'distributor_id');
    $hasVenDist = $schema->hasColumn('members', 'vendor_id')
        && $schema->hasTable('vendors')
        && $schema->hasColumn('vendors', 'distributor_id');
    if (!$hasMemDist && !$hasVenDist) {
        return [];
    }

    $dateCol = $schema->hasColumn('members', 'registered_at') ? 'm.registered_at' : 'm.created_at';
    $cardCol = $schema->hasColumn('members', 'card_type') ? 'm.card_type' : "'standard'";
    $params = [];
    if ($hasMemDist && $hasVenDist) {
        $where = '(m.distributor_id = ? OR v.distributor_id = ?)';
        $params[] = $distributorId;
        $params[] = $distributorId;
    } elseif ($hasMemDist) {
        $where = 'm.distributor_id = ?';
        $params[] = $distributorId;
    } else {
        $where = 'v.distributor_id = ?';
        $params[] = $distributorId;
    }

    $joinSql = $hasVenDist ? 'LEFT JOIN vendors v ON v.id = m.vendor_id' : '';
    $venSelect = $hasVenDist ? 'v.vendor_code, v.business_name AS vendor_name' : 'NULL AS vendor_code, NULL AS vendor_name';

    $sql = "SELECT DISTINCT m.id, m.member_code, m.full_name, {$cardCol} AS card_type, m.status, {$dateCol} AS joined_at, {$venSelect}
            FROM members m
            {$joinSql}
            WHERE {$where}";
    if (!empty($range['start_datetime']) && !empty($range['end_datetime'])) {
        $sql .= " AND {$dateCol} BETWEEN ? AND ?";
        $params[] = $range['start_datetime'];
        $params[] = $range['end_datetime'];
    }
    $sql .= ' ORDER BY m.id DESC LIMIT ?';

    $stmt = $pdo->prepare($sql);
    $idx = 1;
    foreach ($params as $p) {
        $stmt->bindValue($idx++, $p);
    }
    $stmt->bindValue($idx, max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Read-only payout / settlement history strictly scoped to $distributorId (§21).
 */
function dist_payout_history(PDO $pdo, int $distributorId, SchemaAdapter $schema): array
{
    if (!$schema->hasTable('commission_payouts') || !$schema->hasTable('commission_ledger')) {
        return [];
    }

    $stmt = $pdo->prepare(
        "SELECT cp.id, cp.commission_id, cp.payout_amount, cp.payout_status, cp.payout_reference, cp.payout_date, cp.notes,
                cl.source_type, cl.commission_percent
         FROM commission_payouts cp
         INNER JOIN commission_ledger cl ON cl.id = cp.commission_id
         WHERE cl.recipient_type = 'distributor'
           AND cl.distributor_id = ?
         ORDER BY cp.id DESC
         LIMIT 50"
    );
    $stmt->execute([$distributorId]);
    return $stmt->fetchAll();
}

/**
 * Admin-only idempotent commission recording for a verified successful payment (§9.D, §21).
 * Prevents duplicate commission entries on callback/admin retry.
 */
function dist_admin_record_commission_for_payment(
    PDO $pdo,
    int $paymentId,
    int $adminUserId,
    SchemaAdapter $schema,
    array $cfg
): array {
    if (!$schema->hasTable('payments') || !$schema->hasTable('commission_ledger')) {
        throw new RuntimeException('payments and commission_ledger tables are required.');
    }

    $rates = dist_get_commission_rates($pdo, $schema, $cfg);

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $pStmt = $pdo->prepare('SELECT * FROM payments WHERE id = ? FOR UPDATE');
        $pStmt->execute([$paymentId]);
        $payment = $pStmt->fetch();
        if (!$payment) {
            throw new RuntimeException('Payment not found.');
        }

        if (!CommissionCalculator::isPaymentEligible($payment)) {
            throw new RuntimeException('Payment is not verified and successful; commission cannot be created.');
        }

        $vendorId = !empty($payment['vendor_id']) ? (int) $payment['vendor_id'] : null;
        $memberId = !empty($payment['member_id']) ? (int) $payment['member_id'] : null;
        $regId    = !empty($payment['registration_id']) ? (int) $payment['registration_id'] : null;
        $distributorId = !empty($payment['distributor_id']) ? (int) $payment['distributor_id'] : 0;

        $mrPlanKey = '';
        if ($regId !== null && $schema->hasTable('member_registrations')) {
            $mrExtraCols = [];
            if ($schema->hasColumn('member_registrations', 'registration_type')) {
                $mrExtraCols[] = 'registration_type';
            }
            if ($schema->hasColumn('member_registrations', 'plan_key')) {
                $mrExtraCols[] = 'plan_key';
            }
            $extraSelect = $mrExtraCols ? (', ' . implode(', ', $mrExtraCols)) : '';
            $mrStmt = $pdo->prepare("SELECT member_id, vendor_id, distributor_id{$extraSelect} FROM member_registrations WHERE id = ? LIMIT 1 FOR UPDATE");
            $mrStmt->execute([$regId]);
            $mrRow = $mrStmt->fetch();
            if ($mrRow) {
                $memberId ??= !empty($mrRow['member_id']) ? (int) $mrRow['member_id'] : null;
                $vendorId ??= !empty($mrRow['vendor_id']) ? (int) $mrRow['vendor_id'] : null;
                if ($distributorId <= 0 && !empty($mrRow['distributor_id'])) {
                    $distributorId = (int) $mrRow['distributor_id'];
                }
                if (
                    isset($mrRow['registration_type'])
                    && strtolower(trim((string) $mrRow['registration_type'])) === 'renewal'
                ) {
                    $payment['is_renewal'] = 1;
                }
                $mrPlanKey = strtolower(trim((string) ($mrRow['plan_key'] ?? '')));
            }
        }

        if ($regId !== null && $schema->hasTable('card_renewals') && $schema->hasColumn('card_renewals', 'registration_id')) {
            $renStmt = $pdo->prepare('SELECT id FROM card_renewals WHERE registration_id = ? LIMIT 1');
            $renStmt->execute([$regId]);
            if ($renStmt->fetch()) {
                $payment['is_renewal'] = 1;
            }
        }

        $regType = strtolower(trim((string) ($payment['registration_type'] ?? 'member_registration')));
        $sourceType = $regType === 'vendor_registration' ? 'vendor_registration' : 'member_registration';

        if (!CommissionCalculator::isDistributorEligibleRegistration($payment, $vendorId)) {
            if (!empty($payment['is_renewal']) || in_array($regType, ['renewal', 'card_renewal', 'member_renewal'], true)) {
                throw new RuntimeException('Distributor commission is paid only on first-time registrations, not on renewals.');
            }
            throw new RuntimeException('Member registered via an Authorised Vendor: commission belongs to the Vendor, not the Distributor.');
        }

        if ($sourceType === 'vendor_registration' && $distributorId <= 0 && $vendorId !== null && $schema->hasColumn('vendors', 'distributor_id')) {
            $vStmt = $pdo->prepare('SELECT distributor_id FROM vendors WHERE id = ? LIMIT 1');
            $vStmt->execute([$vendorId]);
            $vRow = $vStmt->fetch();
            $distributorId = (int) ($vRow['distributor_id'] ?? 0);
        }
        if ($distributorId <= 0) {
            throw new RuntimeException('Payment has no linked direct Distributor referral.');
        }

        // Resolve plan key consistently with cards_resolve_purchase_plan() for special gold tiers (resort_gold / beauty_gold).
        $resolvedPlanKey = $mrPlanKey !== '' ? $mrPlanKey : strtolower(trim((string) ($payment['plan_key'] ?? '')));
        if ($sourceType === 'member_registration' && $regId !== null && $resolvedPlanKey === '') {
            if ($schema->hasTable('member_cards') && $schema->hasColumn('member_cards', 'registration_id')) {
                $mcPlanSelect = $schema->hasColumn('member_cards', 'plan_key') ? ', plan_key' : '';
                $mcStmt = $pdo->prepare("SELECT card_number{$mcPlanSelect} FROM member_cards WHERE registration_id = ? LIMIT 1");
                $mcStmt->execute([$regId]);
                $mcRow = $mcStmt->fetch();
                if ($mcRow) {
                    $mcPlan = strtolower(trim((string) ($mcRow['plan_key'] ?? '')));
                    $mcNum  = strtoupper(trim((string) ($mcRow['card_number'] ?? '')));
                    if ($mcPlan !== '') {
                        $resolvedPlanKey = $mcPlan;
                    } elseif (str_starts_with($mcNum, 'G-RSRT-')) {
                        $resolvedPlanKey = 'resort_gold';
                    } elseif (str_starts_with($mcNum, 'G-BTYG-')) {
                        $resolvedPlanKey = 'beauty_gold';
                    }
                }
            }
            if ($resolvedPlanKey === '' && $schema->hasTable('audit_logs')) {
                $aStmt = $pdo->prepare(
                    "SELECT new_values FROM audit_logs
                     WHERE module = 'member_registrations' AND action = 'member_card_registered' AND record_id = ?
                     ORDER BY id LIMIT 1"
                );
                $aStmt->execute([(string) $regId]);
                $rawAudit = $aStmt->fetchColumn();
                $auditDetails = is_string($rawAudit) ? (string) (json_decode($rawAudit, true)['details'] ?? '') : '';
                if (preg_match('/^Plan: ([a-z0-9_]+),/', $auditDetails, $pMatch)) {
                    $resolvedPlanKey = strtolower(trim($pMatch[1]));
                }
            }
        }
        $planAliases = [
            'health_basic'    => 'basic_health',
            'health_standard' => 'standard_health',
            'health_silver'   => 'silver_health',
            'health_premium'  => 'premium_health',
            'gold_365'        => 'gold',
        ];
        if (isset($planAliases[$resolvedPlanKey])) {
            $resolvedPlanKey = $planAliases[$resolvedPlanKey];
        }
        $isSpecialGoldPlan = ($sourceType === 'member_registration' && in_array($resolvedPlanKey, ['resort_gold', 'beauty_gold'], true));

        if ($sourceType === 'vendor_registration') {
            $ratePercent = $rates['distributor_vendor_registration'];
        } elseif ($isSpecialGoldPlan) {
            $ratePercent = 20.00;
        } else {
            $ratePercent = $rates['distributor_member_registration'];
        }

        $baseRupees = !empty($payment['commissionable_amount'])
            ? (string) $payment['commissionable_amount']
            : (string) $payment['amount'];

        $calc = CommissionCalculator::calculate($payment, $baseRupees, $ratePercent);

        // Align key source ID with Team G trigger (trg_commission_ledger_before_insert prefers source_registration_id over source_payment_id).
        $hasSourceRegIdCol = $schema->hasColumn('commission_ledger', 'source_registration_id');
        $keySourceId = ($regId !== null && $hasSourceRegIdCol) ? $regId : $paymentId;
        $key    = CommissionCalculator::buildIdempotencyKey('distributor', $distributorId, $sourceType, $keySourceId);
        $payKey = CommissionCalculator::buildIdempotencyKey('distributor', $distributorId, $sourceType, $paymentId);

        $dupWhere  = '(commission_key = ? OR commission_key = ? OR source_payment_id = ?)';
        $dupParams = [$key, $payKey, $paymentId];
        if ($regId !== null && $hasSourceRegIdCol) {
            $dupWhere    = '(commission_key = ? OR commission_key = ? OR source_payment_id = ? OR source_registration_id = ?)';
            $dupParams[] = $regId;
        }
        $dup = $pdo->prepare("SELECT id FROM commission_ledger WHERE recipient_type = 'distributor' AND status <> 'cancelled' AND {$dupWhere} LIMIT 1 FOR UPDATE");
        $dup->execute($dupParams);
        $existing = $dup->fetch();
        if ($existing) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['created' => false, 'ledger_id' => (int) $existing['id'], 'message' => 'Commission already recorded (idempotent skip).'];
        }

        $cancStmt = $pdo->prepare("SELECT id FROM commission_ledger WHERE commission_key = ? AND status = 'cancelled' LIMIT 1 FOR UPDATE");
        $cancStmt->execute([$key]);
        if ($cancStmt->fetch()) {
            throw new RuntimeException('A cancelled commission ledger entry holds this key and requires Admin reconciliation.');
        }

        $ruleId = null;
        if (!$isSpecialGoldPlan && $schema->hasTable('commission_rules')) {
            $rStmt = $pdo->prepare(
                "SELECT id FROM commission_rules
                 WHERE recipient_type = 'distributor' AND transaction_type = ? AND is_active = 1
                 ORDER BY effective_from DESC, id DESC LIMIT 1"
            );
            $rStmt->execute([$sourceType]);
            $rRow = $rStmt->fetch();
            $ruleId = $rRow ? (int) $rRow['id'] : null;
        }

        $cols = [
            'recipient_type', 'distributor_id', 'vendor_id', 'source_type', 'source_payment_id',
            'commission_rule_id', 'commission_key', 'commission_percent', 'commissionable_amount',
            'commission_amount', 'status', 'payment_status', 'calculation_date', 'paid_amount',
            'pending_amount', 'calculated_by',
        ];
        $vals = [
            'distributor', $distributorId, null, $sourceType, $paymentId,
            $ruleId, $key, $calc['rate_percent'], CommissionCalculator::paiseToRupees($calc['commissionable_paise']),
            $calc['commission_rupees'], 'pending', 'pending', date('Y-m-d H:i:s'), '0.00',
            $calc['commission_rupees'], $adminUserId,
        ];
        if ($schema->hasColumn('commission_ledger', 'member_id')) {
            $cols[] = 'member_id';
            $vals[] = $memberId;
        }
        if ($schema->hasColumn('commission_ledger', 'source_registration_id')) {
            $cols[] = 'source_registration_id';
            $vals[] = $regId;
        }

        $insSql = 'INSERT INTO commission_ledger (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $pdo->prepare($insSql)->execute($vals);
        $ledgerId = (int) $pdo->lastInsertId();

        dist_audit($pdo, 'create_distributor_commission', 'commission_ledger', $ledgerId, "Key={$key} Rate={$calc['rate_percent']}% Amount={$calc['commission_rupees']}", $adminUserId);
        if ($ownTx) {
            $pdo->commit();
        }

        if ($ledgerId > 0 && function_exists('notifications_safe_notify') && $schema->hasColumn('distributors', 'user_id')) {
            $dUidStmt = $pdo->prepare('SELECT user_id FROM distributors WHERE id = ? LIMIT 1');
            $dUidStmt->execute([$distributorId]);
            $distUid = (int) ($dUidStmt->fetchColumn() ?: 0);
            if ($distUid > 0) {
                notifications_safe_notify(
                    $pdo,
                    $distUid,
                    'Distributor Commission Credited',
                    sprintf('Commission of Rs %s (%s%%) has been recorded.', $calc['commission_rupees'], $calc['rate_percent']),
                    'commission',
                    'commission_ledger:' . $ledgerId
                );
            }
        }

        return ['created' => true, 'ledger_id' => $ledgerId, 'amount' => $calc['commission_rupees'], 'rate' => $calc['rate_percent']];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Admin-only commission settlement state transition (§21).
 */
function dist_admin_transition_commission(
    PDO $pdo,
    int $ledgerId,
    string $nextStatus,
    int $adminUserId,
    string $payoutRef = '',
    string $notes = '',
    ?SchemaAdapter $schema = null
): void {
    if (!in_array($nextStatus, CommissionCalculator::VALID_STATUSES, true)) {
        throw new InvalidArgumentException('Invalid commission status.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM commission_ledger WHERE id = ? FOR UPDATE');
        $stmt->execute([$ledgerId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Commission ledger entry not found.');
        }

        $current = (string) $row['status'];
        if (!CommissionCalculator::canTransition($current, $nextStatus)) {
            throw new RuntimeException("Transition {$current} -> {$nextStatus} is not permitted.");
        }
        $allowedStatusEnum = $schema ? $schema->enumValues('commission_ledger', 'status') : [];
        if ($allowedStatusEnum !== [] && !in_array($nextStatus, $allowedStatusEnum, true)) {
            throw new RuntimeException(
                "Active database commission_ledger.status does not yet support '{$nextStatus}' (supported: "
                . implode(', ', $allowedStatusEnum)
                . ').'
            );
        }

        $commPaise = CommissionCalculator::rupeesToPaise((string) $row['commission_amount']);
        $paidPaise = CommissionCalculator::rupeesToPaise((string) $row['paid_amount']);
        $pendingPaise = $commPaise - $paidPaise;
        $payStatus = (string) $row['payment_status'];
        $payoutDateSql = '';

        if ($nextStatus === CommissionCalculator::STATUS_PAID) {
            if (trim($payoutRef) === '') {
                throw new RuntimeException('Payment reference is required when marking commission Paid.');
            }
            if ($paidPaise >= $commPaise && $commPaise > 0) {
                throw new RuntimeException('Commission is already fully paid (duplicate payout prevented).');
            }
            $payAmountPaise = $pendingPaise;
            $paidPaise      = $commPaise;
            $pendingPaise   = 0;
            $payStatus      = 'paid';

            if ($schema && $schema->hasTable('commission_payouts')) {
                $pdo->prepare(
                    "INSERT INTO commission_payouts (commission_id, payout_amount, payout_status, payout_reference, payout_date, processed_by, notes)
                     VALUES (?, ?, 'paid', ?, NOW(), ?, ?)"
                )->execute([
                    $ledgerId,
                    CommissionCalculator::paiseToRupees($payAmountPaise),
                    mb_substr(trim($payoutRef), 0, 100),
                    $adminUserId,
                    $notes !== '' ? mb_substr($notes, 0, 500) : null,
                ]);
            }
            $payoutDateSql = ', payout_date = NOW()';
        } elseif ($nextStatus === CommissionCalculator::STATUS_REVERSED) {
            $payEnum = $schema ? $schema->enumValues('commission_ledger', 'payment_status') : [];
            $payStatus    = ($payEnum === [] || in_array('reversed', $payEnum, true)) ? 'reversed' : 'cancelled';
            $pendingPaise = 0;
        } elseif ($nextStatus === CommissionCalculator::STATUS_CANCELLED) {
            $payStatus    = 'cancelled';
            $pendingPaise = 0;
        }

        $sets = [
            'status = ?',
            'payment_status = ?',
            'paid_amount = ?',
            'pending_amount = ?',
            "payment_reference = COALESCE(NULLIF(?, ''), payment_reference)",
        ];
        $vals = [
            $nextStatus,
            $payStatus,
            CommissionCalculator::paiseToRupees($paidPaise),
            CommissionCalculator::paiseToRupees($pendingPaise),
            trim($payoutRef),
        ];
        if ($schema && $schema->hasColumn('commission_ledger', 'notes')) {
            $sets[] = "notes = COALESCE(NULLIF(?, ''), notes)";
            $vals[] = trim($notes);
        }
        if ($payoutDateSql !== '' && $schema && $schema->hasColumn('commission_ledger', 'payout_date')) {
            $sets[] = 'payout_date = NOW()';
        }
        $vals[] = $ledgerId;
        $sql = 'UPDATE commission_ledger SET ' . implode(', ', $sets) . ' WHERE id = ?';
        $pdo->prepare($sql)->execute($vals);

        dist_audit(
            $pdo,
            'commission_status_' . $nextStatus,
            'commission_ledger',
            $ledgerId,
            "Status {$current} -> {$nextStatus}" . ($payoutRef !== '' ? " Ref={$payoutRef}" : '') . ($notes !== '' ? " Note={$notes}" : ''),
            $adminUserId
        );
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Post-commit notifications must never throw or report a committed payout as failed.
    if (!empty($row['distributor_id']) && in_array($nextStatus, ['approved', 'paid', 'cancelled'], true)) {
        try {
            $distSchemaForNotify = $schema ?? new SchemaAdapter($pdo);
            $distMapForNotify = $distSchemaForNotify->distributorMap();
            $distNameCol = $distMapForNotify['name_col'];
            $distUidSelect = $distMapForNotify['has_user_id'] ? 'user_id, ' : 'NULL AS user_id, ';
            $dInfo = $pdo->prepare("SELECT {$distUidSelect}{$distNameCol} AS dist_name, email FROM distributors WHERE id = ? LIMIT 1");
            $dInfo->execute([(int) $row['distributor_id']]);
            $distRow = $dInfo->fetch();
            if ($distRow) {
                $dUid = !empty($distRow['user_id']) ? (int) $distRow['user_id'] : null;
                if ($dUid !== null && function_exists('notifications_safe_notify')) {
                    notifications_safe_notify(
                        $pdo,
                        $dUid,
                        'Commission ' . ucfirst($nextStatus),
                        sprintf('Commission entry #%d (Rs %s) is now %s.%s', $ledgerId, (string) $row['commission_amount'], $nextStatus, $payoutRef !== '' ? " Ref: {$payoutRef}." : ''),
                        'commission',
                        "commission_status:{$ledgerId}:{$nextStatus}"
                    );
                }
                if ($nextStatus === 'paid' && !empty($distRow['email'])) {
                    dist_send_notification(
                        (string) $distRow['email'],
                        "Commission Payout Processed (#{$ledgerId}) - Aapla Sarthi",
                        "Hello {$distRow['dist_name']},\n\nYour commission entry #{$ledgerId} of Rs {$row['commission_amount']} has been marked as Paid.\nPayout Reference: {$payoutRef}\n\nWarm regards,\nAapla Sarthi Team",
                        $pdo,
                        $distSchemaForNotify,
                        'commission_paid',
                        $dUid
                    );
                }
            }
        } catch (Throwable $notifyErr) {
            error_log('[aapla-distributors commission_notify] ' . $notifyErr->getMessage());
        }
    }
}

/**
 * Return private Distributor KYC storage directory and block direct HTTP access via .htaccess.
 */
function dist_kyc_private_dir(): string
{
    $privateDir = DIST_PROJECT_ROOT . '/storage/private_docs/distributors';
    if (!is_dir($privateDir) && !mkdir($privateDir, 0750, true) && !is_dir($privateDir)) {
        throw new RuntimeException('Unable to initialize private KYC storage directory.');
    }
    if (!is_file($privateDir . '/.htaccess')) {
        file_put_contents($privateDir . '/.htaccess', "Require all denied\nDeny from all\n", LOCK_EX);
    }
    if (!is_file($privateDir . '/.gitignore')) {
        file_put_contents($privateDir . '/.gitignore', "*\n", LOCK_EX);
    }
    return $privateDir;
}

/**
 * Store Distributor Aadhaar KYC upload and Bank/UPI payout details securely in storage/private_docs/distributors/.
 * Also updates optional columns on distributors table if Team G adds them later.
 */
function dist_store_kyc_record(PDO $pdo, int $distId, array $kycData, ?array $aadhaarFile, SchemaAdapter $schema): void
{
    $privateDir = dist_kyc_private_dir();

    $docRelPath = null;
    if ($aadhaarFile !== null && isset($aadhaarFile['tmp_name'], $aadhaarFile['error']) && (int) $aadhaarFile['error'] === UPLOAD_ERR_OK) {
        $tmpPath = (string) $aadhaarFile['tmp_name'];
        $ext = strtolower(pathinfo((string) ($aadhaarFile['name'] ?? ''), PATHINFO_EXTENSION));
        if (!is_file($tmpPath) || DistributorValidation::verifiedKycMime($ext, $tmpPath) === null) {
            throw new RuntimeException('Uploaded Aadhaar file is invalid or its contents do not match JPG, PNG, or PDF.');
        }
        $safeName = 'aadhaar_dist_' . $distId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = $privateDir . '/' . $safeName;
        $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $dest) : rename($tmpPath, $dest);
        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded Aadhaar document securely.');
        }
        @chmod($dest, 0640);
        $docRelPath = 'storage/private_docs/distributors/' . $safeName;
    }

    $aadhaarDigits = (string) ($kycData['aadhaar_number'] ?? '');
    $maskedAadhaar = strlen($aadhaarDigits) === 12
        ? ('XXXX-XXXX-' . substr($aadhaarDigits, -4))
        : '';

    $meta = [
        'distributor_id'      => $distId,
        'kyc_type'            => 'aadhaar_only',
        'pan_required'        => false,
        'aadhaar_masked'      => $maskedAadhaar,
        'aadhaar_doc_path'    => $docRelPath,
        'bank_account_name'   => $kycData['bank_account_name'] ?? null,
        'bank_account_masked' => !empty($kycData['bank_account_number'])
            ? ('XXXX' . substr((string) $kycData['bank_account_number'], -4))
            : null,
        'bank_ifsc'           => $kycData['bank_ifsc'] ?? null,
        'upi_id'              => $kycData['upi_id'] ?? null,
        'submitted_at'        => date('c'),
    ];
    $jsonPath = $privateDir . '/kyc_' . $distId . '.json';
    if (file_put_contents($jsonPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        throw new RuntimeException('Failed to persist Distributor KYC metadata.');
    }
    @chmod($jsonPath, 0640);

    $optionalMap = [
        'aadhaar_number'      => $aadhaarDigits !== '' ? $aadhaarDigits : null,
        'kyc_doc_path'        => $docRelPath,
        'bank_account_name'   => $kycData['bank_account_name'] ?? null,
        'bank_account_number' => $kycData['bank_account_number'] ?? null,
        'bank_ifsc'           => $kycData['bank_ifsc'] ?? null,
        'upi_id'              => $kycData['upi_id'] ?? null,
    ];
    $sets = [];
    $vals = [];
    foreach ($optionalMap as $col => $val) {
        if ($val !== null && $schema->hasColumn('distributors', $col)) {
            $sets[] = "{$col} = ?";
            $vals[] = $val;
        }
    }
    if ($sets) {
        $vals[] = $distId;
        $pdo->prepare('UPDATE distributors SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    }
}

/**
 * Read masked KYC & payout summary for the logged-in Distributor dashboard.
 */
function dist_read_kyc_summary(int $distId): ?array
{
    $file = DIST_PROJECT_ROOT . '/storage/private_docs/distributors/kyc_' . $distId . '.json';
    if (!is_file($file)) {
        return null;
    }
    $decoded = json_decode((string) @file_get_contents($file), true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Direct Authorised Vendor Registration by an approved Distributor.
 *
 * @return array{success: bool, id?: int, error?: string}
 */
function dist_register_vendor_by_distributor(
    PDO $pdo,
    int $distributorId,
    int $actorUserId,
    array $cleanData,
    SchemaAdapter $schema
): array {
    if (!$schema->hasTable('vendors')) {
        return ['success' => false, 'error' => 'Vendors table is not available yet.'];
    }

    if ($schema->hasColumn('vendors', 'approval_status')) {
        $activeVendorClause = "approval_status IN ('pending', 'approved')";
    } elseif ($schema->hasColumn('vendors', 'status')) {
        $activeVendorClause = "status <> 'rejected'";
    } else {
        $activeVendorClause = '1=1';
    }

    $dupStmt = $pdo->prepare("SELECT id FROM vendors WHERE contact_number = ? AND {$activeVendorClause} LIMIT 1");
    $dupStmt->execute([$cleanData['contact_number']]);
    if ($dupStmt->fetch()) {
        return ['success' => false, 'error' => 'A Vendor with this mobile number is already registered.'];
    }

    if ($schema->hasColumn('vendors', 'business_name')) {
        $bizStmt = $pdo->prepare("SELECT id FROM vendors WHERE LOWER(TRIM(business_name)) = LOWER(TRIM(?)) AND {$activeVendorClause} LIMIT 1");
        $bizStmt->execute([$cleanData['business_name']]);
        if ($bizStmt->fetch()) {
            return ['success' => false, 'error' => 'A Vendor with this business name is already registered.'];
        }
    }

    $cleanEmail = trim((string) ($cleanData['email'] ?? ''));
    if ($cleanEmail !== '' && $schema->hasColumn('vendors', 'email')) {
        $emailStmt = $pdo->prepare("SELECT id FROM vendors WHERE LOWER(email) = LOWER(?) AND {$activeVendorClause} LIMIT 1");
        $emailStmt->execute([$cleanEmail]);
        if ($emailStmt->fetch()) {
            return ['success' => false, 'error' => 'A Vendor with this email address is already registered.'];
        }
    }

    $userMode = $schema->userSchemaMode();
    if ($schema->hasTable('users') && $userMode !== 'none') {
        $uConds  = [];
        $uParams = [];
        if ($schema->hasColumn('users', 'mobile')) {
            $uConds[]  = 'mobile = ?';
            $uParams[] = $cleanData['contact_number'];
        }
        if ($cleanEmail !== '' && $schema->hasColumn('users', 'email')) {
            $uConds[]  = 'LOWER(email) = LOWER(?)';
            $uParams[] = $cleanEmail;
        }
        if ($uConds !== []) {
            $uStmt = $pdo->prepare('SELECT * FROM users WHERE ' . implode(' OR ', $uConds) . ' LIMIT 5');
            $uStmt->execute($uParams);
            foreach ($uStmt->fetchAll() as $uRow) {
                if ($userMode === 'admin_draft') {
                    if (strtolower((string) ($uRow['role'] ?? '')) !== 'vendor') {
                        return ['success' => false, 'error' => 'Mobile number or email already belongs to a non-vendor user account.'];
                    }
                } elseif ($userMode === 'rbac_tables') {
                    $rStmt = $pdo->prepare(
                        'SELECT LOWER(r.name) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?'
                    );
                    $rStmt->execute([(int) $uRow['id']]);
                    $roles = $rStmt->fetchAll(PDO::FETCH_COLUMN);
                    if ($roles !== [] && !in_array('vendor', $roles, true)) {
                        return ['success' => false, 'error' => 'Mobile number or email already belongs to a non-vendor user account.'];
                    }
                }
            }
        }
    }

    $altNumber = trim((string) ($cleanData['alternate_number'] ?? ''));
    $cols = [
        'business_name', 'contact_person', 'contact_number', 'address', 'pincode',
    ];
    $vals = [
        $cleanData['business_name'],
        $cleanData['contact_person'],
        $cleanData['contact_number'],
        $cleanData['address'],
        $cleanData['pincode'],
    ];

    if ($schema->hasColumn('vendors', 'distributor_id')) {
        $cols[] = 'distributor_id';
        $vals[] = $distributorId;
    }
    if ($schema->hasColumn('vendors', 'business_category')) {
        $cols[] = 'business_category';
        $vals[] = $cleanData['business_category'] !== '' ? $cleanData['business_category'] : null;
    }
    if ($schema->hasColumn('vendors', 'alternate_number')) {
        $cols[] = 'alternate_number';
        $vals[] = $altNumber !== '' ? $altNumber : null;
    } elseif ($schema->hasColumn('vendors', 'alt_contact')) {
        $cols[] = 'alt_contact';
        $vals[] = $altNumber !== '' ? $altNumber : null;
    }
    if ($schema->hasColumn('vendors', 'email')) {
        $cols[] = 'email';
        $vals[] = $cleanEmail !== '' ? $cleanEmail : null;
    }
    if ($schema->hasColumn('vendors', 'vendor_code')) {
        $cols[] = 'vendor_code';
        $vals[] = 'PEND-' . strtoupper(bin2hex(random_bytes(5)));
    }
    if ($schema->hasColumn('vendors', 'approval_status')) {
        $cols[] = 'approval_status';
        $vals[] = 'pending';
    } elseif ($schema->hasColumn('vendors', 'status')) {
        $cols[] = 'status';
        $vals[] = 'pending';
    }
    if ($schema->hasColumn('vendors', 'activation_status')) {
        $cols[] = 'activation_status';
        $vals[] = 'inactive';
    }

    $sql = 'INSERT INTO vendors (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $pdo->prepare($sql)->execute($vals);
    $vendorId = (int) $pdo->lastInsertId();

    dist_audit(
        $pdo,
        'distributor_registered_vendor',
        'vendors',
        $vendorId,
        "Registered by Distributor ID={$distributorId}; Business={$cleanData['business_name']}",
        $actorUserId
    );

    $adminEmail = dist_resolve_admin_email($pdo, $schema);
    $fallbackSub = 'New Vendor Application Submitted by Distributor #' . $distributorId;
    $fallbackBody = "A Distributor has submitted a new Authorised Vendor application for approval.\n"
        . "Vendor ID: #{$vendorId}\n"
        . "Distributor ID: #{$distributorId}\n"
        . "Business: {$cleanData['business_name']}\n"
        . "Contact Person: {$cleanData['contact_person']}\n"
        . "Mobile: {$cleanData['contact_number']}\n"
        . 'Email: ' . ($cleanEmail !== '' ? $cleanEmail : 'N/A') . "\n"
        . "Pincode: {$cleanData['pincode']}\n"
        . 'Please review and approve or reject in the Admin Dashboard.';
    dist_send_templated_notification(
        $pdo,
        $schema,
        $adminEmail,
        'vendor_application',
        [
            'business_name'  => $cleanData['business_name'],
            'contact_person' => $cleanData['contact_person'],
            'contact_number' => $cleanData['contact_number'],
            'pincode'        => $cleanData['pincode'],
        ],
        $fallbackSub,
        $fallbackBody,
        $actorUserId > 0 ? $actorUserId : null
    );

    if (function_exists('notifications_safe_notify_admins')) {
        notifications_safe_notify_admins(
            $pdo,
            'New Vendor Application (via Distributor)',
            sprintf('%s (%s) submitted by Distributor #%d for Admin approval (#%d).', $cleanData['business_name'], $cleanData['pincode'], $distributorId, $vendorId),
            'approval',
            'vendor_application:' . $vendorId
        );
    }

    return ['success' => true, 'id' => $vendorId];
}
