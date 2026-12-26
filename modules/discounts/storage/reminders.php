<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use PDO;

require_once __DIR__ . '/purchase_rows.php';

/** The caller holds the exclusive purchase lock and has rechecked both submissions. */
function pause_completed_discount_reminders(PDO $pdo, string $purchase): void
{
    discount_storage_query($pdo, "UPDATE discount_submission_reminders SET reminder_status = 'paused', next_reminder_at = NULL
        WHERE purchase_id = :purchase AND reminder_status IN ('pending','failed')", ['purchase'=>$purchase]);
    discount_storage_query($pdo, "UPDATE discount_notification_reservations SET reservation_status = 'cancelled'
        WHERE purchase_id = :purchase AND event_type = 'discount_reminder' AND reservation_status = 'claimed'
          AND last_attempt_at IS NULL", ['purchase'=>$purchase]);
}

/** Server-side read for an authorised reminder worker or Admin caller. */
function get_discount_reminder_schedule(PDO $pdo, string $purchaseId, string $recipientType): ?array
{
    if (!in_array($recipientType, ['member', 'ASP'], true)) {
        throw new InvalidArgumentException('Invalid discount reminder recipient.');
    }
    $row = discount_storage_query($pdo, <<<'SQL'
        SELECT reminder_id, purchase_id, recipient_type, reminder_status, reminder_count,
               CASE WHEN last_reminder_sent_at IS NOT NULL
                    THEN COALESCE(UNIX_TIMESTAMP(last_reminder_sent_at), -1) END AS last_reminder_sent_at,
               CASE WHEN next_reminder_at IS NOT NULL
                    THEN COALESCE(UNIX_TIMESTAMP(next_reminder_at), -1) END AS next_reminder_at
        FROM discount_submission_reminders
        WHERE purchase_id = CAST(:purchase_id AS UNSIGNED) AND recipient_type = :recipient_type
        SQL, [
        'purchase_id' => discount_id($purchaseId),
        'recipient_type' => $recipientType,
    ])->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    return [
        'reminder_id' => discount_id($row['reminder_id']),
        'purchase_id' => discount_id($row['purchase_id']),
        'recipient_type' => $row['recipient_type'],
        'reminder_status' => $row['reminder_status'],
        'reminder_count' => discount_storage_uint($row['reminder_count']),
        'last_reminder_sent_at' => $row['last_reminder_sent_at'] === null ? null : discount_storage_uint($row['last_reminder_sent_at']),
        'next_reminder_at' => $row['next_reminder_at'] === null ? null : discount_storage_uint($row['next_reminder_at']),
    ];
}

/** Server-side read ordered by the durable attempt number. */
function list_discount_reminder_attempts(PDO $pdo, string $reminderId): array
{
    $rows = discount_storage_query($pdo, <<<'SQL'
        SELECT attempt_number, attempt_status, UNIX_TIMESTAMP(attempted_at) AS attempted_at,
               CASE WHEN sent_at IS NOT NULL THEN COALESCE(UNIX_TIMESTAMP(sent_at), -1) END AS sent_at
        FROM discount_submission_reminder_attempts
        WHERE reminder_id = CAST(:reminder_id AS UNSIGNED)
        ORDER BY attempt_number
        SQL, ['reminder_id' => discount_id($reminderId)])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn(array $row): array => [
        'attempt_number' => discount_storage_uint($row['attempt_number']),
        'attempt_status' => $row['attempt_status'],
        'attempted_at' => discount_storage_uint($row['attempted_at']),
        'sent_at' => $row['sent_at'] === null ? null : discount_storage_uint($row['sent_at']),
    ], $rows);
}
