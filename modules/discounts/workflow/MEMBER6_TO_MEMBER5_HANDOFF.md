# Member 6 → Member 5 | Admin review and reminders

**Aapla Sarthi · Team D · 14 December 2026**

Build the two-column review screen, missing-party indicator and reminder preview now. Member 3's live reads and writes are pending. Get the workflow, validation library and tests together from [`team-d`](https://github.com/aapla-sarthi/aapla-sarthi/tree/team-d/modules/discounts).

## Access and setup

For sections 1–4 and history, require Team G's authenticated Admin access before retrieving or displaying records. Recheck permission and CSRF on every Admin change. For sections 5–6 use an authorised server worker for delivery. The PHP helpers below perform no login, permissions check, SQL or email delivery. Keep retry tokens and digests private.

Combine the active blocks in order from the repository root with PHP 8.2+. These fictional values are for isolated tests. Never substitute them after a failed lookup. The imports below cover all working helpers. `D` aliases `AaplaSarthi\Discounts`. `reminders.php` loads `matching.php` and `status.php`. The status functions are global.

```php
<?php
declare(strict_types=1);
use AaplaSarthi\Discounts as D;

require_once 'modules/discounts/workflow/references.php';
require_once 'modules/discounts/workflow/reminders.php';

$ref = 'PUR-' . str_repeat('a', 32);
$p = [
    'purchase_id' => '42', 'purchase_reference' => $ref,
    'member_id' => '11', 'asp_id' => '22',
    'reconciliation_required' => false,
    'member_entry' => [
        'purchase_id' => '42', 'entry_mode' => 'member',
        'member_id' => '11', 'asp_id' => null,
        'reference_id' => 'SUB-' . str_repeat('b', 32),
        'bill_amount' => '100.00', 'discount_amount' => '10.00',
        'payable_amount' => '90.00', 'discount_percent' => '10.00',
        'status' => 'pending', 'created_at' => 1000,
    ],
    'asp_entry' => null,
];
```

## 1. Find a purchase by reference — Partially implemented

**Implemented and tested** in `modules/discounts/workflow/references.php`. The instance method `D\DiscountReferences::acceptsPurchase(string $value): bool` checks the configured format only. Use the shared `purchase_reference`. Each side has its own `reference_id`. Never infer a purchase from an invoice, amount or pair of users.

```php
$refs = new D\DiscountReferences();
if (!$refs->acceptsPurchase($ref)) {
    throw new InvalidArgumentException('Invalid reference.');
}
// Future Admin read only:
// $p = D\get_discount_review($ref);
// if ($p === null) { return; }
```

**Proposed interface awaiting Member 3.** Future import `modules/discounts/storage/review.php`. `D\get_discount_review(string $purchaseReference): ?array` should return one fresh, authorised purchase snapshot shaped like the example above. Return `null` only for a confirmed missing or inaccessible purchase. Throw on infrastructure failure so the caller can report the service as unavailable and stop. Use `determine_submission_status()`, `assess_discount_match()` and `missing_submission()` on that snapshot to derive progress, comparison and the missing party.

This file and function do not exist. `DiscountStore::lockPurchase` in `modules/discounts/workflow/submission.php` is a transaction-only interface. Keep it out of Admin page reads.

## 2. Separate Member and ASP entries — Partially implemented

Use the same proposed read. Member 3 must return both keys. Explicit null means absent. Missing keys or inconsistent rows require investigation.

**Implemented and tested** in `modules/discounts/workflow/matching.php`. `D\discount_entry_belongs(array $purchase, array $entry, string $mode): bool` checks purchase ID, role, submitting profile and an explicitly null opposite profile.

```php
foreach (['member_entry' => 'member', 'asp_entry' => 'ASP'] as $slot => $mode) {
    if (!array_key_exists($slot, $p)) {
        throw new UnexpectedValueException('Incomplete purchase.');
    }
    $row = $p[$slot];
    if ($row !== null && (!is_array($row)
        || !D\discount_entry_belongs($p, $row, $mode))) {
        throw new UnexpectedValueException('Inconsistent entry.');
    }
}
$m = $p['member_entry'];
$a = $p['asp_entry'];
```

Show each receipt, time, amounts and review status separately. Display “Awaiting submission” for an empty slot. Never prefill it from the other side.

## 3. Progress and verification — Partially implemented

- `\determine_submission_status(bool $memberSubmitted, bool $aspSubmitted): string` in `modules/discounts/workflow/status.php` returns the progress in section 4.
- `D\assess_discount_match(array $purchase, ?array $member, ?array $asp): string` in `modules/discounts/workflow/matching.php` compares bill and discount. Results are `matched`, `mismatch` or `unresolved`. Missing, held or inconsistent entries can be unresolved.
- Both helpers are implemented and tested. Live verification requires the proposed Admin read. Each present row has its own `pending`, `verified` or `rejected` status. Treat anything else as unavailable. Refresh after changes. A match never verifies a row.

```php
$progress = \determine_submission_status($m !== null, $a !== null);
$comparison = D\assess_discount_match($p, $m, $a);
$memberReview = $m === null ? null : ($m['status'] ?? 'unknown');
$aspReview = $a === null ? null : ($a['status'] ?? 'unknown');
// asp_pending, unresolved, pending, null
```

Member 6 has no Admin write function. Team G's `origin/main` Admin action permits one-sided verification. Reviewing the sole entry blocks the other submission and suppresses reminders. We propose waiting for both entries before ordinary verification. Agree exceptions, correction, reopening, locks and audit ownership with Team G.

## 4. Missing party — Implemented and tested

Global `\missing_submission(bool $memberSubmitted, bool $aspSubmitted): ?string` in `modules/discounts/workflow/status.php` uses the authorised entries from section 2. Member comes first. Reviewed rows still count.

```php
$missing = \missing_submission($m !== null, $a !== null); // ASP
```

| Present | Progress | Missing |
|---|---|---|
| Neither | `neither_submitted` | `null` |
| Member only | `asp_pending` | `ASP` |
| ASP only | `member_pending` | `member` |
| Both | `both_submitted` | `null` |

## 5. Reminder eligibility — Implemented and tested

`D\evaluate_discount_reminder(array $purchase, ?array $schedule, int $now, int $initialDelay, int $maxReminders, ?int $repeatDelay = null): array` in `modules/discounts/workflow/reminders.php`.

Use fresh authorised records. Require one correctly linked pending row, both participant IDs and Boolean `reconciliation_required = false`. Times are integer Unix seconds. Delays are seconds. Initial delay must be non-negative. Limits are 1–4,294,967,295. More than one reminder requires a positive repeat delay. Timing is unapproved. Use null only for a confirmed absent schedule. A lookup failure stops delivery.

```php
// Test clock and policy only
$first = D\evaluate_discount_reminder($p, null, 1060, 60, 1);
// true, due, ASP, discount:42:ASP:1
$schedule = [
    'purchase_id' => '42', 'recipient_type' => 'ASP',
    'reminder_status' => 'pending', 'reminder_count' => 1,
    'last_reminder_sent_at' => 1060, 'next_reminder_at' => 1100,
];
$repeat = D\evaluate_discount_reminder($p, $schedule, 1120, 60, 2, 60);
// true, due, ASP, discount:42:ASP:2
```

The result contains `eligible: bool`, `reason: string`, `recipient_type: ?string` and `event_key: ?string`. On refusal both nullable fields are null.

| Reason | Action |
|---|---|
| `due` | Reserve and recheck before dispatch |
| `both_submitted`, `neither_submitted`, `unresolved` | Suppress |
| `wrong_schedule`, `schedule_inactive` | Check purchase, role and pending state |
| `too_early` | Wait for all applicable delays and next scheduled time |
| `invalid_or_exhausted_count`, `invalid_timestamp`, `invalid_policy_or_clock` | Stop and inspect |

An initial pending row can have integer count zero and both timestamps explicitly null. A repeat needs a rearmed pending row with valid last and next times. A decision alone sends nothing.

## 6. Reminder history — Proposed interface awaiting Member 3

Future import `modules/discounts/storage/reminders.php`. The file and these functions do not exist. Use `D` as above.

| Proposed signature | Result |
|---|---|
| `get_discount_reminder_schedule(string $purchaseId, string $recipientType): ?array` | Section 5 fields plus `reminder_id` for `member` or `ASP`, or null for confirmed absence |
| `list_discount_reminder_attempts(string $reminderId): array` | Rows with `attempt_number`, `attempt_status`, `attempted_at` and nullable `sent_at`. Empty means none |
| `reserve_discount_reminder(string $purchaseId, string $recipientType, string $eventKey): ?string` | Atomic reservation ID, or null if stale or claimed |
| `record_discount_reminder_attempt(string $reservationId, string $outcome, int $attemptedAt, ?int $sentAt): bool` | True after saving a confirmed `sent` or `failed` outcome and schedule update |

```php
// Proposed calls only
// $s = D\get_discount_reminder_schedule('42', 'ASP');
// if ($s !== null) {
//     $history = D\list_discount_reminder_attempts((string) $s['reminder_id']);
// }
// Only for a fresh eligible decision:
// $claim = D\reserve_discount_reminder('42', 'ASP', $first['event_key']);
// if ($claim === null) { return; }
// After rechecking and confirming delivery:
// $saved = D\record_discount_reminder_attempt($claim, 'sent', 1060, 1061);
```

Team G's `origin/main@15569bd` includes schedule and attempt tables. Member 3 must agree durable reservations and retries with Team G. Member 5 must reserve each purchase/role/occurrence once, reread both records and suppress stale events. Resolve the missing party's address server-side and send outside the transaction. Count successful reminders separately from attempts. On storage failure or uncertain delivery, reconcile before retrying. Keep organisation emails separate.

**Test now** with both submission orders, neither, both, mismatches, holds, reviewed entries, timing boundaries and an entry arriving during queueing. Live Admin, database and delivery tests remain pending.
