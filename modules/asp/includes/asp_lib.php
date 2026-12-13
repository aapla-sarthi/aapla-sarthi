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

const ASP_ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'suspended', 'cancelled'];

const ASP_TRANSITIONS = [
    'approve'    => [['pending', 'rejected'], 'approved'],
    'reject'     => [['pending'], 'rejected'],
    'suspend'    => [['approved'], 'suspended'],
    'reactivate' => [['suspended', 'cancelled'], 'approved'],
];

/**
 * Fetches categories for dropdowns/filters.
 */
function asp_get_categories(PDO $pdo, bool $activeOnly = true): array
{
    $sql = 'SELECT id, name, cat_group, sort_order, is_active
            FROM business_categories'
         . ($activeOnly ? ' WHERE is_active = 1' : '')
         . ' ORDER BY cat_group ASC, sort_order ASC, name ASC';
    return $pdo->query($sql)->fetchAll();
}

/**
 * Fetches subcategories grouped by category_id.
 */
function asp_get_subcategories_grouped(PDO $pdo, bool $activeOnly = true): array
{
    $sql = 'SELECT id, category_id, name, sort_order, is_active
            FROM business_subcategories'
         . ($activeOnly ? ' WHERE is_active = 1' : '')
         . ' ORDER BY sort_order ASC, name ASC';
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
        $catStmt = $pdo->prepare('SELECT id FROM business_categories WHERE id = ? AND is_active = 1');
        $catStmt->execute([$clean['category_id']]);
        if (!$catStmt->fetchColumn()) {
            $errors['category_id'] = 'Selected category is invalid or inactive.';
        }
    }

    if ($clean['subcategory_id'] > 0) {
        $subStmt = $pdo->prepare(
            'SELECT id FROM business_subcategories WHERE id = ? AND category_id = ? AND is_active = 1'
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
        "SELECT id, business_name, status
         FROM service_providers
         WHERE status IN ('pending', 'approved')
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
            contact_person, contact_number, alt_contact, email,
            address, pincode,
            status, is_published, source
         ) VALUES (
            ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?,
            'pending', 0, 'application'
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

        if (!in_array($row['status'], $allowedFrom, true)) {
            throw new RuntimeException(
                sprintf('Cannot %s an application whose current status is %s.', $action, $row['status'])
            );
        }

        if ($action === 'reject' && $cleanNote === '') {
            throw new RuntimeException('Please enter a brief rejection reason in the admin note.');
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

        $sets = ['status = ?'];
        $vals = [$targetStatus];
        $aspCode = $row['asp_code'];

        if ($action === 'approve') {
            if (!$aspCode) {
                $aspCode = asp_generate_unique_code($pdo, $providerId);
                $sets[] = 'asp_code = ?';
                $vals[] = $aspCode;
            }
            $sets[] = 'is_published = 1';
            $sets[] = 'approved_at = NOW()';
            $sets[] = 'approved_by = ?';
            $vals[] = $adminId > 0 ? $adminId : null;
        } elseif ($action === 'reactivate') {
            $sets[] = 'is_published = 1';
        } elseif (in_array($action, ['reject', 'suspend'], true)) {
            $sets[] = 'is_published = 0';
        }

        if ($cleanNote !== '') {
            $sets[] = 'admin_note = ?';
            $vals[] = $cleanNote;
        }

        $vals[] = $providerId;
        $pdo->prepare('UPDATE service_providers SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($vals);

        asp_audit(
            $pdo,
            "asp_{$action}",
            'service_providers',
            $providerId,
            trim("{$row['business_name']}. " . ($aspCode ? "ASP Code: {$aspCode}. " : '') . "Status {$row['status']} -> {$targetStatus}. {$cleanNote}")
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
    return "sp.status = 'approved'
            AND sp.is_published = 1
            AND (sp.tieup_start IS NULL OR sp.tieup_start <= CURDATE())
            AND (sp.tieup_end   IS NULL OR sp.tieup_end   >= CURDATE())
            AND (bc.id IS NULL OR bc.is_active = 1)";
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
        $where[] = 'sp.subcategory_id = ?';
        $params[] = $subId;
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         WHERE {$whereSql}"
    );
    $cntStmt->execute($params);
    $total = (int) $cntStmt->fetchColumn();

    // Privacy-safe projection: NO contact_person, contact_number, alt_contact, email, admin_note, or docs.
    $listStmt = $pdo->prepare(
        "SELECT sp.id, sp.asp_code, sp.business_name,
                bc.name AS category_name, bc.cat_group,
                bsc.name AS subcategory_name,
                sp.address, sp.city, sp.district, sp.pincode
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
         WHERE {$whereSql}
         ORDER BY COALESCE(sp.approved_at, sp.created_at) DESC, sp.id DESC
         LIMIT ? OFFSET ?"
    );
    foreach ($params as $i => $val) {
        $listStmt->bindValue($i + 1, $val);
    }
    $listStmt->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
    $listStmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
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
                bc.name AS category_name, bc.cat_group,
                bsc.name AS subcategory_name,
                sp.address, sp.city, sp.district, sp.pincode,
                sp.approved_at
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
         WHERE sp.id = ? AND {$visibility}
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}
