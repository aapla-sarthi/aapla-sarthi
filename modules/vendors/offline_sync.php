<?php
declare(strict_types=1);

/**
 * Team F — Task F-NEW-4: Offline Verification & Manual Discount Entry Sync (Outage Fallback)
 * File: modules/vendors/offline_sync.php
 *
 * Implements:
 * 1. Printable & downloadable Offline Member Register (on-screen print view,
 *    self-contained offline HTML snapshot with embedded photos, and Excel-safe CSV)
 *    displaying Member ID, Member Name, Photograph (where practical), Card Type,
 *    Eligible Categories, Validity Date, Last-Updated Timestamp, and a prominent
 *    Point-in-Time Snapshot Notice.
 * 2. Offline Discount Entry Upload & Sync (single manual form + bulk CSV upload)
 *    capturing Member ID, Partner/Transaction details, Bill Amount, Discount %,
 *    Discount Amount, Final Payable Amount, and Transaction Reference ID.
 * 3. Duplicate transaction detection/prevention and Sync Status Tracking
 *    (Synced, Duplicate Flagged, Pending Admin/Member Match) coordinated with
 *    discount_purchases, discount_transactions, and audit_logs.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

$loginTarget = is_file(__DIR__ . '/login.php') ? 'login.php' : null;
require_role(['vendor'], $loginTarget);

$vendorUserId = current_user_id();
if ($vendorUserId === null || !is_numeric((string) $vendorUserId) || (int) $vendorUserId <= 0) {
    deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
}
$vendorUserId = (int) $vendorUserId;

try {
    $pdo = get_db_connection();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    error_log('[Vendor Offline Sync] DB connection: ' . $e->getMessage());
    exit('Service temporarily unavailable. Please try again later.');
}

// Resolve vendor strictly from authenticated session user ID (zero URL IDOR).
$vendorStmt = $pdo->prepare(
    'SELECT v.id, v.user_id, v.vendor_code, v.business_name, v.contact_person,
            v.contact_number, v.pincode, v.approval_status, v.activation_status
     FROM vendors v
     INNER JOIN users u ON u.id = v.user_id
     WHERE v.user_id = :user_id
       AND u.status = "active"
     LIMIT 1'
);
$vendorStmt->execute([':user_id' => $vendorUserId]);
$vendor = $vendorStmt->fetch();

if (!$vendor) {
    deny_unauthorized_access(403, 'Authorised Vendor profile not found for this account.');
}
if ($vendor['approval_status'] !== 'approved' || $vendor['activation_status'] !== 'active') {
    deny_unauthorized_access(403, 'Your Authorised Vendor account is not approved and active.');
}

$vendorId = (int) $vendor['id'];

const OFFLINE_SYNC_MODULE = 'vendor_offline_sync';
const OFFLINE_REGISTER_MAX_EXPORT_ROWS = 500;
const OFFLINE_CSV_MAX_BYTES = 1048576; // 1 MB
const OFFLINE_CSV_MAX_ROWS = 200;

// ---------------------------------------------------------------------------
// Helper Functions
// ---------------------------------------------------------------------------

function os_escape_like(string $term): string
{
    return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $term);
}

function os_csv_safe(mixed $value): string
{
    if (function_exists('sanitize_csv_cell')) {
        return sanitize_csv_cell($value);
    }
    $str = (string) ($value ?? '');
    if ($str === '' || preg_match('/^-?\d+(?:\.\d+)?$/D', $str) === 1) {
        return $str;
    }
    $str = preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $str) ?? $str;
    if (preg_match('/^(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $str) === 1) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Load active business categories grouped under Healthcare and General Business.
 *
 * @return array{healthcare: array<int, string>, general: array<int, string>, all_labels: array<int, string>}
 */
function os_load_category_catalog(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT c.id, c.parent_id, c.name, p.name AS parent_name
         FROM business_categories c
         LEFT JOIN business_categories p ON p.id = c.parent_id
         WHERE c.is_active = 1
         ORDER BY c.parent_id IS NOT NULL, c.sort_order ASC, c.name ASC'
    );
    $rows = $stmt->fetchAll();

    $healthcare = [];
    $general = [];
    $allLabels = [];

    foreach ($rows as $row) {
        $name = trim((string) ($row['name'] ?? ''));
        $parentName = trim((string) ($row['parent_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if ($row['parent_id'] !== null) {
            $allLabels[] = $name;
            if (stripos($parentName, 'health') !== false) {
                $healthcare[] = $name;
            } else {
                $general[] = $name;
            }
        }
    }

    if ($healthcare === []) {
        $healthcare = ['Diagnostic Centres', 'Medical Stores', 'Hospitals', 'Clinics and Doctors'];
    }
    if ($general === []) {
        $general = ['General Approved Businesses'];
    }
    if ($allLabels === []) {
        $allLabels = array_merge($healthcare, $general);
    }

    return [
        'healthcare' => $healthcare,
        'general' => $general,
        'all_labels' => $allLabels,
    ];
}

/**
 * Determine eligible discount categories from card type, registration amount, and DB catalog.
 */
function os_eligible_categories(string $cardType, float $amount, array $catalog): string
{
    $ct = strtolower(trim($cardType));
    if ($ct === 'gold') {
        return 'All Healthcare & General Business (' . implode(', ', $catalog['all_labels']) . ')';
    }
    if ($ct === 'health') {
        $hc = $catalog['healthcare'];
        if ($amount >= 200.0) {
            return 'Healthcare Tier (All): ' . implode(', ', $hc);
        }
        if ($amount >= 150.0) {
            return 'Healthcare Tier: ' . implode(', ', array_slice($hc, 0, min(3, count($hc))));
        }
        if ($amount >= 100.0) {
            return 'Healthcare Tier: ' . implode(', ', array_slice($hc, 0, min(2, count($hc))));
        }
        return 'Healthcare Tier: ' . ($hc[0] ?? 'Diagnostic Centres');
    }
    return 'Free Health Awareness (Not eligible for paid partner discounts)';
}

/**
 * Validate and resolve a safe relative member photo path on disk.
 *
 * @return array{rel_url: ?string, abs_path: ?string, mime: ?string}
 */
function os_resolve_member_photo(?string $rawPath, int $memberId = 0): array
{
    $clean = trim(str_replace('\\', '/', (string) ($rawPath ?? '')));
    if ($clean === '' || str_contains($clean, '..') || preg_match('#^(https?:)?//#i', $clean)) {
        return ['rel_url' => null, 'abs_path' => null, 'mime' => null];
    }
    $clean = ltrim($clean, '/');
    $allowedPrefixes = ['storage/vendor_member_photos/', 'storage/private_docs/members/', 'assets/uploads/members/', 'assets/uploads/'];
    $allowed = false;
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($clean, $prefix)) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        return ['rel_url' => null, 'abs_path' => null, 'mime' => null];
    }

    $abs = __DIR__ . '/../../' . $clean;
    if (!is_file($abs) || !is_readable($abs)) {
        return ['rel_url' => null, 'abs_path' => null, 'mime' => null];
    }

    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        default => null,
    };
    if ($mime === null) {
        return ['rel_url' => null, 'abs_path' => null, 'mime' => null];
    }

    return [
        'rel_url' => $memberId > 0 ? ('customer_photo.php?member_id=' . $memberId) : null,
        'abs_path' => $abs,
        'mime' => $mime,
    ];
}

function os_card_type_label(string $cardType): string
{
    return match (strtolower(trim($cardType))) {
        'health' => 'Health Card (H)',
        'gold' => 'Gold Card (G)',
        default => 'Free Health Awareness',
    };
}

/**
 * Compute live card validity summary for display & export.
 *
 * @return array{validity_text: string, state_label: string, badge_class: string}
 */
function os_validity_summary(array $row): array
{
    $cardType = strtolower((string) ($row['effective_card_type'] ?? 'none'));
    $regStatus = strtolower((string) ($row['registration_status'] ?? ''));
    $cardStatus = strtolower((string) ($row['card_status'] ?? ''));
    $actDate = trim((string) ($row['effective_activation_date'] ?? ''));
    $expDate = trim((string) ($row['effective_expiry_date'] ?? ''));

    if ($cardType === 'none') {
        return [
            'validity_text' => 'Awareness registration only',
            'state_label' => 'No Discount Card',
            'badge_class' => 'os-badge-muted',
        ];
    }
    if ($regStatus !== 'successful') {
        return [
            'validity_text' => 'Pending payment verification',
            'state_label' => 'Pending Payment',
            'badge_class' => 'os-badge-warn',
        ];
    }

    $today = date('Y-m-d');
    $actYmd = $actDate !== '' ? substr($actDate, 0, 10) : '';
    $expYmd = $expDate !== '' ? substr($expDate, 0, 10) : '';

    $rangeText = ($actYmd !== '' ? date('d M Y', strtotime($actYmd)) : 'Pending')
        . ' to '
        . ($expYmd !== '' ? date('d M Y', strtotime($expYmd)) : 'Pending');

    if (in_array($cardStatus, ['blocked', 'cancelled', 'expired'], true)) {
        return [
            'validity_text' => $rangeText,
            'state_label' => ucfirst($cardStatus),
            'badge_class' => 'os-badge-bad',
        ];
    }
    if ($expYmd !== '' && $today > $expYmd) {
        return [
            'validity_text' => $rangeText,
            'state_label' => 'Expired',
            'badge_class' => 'os-badge-bad',
        ];
    }
    if ($actYmd !== '' && $today < $actYmd) {
        return [
            'validity_text' => $rangeText,
            'state_label' => 'Activates ' . date('d M Y', strtotime($actYmd)),
            'badge_class' => 'os-badge-warn',
        ];
    }

    return [
        'validity_text' => $rangeText,
        'state_label' => 'Active / Valid',
        'badge_class' => 'os-badge-ok',
    ];
}

/**
 * Load vendor-scoped Offline Member Register rows.
 *
 * @return array<int, array<string, mixed>>
 */
function os_fetch_member_register(PDO $pdo, int $vendorId, string $search, string $cardFilter, int $limit): array
{
    $where = ['m.vendor_id = :vendor_id'];
    $params = [':vendor_id' => $vendorId];

    if ($search !== '') {
        $like = '%' . os_escape_like($search) . '%';
        $where[] = '(m.member_code LIKE :q_code ESCAPE "|" OR m.full_name LIKE :q_name ESCAPE "|" OR m.mobile LIKE :q_mob ESCAPE "|" OR mc.card_number LIKE :q_card ESCAPE "|")';
        $params[':q_code'] = $like;
        $params[':q_name'] = $like;
        $params[':q_mob'] = $like;
        $params[':q_card'] = $like;
    }

    if (in_array($cardFilter, ['health', 'gold', 'none'], true)) {
        $where[] = 'COALESCE(mc.card_type, mr.card_type, "none") = :card_filter';
        $params[':card_filter'] = $cardFilter;
    }

    $sql = 'SELECT
              m.id,
              m.member_code,
              m.full_name,
              m.mobile,
              m.pincode,
              m.photograph_path,
              m.status AS member_status,
              m.registered_at,
              m.updated_at AS member_updated_at,
              mr.id AS registration_id,
              mr.card_type AS reg_card_type,
              mr.status AS registration_status,
              mr.amount AS registration_amount,
              mr.activation_date AS reg_activation_date,
              mr.expiry_date AS reg_expiry_date,
              mr.updated_at AS reg_updated_at,
              mc.card_number,
              mc.card_type AS card_card_type,
              mc.status AS card_status,
              mc.activation_date AS card_activation_date,
              mc.expiry_date AS card_expiry_date,
              mc.updated_at AS card_updated_at,
              COALESCE(mc.card_type, mr.card_type, "none") AS effective_card_type,
              COALESCE(mc.activation_date, mr.activation_date) AS effective_activation_date,
              COALESCE(mc.expiry_date, mr.expiry_date) AS effective_expiry_date,
              GREATEST(
                m.updated_at,
                COALESCE(mr.updated_at, m.updated_at),
                COALESCE(mc.updated_at, m.updated_at)
              ) AS last_updated_at
            FROM members m
            LEFT JOIN (
              SELECT r1.*
              FROM member_registrations r1
              INNER JOIN (
                SELECT member_id, MAX(id) AS latest_id
                FROM member_registrations
                WHERE vendor_id = :reg_vid_inner
                GROUP BY member_id
              ) lr ON lr.latest_id = r1.id
              WHERE r1.vendor_id = :reg_vid_outer
            ) mr ON mr.member_id = m.id
            LEFT JOIN member_cards mc ON mc.id = (
              SELECT mc2.id
              FROM member_cards mc2
              WHERE mc2.member_id = m.id
              ORDER BY mc2.id DESC
              LIMIT 1
            )
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY m.registered_at DESC, m.id DESC
            LIMIT :row_limit';

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':reg_vid_inner', $vendorId, PDO::PARAM_INT);
    $stmt->bindValue(':reg_vid_outer', $vendorId, PDO::PARAM_INT);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':row_limit', max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Load active approved partners from service_providers (matching public_partners rules).
 *
 * @return array<int, array<string, mixed>>
 */
function os_load_active_partners(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT sp.id, sp.asp_code, sp.business_name, sp.city, sp.pincode,
                sp.discount_text, sp.discount_percent, bc.name AS category_name
         FROM service_providers sp
         LEFT JOIN business_categories bc ON bc.id = sp.category_id
         WHERE sp.approval_status = "approved"
           AND sp.activation_status = "active"
           AND sp.asp_code IS NOT NULL
         ORDER BY sp.business_name ASC
         LIMIT 500'
    );
    return $stmt->fetchAll();
}

/**
 * Record an offline discount sync event in audit_logs for immutable reconciliation tracking.
 */
function os_log_sync_event(
    PDO $pdo,
    int $vendorUserId,
    string $action,
    string $referenceId,
    array $payload,
    ?array $previousValues = null
): int {
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10);

    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
           (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
         VALUES
           (:uid, :act, :mod, :rid, :prev, :val, :ip, :ua, :m)'
    );
    $stmt->execute([
        ':uid'  => $vendorUserId,
        ':act'  => $action,
        ':mod'  => OFFLINE_SYNC_MODULE,
        ':rid'  => $referenceId,
        ':prev' => $previousValues !== null ? json_encode($previousValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
        ':val'  => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':ip'   => $ip !== '' ? $ip : null,
        ':ua'   => $ua !== '' ? $ua : null,
        ':m'    => $method !== '' ? $method : null,
    ]);
    return (int) $pdo->lastInsertId();
}

/**
 * Parse an offline transaction date. Only unambiguous or Indian (day-first) formats
 * are accepted, so 03/12/2026 is read as 3 December and never as 12 March.
 */
function os_parse_txn_datetime(string $raw): DateTimeImmutable
{
    $raw = str_replace('T', ' ', trim($raw));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd-m-Y H:i', 'd-m-Y', 'd/m/Y H:i', 'd/m/Y'] as $format) {
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $raw);
        $problems = DateTimeImmutable::getLastErrors();
        $clean = $problems === false || ($problems['warning_count'] === 0 && $problems['error_count'] === 0);
        if ($dt !== false && $clean && (int) $dt->format('Y') >= 2000) {
            return $dt;
        }
    }
    throw new InvalidArgumentException('Invalid Transaction Date/Time. Use YYYY-MM-DD HH:MM or DD/MM/YYYY HH:MM.');
}

/**
 * Validate, duplicate-check, match, and sync a single offline discount transaction.
 *
 * @return array{sync_status: string, message: string, audit_id: int, purchase_id: ?int, transaction_id: ?int}
 */
function os_process_offline_discount_entry(
    PDO $pdo,
    int $vendorId,
    int $vendorUserId,
    array $input,
    ?array $recheckFromAudit = null
): array {
    $referenceId = strtoupper(trim((string) ($input['reference_id'] ?? '')));
    $memberInput = strtoupper(trim((string) ($input['member_identifier'] ?? '')));
    $aspIdInput = (int) ($input['asp_id'] ?? 0);
    $partnerRef = trim((string) ($input['partner_ref'] ?? ''));
    $txnAtRaw = trim((string) ($input['transaction_at'] ?? ''));
    $invoiceNo = mb_substr(trim((string) ($input['invoice_number'] ?? '')), 0, 100);
    $notes = mb_substr(trim((string) ($input['notes'] ?? '')), 0, 300);

    $billRaw = trim((string) ($input['bill_amount'] ?? ''));
    $pctRaw = trim((string) ($input['discount_percent'] ?? ''));
    $discRaw = trim((string) ($input['discount_amount'] ?? ''));
    $payRaw = trim((string) ($input['payable_amount'] ?? ''));

    if ($referenceId === '' || !preg_match('/^[A-Z0-9._\-\/]{3,80}$/', $referenceId)) {
        throw new InvalidArgumentException('Transaction Reference ID must be 3–80 characters (letters, numbers, -, _, ., /).');
    }
    if ($memberInput === '') {
        throw new InvalidArgumentException('Member ID or Card Number is required.');
    }
    if ($aspIdInput <= 0 && $partnerRef === '') {
        throw new InvalidArgumentException('Select a Partner (ASP) or enter Partner / Transaction details.');
    }
    // Plain decimals only: rejects 1e400 (INF) and values that overflow DECIMAL(12,2).
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $billRaw) || (float) $billRaw <= 0.0) {
        throw new InvalidArgumentException('Bill amount must be greater than zero, with at most 2 decimals and no commas.');
    }

    $billAmount = round((float) $billRaw, 2);

    if ($discRaw !== '' && is_numeric($discRaw)) {
        $discountAmount = round((float) $discRaw, 2);
        $discountPercent = round(($discountAmount * 100.0) / $billAmount, 2);
        if ($pctRaw !== '' && is_numeric($pctRaw)) {
            $submittedPct = round((float) $pctRaw, 2);
            $expectedDisc = round(($billAmount * $submittedPct) / 100.0, 2);
            if (abs($expectedDisc - $discountAmount) > 0.50) {
                throw new InvalidArgumentException('Discount % and Discount Amount do not match the Bill Amount.');
            }
        }
    } elseif ($pctRaw !== '' && is_numeric($pctRaw)) {
        $submittedPct = round((float) $pctRaw, 2);
        if ($submittedPct < 0.0 || $submittedPct > 100.0) {
            throw new InvalidArgumentException('Discount percentage must be between 0 and 100.');
        }
        $discountAmount = round(($billAmount * $submittedPct) / 100.0, 2);
        $discountPercent = round(($discountAmount * 100.0) / $billAmount, 2);
    } else {
        throw new InvalidArgumentException('Enter either Discount Amount or Discount Percentage.');
    }

    if ($discountAmount < 0.0 || $discountAmount > $billAmount) {
        throw new InvalidArgumentException('Discount amount must be between 0 and the Bill Amount.');
    }

    $payableAmount = round($billAmount - $discountAmount, 2);
    if ($payRaw !== '' && is_numeric($payRaw) && abs(round((float) $payRaw, 2) - $payableAmount) > 0.50) {
        throw new InvalidArgumentException('Final Payable Amount must equal Bill Amount minus Discount Amount.');
    }

    $txnTimestamp = date('Y-m-d H:i:s');
    if ($txnAtRaw !== '') {
        $parsed = os_parse_txn_datetime($txnAtRaw);
        if ($parsed->getTimestamp() > time() + 300) {
            throw new InvalidArgumentException('Offline transaction date/time cannot be in the future.');
        }
        $txnTimestamp = $parsed->format('Y-m-d H:i:s');
    }
    $txnDateYmd = substr($txnTimestamp, 0, 10);

    $pdo->beginTransaction();
    try {
        // 0. Re-check: lock the pending row and refuse if a newer attempt already replaced it.
        if ($recheckFromAudit !== null) {
            $previousId = (int) $recheckFromAudit['id'];
            $pdo->prepare('SELECT id FROM audit_logs WHERE id = :id FOR UPDATE')
                ->execute([':id' => $previousId]);
            $newerStmt = $pdo->prepare(
                'SELECT id FROM audit_logs
                 WHERE module = :mod AND record_id = :ref AND id > :after_id
                   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(previous_values, "$.previous_audit_id")) AS UNSIGNED) = :prev_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $newerStmt->execute([
                ':mod' => OFFLINE_SYNC_MODULE,
                ':ref' => $referenceId,
                ':after_id' => $previousId,
                ':prev_id' => $previousId,
            ]);
            if ($newerStmt->fetchColumn() !== false) {
                throw new InvalidArgumentException('This pending entry was already re-checked. Refresh the page to see its latest status.');
            }
        }

        // 1. Resolve Partner (ASP), who must have been inside the tie-up period on the transaction date.
        $tieupSql = ' AND (tieup_start IS NULL OR tieup_start <= :txn_from)
                      AND (tieup_end IS NULL OR tieup_end >= :txn_to)';
        $partnerRow = null;
        if ($aspIdInput > 0) {
            $spStmt = $pdo->prepare(
                'SELECT id, asp_code, business_name, discount_percent
                 FROM service_providers
                 WHERE id = :id AND approval_status = "approved" AND activation_status = "active"' . $tieupSql . '
                 LIMIT 1'
            );
            $spStmt->execute([':id' => $aspIdInput, ':txn_from' => $txnDateYmd, ':txn_to' => $txnDateYmd]);
            $partnerRow = $spStmt->fetch() ?: null;
        }
        if ($partnerRow === null && $partnerRef !== '') {
            $spStmt2 = $pdo->prepare(
                'SELECT id, asp_code, business_name, discount_percent
                 FROM service_providers
                 WHERE UPPER(asp_code) = :code AND approval_status = "approved" AND activation_status = "active"' . $tieupSql . '
                 LIMIT 1'
            );
            $spStmt2->execute([':code' => strtoupper($partnerRef), ':txn_from' => $txnDateYmd, ':txn_to' => $txnDateYmd]);
            $partnerRow = $spStmt2->fetch() ?: null;
        }

        if ($partnerRow !== null && $partnerRow['discount_percent'] !== null && (float) $partnerRow['discount_percent'] > 0.0) {
            $maxAspPct = (float) $partnerRow['discount_percent'];
            if ($discountPercent > ($maxAspPct + 0.01)) {
                throw new InvalidArgumentException(sprintf(
                    'Discount percentage (%.2f%%) exceeds the partner\'s authorised limit (%.2f%%).',
                    $discountPercent,
                    $maxAspPct
                ));
            }
        }

        // 2. Resolve Member strictly scoped to this vendor and active/approved status
        $memStmt = $pdo->prepare(
            'SELECT m.id, m.member_code, m.full_name, m.status AS member_status,
                    mc.card_number, mc.card_type
             FROM members m
             LEFT JOIN member_cards mc ON mc.member_id = m.id
             WHERE m.vendor_id = :vid
               AND (UPPER(m.member_code) = :code_match OR UPPER(mc.card_number) = :card_match)
             ORDER BY mc.id DESC
             LIMIT 1
             FOR UPDATE'
        );
        $memStmt->execute([
            ':vid' => $vendorId,
            ':code_match' => $memberInput,
            ':card_match' => $memberInput,
        ]);
        $memberRow = $memStmt->fetch() ?: null;

        $memberMatched = $memberRow !== null && in_array((string) $memberRow['member_status'], ['approved', 'active'], true);
        $partnerMatched = $partnerRow !== null;

        // 2b. A discount needs a paid card that was valid on the transaction date.
        // If a card number was entered, that exact card must qualify.
        $cardValid = false;
        if ($memberMatched) {
            $cardStmt = $pdo->prepare(
                'SELECT mc.id
                 FROM member_cards mc
                 INNER JOIN member_registrations r ON r.id = mc.registration_id
                 WHERE mc.member_id = :mid
                   AND (:is_member_code = 1 OR UPPER(mc.card_number) = :card_no)
                   AND r.status = "successful"
                   AND r.registration_type <> "health_awareness"
                   AND (
                       (mc.card_type IN ("health", "gold") AND mc.status = "active" AND mc.payment_date IS NOT NULL AND r.amount > 0)
                       OR (mc.card_type = "diagnostic" AND mc.status IN ("pending", "inactive", "active") AND r.amount = 0)
                   )
                   AND DATE(mc.activation_date) <= :txn_from
                   AND (COALESCE(mc.expiry_date, r.expiry_date) IS NULL
                        OR COALESCE(mc.expiry_date, r.expiry_date) >= :txn_to)
                   AND NOT EXISTS (
                       SELECT 1 FROM payments pr
                       WHERE pr.registration_id = r.id
                         AND pr.gateway IN ("Razorpay", "Razorpay-renewal")
                         AND pr.verification_status = "verified"
                         AND pr.status = "refunded"
                   )
                 LIMIT 1'
            );
            $cardStmt->execute([
                ':mid' => (int) $memberRow['id'],
                ':is_member_code' => strtoupper((string) $memberRow['member_code']) === $memberInput ? 1 : 0,
                ':card_no' => $memberInput,
                ':txn_from' => $txnDateYmd,
                ':txn_to' => $txnDateYmd,
            ]);
            $cardValid = $cardStmt->fetchColumn() !== false;
        }

        // 3. Duplicate Detection across discount_transactions & audit_logs
        $dupReasons = [];

        $dtRefStmt = $pdo->prepare(
            'SELECT id, purchase_id, entry_mode FROM discount_transactions WHERE UPPER(reference_id) = :ref LIMIT 1 FOR UPDATE'
        );
        $dtRefStmt->execute([':ref' => $referenceId]);
        $existingDtByRef = $dtRefStmt->fetch();
        if ($existingDtByRef) {
            $dupReasons[] = 'Transaction Reference ID "' . $referenceId . '" already exists in discount_transactions (#' . (int) $existingDtByRef['id'] . ').';
        }

        // Check existing offline sync logs for same reference_id (excluding the pending entry being re-synced)
        $excludeAuditId = (int) ($recheckFromAudit['id'] ?? 0);
        // A pending row replaced by a later re-check is history, not a second submission.
        $logDupStmt = $pdo->prepare(
            'SELECT al.id, al.action
             FROM audit_logs al
             WHERE al.module = :mod
               AND al.record_id = :ref
               AND al.action IN ("offline_discount_synced", "offline_discount_pending_match")
               AND al.id <> :exclude_id
               AND NOT EXISTS (
                 SELECT 1 FROM audit_logs nx
                 WHERE nx.module = al.module
                   AND nx.record_id = al.record_id
                   AND nx.id > al.id
                   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(nx.previous_values, "$.previous_audit_id")) AS UNSIGNED) = al.id
               )
             LIMIT 1
             FOR UPDATE'
        );
        $logDupStmt->execute([
            ':mod' => OFFLINE_SYNC_MODULE,
            ':ref' => $referenceId,
            ':exclude_id' => $excludeAuditId,
        ]);
        $existingLog = $logDupStmt->fetch();
        if ($existingLog) {
            $dupReasons[] = 'Reference ID "' . $referenceId . '" was already submitted in offline sync queue (Log #' . (int) $existingLog['id'] . ').';
        }

        // Check purchase_reference collision when attaching to an existing discount_purchases row
        $dpStmt = $pdo->prepare(
            'SELECT purchase_id, member_id, asp_id
             FROM discount_purchases
             WHERE UPPER(purchase_reference) = :pref
             LIMIT 1
             FOR UPDATE'
        );
        $dpStmt->execute([':pref' => $referenceId]);
        $existingDp = $dpStmt->fetch() ?: null;

        if ($existingDp !== null) {
            $existingMemberEntryStmt = $pdo->prepare(
                'SELECT id FROM discount_transactions WHERE purchase_id = :pid AND entry_mode = "member" LIMIT 1'
            );
            $existingMemberEntryStmt->execute([':pid' => (int) $existingDp['purchase_id']]);
            if ($existingMemberEntryStmt->fetchColumn() !== false) {
                $dupReasons[] = 'Purchase reference "' . $referenceId . '" already has a synced member discount entry.';
            } elseif ($memberMatched && (int) ($existingDp['member_id'] ?? 0) > 0 && (int) $existingDp['member_id'] !== (int) $memberRow['id']) {
                $dupReasons[] = 'Purchase reference "' . $referenceId . '" is already bound to a different member.';
            } elseif ($partnerMatched && (int) ($existingDp['asp_id'] ?? 0) > 0 && (int) $existingDp['asp_id'] !== (int) $partnerRow['id']) {
                $dupReasons[] = 'Purchase reference "' . $referenceId . '" is already bound to a different partner.';
            }
        }

        // Semantic duplicate detection: same member + partner + bill + discount + same day (or invoice)
        if ($dupReasons === [] && $memberMatched && $partnerMatched) {
            // Compare the slip's transaction date (kept in the sync log), not the upload date.
            $semStmt = $pdo->prepare(
                'SELECT dt.id, dt.reference_id
                 FROM discount_transactions dt
                 INNER JOIN discount_purchases dp ON dp.purchase_id = dt.purchase_id
                 LEFT JOIN audit_logs al ON al.module = :mod
                   AND al.record_id = dt.reference_id
                   AND al.action = "offline_discount_synced"
                 WHERE dp.member_id = :mid
                   AND dp.asp_id = :aid
                   AND dt.entry_mode = "member"
                   AND dt.status <> "rejected"
                   AND (
                     (dt.bill_amount = :bill AND dt.discount_amount = :disc
                      AND COALESCE(
                            LEFT(JSON_UNQUOTE(JSON_EXTRACT(al.new_values, "$.transaction_at")), 10),
                            DATE_FORMAT(dt.created_at, "%Y-%m-%d")
                          ) = :tdate)
                     OR (:inv_check <> "" AND dt.invoice_number = :inv_val)
                   )
                 LIMIT 1
                 FOR UPDATE'
            );
            $semStmt->execute([
                ':mod' => OFFLINE_SYNC_MODULE,
                ':mid' => (int) $memberRow['id'],
                ':aid' => (int) $partnerRow['id'],
                ':bill' => number_format($billAmount, 2, '.', ''),
                ':disc' => number_format($discountAmount, 2, '.', ''),
                ':tdate' => $txnDateYmd,
                ':inv_check' => $invoiceNo,
                ':inv_val' => $invoiceNo,
            ]);
            $semMatch = $semStmt->fetch();
            if ($semMatch) {
                $dupReasons[] = 'Matching bill/discount (or invoice) already recorded under Reference ' . (string) $semMatch['reference_id'] . '.';
            }
        }

        $basePayload = [
            'vendor_id' => $vendorId,
            'reference_id' => $referenceId,
            'member_identifier' => $memberInput,
            'matched_member_id' => $memberMatched ? (int) $memberRow['id'] : null,
            'matched_member_code' => $memberMatched ? (string) $memberRow['member_code'] : null,
            'matched_member_name' => $memberMatched ? (string) $memberRow['full_name'] : null,
            'asp_id' => $partnerMatched ? (int) $partnerRow['id'] : null,
            'asp_code' => $partnerMatched ? (string) $partnerRow['asp_code'] : null,
            'partner_details' => $partnerMatched
                ? ($partnerRow['business_name'] . ' (' . $partnerRow['asp_code'] . ')')
                : $partnerRef,
            'transaction_at' => $txnTimestamp,
            'invoice_number' => $invoiceNo !== '' ? $invoiceNo : null,
            'notes' => $notes !== '' ? $notes : null,
            'bill_amount' => number_format($billAmount, 2, '.', ''),
            'discount_percent' => number_format($discountPercent, 2, '.', ''),
            'discount_amount' => number_format($discountAmount, 2, '.', ''),
            'payable_amount' => number_format($payableAmount, 2, '.', ''),
            'purchase_id' => null,
            'discount_transaction_id' => null,
        ];

        $previousValues = $recheckFromAudit !== null ? [
            'previous_audit_id' => (int) $recheckFromAudit['id'],
            'previous_status' => 'Pending Admin/Member Match',
        ] : null;

        // 4A. Duplicate Flagged path
        if ($dupReasons !== []) {
            $reasonText = implode(' ', $dupReasons);
            $basePayload['sync_status'] = 'Duplicate Flagged';
            $basePayload['status_reason'] = $reasonText;

            $auditId = os_log_sync_event($pdo, $vendorUserId, 'offline_discount_duplicate', $referenceId, $basePayload, $previousValues);
            $pdo->commit();

            return [
                'sync_status' => 'Duplicate Flagged',
                'message' => 'Duplicate Flagged for ' . $referenceId . ': ' . $reasonText,
                'audit_id' => $auditId,
                'purchase_id' => null,
                'transaction_id' => null,
            ];
        }

        // 4B. Pending Admin/Member Match path (member or partner not yet matched/active)
        if (!$memberMatched || !$partnerMatched || !$cardValid) {
            $missingParts = [];
            if (!$memberMatched) {
                $missingParts[] = $memberRow === null
                    ? 'Member ID "' . $memberInput . '" not found under your vendor register'
                    : 'Member "' . (string) $memberRow['member_code'] . '" is currently ' . (string) $memberRow['member_status'] . ' (not active/approved)';
            }
            if ($memberMatched && !$cardValid) {
                $missingParts[] = 'No paid, unblocked card valid on ' . $txnDateYmd . ' for "' . $memberInput . '"';
            }
            if (!$partnerMatched) {
                $missingParts[] = 'Partner (ASP) "' . $partnerRef . '" could not be matched to an approved partner with a valid tie-up on ' . $txnDateYmd;
            }
            $reasonText = implode('; ', $missingParts) . '. Queued for Admin/Member match.';

            $basePayload['sync_status'] = 'Pending Admin/Member Match';
            $basePayload['status_reason'] = $reasonText;

            $auditId = os_log_sync_event($pdo, $vendorUserId, 'offline_discount_pending_match', $referenceId, $basePayload, $previousValues);
            $pdo->commit();

            return [
                'sync_status' => 'Pending Admin/Member Match',
                'message' => 'Saved as Pending Admin/Member Match (' . $referenceId . '): ' . $reasonText,
                'audit_id' => $auditId,
                'purchase_id' => null,
                'transaction_id' => null,
            ];
        }

        // 4C. Synced path -> insert into discount_purchases + discount_transactions
        $purchaseId = $existingDp !== null ? (int) $existingDp['purchase_id'] : null;
        if ($purchaseId === null) {
            $insDp = $pdo->prepare(
                'INSERT INTO discount_purchases (purchase_reference, member_id, asp_id)
                 VALUES (:pref, :mid, :aid)'
            );
            $insDp->execute([
                ':pref' => $referenceId,
                ':mid' => (int) $memberRow['id'],
                ':aid' => (int) $partnerRow['id'],
            ]);
            $purchaseId = (int) $pdo->lastInsertId();
        } elseif ($existingDp['member_id'] === null) {
            $pdo->prepare('UPDATE discount_purchases SET member_id = :mid WHERE purchase_id = :pid')
                ->execute([':mid' => (int) $memberRow['id'], ':pid' => $purchaseId]);
        }

        $formToken = bin2hex(random_bytes(32));
        $insDt = $pdo->prepare(
            'INSERT INTO discount_transactions
               (purchase_id, reference_id, form_token, invoice_number, entry_mode, entered_by, member_id, asp_id,
                bill_amount, discount_amount, payable_amount, discount_percent, status)
             VALUES
               (:pid, :ref, :tok, :inv, "member", :entered_by, :mid, NULL, :bill, :disc, :pay, :pct, "pending")'
        );
        $insDt->execute([
            ':pid' => $purchaseId,
            ':ref' => $referenceId,
            ':tok' => $formToken,
            ':inv' => $invoiceNo !== '' ? $invoiceNo : null,
            ':entered_by' => $vendorUserId,
            ':mid' => (int) $memberRow['id'],
            ':bill' => number_format($billAmount, 2, '.', ''),
            ':disc' => number_format($discountAmount, 2, '.', ''),
            ':pay' => number_format($payableAmount, 2, '.', ''),
            ':pct' => number_format($discountPercent, 2, '.', ''),
        ]);
        $txnId = (int) $pdo->lastInsertId();

        $basePayload['sync_status'] = 'Synced';
        $basePayload['status_reason'] = 'Matched Member & Partner; synced into discount_transactions for Admin reconciliation.';
        $basePayload['purchase_id'] = $purchaseId;
        $basePayload['discount_transaction_id'] = $txnId;

        $auditId = os_log_sync_event($pdo, $vendorUserId, 'offline_discount_synced', $referenceId, $basePayload, $previousValues);
        $pdo->commit();

        return [
            'sync_status' => 'Synced',
            'message' => sprintf(
                'Synced offline discount %s for %s (%s) — Bill ₹%s, Discount ₹%s (%.2f%%), Payable ₹%s.',
                $referenceId,
                (string) $memberRow['member_code'],
                (string) $partnerRow['asp_code'],
                number_format($billAmount, 2),
                number_format($discountAmount, 2),
                $discountPercent,
                number_format($payableAmount, 2)
            ),
            'audit_id' => $auditId,
            'purchase_id' => $purchaseId,
            'transaction_id' => $txnId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Load sync status tracking rows for this vendor from audit_logs + live discount_transactions state.
 *
 * @return array<int, array<string, mixed>>
 */
function os_fetch_sync_history(PDO $pdo, int $vendorUserId, string $statusFilter, string $search): array
{
    $stmt = $pdo->prepare(
        'SELECT
           al.id AS audit_id,
           al.action,
           al.record_id,
           al.previous_values,
           al.new_values,
           al.created_at AS logged_at,
           dt.id AS live_txn_id,
           dt.status AS admin_verify_status,
           dt.verified_at,
           dp.purchase_id AS live_purchase_id,
           (SELECT ae.id FROM discount_transactions ae WHERE ae.purchase_id = dp.purchase_id AND ae.entry_mode = "ASP" LIMIT 1) AS asp_entry_id,
           (SELECT ae.bill_amount FROM discount_transactions ae WHERE ae.purchase_id = dp.purchase_id AND ae.entry_mode = "ASP" LIMIT 1) AS asp_bill,
           (SELECT ae.discount_amount FROM discount_transactions ae WHERE ae.purchase_id = dp.purchase_id AND ae.entry_mode = "ASP" LIMIT 1) AS asp_disc
         FROM audit_logs al
         LEFT JOIN discount_transactions dt ON UPPER(dt.reference_id) = UPPER(al.record_id) AND dt.entry_mode = "member"
         LEFT JOIN discount_purchases dp ON dp.purchase_id = dt.purchase_id
         WHERE al.module = :mod
           AND al.user_id = :uid
           AND al.action IN ("offline_discount_synced", "offline_discount_duplicate", "offline_discount_pending_match")
         ORDER BY al.id DESC
         LIMIT 250'
    );
    $stmt->execute([
        ':mod' => OFFLINE_SYNC_MODULE,
        ':uid' => $vendorUserId,
    ]);
    $rawRows = $stmt->fetchAll();

    // Track which pending_match audit IDs were already resolved by a newer re-sync event
    $resolvedPrevIds = [];
    foreach ($rawRows as $r) {
        if (!empty($r['previous_values'])) {
            $prev = json_decode((string) $r['previous_values'], true);
            if (is_array($prev) && !empty($prev['previous_audit_id'])) {
                $resolvedPrevIds[(int) $prev['previous_audit_id']] = true;
            }
        }
    }

    $rows = [];
    foreach ($rawRows as $r) {
        $payload = json_decode((string) ($r['new_values'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }
        $syncStatus = (string) ($payload['sync_status'] ?? match ($r['action']) {
            'offline_discount_synced' => 'Synced',
            'offline_discount_duplicate' => 'Duplicate Flagged',
            default => 'Pending Admin/Member Match',
        });

        $isSuperseded = isset($resolvedPrevIds[(int) $r['audit_id']]);

        if ($statusFilter !== '' && strcasecmp($syncStatus, $statusFilter) !== 0) {
            continue;
        }
        if ($search !== '') {
            $haystack = strtolower(implode(' ', [
                (string) ($r['record_id'] ?? ''),
                (string) ($payload['member_identifier'] ?? ''),
                (string) ($payload['matched_member_name'] ?? ''),
                (string) ($payload['partner_details'] ?? ''),
                (string) ($payload['invoice_number'] ?? ''),
            ]));
            if (!str_contains($haystack, strtolower($search))) {
                continue;
            }
        }

        // Compute live reconciliation badge against Admin's discount_transactions + ASP half
        $reconLabel = 'Awaiting Match';
        if ($syncStatus === 'Synced') {
            $adminSt = strtolower((string) ($r['admin_verify_status'] ?? 'pending'));
            if ($adminSt === 'verified') {
                $reconLabel = 'Admin Verified';
            } elseif ($adminSt === 'rejected') {
                $reconLabel = 'Admin Rejected';
            } elseif (!empty($r['asp_entry_id'])) {
                $sameAmounts = abs((float) $r['asp_bill'] - (float) ($payload['bill_amount'] ?? 0)) < 0.01
                    && abs((float) $r['asp_disc'] - (float) ($payload['discount_amount'] ?? 0)) < 0.01;
                $reconLabel = $sameAmounts ? 'Matched w/ ASP (Pending Verify)' : 'Amount Mismatch w/ ASP';
            } else {
                $reconLabel = 'Pending Admin / ASP Match';
            }
        } elseif ($syncStatus === 'Duplicate Flagged') {
            $reconLabel = 'Blocked (Duplicate)';
        } elseif ($isSuperseded) {
            $reconLabel = 'Re-Synced';
        }

        $rows[] = [
            'audit_id' => (int) $r['audit_id'],
            'reference_id' => (string) ($r['record_id'] ?? ''),
            'sync_status' => $syncStatus,
            'is_superseded' => $isSuperseded,
            'recon_label' => $reconLabel,
            'logged_at' => (string) $r['logged_at'],
            'payload' => $payload,
        ];
    }

    return $rows;
}

// ---------------------------------------------------------------------------
// Load Reference Data & Filters
// ---------------------------------------------------------------------------
$catalog = os_load_category_catalog($pdo);
$partners = os_load_active_partners($pdo);

$regSearch = mb_substr(trim((string) ($_GET['reg_q'] ?? '')), 0, 100);
$regCardFilter = strtolower(trim((string) ($_GET['reg_card'] ?? 'all')));
if (!in_array($regCardFilter, ['all', 'health', 'gold', 'none'], true)) {
    $regCardFilter = 'all';
}

$syncFilter = trim((string) ($_GET['sync_status'] ?? ''));
$allowedSyncFilters = ['Synced', 'Duplicate Flagged', 'Pending Admin/Member Match'];
if (!in_array($syncFilter, $allowedSyncFilters, true)) {
    $syncFilter = '';
}
$syncSearch = mb_substr(trim((string) ($_GET['sync_q'] ?? '')), 0, 100);

// ---------------------------------------------------------------------------
// Download / Export Endpoints (GET)
// ---------------------------------------------------------------------------
$exportMode = strtolower(trim((string) ($_GET['export'] ?? '')));

if ($exportMode === 'sample_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="offline-discount-sync-template.csv"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            'reference_id',
            'member_id',
            'partner_asp_code',
            'transaction_date',
            'invoice_number',
            'bill_amount',
            'discount_percent',
            'discount_amount',
            'notes',
        ], ',', '"', '');
        fputcsv($out, [
            'OFF-' . date('Ymd') . '-001',
            'ASM-EXAMPLE1',
            'ASP0001',
            date('Y-m-d H:i'),
            'INV-1042',
            '1000.00',
            '15.00',
            '150.00',
            'Power outage manual slip entry',
        ], ',', '"', '');
        fclose($out);
    }
    exit;
}

if ($exportMode === 'register_csv') {
    $snapshotTime = date('d M Y, h:i:s A T');
    $exportRows = os_fetch_member_register($pdo, $vendorId, $regSearch, $regCardFilter, OFFLINE_REGISTER_MAX_EXPORT_ROWS);
    if (function_exists('log_audit')) {
        log_audit($pdo, 'export_vendor_offline_register_csv', 'members', $vendorId, 'Exported offline member register CSV (' . count($exportRows) . ' rows)');
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="offline-member-register-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $vendor['vendor_code']) . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            'POINT-IN-TIME NOTICE',
            os_csv_safe('Snapshot Generated: ' . $snapshotTime . ' | Vendor: ' . $vendor['business_name'] . ' (' . $vendor['vendor_code'] . ') | Offline records reflect point-in-time status only and must be re-verified once online.'),
        ], ',', '"', '');
        fputcsv($out, [
            'Member ID',
            'Card Number',
            'Member Name',
            'Mobile',
            'Photograph Reference',
            'Card Type',
            'Eligible Categories',
            'Validity Date',
            'Card Status',
            'Last Updated Timestamp',
        ], ',', '"', '');
        foreach ($exportRows as $row) {
            $cardType = (string) ($row['effective_card_type'] ?? 'none');
            $eligible = os_eligible_categories($cardType, (float) ($row['registration_amount'] ?? 0), $catalog);
            $validity = os_validity_summary($row);
            $photoInfo = os_resolve_member_photo($row['photograph_path'] ?? null);
            $photoCol = $photoInfo['abs_path'] !== null
                ? ('Available: ' . basename((string) $photoInfo['abs_path']))
                : 'No photo';

            fputcsv($out, [
                os_csv_safe($row['member_code']),
                os_csv_safe($row['card_number'] ?? '-'),
                os_csv_safe($row['full_name']),
                os_csv_safe($row['mobile']),
                os_csv_safe($photoCol),
                os_csv_safe(os_card_type_label($cardType)),
                os_csv_safe($eligible),
                os_csv_safe($validity['validity_text']),
                os_csv_safe($validity['state_label']),
                os_csv_safe(date('d M Y, h:i:s A', strtotime((string) $row['last_updated_at']))),
            ], ',', '"', '');
        }
        fclose($out);
    }
    exit;
}

if ($exportMode === 'register_html') {
    $snapshotTime = date('d M Y, h:i:s A T');
    $exportRows = os_fetch_member_register($pdo, $vendorId, $regSearch, $regCardFilter, OFFLINE_REGISTER_MAX_EXPORT_ROWS);
    if (function_exists('log_audit')) {
        log_audit($pdo, 'export_vendor_offline_register_csv', 'members', $vendorId, 'Exported offline member register CSV (' . count($exportRows) . ' rows)');
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="offline-member-register-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $vendor['vendor_code']) . '-' . date('Y-m-d') . '.html"');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Offline Member Register - <?php echo e((string) $vendor['vendor_code']); ?></title>
<style>
  body { font-family: Arial, sans-serif; color: #1A2540; margin: 24px; background: #fff; }
  .head { border-bottom: 3px solid #0A3D8F; padding-bottom: 12px; margin-bottom: 14px; }
  .head h1 { margin: 0 0 4px; color: #0A3D8F; font-size: 20px; }
  .meta { font-size: 12.5px; color: #475569; }
  .notice { background: #FEF3C7; border: 1px solid #F59E0B; color: #78350F; padding: 10px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 16px; }
  table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
  th, td { border: 1px solid #CBD5E1; padding: 8px; text-align: left; vertical-align: top; }
  th { background: #EEF4FF; color: #0A3D8F; }
  .photo { width: 46px; height: 46px; object-fit: cover; border-radius: 6px; border: 1px solid #CBD5E1; }
  @media print { body { margin: 10px; } }
</style>
</head>
<body>
  <div class="head">
    <h1>Aapla Sarthi &mdash; Offline Member Verification Register</h1>
    <div class="meta">
      Vendor: <strong><?php echo e((string) $vendor['business_name']); ?></strong> (<?php echo e((string) $vendor['vendor_code']); ?>) &bull;
      Snapshot Generated: <strong><?php echo e($snapshotTime); ?></strong> &bull;
      Total Members: <strong><?php echo e((string) count($exportRows)); ?></strong>
    </div>
  </div>
  <div class="notice">
    <strong>POINT-IN-TIME SNAPSHOT NOTICE:</strong> Offline member records reflect status strictly as of <strong><?php echo e($snapshotTime); ?></strong>.
    Always re-verify live membership and card validity once internet/power connectivity is restored.
  </div>
  <table>
    <thead>
      <tr>
        <th>Photo</th>
        <th>Member ID / Card No.</th>
        <th>Member Name &amp; Mobile</th>
        <th>Card Type</th>
        <th>Eligible Categories</th>
        <th>Validity Date &amp; Status</th>
        <th>Last Updated</th>
      </tr>
    </thead>
    <tbody>
      <?php if ($exportRows === []): ?>
        <tr><td colspan="7">No members found for this filter.</td></tr>
      <?php else: foreach ($exportRows as $row):
          $cardType = (string) ($row['effective_card_type'] ?? 'none');
          $eligible = os_eligible_categories($cardType, (float) ($row['registration_amount'] ?? 0), $catalog);
          $validity = os_validity_summary($row);
          $photo = os_resolve_member_photo($row['photograph_path'] ?? null);
          $photoUri = null;
          if ($photo['abs_path'] !== null && filesize($photo['abs_path']) <= 204800) {
              $rawImg = @file_get_contents($photo['abs_path']);
              if ($rawImg !== false) {
                  $photoUri = 'data:' . $photo['mime'] . ';base64,' . base64_encode($rawImg);
              }
          }
      ?>
        <tr>
          <td>
            <?php if ($photoUri !== null): ?>
              <img src="<?php echo e($photoUri); ?>" alt="<?php echo e((string) $row['full_name']); ?>" class="photo">
            <?php else: ?>
              <span>N/A</span>
            <?php endif; ?>
          </td>
          <td>
            <strong><?php echo e((string) $row['member_code']); ?></strong><br>
            <small><?php echo e((string) ($row['card_number'] ?: 'No Card #')); ?></small>
          </td>
          <td>
            <strong><?php echo e((string) $row['full_name']); ?></strong><br>
            <small><?php echo e((string) $row['mobile']); ?> &bull; PIN <?php echo e((string) $row['pincode']); ?></small>
          </td>
          <td><?php echo e(os_card_type_label($cardType)); ?></td>
          <td><?php echo e($eligible); ?></td>
          <td>
            <strong><?php echo e($validity['state_label']); ?></strong><br>
            <small><?php echo e($validity['validity_text']); ?></small>
          </td>
          <td><?php echo e(date('d M Y, h:i A', strtotime((string) $row['last_updated_at']))); ?></td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</body>
</html><?php
    exit;
}

// ---------------------------------------------------------------------------
// POST Handlers (CSRF + PRG Pattern)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $postAction = trim((string) ($_POST['sync_action'] ?? ''));
    $redirectUrl = 'offline_sync.php';

    if ($postAction === 'single_entry') {
        try {
            $result = os_process_offline_discount_entry($pdo, $vendorId, $vendorUserId, $_POST);
            $flashType = match ($result['sync_status']) {
                'Synced' => 'success',
                'Duplicate Flagged' => 'danger',
                default => 'warning',
            };
            $_SESSION['os_flash'] = [
                'type' => $flashType,
                'message' => $result['message'],
            ];
        } catch (Throwable $e) {
            $_SESSION['os_flash'] = [
                'type' => 'danger',
                'message' => $e instanceof InvalidArgumentException
                    ? $e->getMessage()
                    : 'Failed to sync offline entry due to a database error.',
            ];
            if (!($e instanceof InvalidArgumentException)) {
                error_log('[Vendor Offline Sync] ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl . '#sync-section', true, 303);
        exit;
    }

    if ($postAction === 'csv_upload') {
        try {
            $file = $_FILES['offline_csv'] ?? null;
            if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Please select a valid CSV file to upload.');
            }
            if ((int) $file['size'] <= 0 || (int) $file['size'] > OFFLINE_CSV_MAX_BYTES) {
                throw new InvalidArgumentException('CSV file must be non-empty and under 1 MB.');
            }
            $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                throw new InvalidArgumentException('Only .csv files are accepted for batch offline sync.');
            }

            $handle = fopen((string) $file['tmp_name'], 'rb');
            if ($handle === false) {
                throw new RuntimeException('Unable to read uploaded CSV file.');
            }

            $header = fgetcsv($handle);
            if (!is_array($header) || $header === []) {
                fclose($handle);
                throw new InvalidArgumentException('CSV file is empty or missing a header row.');
            }

            // Strip UTF-8 BOM from first column if present
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $colMap = [];
            foreach ($header as $idx => $colName) {
                $norm = strtolower(trim((string) $colName));
                $colMap[$norm] = $idx;
            }

            $requiredCols = ['reference_id', 'member_id', 'bill_amount'];
            foreach ($requiredCols as $req) {
                if (!array_key_exists($req, $colMap)) {
                    fclose($handle);
                    throw new InvalidArgumentException('CSV missing required column "' . $req . '". Download the sample template to check column names.');
                }
            }

            $counts = ['synced' => 0, 'duplicate' => 0, 'pending' => 0, 'error' => 0];
            $rowErrors = [];
            $rowNum = 1;

            while (($csvRow = fgetcsv($handle)) !== false) {
                $rowNum++;
                if ($rowNum > OFFLINE_CSV_MAX_ROWS + 1) {
                    $rowErrors[] = 'Stopped after ' . OFFLINE_CSV_MAX_ROWS . ' rows (batch limit).';
                    break;
                }
                if ($csvRow === [null] || count(array_filter($csvRow, static fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $getCol = static function (string $name) use ($csvRow, $colMap): string {
                    if (!isset($colMap[$name])) {
                        return '';
                    }
                    return trim((string) ($csvRow[$colMap[$name]] ?? ''));
                };

                try {
                    $res = os_process_offline_discount_entry($pdo, $vendorId, $vendorUserId, [
                        'reference_id' => $getCol('reference_id'),
                        'member_identifier' => $getCol('member_id'),
                        'partner_ref' => $getCol('partner_asp_code') !== '' ? $getCol('partner_asp_code') : $getCol('partner_details'),
                        'transaction_at' => $getCol('transaction_date'),
                        'invoice_number' => $getCol('invoice_number'),
                        'bill_amount' => $getCol('bill_amount'),
                        'discount_percent' => $getCol('discount_percent'),
                        'discount_amount' => $getCol('discount_amount'),
                        'payable_amount' => $getCol('final_payable_amount') !== '' ? $getCol('final_payable_amount') : $getCol('payable_amount'),
                        'notes' => $getCol('notes'),
                    ]);

                    if ($res['sync_status'] === 'Synced') {
                        $counts['synced']++;
                    } elseif ($res['sync_status'] === 'Duplicate Flagged') {
                        $counts['duplicate']++;
                    } else {
                        $counts['pending']++;
                    }
                } catch (Throwable $rowEx) {
                    $counts['error']++;
                    if (!($rowEx instanceof InvalidArgumentException)) {
                        error_log('[Vendor Offline Sync CSV row ' . $rowNum . '] ' . $rowEx->getMessage());
                    }
                    if (count($rowErrors) < 5) {
                        $rowErrors[] = 'Row ' . $rowNum . ': ' . ($rowEx instanceof InvalidArgumentException ? $rowEx->getMessage() : 'Invalid data.');
                    }
                }
            }
            fclose($handle);

            $summary = sprintf(
                'Batch CSV sync finished — Synced: %d | Pending Admin/Member Match: %d | Duplicate Flagged: %d | Errors: %d.',
                $counts['synced'],
                $counts['pending'],
                $counts['duplicate'],
                $counts['error']
            );
            if ($rowErrors !== []) {
                $summary .= ' Details: ' . implode(' ; ', $rowErrors);
            }

            $_SESSION['os_flash'] = [
                'type' => ($counts['error'] > 0 || $counts['duplicate'] > 0) ? 'warning' : 'success',
                'message' => $summary,
            ];
        } catch (Throwable $e) {
            $_SESSION['os_flash'] = [
                'type' => 'danger',
                'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Could not process CSV upload.',
            ];
            if (!($e instanceof InvalidArgumentException)) {
                error_log('[Vendor Offline Sync CSV] ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl . '#sync-history', true, 303);
        exit;
    }

    if ($postAction === 'resync_pending') {
        $auditId = (int) ($_POST['audit_id'] ?? 0);
        try {
            if ($auditId <= 0) {
                throw new InvalidArgumentException('Invalid sync record ID.');
            }
            $aStmt = $pdo->prepare(
                'SELECT id, action, record_id, new_values
                 FROM audit_logs
                 WHERE id = :id AND user_id = :uid AND module = :mod AND action = "offline_discount_pending_match"
                 LIMIT 1'
            );
            $aStmt->execute([':id' => $auditId, ':uid' => $vendorUserId, ':mod' => OFFLINE_SYNC_MODULE]);
            $auditRow = $aStmt->fetch();
            if (!$auditRow) {
                throw new InvalidArgumentException('Pending sync record not found for your vendor account.');
            }
            $payload = json_decode((string) $auditRow['new_values'], true);
            if (!is_array($payload)) {
                throw new RuntimeException('Corrupt pending sync payload.');
            }

            $res = os_process_offline_discount_entry($pdo, $vendorId, $vendorUserId, [
                'reference_id' => $payload['reference_id'] ?? $auditRow['record_id'],
                'member_identifier' => $payload['member_identifier'] ?? '',
                'asp_id' => $payload['asp_id'] ?? 0,
                'partner_ref' => $payload['partner_details'] ?? '',
                'transaction_at' => $payload['transaction_at'] ?? '',
                'invoice_number' => $payload['invoice_number'] ?? '',
                'bill_amount' => $payload['bill_amount'] ?? '',
                'discount_percent' => $payload['discount_percent'] ?? '',
                'discount_amount' => $payload['discount_amount'] ?? '',
                'payable_amount' => $payload['payable_amount'] ?? '',
                'notes' => $payload['notes'] ?? '',
            ], $auditRow);

            $_SESSION['os_flash'] = [
                'type' => $res['sync_status'] === 'Synced' ? 'success' : ($res['sync_status'] === 'Duplicate Flagged' ? 'danger' : 'warning'),
                'message' => $res['message'],
            ];
        } catch (Throwable $e) {
            $_SESSION['os_flash'] = [
                'type' => 'danger',
                'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Re-sync failed.',
            ];
            if (!($e instanceof InvalidArgumentException)) {
                error_log('[Vendor Offline Sync Re-check] ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl . '#sync-history', true, 303);
        exit;
    }

    header('Location: ' . $redirectUrl, true, 303);
    exit;
}

// ---------------------------------------------------------------------------
// GET Data for Rendering
// ---------------------------------------------------------------------------
$snapshotTimestamp = date('d M Y, h:i:s A T');
$registerRows = os_fetch_member_register($pdo, $vendorId, $regSearch, $regCardFilter, 200);
$syncHistory = os_fetch_sync_history($pdo, $vendorUserId, $syncFilter, $syncSearch);

$syncCounts = ['total' => 0, 'synced' => 0, 'duplicate' => 0, 'pending' => 0];
foreach (os_fetch_sync_history($pdo, $vendorUserId, '', '') as $item) {
    if ($item['is_superseded']) {
        continue;
    }
    $syncCounts['total']++;
    if ($item['sync_status'] === 'Synced') {
        $syncCounts['synced']++;
    } elseif ($item['sync_status'] === 'Duplicate Flagged') {
        $syncCounts['duplicate']++;
    } else {
        $syncCounts['pending']++;
    }
}

$flash = $_SESSION['os_flash'] ?? null;
unset($_SESSION['os_flash']);

$centralHeader = __DIR__ . '/../../includes/header.php';
$centralFooter = __DIR__ . '/../../includes/footer.php';
$hasCentralHeader = is_file($centralHeader);
$hasCentralFooter = is_file($centralFooter);

$basePath = '../../';
$pageTitle = 'Offline Verification & Discount Sync - Aapla Sarthi';

if ($hasCentralHeader) {
    require_once $centralHeader;
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo e($pageTitle); ?></title>
</head>
<body class="os-fallback-body">
<?php
}
?>

<style>
  :root {
    --ref-blue: #0A3D8F;
    --ref-blue-deep: #0B3D91;
    --ref-green: #0E9F6E;
    --ref-bg: #EDF1F8;
    --ref-card: #FFFFFF;
    --ref-text: #1A2540;
    --ref-muted: #68748C;
    --ref-border: #DDE4F0;
    --ref-shadow: 0 8px 24px rgba(11, 61, 145, 0.08);
  }
  .site-header .brand-logo {
    width: 238px;
    height: auto;
    max-height: 68px;
    object-fit: contain;
    flex-shrink: 0;
  }
  @media (max-width: 420px) {
    .site-header .brand-logo {
      width: 205px;
      max-height: 58px;
      height: auto;
    }
  }
  .os-fallback-body {
    margin: 0;
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, "Noto Sans", "Noto Sans Devanagari", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
  }
  .os-workspace {
    background-color: var(--ref-bg);
    color: var(--ref-text);
    font-family: Inter, "Noto Sans", "Noto Sans Devanagari", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    padding-bottom: 48px;
  }
  .os-workspace * {
    box-sizing: border-box;
  }
  .os-container {
    width: 100%;
    max-width: 1280px;
    margin: 0 auto;
    padding: 0 20px;
  }
  .os-subbar {
    background-color: #FFFFFF;
    border-bottom: 1px solid #E5E7EB;
    box-shadow: 0 1px 3px rgba(11, 61, 145, 0.04);
  }
  .os-subbar-inner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-top: 12px;
    padding-bottom: 12px;
  }
  .os-vendor-id-group {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }
  .os-vendor-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.04em;
    background-color: #EEF4FF;
    color: var(--ref-blue-deep);
    border: 1px solid var(--ref-border);
  }
  .os-vendor-name {
    font-weight: 700;
    font-size: 14px;
    color: var(--ref-text);
    overflow-wrap: anywhere;
  }
  .os-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
  }
  .os-nav-link {
    font-size: 13px;
    font-weight: 600;
    color: #374151;
    text-decoration: none;
    transition: color 0.15s ease;
  }
  .os-nav-link:hover, .os-nav-link.is-active {
    color: var(--ref-blue);
  }
  .os-nav-link.is-active {
    font-weight: 800;
    text-decoration: underline;
    text-underline-offset: 6px;
    text-decoration-thickness: 2px;
  }
  .os-logout-btn {
    border: 1px solid #FCA5A5;
    border-radius: 999px;
    padding: 6px 14px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    color: #DC2626;
    background-color: #FFFFFF;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .os-logout-btn:hover {
    background-color: #FEF2F2;
    color: #B91C1C;
  }
  .os-main {
    padding-top: 24px;
    display: grid;
    gap: 22px;
  }
  .os-card {
    background-color: var(--ref-card);
    border: 1px solid var(--ref-border);
    border-radius: 16px;
    box-shadow: var(--ref-shadow);
    padding: 22px 24px;
    min-width: 0;
  }
  .os-eyebrow {
    font-size: 11.5px;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--ref-blue);
    margin: 0 0 4px;
  }
  .os-title {
    margin: 0 0 6px;
    font-size: 22px;
    font-weight: 800;
    color: var(--ref-blue);
    line-height: 1.25;
  }
  .os-subtitle {
    margin: 0;
    font-size: 13.5px;
    color: var(--ref-muted);
    line-height: 1.5;
  }
  .os-notice {
    background-color: #FFFBEB;
    border: 1px solid #F59E0B;
    border-left: 5px solid #D97706;
    color: #78350F;
    border-radius: 12px;
    padding: 12px 16px;
    font-size: 13px;
    line-height: 1.5;
  }
  .os-flash {
    border-radius: 12px;
    padding: 13px 16px;
    font-size: 13.5px;
    font-weight: 600;
    border: 1px solid transparent;
  }
  .os-flash-success { background: #ECFDF5; border-color: #A7F3D0; color: #065F46; }
  .os-flash-warning { background: #FFFBEB; border-color: #FDE68A; color: #92400E; }
  .os-flash-danger  { background: #FEF2F2; border-color: #FECACA; color: #991B1B; }
  .os-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
  }
  .os-kpi {
    background: #F8FAFD;
    border: 1px solid var(--ref-border);
    border-radius: 12px;
    padding: 14px 16px;
  }
  .os-kpi-label { font-size: 11px; font-weight: 700; text-transform: uppercase; color: var(--ref-muted); }
  .os-kpi-val { font-size: 24px; font-weight: 800; color: var(--ref-blue); margin-top: 4px; }
  .os-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
    justify-content: space-between;
  }
  .os-form-row {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
  }
  .os-grid-2 {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
  }
  .os-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
  }
  .os-field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: var(--ref-text);
    margin-bottom: 5px;
  }
  .os-input, .os-select, .os-textarea {
    width: 100%;
    padding: 9px 11px;
    border: 1px solid #CBD5E1;
    border-radius: 9px;
    font-size: 13.5px;
    font-family: inherit;
    color: var(--ref-text);
    background-color: #FFFFFF;
  }
  .os-input[readonly] {
    background-color: #F1F5F9;
    font-weight: 700;
    color: var(--ref-blue);
  }
  .os-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 9px 15px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 700;
    font-family: inherit;
    text-decoration: none;
    cursor: pointer;
    border: 1px solid transparent;
    white-space: nowrap;
  }
  .os-btn-primary { background-color: var(--ref-blue); color: #FFFFFF; }
  .os-btn-primary:hover { background-color: #082F70; }
  .os-btn-green { background-color: var(--ref-green); color: #FFFFFF; }
  .os-btn-outline { background-color: #FFFFFF; color: var(--ref-blue); border-color: #CBD5E1; }
  .os-btn-outline:hover { border-color: var(--ref-blue); background-color: #F4F7FC; }
  .os-btn-sm { padding: 5px 10px; font-size: 12px; }
  .os-table-wrap {
    width: 100%;
    overflow-x: auto;
  }
  .os-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }
  .os-table th, .os-table td {
    padding: 10px 9px;
    border-bottom: 1px solid #E2E8F0;
    text-align: left;
    vertical-align: top;
  }
  .os-table th {
    background-color: #F8FAFD;
    color: #475569;
    font-size: 11.5px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }
  .os-avatar {
    width: 44px;
    height: 44px;
    border-radius: 8px;
    object-fit: cover;
    border: 1px solid #CBD5E1;
    display: block;
  }
  .os-avatar-fallback {
    width: 44px;
    height: 44px;
    border-radius: 8px;
    background: #EEF4FF;
    color: var(--ref-blue);
    border: 1px solid #CFDDF5;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    font-size: 14px;
  }
  .os-badge {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
  }
  .os-badge-ok { background: #DCFCE7; color: #166534; }
  .os-badge-warn { background: #FEF3C7; color: #92400E; }
  .os-badge-bad { background: #FEE2E2; color: #991B1B; }
  .os-badge-muted { background: #E5E7EB; color: #374151; }
  .os-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 12px;
    font-weight: 700;
    color: var(--ref-blue);
    background: #EEF4FF;
    padding: 2px 7px;
    border-radius: 6px;
    display: inline-block;
  }
  .os-print-only { display: none; }
  @media (max-width: 900px) {
    .os-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .os-grid-2, .os-grid-3 { grid-template-columns: 1fr; }
  }
  @media (max-width: 560px) {
    .os-kpi-grid { grid-template-columns: 1fr; }
    .os-card { padding: 16px; }
  }
  @media print {
    .site-header, .site-footer, .os-subbar, .no-print { display: none !important; }
    .os-workspace { background: #FFFFFF !important; padding: 0 !important; }
    .os-container { max-width: 100% !important; padding: 0 !important; }
    .os-card { border: none !important; box-shadow: none !important; padding: 0 !important; }
    .os-print-only { display: block !important; margin-bottom: 12px; }
    .os-table { font-size: 11px !important; }
  }
</style>

<div class="os-workspace">
  <div class="os-subbar">
    <div class="os-container os-subbar-inner">
      <div class="os-vendor-id-group">
        <span class="os-vendor-badge">Vendor Code: <?php echo e((string) $vendor['vendor_code']); ?></span>
        <span class="os-vendor-name"><?php echo e((string) $vendor['business_name']); ?></span>
      </div>
      <nav class="os-nav" aria-label="Vendor Portal Navigation">
        <a href="dashboard.php" class="os-nav-link">Dashboard</a>
        <a href="members.php" class="os-nav-link">Members</a>
        <a href="ledger.php" class="os-nav-link">Ledger</a>
        <a href="reports.php" class="os-nav-link">Reports</a>
        <a href="profile.php" class="os-nav-link">Profile</a>
        <form method="post" action="logout.php" style="display:inline;margin:0;">
          <?php echo csrf_input(); ?>
          <button type="submit" class="os-logout-btn">Logout</button>
        </form>
      </nav>
    </div>
  </div>

  <div class="os-container os-main">
    <!-- Hero / Overview -->
    <section class="os-card no-print">
      <div class="os-toolbar" style="align-items:flex-start;">
        <div>
          <p class="os-eyebrow">Outage Fallback</p>
          <h1 class="os-title">Offline Verification &amp; Manual Discount Entry Sync</h1>
          <p class="os-subtitle">
            Export or print your point-in-time Offline Member Register before or during outages, then upload and reconcile manual discount entries with automatic duplicate detection once connectivity returns.
          </p>
        </div>
        <a href="dashboard.php" class="os-btn os-btn-outline">&larr; Back to Dashboard</a>
      </div>

      <div class="os-kpi-grid" style="margin-top:16px;">
        <div class="os-kpi">
          <div class="os-kpi-label">Register Snapshot Rows</div>
          <div class="os-kpi-val"><?php echo e((string) count($registerRows)); ?></div>
        </div>
        <div class="os-kpi">
          <div class="os-kpi-label">Synced Transactions</div>
          <div class="os-kpi-val" style="color:#0E9F6E;"><?php echo e((string) $syncCounts['synced']); ?></div>
        </div>
        <div class="os-kpi">
          <div class="os-kpi-label">Pending Admin/Member Match</div>
          <div class="os-kpi-val" style="color:#B45309;"><?php echo e((string) $syncCounts['pending']); ?></div>
        </div>
        <div class="os-kpi">
          <div class="os-kpi-label">Duplicate Flagged</div>
          <div class="os-kpi-val" style="color:#B91C1C;"><?php echo e((string) $syncCounts['duplicate']); ?></div>
        </div>
      </div>
    </section>

    <?php if (is_array($flash)): ?>
      <div class="os-flash os-flash-<?php echo e((string) ($flash['type'] ?? 'warning')); ?> no-print" role="status">
        <?php echo e((string) ($flash['message'] ?? '')); ?>
      </div>
    <?php endif; ?>

    <!-- DELIVERABLE 1: Printable / Downloadable Offline Member Register -->
    <section class="os-card" id="offline-register">
      <div class="os-print-only">
        <h2 style="margin:0 0 4px; color:#0A3D8F;">Aapla Sarthi &mdash; Offline Member Register</h2>
        <div style="font-size:12px; color:#475569;">
          Vendor: <strong><?php echo e((string) $vendor['business_name']); ?></strong> (<?php echo e((string) $vendor['vendor_code']); ?>) &bull;
          Generated: <strong><?php echo e($snapshotTimestamp); ?></strong>
        </div>
      </div>

      <div class="os-toolbar no-print" style="margin-bottom:14px;">
        <div>
          <p class="os-eyebrow">Deliverable 1 &bull; Outage Verification</p>
          <h2 class="os-title" style="font-size:19px;">Offline Member Verification Register</h2>
          <p class="os-subtitle">Snapshot generated: <strong><?php echo e($snapshotTimestamp); ?></strong></p>
        </div>
        <div style="display:flex; flex-wrap:wrap; gap:8px;">
          <button type="button" class="os-btn os-btn-outline" onclick="window.print();">Print / Save PDF</button>
          <a href="offline_sync.php?<?php echo e(http_build_query(['export' => 'register_html', 'reg_q' => $regSearch, 'reg_card' => $regCardFilter])); ?>" class="os-btn os-btn-primary">Download Offline HTML</a>
          <a href="offline_sync.php?<?php echo e(http_build_query(['export' => 'register_csv', 'reg_q' => $regSearch, 'reg_card' => $regCardFilter])); ?>" class="os-btn os-btn-green">Download CSV</a>
        </div>
      </div>

      <div class="os-notice" style="margin-bottom:14px;">
        <strong>POINT-IN-TIME SNAPSHOT NOTICE:</strong> Offline member records reflect eligibility and card status strictly as of
        <strong><?php echo e($snapshotTimestamp); ?></strong>. Any renewals, cancellations, or blocks processed after this snapshot will not appear offline; always verify live status once internet connectivity is restored.
      </div>

      <form method="get" action="offline_sync.php#offline-register" class="os-form-row no-print" style="margin-bottom:14px;">
        <div class="os-field" style="flex:1 1 240px;">
          <label for="reg_q">Search Member Register</label>
          <input type="search" id="reg_q" name="reg_q" class="os-input" value="<?php echo e($regSearch); ?>" placeholder="Member ID, Card No., Name or Mobile">
        </div>
        <div class="os-field" style="width:180px;">
          <label for="reg_card">Card Type</label>
          <select id="reg_card" name="reg_card" class="os-select">
            <option value="all" <?php echo $regCardFilter === 'all' ? 'selected' : ''; ?>>All Card Types</option>
            <option value="health" <?php echo $regCardFilter === 'health' ? 'selected' : ''; ?>>Health Card (H)</option>
            <option value="gold" <?php echo $regCardFilter === 'gold' ? 'selected' : ''; ?>>Gold Card (G)</option>
            <option value="none" <?php echo $regCardFilter === 'none' ? 'selected' : ''; ?>>Free Awareness</option>
          </select>
        </div>
        <button type="submit" class="os-btn os-btn-primary">Filter Register</button>
        <?php if ($regSearch !== '' || $regCardFilter !== 'all'): ?>
          <a href="offline_sync.php#offline-register" class="os-btn os-btn-outline">Reset</a>
        <?php endif; ?>
      </form>

      <div class="os-table-wrap">
        <table class="os-table">
          <thead>
            <tr>
              <th>Photo</th>
              <th>Member ID / Card</th>
              <th>Member Name</th>
              <th>Card Type</th>
              <th>Eligible Categories</th>
              <th>Validity Date</th>
              <th>Last Updated</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($registerRows === []): ?>
              <tr>
                <td colspan="7" style="text-align:center; padding:24px; color:var(--ref-muted);">
                  No registered members found under your vendor account for this filter.
                </td>
              </tr>
            <?php else: foreach ($registerRows as $row):
                $cardType = (string) ($row['effective_card_type'] ?? 'none');
                $eligible = os_eligible_categories($cardType, (float) ($row['registration_amount'] ?? 0), $catalog);
                $validity = os_validity_summary($row);
                $photo = os_resolve_member_photo($row['photograph_path'] ?? null, (int) ($row['id'] ?? 0));
                $initials = strtoupper(mb_substr(trim((string) $row['full_name']), 0, 2));
            ?>
              <tr>
                <td>
                  <?php if ($photo['rel_url'] !== null): ?>
                    <img src="<?php echo e($photo['rel_url']); ?>" alt="<?php echo e((string) $row['full_name']); ?>" class="os-avatar" loading="lazy">
                  <?php else: ?>
                    <div class="os-avatar-fallback" aria-label="No photo"><?php echo e($initials !== '' ? $initials : 'AS'); ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="os-code"><?php echo e((string) $row['member_code']); ?></span>
                  <div style="font-size:11.5px; color:var(--ref-muted); margin-top:4px;">
                    Card: <strong><?php echo e((string) ($row['card_number'] ?: 'Not generated')); ?></strong>
                  </div>
                </td>
                <td>
                  <strong><?php echo e((string) $row['full_name']); ?></strong>
                  <div style="font-size:12px; color:var(--ref-muted); margin-top:2px;">
                    <?php echo e((string) $row['mobile']); ?> &bull; PIN <?php echo e((string) $row['pincode']); ?>
                  </div>
                </td>
                <td><?php echo e(os_card_type_label($cardType)); ?></td>
                <td style="max-width:290px; font-size:12px; line-height:1.45;"><?php echo e($eligible); ?></td>
                <td>
                  <span class="os-badge <?php echo e($validity['badge_class']); ?>"><?php echo e($validity['state_label']); ?></span>
                  <div style="font-size:11.5px; color:var(--ref-muted); margin-top:4px;"><?php echo e($validity['validity_text']); ?></div>
                </td>
                <td style="white-space:nowrap; font-size:12px;">
                  <?php echo e(date('d M Y', strtotime((string) $row['last_updated_at']))); ?>
                  <div style="color:var(--ref-muted);"><?php echo e(date('h:i A', strtotime((string) $row['last_updated_at']))); ?></div>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- DELIVERABLE 2: Offline Discount Entry Upload & Sync -->
    <section class="os-card no-print" id="sync-section">
      <p class="os-eyebrow">Deliverable 2 &bull; Outage Transaction Reconciliation</p>
      <h2 class="os-title" style="font-size:19px;">Offline Discount Entry Upload &amp; Sync</h2>
      <p class="os-subtitle" style="margin-bottom:16px;">
        Submit manual discount slips recorded during internet or electricity outages, or batch-upload a CSV sheet. Entries automatically run duplicate protection and coordinate with <code>discount_purchases</code> &amp; <code>discount_transactions</code>.
      </p>

      <div class="os-grid-2">
        <!-- Manual Single Entry Form -->
        <form method="post" action="offline_sync.php" style="border:1px solid var(--ref-border); border-radius:12px; padding:18px; background:#FBFDFF;">
          <?php echo csrf_input(); ?>
          <input type="hidden" name="sync_action" value="single_entry">

          <h3 style="margin:0 0 12px; font-size:16px; color:var(--ref-blue);">Single Manual Discount Entry</h3>

          <div class="os-grid-2" style="gap:12px; margin-bottom:12px;">
            <div class="os-field">
              <label for="reference_id">Transaction Reference ID *</label>
              <input type="text" id="reference_id" name="reference_id" class="os-input" required maxlength="80" placeholder="e.g. OFF-20261216-001">
            </div>
            <div class="os-field">
              <label for="member_identifier">Member ID / Card Number *</label>
              <input type="text" id="member_identifier" name="member_identifier" class="os-input" required maxlength="40" list="vendorMemberSuggestions" placeholder="e.g. ASM-... or H...">
              <datalist id="vendorMemberSuggestions">
                <?php foreach ($registerRows as $mr): ?>
                  <option value="<?php echo e((string) $mr['member_code']); ?>"><?php echo e((string) $mr['full_name']); ?></option>
                  <?php if (!empty($mr['card_number'])): ?>
                    <option value="<?php echo e((string) $mr['card_number']); ?>"><?php echo e((string) $mr['full_name'] . ' (' . $mr['member_code'] . ')'); ?></option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </datalist>
            </div>
          </div>

          <div class="os-grid-2" style="gap:12px; margin-bottom:12px;">
            <div class="os-field">
              <label for="asp_id">Partner (Approved ASP)</label>
              <select id="asp_id" name="asp_id" class="os-select">
                <option value="0">-- Select Approved Partner (or enter manually) --</option>
                <?php foreach ($partners as $p): ?>
                  <option value="<?php echo e((string) ((int) $p['id'])); ?>">
                    <?php echo e((string) $p['business_name'] . ' (' . $p['asp_code'] . ')'); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="os-field">
              <label for="partner_ref">Manual Partner Code / Details (if unlisted)</label>
              <input type="text" id="partner_ref" name="partner_ref" class="os-input" maxlength="150" placeholder="e.g. ASP0001 or Shop Name">
            </div>
          </div>

          <div class="os-grid-2" style="gap:12px; margin-bottom:12px;">
            <div class="os-field">
              <label for="transaction_at">Outage Transaction Date &amp; Time</label>
              <input type="datetime-local" id="transaction_at" name="transaction_at" class="os-input" value="<?php echo e(date('Y-m-d\TH:i')); ?>">
            </div>
            <div class="os-field">
              <label for="invoice_number">Paper Bill / Invoice Number</label>
              <input type="text" id="invoice_number" name="invoice_number" class="os-input" maxlength="100" placeholder="Optional slip/invoice #">
            </div>
          </div>

          <div class="os-grid-2" style="gap:12px; margin-bottom:12px;">
            <div class="os-field">
              <label for="bill_amount">Bill Amount (&#8377;) *</label>
              <input type="number" step="0.01" min="0.01" id="bill_amount" name="bill_amount" class="os-input" required placeholder="0.00">
            </div>
            <div class="os-field">
              <label for="discount_percent">Discount Percentage (%)</label>
              <input type="number" step="0.01" min="0" max="100" id="discount_percent" name="discount_percent" class="os-input" placeholder="e.g. 15.00">
            </div>
          </div>

          <div class="os-grid-2" style="gap:12px; margin-bottom:12px;">
            <div class="os-field">
              <label for="discount_amount">Discount Amount (&#8377;) *</label>
              <input type="number" step="0.01" min="0" id="discount_amount" name="discount_amount" class="os-input" required placeholder="0.00">
            </div>
            <div class="os-field">
              <label for="payable_amount">Final Payable Amount (&#8377;)</label>
              <input type="number" step="0.01" min="0" id="payable_amount" name="payable_amount" class="os-input" readonly placeholder="Auto-calculated">
            </div>
          </div>

          <div class="os-field" style="margin-bottom:14px;">
            <label for="notes">Transaction / Outage Notes</label>
            <textarea id="notes" name="notes" rows="2" maxlength="300" class="os-textarea" placeholder="Optional note (e.g. power outage slip #12)"></textarea>
          </div>

          <button type="submit" class="os-btn os-btn-primary" style="width:100%;">Submit &amp; Sync Offline Discount Entry</button>
        </form>

        <!-- Bulk CSV Upload Form -->
        <div style="border:1px solid var(--ref-border); border-radius:12px; padding:18px; background:#FBFDFF; display:flex; flex-direction:column; justify-content:space-between; gap:14px;">
          <div>
            <h3 style="margin:0 0 8px; font-size:16px; color:var(--ref-blue);">Batch CSV Upload &amp; Sync</h3>
            <p class="os-subtitle" style="margin-bottom:14px;">
              Recorded multiple outage transactions offline in Excel or LibreOffice? Download the CSV template, fill your rows, and upload here. Every row undergoes duplicate checking and sync tracking.
            </p>

            <div style="margin-bottom:14px;">
              <a href="offline_sync.php?export=sample_csv" class="os-btn os-btn-outline">Download Sample CSV Template</a>
            </div>

            <form method="post" action="offline_sync.php" enctype="multipart/form-data">
              <?php echo csrf_input(); ?>
              <input type="hidden" name="sync_action" value="csv_upload">

              <div class="os-field" style="margin-bottom:12px;">
                <label for="offline_csv">Select Outage Transactions CSV (max 1 MB, up to 200 rows)</label>
                <input type="file" id="offline_csv" name="offline_csv" accept=".csv,text/csv" class="os-input" required>
              </div>
              <button type="submit" class="os-btn os-btn-green" style="width:100%;">Upload &amp; Sync CSV Batch</button>
            </form>
          </div>

          <div style="background:#F1F5F9; border-radius:10px; padding:12px; font-size:12px; color:#334155; line-height:1.55;">
            <strong>Reconciliation Rules:</strong><br>
            &bull; <span class="os-badge os-badge-ok">Synced</span> — Valid Member + Partner matched &amp; pushed to <code>discount_transactions</code>.<br>
            &bull; <span class="os-badge os-badge-warn">Pending Admin/Member Match</span> — Member or Partner not yet active/matched; queued with Re-Sync button.<br>
            &bull; <span class="os-badge os-badge-bad">Duplicate Flagged</span> — Duplicate Reference ID or identical bill/discount blocked automatically.
          </div>
        </div>
      </div>
    </section>

    <!-- DELIVERABLE 3: Sync Status Tracking & Reconciliation Log -->
    <section class="os-card no-print" id="sync-history">
      <div class="os-toolbar" style="margin-bottom:14px;">
        <div>
          <p class="os-eyebrow">Deliverable 3 &bull; Duplicate Detection &amp; Reconciliation</p>
          <h2 class="os-title" style="font-size:19px;">Offline Sync Status Tracking</h2>
        </div>

        <form method="get" action="offline_sync.php#sync-history" class="os-form-row">
          <div class="os-field" style="width:210px;">
            <label for="sync_status">Sync Status</label>
            <select id="sync_status" name="sync_status" class="os-select">
              <option value="">All Sync Statuses</option>
              <?php foreach ($allowedSyncFilters as $sf): ?>
                <option value="<?php echo e($sf); ?>" <?php echo $syncFilter === $sf ? 'selected' : ''; ?>><?php echo e($sf); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="os-field" style="width:210px;">
            <label for="sync_q">Search Reference / Member</label>
            <input type="search" id="sync_q" name="sync_q" class="os-input" value="<?php echo e($syncSearch); ?>" placeholder="Ref ID, Member, Partner">
          </div>
          <button type="submit" class="os-btn os-btn-primary">Filter</button>
          <?php if ($syncFilter !== '' || $syncSearch !== ''): ?>
            <a href="offline_sync.php#sync-history" class="os-btn os-btn-outline">Reset</a>
          <?php endif; ?>
        </form>
      </div>

      <div class="os-table-wrap">
        <table class="os-table">
          <thead>
            <tr>
              <th>Logged At</th>
              <th>Reference ID</th>
              <th>Member ID</th>
              <th>Partner / Details</th>
              <th>Amounts (Bill / Disc / Payable)</th>
              <th>Sync Status</th>
              <th>Admin / Reconciliation</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($syncHistory === []): ?>
              <tr>
                <td colspan="7" style="text-align:center; padding:24px; color:var(--ref-muted);">
                  No offline discount entries have been uploaded yet.
                </td>
              </tr>
            <?php else: foreach ($syncHistory as $item):
                $p = $item['payload'];
                $st = $item['sync_status'];
                $badgeClass = match ($st) {
                    'Synced' => 'os-badge-ok',
                    'Duplicate Flagged' => 'os-badge-bad',
                    default => 'os-badge-warn',
                };
            ?>
              <tr>
                <td style="white-space:nowrap; font-size:12px;">
                  <?php echo e(date('d M Y', strtotime($item['logged_at']))); ?>
                  <div style="color:var(--ref-muted);"><?php echo e(date('h:i A', strtotime($item['logged_at']))); ?></div>
                </td>
                <td>
                  <span class="os-code"><?php echo e($item['reference_id']); ?></span>
                  <?php if (!empty($p['invoice_number'])): ?>
                    <div style="font-size:11.5px; color:var(--ref-muted); margin-top:3px;">Inv: <?php echo e((string) $p['invoice_number']); ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <strong><?php echo e((string) ($p['matched_member_code'] ?: ($p['member_identifier'] ?? '-'))); ?></strong>
                  <?php if (!empty($p['matched_member_name'])): ?>
                    <div style="font-size:11.5px; color:var(--ref-muted);"><?php echo e((string) $p['matched_member_name']); ?></div>
                  <?php endif; ?>
                </td>
                <td style="max-width:220px;">
                  <div><?php echo e((string) ($p['partner_details'] ?? '-')); ?></div>
                  <?php if (!empty($p['transaction_at'])): ?>
                    <div style="font-size:11.5px; color:var(--ref-muted);">Txn: <?php echo e(date('d M Y, h:i A', strtotime((string) $p['transaction_at']))); ?></div>
                  <?php endif; ?>
                </td>
                <td style="white-space:nowrap; font-size:12.5px;">
                  Bill: <strong>&#8377;<?php echo e(number_format((float) ($p['bill_amount'] ?? 0), 2)); ?></strong><br>
                  Disc: &#8377;<?php echo e(number_format((float) ($p['discount_amount'] ?? 0), 2)); ?> (<?php echo e(number_format((float) ($p['discount_percent'] ?? 0), 2)); ?>%)<br>
                  Payable: <strong style="color:#0E9F6E;">&#8377;<?php echo e(number_format((float) ($p['payable_amount'] ?? 0), 2)); ?></strong>
                </td>
                <td>
                  <span class="os-badge <?php echo e($badgeClass); ?>"><?php echo e($st); ?></span>
                  <?php if (!empty($p['status_reason'])): ?>
                    <div style="font-size:11.5px; color:var(--ref-muted); margin-top:4px; max-width:240px;">
                      <?php echo e((string) $p['status_reason']); ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <div style="font-size:12px; font-weight:700; color:var(--ref-text);"><?php echo e($item['recon_label']); ?></div>
                  <?php if ($st === 'Pending Admin/Member Match' && !$item['is_superseded']): ?>
                    <form method="post" action="offline_sync.php" style="margin-top:6px;">
                      <?php echo csrf_input(); ?>
                      <input type="hidden" name="sync_action" value="resync_pending">
                      <input type="hidden" name="audit_id" value="<?php echo e((string) $item['audit_id']); ?>">
                      <button type="submit" class="os-btn os-btn-outline os-btn-sm">Re-Check &amp; Sync</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</div>

<script>
(function () {
  var billEl = document.getElementById('bill_amount');
  var pctEl = document.getElementById('discount_percent');
  var discEl = document.getElementById('discount_amount');
  var payEl = document.getElementById('payable_amount');
  if (!billEl || !pctEl || !discEl || !payEl) {
    return;
  }

  function updatePayable() {
    var bill = parseFloat(billEl.value) || 0;
    var disc = parseFloat(discEl.value) || 0;
    if (bill > 0) {
      var clamped = Math.max(0, Math.min(bill, disc));
      payEl.value = (bill - clamped).toFixed(2);
    } else {
      payEl.value = '';
    }
  }

  pctEl.addEventListener('input', function () {
    var bill = parseFloat(billEl.value) || 0;
    var pct = parseFloat(pctEl.value);
    if (bill > 0 && !isNaN(pct)) {
      var clampedPct = Math.max(0, Math.min(100, pct));
      discEl.value = ((bill * clampedPct) / 100).toFixed(2);
    }
    updatePayable();
  });

  discEl.addEventListener('input', function () {
    var bill = parseFloat(billEl.value) || 0;
    var disc = parseFloat(discEl.value);
    if (bill > 0 && !isNaN(disc)) {
      var clampedDisc = Math.max(0, Math.min(bill, disc));
      pctEl.value = ((clampedDisc * 100) / bill).toFixed(2);
    }
    updatePayable();
  });

  billEl.addEventListener('input', function () {
    var bill = parseFloat(billEl.value) || 0;
    var pct = parseFloat(pctEl.value);
    if (bill > 0 && !isNaN(pct) && pctEl.value !== '') {
      discEl.value = ((bill * Math.max(0, Math.min(100, pct))) / 100).toFixed(2);
    }
    updatePayable();
  });
})();
</script>

<?php
if ($hasCentralFooter) {
    require_once $centralFooter;
} else {
    ?>
</body>
</html>
<?php
}