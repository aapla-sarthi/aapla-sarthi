<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

require_once __DIR__ . '/../workflow/matching.php';

// Shared by purchase snapshots and the post-insert readback. Excludes private retry data.
const DISCOUNT_ENTRY_COLUMNS = <<<'SQL'
    dt.id, dt.reference_id, dt.invoice_number, dt.entry_mode, dt.entered_by, dt.member_id, dt.asp_id,
    dt.bill_amount, dt.discount_amount, dt.payable_amount, dt.discount_percent, dt.status, dt.verified_by,
    UNIX_TIMESTAMP(dt.created_at) AS created_at, UNIX_TIMESTAMP(dt.verified_at) AS verified_at
    SQL;

/** @internal */
function discount_storage_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
        throw new InvalidArgumentException('Discount reads and writes require PDO exception mode.');
    }
    $statement = $pdo->prepare($sql);
    if ($statement === false || !$statement->execute($params)) {
        throw new RuntimeException('Discount database operation failed.');
    }
    return $statement;
}

/** @internal References are opaque to storage. Keep the workflow's exact spelling. */
function discount_storage_reference(string $reference): string
{
    if ($reference === '' || trim($reference) !== $reference || strlen($reference) > 100
        || preg_match('/[\p{C}]/u', $reference) !== 0) {
        throw new InvalidArgumentException('Invalid discount reference.');
    }
    return $reference;
}

/** @internal */
function discount_storage_uint(mixed $value): int
{
    if ((!is_int($value) && !is_string($value)) || (int) $value < 0 || (string) (int) $value !== (string) $value) {
        throw new RuntimeException('Invalid discount time or counter.');
    }
    return (int) $value;
}

/** @internal */
function discount_storage_entry(array $row): array
{
    if (!in_array($row['entry_mode'], ['member', 'ASP'], true)
        || !in_array($row['status'], ['pending', 'verified', 'rejected'], true)) {
        throw new RuntimeException('Invalid stored discount status.');
    }
    return [
        'id' => discount_id($row['id']),
        'purchase_id' => discount_id($row['purchase_id']),
        'reference_id' => discount_storage_reference($row['reference_id']),
        'invoice_number' => $row['invoice_number'],
        'entry_mode' => $row['entry_mode'],
        'entered_by' => discount_id($row['entered_by']),
        'member_id' => $row['member_id'] === null ? null : discount_id($row['member_id']),
        'asp_id' => $row['asp_id'] === null ? null : discount_id($row['asp_id']),
        'status' => $row['status'],
        'verified_by' => $row['verified_by'] === null ? null : discount_id($row['verified_by']),
        'verified_at' => $row['verified_at'] === null ? null : discount_storage_uint($row['verified_at']),
        'created_at' => discount_storage_uint($row['created_at']),
    ] + discount_canonical_amounts($row);
}

/** Cooperating writers take the purchase lock before locking participant submissions. */
function discount_lock_purchase_parent(PDO $pdo, string $reference): bool
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('A purchase lock requires an active transaction.');
    }
    $parent = discount_storage_query($pdo, <<<'SQL'
        SELECT purchase_reference FROM discount_purchases WHERE purchase_reference = :reference FOR UPDATE
        SQL, ['reference' => discount_storage_reference($reference)])->fetchColumn();
    return $parent === $reference;
}

/** @internal Call through the authorised review reader or the transaction store. */
function discount_purchase_rows(PDO $pdo, string $reference, bool $forUpdate = false): ?array
{
    $columns = DISCOUNT_ENTRY_COLUMNS;
    $sql = <<<SQL
        SELECT dp.purchase_id, dp.purchase_reference, dp.member_id AS purchase_member_id,
               dp.asp_id AS purchase_asp_id, dp.card_id AS purchase_card_id,
               JSON_UNQUOTE(JSON_EXTRACT(e.original_payload, '$.validated_context.offer_id')) AS entry_offer_id,
               {$columns},
               CASE
                   WHEN dt.id IS NULL THEN 1
                   WHEN dt.entry_mode = 'member' AND dt.entered_by = member_profile.user_id THEN 1
                   WHEN dt.entry_mode = 'ASP' AND dt.entered_by = asp_profile.user_id THEN 1
                   ELSE 0
               END AS participant_authored
        FROM discount_purchases dp
        LEFT JOIN discount_transactions dt ON dt.purchase_id = dp.purchase_id
        LEFT JOIN discount_submission_evidence e ON e.transaction_id = dt.id AND e.purchase_id = dp.purchase_id
        LEFT JOIN members member_profile ON member_profile.id = dp.member_id
        LEFT JOIN service_providers asp_profile ON asp_profile.id = dp.asp_id
        WHERE dp.purchase_reference = :reference
        SQL;
    $rows = discount_storage_query($pdo, $sql . ($forUpdate ? ' FOR UPDATE' : ''), [
        'reference' => discount_storage_reference($reference),
    ])->fetchAll(PDO::FETCH_ASSOC);
    // The unique index uses a case-insensitive collation.
    if ($rows === [] || $rows[0]['purchase_reference'] !== $reference) {
        return null;
    }
    $first = $rows[0];
    $purchase = [
        'purchase_id' => discount_id($first['purchase_id']),
        'purchase_reference' => $first['purchase_reference'],
        'member_id' => $first['purchase_member_id'] === null ? null : discount_id($first['purchase_member_id']),
        'asp_id' => $first['purchase_asp_id'] === null ? null : discount_id($first['purchase_asp_id']),
        'card_id' => $first['purchase_card_id'] === null ? null : discount_id($first['purchase_card_id']),
        'offer_id' => null,
        'reconciliation_required' => null,
        'participant_authored' => true,
        'member_entry' => null,
        'asp_entry' => null,
    ];
    foreach ($rows as $row) {
        if ($row['id'] === null) {
            continue;
        }
        $entry = discount_storage_entry($row);
        $mode = $entry['entry_mode'];
        $slot = $mode === 'member' ? 'member_entry' : 'asp_entry';
        if ($purchase[$slot] !== null || !discount_entry_belongs($purchase, $entry, $mode)) {
            throw new RuntimeException('Stored submission does not belong to its purchase slot.');
        }
        $offerId = $row['entry_offer_id'] === null ? null : discount_storage_reference($row['entry_offer_id']);
        if ($offerId !== null && $purchase['offer_id'] !== null && $purchase['offer_id'] !== $offerId) {
            throw new RuntimeException('Purchase submissions do not share one validated offer.');
        }
        if ($offerId !== null) {
            $purchase['offer_id'] = $offerId;
        }
        $purchase['participant_authored'] = $purchase['participant_authored']
            && discount_storage_uint($row['participant_authored']) === 1;
        $purchase[$slot] = $entry;
    }
    return $purchase;
}
