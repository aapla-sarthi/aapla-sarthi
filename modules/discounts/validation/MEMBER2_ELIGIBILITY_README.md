# Member 2 — Phase 2: eligibility policy (local draft)

Additive update for the existing `validation.php` and 27-test suite. No shared files, SQL, controller, database connection, or Git settings are modified. PHP 8.2+ on a 64-bit runtime is required for the integer calculations. The previous `validateSubmission()` is NOT an implementation of the new requirements and must not be used as the final production validation route until the new checks are integrated.

## Run locally from the repository root

```sh
/Applications/XAMPP/xamppfiles/bin/php modules/discounts/tests/member2_validation_test.php
/Applications/XAMPP/xamppfiles/bin/php modules/discounts/tests/member2_eligibility_test.php
```

Expected: 27 and 65 passes, respectively, zero failures. The new suite uses synthetic facts only; it never opens a database or writes records.

## Proposed integration contract (not database column names)

`AaplaSarthi\Discounts\Validation\validateEligibility($membership, $partner, $offer, $amounts, $asOfDate)` returns `['ok' => bool, 'errors' => array, 'data' => array|null]`. On success, the data includes recalculated bill, discount, percentage, payable and the trusted offer ID. All context except raw monetary input must come from trusted server-side adapters. Never pass POST data as membership, partner, offer, date, identity or conditions evidence.

* Membership: `status` (`active`), `payment_verified` (boolean), `activation_date`, `expiry_date` (YYYY-MM-DD), `allowed_category_ids` (array of normalized string category IDs). The adapter resolves the actual membership/package, not a union of multiple memberships. Map IDs consistently to strings. The membership must be bound to the verified identity.
* Partner: `id`, `category_id` (normalized strings), `authorised`, `active` (booleans). The category must be the approved applicable business/service category.
* Offer: `id`, `partner_id`, `category_id` (normalized strings), `approved`, `conditions_met` (booleans), `type` (`percentage`), `min_percent`, `max_percent` (decimal strings or integers, 0–100). Fixed percentage uses equal bounds. The adapter evaluates offer effective dates, applicable services, exclusions and other conditions; unknown conditions are not success. It must resolve the approved offer for this specific transaction; the client cannot choose an unrelated offer.
* Amounts: `bill_amount`, `discount_amount` (decimal strings or integers). Existing `validateInput()` is still responsible for required fields; this component only validates eligibility and monetary policy. All derived values are recalculated server-side.
* Evaluation date: server-selected, normalized date in the agreed business timezone. Current helper assumes inclusive activation and expiry dates. For datetime activation, the adapter must independently verify activation has actually occurred before allowing a transaction that day. The database/Team B computes the 365-day validity and renewal dates; this helper does not derive or verify the length of a membership term.

## Pending decisions / integration blockers

1. Team G: revised package/category/offer schema; payment verification, role/session conventions and approved test database. Team B: exact activation/expiry semantics, renewals and verified membership lookup. Team C: approved partner/category/offer lookup and applicability rules. Member 3: agreed retrieval interfaces. Member 6: validation contract, ownership/identity binding, CSRF, submission workflow and consistent error mapping. No SQL assumptions are made by the new file.
2. Percentage range/fixed percentage handling and half-up paise rounding are proposed, not official business policy. General offers (fixed rupee amount, conditional eligible subtotal, caps, etc.) are not supported; unsupported offers fail closed. Confirm rounding and whether discounts outside policy should be stored for dispute review instead of rejected at entry. Member 6 owns matching and duplicate prevention.
3. Registered mobile search is not authentication. Partner must also verify Membership ID and photo via approved workflow. The server must bind resolved identities to the authenticated actor; this helper does not authenticate, authorize or perform photo checks. Do not expose membership details to unauthorized callers.
4. Offline entries are deliberately not connected. Agree on historical eligibility, actual transaction timestamp, snapshot evidence, offer versions and reconciliation rules before implementation. A current status or a client-provided date is not sufficient to validate historical activity.
5. No hardcoded plan prices/categories or wallet balances in production; the sample plan matrix is only in the tests. Repeated eligible purchases are allowed by the pure policy; duplicate uploads and transaction matching are separately enforced by Member 6.
6. Existing 27 tests and new 65 tests cover independent logic, not live DB/auth integration, offer-condition evaluation, or end-to-end acceptance. Do not commit/push until the user and team lead approve.
