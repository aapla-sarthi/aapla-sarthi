# Team D · Member 6 discount workflow

This PHP 8.2+ library for 64-bit runtimes coordinates one purchase and up to two independent submissions. It has no production endpoint, shared login adapter, PDO implementation, Admin action, scheduler or mail sender. All adapters in `tests/integration/` are CLI fixtures.

**Current handoffs** · [Member 3 storage contract](MEMBER6_TO_MEMBER3_HANDOFF.md) · [Member 5 Admin and reminders](MEMBER6_TO_MEMBER5_HANDOFF.md). Get the workflow, validation library and tests together from [`team-d`](https://github.com/aapla-sarthi/aapla-sarthi/tree/team-d/modules/discounts). For a fresh checkout, run `git clone --branch team-d --single-branch https://github.com/aapla-sarthi/aapla-sarthi.git`. Live authentication, storage and delivery are still pending.

## Client decision and implementation review

**Approved purchase reference approach.** The Team D lead supplied the client's confirmation, recorded here on 14 December 2026. The client requires an automatically generated Unique Reference Number, both parties linked to one purchase, duplicate prevention and separate Member and ASP records for tracking and verification.

| Approved outcome | Existing Member 6 behaviour | Evidence still needed in the integrated system |
|---|---|---|
| Generate a unique number automatically | On `initiate`, the server generates `purchase_reference`. Neither participant chooses the number. | Member 3 must enforce uniqueness on insert and return success only after commit. |
| Link both entries to the same purchase | The authenticated second party selects that reference with `join`. The workflow checks both profiles and uses the same internal `purchase_id`. Either party can start. | Demonstrate discovery and joining on separate accounts and phones in both orders. |
| Avoid duplicates | An identical authorised retry gets `REPLAYED`. Changed details under the same token yield `RETRY_CONFLICT`. A second entry for the same purchase and role is refused. | Verify durable token recovery, unique constraints and competing writes with separate database connections. |
| Keep separate records | Each entry has its own `reference_id`, role, author, financial inputs and review status. A disagreement preserves both entries. | Verify the two stored rows, role-scoped histories and side-by-side Admin review. |

**Earlier confirmed requirements.** Both parties enter their details independently on their own phones. Never prefill the other party's financial values. The invoice is optional. Admin must see both entries and identify the missing party. Automatic email reminders must reach that party.

**Three identifiers serve different purposes.** Show `purchase_reference` as the shared purchase number. Use `purchase_id` internally to link both rows. Show `reference_id` as the receipt for one entry. Keep the retry token private. If the Member starts and the ASP joins, expect one purchase, one `member` row and one `ASP` row with different receipt references. Reverse the roles for ASP-first.

**Duplicate prevention has a boundary.** Two accepted `initiate` requests with different tokens create separate purchases. If both people start the same real sale separately, the library cannot infer that they meant the same sale. Offer a choice to join an authorised pending purchase before starting another. If unsure, use `clarify`. Never silently turn a failed join or lost response into a new purchase.

**Remaining decisions.** The shared reference approach is approved. The exact selection or sharing screen, identifier format, reconciliation process, comparison convention, retry lifetime, reminder timing and exceptional Admin policy remain open. The client did not specify a digits-only format. The current implementation uses alphanumeric references.

**Repository baseline.** [Team G PR #5](https://github.com/aapla-sarthi/aapla-sarthi/pull/5) merged at `e855609`. The `origin/main` snapshot at `15569bd` contains that foundation. The [discount schema](https://github.com/aapla-sarthi/aapla-sarthi/blob/15569bd45ed2eb0ec9d71652811f361138d85563/database/schema.sql#L361-L441) includes unique reference and token constraints plus one row per purchase and role. The integration baseline `team-d@41dd749` includes Member 2 and has the older schema and `SCHEMA_PENDING` login. Only the isolated workflow has been tested.

## Files and entry points

Load `member2_adapter.php` for purchase validation and submissions and `reminders.php` for reminder decisions. Use strict PHP callers. New functions and classes use `AaplaSarthi\Discounts` except the global status helpers.

| File | Main interface | Responsibility |
|---|---|---|
| `status.php` | `determine_submission_status(bool, bool): string`, `missing_submission(bool, bool): ?string`, `can_record_submission(string, string, string): bool` | Member flag first, ASP second. Only an empty slot can receive an initial pending entry. |
| `references.php` | `DiscountReferences(purchasePrefix, submissionPrefix, maxAttempts, historicalPurchasePrefixes, historicalSubmissionPrefixes)` | `purchase()`, `submission()`, `formToken()` and corresponding `accepts…` format checks |
| `matching.php` | `DiscountParticipant(int\|string $userId, string $role, int\|string $profileId)`, `discount_association(...)`, `assess_discount_match(...)`, `discount_canonical_amounts(...)` | Trusted participant identity, purchase membership, comparison and transport checks |
| `member2_adapter.php` | `Member2DiscountValidator(Closure $resolveFacts)` | Connects authenticated parties and verified purchase selection to Member 2 on the store transaction. |
| `submission.php` | `submit_discount(array $request, ?DiscountRequestBoundary $boundary = null, ?DiscountValidator $validator = null, ?DiscountStore $store = null, ?DiscountReferences $references = null): array` | Validate request, coordinate storage and return an acknowledgement or safe failure. Missing required adapters return `UNAVAILABLE`. |
| `reminders.php` | `evaluate_discount_reminder(array $purchase, ?array $schedule, int $now, int $initialDelay, int $maxReminders, ?int $repeatDelay = null): array` | Decide `eligible`, `reason`, `recipient_type` and `event_key` using supplied Unix seconds and delays in seconds. |

## Purchase selection and targeted review

Every request requires POST, a trusted actor, a valid `csrf_token` and a distinct, server-issued `form_token`. The action expresses an explicit selection. Never infer it when the form omits a reference.

| Action | Request and effect |
|---|---|
| `initiate` | The participant confirms a separate purchase. Omit `purchase_reference` or leave it blank. Create exactly one new purchase and the first entry. Other open purchases stay unchanged, even with identical details. |
| `join` | Select an existing `purchase_reference`. Lock that purchase and verify both resolved participants, the authenticated profile, role and available slot. Add exactly one independent entry. |
| `clarify` | Send only `action`, `csrf_token` and `form_token`. Return `CLARIFICATION_REQUIRED` to request a choice. No storage call, hold, merge, reminder or transaction is created. |

For `initiate` and `join`, send `bill_amount` and `discount_amount` plus `member_code` and `asp_code`, applicable `card_number` and `service_delivered` and optional `invoice_number`. Both invoice length checks below apply. Browser-supplied ownership, status and calculated fields are refused.

A reference locates a purchase. It gives no authority to submit. Never associate by participant pair, date, invoice or amount. Only an approved external review may flag specifically identified purchases. A trusted `reconciliation_required = true` blocks joining and reminders for that purchase. Other references stay available. Missing or malformed clearance stops processing without inventing a review decision. This library performs no merge or hold mutation. The selection UI, review authority, evidence, resolution and release process remain open.

## Authentication and references

Use [Team G's session](https://github.com/aapla-sarthi/aapla-sarthi/blob/e85560928f53a7ea3af55ed6c98c404dd0a4c4a3/config/auth.php#L93-L164) and shared `require_role()`, `current_user()` and `verify_csrf_token()`. Recheck account, linked profile and access for every request, including retries. Map account `users.id` through `members.user_id` or `service_providers.user_id`. Resolve profile IDs on the server. Authentication roles `member` and `asp` map to entry modes `member` and `ASP`.

Bind each private form token to account, active role, profile and session. Reject expired, unissued and cross-session tokens. Reuse the original form token on a legitimate retry, including after a lost response. A refreshed CSRF token is allowed. A new purchase needs a new token. Establish a recovery policy for lost responses after session expiry. Never log tokens, put them in URLs or return them with a receipt.

Public purchase and submission candidates use distinct prefixes (defaults `PUR` and `SUB`), a hyphen and 16 random bytes in hex. Each fits `VARCHAR(100)`. Private form tokens use 32 random bytes in 64 lowercase hex characters within `VARCHAR(128)`. The original default prefixes remain readable after rotation. List all previous custom prefixes in the corresponding history arrays. Never reuse a prefix across roles. Generation uses only current prefixes. Persisted uniqueness requires database constraints.

## Atomic submission and minimal retry recovery

1. Authenticate, check request shape and normalise text and decimals. The digest uses SHA-256 of the fixed-order JSON array in `DiscountWorkflow::submit`. It binds `discount-v1`, token, account, role, linked profile, intent, selected reference and normalised request details. Keep the digest format stable for existing grants.
2. Use one transaction and one PDO connection. Serialise the form token first, including when a receipt is absent. A matching previous digest returns `REPLAYED` without another write. Different content returns `RETRY_CONFLICT`. Recheck access before any replay.
3. Validate both participant identities, eligibility and amounts. Create a confirmed purchase or lock the selected purchase and both slots in a consistent order. If the caller's slot is occupied, re-read the latest committed receipt under the held token lock. A matching winner replays, a conflicting winner fails and an unrelated token is a duplicate.
4. Save the entry, context, acknowledgement and required audit/event records together. Read back canonical values after triggers, before commit. Reject any disagreement and roll back. Acknowledge success only after commit.
5. Signal `ReferenceCollision` or `SubmissionRace` only after confirmed rollback. Retry the full transaction with the same token, by default up to three attempts, configurable from one to five. An uncertain commit returns `UNAVAILABLE`. Recover through the same authorised request. Do not blindly resubmit with a new token.

**Minimum durable information** — A unique lookup by form token, trusted request digest and immutable purchase and submission references. The token grant and ownership must also be verifiable. `DiscountReceipt` contains only the digest and two references. There is no historical snapshot requirement. Team G and Member 3 must approve how these facts are persisted and retained. The merged discount tables provide unique tokens and references but do not specify durable digest storage.

**Public response** — Both `ACCEPTED` and `REPLAYED` include `success`, `code`, `purchase_reference` and `reference_id`. Only a fresh acceptance adds transient `submission_status`, `missing_party`, `comparison`, `association` and `verification_at_submission`. Read current progress, comparison and Admin state separately using a fresh authorised query. Never reconstruct old states from corrected data.

**Failures** — Return only `success = false`, a fixed `code` and safe `message`. Missing dependencies or internal failures return `UNAVAILABLE`. Request and access checks precede receipt lookup. For a new join, resolve participant ownership and targeted holds before examining existing slots. After validating both slots, check an occupied caller slot before the opposite side's review status, regardless of role. A duplicate yields `DUPLICATE_SUBMISSION`. A reviewed or unknown counterpart state blocks a new entry with `REVIEW_REQUIRED`. Missing or unauthorised purchase references receive the same `ASSOCIATION_UNRESOLVED` outcome.

## Financial and storage contracts

Comparison is provisionally limited to independently entered bill and discount. Check explicit association, both role-specific foreign keys and the review decision first. Results are `matched`, `mismatch` or `unresolved`. Equivalent representations such as `10`, `10.00` and `010.000` agree. Reject binary floats, excess nonzero precision, over-capacity values, nonpositive bills and discounts outside zero through bill. Keep discrepancies down to one paisa.

Member 2 owns payable and percentage calculations. Team G's [insert and update triggers](https://github.com/aapla-sarthi/aapla-sarthi/blob/e85560928f53a7ea3af55ed6c98c404dd0a4c4a3/database/schema.sql#L698-L744) recalculate both. Member 3 must return the actual persisted amounts inside the transaction. Simply echoing inputs defeats this check. The workflow requires exact agreement on all four amounts before acceptance. It does not implement a second discount calculator.

Normalise external values in adapters. The following describe PHP data contracts and imply no SQL changes.

| Value | Required mapping |
|---|---|
| Account, purchase and participant IDs | Positive integers or canonical unsigned decimal strings through `18446744073709551615`. Keep large IDs as strings. No leading zeros, floats or signs. Both participants must be resolved for ordinary purchases. Incomplete historical rows need an approved identity resolution process. |
| Locked snapshot | `purchase_id`, `purchase_reference`, `member_id`, `asp_id`, Boolean `reconciliation_required`, explicit `member_entry` and `asp_entry` arrays or null. Never infer an empty slot from a missing key or a cleared hold from a missing decision. |
| Entry | Purchase ID, role, only the submitting profile ID, opposite ID explicitly null, review status and canonical amounts. Keep the authenticated account ID separate as `entered_by`. |
| Money | Canonical decimal strings with two fractional digits. `bill_amount`, `discount_amount` and `payable_amount` fit `DECIMAL(12,2)`. `discount_percent` fits `DECIMAL(7,2)`. |
| Card and service | Optional trimmed UTF-8 strings or explicit null. A supplied meaningful value must survive validation and storage readback exactly. Empty optional controls map to null. Member 2 determines applicability, H/G eligibility and any mandatory inputs. The adapter also returns `card_id`, `card_type`, `package_id`, `category_id` and `offer_id` as strings. All must survive storage readback. The durable representation requires approval. |
| Reminder times and counts | Normalise database dates to integer Unix seconds in a consistent timezone. Counters are unsigned integers. Preserve explicit null timestamps. Numeric strings and integer review flags require conversion in the adapter. |

## Review and missing-submission reminders

Progress is `neither_submitted`, `asp_pending`, `member_pending` or `both_submitted`. The missing role is `ASP`, `member` or null. An accepted entry starts `pending`. Agreement never verifies a purchase.

**Admin blocker** — [The merged Admin action](https://github.com/aapla-sarthi/aapla-sarthi/blob/e85560928f53a7ea3af55ed6c98c404dd0a4c4a3/modules/admin/discounts.php#L29-L45) can verify a one-sided purchase. This blocks the outstanding entry and suppresses reminders here. The proposed policy defers ordinary verification until both submit, routes mismatches to Admin and requires explicit exceptional rules for one-sided review. Agree correction, reopening, audit and shared purchase locking with Member 5 and Team G. No Admin policy is enforced externally by this library.

Only one pending side with a known missing participant and trusted clearance can qualify for reminders. Supply the entry's `created_at` and explicit initial delay, limit and any repeat delay. Null schedule means confirmed absence. A pending schedule with zero count and both timestamps explicitly null uses the same initial delay. A scheduled next time may defer delivery. Repeats require a rearmed pending row, valid last and next times and a positive repeat interval. Count successful occurrences separately from delivery attempts. Suppress completed, held, reviewed, malformed, exhausted and inactive states.

Member 5 must reserve the purchase/recipient/occurrence key atomically, reread current state before dispatch, suppress stale events and reconcile uncertain deliveries before another send. A decision or event key cannot guarantee delivery. Never send mail inside the transaction. Keep organisation notifications separate from missing-party reminders.

## Integration contracts for Members 1–5

These are handoff agreements for work in progress. **Existing** identifies PHP already in Member 6's library. **Interface** means the signature exists and a teammate must supply a real implementation. **Proposed** names are discussion aids only. No teammate endpoint or file name is assumed. A leading `?` means the value can be null.

### Member 1 · Entry forms and purchase selection

**Existing server call** — `submit_discount(array $request, ?DiscountRequestBoundary $boundary = null, ?DiscountValidator $validator = null, ?DiscountStore $store = null, ?DiscountReferences $references = null): array`. The server supplies the adapters. The browser sends only the form fields.

- **Input** — Send `action`, `csrf_token` and `form_token`. For a new entry or join, include `bill_amount` and `discount_amount`, both `member_code` and `asp_code`, applicable `card_number` and `service_delivered` and optional `invoice_number`. Only `join` requires `purchase_reference`. Follow the [action table](#purchase-selection-and-targeted-review).
- **Output** — Show the shared number and the caller's own receipt on `ACCEPTED` or `REPLAYED`. Refresh current status after a replay. For `CLARIFICATION_REQUIRED` or `ASSOCIATION_UNRESOLVED`, ask the user to select the purchase. For `DUPLICATE_SUBMISSION`, show the existing entry through authorised history. Never silently issue another token after an uncertain response.
- **Selection dependency** — A proposed read `list_pending_purchases(DiscountParticipant $actor): array` would return only the actor's joinable purchases with `purchase_reference`, safe counterpart label and `created_at`. Agree the selector with Members 3 and 6 and Team G. Keep the first party's amounts hidden. The server must check ownership again when joining.

### Member 2 · Eligibility and calculations

**Implemented and tested in isolation.** `Member2DiscountValidator` implements `DiscountValidator::validate(DiscountParticipant $actor, array $details): ?array`. It calls [Member 2's real validation library](../validation/purchase_validation.php) using the [purchase handoff](../validation/MEMBER2_PURCHASE_HANDOFF.md). Load shared authentication and `member2_adapter.php` in a trusted server controller. The latter includes `submission.php`. Create `new Member2DiscountValidator($resolveFacts)` and inject it plus the request boundary and a `DiscountTransactionStore` into `submit_discount`. No live endpoint or database adapter is installed.

1. The form sends `action` and, for a join, the exact `purchase_reference`. It must currently provide both codes, independent bill and discount, optional invoice and applicable card and service. Keep server-owned mode, callbacks, PDO and IDs out of the request. The workflow resolves `clarify` without starting a transaction.
2. After locking the token and checking replay, the workflow adds the already checked action/reference, `pdo` and a lazy `resolve_purchase` closure to validation details. These server dependencies stay outside the request digest. The adapter translates `initiate` to `new` and `join` to `existing`. The same PDO must be in an active transaction throughout. Member 2 checks shared session, account, active role, profiles and codes. The adapter checks user, mode and linked profile against the trusted actor.
3. Provide a trusted `Closure(PDO $pdo, array $verified, string $serverDate, array $requested): array|false|null`. The fourth argument holds trimmed `card_number` and `service_delivered` or explicit nulls. Return independently retrieved `membership`, `partner` and `offer` facts from the Member 2 contract plus `verified_context` with both exact validated fields. Bind the card, package, category and applicable service to the same verified profiles. Never echo input as evidence. Return false for a confirmed refusal and null if evidence is unavailable. Do not acquire another connection or commit inside the resolver.
4. Only a validated join requests the purchase. The closure returns its four identifiers and retains the full locked snapshot for the workflow. The workflow checks both slots, authorisation, review and duplicate state before saving. Each retry obtains a fresh snapshot. A new purchase needs no lookup.
5. Success returns verified participant IDs, four canonical money strings, both context fields and five service metadata fields. Member 3 must read back every supplied field. The adapter throws controlled `SubmissionRejected` codes for failures. Member 2 authorisation errors map to `FORBIDDEN`, reference errors to `ASSOCIATION_UNRESOLVED` and known invalid inputs or policy refusals to `INVALID_INPUT`. Missing evidence, inconsistent context, malformed responses and unexpected callback failures map to `UNAVAILABLE`. Member 2 collapses some lookup failures into broad categories. Never infer a retryable race from that response.

#### Provisional policies requiring decisions

| Question | Current isolated behaviour and decision owner |
|---|---|
| Out-of-offer reports | Member 2 rejects before matching. A sole pending entry can still qualify for reminders. Ask the client whether to preserve a dispute instead. Never manufacture agreement. |
| Expiry before the second report | Each call uses current SQL time and Member 2's Asia/Kolkata server date. Explicit expiry is required in the facts. Confirm historic eligibility, offer versions and clock alignment with Teams B, C and G. |
| H/G card selection | The server resolver must identify the exact health or gold card. No first-card fallback or inferred package. Team B must confirm ambiguous selections. |
| Service eligibility and storage | Teams B and C determine applicable services and offer conditions. Team G must approve storage of the exact verified context. Fail closed if missing. |
| Approved or active membership | Member 2 currently requires active membership even where login permits approved profiles. Confirm with Teams B and G. |
| Unicode invoice | Optional, trimmed, blank becomes null. Member 6 checks 100 characters and Member 2 enforces 100 bytes and control restrictions. No truncation. Agree on one limit with Member 1 and Team G. |

Keep policy changes in the resolver or the agreed Member 2 policy layer. Percentage bounds and half-up rounding are the current implementation. Offline eligibility, mobile/photo checks and non-percentage offers remain outside the tested contract.

### Member 3 · Transactional storage

**Interface** — Implement `DiscountTransactionStore`, extending `DiscountStore`, on one shared PDO connection. See the [standalone contract](MEMBER6_TO_MEMBER3_HANDOFF.md). Use prepared statements and the [storage mappings](#financial-and-storage-contracts).

| Required method | Inputs and expected result |
|---|---|
| `atomic(callable $operation): array` | Run the operation as one transaction. Return its result after commit. Roll back on failure. |
| `transactionPdo(): \PDO` | Return the same active transaction connection. Never create a second connection. |
| `lockReceipt(string $formToken): ?DiscountReceipt` | Serialise attempts for this token, including the first. Return the latest receipt or null. A receipt holds `requestDigest`, `purchaseReference` and `submissionReference`. |
| `createPurchase(string $reference, string $memberId, string $aspId): string` | Insert the server-generated number and both verified IDs. Return the new purchase ID as a string. Leave other purchases untouched. |
| `lockPurchase(string $reference): ?array` | Lock the selected purchase and both slots. Return the locked snapshot described above, or null if missing. |
| `saveSubmission(array $entry, array $context, DiscountReceipt $receipt): array\|false` | Save the row, context and receipt together. Return the four financial fields read back after triggers plus all supplied context fields, including the five metadata strings and explicit nulls. Return false or throw on failure. |

The entry contains `purchase_id`, `reference_id`, `form_token`, `invoice_number`, `entry_mode`, `entered_by`, `member_id`, `asp_id`, `status` and the four financial fields. Only the submitting profile ID is populated in the entry. Both IDs belong on the purchase. Persist at most one entry per `(purchase_id, entry_mode)`. Never expose the token or digest to history or Admin screens.

### Member 4 · History and reporting

**Proposed read** — `list_discount_history(DiscountParticipant $actor, int $limit, int $offset): array`. Agree the name and paging rules with Member 3.

- **Input** — The current trusted participant and paging controls. Scope reads to that participant's profile.
- **Output** — One item per purchase with `purchase_reference`, the caller's `reference_id`, `entry_mode`, `created_at`, own financial fields and current `submission_status`, `missing_party`, `comparison` and review status. Use explicit nulls when the caller has yet to submit. Exclude the other party's private inputs.
- **Totals** — Read fresh records. Count each verified purchase once. [Team G's Admin guidance](https://github.com/aapla-sarthi/aapla-sarthi/blob/15569bd45ed2eb0ec9d71652811f361138d85563/modules/admin/README.md#L47) prefers the ASP entry when both exist. Agree how to display exceptions and unresolved discrepancies.

### Member 5 · Admin review and reminders

**Proposed Admin read** — Member 3's `get_discount_review(string $purchaseReference): ?array` should return one fresh, authorised purchase snapshot after Team G's Admin access check. Include both `member_entry` and `asp_entry` with their receipt references, amounts, timestamps and review states. Use explicit `null` for an absent entry. Return `null` only for a confirmed missing or inaccessible purchase. Throw on infrastructure failure so the caller can report the service as unavailable and stop.

Use `determine_submission_status()`, `assess_discount_match()` and `missing_submission()` on that snapshot to derive progress, comparison and the missing party. Keep corrections and verification under one agreed Admin owner.

**Existing reminder decision** — `evaluate_discount_reminder(array $purchase, ?array $schedule, int $now, int $initialDelay, int $maxReminders, ?int $repeatDelay = null): array`.

- **Input** — Use the current purchase snapshot with entry `created_at`. Supply null for a confirmed absent schedule. Otherwise supply `purchase_id`, `recipient_type`, `reminder_status`, `reminder_count`, `last_reminder_sent_at` and `next_reminder_at`. Use approved policy values and Unix seconds.
- **Output** — `eligible`, `reason`, `recipient_type` and `event_key`. If eligible, reserve the event, recheck the purchase, resolve the missing party's address securely and record delivery attempts. Member 5 owns scheduling and delivery with Team G. The helper sends no email.

## Questions for Team G

1. **Identity and tokens** — Who provides the server-side account-to-profile lookup, access recheck, form-token issuance, expiry and recovery after a session change? The existing `DiscountRequestBoundary` needs `isPost(): bool`, `currentParticipant(): ?DiscountParticipant`, `verifyCsrf(string $csrfToken): bool` and `acceptsFormToken(DiscountParticipant $actor, string $formToken): bool`.
2. **Shared purchase lookup** — Which authenticated screen or lookup supplies the pending reference to the other party? Which fields may it reveal? Are the current prefixes, length and display format acceptable?
3. **Reliable retries** — Where will the digest and token ownership be retained? How will Member 3 serialise a first request, recover a concurrent winner and distinguish a confirmed rollback from an uncertain commit?
4. **Targeted review** — Where will holds and their audit history live? Who can link or resolve separately initiated records for one sale, release a hold or resolve a missing profile?
5. **Card and service** — Where will the selected H/G card and service be preserved per entry? Which inputs must Members 1 and 2 require with Teams B and C?
6. **Admin and reporting** — Can Admin verify a one-sided purchase? Agree on late entries, correction, reopening, mismatches, comparison fields, reporting totals and a shared lock order. Escalate exceptions that change client behaviour for business approval.
7. **Reminders** — Which component reserves each occurrence, handles uncertain delivery and records retries? Confirm the business-approved schedule, limits and mail configuration with Member 5.
8. **Environment** — Which upgrade or fresh isolated database, scoped permissions and test accounts are approved for integration?

## Future synchronisation plan and verification

1. Preserve every untracked Member 6 file outside the checkout with verified hashes before any authorised branch update. Check new remote paths, all local changes and teammate ownership. Do not overwrite the four existing Team D pages.
2. After separate approval, refresh remote information and compare `team-d` with `origin/team-d` and `main`. Fast-forward the team branch only if safe. Coordinate the README's `git pull origin main` step with the lead after inspecting divergence and any required merge. Stop on collisions and protect both teams' changes.
3. Verify the integrated schema, triggers, status view, login and adapters. `CREATE TABLE IF NOT EXISTS` does not upgrade older tables. Obtain Team G's approved upgrade or a fresh isolated database with schema then approved seed. Keep the existing MySQL80 instance untouched.
4. Use a scoped development account with required reads and approved transaction, context and audit writes. Keep migration rights separate. Test with distinct Member and ASP accounts, authorised Admin and separate database connections. Verify locks, retries after restart, rollback, concurrent updates, both mobile submission orders, overlapping purchases and a controlled mail sink.

Run the isolated CLI suites from the repository root using 64-bit PHP 8.2+ with PDO available. Use a separate PHP process per Member 2 script to isolate global test functions.

```powershell
php -n modules/discounts/tests/integration/run.php
if ($LASTEXITCODE) { throw 'Member 6 tests failed' }
foreach ($case in 'validation','eligibility','submission_eligibility','wrapper','purchase_validation') {
    php -n "modules/discounts/tests/member2_${case}_test.php"
    if ($LASTEXITCODE) { throw "Member 2 failure in $case" }
}
```

The sprint run passed 175 unit, 411 isolated workflow, 196 adapter and 181 standalone Member 2 assertions (963 total). [Adapter tests](../tests/integration/member2_bridge.php) exercise the real validator in both directions, including A01–A27 where feasible. A07 and A26 describe current refusal behaviour only. A22–A24 simulate competing attempts, rollback, a new hold and trigger drift. A25 tests malformed envelopes directly at the response mapper. Auth, PDO, trusted facts and persistence are CLI doubles. Expected exception tests emit class-only diagnostics.

The runner exits nonzero on failure. Regression expectations changed deliberately. Overlapping starts remain independent, a replay returns immutable identifiers only, cross-actor grants fail at authentication, and calculated discrepancies fail the storage check separately from comparison. In-memory doubles simulate races and trigger readback using independent fixtures. Real SQL, browser, mobile, session and email behaviour require the separate integration stage.
