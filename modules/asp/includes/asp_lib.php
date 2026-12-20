<?php
/**
 * ASP Domain Logic & Queries (Team C)
 *
 * Covers:
 *   - Active categories & subcategories lookup
 *   - Public application validation & submission (pending status)
 *   - Admin review workflow (approve/reject/suspend/reactivate + unique ASP code)
 *   - Public search & provider details (strictly approved/active + privacy-safe columns)
 */
declare(strict_types=1);

const ASP_ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'suspended'];

const ASP_TRANSITIONS = [
    'approve'    => [['pending', 'rejected'], 'approved'],
    'reject'     => [['pending'], 'rejected'],
    'suspend'    => [['approved'], 'suspended'],
    'reactivate' => [['suspended'], 'approved'],
];

function asp_status_sql(string $alias = 'sp'): string
{
    return "CASE WHEN {$alias}.approval_status = 'approved' AND {$alias}.activation_status <> 'active'
                 THEN 'suspended' ELSE {$alias}.approval_status END";
}

function asp_provider_status(array $provider): string
{
    if (($provider['approval_status'] ?? '') === 'approved'
        && ($provider['activation_status'] ?? '') !== 'active') {
        return 'suspended';
    }
    return (string) ($provider['approval_status'] ?? 'pending');
}

/**
 * Fetches categories for dropdowns/filters.
 */
function asp_get_categories(PDO $pdo, bool $activeOnly = true): array
{
    $sql = "SELECT c.id, c.name,
                   CASE WHEN LOWER(parent.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
                   c.sort_order, c.is_active
            FROM business_categories c
            JOIN business_categories parent ON parent.id = c.parent_id
            WHERE parent.parent_id IS NULL
              AND LOWER(parent.name) IN ('healthcare', 'general business')"
         . ($activeOnly ? ' AND c.is_active = 1 AND parent.is_active = 1' : '')
         . ' ORDER BY cat_group ASC, c.sort_order ASC, c.name ASC';
    return $pdo->query($sql)->fetchAll();
}

function asp_category_group_parent_id(PDO $pdo, string $group): int
{
    $parentName = $group === 'healthcare' ? 'Healthcare' : 'General Business';
    $stmt = $pdo->prepare(
        'SELECT id FROM business_categories
         WHERE parent_id IS NULL AND LOWER(name) = LOWER(?) AND is_active = 1 LIMIT 1'
    );
    $stmt->execute([$parentName]);
    $id = (int) $stmt->fetchColumn();
    if ($id <= 0) {
        throw new RuntimeException("The active {$parentName} parent category is missing. Run Team G's database seed first.");
    }
    return $id;
}

/**
 * Fetches subcategories grouped by category_id.
 */
function asp_get_subcategories_grouped(PDO $pdo, bool $activeOnly = true): array
{
    $sql = "SELECT sub.id, sub.parent_id AS category_id, sub.name, sub.sort_order, sub.is_active
            FROM business_categories sub
            JOIN business_categories category ON category.id = sub.parent_id
            JOIN business_categories parent ON parent.id = category.parent_id
            WHERE parent.parent_id IS NULL
              AND LOWER(parent.name) IN ('healthcare', 'general business')"
         . ($activeOnly ? ' AND sub.is_active = 1 AND category.is_active = 1 AND parent.is_active = 1' : '')
         . ' ORDER BY sub.sort_order ASC, sub.name ASC';
    $grouped = [];
    foreach ($pdo->query($sql) as $row) {
        $grouped[(int) $row['category_id']][] = $row;
    }
    return $grouped;
}

/**
 * Validates the public ASP business application form.
 * Returns [cleanData, errors].
 */
function asp_validate_application(PDO $pdo, array $input): array
{
    $clean = [
        'business_name'  => trim((string) ($input['business_name'] ?? '')),
        'category_id'    => (int) ($input['category_id'] ?? 0),
        'subcategory_id' => (int) ($input['subcategory_id'] ?? 0),
        'contact_person' => trim((string) ($input['contact_person'] ?? '')),
        'contact_number' => preg_replace('/\D/', '', (string) ($input['contact_number'] ?? '')),
        'alt_contact'    => preg_replace('/\D/', '', (string) ($input['alt_contact'] ?? '')),
        'address'        => trim((string) ($input['address'] ?? '')),
        'city'           => trim((string) ($input['city'] ?? '')),
        'district'       => trim((string) ($input['district'] ?? '')),
        'pincode'        => preg_replace('/\D/', '', (string) ($input['pincode'] ?? '')),
        'email'          => trim((string) ($input['email'] ?? '')),
    ];

    $errors = [];

    if ($clean['business_name'] === '' || mb_strlen($clean['business_name']) > 150) {
        $errors['business_name'] = 'Enter a valid business name (up to 150 characters).';
    }

    if ($clean['category_id'] <= 0) {
        $errors['category_id'] = 'Select a business category.';
    } else {
        $catStmt = $pdo->prepare(
            "SELECT c.id
             FROM business_categories c
             JOIN business_categories parent ON parent.id = c.parent_id
             WHERE c.id = ? AND c.is_active = 1 AND parent.is_active = 1
               AND parent.parent_id IS NULL
               AND LOWER(parent.name) IN ('healthcare', 'general business')"
        );
        $catStmt->execute([$clean['category_id']]);
        if (!$catStmt->fetchColumn()) {
            $errors['category_id'] = 'Selected category is invalid or inactive.';
        }
    }

    if ($clean['subcategory_id'] > 0) {
        $subStmt = $pdo->prepare(
            'SELECT id FROM business_categories WHERE id = ? AND parent_id = ? AND is_active = 1'
        );
        $subStmt->execute([$clean['subcategory_id'], $clean['category_id']]);
        if (!$subStmt->fetchColumn()) {
            $errors['subcategory_id'] = 'Selected subcategory does not match the chosen category.';
        }
    } else {
        $clean['subcategory_id'] = null;
    }

    if ($clean['contact_person'] === '' || mb_strlen($clean['contact_person']) > 120) {
        $errors['contact_person'] = 'Enter the contact person name (up to 120 characters).';
    }

    if (!preg_match('/^[6-9]\d{9}$/', $clean['contact_number'])) {
        $errors['contact_number'] = 'Enter a valid 10-digit primary mobile number.';
    }

    if ($clean['alt_contact'] !== '') {
        if (!preg_match('/^\d{10}$/', $clean['alt_contact'])) {
            $errors['alt_contact'] = 'Alternate phone must be a 10-digit number.';
        } elseif ($clean['alt_contact'] === $clean['contact_number']) {
            $errors['alt_contact'] = 'Alternate phone must be different from the primary phone.';
        }
    } else {
        $clean['alt_contact'] = null;
    }

    if ($clean['address'] === '' || mb_strlen($clean['address']) > 400) {
        $errors['address'] = 'Enter the complete business address (up to 400 characters).';
    }

    foreach (['city', 'district'] as $locationField) {
        if (mb_strlen($clean[$locationField]) > 100) {
            $errors[$locationField] = ucfirst($locationField) . ' must be 100 characters or fewer.';
        }
    }

    if (!preg_match('/^[1-9]\d{5}$/', $clean['pincode'])) {
        $errors['pincode'] = 'Enter a valid 6-digit pincode.';
    }

    if ($clean['email'] === '' || mb_strlen($clean['email']) > 150 || !filter_var($clean['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid business email address.';
    }

    return [$clean, $errors];
}

/**
 * Checks for an existing active/pending application with the same phone or same business+pincode.
 */
function asp_find_existing_application(PDO $pdo, string $businessName, string $pincode, string $contactNumber): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, business_name, approval_status,
                CASE WHEN approval_status = 'approved' AND activation_status <> 'active'
                     THEN 'suspended' ELSE approval_status END AS status
         FROM service_providers
         WHERE approval_status IN ('pending', 'approved')
           AND (contact_number = ? OR (LOWER(business_name) = LOWER(?) AND pincode = ?))
         LIMIT 1"
    );
    $stmt->execute([$contactNumber, $businessName, $pincode]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Inserts a new ASP application in pending state and returns its new ID.
 */
function asp_create_application(PDO $pdo, array $data): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO service_providers (
            business_name, category_id, subcategory_id,
            contact_person, contact_number, alternate_number, email,
            address, city, district, pincode,
            approval_status, activation_status
         ) VALUES (
            ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            'pending', 'inactive'
         )"
    );
    $stmt->execute([
        $data['business_name'],
        $data['category_id'],
        $data['subcategory_id'],
        $data['contact_person'],
        $data['contact_number'],
        $data['alt_contact'],
        $data['email'],
        $data['address'],
        $data['city'] !== '' ? $data['city'] : null,
        $data['district'] !== '' ? $data['district'] : null,
        $data['pincode'],
    ]);
    $newId = (int) $pdo->lastInsertId();
    if (function_exists('notifications_safe_notify_admins')) {
        notifications_safe_notify_admins(
            $pdo,
            'New ASP Application',
            sprintf('%s (%s) applied as Authorised Service Provider (#%d).', $data['business_name'], $data['pincode'], $newId),
            'approval',
            'asp_application:' . $newId
        );
    }
    return $newId;
}

/**
 * Generates a unique ASP code (e.g. ASP0001), verifying uniqueness in DB.
 */
function asp_generate_unique_code(PDO $pdo, int $providerId): string
{
    $candidate = 'ASP' . str_pad((string) $providerId, 4, '0', STR_PAD_LEFT);
    $check = $pdo->prepare('SELECT id FROM service_providers WHERE asp_code = ? AND id <> ?');
    $check->execute([$candidate, $providerId]);
    if (!$check->fetchColumn()) {
        return $candidate;
    }

    for ($attempt = 1; $attempt <= 50; $attempt++) {
        $fallback = 'ASP' . str_pad((string) $providerId, 4, '0', STR_PAD_LEFT) . '-' . $attempt;
        $check->execute([$fallback, $providerId]);
        if (!$check->fetchColumn()) {
            return $fallback;
        }
    }

    return 'ASP' . strtoupper(bin2hex(random_bytes(4)));
}

/**
 * Applies an admin status transition (approve / reject / suspend / reactivate)
 * inside a row-locked transaction and records an audit entry.
 */
function asp_apply_review_action(PDO $pdo, int $adminId, int $providerId, string $action, string $note = ''): array
{
    if (!isset(ASP_TRANSITIONS[$action])) {
        throw new RuntimeException('Unsupported review action.');
    }

    [$allowedFrom, $targetStatus] = ASP_TRANSITIONS[$action];
    $cleanNote = mb_substr(trim($note), 0, 500);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM service_providers WHERE id = ? FOR UPDATE');
        $stmt->execute([$providerId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('ASP application not found.');
        }

        $currentStatus = asp_provider_status($row);
        if (!in_array($currentStatus, $allowedFrom, true)) {
            throw new RuntimeException(
                sprintf('Cannot %s an application whose current status is %s.', $action, $currentStatus)
            );
        }

        if ($action === 'reject' && $cleanNote === '') {
            throw new RuntimeException('Please enter a brief rejection reason.');
        }

        if ($targetStatus === 'approved') {
            $missing = [];
            if (trim((string) $row['business_name']) === '')  $missing[] = 'business name';
            if (empty($row['category_id']))                   $missing[] = 'category';
            if (trim((string) $row['contact_person']) === '') $missing[] = 'contact person';
            if (!preg_match('/^[6-9]\d{9}$/', (string) $row['contact_number'])) $missing[] = 'primary phone';
            if (trim((string) $row['address']) === '')        $missing[] = 'address';
            if (!preg_match('/^[1-9]\d{5}$/', (string) $row['pincode'])) $missing[] = 'pincode';
            if ($missing) {
                throw new RuntimeException('Cannot approve: missing ' . implode(', ', $missing) . '.');
            }
        }

        $sets = [];
        $vals = [];
        $aspCode = $row['asp_code'];
        $linkedUserId = !empty($row['user_id']) ? (int) $row['user_id'] : null;
        $activationToken = null;

        if ($action === 'approve') {
            if (!$aspCode) {
                $aspCode = asp_generate_unique_code($pdo, $providerId);
                $sets[] = 'asp_code = ?';
                $vals[] = $aspCode;
            }
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($linkedUserId === null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $uStmt = $pdo->prepare('SELECT id, status FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1 FOR UPDATE');
                $uStmt->execute([$email]);
                $existingUserRow = $uStmt->fetch();
                if ($existingUserRow) {
                    $candidateUid = (int) $existingUserRow['id'];
                    if (in_array((string) $existingUserRow['status'], ['blocked', 'rejected'], true)) {
                        throw new RuntimeException('Cannot approve: the matching user account is blocked or rejected.');
                    }
                    $otherAsp = $pdo->prepare('SELECT id FROM service_providers WHERE user_id = ? AND id <> ? LIMIT 1');
                    $otherAsp->execute([$candidateUid, $providerId]);
                    if ($otherAsp->fetchColumn() !== false) {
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
                        ->execute([$email, $row['contact_number'] ?: null, $pwHash]);
                    $linkedUserId = (int) $pdo->lastInsertId();
                    if (function_exists('create_password_reset_token')) {
                        $activationToken = create_password_reset_token($pdo, $linkedUserId, 48 * 3600, 'activation');
                    }
                }
                $rStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'asp' LIMIT 1");
                $rStmt->execute();
                if ($aspRoleId = $rStmt->fetchColumn()) {
                    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')
                        ->execute([$linkedUserId, (int) $aspRoleId]);
                }
                $sets[] = 'user_id = ?';
                $vals[] = $linkedUserId;
            } elseif ($linkedUserId !== null) {
                $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ? AND status IN ('pending','inactive')")->execute([$linkedUserId]);
            }
            $sets[] = "approval_status = 'approved'";
            $sets[] = "activation_status = 'active'";
            $sets[] = 'is_published = 1';
            $sets[] = 'approved_at = NOW()';
            $sets[] = 'approved_by = ?';
            $vals[] = $adminId > 0 ? $adminId : null;
            $sets[] = 'rejection_reason = NULL';
        } elseif ($action === 'reject') {
            $sets[] = "approval_status = 'rejected'";
            $sets[] = "activation_status = 'inactive'";
            $sets[] = 'is_published = 0';
            $sets[] = 'rejection_reason = ?';
            $vals[] = $cleanNote;
            if ($linkedUserId !== null) {
                $hasOtherRole = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1");
                $hasOtherRole->execute([$linkedUserId]);
                if ($hasOtherRole->fetchColumn() === false) {
                    $pdo->prepare("UPDATE users SET status = 'rejected' WHERE id = ?")->execute([$linkedUserId]);
                    if (function_exists('revoke_all_user_login_instances')) {
                        revoke_all_user_login_instances($linkedUserId, null, $pdo);
                    }
                }
            }
        } elseif ($action === 'reactivate') {
            $sets[] = "approval_status = 'approved'";
            $sets[] = "activation_status = 'active'";
            $sets[] = 'is_published = 1';
            if ($linkedUserId !== null) {
                $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$linkedUserId]);
            }
        } elseif ($action === 'suspend') {
            $sets[] = "activation_status = 'blocked'";
            $sets[] = 'is_published = 0';
            if ($linkedUserId !== null) {
                $hasOtherRole = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name <> 'asp' LIMIT 1");
                $hasOtherRole->execute([$linkedUserId]);
                if ($hasOtherRole->fetchColumn() === false) {
                    $pdo->prepare("UPDATE users SET status = 'blocked' WHERE id = ?")->execute([$linkedUserId]);
                    if (function_exists('revoke_all_user_login_instances')) {
                        revoke_all_user_login_instances($linkedUserId, null, $pdo);
                    }
                }
            }
        }

        $vals[] = $providerId;
        $pdo->prepare('UPDATE service_providers SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($vals);

        asp_audit(
            $pdo,
            "asp_{$action}",
            'service_providers',
            $providerId,
            trim("{$row['business_name']}. " . ($aspCode ? "ASP Code: {$aspCode}. " : '') . "Status {$currentStatus} -> {$targetStatus}. {$cleanNote}")
        );

        $pdo->commit();

        if ($linkedUserId !== null && function_exists('notifications_safe_notify')) {
            $notifTitle = match ($action) {
                'approve'    => 'ASP Application Approved',
                'reject'     => 'ASP Application Rejected',
                'suspend'    => 'ASP Account Suspended',
                'reactivate' => 'ASP Account Reactivated',
                default      => 'ASP Status Updated',
            };
            notifications_safe_notify(
                $pdo,
                $linkedUserId,
                $notifTitle,
                sprintf('%s is now %s.%s', $row['business_name'], $targetStatus, $aspCode ? " ASP Code: {$aspCode}." : ''),
                'approval',
                "asp_status:{$providerId}:{$action}:{$targetStatus}"
            );
        }
        $aspMailer = __DIR__ . '/mailer.php';
        if (is_file($aspMailer)) {
            require_once $aspMailer;
            if (function_exists('asp_notify_applicant_status_update')) {
                asp_notify_applicant_status_update($pdo, $row, $targetStatus, $aspCode, $cleanNote !== '' ? $cleanNote : null, $linkedUserId, $activationToken);
            }
        }

        return [
            'business_name' => $row['business_name'],
            'status'        => $targetStatus,
            'asp_code'      => $aspCode,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * SQL WHERE condition enforcing active Team G categories on public ASP rows.
 */
function asp_public_category_visibility_sql(): string
{
    return "(bc.id IS NULL OR (bc.is_active = 1 AND bc_parent.id IS NOT NULL
                 AND bc_parent.parent_id IS NULL AND bc_parent.is_active = 1
                 AND LOWER(bc_parent.name) IN ('healthcare', 'general business')))
            AND (bsc.id IS NULL OR bsc.is_active = 1)
            ";
}

/**
 * Searches public approved & active providers by pincode, business name, and category.
 * Strictly excludes private contact details, admin notes, and verification documents.
 */
function asp_search_public_providers(PDO $pdo, array $filters, int $limit, int $offset): array
{
    $where = [asp_public_category_visibility_sql()];
    $params = [];

    $pincode = preg_replace('/\D/', '', (string) ($filters['pincode'] ?? ''));
    $q       = trim((string) ($filters['q'] ?? ''));
    $catId   = (int) ($filters['category'] ?? 0);
    $subId   = (int) ($filters['subcategory'] ?? 0);
    $group   = in_array(($filters['group'] ?? ''), ['healthcare', 'general'], true) ? $filters['group'] : '';
    $area = mb_substr(trim((string) ($filters['area'] ?? '')), 0, 100);
    $sort = in_array(($filters['sort'] ?? ''), ['az', 'za', 'recent'], true) ? $filters['sort'] : 'recent';

    if ($group !== '') {
        $where[] = 'LOWER(bc_parent.name) = ?';
        $params[] = $group === 'healthcare' ? 'healthcare' : 'general business';
    }

    if ($pincode !== '') {
        $where[] = 'pp.pincode LIKE ?';
        $params[] = $pincode . '%';
    }
    if ($q !== '') {
        $where[] = 'pp.business_name LIKE ?';
        $params[] = '%' . $q . '%';
    }
    if ($catId > 0) {
        $where[] = 'pp.category_id = ?';
        $params[] = $catId;
    }
    if ($subId > 0) {
        $where[] = 'pp.subcategory_id = ? AND bsc.is_active = 1';
        $params[] = $subId;
    }
    if ($area !== '') {
        $where[] = '(pp.city LIKE ? OR pp.district LIKE ? OR pp.address LIKE ?)';
        array_push($params, '%' . $area . '%', '%' . $area . '%', '%' . $area . '%');
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM public_partners pp
         LEFT JOIN business_categories bc ON bc.id = pp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = pp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE {$whereSql}"
    );
    $cntStmt->execute($params);
    $total = (int) $cntStmt->fetchColumn();

    // Privacy-safe projection: private applicant phones, email, and admin data stay hidden.
    $orderBy = match ($sort) {
        'az' => 'pp.business_name ASC, pp.id ASC',
        'za' => 'pp.business_name DESC, pp.id DESC',
        default => 'sp.created_at DESC, pp.id DESC',
    };
    $listStmt = $pdo->prepare(
        "SELECT pp.id, pp.asp_code, pp.business_name,
                bc.name AS category_name,
                CASE WHEN LOWER(bc_parent.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
                bsc.name AS subcategory_name,
                pp.address, pp.city, pp.district, pp.pincode
         FROM public_partners pp
         JOIN service_providers sp ON sp.id = pp.id
         LEFT JOIN business_categories bc ON bc.id = pp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = pp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE {$whereSql}
         ORDER BY {$orderBy}
         LIMIT ? OFFSET ?"
    );
    $listParams = $params;
    foreach ($listParams as $i => $val) {
        $listStmt->bindValue($i + 1, $val);
    }
    $listStmt->bindValue(count($listParams) + 1, $limit, PDO::PARAM_INT);
    $listStmt->bindValue(count($listParams) + 2, $offset, PDO::PARAM_INT);
    $listStmt->execute();

    return [
        'total' => $total,
        'rows'  => $listStmt->fetchAll(),
    ];
}

/**
 * Fetches one approved & active provider for the public details page.
 * Strictly excludes private contact details, admin notes, and verification documents.
 */
function asp_get_public_provider(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }

    $categoryVisibility = asp_public_category_visibility_sql();
    $stmt = $pdo->prepare(
        "SELECT pp.id, pp.asp_code, pp.business_name,
                bc.name AS category_name,
                CASE WHEN LOWER(bc_parent.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
                bsc.name AS subcategory_name,
                pp.address, pp.city, pp.district, pp.pincode,
                pp.approved_at
         FROM public_partners pp
         LEFT JOIN business_categories bc ON bc.id = pp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = pp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE pp.id = ? AND {$categoryVisibility}
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}
