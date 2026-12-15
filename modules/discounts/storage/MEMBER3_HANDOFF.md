# Member 3 · Discount database storage

The PDO adapter implements Member 6's transaction contract. One purchase has a shared purchase reference and up to two independent submissions. The Member and ASP retain their own receipt, optional invoice, financial values and verification status.

The SQL targets Team G's [shared schema on main](https://github.com/aapla-sarthi/aapla-sarthi/blob/15569bd45ed2eb0ec9d71652811f361138d85563/database/schema.sql#L361-L441). The current team-d baseline still has the older discount table. The approved schema upgrade and the evidence implementation below are required before wiring a live write endpoint.

## Member 6 integration

From a controller in the discounts module, load Team G's authentication and compose the submission workflow with the approved dependencies.

~~~php
use AaplaSarthi\Discounts as D;

require_once __DIR__ . '/storage/transaction_store.php';
require_once __DIR__ . '/workflow/member2_adapter.php';

$store = new D\PdoDiscountTransactionStore($pdo, $evidence);
$validator = new D\Member2DiscountValidator($resolveFacts);
$result = D\submit_discount($request, $boundary, $validator, $store);
~~~

Use the shared application PDO on the write server in exception mode, with a nonpersistent connection and no outer transaction. The request boundary authorises the account, profile, CSRF token and form-token grant. Member 2's resolver checks authoritative card, package, category and offer facts using the same PDO as the submission. See the [Member 6 storage contract](../workflow/MEMBER6_TO_MEMBER3_HANDOFF.md) and the [Member 2 validation contract](../validation/MEMBER2_PURCHASE_HANDOFF.md).

| Method | Input and result |
| --- | --- |
| `atomic(callable $operation): array` | Runs one zero-argument workflow operation and returns its result after commit and lock release. |
| `transactionPdo(): PDO` | Returns the active transaction PDO for Member 2. Throws outside that transaction. |
| `lockReceipt(string $formToken): ?DiscountReceipt` | Serialises retries for the token and returns the immutable digest and original purchase and submission references. Null means confirmed absence. |
| `createPurchase(string $reference, string $memberId, string $aspId): string` | Stores the generated reference and both verified profile IDs. Returns the internal purchase ID as a decimal string. |
| `lockPurchase(string $reference): ?array` | Locks the selected purchase and reads both role slots. The snapshot includes the internal ID, exact reference, two profile IDs, a trusted Boolean hold and each entry or null. |
| `saveSubmission(array $entry, array $context, DiscountReceipt $receipt): array\|false` | Inserts a pending row for one role, saves its evidence, then returns the four persisted decimal amounts and the persisted context. Throws on write or readback failure. |

The submission stores only the submitting profile on its own row. The purchase holds both profile IDs. The invoice is nullable. Money stays in two-decimal strings and unsigned database IDs stay in decimal strings. SQL lookups cast numeric ID parameters to `UNSIGNED` to preserve exact comparisons for large IDs. [MySQL type conversion](https://dev.mysql.com/doc/refman/8.0/en/type-conversion.html)

The write sequence acquires a server-local named lock derived from the private form token, with a five-second wait limit. It then locks the purchase row before reading its submission slots. Keep every cooperating writer on the same write server. The purchase lock covers appends into empty slots and the schema's unique keys protect the reference, token and role slot. The transaction uses `READ COMMITTED` so receipt rereads see the latest commit. `GET_LOCK()` survives commit and rollback, so the adapter releases it explicitly after transaction end. [MySQL named locks](https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html), [MySQL consistent reads](https://dev.mysql.com/doc/refman/8.4/en/innodb-consistent-read.html), [MariaDB named locks](https://mariadb.com/docs/server/reference/sql-functions/secondary-functions/miscellaneous-functions/get_lock)

Confirmed reference or slot conflicts can restart after rollback. If a commit or lock release is uncertain, report `UNAVAILABLE`, discard that connection, and recover with the original authorised token. The PDO adapter checks financial values after database triggers and verifies the saved acknowledgement and context before commit.

## Read interfaces for Members 1, 4 and 5

| File and function | Input and result |
| --- | --- |
| [review.php](review.php) · `list_pending_discount_purchases(PDO $pdo, DiscountParticipant $actor, int $limit = 25, int $offset = 0): array` | Takes the authenticated participant and paging controls. Returns `purchase_reference` and Unix `created_at` for purchases where the caller's slot is empty and the other slot is pending. Treat these as choices for a join request. The write path revalidates clearance and eligibility. |
| [review.php](review.php) · `get_discount_review(PDO $pdo, string $purchaseReference): ?array` | Uses Team G's Admin role check and reads both entries in one statement. Includes each entry's public receipt, invoice, amounts and review state. An absent slot is null. Use the entry status for verification and Member 6's helpers for progress. The shared tables leave hold evidence undefined, so this read reports `reconciliation_required` as null. Reminder dispatch needs a fresh snapshot with confirmed clearance. |
| [history.php](history.php) · `list_discount_history(PDO $pdo, DiscountParticipant $actor, int $limit = 25, int $offset = 0, array $filters = []): array` | Takes the trusted session participant and rechecks account-to-profile ownership in SQL. Each item includes the purchase reference and creation time, submission progress, missing party, and the caller's role, receipt, amounts, timestamps and verification status. The caller's receipt, amounts, timestamps and verification status are null until they submit. Comparison stays `unresolved` until reconciliation clearance is available. |
| [history.php](history.php) · `list_admin_discount_purchases(PDO $pdo, int $limit = 25, int $offset = 0, array $filters = []): array` | Uses Team G's Admin role check. Each item includes the purchase ID, reference, participant IDs, creation time, progress, missing party, and separate `member_entry` and `asp_entry` summaries. A missing entry is null. Each summary contains the receipt reference, amounts, timestamps and verification status. Use `get_discount_review()` for full details such as the invoice. |
| [reminders.php](reminders.php) · `get_discount_reminder_schedule(PDO $pdo, string $purchaseId, string $recipientType): ?array` | Pass an internal purchase ID and `member` or `ASP`. Returns the reminder ID, purchase ID, recipient role, status, count and nullable Unix `last_reminder_sent_at` and `next_reminder_at`. Null means confirmed absence. |
| [reminders.php](reminders.php) · `list_discount_reminder_attempts(PDO $pdo, string $reminderId): array` | Returns `attempt_number`, `attempt_status`, `attempted_at` and nullable `sent_at` in attempt order. The caller supplies authorised Admin or worker access for both reminder queries. |

Both `history.php` readers return `items` and `has_more`. Pages are ordered by purchase creation time and purchase ID, newest first. Limit is 1 to 100. Offset counts purchases. Each result item represents one purchase, even when both roles submitted.

- `purchase_reference` matches the exact shared reference. `from_date` and `to_date` accept inclusive `YYYY-MM-DD` dates on `discount_purchases.created_at` in the database session time zone.
- `submission_status` accepts `neither_submitted`, `member_pending`, `asp_pending` or `both_submitted`. `verification_status` accepts `pending`, `verified` or `rejected`. History filters verification by the caller's entry. The Admin list includes a purchase when either entry has that status.
- The Admin list accepts `member_id` and `asp_id` as additional exact filters. The participant history uses the authenticated profile. Both readers return `purchase_created_at` and convert entry `created_at` and `verified_at` to Unix seconds.

Handle read exceptions as unavailable. Keep retry tokens and digests private. Read and write reminder times using the same database session time zone. History totals should group by purchase ID so that two submissions count as a single purchase.

## Team G decisions before live integration

- Implement [DiscountStorageEvidence](transaction_store.php) on the same PDO transaction. `readReceipt()` reads the immutable digest and references by private token. `persistSubmission()` saves that receipt, the validated context and any approved audit or event rows. `readContext()` reads back the exact saved values keyed by submission ID. `reconciliationRequired()` returns a trusted Boolean by purchase ID and throws if clearance is unavailable.
- Agree the authoritative storage for `card_number`, `service_delivered`, `card_id`, `card_type`, `package_id`, `category_id` and `offer_id`. Context readback preserves explicit nulls. Confirm the form-token grant and recovery rules with Member 6.
- Agree the lock order with Admin corrections, hold changes and reminder workers. A hold writer must lock the purchase before changing its clearance. Durable reminder reservation and delivery-attempt writes still need an approved way to claim an occurrence and represent uncertain delivery.
- Confirm the upgrade to the shared schema and the eligibility facts provider with the relevant teams. Run live tests with approved accounts on the project database, including Member-first and ASP-first submission, competing tokens and slots, replay after a lost response, and an Admin write during a join.

## Local verification

Run from the checkout root using XAMPP PHP.

~~~powershell
& 'C:\xampp\php\php.exe' -n modules/discounts/tests/member3_storage_test.php
& 'C:\xampp\php\php.exe' -n modules/discounts/tests/integration/run.php
~~~

The Member 3 suite uses CLI PDO and evidence doubles. It checks both submission orders, the real Member 2 and Member 6 PHP integration, exact readback, role scoping, same-token replay, duplicate and rollback handling, and a lost commit acknowledgement. Live MySQL or MariaDB locking and triggers remain to be verified against the approved project database.
