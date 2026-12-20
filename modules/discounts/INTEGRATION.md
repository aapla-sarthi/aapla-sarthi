# Team D discount integration and verification

Staged merge baseline `main:a5fcb6b` and `team-d:c657f4c` · PHP 8.2+, 64-bit

**Integration status** — The Team D participant entry is `entry.php`. The Admin dashboard is `dashboard.php`. The shared `index.php` portal remains available while the owners review the legacy route cutover. The production submission, Admin write and notification factories remain closed.

## Staged merge and release boundary

- This is an additive code merge. Keep shared navigation, authentication, application configuration and the installed database unchanged. The Member cards and ASP dashboards still link to the shared `modules/discounts/index.php`. Existing Admin navigation still opens `modules/admin/discounts.php`. Team D's separate pages use the existing shared sessions and role guards. Do not switch the shared menu links as part of this stage.
- Team D participant writes and form grants require a per-login identity and approved eligibility and storage providers. Team D Admin actions require the approved write and storage providers. The notification worker is CLI-only and remains disabled. Keep these gates closed and leave the worker unscheduled until the activation requirements below are met.
- Role-scoped history, Admin review and report search use the currently installed shared tables and views. Participant history shows each user's own submission amounts. The staged pages withhold financial totals and CSV financial export until reconciliation decisions are available for the relevant verified records. An unavailable read produces an error or unresolved state. Apply no Team D migration when staging the code. Team G restored the full schema in PR #38 and owns its existing-installation login tracking migration.
- The shared participant handler `modules/discounts/process_submission.php`, central Admin discount page and Vendor offline sync still operate under the deployed legacy rules. The staged merge preserves those routes and does not use them to submit a Team D form. Coordinate a single cutover with their owners before activation so every writer observes the approved identity, eligibility, evidence and audit rules.

MySQL verification of the draft schema showed that `storage/pdo_evidence.php` can persist the digest, original submission, context and notification event in one transaction. Its Admin adapter uses the shared audit table and preserves the original entry through correction. Connection to the public workflow requires reviewed migrations, approved reconciliation and eligibility providers, and the shared login instance.

Admin reports apply search, date and status across all pages in one read-only snapshot. Both roles' financial amounts and their recorded verifier and verification time must agree for the purchase to contribute once. Known holds are excluded. Grouping and CSV export apply to the current page. Participant history still needs the approved hold feed.

The applicant must have entered their own role slot through the linked account. The pending selector hides proxy-authored slots. A manual join and a new Admin verification also refuse them, and Team D excludes them from verified financial totals and reminder eligibility. Keep the original records available to Admin review. Team G and the owning modules must still approve the legacy route cutover and decide how to reconcile historical records with missing or reassigned account links.

## What each teammate can use

| Owner | Integrated code | Next dependency |
|---|---|---|
| Member 1 | The entry form, calculator and styling are integrated with authenticated purchase selection, secure grants and the existing receipt page. | Verify with real Member and ASP accounts after approval. |
| Member 2 | The original validation library and Member 6 adapter run on the store transaction. The resolver cross-checks the selected H/G card and ASP. | Authoritative package, service and approved offer evidence. Confirm the refusal policy. |
| Member 3 | PDO purchase and role writes, locks, pending selector, review, histories and reminder reads. A separate PDO implementation handles evidence, original values and event capture. | Review the proposed migration, upgrade existing data safely and verify the enabled workflow under contention. |
| Member 4 | Role-scoped history, search, filters, pagination, own receipt and verified-only totals. | Connect the approved reconciliation hold source when Team G provides it. |
| Member 5 | Original Admin pages, comparison, discrepancy and notification views, plus the authenticated Admin action, reminder worker and organisation submission notice integration. | Supply shared audit/effective-correction and notification storage, recipient sources and approved policy. Verify in a live test environment. |
| Member 6 | Request boundary, session grants, participant resolution, form and controller integration, Admin read model and isolated integration tests. | Connect approved providers and coordinate live verification. |

All workflow examples use `AaplaSarthi\Discounts`. The progress and missing-party helpers are global. See [workflow details](workflow/README.md), [storage handoff](workflow/MEMBER6_TO_MEMBER3_HANDOFF.md) and [Admin handoff](workflow/MEMBER6_TO_MEMBER5_HANDOFF.md).

## Entry screen contract

1. On a GET, load Team G's `config/auth.php`, require the `member` or `asp` role, use private no-store responses and load `workflow/entry_controller.php`. Obtain the shared PDO and `DiscountFormTokens::current()`. Call `discount_entry_form($pdo, $tokens, $offset)` with a non-negative integer offset.
2. The result contains `role`, `pending`, `has_more`, `offset`, `ready`, `csrf_token` and a null `form_token`. The entry form displays 25 candidates per page. Internally `list_pending_discount_purchases($pdo, $actor, 26, $offset)` reads one extra row. Each candidate exposes only `purchase_reference` and Unix `created_at`. A lookup failure produces an unavailable state.
3. A page load, refresh or pagination allocates zero grants. After the user chooses an action and submits a valid form, send a same-origin POST to `entry_process.php` with only `action=issue_form_token` and `csrf_token`. HTTP 200 returns `FORM_READY` and `form_token`. HTTP 429 returns `FORM_LIMIT` and guidance to use an existing form or wait for expiry. HTTP 503 means the grant is unavailable. Keep the grant inside the current form and reuse it if the user edits the draft during issuance.
4. POST to `entry_process.php` with `csrf_token`, `form_token` and exactly one `action`. Use only the following fields.

| Action | Contract |
|---|---|
| `initiate` | No selected reference. Send both codes, independent amounts and applicable context. Generates a shared purchase reference and separate receipt. |
| `join` | Add the exact `purchase_reference` selected from candidates. Recheck both identities, role slot, review, eligibility and holds inside the transaction. |
| `clarify` | Send just the three common fields. Disable other named controls or use a separate form. No purchase mutation, automatic matching or hold. The result invites a deliberate selection. |
| Recover an uncertain request | The result page sends only `resume` and fresh `csrf_token`. The session supplies the original normalised request and grant. No editable financial fields. |

The two write actions accept `member_code`, `asp_code`, `bill_amount`, `discount_amount`, optional `invoice_number`, `card_number` and `service_delivered` as applicable. Monetary values are decimal text. Use independent inputs in both orders. No posted role, profile ID, account ID, status, payable, percentage, eligibility facts or callbacks. The current transport permits nullable card and service context. Business owners must confirm required fields and the exact source of service evidence.

The technical caps are 32,768 bytes for a declared HTTP request body, 8,192 bytes for decoded keys and values, 4,096 bytes per value, 64 bytes per key and 16 fields. Oversized input is rejected without truncation. Saved recovery uses the same decoded budget and a maximum of one record per live grant. Business field lengths still need approval.

The controller uses Team G authentication and CSRF, rechecks the active account and role and requires one profile. Main now sets `auth_user.login_instance_id` to a new `bin2hex(random_bytes(32))` value when it establishes each login, checks the corresponding record when available and revokes the current instance at logout. Team D binds its grants to that server-side identity. A missing or malformed identifier keeps writes unavailable. Each login permits up to 64 live grants with expiry from the shared session lifetime. Before activation, confirm deployment of Team G’s migration and the expected re-authentication and revocation behaviour on that deployment.

The result uses a 303 redirect to `entry_result.php` with an opaque, session-bound handle. Confirmed pre-write failures and rollbacks create no new recovery link. An uncertain commit or unconfirmed rollback retains the original normalised request. A subsequent failed receipt lookup keeps that state. Confirmed receipt absence under the token lock followed by a definite rejection or rollback clears obsolete recovery. Success and receipt replay also clear it. Recovery after loss of the authenticated session still requires an approved process.

| Outcome | Public behaviour |
|---|---|
| ACCEPTED, REPLAYED | Display the shared reference and the caller's receipt. Replays recover the original immutable acknowledgement. |
| RETRY_CONFLICT, DUPLICATE_SUBMISSION | Prevent overwrite. Check history before taking further action. |
| INVALID_REQUEST, INVALID_INPUT, FORBIDDEN | Reject invalid shape, validation or authorisation. Method, role or CSRF checks may reject before a redirect. |
| CLARIFICATION_REQUIRED, ASSOCIATION_UNRESOLVED | Ask for purchase selection without disclosing another party's data. |
| RECONCILIATION_REQUIRED, REVIEW_REQUIRED | Require authorised review. Never clear a hold from the form. |
| UNAVAILABLE | Show a fixed message. Offer an explicit same-request retry only with valid in-session recovery. Unavailable authentication or session infrastructure may return HTTP 503 before a redirect. |

## Data and decision boundaries

`approved_discount_dependencies()` in `workflow/eligibility_resolver.php` intentionally supplies no write providers. Both are required. Only trusted server configuration may supply them. Never import the test fixtures into this function.

- The eligibility closure receives the same transactional PDO, validated participant data, Member 2 business date and requested card and service. It returns verified facts, false for confirmed refusal, or null for insufficient evidence. Supply `membership` with member ID, lookup code, card ID and type, payment and validity, package and allowed categories, `partner` with ASP ID, category, authorisation and activity, `offer` with ID, partner, category, type, approval, satisfied conditions and applicable percentage bounds, plus independently checked `verified_context` for card number and service. See `Member2DiscountValidator::hasEvidence` for accepted keys. Never infer a package from the H/G prefix or parse an advertised discount as an approved offer.
- `TrustedDiscountEligibility` checks the selected card's member, payment, successful registration, dates, type and H/health or G/gold prefix against shared rows. It checks the ASP's code and activation. This check alone cannot supply a missing business offer.
- Member 3's `PdoDiscountTransactionStore` implements `atomic`, `lockReceipt`, `createPurchase`, `lockPurchase`, `saveSubmission` and `transactionPdo`. It requires a nonpersistent MySQL PDO in exception mode. Use one connection with READ COMMITTED for writes. Verify named token locks, parent row locks, unique constraints, rollback, readback and uncertain commits on the actual approved engine.
- `DiscountStorageEvidence` requires `readReceipt`, `persistSubmission`, `readContext` and `reconciliationRequired`. Persist immutable digest, original receipt association and validated context in the submission transaction. A missing receipt and a failed lookup have different meanings. Preserve explicit nulls. Require authoritative clearance or hold. No guessed clearance, session-only receipt substitute or unapproved schema.
- `History\loadHistory` retains Member 4's scoped query because it also computes filtered totals and pagination. It shares profile scope with the request boundary. History displays only the caller's own financial fields. `list_discount_history` remains a smaller paginated storage reader. Missing entries are null.
- Admin pages require GET and active Admin membership. The dashboard counts submissions and reads recent purchases in one snapshot. Other screens page by 25 purchases and offer exact reference search and page-scoped filters. A financial difference can coexist with unresolved clearance. An absent entry has no amount and never creates a discrepancy by itself.
- History and Admin totals span the filtered set. Both count a purchase once only if it has two linked, explicitly verified submissions with equal bill, discount, payable and percentage. Admin reporting excludes known holds. The staged public pages have no approved hold source.
- The reminder read loads both roles’ schedules and attempts. A confirmed send has a sent status and a send time at or after the attempt. Completed purchases retain their attempt history. A contradictory record appears as unconfirmed. Missing-party counts display current incomplete purchases.

## Notification handoff

The CLI worker at [notification_worker.php](notification_worker.php) handles two independent events. Its production factory returns null until the approved provider bundle is available. Admin notification GETs continue to show eligible drafts and history without attempting delivery.

| Event | Source and destination | Deduplication |
|---|---|---|
| Missing-party reminder | An open purchase with one linked pending submission and explicit clearance. The worker resolves the missing Member or ASP by that profile's exact ID. | One stable key per purchase, missing role and successful reminder occurrence. A retry keeps the original key and uses a new attempt number. |
| Organisation submission notice | The participant transaction records a `DiscountSubmissionEvent` through `DiscountSubmissionEvents::capture()` on the same PDO as the accepted submission and receipt. A committed-event reader must supply it to the worker. Delivery targets the configured organisation mailbox. | `DiscountSubmissionNoticePolicy` requires an approved trigger and an explicit choice of a per-submission or per-purchase key. Replay returns the original receipt without creating a new event. |

Both messages use plaintext. Reminders contain the purchase reference and missing party. Organisation notices contain the purchase reference and, if the approved scope is per submission, the submitting role and its own receipt. They contain no financial amounts, invoice details or other party's receipt. `SharedDiscountMailTransport` reuses `config/mail.php` and bundled PHPMailer. The shared discount-entry template addresses participants and contains amounts, so the organisation notice uses its own minimal message.

The worker reads candidates, claims the event through `DiscountNotificationStore::reserve()`, then uses `startDispatch()` to recheck the same purchase under the parent lock. The store records the dispatch marker before returning the message. SMTP runs outside the database transaction. Arrival of the other submission before this final locked check suppresses a reminder. A submission that commits after dispatch starts can race with SMTP acceptance. Keep any started attempt and reconcile its outcome. `finish()` records sent, definitely unsent or uncertain outcomes. Only a definitely unsent attempt can use an explicitly approved future retry time. Do not reuse a started or ambiguous claim after a crash or lease expiry. A transport-accepted send is recorded as sent, with inbox delivery still unverified.

The shared schedule and history readers remain usable for existing rows. The write provider must add durable unique event keys, ownership/reservations, a started marker, an uncertainty state, retry times and an accepted-submission outbox. It must keep history ordered for each schedule and map definitely unsent or uncertain attempts accurately for the Admin view. `dueReminderReferences()` must also find eligible purchases before their first schedule row exists. A due retry must still be selectable and yield the same reminder occurrence until a send succeeds. Neither a failed send nor a deferral advances the success counter. Reservation and schedule changes must coexist with Team D's purchase lock. Before enabling the participant composer, wire `DiscountDependencies::$submissionEvents` alongside the receipt provider if the organisation notification is required for that rollout.

## Team G’s confirmed Admin and reporting rules

Verification requires both linked submissions and matching amounts. Matching alone leaves verification pending. Explicit Admin verification writes both receipts together only when the purchase is eligible. An Admin may reject or make a financial correction to an individual recorded submission, including a one-sided purchase. Reports continue to count a purchase exactly once after explicit paired verification.

The comparison screen offers the forms for an exact purchase when the approved Admin writer and storage providers are available. `admin_action.php` handles POST with shared Admin authentication and CSRF. `discount_apply_admin_action()` locks the purchase, rereads the active Admin role and current purchase, checks the durable review version, validates the action and checks effective values after writing. The whole operation and its audit entry share one PDO transaction. A correction recalculates bill-derived amounts with Member 2’s calculator and preserves the first accepted version. It keeps a rejected submission rejected. Previously verified amounts cannot transfer their verification to newly corrected amounts. Corrections that leave amounts unchanged create no write.

`PdoDiscountAdminActionStore` uses the existing status and verifier columns for verification and rejection. `DiscountAdminWriteEvidence` must supply a durable per-purchase review version, original lookup/preservation, effective correction persistence and structured audit append. It receives only the targeted intent and trusted snapshot, must use the supplied transaction, and must expose the corrected effective values to the same Team D read paths. Its revision must advance on every audit append. If a first accepted version cannot be recovered from authoritative data, the correction must fail. Preserve receipt context and private form evidence independently. Shared audit storage must be approved for exact actor ID, reason, targeted receipts, action time and before/after plus original data. Retention, correction approval and rejected-entry resubmission policies remain open.

The shared candidate adds the card-plan catalogue and category coverage. It does not record the purchased plan on a card or provide an authoritative delivered-service and offer lookup. Shared reminder tables provide schedules and attempt history with sent or failed outcomes. A reservation and dispatch ledger, verified recipients and approved scheduling policy are needed before enabling the worker. The shared participant, Admin, Vendor offline and Team B card routes must use the same approved boundaries before release.

## Decisions required before activation

| Owner | Decision or deliverable |
|---|---|
| Team G and Member 3 | Provide an approved versioned migration or verified fresh schema. Confirm uniqueness, engine, collation, triggers, native prepares, named lock support, lock order, collision handling, transaction privileges and immutable digest/receipt/context and hold storage. Agree retention and safe recovery after loss of the original session. |
| Teams B, C and G with Member 2 | Confirm working Member and ASP logins on this branch, role mappings, H/G card selection, card payment and activation date boundaries, package/category/service/offer sources, required fields and lookup date for late submissions. |
| Client or coordinator with Team G | Confirm out-of-offer refusal versus recording a discrepancy, selection and share format, independently initiated records for the same sale, manual holds, resolution authority, audit and late entry policy. Member 2 currently refuses out-of-offer values. |
| Team G Admin, Members 4 and 5 | Align the shared Admin writer with the confirmed rules. Confirm locks, correction and rejection storage, access to original records and audit history, how previous verification is handled after changes, and pending-party handling after a rejection or correction. |
| Team G and Member 5 | Approve the missing-party schedule and retry limits, organisation notice scope, trigger and mailbox, and address authority for both roles. Supply atomic reservation, dispatch and outcome persistence, an approved scheduler and capture-only test transport. |
| User and environment owner | Confirm isolated instance, approved schema version, scoped grants, authorised test accounts, backup, permitted writes and cleanup. Obtain explicit approval before starting any service or accessing a database. |

## Isolated checks

Use separate CLI processes from the repository root with 64-bit PHP 8.2+, zero database drivers and an isolated PHP configuration inherited by child processes. The optional SQLite fixture requires database access and runs only when separately authorised.

```powershell
$module = (Resolve-Path -LiteralPath modules/discounts).Path
$empty = Get-Item -Force -LiteralPath (Join-Path $module '.gitkeep')
$scan = Join-Path $module 'workflow'
if ($empty.Length -ne 0 -or (Get-ChildItem -Force -LiteralPath $scan -File -Filter '*.ini')) { throw 'Check PHP configuration' }
$env:PHPRC = $empty.FullName
$env:PHP_INI_SCAN_DIR = $scan
$php = (Get-Command php.exe -CommandType Application | Select-Object -First 1).Source
foreach ($mode in @('parent','child')) {
    $options = @()
    if ($mode -eq 'parent') { $options = @('-n') }
    & $php @options -r 'exit(PDO::getAvailableDrivers() === [] ? 0 : 1);'
    if ($LASTEXITCODE -ne 0) { throw 'Isolation failed' }
}
Get-ChildItem -LiteralPath $module -File -Recurse -Filter '*.php' | ForEach-Object {
    & $php -n -l $_.FullName
    if ($LASTEXITCODE -ne 0) { throw 'Syntax failure' }
}
$tests = Join-Path $module 'tests'
foreach ($suite in @('member2_validation_test','member2_eligibility_test','member2_submission_eligibility_test','member2_wrapper_test','member2_purchase_validation_test','integration/run','member3_storage_test','member4_run_tests','integration/sprint','integration/hardening','integration/admin_rules','integration/member5_notifications','integration/member5_admin')) {
    & $php -n (Join-Path $tests "$suite.php")
    if ($LASTEXITCODE -ne 0) { throw $suite }
}
& $php -n (Join-Path $tests 'integration/admin_rules.php') post
if ($LASTEXITCODE -ne 0) { throw 'Admin write gate failed' }
foreach ($case in @('get','member','asp','csrf','oversize','disabled')) {
    & $php -n (Join-Path $tests 'integration/member5_boundary.php') $case
    if ($LASTEXITCODE -ne 0) { throw $case }
}
foreach ($case in @('method','wrong_role','csrf','revoked','expired','clarify','closed','asp','oversized_body','oversized_field','grant_closed','grant_wrong_fields','prior_login_grant')) {
    & $php -n (Join-Path $tests 'integration/sprint_endpoint.php') $case
    if ($LASTEXITCODE -ne 0) { throw $case }
}
$admin = @('index','transactions','comparison','discrepancies','notifications','reports')
foreach ($view in ($admin + @('receipt','retry','member','asp','sent_history','comparison_one_side','reports_verified'))) {
    & $php -n (Join-Path $tests 'integration/sprint_views.php') $view
    if ($LASTEXITCODE -ne 0) { throw $view }
}
foreach ($view in $admin) {
    & $php -n (Join-Path $tests 'integration/sprint_views.php') $view empty
    if ($LASTEXITCODE -ne 0) { throw $view }
}
foreach ($case in @('ACCEPTED','REPLAYED','RETRY_CONFLICT','DUPLICATE_SUBMISSION','INVALID_REQUEST','INVALID_INPUT','FORBIDDEN','ASSOCIATION_UNRESOLVED','CLARIFICATION_REQUIRED','RECONCILIATION_REQUIRED','REVIEW_REQUIRED','UNAVAILABLE','EXPIRED','OTHER')) {
    & $php -n (Join-Path $tests 'integration/result_page.php') $case
    if ($LASTEXITCODE -ne 0) { throw $case }
}
foreach ($case in @('member','asp','page_two','lookup_failure','invalid_page','guest','wrong_role','revoked','wrong_method')) {
    & $php -n (Join-Path $tests 'integration/entry_page.php') $case
    if ($LASTEXITCODE -ne 0) { throw $case }
}
node --test (Join-Path $tests 'integration/entry_frontend.test.js')
if ($LASTEXITCODE -ne 0) { throw 'Entry frontend tests failed' }
```

Count each top-level runner once. The Member 4 runner already includes its child checks. The integration runner includes unit, workflow and bridge assertions. New tests exercise PHP with scripted PDO responses and process-local sessions. They cannot validate SQL syntax, locks, browser navigation, real identities, delivery or production evidence.

## Live verification after separate approval

1. Confirm the exact instance, data directory and instance identifier with the owner. Check the approved endpoint and schema explicitly before any test writes. Stop for any discrepancy. Use no default port fallback. Confirm an isolated snapshot and restore procedure, restricted development credentials and a separately authorised migration owner. Keep outgoing delivery disabled.
2. Inspect the actual server version, database, grants, InnoDB, SQL mode, timezone, native PDO settings, constraints and indexes. Check purchase and transaction tables, status view, reminder tables, both discount triggers and approved evidence migration. Verify there are no duplicate historical role slots or ambiguous account links. Never apply a destructive rebuild.
3. Prepare authorised nonpersonal fixtures with two Members, two ASPs and an Admin, separate sessions, active and ineligible cards, different H/G choices, approved and invalid offers and role-revocation cases. Record counts and the test window. Verify actual logins and session rotation. Test mobile and desktop layouts, keyboard access, validation messages and back/refresh behaviour.
4. Run both submission orders. Check one parent, two independent slots, two receipts, optional invoices, service evidence, generated reference, status transitions and privacy of pending choices. Include exact matches, a one-paise difference within the approved offer, invalid and inaccessible references, unrelated same-party sales, clarify without writes and expiry between submissions.
5. Inspect insert and update trigger definitions. Under an approved rollback-only test, check rejecting the wrong participant and wrong role column, recomputing payable as bill less discount and percentage as the rounded ratio to two decimals, including a half-rounding case. Compare exact readback with Member 2. Test invalid amounts, token uniqueness, reference collision and one submission per role. Check the view after every change and confirm rollback.
6. Use two independent workers and nonpersistent connections. Verify distinct connection IDs. Coordinate a start barrier before the lock and hold the first transaction briefly under test control to demonstrate actual overlap. A shared PHP session can serialise HTTP requests, so test identical grants at the workflow boundary in a controlled harness and test distinct form tokens through independent authenticated sessions. Do not add a public bypass.
7. Race identical token and payload, changed payload with the same token, two tokens for one open role, simultaneous independent starts, a hold or Admin change during join and two reminder workers. Expect one durable receipt per accepted token, no replacement on conflict, one occupied role per purchase, distinct deliberate starts, no orphan rows, no stale sends and bounded failure on deadlock or timeout. Record lock order, actual overlap and committed rows from a third read connection.
8. Inject a failure before commit and check for zero partial writes including evidence. Then interrupt the acknowledgement after durable commit. Discard the uncertain PDO, restart the worker, recover on another connection with fresh authorisation and the same original grant, and compare both references and the immutable digest. Repeat after review changes and after session expiry. Deny stale grants. Test the approved secure recovery process separately.
9. Reconcile both histories and Admin filters, pagination, discrepancies and exports. Check held and one-sided cases against the signed-off policy. Test reminder due times, failed attempts, uncertain delivery, retry and suppression after a second submission with a capture-only sink and explicit authorisation. Review audit records. Clean up only the approved fixtures under the agreed procedure and compare counts to baseline.

## Client demonstration and evidence

Use two signed-in test participants and a separate Admin session. Capture evidence only after the steps actually work. Use dummy account labels and redact session cookies, private tokens, contact details, credentials, internal identifiers where unnecessary and unrelated records.

1. Show the Member completing a new purchase. Capture the generated shared reference and the Member's own receipt. Show the waiting ASP and Admin missing-party indicator.
2. On the ASP device select that reference without seeing the Member's amounts. Enter the ASP's own values. Capture the same purchase reference, a different receipt and the completed status.
3. With authorised read-only access, capture the result of the following parameterised query for that exact test reference. Confirm one distinct parent, two entry modes and two distinct receipts. Never show a database connection string or private retry fields.

```sql
SELECT p.purchase_id, p.purchase_reference, t.entry_mode, t.reference_id,
       t.status, t.bill_amount, t.discount_amount, t.payable_amount, t.discount_percent
FROM discount_purchases AS p
LEFT JOIN discount_transactions AS t ON t.purchase_id = p.purchase_id
WHERE p.purchase_reference = :test_reference
ORDER BY t.entry_mode
```

4. Retry the original form, try a changed retry, attempt a duplicate role and try a wrong reference. Repeat the scoped query to prove no extra rows. Show separate participant histories and Admin comparison. Repeat ASP-first with a permitted discrepancy. Confirm that completed purchases no longer qualify for reminders.
5. Link the verified published work for [Member 2 validation](https://github.com/aapla-sarthi/aapla-sarthi/commit/41dd749a1e2a8542175833883eeb1009a6f44964), [Member 6 workflow](https://github.com/aapla-sarthi/aapla-sarthi/commit/467a5e688d5338cdd99824b18861a4d5e212fa5f), [Member 3 storage](https://github.com/aapla-sarthi/aapla-sarthi/commit/1ef014dab350f96eb037e35c4bc424f7598844eb), [Member 3 reads](https://github.com/aapla-sarthi/aapla-sarthi/commit/f8d5f6008b0c2272e3ef37ee385d8dd83e85753f), [Member 4 reporting](https://github.com/aapla-sarthi/aapla-sarthi/commit/e54f643574372ed73091c03612e98a8b91c0c1f0) and [Member 5 Admin UI](https://github.com/aapla-sarthi/aapla-sarthi/commit/7ff108c17cd5f0ddfc33bb61ba519f7709d7a12c). Add Member 1's form and the local integration commit only after they are published and verified.
