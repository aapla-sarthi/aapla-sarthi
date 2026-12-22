<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/notification_contracts.php';

final readonly class DiscountNotificationWorker
{
    /**
     * @param Closure():int $clock
     * @param Closure(DiscountNotificationEvent,DiscountNotificationClaim,int):?int|null $retryAt
     */
    public function __construct(
        private DiscountNotificationStore $store,
        private DiscountNotificationRecipients $recipients,
        private DiscountMailTransport $transport,
        private Closure $clock,
        private ?DiscountReminderPolicy $reminderPolicy = null,
        private ?DiscountSubmissionNoticePolicy $noticePolicy = null,
        private ?Closure $retryAt = null,
    ) {}

    public function reminderPreviewRules(): ?array
    {
        return $this->reminderPolicy === null ? null : [
            'initialDelay'=>$this->reminderPolicy->initialDelay,
            'maxReminders'=>$this->reminderPolicy->maxReminders,
            'repeatDelay'=>$this->reminderPolicy->repeatDelay,
        ];
    }

    /** Each enabled source gets up to $limit candidates. Results contain counts only. */
    public function run(int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Use a positive batch size.');
        }
        $counts = [];
        foreach (['reminder', 'submission'] as $kind) {
            if (($kind === 'reminder' ? $this->reminderPolicy : $this->noticePolicy) === null) {
                continue;
            }
            try {
                $now = $this->now();
                $candidates = $kind === 'reminder'
                    ? $this->store->dueReminderReferences($now, $limit)
                    : $this->store->dueSubmissionEvents($now, $limit);
                $remaining = $limit;
                foreach ($candidates as $candidate) {
                    $result = match (true) {
                        $kind === 'reminder' && is_string($candidate) => $this->remind($candidate),
                        $kind === 'submission' && $candidate instanceof DiscountSubmissionEvent => $this->notifySubmission($candidate),
                        default => 'unavailable',
                    };
                    $counts[$result] = ($counts[$result] ?? 0) + 1;
                    if (--$remaining === 0) {
                        break;
                    }
                }
            } catch (Throwable) {
                $counts['unavailable'] = ($counts['unavailable'] ?? 0) + 1;
            }
        }
        return $counts;
    }

    public function remind(string $reference): string
    {
        if ($this->reminderPolicy === null) {
            return 'disabled';
        }
        try {
            discount_storage_reference($reference);
            $now = $this->now();
            $snapshot = $this->reminderSnapshot($reference);
            if ($snapshot === null) {
                return 'skipped';
            }
            if ($this->hasBothSubmissions($snapshot['purchase'])) {
                $this->store->cancelCompletedReminders($reference, $now);
                return 'suppressed';
            }
            $decision = $this->reminderPolicy->evaluate($snapshot['purchase'], $snapshot['schedule'], $now);
            if (!$decision['eligible']) {
                return 'skipped';
            }
            $event = new DiscountNotificationEvent(
                $decision['event_key'], $reference, $decision['recipient_type'],
                ($snapshot['schedule']['reminder_count'] ?? 0) + 1,
            );
            return $this->dispatch($event, $now, function () use ($event): DiscountMailMessage|DiscountNotificationPreparation|null {
                $snapshot = $this->reminderSnapshot($event->purchaseReference);
                if ($snapshot === null) {
                    return null;
                }
                $purchase = $snapshot['purchase'];
                if ($this->hasBothSubmissions($purchase)) {
                    return null;
                }
                $decision = $this->reminderPolicy->evaluate($purchase, $snapshot['schedule'], $this->now());
                if (!$decision['eligible'] || $decision['event_key'] !== $event->key) {
                    return $decision['eligible']
                        ? null : DiscountNotificationPreparation::Deferred;
                }
                $role = $event->recipientType;
                $profile = discount_id($purchase[$role === 'member' ? 'member_id' : 'asp_id']);
                $address = $this->recipients->participant($role, $profile);
                $draft = discount_reminder_draft($event->purchaseReference, $role);
                return $this->message($address, $draft['subject'], $draft['body'], 'discount_reminder');
            });
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    public function notifySubmission(DiscountSubmissionEvent $submission): string
    {
        if ($this->noticePolicy === null) {
            return 'disabled';
        }
        try {
            $now = $this->now();
            if (!$this->noticeDue($submission, $now)) {
                return 'skipped';
            }
            $event = new DiscountNotificationEvent($this->noticePolicy->key($submission), $submission->purchaseReference);
            return $this->dispatch($event, $now, function () use ($submission): DiscountMailMessage|DiscountNotificationPreparation|null {
                if (!$this->noticeDue($submission, $this->now())) {
                    // A purchase-scoped trigger may change; release preparation without retiring the key.
                    return DiscountNotificationPreparation::Deferred;
                }
                $reference = $submission->purchaseReference;
                $body = "Discount submission received for purchase $reference.";
                if ($this->noticePolicy->scope === DiscountSubmissionNoticeScope::Submission) {
                    $role = $submission->entryMode === 'member' ? 'Member' : 'ASP';
                    $body .= "\nSubmission: $role\nReceipt: " . $submission->receiptReference;
                }
                return $this->message($this->recipients->organisation(), 'Discount submission received', $body, 'discount_submission');
            });
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    private function reminderSnapshot(string $reference): ?array
    {
        $snapshot = $this->store->reminderSnapshot($reference);
        if ($snapshot !== null && (($snapshot['purchase']['purchase_reference'] ?? null) !== $reference
            || !array_key_exists('schedule', $snapshot))) {
            throw new RuntimeException('Invalid notification snapshot.');
        }
        return $snapshot;
    }

    private function hasBothSubmissions(array $purchase): bool
    {
        $member = $purchase['member_entry'] ?? null;
        $asp = $purchase['asp_entry'] ?? null;
        return is_array($member) && is_array($asp) && discount_entry_belongs($purchase, $member, 'member')
            && discount_entry_belongs($purchase, $asp, 'ASP');
    }

    private function noticeDue(DiscountSubmissionEvent $event, int $now): bool
    {
        $purchase = $this->store->noticePurchase($event);
        if ($purchase === null || ($purchase['participant_authored'] ?? true) !== true
            || ($purchase['purchase_reference'] ?? null) !== $event->purchaseReference
            || discount_id($purchase['purchase_id'] ?? null) !== $event->purchaseId) {
            return false;
        }
        $entry = $purchase[$event->entryMode === 'member' ? 'member_entry' : 'asp_entry'] ?? null;
        if (!is_array($entry) || !discount_entry_belongs($purchase, $entry, $event->entryMode)
            || discount_id($entry['id'] ?? null) !== $event->submissionId
            || ($entry['reference_id'] ?? null) !== $event->receiptReference) {
            return false;
        }
        return ($this->noticePolicy->isDue)($event, $purchase, $now) === true;
    }

    private function message(?string $address, string $subject, string $body, string $emailType): DiscountMailMessage
    {
        if ($address === null) {
            throw new RuntimeException('Notification recipient unavailable.');
        }
        return new DiscountMailMessage($address, $subject, $body, $emailType);
    }

    /** Reserve against another worker, recheck under lock, then deliver outside that transaction. */
    private function dispatch(DiscountNotificationEvent $event, int $now, Closure $compose): string
    {
        $claim = $this->store->reserve($event, $now);
        if ($claim === null) {
            return 'deduplicated';
        }
        if ($claim->eventKey !== $event->key) {
            return 'unavailable';
        }
        $preparationFailed = false;
        $attemptedAt = max($now, $this->now());
        try {
            $message = $this->store->startDispatch($claim, $attemptedAt, static function () use ($compose, &$preparationFailed): DiscountMailMessage|DiscountNotificationPreparation|null {
                try {
                    return $compose();
                } catch (Throwable $error) {
                    $preparationFailed = true;
                    throw $error;
                }
            });
        } catch (DiscountNotificationPreparationRolledBack) {
            return $preparationFailed ? $this->finish($event, $claim, DiscountMailOutcome::NotSent, $attemptedAt) : 'unavailable';
        } catch (Throwable) {
            // A durable dispatch marker might have committed. Never reopen it automatically.
            return 'unavailable';
        }
        if ($message === null) {
            return 'suppressed';
        }
        if ($message === DiscountNotificationPreparation::Deferred) {
            return 'deferred';
        }
        try {
            $outcome = $this->transport->deliver($message);
        } catch (Throwable) {
            $outcome = DiscountMailOutcome::Unknown;
        }
        return $this->finish($event, $claim, $outcome, $attemptedAt);
    }

    private function finish(DiscountNotificationEvent $event, DiscountNotificationClaim $claim, DiscountMailOutcome $outcome, int $attemptedAt): string
    {
        try {
            $at = max($attemptedAt, $this->now());
            $next = $outcome === DiscountMailOutcome::Sent && $event->occurrence !== null
                ? $this->reminderPolicy?->nextAfterSend($event->occurrence, $at) : null;
            $retryAt = null;
            if ($outcome === DiscountMailOutcome::NotSent && $this->retryAt !== null) {
                try {
                    $retry = ($this->retryAt)($event, $claim, $at);
                    $retryAt = is_int($retry) && $retry > $at ? $retry : null;
                } catch (Throwable) {
                    // Record the definite failure even if its retry policy is currently unavailable.
                }
            }
            $this->store->finish($claim, $outcome, $at, $retryAt, $next);
            return $outcome->value;
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    private function now(): int
    {
        $now = ($this->clock)();
        if (!is_int($now) || $now < 0) {
            throw new RuntimeException('Notification clock unavailable.');
        }
        return $now;
    }
}

function approved_discount_notification_worker(): ?DiscountNotificationWorker
{
    require_once __DIR__ . '/activation.php';
    require_once __DIR__ . '/shared_discount_mail.php';
    $settings = discount_activation_settings();
    if ($settings === null || !SharedDiscountMailTransport::configured()) {
        return null;
    }
    [$reminder, $notice, $mailbox] = discount_notification_policy($settings);
    $reminder = $reminder !== null && discount_activation_ready('reminders') ? $reminder : null;
    $notice = $notice !== null && discount_activation_ready('notices') ? $notice : null;
    if ($reminder === null && $notice === null) {
        return null;
    }
    require_once __DIR__ . '/../storage/notification_store.php';
    $pdo = \get_db_connection();
    return new DiscountNotificationWorker(
        new PdoDiscountNotificationStore($pdo, new PdoDiscountEvidence(), $reminder, $notice),
        new SharedDiscountRecipients($pdo, $mailbox),
        new SharedDiscountMailTransport($pdo), time(...), $reminder, $notice,
    );
}
