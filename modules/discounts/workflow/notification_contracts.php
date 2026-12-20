<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** A durable committed-event store implements this on the purchase transaction's PDO. */
interface DiscountSubmissionEvents
{
    /** Insert the immutable receipt event once by submission ID. Throw if it cannot be saved atomically. */
    public function capture(PDO $pdo, DiscountSubmissionEvent $event): void;
}

final readonly class DiscountSubmissionEvent
{
    public string $purchaseId;
    public string $submissionId;

    public function __construct(
        string $purchaseId,
        string $submissionId,
        public string $purchaseReference,
        public string $receiptReference,
        public string $entryMode,
    ) {
        $this->purchaseId = discount_id($purchaseId);
        $this->submissionId = discount_id($submissionId);
        discount_storage_reference($purchaseReference);
        discount_storage_reference($receiptReference);
        if (!in_array($entryMode, ['member','ASP'], true)) {
            throw new InvalidArgumentException('Invalid committed entry role.');
        }
    }
}

enum DiscountSubmissionNoticeScope: string
{
    case Submission = 'submission';
    case Purchase = 'purchase';

    public function sourceEventType(): string
    {
        return $this === self::Submission ? 'discount_submission_source' : 'discount_submission_purchase_source';
    }
}

/** Require an explicit, approved choice of scope and trigger. */
final readonly class DiscountSubmissionNoticePolicy
{
    /** @param Closure(DiscountSubmissionEvent,array,int):bool $isDue Pure decision based on the locked purchase snapshot. */
    public function __construct(public DiscountSubmissionNoticeScope $scope, public Closure $isDue) {}

    public function key(DiscountSubmissionEvent $event): string
    {
        return $this->scope === DiscountSubmissionNoticeScope::Submission
            ? 'discount-notice:submission:' . $event->submissionId
            : 'discount-notice:purchase:' . $event->purchaseId;
    }
}

final readonly class DiscountReminderPolicy
{
    public function __construct(public int $initialDelay, public int $maxReminders, public ?int $repeatDelay)
    {
        if ($initialDelay < 0 || $maxReminders < 1 || $maxReminders > 4294967295
            || ($repeatDelay !== null && $repeatDelay <= 0) || ($maxReminders > 1 && $repeatDelay === null)) {
            throw new InvalidArgumentException('Invalid approved reminder policy.');
        }
    }

    public function evaluate(array $purchase, ?array $schedule, int $now): array
    {
        return evaluate_discount_reminder($purchase, $schedule, $now, $this->initialDelay, $this->maxReminders, $this->repeatDelay);
    }

    public function nextAfterSend(int $occurrence, int $sentAt): ?int
    {
        $delay = $this->repeatDelay;
        return $occurrence < $this->maxReminders && $delay !== null && $sentAt <= PHP_INT_MAX - $delay
            ? $sentAt + $delay : null;
    }
}

enum DiscountMailOutcome: string
{
    /** Accepted by the mail transport. This does not prove inbox delivery. */
    case Sent = 'sent';
    /** Delivery definitely never happened. An explicit retry policy can rearm the same event. */
    case NotSent = 'not_sent';
    /** Reconciliation is required. Never automatically retry. */
    case Unknown = 'unknown';
}

final readonly class DiscountNotificationEvent
{
    public function __construct(
        public string $key,
        public string $purchaseReference,
        public ?string $recipientType = null,
        public ?int $occurrence = null,
    ) {
        discount_storage_reference($purchaseReference);
    }
}

/** The provider must issue a fresh claim token and fence stale starts and finishes against it. */
final readonly class DiscountNotificationClaim
{
    public function __construct(public string $eventKey, public string $claimToken, public int $attemptNumber)
    {
        if ($claimToken === '' || $attemptNumber < 1) throw new InvalidArgumentException('Invalid notification claim.');
    }
}

final readonly class DiscountMailMessage
{
    public function __construct(
        public string $recipient,
        public string $subject,
        public string $body,
        public string $emailType = 'discount',
    )
    {
        if (filter_var($recipient,FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\x00-\x1f\x7f]/',$recipient) !== 0
            || $subject === '' || preg_match('/[\x00-\x1f\x7f]/',$subject) !== 0 || trim($body) === ''
            || !in_array($emailType, ['discount', 'discount_reminder', 'discount_submission'], true)) {
            throw new InvalidArgumentException('Invalid notification message.');
        }
    }
}

interface DiscountNotificationRecipients
{
    /** Only the verified address for the specified missing profile. Null means no approved address. */
    public function participant(string $entryMode, string $profileId): ?string;

    /** The organisation mailbox from trusted configuration. A participant address is never the fallback. */
    public function organisation(): ?string;
}

interface DiscountMailTransport
{
    public function deliver(DiscountMailMessage $message): DiscountMailOutcome;
}

/** Only a confirmed rollback before any dispatch marker committed. */
final class DiscountNotificationPreparationRolledBack extends RuntimeException {}

enum DiscountNotificationPreparation
{
    case Deferred;
}

interface DiscountNotificationStore
{
    /** List candidates without side effects. Include eligible first reminders even without a schedule row. */
    public function dueReminderReferences(int $now, int $limit): iterable;

    /** List captured, committed events that may require delivery. Never read uncommitted submissions. */
    public function dueSubmissionEvents(int $now, int $limit): iterable;

    /** @return array{purchase:array,schedule:?array}|null Null means confirmed absence. Throw on uncertainty. */
    public function reminderSnapshot(string $purchaseReference): ?array;

    /** Same parent lock as reminderSnapshot during preparation. Null means confirmed absence. */
    public function noticePurchase(DiscountSubmissionEvent $event): ?array;

    /** Recheck both slots under the parent lock. Cancel queued reminders only, preserving started attempts and history. */
    public function cancelCompletedReminders(string $purchaseReference, int $now): void;

    /**
     * Atomically claim the original event key. Sent, suppressed, started or uncertain events cannot be
     * re-claimed. A retry must have a confirmed NotSent outcome and a due retry time. An abandoned
     * pre-dispatch reservation may be reclaimed only with proof dispatch never started.
     */
    public function reserve(DiscountNotificationEvent $event, int $now): ?DiscountNotificationClaim;

    /**
     * Check claim ownership and lock the purchase. Invoke $message exactly once with the store's
     * locked reads on the same transaction. The schedule must reflect the last completed send.
     * Null from the callback suppresses the stale event. For a message, commit a durable
     * started attempt before returning. Never return a message for a started attempt twice.
     * Deferred releases the reservation without retiring the event key or recording a delivery attempt.
     * A callback exception rolls back preparation. Signal a confirmed pre-dispatch rollback with
     * DiscountNotificationPreparationRolledBack. Report commit uncertainty as another exception.
     * @param Closure():(DiscountMailMessage|DiscountNotificationPreparation|null) $message
     */
    public function startDispatch(
        DiscountNotificationClaim $claim,
        int $now,
        Closure $message,
    ): DiscountMailMessage|DiscountNotificationPreparation|null;

    /**
     * Record the outcome and reconcile schedule/history atomically. A confirmed preparation rollback
     * can record NotSent for a reserved claim. Unknown outcomes have no retry time. Never rearm a
     * previously started or uncertain claim just because its lease expired or the worker disappeared.
     */
    public function finish(
        DiscountNotificationClaim $claim,
        DiscountMailOutcome $outcome,
        int $at,
        ?int $retryAt,
        ?int $nextReminderAt,
    ): void;
}

require_once __DIR__ . '/../storage/purchase_rows.php';
require_once __DIR__ . '/reminders.php';
