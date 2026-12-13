<?php
/**
 * Tie-up partner (Authorised Service Provider) rules shared by
 * partners.php, partner_edit.php and partner_action.php.
 */

const PARTNER_STATUSES = ['pending', 'approved', 'rejected', 'suspended', 'cancelled'];

// action => [allowed current statuses, new status]
const PARTNER_TRANSITIONS = [
    'approve'    => [['pending', 'rejected'], 'approved'],
    'reject'     => [['pending'], 'rejected'],
    'suspend'    => [['approved'], 'suspended'],
    'cancel'     => [['approved', 'suspended'], 'cancelled'],
    'reactivate' => [['suspended', 'cancelled'], 'approved'],
];

// Labels used in the audit trail when a partner is edited.
const PARTNER_FIELD_LABELS = [
    'business_name' => 'Business name', 'category_name' => 'Category', 'subcategory_name' => 'Subcategory',
    'contact_person' => 'Contact person', 'contact_number' => 'Contact number', 'alt_contact' => 'Alternate number',
    'email' => 'Email', 'address' => 'Address', 'city' => 'City', 'district' => 'District', 'pincode' => 'Pincode',
    'map_url' => 'Map link', 'logo_path' => 'Logo', 'discount_text' => 'Discount', 'discount_percent' => 'Discount %',
    'tieup_start' => 'Tie-up start', 'tieup_end' => 'Tie-up end', 'admin_note' => 'Admin note',
];

/** Category and subcategory names, so the audit trail shows names instead of IDs. */
function category_names(PDO $pdo, $catId, $subId): array
{
    $get = function (string $table, $id) use ($pdo): string {
        if (!$id) {
            return '';
        }
        $s = $pdo->prepare("SELECT name FROM {$table} WHERE id = ?");
        $s->execute([(int) $id]);
        return (string) $s->fetchColumn();
    };
    return [
        'category_name'    => $get('business_categories', $catId),
        'subcategory_name' => $get('business_subcategories', $subId),
    ];
}

/**
 * Existing partners that look like the same business: same contact
 * number, or same name at the same pincode (name match ignores case).
 */
function find_duplicate_partners(PDO $pdo, int $excludeId, string $name, string $pincode, string $contact): array
{
    $s = $pdo->prepare(
        'SELECT id, asp_code, business_name, city, pincode, contact_number, status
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
 * using the same rules as the public_partners SQL view.
 * Returns [badgeKey, label, reason].
 */
function partner_visibility(array $p): array
{
    $today = date('Y-m-d');
    if ($p['status'] !== 'approved') {
        return ['hidden', 'Hidden', 'Status is ' . $p['status']];
    }
    if (!(int) $p['is_published']) {
        return ['hidden', 'Hidden', 'Unpublished by admin'];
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

/**
 * Validates and stores an uploaded logo. Returns the relative path
 * (from the project root) or throws RuntimeException with a user message.
 */
function store_partner_logo(array $file): string
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Logo upload failed. Please try again.');
    }
    if ($file['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException('Logo must be 2 MB or smaller.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException('Logo must be a JPG, PNG or WEBP image.');
    }
    $relDir = 'assets/uploads/partners';
    $absDir = PROJECT_ROOT . '/' . $relDir;
    if (!is_dir($absDir) && !mkdir($absDir, 0755, true)) {
        throw new RuntimeException('Could not create the upload folder.');
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "{$absDir}/{$name}")) {
        throw new RuntimeException('Could not save the logo.');
    }
    return "{$relDir}/{$name}";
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

        if ($publishToggle) {
            $pub = $action === 'publish' ? 1 : 0;
            if ($pub && $p['status'] !== 'approved') {
                throw new RuntimeException('Approve the partner before publishing it.');
            }
            if ($pub && ($missing = partner_missing_fields($p))) {
                throw new RuntimeException('Cannot publish. Missing: ' . implode(', ', $missing) . '.');
            }
            $pdo->prepare('UPDATE service_providers SET is_published = ? WHERE id = ?')->execute([$pub, $id]);
            admin_audit($pdo, "{$action}_partner", 'service_providers', $id, $p['business_name']);
            $pdo->commit();
            return $p['business_name'] . ($pub ? ' is published.' : ' is hidden from the website.');
        }

        [$from, $to] = PARTNER_TRANSITIONS[$action];
        if (!in_array($p['status'], $from, true)) {
            throw new RuntimeException("Cannot {$action}: partner is already {$p['status']}.");
        }
        if ($to === 'approved' && ($missing = partner_missing_fields($p))) {
            throw new RuntimeException('Cannot approve. Missing: ' . implode(', ', $missing) . '. Edit the partner first.');
        }

        $sets = ['status = ?'];
        $vals = [$to];
        $code = $p['asp_code'];
        if ($action === 'approve') {
            $sets[] = 'approved_at = NOW()';
            $sets[] = 'approved_by = ?';
            $sets[] = 'is_published = 1';
            $vals[] = $adminId;
            if (!$code) {
                $code = make_code('service_providers', $id);
                $sets[] = 'asp_code = ?';
                $vals[] = $code;
            }
        }
        if ($note !== '') {
            $sets[] = 'admin_note = ?';
            $vals[] = mb_substr($note, 0, 500);
        }
        $vals[] = $id;
        $pdo->prepare('UPDATE service_providers SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);

        admin_audit($pdo, "{$action}_partner", 'service_providers', $id,
            trim("{$p['business_name']}. " . ($code ? "Code {$code}. " : '') . "Status {$p['status']} → {$to}. {$note}"));
        $pdo->commit();

        return $p['business_name'] . ": {$to}" . ($action === 'approve' ? " and published. ASP code {$code}." : '.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
