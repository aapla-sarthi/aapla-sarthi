# Member 6 → Member 5 | Admin review and reminders

**Aapla Sarthi · Team D · updated 16 December 2026**

The two-column review screen, missing-party indicator, attempt history and reminder draft are integrated. The same draft supplies the preview and copy action. Admin writes, reminder reservation and delivery still require the approved integration. See the [branch integration guide](../INTEGRATION.md).

## Access and setup

For sections 1–4 and history, require Team G's authenticated Admin access before retrieving or displaying records. Recheck permission and CSRF on every Admin change. For sections 5–6 use an authorised server worker for delivery. The pure decision helpers require an authorised caller. The storage readers use PDO. Admin screens recheck active role membership in `workflow/admin_review.php`. Keep retry tokens and digests private.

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
// In a protected Admin read with an authorised PDO connection
// $p = D\get_discount_review($pdo, $ref);
// if ($p === null) { return; }
```

**Implemented and tested in isolation.** Load `modules/discounts/storage/review.php`. `D\get_discount_review(PDO $pdo, string $purchaseReference): ?array` returns one fresh, authorised purchase snapshot shaped like the example above. Return `null` only for a confirmed missing or inaccessible purchase. Throw on infrastructure failure so the caller can report the service as unavailable and stop. Use `determine_submission_status()`, `assess_discount_match()` and `missing_submission()` on that snapshot to derive progress, comparison and the missing party.

Storage returns `reconciliation_required` as null. The Admin read model adds authoritative evidence when available. Never treat null as clearance. `DiscountStore::lockPurchase` in `modules/discounts/workflow/submission.php` is a transaction-only interface. Keep it out of Admin page reads.

## 2. Separate Member and ASP entries — Partially implemented

This reader returns both keys. Explicit null means absent. Missing keys or inconsistent rows require investigation.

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
- Both helpers are implemented and tested. Live verification still needs an approved Admin transition. Each present row has its own `pending`, `verified` or `rejected` status. Treat anything else as unavailable. Refresh after changes. A match never verifies a row.

```php
$progress = \determine_submission_status($m !== null, $a !== null);
$comparison = D\assess_discount_match($p, $m, $a);
$memberReview = $m === null ? null : ($m['status'] ?? 'unknown');
$aspReview = $a === null ? null : ($a['status'] ?? 'unknown');
// asp_pending, unresolved, pending, null
```

Team G confirmed that verification needs both linked submissions and matching amounts. Individual rejection and an audited correction target one receipt. `discount_plan_admin_review()` prepares intent only. On fetched main, the shared verify action now requires both parties. Shared rejection, preservation of originals and atomic audit writes still need alignment.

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

## 6. Reminder history — Implemented reads and proposed writes

Load `modules/discounts/storage/reminders.php`. The first two functions exist and have isolated tests. Reservation and recording are proposals pending Team G and Member 3. Use `D` as above.

| Signature | Result |
|---|---|
| `get_discount_reminder_schedule(PDO $pdo, string $purchaseId, string $recipientType): ?array` | Section 5 fields plus `reminder_id` for `member` or `ASP`, or null for confirmed absence |
| `list_discount_reminder_attempts(PDO $pdo, string $reminderId): array` | Rows with `attempt_number`, `attempt_status`, `attempted_at` and nullable `sent_at`. Empty means none |
| `reserve_discount_reminder(string $purchaseId, string $recipientType, string $eventKey): ?string` | Atomic reservation ID, or null if stale or claimed |
| `record_discount_reminder_attempt(string $reservationId, string $outcome, int $attemptedAt, ?int $sentAt): bool` | True after saving a confirmed `sent` or `failed` outcome and schedule update |

```php
// Available reads with authorised PDO
// $s = D\get_discount_reminder_schedule($pdo, '42', 'ASP');
// if ($s !== null) {
//     $history = D\list_discount_reminder_attempts($pdo, (string) $s['reminder_id']);
// }
// Proposed writes only, after a fresh eligible decision
// $claim = D\reserve_discount_reminder('42', 'ASP', $first['event_key']);
// if ($claim === null) { return; }
// After rechecking and confirming delivery:
// $saved = D\record_discount_reminder_attempt($claim, 'sent', 1060, 1061);
```

The shared schema includes schedule and attempt tables. Member 3 and Team G still own the durable reservation and attempt contract. Member 5 still needs the server-only worker that rechecks the missing role, resolves the recipient through the approved account source, hands the draft to the approved mail transport and records the result. Keep the separate submission notification on its own committed trigger. A status without a consistent sent timestamp appears as unconfirmed.

**Test now** with both submission orders, neither, both, mismatches, holds, reviewed entries, timing boundaries and an entry arriving during queueing. Live Admin, database and delivery tests remain pending.
