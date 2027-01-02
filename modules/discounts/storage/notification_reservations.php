<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use PDOException;
use RuntimeException;

require_once __DIR__ . '/../workflow/notification_contracts.php';

/** Durable one-attempt reservations. The dispatcher must commit before contacting SMTP. */
final readonly class PdoDiscountNotificationReservations
{
    public function __construct(private PDO $pdo) {}

    public function reserve(DiscountNotificationEvent $event, int $at): ?DiscountNotificationClaim
    {
        if (!discount_lock_purchase_parent($this->pdo, $event->purchaseReference)) {
            throw new RuntimeException('The notification purchase is unavailable.');
        }
        $type = $event->recipientType === null ? 'discount_submission' : 'discount_reminder';
        $purchase = discount_storage_query($this->pdo,
            'SELECT purchase_id FROM discount_purchases WHERE purchase_reference = :reference',
            ['reference'=>$event->purchaseReference])->fetchColumn();
        $purchase = discount_id($purchase);
        if ($type === 'discount_reminder') {
            $valid = in_array($event->recipientType, ['member','ASP'], true)
                && $event->occurrence !== null && $event->occurrence > 0
                && $event->key === 'discount:' . $purchase . ':' . $event->recipientType . ':' . $event->occurrence;
        } else {
            $valid = false;
            if ($event->key === 'discount-notice:purchase:' . $purchase) {
                $sources = discount_storage_query($this->pdo, <<<'SQL'
                    SELECT COUNT(DISTINCT transaction_id) FROM discount_notification_reservations
                    WHERE purchase_id = :purchase AND event_type = :source_type
                    SQL, ['purchase'=>$purchase, 'source_type'=>DiscountSubmissionNoticeScope::Purchase->sourceEventType()])->fetchColumn();
                $valid = (int) $sources === 2;
            } elseif (preg_match('/\Adiscount-notice:submission:([1-9][0-9]*)\z/', $event->key, $parts) === 1) {
                $valid = discount_storage_query($this->pdo, <<<'SQL'
                    SELECT id FROM discount_notification_reservations
                    WHERE transaction_id = :submission AND purchase_id = :purchase AND event_type = :source_type
                    SQL, ['submission'=>discount_id($parts[1]), 'purchase'=>$purchase,
                        'source_type'=>DiscountSubmissionNoticeScope::Submission->sourceEventType()])->fetchColumn() !== false;
            }
        }
        if (!$valid) {
            throw new RuntimeException('Invalid discount delivery event key.');
        }
        try {
            discount_storage_query($this->pdo, <<<'SQL'
                INSERT INTO discount_notification_reservations
                    (reservation_key, event_type, purchase_id, scheduled_at, reservation_status)
                VALUES (:key, :type, :purchase, FROM_UNIXTIME(:at), 'claimed')
                SQL, ['key'=>$event->key, 'type'=>$type, 'purchase'=>discount_id($purchase), 'at'=>discount_storage_uint($at)]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
            $existing = discount_storage_query($this->pdo, <<<'SQL'
                SELECT purchase_id, event_type FROM discount_notification_reservations
                WHERE reservation_key = :key AND BINARY reservation_key = BINARY :exact
                SQL, ['key'=>$event->key, 'exact'=>$event->key])->fetch(PDO::FETCH_ASSOC);
            if ($existing === false || discount_id($existing['purchase_id']) !== discount_id($purchase)
                || $existing['event_type'] !== $type) {
                throw new RuntimeException('The existing reservation belongs to a different event.', 0, $error);
            }
            return null;
        }
        // This key never gets a second owner. The row ID uniquely identifies its only claim.
        return new DiscountNotificationClaim($event->key, discount_id($this->pdo->lastInsertId()), 1);
    }

    /** Call after the missing-party/notice recheck while holding the parent lock. Commit before dispatch. */
    public function start(DiscountNotificationClaim $claim, DiscountMailMessage $message, int $at): bool
    {
        $params = $this->claim($claim) + ['recipient'=>$message->recipient, 'type'=>$message->emailType, 'at'=>discount_storage_uint($at)];
        return discount_storage_query($this->pdo, <<<'SQL'
            UPDATE discount_notification_reservations SET last_attempt_at = FROM_UNIXTIME(:at), recipient_email = :recipient
            WHERE id = :id AND BINARY reservation_key = BINARY :key AND event_type = :type
              AND reservation_status = 'claimed' AND sending_status = 'pending' AND last_attempt_at IS NULL
            SQL, $params)->rowCount() === 1;
    }

    public function cancelBeforeDispatch(DiscountNotificationClaim $claim): bool
    {
        return discount_storage_query($this->pdo, <<<'SQL'
            UPDATE discount_notification_reservations SET reservation_status = 'cancelled'
            WHERE id = :id AND BINARY reservation_key = BINARY :key AND reservation_status = 'claimed'
              AND sending_status = 'pending' AND last_attempt_at IS NULL
            SQL, $this->claim($claim))->rowCount() === 1;
    }

    /** A deferred policy check can release only a claim that never started. */
    public function releaseBeforeDispatch(DiscountNotificationClaim $claim): bool
    {
        return discount_storage_query($this->pdo, <<<'SQL'
            DELETE FROM discount_notification_reservations
            WHERE id = :id AND BINARY reservation_key = BINARY :key AND reservation_status = 'claimed'
              AND sending_status = 'pending' AND last_attempt_at IS NULL
            SQL, $this->claim($claim))->rowCount() === 1;
    }

    public function failBeforeDispatch(DiscountNotificationClaim $claim, int $at): bool
    {
        return discount_storage_query($this->pdo, <<<'SQL'
            UPDATE discount_notification_reservations
            SET reservation_status = 'failed', sending_status = 'failed', failure_details = 'not_sent',
                last_attempt_at = FROM_UNIXTIME(:at)
            WHERE id = :id AND BINARY reservation_key = BINARY :key AND reservation_status = 'claimed'
              AND sending_status = 'pending' AND last_attempt_at IS NULL
            SQL, $this->claim($claim) + ['at'=>discount_storage_uint($at)])->rowCount() === 1;
    }

    public function finish(DiscountNotificationClaim $claim, DiscountMailOutcome $outcome, int $at, ?int $emailLogId = null): bool
    {
        $status = match ($outcome) {
            DiscountMailOutcome::Sent => ['completed','sent',null,$at],
            DiscountMailOutcome::NotSent => ['failed','failed','not_sent',null],
            DiscountMailOutcome::Unknown => ['claimed','pending','delivery_unknown',null],
        };
        return discount_storage_query($this->pdo, <<<'SQL'
            UPDATE discount_notification_reservations
            SET reservation_status = :state, sending_status = :sending, failure_details = :failure,
                sent_at = FROM_UNIXTIME(:sent_at), email_log_id = :email_log
            WHERE id = :id AND BINARY reservation_key = BINARY :key AND reservation_status = 'claimed'
              AND sending_status = 'pending' AND last_attempt_at IS NOT NULL
              AND last_attempt_at <= FROM_UNIXTIME(:at) AND failure_details IS NULL
            SQL, $this->claim($claim) + ['state'=>$status[0], 'sending'=>$status[1], 'failure'=>$status[2],
                'sent_at'=>$status[3], 'email_log'=>$emailLogId, 'at'=>discount_storage_uint($at)])->rowCount() === 1;
    }

    private function claim(DiscountNotificationClaim $claim): array
    {
        if (!$this->pdo->inTransaction() || $claim->attemptNumber !== 1) {
            throw new RuntimeException('Notification claims require one owned attempt in a transaction.');
        }
        return ['id'=>discount_id($claim->claimToken), 'key'=>$claim->eventKey];
    }
}
