<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;

require_once __DIR__ . '/../storage/purchase_rows.php';

/**
 * Read-only decision for Member 5. Input times are Unix seconds, normalised by the adapter.
 * A null schedule explicitly means no previous reminder. Resolve failed or uncertain sends
 * before rearming a pending schedule. The caller must reserve the key and recheck at dispatch.
 *
 * @param array{purchase_id:int|string,member_id:int|string,asp_id:int|string,reconciliation_required:bool,
 *   member_entry:?array,asp_entry:?array} $purchase
 * @param array{purchase_id:int|string,recipient_type:'member'|'ASP',reminder_status:string,
 *   reminder_count:int,last_reminder_sent_at:?int,next_reminder_at:?int}|null $schedule
 * @return array{eligible:bool, reason:string, recipient_type:?string, event_key:?string}
 */
function evaluate_discount_reminder(
    array $purchase,
    ?array $schedule,
    int $now,
    int $initialDelay,
    int $maxReminders,
    ?int $repeatDelay = null,
): array {
    $skip = static fn(string $reason): array => [
        'eligible' => false, 'reason' => $reason, 'recipient_type' => null, 'event_key' => null,
    ];
    // The next occurrence must fit the proposed unsigned INT reminder counter.
    if ($now < 0 || $initialDelay < 0 || $maxReminders < 1 || $maxReminders > 4294967295
        || ($maxReminders > 1 && ($repeatDelay === null || $repeatDelay <= 0))) {
        return $skip('invalid_policy_or_clock');
    }
    if (!array_key_exists('member_entry', $purchase) || !array_key_exists('asp_entry', $purchase)
        || ($purchase['reconciliation_required'] ?? null) !== false
        || ($purchase['participant_authored'] ?? true) !== true) {
        return $skip('unresolved');
    }

    $member = $purchase['member_entry'];
    $asp = $purchase['asp_entry'];
    $recipient = \missing_submission($member !== null, $asp !== null);
    if ($recipient === null) {
        return $skip($member === null ? 'neither_submitted' : 'both_submitted');
    }
    $entry = $member ?? $asp;
    if (!is_array($entry) || ($entry['status'] ?? null) !== 'pending'
        || !discount_entry_belongs($purchase, $entry, $member !== null ? 'member' : 'ASP')) {
        return $skip('unresolved');
    }
    try {
        $id = discount_id($purchase['purchase_id'] ?? null);
        discount_id($purchase[$recipient === 'ASP' ? 'asp_id' : 'member_id'] ?? null);
        if ($schedule !== null && (discount_id($schedule['purchase_id'] ?? null) !== $id
            || ($schedule['recipient_type'] ?? null) !== $recipient)) {
            return $skip('wrong_schedule');
        }
    } catch (InvalidArgumentException) {
        return $skip('unresolved');
    }

    $start = $entry['created_at'] ?? null;
    if (!is_int($start) || $start < 0 || $start > $now) {
        return $skip('invalid_timestamp');
    }
    $count = 0;
    if ($schedule !== null) {
        if (($schedule['reminder_status'] ?? null) !== 'pending') {
            return $skip('schedule_inactive');
        }
        if (!array_key_exists('next_reminder_at', $schedule) || !array_key_exists('last_reminder_sent_at', $schedule)) {
            return $skip('invalid_timestamp');
        }
        $count = $schedule['reminder_count'] ?? null;
        $next = $schedule['next_reminder_at'];
        $last = $schedule['last_reminder_sent_at'];
        if (!is_int($count) || $count < 0 || $count >= $maxReminders) {
            return $skip('invalid_or_exhausted_count');
        }
        // A new pending row may leave both times explicitly null until its first dispatch.
        if (($next !== null && (!is_int($next) || $next < $start))
            || ($count === 0 && $last !== null)
            || ($count > 0 && (!is_int($last) || $last < $start || $last > $now || $next === null || $next < $last))) {
            return $skip('invalid_timestamp');
        }
        if (($next !== null && $now < $next) || ($count > 0 && $now - $last < $repeatDelay)) {
            return $skip('too_early');
        }
    }
    if ($now - $start < $initialDelay) {
        return $skip('too_early');
    }

    return [
        'eligible' => true,
        'reason' => 'due',
        'recipient_type' => $recipient,
        'event_key' => 'discount:' . $id . ':' . $recipient . ':' . ($count + 1),
    ];
}


/** Compose the existing preview copy for the missing role. No addresses or delivery side effects. */
function discount_reminder_draft(string $purchaseReference, string $recipientType): array
{
    $reference = discount_storage_reference($purchaseReference);
    $role = match ($recipientType) {
        'member' => 'Member',
        'ASP' => 'ASP',
        default => throw new \InvalidArgumentException('Unknown reminder recipient.'),
    };
    $subject = "Reminder – Pending Discount Submission ($reference)";
    $greeting = "Dear $role,";
    $message = "Our records indicate that the $role submission for purchase reference $reference is still pending.";
    $request = $role === 'ASP'
        ? 'Please submit the ASP bill and discount details so that the Admin can compare them with the Member submission.'
        : 'Please submit your bill and discount details so that the Admin can compare them with the ASP submission.';
    $body = implode("\n\n", [$greeting,$message,$request,"Thank you,\nAapla Sarthi Admin Team"]);
    return compact('subject','greeting','message','request','body');
}
