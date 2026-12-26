<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/notification_reservations.php';
require_once __DIR__ . '/pdo_evidence.php';
require_once __DIR__ . '/reminders.php';

final readonly class PdoDiscountNotificationStore implements DiscountNotificationStore
{
    private PdoDiscountNotificationReservations $reservations;

    public function __construct(
        private PDO $pdo,
        private PdoDiscountEvidence $evidence,
        private ?DiscountReminderPolicy $reminder,
        private ?DiscountSubmissionNoticePolicy $notice,
    ) {
        $this->reservations = new PdoDiscountNotificationReservations($pdo);
    }

    public function dueReminderReferences(int $now, int $limit): iterable
    {
        if ($this->reminder === null || $now < $this->reminder->initialDelay) {
            return [];
        }
        $order = ' ORDER BY t.created_at, p.purchase_id LIMIT ' . discount_storage_uint($limit);
        return discount_storage_query($this->pdo, <<<'SQL'
            SELECT p.purchase_reference FROM discount_purchases p
            JOIN discount_transactions t ON t.purchase_id = p.purchase_id AND t.status = 'pending'
              AND ((p.reconciliation_status = 'missing_asp' AND t.entry_mode = 'member' AND t.member_id = p.member_id)
                OR (p.reconciliation_status = 'missing_member' AND t.entry_mode = 'ASP' AND t.asp_id = p.asp_id))
            JOIN members m ON m.id = p.member_id
            JOIN service_providers a ON a.id = p.asp_id
            LEFT JOIN discount_submission_reminders s ON s.purchase_id = p.purchase_id
              AND s.recipient_type = IF(t.entry_mode = 'member', 'ASP', 'member')
            LEFT JOIN discount_notification_reservations n
              ON n.reservation_key = CONCAT('discount:', p.purchase_id, ':', IF(t.entry_mode = 'member', 'ASP', 'member'),
                                            ':', COALESCE(s.reminder_count, 0) + 1)
            WHERE n.id IS NULL
              AND ((t.entry_mode = 'member' AND t.entered_by = m.user_id) OR (t.entry_mode = 'ASP' AND t.entered_by = a.user_id))
              AND (SELECT JSON_UNQUOTE(JSON_EXTRACT(h.reconciliation_details, '$.team_d_clearance'))
                   FROM discount_reconciliation_history h WHERE h.purchase_id = p.purchase_id
                     AND JSON_CONTAINS_PATH(h.reconciliation_details, 'one', '$.team_d_clearance')
                   ORDER BY h.id DESC LIMIT 1) = 'clear'
              AND t.created_at <= FROM_UNIXTIME(:since)
              AND (s.reminder_id IS NULL OR
                  (s.reminder_status = 'pending' AND s.reminder_count < :cap
                   AND (s.next_reminder_at IS NULL OR s.next_reminder_at BETWEEN t.created_at AND FROM_UNIXTIME(:now))
                   AND ((s.reminder_count = 0 AND s.last_reminder_sent_at IS NULL)
                     OR (s.reminder_count > 0 AND s.last_reminder_sent_at BETWEEN t.created_at AND FROM_UNIXTIME(:repeat_since)
                         AND s.next_reminder_at >= s.last_reminder_sent_at))))
            SQL . $order, [
                'since'=>$now - $this->reminder->initialDelay, 'now'=>$now, 'cap'=>$this->reminder->maxReminders,
                'repeat_since'=>max(0, $now - ($this->reminder->repeatDelay ?? 0)),
            ])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function dueSubmissionEvents(int $now, int $limit): iterable
    {
        if ($this->notice === null) {
            return;
        }
        $purchaseScope = $this->notice->scope === DiscountSubmissionNoticeScope::Purchase;
        $sourceType = $this->notice->scope->sourceEventType();
        $key = $purchaseScope ? "CONCAT('discount-notice:purchase:', p.purchase_id)" : "CONCAT('discount-notice:submission:', t.id)";
        $ready = $purchaseScope ? " AND p.member_submission_received AND p.asp_submission_received
            AND src.id = (SELECT CASE WHEN COUNT(DISTINCT s2.transaction_id) = 2 THEN MAX(s2.id) END
                          FROM discount_notification_reservations s2
                          WHERE s2.purchase_id = p.purchase_id AND s2.event_type = :paired_source_type)" : '';
        $params = ['now'=>$now, 'source_type'=>$sourceType];
        if ($purchaseScope) {
            $params['paired_source_type'] = $sourceType;
        }
        $rows = discount_storage_query($this->pdo, <<<SQL
            SELECT p.purchase_id, p.purchase_reference, t.id AS submission_id, t.reference_id, t.entry_mode
            FROM discount_notification_reservations src
            JOIN discount_purchases p ON p.purchase_id = src.purchase_id
            JOIN discount_transactions t ON t.id = src.transaction_id AND t.purchase_id = p.purchase_id
            JOIN members m ON m.id = p.member_id
            JOIN service_providers a ON a.id = p.asp_id
            LEFT JOIN discount_notification_reservations n ON n.reservation_key = {$key}
            WHERE src.event_type = :source_type AND src.scheduled_at <= FROM_UNIXTIME(:now)
              AND n.id IS NULL {$ready}
              AND ((t.entry_mode = 'member' AND t.member_id = m.id AND t.entered_by = m.user_id)
                OR (t.entry_mode = 'ASP' AND t.asp_id = a.id AND t.entered_by = a.user_id))
            ORDER BY src.id
            SQL . ' LIMIT ' . discount_storage_uint($limit), $params)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            yield new DiscountSubmissionEvent(discount_id($row['purchase_id']), discount_id($row['submission_id']),
                $row['purchase_reference'], $row['reference_id'], $row['entry_mode']);
        }
    }

    private function purchase(string $reference): ?array
    {
        $purchase = discount_purchase_rows($this->pdo, $reference, $this->pdo->inTransaction());
        if ($purchase !== null) {
            $purchase['reconciliation_required'] = discount_reconciliation_for_review($this->pdo, $this->evidence, $purchase['purchase_id']);
        }
        return $purchase;
    }

    public function reminderSnapshot(string $purchaseReference): ?array
    {
        $purchase = $this->purchase($purchaseReference);
        if ($purchase === null) {
            return null;
        }
        $missing = \missing_submission($purchase['member_entry'] !== null, $purchase['asp_entry'] !== null);
        return ['purchase'=>$purchase, 'schedule'=>$missing === null ? null :
            get_discount_reminder_schedule($this->pdo, $purchase['purchase_id'], $missing)];
    }

    public function noticePurchase(DiscountSubmissionEvent $event): ?array
    {
        return $this->purchase($event->purchaseReference);
    }

    public function cancelCompletedReminders(string $purchaseReference, int $now): void
    {
        $this->atomic(function () use ($purchaseReference): void {
            if (!discount_lock_purchase_parent($this->pdo, $purchaseReference)) {
                return;
            }
            $purchase = $this->purchase($purchaseReference);
            if ($purchase !== null && $purchase['member_entry'] !== null && $purchase['asp_entry'] !== null) {
                pause_completed_discount_reminders($this->pdo, $purchase['purchase_id']);
            }
        });
    }

    public function reserve(DiscountNotificationEvent $event, int $now): ?DiscountNotificationClaim
    {
        return $this->atomic(fn () => $this->reservations->reserve($event, $now));
    }

    public function startDispatch(DiscountNotificationClaim $claim, int $now, Closure $message): DiscountMailMessage|DiscountNotificationPreparation|null
    {
        return $this->atomic(function () use ($claim, $now, $message) {
            $row = $this->lockClaimPurchase($claim);
            if ($row['reservation_status'] === 'cancelled') {
                return null;
            }
            try {
                $draft = $message();
            } catch (Throwable $error) {
                throw new DiscountNotificationPreparationRolledBack('The notification was not prepared.', 0, $error);
            }
            $updated = match (true) {
                $draft === null => $this->reservations->cancelBeforeDispatch($claim),
                $draft === DiscountNotificationPreparation::Deferred => $this->reservations->releaseBeforeDispatch($claim),
                default => $this->reservations->start($claim, $draft, $now),
            };
            if (!$updated) {
                throw new RuntimeException('The notification claim cannot be started.');
            }
            return $draft;
        });
    }

    public function finish(DiscountNotificationClaim $claim, DiscountMailOutcome $outcome, int $at, ?int $retryAt, ?int $nextReminderAt): void
    {
        if ($retryAt !== null) {
            throw new RuntimeException('Automatic retry is not enabled for this dispatcher.');
        }
        $this->atomic(function () use ($claim, $outcome, $at, $nextReminderAt): void {
            $row = $this->lockClaimPurchase($claim);
            $mailLog = function_exists('notifications_last_email_log_id') ? \notifications_last_email_log_id() : null;
            $updated = $row['last_attempt_at'] === null && $outcome === DiscountMailOutcome::NotSent
                ? $this->reservations->failBeforeDispatch($claim, $at)
                : $this->reservations->finish($claim, $outcome, $at, $mailLog);
            if (!$updated) {
                throw new RuntimeException('The notification outcome cannot be recorded.');
            }
            if ($row['event_type'] === 'discount_reminder') {
                $this->projectReminder($row['purchase_reference'], $claim, $outcome, $at, $nextReminderAt);
            }
        });
    }

    private function lockClaimPurchase(DiscountNotificationClaim $claim): array
    {
        $sql = <<<'SQL'
            SELECT r.reservation_status, r.last_attempt_at, r.event_type, p.purchase_reference
            FROM discount_notification_reservations r JOIN discount_purchases p ON p.purchase_id = r.purchase_id
            WHERE r.id = :id AND BINARY r.reservation_key = BINARY :key
            SQL;
        $params = ['id'=>discount_id($claim->claimToken), 'key'=>$claim->eventKey];
        $before = discount_storage_query($this->pdo, $sql, $params)->fetch(PDO::FETCH_ASSOC);
        if ($before === false || !discount_lock_purchase_parent($this->pdo, $before['purchase_reference'])) {
            throw new RuntimeException('The notification purchase is unavailable.');
        }
        return discount_storage_query($this->pdo, $sql, $params)->fetch(PDO::FETCH_ASSOC)
            ?: throw new RuntimeException('The notification claim is unavailable.');
    }

    private function projectReminder(string $reference, DiscountNotificationClaim $claim, DiscountMailOutcome $outcome, int $at, ?int $next): void
    {
        $purchase = $this->purchase($reference);
        if ($purchase === null || preg_match('/\Adiscount:[0-9]+:(member|ASP):([1-9][0-9]*)\z/', $claim->eventKey, $key) !== 1) {
            throw new RuntimeException('The reminder schedule cannot be identified.');
        }
        $id = $purchase['purchase_id'];
        $role = $key[1];
        $schedule = get_discount_reminder_schedule($this->pdo, $id, $role);
        $count = $schedule['reminder_count'] ?? 0;
        if ($count !== discount_storage_uint($key[2]) - 1) {
            throw new RuntimeException('The reminder occurrence changed during dispatch.');
        }
        $sent = $outcome === DiscountMailOutcome::Sent;
        $stillMissing = \missing_submission($purchase['member_entry'] !== null, $purchase['asp_entry'] !== null) === $role;
        $next = $sent && $stillMissing ? $next : null;
        $status = !$stillMissing || $outcome === DiscountMailOutcome::Unknown ? 'paused'
            : ($next !== null ? 'pending' : ($sent ? 'sent' : 'failed'));
        $last = $sent ? $at : ($schedule['last_reminder_sent_at'] ?? null);
        discount_storage_query($this->pdo, <<<'SQL'
            INSERT INTO discount_submission_reminders
                (purchase_id, recipient_type, reminder_status, reminder_count, last_reminder_sent_at, next_reminder_at)
            VALUES (:purchase, :role, :status, :count, FROM_UNIXTIME(:last), FROM_UNIXTIME(:next)) AS incoming
            ON DUPLICATE KEY UPDATE reminder_status = incoming.reminder_status, reminder_count = incoming.reminder_count,
                 last_reminder_sent_at = incoming.last_reminder_sent_at, next_reminder_at = incoming.next_reminder_at
            SQL, ['purchase'=>$id,'role'=>$role,'status'=>$status,'count'=>$count + (int)$sent,'last'=>$last,'next'=>$next]);
        if ($outcome !== DiscountMailOutcome::Unknown) {
            $schedule = get_discount_reminder_schedule($this->pdo, $id, $role);
            $attempts = list_discount_reminder_attempts($this->pdo, $schedule['reminder_id']);
            $latest = end($attempts);
            discount_storage_query($this->pdo, <<<'SQL'
                INSERT INTO discount_submission_reminder_attempts (reminder_id, attempt_number, attempt_status, attempted_at, sent_at)
                VALUES (:id, :number, :status, FROM_UNIXTIME(:at), FROM_UNIXTIME(:sent))
                SQL, ['id'=>$schedule['reminder_id'],'number'=>($latest['attempt_number'] ?? 0) + 1,
                    'status'=>$sent ? 'sent' : 'failed','at'=>$at,'sent'=>$sent ? $at : null]);
        }
    }

    private function atomic(Closure $operation): mixed
    {
        if ($this->pdo->inTransaction()
            || $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false
            || !$this->pdo->beginTransaction()) {
            throw new RuntimeException('Notification transaction could not start.');
        }
        try {
            $result = $operation();
            if (!$this->pdo->commit()) {
                throw new RuntimeException('Notification transaction outcome is unknown.');
            }
            return $result;
        } catch (Throwable $error) {
            if (!$this->pdo->inTransaction() || !$this->pdo->rollBack()) {
                throw new RuntimeException('Notification rollback could not be confirmed.', 0, $error);
            }
            throw $error;
        }
    }
}

final readonly class SharedDiscountRecipients implements DiscountNotificationRecipients
{
    public function __construct(private PDO $pdo, private ?string $mailbox) {}

    public function participant(string $entryMode, string $profileId): ?string
    {
        [$table, $role, $active] = match ($entryMode) {
            'member'=>['members','member',"p.status = 'active'"],
            'ASP'=>['service_providers','asp',"p.approval_status = 'approved' AND p.activation_status = 'active'"],
            default=>throw new RuntimeException('Invalid reminder recipient role.'),
        };
        $value = discount_storage_query($this->pdo, "SELECT u.email FROM $table p
            JOIN users u ON u.id=p.user_id AND u.status='active'
            JOIN user_roles ur ON ur.user_id=u.id
            JOIN roles r ON r.id=ur.role_id AND r.is_active=1 AND r.name=:role
            WHERE p.id=:profile AND $active", ['profile'=>discount_id($profileId),'role'=>$role])->fetchColumn();
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    public function organisation(): ?string
    {
        return $this->mailbox;
    }
}
