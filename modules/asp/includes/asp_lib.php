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
            address, pincode,
            approval_status, activation_status
         ) VALUES (
            ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?,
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
        $data['pincode'],
    ]);
    return (int) $pdo->lastInsertId();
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

        if ($action === 'approve') {
            if (!$aspCode) {
                $aspCode = asp_generate_unique_code($pdo, $providerId);
                $sets[] = 'asp_code = ?';
                $vals[] = $aspCode;
            }
            $sets[] = "approval_status = 'approved'";
            $sets[] = "activation_status = 'active'";
            $sets[] = 'approved_at = NOW()';
            $sets[] = 'approved_by = ?';
            $vals[] = $adminId > 0 ? $adminId : null;
            $sets[] = 'rejection_reason = NULL';
        } elseif ($action === 'reject') {
            $sets[] = "approval_status = 'rejected'";
            $sets[] = "activation_status = 'inactive'";
            $sets[] = 'rejection_reason = ?';
            $vals[] = $cleanNote;
        } elseif ($action === 'reactivate') {
            $sets[] = "approval_status = 'approved'";
            $sets[] = "activation_status = 'active'";
        } elseif ($action === 'suspend') {
            $sets[] = "activation_status = 'blocked'";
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
 * SQL WHERE condition enforcing that ONLY approved & currently active providers
 * are visible in public search and details pages.
 */
function asp_public_visibility_sql(): string
{
    return "sp.approval_status = 'approved'
            AND sp.activation_status = 'active'
            AND (bc.id IS NULL OR (bc.is_active = 1 AND bc_parent.id IS NOT NULL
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
    $where = [asp_public_visibility_sql()];
    $params = [];

    $pincode = preg_replace('/\D/', '', (string) ($filters['pincode'] ?? ''));
    $q       = trim((string) ($filters['q'] ?? ''));
    $catId   = (int) ($filters['category'] ?? 0);
    $subId   = (int) ($filters['subcategory'] ?? 0);
    $group   = in_array(($filters['group'] ?? ''), ['healthcare', 'general'], true) ? $filters['group'] : '';
    $locality = trim((string) ($filters['locality'] ?? ''));
    $sort = in_array(($filters['sort'] ?? ''), ['nearest', 'farthest', 'az', 'za', 'recent'], true) ? $filters['sort'] : 'recent';
    $originLat = filter_var($filters['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $originLng = filter_var($filters['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    $hasOrigin = $originLat !== false && $originLng !== false && $originLat >= -90 && $originLat <= 90 && $originLng >= -180 && $originLng <= 180;
    $radius = in_array((string) ($filters['distance'] ?? ''), ['1', '3', '5', '10', '20'], true) ? (int) $filters['distance'] : 0;
    $openNow = ($filters['open_now'] ?? '') === '1';

    if ($group !== '') {
        $where[] = 'LOWER(bc_parent.name) = ?';
        $params[] = $group === 'healthcare' ? 'healthcare' : 'general business';
    }

    if ($pincode !== '') {
        $where[] = 'sp.pincode LIKE ?';
        $params[] = $pincode . '%';
    }
    if ($q !== '') {
        $where[] = 'sp.business_name LIKE ?';
        $params[] = '%' . $q . '%';
    }
    if ($catId > 0) {
        $where[] = 'sp.category_id = ?';
        $params[] = $catId;
    }
    if ($subId > 0) {
        $where[] = 'sp.subcategory_id = ? AND bsc.is_active = 1';
        $params[] = $subId;
    }
    if ($locality !== '') {
        $where[] = '(sp.locality LIKE ? OR sp.address LIKE ?)';
        array_push($params, '%' . $locality . '%', '%' . $locality . '%');
    }
    if ($hasOrigin) {
        $distanceSql = '(6371 * ACOS(LEAST(1, GREATEST(-1, COS(RADIANS(?)) * COS(RADIANS(sp.latitude)) * COS(RADIANS(sp.longitude) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(sp.latitude))))))';
        if ($radius > 0) {
            $where[] = 'sp.latitude IS NOT NULL AND sp.longitude IS NOT NULL AND ' . $distanceSql . ' <= ?';
            array_push($params, $originLat, $originLng, $originLat, $radius);
        }
    }
    if ($openNow) {
        $where[] = "sp.hours_verified = 1 AND sp.open_days IS NOT NULL AND sp.open_time IS NOT NULL AND sp.close_time IS NOT NULL AND FIND_IN_SET(ELT(DAYOFWEEK(CURDATE()), 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'), LOWER(sp.open_days)) > 0 AND ((sp.open_time <= sp.close_time AND CURTIME() BETWEEN sp.open_time AND sp.close_time) OR (sp.open_time > sp.close_time AND (CURTIME() >= sp.open_time OR CURTIME() <= sp.close_time)))";
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE {$whereSql}"
    );
    $cntStmt->execute($params);
    $total = (int) $cntStmt->fetchColumn();

    // Privacy-safe projection: NO contact_person, contact_number, alt_contact, email, admin_note, or docs.
    $selectDistance = $hasOrigin
        ? ', CASE WHEN sp.latitude IS NOT NULL AND sp.longitude IS NOT NULL THEN ' . $distanceSql . ' ELSE NULL END AS distance_km'
        : ', NULL AS distance_km';
    $orderBy = match ($sort) {
        'nearest' => 'distance_km IS NULL ASC, distance_km ASC, sp.business_name ASC',
        'farthest' => 'distance_km IS NULL ASC, distance_km DESC, sp.business_name ASC',
        'az' => 'sp.business_name ASC',
        'za' => 'sp.business_name DESC',
        default => 'sp.created_at DESC, sp.id DESC',
    };
    $listStmt = $pdo->prepare(
        "SELECT sp.id, sp.asp_code, sp.business_name,
                bc.name AS category_name,
                CASE WHEN LOWER(bc_parent.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
                bsc.name AS subcategory_name,
                sp.address, sp.locality, sp.pincode,
                CASE WHEN sp.public_contact_approved = 1 THEN sp.public_contact ELSE NULL END AS public_contact,
                sp.latitude, sp.longitude, sp.hours_verified, sp.open_days, sp.open_time, sp.close_time,
                CURRENT_DATE AS server_date, CURRENT_TIME AS server_time
                {$selectDistance}
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE {$whereSql}
         ORDER BY {$orderBy}
         LIMIT ? OFFSET ?"
    );
    $listParams = [];
    if ($hasOrigin) {
        array_push($listParams, $originLat, $originLng, $originLat);
    }
    array_push($listParams, ...$params);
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

    $visibility = asp_public_visibility_sql();
    $stmt = $pdo->prepare(
        "SELECT sp.id, sp.asp_code, sp.business_name,
                bc.name AS category_name,
                CASE WHEN LOWER(bc_parent.name) = 'healthcare' THEN 'healthcare' ELSE 'general' END AS cat_group,
                bsc.name AS subcategory_name,
                sp.address, sp.locality, sp.pincode,
                sp.approved_at
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
         LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id
         WHERE sp.id = ? AND {$visibility}
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}
