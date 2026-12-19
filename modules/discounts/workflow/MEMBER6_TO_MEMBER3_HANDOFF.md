# Member 6 → Member 3 | Discount storage contract

**Aapla Sarthi · Team D · updated 16 December 2026**

Member 6 coordinates submissions and calls Member 2's validator. Member 3 owns storage and transaction guarantees. Get the workflow, validation library and tests together from [`team-d`](https://github.com/aapla-sarthi/aapla-sarthi/tree/team-d/modules/discounts). The six methods now exist in `storage/transaction_store.php`. Production needs `DiscountStorageEvidence` and an approved database. See the [integration guide](../INTEGRATION.md).

## Required PHP interface

Load `modules/discounts/workflow/submission.php`. Import `AaplaSarthi\Discounts\DiscountTransactionStore` and `AaplaSarthi\Discounts\DiscountReceipt`. Implement `DiscountTransactionStore extends DiscountStore`. The first five methods are inherited.

| Method | Contract |
|---|---|
| `atomic(callable $operation): array` | Run the zero-argument callback on one transaction. Return its array only after commit. Roll back on failure and propagate the error. |
| `lockReceipt(string $formToken): ?DiscountReceipt` | Serialise this token first, even when absent. Hold the lock through transaction end. Return the latest committed receipt or null for confirmed absence. Support a second read under the lock. |
| `createPurchase(string $reference, string $memberId, string $aspId): string` | Insert the exact server-generated reference and both verified profile IDs. Return the new internal purchase ID as a decimal string. Leave other purchases untouched. |
| `lockPurchase(string $reference): ?array` | Lock the selected purchase and both submission slots. Return the snapshot below or null when missing. Transaction use only. |
| `saveSubmission(array $entry, array $context, DiscountReceipt $receipt): array\|false` | Store the entry, context, receipt and required events atomically. Return actual financial and context readback before commit. Return false or throw on failure. |
| `transactionPdo(): \PDO` | Return the same active connection used by `atomic()`. Throw outside it. Member 2's adapter checks `inTransaction()`. Never open a second connection for validation. |

Use prepared statements and exception-mode PDO. No database failure may masquerade as an empty slot, missing receipt or absent schedule.

## Purchase and entry shapes

IDs are positive integers or canonical decimal strings through `18446744073709551615`. Preserve large IDs as strings. Resolve both parties for ordinary purchases. Never match on amounts, invoice, date or participant pair alone.

- **Locked snapshot** — `purchase_id`, exact `purchase_reference`, `member_id`, `asp_id`, trusted Boolean `reconciliation_required` and both keys `member_entry` and `asp_entry`. Each slot is an independent row or explicit null. Missing clearance must never default to false.
- **Submission** — `purchase_id`, unique `reference_id`, private `form_token`, nullable `invoice_number`, `entered_by` (account ID), `entry_mode`, `member_id`, `asp_id`, `status` and four financial fields. Mode `member` sets only the Member profile. Mode `ASP` sets only the ASP profile. The opposite ID must be null. New status is `pending`. Return current status and integer Unix `created_at` when reading.
- **Financial readback** — `bill_amount`, `discount_amount`, `payable_amount` and `discount_percent` as canonical two-decimal strings. Read the saved row after triggers. Never echo the request or use floats. A discrepancy must roll back the operation.
- **Context readback** — Return `card_number` and `service_delivered` exactly as validated, including explicit nulls. The Member 2 adapter also supplies string `card_id`, `card_type`, `package_id`, `category_id` and `offer_id`. Return these five together when supplied. These are PHP fields. Team G must approve durable storage. If unavailable, fail the write.

## Ordering, duplicate prevention and recovery

1. The workflow authenticates, checks CSRF and binds the form token to the participant. Inside `atomic()` lock the token before any purchase. A missing token needs a concurrency-safe reservation strategy.
2. Persist `DiscountReceipt(string $requestDigest, string $purchaseReference, string $submissionReference)` keyed by the private form token. Preserve the original digest and references across corrections and restarts. An identical authorised retry returns `REPLAYED` without another write or email. Changed input returns `RETRY_CONFLICT`.
3. For a fresh request the adapter uses the transaction PDO and trusted eligibility resolver. On `join` it lazily calls `lockPurchase` once after eligibility. Member 2 gets only the four identifiers. Member 6 reuses both locked entries, checks the hold, ownership, duplicate slot and review state. On `initiate` create a new purchase after validation.
4. Enforce unique references, tokens and one row per `(purchase_id, entry_mode)`. Never overwrite a competing entry. Agree consistent purchase and slot locking with Admin and reminder workers. Save and verify all data before commit.
5. Only after confirmed rollback signal `AaplaSarthi\Discounts\ReferenceCollision` for a generated reference collision or `AaplaSarthi\Discounts\SubmissionRace` for a retryable competing write. The workflow restarts with the same token, by default up to three attempts. Uncertain commit or unknown failure must surface as unavailable. Recover with the original token.

## Implemented reads and proposed reminder writes

The first three reads exist and have isolated tests. Reservation and attempt writes remain proposals. All use `AaplaSarthi\Discounts`. Protect Admin reads and restrict writes to authorised server operations. Never return private tokens, digests or raw database errors.

- `modules/discounts/storage/review.php` — `get_discount_review(PDO $pdo, string $purchaseReference): ?array` returns one fresh, authorised purchase snapshot. Include both `member_entry` and `asp_entry` with receipts, amounts, timestamps and review states. Use explicit `null` for an absent entry. Return `null` only for a confirmed missing or inaccessible purchase. Throw on infrastructure failure so the caller can report the service as unavailable and stop. Use a consistent read without retaining transaction locks for the screen. Use `determine_submission_status()`, `assess_discount_match()` and `missing_submission()` on that snapshot to derive progress, comparison and the missing party.
- `modules/discounts/storage/reminders.php` — `get_discount_reminder_schedule(PDO $pdo, string $purchaseId, string $recipientType): ?array` returns `reminder_id`, `purchase_id`, `recipient_type` (`member` or `ASP`), `reminder_status`, integer `reminder_count` and nullable Unix seconds `last_reminder_sent_at` and `next_reminder_at`. Null means confirmed absence.
- `list_discount_reminder_attempts(PDO $pdo, string $reminderId): array` returns rows with `attempt_number`, `attempt_status`, `attempted_at` and nullable `sent_at`.
- `reserve_discount_reminder(string $purchaseId, string $recipientType, string $eventKey): ?string` atomically claims `discount:<purchase_id>:<recipient_type>:<occurrence>`. Return a reservation ID or null when stale or already claimed.
- `record_discount_reminder_attempt(string $reservationId, string $outcome, int $attemptedAt, ?int $sentAt): bool` records confirmed `sent` or `failed` attempts and updates the schedule consistently. Only successful occurrences increase the reminder count. Reconcile uncertain outcomes before rearming. Member 5 rechecks eligibility and handles mail outside transactions.

## Schema boundary and acceptance

**Available in Git** — `team-d@7ff108c`, `database/schema.sql` lines 361–441, 660–695 and 698–744 contain purchases, role-specific entries, unique keys, optional invoice, reminder schedules and attempts, progress view and participant/financial triggers. The schema allows a purchase with one unknown party. The current join contract requires both. The shared authentication foundation is now present. No live database was inspected.

**Team G approval needed** — upgrade path, token grant and durable digest storage, lock order and collision mapping, card/service and offer evidence, reconciliation holds, Admin exceptions, eligibility sources, reminder reservations and uncertain delivery handling. Unique attempt numbers alone cannot prevent duplicate emails.

**Acceptance on an approved isolated database** — test both submission orders, separate role reads, simultaneous same-token and different-token requests, rollback, lost acknowledgement after commit, restart recovery, trigger and context readback, a competing Admin update and two workers claiming the same reminder. The isolated PHP tests cannot prove MySQL locking or email delivery.
