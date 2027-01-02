<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
require __DIR__ . '/../../workflow/notification_worker.php';
require __DIR__ . '/../../workflow/shared_discount_mail.php';
require __DIR__ . '/../../validation/validation.php';

function notification_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

final class NotificationFixture implements D\DiscountNotificationStore, D\DiscountNotificationRecipients, D\DiscountMailTransport
{
    public array $purchase, $claims = [], $attempts = [], $messages = [], $lookups = [], $submissionEvents = [];
    public ?array $schedule = null;
    public int $now = 100, $cancellations = 0;
    public ?Closure $beforeDispatch = null, $duringDelivery = null;
    public bool $failRecord = false, $losePreparation = false, $acceptThenThrow = false, $noAddress = false;
    public D\DiscountMailOutcome $outcome = D\DiscountMailOutcome::Sent;

    public function __construct(string $first)
    {
        $this->purchase = [
            'purchase_id'=>'1','purchase_reference'=>'PUR-fixture','member_id'=>'11','asp_id'=>'22',
            'reconciliation_required'=>false,'member_entry'=>null,'asp_entry'=>null,
        ];
        $this->addSubmission($first);
    }

    public function addSubmission(string $role): D\DiscountSubmissionEvent
    {
        $member = $role === 'member';
        $id = $member ? '201' : '202';
        $receipt = $member ? 'MEM-fixture' : 'ASP-fixture';
        $this->purchase[$member ? 'member_entry' : 'asp_entry'] = [
            'id'=>$id,'purchase_id'=>'1','reference_id'=>$receipt,'created_at'=>100,'status'=>'pending',
            'entry_mode'=>$role,'member_id'=>$member ? '11' : null,'asp_id'=>$member ? null : '22',
        ] + D\Validation\calculateDiscount($member ? '129.67' : '382.91', $member ? '10.67' : '27.91');
        return $this->submissionEvents[$id] = new D\DiscountSubmissionEvent('1', $id, 'PUR-fixture', $receipt, $role);
    }

    public function dueReminderReferences(int $now, int $limit): iterable { return ['PUR-fixture']; }
    public function dueSubmissionEvents(int $now, int $limit): iterable { return $this->submissionEvents; }
    public function reminderSnapshot(string $purchaseReference): ?array
    {
        return $purchaseReference === $this->purchase['purchase_reference']
            ? ['purchase'=>$this->purchase, 'schedule'=>$this->schedule] : null;
    }
    public function noticePurchase(D\DiscountSubmissionEvent $event): ?array
    {
        return $this->reminderSnapshot($event->purchaseReference)['purchase'] ?? null;
    }
    public function cancelCompletedReminders(string $purchaseReference, int $now): void
    {
        if ($this->purchase['member_entry'] !== null && $this->purchase['asp_entry'] !== null) {
            $this->cancellations++;
            foreach ($this->claims as &$claim) {
                if (str_starts_with($claim['claim']->eventKey, 'discount:') && in_array($claim['state'], ['reserved','not_sent'], true)) {
                    $claim['state'] = 'suppressed';
                }
            }
            unset($claim);
        }
    }

    public function reserve(D\DiscountNotificationEvent $event, int $now): ?D\DiscountNotificationClaim
    {
        $previous = $this->claims[$event->key] ?? null;
        if ($previous !== null && ($previous['state'] !== 'not_sent' || $previous['retry'] === null || $now < $previous['retry'])) {
            return null;
        }
        $attempt = ($previous['claim']->attemptNumber ?? 0) + 1;
        $claim = new D\DiscountNotificationClaim($event->key, (string)$attempt, $attempt);
        $this->claims[$event->key] = ['claim'=>$claim,'state'=>'reserved','retry'=>null];
        return $claim;
    }

    public function startDispatch(D\DiscountNotificationClaim $claim, int $now, Closure $message): D\DiscountMailMessage|D\DiscountNotificationPreparation|null
    {
        $row = &$this->claims[$claim->eventKey];
        if ($row['claim'] !== $claim || $row['state'] !== 'reserved') throw new LogicException('Invalid dispatch');
        if ($this->beforeDispatch !== null) {
            $concurrent = $this->beforeDispatch;
            $this->beforeDispatch = null;
            $concurrent();
        }
        try {
            $draft = $message();
        } catch (Throwable $error) {
            throw new D\DiscountNotificationPreparationRolledBack('Confirmed preparation rollback', 0, $error);
        }
        if ($draft === D\DiscountNotificationPreparation::Deferred) {
            unset($this->claims[$claim->eventKey]);
            return $draft;
        }
        $row['state'] = $draft === null ? 'suppressed' : 'started';
        if ($this->losePreparation) throw new RuntimeException('Synthetic loss after start write');
        return $draft;
    }

    public function finish(D\DiscountNotificationClaim $claim, D\DiscountMailOutcome $outcome, int $at, ?int $retryAt, ?int $nextReminderAt): void
    {
        if ($this->failRecord) throw new RuntimeException('Synthetic history failure');
        $row = &$this->claims[$claim->eventKey];
        if ($row['claim'] !== $claim || !in_array($row['state'], ['reserved','started'], true)) throw new LogicException('Invalid finalisation');
        $row['state'] = $outcome->value;
        $row['retry'] = $retryAt;
        $this->attempts[] = [$claim->eventKey, $claim->attemptNumber, $outcome, $at, $retryAt, $nextReminderAt];
        if (str_starts_with($claim->eventKey, 'discount:') && $outcome === D\DiscountMailOutcome::Sent) {
            $this->schedule = [
                'purchase_id'=>'1','recipient_type'=>explode(':',$claim->eventKey)[2],
                'reminder_status'=>$nextReminderAt === null ? 'sent' : 'pending',
                'reminder_count'=>($this->schedule['reminder_count'] ?? 0) + 1,
                'last_reminder_sent_at'=>$at,'next_reminder_at'=>$nextReminderAt,
            ];
        }
    }

    public function participant(string $entryMode, string $profileId): ?string
    {
        $this->lookups[] = [$entryMode,$profileId];
        return $this->noAddress ? null : strtolower($entryMode) . '@example.test';
    }

    public function organisation(): ?string
    {
        $this->lookups[] = ['organisation'];
        return $this->noAddress ? null : 'organisation@example.test';
    }

    public function deliver(D\DiscountMailMessage $message): D\DiscountMailOutcome
    {
        $this->messages[] = $message;
        if ($this->duringDelivery !== null) ($this->duringDelivery)();
        if ($this->acceptThenThrow) throw new RuntimeException('Synthetic SMTP acknowledgement loss');
        return $this->outcome;
    }

    public function worker(?D\DiscountReminderPolicy $reminders = null, ?D\DiscountSubmissionNoticePolicy $notices = null, ?Closure $retry = null): D\DiscountNotificationWorker
    {
        return new D\DiscountNotificationWorker($this, $this, $this, fn(): int => $this->now, $reminders, $notices, $retry);
    }
}

$ref = 'PUR-fixture';
$reminders = new D\DiscountReminderPolicy(10, 2, 40);
$notice = new D\DiscountSubmissionNoticePolicy(D\DiscountSubmissionNoticeScope::Submission, static fn()=>true);
notification_check(D\approved_discount_notification_worker() === null, 'production worker requires approved composition');
notification_check(!function_exists('mail_config') && !class_exists('PHPMailer\PHPMailer\PHPMailer', false), 'loading shared mail adapter performs no SMTP or config setup');

foreach (['member'=>'ASP','ASP'=>'member'] as $first => $missing) {
    $fixture = new NotificationFixture($first);
    $worker = $fixture->worker($reminders);
    $fixture->now = 109;
    notification_check($worker->remind($ref) === 'skipped' && !$fixture->claims && !$fixture->lookups, "$first before approved due time");
    $fixture->now++;
    $concurrent = null;
    $fixture->duringDelivery = function () use ($worker, $ref, &$concurrent): void {
        $concurrent = $worker->remind($ref);
    };
    notification_check($worker->remind($ref) === 'sent' && $concurrent === 'deduplicated', "$first reserve before concurrent delivery");
    notification_check($fixture->lookups === [[$missing, $missing === 'ASP' ? '22' : '11']], "$first resolves only correct missing profile");
    $message = $fixture->messages[0];
    notification_check($message->emailType === 'discount_reminder'
        && $message->recipient === strtolower($missing) . '@example.test' && str_contains($message->body,$ref)
        && !str_contains($message->body, '129.67') && !str_contains($message->body, '382.91'), "$first reminder body and private amounts");
    notification_check($fixture->attempts === [["discount:1:$missing:1",1,D\DiscountMailOutcome::Sent,110,null,150]], "$first first occurrence history and next due");
    $fixture->now = 149;
    notification_check($worker->remind($ref) === 'skipped', "$first repeat waits until approved time");
    $fixture->now++;
    notification_check($worker->run(5) === ['sent'=>1] && count($fixture->messages) === 2, "$first next occurrence dispatched by batch");
    notification_check($fixture->attempts[1] === ["discount:1:$missing:2",1,D\DiscountMailOutcome::Sent,150,null,null], "$first repeat is separately recorded");
    $fixture->now++;
    notification_check($worker->remind($ref) === 'skipped', "$first configured reminder limit");
    $fixture->addSubmission($missing);
    notification_check($worker->remind($ref) === 'suppressed' && $fixture->cancellations === 1
        && count($fixture->attempts) === 2, "$first completion cancels queued reminders and retains history");

    $fixture = new NotificationFixture($first);
    $fixture->now=120;
    $fixture->beforeDispatch=function () use ($fixture, $missing): void {
        $fixture->addSubmission($missing);
        $fixture->purchase['reconciliation_required'] = true;
    };
    notification_check($fixture->worker($reminders)->remind($ref) === 'suppressed'
        && !$fixture->messages && !$fixture->lookups && !$fixture->attempts, "$first counterpart joins between reserve and dispatch");

    $fixture = new NotificationFixture($first);
    $fixture->now=120;
    $fixture->beforeDispatch=function () use ($fixture): void { $fixture->purchase['reconciliation_required'] = true; };
    notification_check($fixture->worker($reminders)->remind($ref) === 'deferred' && !$fixture->messages
        && !$fixture->claims, "$first transient hold before dispatch releases reservation");
    $fixture->purchase['reconciliation_required']=false;
    notification_check($fixture->worker($reminders)->remind($ref) === 'sent', "$first due occurrence survives cleared hold");
}

$fixture = new NotificationFixture('member');
$fixture->now=120;
$retry = static fn($event, $claim, $now): ?int => $claim->attemptNumber === 1 ? $now + 25 : null;
$worker=$fixture->worker($reminders, retry:$retry);
$fixture->outcome=D\DiscountMailOutcome::NotSent;
notification_check($worker->remind($ref) === 'not_sent' && $fixture->attempts[0][4] === 145 && $fixture->schedule === null, 'definite failure records retry without advancing occurrence');
$fixture->now=144;
notification_check($worker->remind($ref) === 'deduplicated' && count($fixture->messages) === 1, 'no retry before recorded time');
$fixture->now=145;
$fixture->outcome=D\DiscountMailOutcome::Sent;
notification_check($worker->remind($ref) === 'sent' && $fixture->attempts[1][0] === $fixture->attempts[0][0]
    && $fixture->attempts[1][1] === 2, 'due retry reuses original key and advances attempt number');

foreach (['unknown','recording','preparation','missing_address','no_retry'] as $failure) {
    $fixture = new NotificationFixture('member');
    $fixture->now=120;
    $fixture->acceptThenThrow = $failure === 'unknown';
    $fixture->failRecord = $failure === 'recording';
    $fixture->losePreparation = $failure === 'preparation';
    $fixture->noAddress = $failure === 'missing_address';
    if ($failure === 'no_retry') $fixture->outcome = D\DiscountMailOutcome::NotSent;
    $worker = $fixture->worker($reminders, retry: in_array($failure,['missing_address','no_retry'],true) ? null : $retry);
    $expected = match ($failure) {
        'unknown'=>'unknown', 'recording','preparation'=>'unavailable', default=>'not_sent',
    };
    notification_check($worker->remind($ref) === $expected, "$failure fixed failure reason");
    notification_check(count($fixture->messages) === (in_array($failure,['preparation','missing_address'],true) ? 0 : 1), "$failure no extra SMTP attempt");
    $fixture->now=400;
    notification_check($worker->remind($ref) === 'deduplicated', "$failure no unapproved retry");
}

foreach (['member'=>'ASP','ASP'=>'member'] as $first=>$second) {
    $fixture = new NotificationFixture($first);
    $one = array_values($fixture->submissionEvents)[0];
    $two = $fixture->addSubmission($second);
    $worker = $fixture->worker(notices:$notice);
    $invalid = new D\DiscountSubmissionEvent('1',$one->submissionId,$ref,'other-receipt',$first);
    notification_check($worker->notifySubmission($invalid) === 'skipped' && !$fixture->claims, "$first notice requires exact accepted receipt");
    notification_check($worker->notifySubmission($one) === 'sent'
        && $worker->notifySubmission($one) === 'deduplicated' && $worker->notifySubmission($two) === 'sent', "$first configured per-submission notices and replay deduplication");
    notification_check($fixture->lookups === [['organisation'],['organisation']] && count($fixture->messages) === 2, "$first organisation only");
    foreach ($fixture->messages as $index=>$mail) {
        $source = [$one,$two][$index];
        notification_check($mail->emailType === 'discount_submission'
            && $mail->recipient === 'organisation@example.test' && str_contains($mail->body,$source->receiptReference)
            && !str_contains($mail->body, [$two,$one][$index]->receiptReference)
            && !preg_match('/129\.67|382\.91|10\.67|27\.91/', $mail->body), "$first notice $index omits other receipt and amounts");
    }
}
$fixture = new NotificationFixture('member');
$one = array_values($fixture->submissionEvents)[0];
$rules = new D\DiscountSubmissionNoticePolicy(D\DiscountSubmissionNoticeScope::Purchase,
    static fn($event, $purchase): bool => $purchase['member_entry'] !== null && $purchase['asp_entry'] !== null);
notification_check($fixture->worker()->run(5) === [] && !$fixture->claims, 'missing policies disable both kinds of notifications');
$worker = $fixture->worker(notices:$rules);
notification_check($worker->run(5) === ['skipped'=>1] && !$fixture->claims, 'explicit purchase trigger defers first committed submission');
$fixture->addSubmission('ASP');
notification_check($worker->run(5) === ['sent'=>1,'deduplicated'=>1] && count($fixture->messages) === 1
    && $fixture->attempts[0][0] === 'discount-notice:purchase:1', 'explicit purchase scope deduplicates both committed events');
notification_check(!str_contains($fixture->messages[0]->body,'MEM-fixture') && !str_contains($fixture->messages[0]->body,'ASP-fixture'), 'purchase-scoped body takes no receipt from either side');

$fixture = new NotificationFixture('member');
$fixture->addSubmission('ASP');
$worker = $fixture->worker(notices:$notice);
notification_check($worker->run(1) === ['sent'=>1] && count($fixture->messages) === 1, 'batch limit enforced even if provider supplies extra candidates');
$fixture->acceptThenThrow = true;
notification_check($worker->run(2) === ['deduplicated'=>1,'unknown'=>1], 'submission notification records uncertain delivery separately');
notification_check($worker->run(2) === ['deduplicated'=>2] && count($fixture->messages) === 2, 'uncertain submission notification is never automatically resent');

try {
    new D\DiscountMailMessage("organisation@example.test\r\nBcc: other@example.test", 'Subject', 'Body');
    throw new LogicException('Header injection accepted');
} catch (InvalidArgumentException) {
    notification_check(true, 'reject unsafe address header');
}
