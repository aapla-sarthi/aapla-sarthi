# Member 2 — proposed integration bridge (local draft)

Review basis: team-d cfaecd3, main 15569bd, team-g 114cb69 snapshots provided by the developer. Adds three files only. Supersedes the outdated schema-status descriptions in earlier Member 2 README files, not the earlier function implementations.

## Confirmed changes in main and team-g

- `discount_purchases` stores purchase_reference, member_id and asp_id. `discount_transactions` now has purchase_id and invoice_number; UNIQUE(purchase_id,entry_mode) and triggers restrict each party to its own submission. Keep both IDs in validated service data, but do NOT insert both IDs into a discount_transactions row: Member 3/6 must map them to the purchase and mode-specific row. `discount_purchase_submission_status` indicates which parties submitted, not whether the amounts match.
- `service_providers` has discount_percent, discount_text, is_published, tieup_start and tieup_end. `public_partners` filters approved active published partners within tie-up dates. These fields alone do not prove an offer's detailed conditions or separate Admin approval.
- Common auth implements current_user_id(), current_user_role(), require_role(), attempt_login() and uses auth_user session payload. It still permits multiple assigned roles; Team G owns one-account-one-role enforcement. Keep the `asp` role and `ASP` database entry_mode until Team G changes the contract.
- Missing: package/category mapping, explicit offer records/conditions, historical offline policy, complete transaction lifecycle status model. Member card trigger still defaults activation to registration + 30 days; confirm latest activation/expiry policy. CREATE TABLE IF NOT EXISTS is not an upgrade migration for existing local tables. Ask Team G for migration/setup guidance.

## Integration contract (requires review)

The existing `validateSubmission()` only enforces legacy verification and must not be treated as complete for the updated specification. `validateEligibleSubmission($pdo, $input, $resolveFacts)` is a proposed **online-only** wrapper for Member 6. It calls legacy validation (including shared authenticated actor/ownership), then calls the trusted resolver and applies the additional eligibility policy. Use shared auth, role and CSRF checks in the controller before invoking it. Recheck relevant facts in the final write transaction to avoid races. Do not pass a POST-derived callable or eligibility facts.

The resolver is intentionally not implemented: final schema and eligibility contracts are unavailable. Signature: `function(PDO $pdo, array $verifiedData, string $serverDate): array`. Resolve the specific selected membership and partner from verified IDs and member lookup code, check actual verified payment, category and offer policy. If there are multiple eligible cards or offers, resolve according to approved policy, not arbitrary first row. Missing/ambiguous facts must fail closed. The returned facts use phase 2's format plus `membership.member_id` (canonical DB member ID), `membership.lookup_code` (exact validated input code) and `partner.id` (canonical DB provider ID). `offer.partner_id` must match; category IDs must be normalized strings, and `offer.id` must be a trusted string key. See synthetic CLI fixtures for the exact shape. Never use fixtures in production.

`applySubmissionEligibility()` is an internal bridge for server-verified data only; it does not authenticate a request. Output is `ok`, `errors`, `data` (null or allowlisted normalized fields including offer_id). Error keys and resolver naming require Member 6 approval. `offer_id` is policy metadata; current discount tables have no offer_id column. No direct transaction insert is provided. The wrapper uses Asia/Kolkata as server date; align with shared app timezone if the team config changes. Expiry inclusive and half-up rounding remain provisional. The legacy verification's NULL-expiry acceptance is not sufficient; phase 2 requires explicit expiry and verified payment evidence. The legacy code accepts member_code or card_number; mobile search and photo identity confirmation remain separate and unimplemented. Do not use this for offline/historical records. Confirm whether amounts outside offers should be rejected or recorded for dispute review, and whether a second confirmation should evaluate eligibility at the original purchase time. Do not wire into production until these rules are agreed.

## Test locally

From project root, use XAMPP PHP (or PHP 8.2+ 64-bit CLI):

```
php modules/discounts/tests/member2_validation_test.php
php modules/discounts/tests/member2_eligibility_test.php
php modules/discounts/tests/member2_submission_eligibility_test.php
```

The new test suite exercises the pure bridge with synthetic facts, not the PDO wrapper, actual authentication, or MySQL. No live database access, schema changes, git commit, merge, or push performed. Member 6's core workflow is absent from the reviewed snapshots. Final integration remains pending.
