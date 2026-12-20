<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__ . '/purchase_rows.php';

const DISCOUNT_LIST_PURCHASE_COLUMNS = <<<'SQL'
    dp.purchase_reference, UNIX_TIMESTAMP(dp.created_at) AS purchase_created_at,
    purchase_progress.member_submission_status, purchase_progress.asp_submission_status
    SQL;

const DISCOUNT_LIST_PURCHASE_SOURCE = <<<'SQL'
    FROM discount_purchases dp
    JOIN discount_purchase_submission_status purchase_progress ON purchase_progress.purchase_id = dp.purchase_id
    SQL;

/**
 * Page through purchases for a trusted session participant. Each row has only the caller's submission details.
 * @return array{items:list<array>,has_more:bool}
 */
function list_discount_history(
    PDO $pdo,
    DiscountParticipant $actor,
    int $limit = 25,
    int $offset = 0,
    array $filters = [],
): array {
    [$conditions, $params] = discount_list_filters($filters, false);
    $isMember = $actor->entryMode === 'member';
    $profileTable = $isMember ? 'members' : 'service_providers';
    $profileColumn = $isMember ? 'member_id' : 'asp_id';
    $conditions[] = "dp.{$profileColumn} = CAST(:profile_id AS UNSIGNED)";
    $params += ['profile_id' => $actor->profileId, 'account_id' => $actor->userId, 'own_mode' => $actor->entryMode];
    $purchaseColumns = DISCOUNT_LIST_PURCHASE_COLUMNS;
    $entryColumns = discount_list_entry_columns('own_entry');
    $source = DISCOUNT_LIST_PURCHASE_SOURCE;
    [$rows, $hasMore] = discount_list_page($pdo, <<<SQL
        SELECT {$purchaseColumns}, {$entryColumns}
        {$source}
        JOIN {$profileTable} profile
            ON profile.id = dp.{$profileColumn} AND profile.user_id = CAST(:account_id AS UNSIGNED)
        LEFT JOIN discount_transactions own_entry
            ON own_entry.purchase_id = dp.purchase_id AND own_entry.entry_mode = :own_mode
        SQL, $conditions, $params, $limit, $offset);

    $emptyEntry = [
        'reference_id' => null, 'status' => null, 'created_at' => null, 'verified_at' => null,
        'bill_amount' => null, 'discount_amount' => null, 'payable_amount' => null, 'discount_percent' => null,
    ];
    $items = array_map(static fn(array $row): array => discount_list_progress($row)
        + ['entry_mode' => $actor->entryMode, 'comparison' => 'unresolved']
        + (discount_list_entry($row, 'own_entry') ?? $emptyEntry), $rows);
    return ['items' => $items, 'has_more' => $hasMore];
}

/**
 * Page through one row per purchase for an Admin. Use get_discount_review() for the full entry details.
 * @return array{items:list<array>,has_more:bool}
 */
function list_admin_discount_purchases(PDO $pdo, int $limit = 25, int $offset = 0, array $filters = [], ?array $after = null): array
{
    if (!function_exists('has_role') || !\has_role('admin')) {
        return ['items' => [], 'has_more' => false];
    }
    [$conditions, $params] = discount_list_filters($filters, true);
    if ($after !== null) {
        $conditions[] = '(dp.created_at < FROM_UNIXTIME(:before_date) OR
            (dp.created_at = FROM_UNIXTIME(:same_date) AND dp.purchase_id < CAST(:before_id AS UNSIGNED)))';
        $timestamp = discount_storage_uint($after['purchase_created_at']);
        $params += ['before_date'=>$timestamp, 'same_date'=>$timestamp, 'before_id'=>discount_id($after['purchase_id'])];
    }
    $purchaseColumns = DISCOUNT_LIST_PURCHASE_COLUMNS;
    $memberColumns = discount_list_entry_columns('member_entry');
    $aspColumns = discount_list_entry_columns('asp_entry');
    $source = DISCOUNT_LIST_PURCHASE_SOURCE;
    // The shared schema permits a single entry per (purchase_id, entry_mode).
    [$rows, $hasMore] = discount_list_page($pdo, <<<SQL
        SELECT dp.purchase_id, dp.member_id, dp.asp_id, {$purchaseColumns}, {$memberColumns}, {$aspColumns},
               mem.full_name AS member_name, sp.business_name AS asp_name,
               member_entry.member_id AS member_owner, member_entry.asp_id AS member_other,
               member_entry.invoice_number AS member_invoice, member_entry.verified_by AS member_verifier,
               asp_entry.asp_id AS asp_owner, asp_entry.member_id AS asp_other,
               asp_entry.invoice_number AS asp_invoice, asp_entry.verified_by AS asp_verifier,
               CASE WHEN (member_entry.id IS NOT NULL AND NOT (member_entry.entered_by <=> mem.user_id))
                      OR (asp_entry.id IS NOT NULL AND NOT (asp_entry.entered_by <=> sp.user_id))
                    THEN 0 ELSE 1 END AS participant_authored
        {$source}
        LEFT JOIN members mem ON mem.id = dp.member_id
        LEFT JOIN service_providers sp ON sp.id = dp.asp_id
        LEFT JOIN discount_transactions member_entry
            ON member_entry.purchase_id = dp.purchase_id AND member_entry.entry_mode = 'member'
        LEFT JOIN discount_transactions asp_entry
            ON asp_entry.purchase_id = dp.purchase_id AND asp_entry.entry_mode = 'ASP'
        SQL, $conditions, $params, $limit, $offset);

    $items = array_map(static fn(array $row): array => discount_list_progress($row) + [
        'purchase_id' => discount_id($row['purchase_id']),
        'member_id' => $row['member_id'] === null ? null : discount_id($row['member_id']),
        'asp_id' => $row['asp_id'] === null ? null : discount_id($row['asp_id']),
        'member_name' => $row['member_name'] ?? null,
        'asp_name' => $row['asp_name'] ?? null,
        'member_entry' => discount_admin_entry($row, 'member'),
        'asp_entry' => discount_admin_entry($row, 'asp'),
        'reconciliation_required' => null,
        'participant_authored' => discount_storage_uint($row['participant_authored']) === 1,
    ], $rows);
    return ['items' => $items, 'has_more' => $hasMore];
}

/** Keep actual submission ownership and invoice separate from the purchase profiles. */
function discount_admin_entry(array $row, string $side): ?array
{
    $entry = discount_list_entry($row, $side . '_entry');
    if ($entry === null) {
        return null;
    }
    $member = $side === 'member';
    return $entry + [
        'purchase_id' => discount_id($row['purchase_id']),
        'entry_mode' => $member ? 'member' : 'ASP',
        'member_id' => $row[$side . ($member ? '_owner' : '_other')] ?? null,
        'asp_id' => $row[$side . ($member ? '_other' : '_owner')] ?? null,
        'invoice_number' => $row[$side . '_invoice'] ?? null,
        'verified_by' => isset($row[$side . '_verifier']) ? discount_id($row[$side . '_verifier']) : null,
    ];
}

/** @internal Only the fixed entry aliases above are passed here. */
function discount_list_entry_columns(string $alias): string
{
    return <<<SQL
        {$alias}.reference_id AS {$alias}_reference_id, {$alias}.status AS {$alias}_status,
        UNIX_TIMESTAMP({$alias}.created_at) AS {$alias}_created_at, UNIX_TIMESTAMP({$alias}.verified_at) AS {$alias}_verified_at,
        {$alias}.bill_amount AS {$alias}_bill_amount, {$alias}.discount_amount AS {$alias}_discount_amount,
        {$alias}.payable_amount AS {$alias}_payable_amount, {$alias}.discount_percent AS {$alias}_discount_percent
        SQL;
}

/** @internal */
function discount_list_entry(array $row, string $alias): ?array
{
    $reference = $row[$alias . '_reference_id'];
    if ($reference === null) {
        return null;
    }
    $status = $row[$alias . '_status'];
    if (!in_array($status, ['pending', 'verified', 'rejected'], true)) {
        throw new RuntimeException('Invalid stored discount status.');
    }
    $verifiedAt = $row[$alias . '_verified_at'];
    return [
        'reference_id' => discount_storage_reference($reference),
        'status' => $status,
        'created_at' => discount_storage_uint($row[$alias . '_created_at']),
        'verified_at' => $verifiedAt === null ? null : discount_storage_uint($verifiedAt),
    ] + discount_canonical_amounts([
        'bill_amount' => $row[$alias . '_bill_amount'],
        'discount_amount' => $row[$alias . '_discount_amount'],
        'payable_amount' => $row[$alias . '_payable_amount'],
        'discount_percent' => $row[$alias . '_discount_percent'],
    ]);
}

/** @internal */
function discount_list_progress(array $row): array
{
    $memberSubmitted = $row['member_submission_status'] === 'submitted';
    $aspSubmitted = $row['asp_submission_status'] === 'submitted';
    return [
        'purchase_reference' => discount_storage_reference($row['purchase_reference']),
        'purchase_created_at' => discount_storage_uint($row['purchase_created_at']),
        'submission_status' => \determine_submission_status($memberSubmitted, $aspSubmitted),
        'missing_party' => \missing_submission($memberSubmitted, $aspSubmitted),
    ];
}

/** @internal */
function discount_list_filters(array $filters, bool $admin): array
{
    $allowed = ['purchase_reference', 'from_date', 'to_date', 'submission_status', 'verification_status'];
    if ($admin) {
        $allowed = [...$allowed, 'member_id', 'asp_id'];
    }
    if (array_diff(array_keys($filters), $allowed)) {
        throw new InvalidArgumentException('Unsupported discount filter.');
    }

    $conditions = [];
    $params = [];
    if (isset($filters['purchase_reference'])) {
        if (!is_string($filters['purchase_reference'])) {
            throw new InvalidArgumentException('Expected a purchase reference.');
        }
        $reference = discount_storage_reference($filters['purchase_reference']);
        $conditions[] = 'dp.purchase_reference = :purchase_reference';
        $conditions[] = 'CAST(dp.purchase_reference AS BINARY) = CAST(:exact_reference AS BINARY)';
        $params += ['purchase_reference' => $reference, 'exact_reference' => $reference];
    }
    foreach (['member_id', 'asp_id'] as $field) {
        if (isset($filters[$field])) {
            $conditions[] = "dp.{$field} = CAST(:{$field} AS UNSIGNED)";
            $params[$field] = discount_id($filters[$field]);
        }
    }

    $from = $filters['from_date'] ?? null;
    $to = $filters['to_date'] ?? null;
    if ($from !== null) {
        $conditions[] = 'dp.created_at >= :from_date';
        $params['from_date'] = discount_list_date($from) . ' 00:00:00';
    }
    if ($to !== null) {
        $conditions[] = 'dp.created_at <= :to_date';
        $params['to_date'] = discount_list_date($to) . ' 23:59:59';
    }
    if ($from !== null && $to !== null && strcmp($from, $to) > 0) {
        throw new InvalidArgumentException('Invalid discount date range.');
    }
    if (isset($filters['submission_status'])) {
        $status = $filters['submission_status'];
        if (!in_array($status, ['neither_submitted', 'member_pending', 'asp_pending', 'both_submitted'], true)) {
            throw new InvalidArgumentException('Invalid submission status filter.');
        }
        $conditions[] = 'purchase_progress.submission_status = :submission_status';
        $params['submission_status'] = $status;
    }
    if (isset($filters['verification_status'])) {
        $status = $filters['verification_status'];
        if (!in_array($status, ['pending', 'verified', 'rejected'], true)) {
            throw new InvalidArgumentException('Invalid verification status filter.');
        }
        if ($admin) {
            $conditions[] = '(member_entry.status = :member_status OR asp_entry.status = :asp_status)';
            $params += ['member_status' => $status, 'asp_status' => $status];
        } else {
            $conditions[] = 'own_entry.status = :verification_status';
            $params['verification_status'] = $status;
        }
    }
    return [$conditions, $params];
}

/** @internal */
function discount_list_date(mixed $date): string
{
    if (!is_string($date) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) !== 1
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        throw new InvalidArgumentException('Invalid discount date filter.');
    }
    return $date;
}

/** @internal Fetch one extra purchase to determine whether there is another page. */
function discount_list_page(PDO $pdo, string $sql, array $conditions, array $params, int $limit, int $offset): array
{
    if ($limit < 1 || $limit > 100 || $offset < 0) {
        throw new InvalidArgumentException('Invalid discount purchase page.');
    }
    if ($conditions !== []) {
        $sql .= "\nWHERE " . implode("\n  AND ", $conditions);
    }
    $pageSize = $limit + 1;
    $sql .= "\nORDER BY dp.created_at DESC, dp.purchase_id DESC LIMIT {$pageSize} OFFSET {$offset}";
    $rows = discount_storage_query($pdo, $sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        array_pop($rows);
    }
    return [$rows, $hasMore];
}
