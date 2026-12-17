# Team D discount integration and verification

17 December 2026 · Team D branch integration based on `57194fb` · PHP 8.2+, 64-bit

**Branch status** — Entry, receipt, history and Admin screens, decision logic, and isolated tests are integrated. Participant writes require approved identity, eligibility and storage providers. Admin changes and automatic email delivery remain pending. Live database, concurrent writes and email delivery need separate verification.

## What each teammate can use

| Owner | Integrated code | Next dependency |
|---|---|---|
| Member 1 | The entry form, calculator and styling are integrated with authenticated purchase selection, secure grants and the existing receipt page. | Verify with real Member and ASP accounts after approval. |
| Member 2 | The original validation library and Member 6 adapter run on the store transaction. The resolver cross-checks the selected H/G card and ASP. | Authoritative package, service and approved offer evidence. Confirm the refusal policy. |
| Member 3 | PDO purchase and role writes, locks, pending selector, review, histories and reminder reads. The Admin list now projects names, slot owners and separate invoices. | Implement durable evidence on an approved migration and verify it under contention. |
| Member 4 | Role-scoped history, search, filters, pagination, own receipt and verified-only totals. | Connect the approved reconciliation hold source when Team G provides it. |
| Member 5 | Admin comparison and discrepancies, review decisions, reminder eligibility display, a shared preview/copy draft and attempt history. | Implement the authenticated review writer and automated reminder worker once shared contracts are approved. The separate submission notification is pending. |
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

The controller uses Team G authentication and CSRF, rechecks the active account and role and requires one profile. Team G must set `auth_user.login_instance_id` to `bin2hex(random_bytes(32))` on every successful authentication, including same-account re-authentication, and on privilege changes that establish a new login. Destroy it with the authenticated session at logout. Preserve it across ordinary session ID rotation and activity updates. Keep it inside the server-side session and exclude it from responses and logs. A missing or malformed identifier keeps writes unavailable. Each login permits up to 64 live grants with expiry from the shared session lifetime.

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
- History totals span the filtered set. Admin totals cover visible records. Both count a purchase once only if it has two linked, explicitly verified submissions with equal bill, discount, payable and percentage. Admin reporting excludes known holds. Participant history currently has no approved hold source.
- The reminder read loads both roles’ schedules and attempts. A confirmed send has a sent status and a send time at or after the attempt. Completed purchases retain their attempt history. A contradictory record appears as unconfirmed. Missing-party counts display current incomplete purchases.

## Notification handoff

The Admin notification screen identifies which party is missing, reads schedules and attempts, and shows or copies the same plain-text draft when the server can confirm reminder eligibility. Draft generation uses only the purchase reference and missing role. It has no delivery step.

Member 5 still needs to implement a server-only reminder worker and the separate notification for a committed discount submission. The worker must recheck the missing role before dispatch, treat uncertain delivery as requiring reconciliation, and record the outcome through Member 3’s approved reservation and attempt interfaces. Team D needs the organisation’s approved trigger and recipient for the submission notification, separately from reminders to a missing Member or ASP.

Shared dependencies include approved timing and retry policy, trusted addresses, durable reservation and attempt writes, approved templates and a capture-only test transport and scheduler. The shared `discount_entry` template describes a recorded submission. There is no shared missing-party reminder template at the reviewed revision.

## Team G’s confirmed Admin and reporting rules

Verification requires both linked submissions and matching financial amounts. Matching alone leaves both submissions pending. An explicit Admin verification decision covers both receipts. A missing or mismatching side cannot be verified. A previously rejected submission needs the approved review policy before further verification.

An Admin may reject or correct a single recorded submission, including the only submission on a purchase. `discount_plan_admin_review()` produces a review intent only. A correction candidate preserves the targeted receipt and its current snapshot, records the requesting Admin and audit reason in the intent, and calculates proposed amounts with Member 2’s calculator. It creates no approval or status change.

The Team D Admin pages remain read-only. Team G must align the shared writer, preserve originals and provide a durable audit trail for each correction. A writer must reauthorise the Admin, lock and re-read the purchase and target, and save the change and required audit evidence together. Correction approval, rejected-entry resubmission and audit storage remain pending. An unchanged financial correction creates no write intent.

The fetched main snapshot `2098566` incorporates `d989a94`, which blocks one-sided verification in shared Admin. Its rejection still updates both rows, and its correction updates the existing row and audits separately. Its report projection also needs alignment for mismatched or held rows. The shared schema has the purchase, role slots, reminder schedule and attempt tables. It still needs the approved durable digest, retained originals, reconciliation and reservation contracts. The final migration and the service and offer sources need to be verified together.

## Decisions required before activation

| Owner | Decision or deliverable |
|---|---|
| Team G and Member 3 | Provide an approved versioned migration or verified fresh schema. Confirm uniqueness, engine, collation, triggers, native prepares, named lock support, lock order, collision handling, transaction privileges and immutable digest/receipt/context and hold storage. Agree retention and safe recovery after loss of the original session. |
| Teams B, C and G with Member 2 | Confirm working Member and ASP logins on this branch, role mappings, H/G card selection, card payment and activation date boundaries, package/category/service/offer sources, required fields and lookup date for late submissions. |
| Client or coordinator with Team G | Confirm out-of-offer refusal versus recording a discrepancy, selection and share format, independently initiated records for the same sale, manual holds, resolution authority, audit and late entry policy. Member 2 currently refuses out-of-offer values. |
| Team G Admin, Members 4 and 5 | Align the shared Admin writer with the confirmed rules. Confirm locks, correction and rejection storage, access to original records and audit history, how previous verification is handled after changes, and pending-party handling after a rejection or correction. |
| Team G and Member 5 | Approve automatic missing-party email timing, repeat limit, rearming, recipients, template, worker, transactional reservation, durable attempts, idempotency and uncertain delivery handling. Agree a capture-only test destination. |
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
foreach ($suite in @('member2_validation_test','member2_eligibility_test','member2_submission_eligibility_test','member2_wrapper_test','member2_purchase_validation_test','integration/run','member3_storage_test','member4_run_tests','integration/sprint','integration/hardening','integration/admin_rules')) {
    & $php -n (Join-Path $tests "$suite.php")
    if ($LASTEXITCODE -ne 0) { throw $suite }
}
& $php -n (Join-Path $tests 'integration/admin_rules.php') post
if ($LASTEXITCODE -ne 0) { throw 'Admin write gate failed' }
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
