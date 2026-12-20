<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use PDO;

require_once __DIR__ . '/purchase_rows.php';

/** The controller loads Team G's auth first and handles exceptions as unavailable. */
function get_discount_review(PDO $pdo, string $purchaseReference): ?array
{
    if (!function_exists('has_role') || !\has_role('admin')) {
        return null;
    }
    return discount_purchase_rows($pdo, $purchaseReference);
}

/**
 * Entry-presence candidates for a trusted participant from the shared session.
 * The final submission rechecks the hold, eligibility, review and ownership in its transaction.
 * @return list<array{purchase_reference:string,created_at:int}>
 */
function list_pending_discount_purchases(
    PDO $pdo,
    DiscountParticipant $actor,
    int $limit = 25,
    int $offset = 0,
): array {
    if ($limit < 1 || $limit > 100 || $offset < 0) {
        throw new InvalidArgumentException('Invalid discount purchase page.');
    }
    $isMember = $actor->entryMode === 'member';
    $profileTable = $isMember ? 'members' : 'service_providers';
    $profileColumn = $isMember ? 'member_id' : 'asp_id';
    $otherProfileTable = $isMember ? 'service_providers' : 'members';
    $otherProfileColumn = $isMember ? 'asp_id' : 'member_id';
    $rows = discount_storage_query($pdo, <<<SQL
        SELECT dp.purchase_reference, UNIX_TIMESTAMP(dp.created_at) AS created_at
        FROM discount_purchases dp
        JOIN {$profileTable} profile
            ON profile.id = dp.{$profileColumn} AND profile.user_id = CAST(:account_id AS UNSIGNED)
        JOIN discount_transactions other_entry
            ON other_entry.purchase_id = dp.purchase_id AND other_entry.entry_mode = :other_mode
            AND other_entry.status = 'pending'
        JOIN {$otherProfileTable} other_profile
            ON other_profile.id = dp.{$otherProfileColumn}
            AND other_entry.{$otherProfileColumn} = other_profile.id
            AND other_entry.entered_by = other_profile.user_id
        LEFT JOIN discount_transactions own_entry
            ON own_entry.purchase_id = dp.purchase_id AND own_entry.entry_mode = :own_mode
        WHERE dp.{$profileColumn} = CAST(:profile_id AS UNSIGNED)
            AND dp.member_id IS NOT NULL AND dp.asp_id IS NOT NULL AND own_entry.id IS NULL
        ORDER BY dp.created_at DESC, dp.purchase_id DESC
        LIMIT {$limit} OFFSET {$offset}
        SQL, [
        'account_id' => $actor->userId,
        'profile_id' => $actor->profileId,
        'own_mode' => $actor->entryMode,
        'other_mode' => $isMember ? 'ASP' : 'member',
    ])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn(array $row): array => [
        'purchase_reference' => discount_storage_reference($row['purchase_reference']),
        'created_at' => discount_storage_uint($row['created_at']),
    ], $rows);
}
