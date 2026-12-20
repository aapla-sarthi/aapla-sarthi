# Team B commission correction and integration verification

19 December 2026 · Local branch `team-b` · Base `31d94e6` · No commit or push

**Decision — PASS for the corrected Team B initial-payment calculation. HOLD final integrated submission and production payouts.** Independent vendor writes can still duplicate a credit. The distributor eligibility policy conflicts with the two-recipient rule. Refund recovery, receipt issuance and QR generation require follow-up.

## Client update

We corrected a conversion error that understated referral commissions in the membership payment handler. A ₹50 payment now credits ₹10 to the referring vendor and ₹5 to the linked distributor at the approved rates. We verified all five current packages, a configured legacy ₹120 price, renewal handling and payment retries using isolated test data. Existing financial records were left untouched. Before rollout we need a shared duplicate safeguard, agreement on distributor eligibility and finance approval for refund adjustments. A separate reconciliation should establish whether any historical payments were affected.

## Scope and evidence

Reviewed the 16 December audit pack including the executive summary, commission analysis, database compatibility, vendor reporting, gateway plan, pricing, independent results, client questions and cross-team dependencies. Reviewed local PHP, the shared schema and seed, the rate resolver, Admin settings and the two production commission insert paths found in this checkout. Checked the regular database configuration, rates and column metadata read-only. The local read returned no currently effective member-registration rate rows, so central defaults apply. No historical balances or individual payments were inspected for losses.

All write tests used new disposable MySQL databases with the shared schema, seed, constraints and triggers. Gateway responses and signed deliveries were synthetic. The HTTP integration run used a process-local replacement for outbound cURL execution, throwaway credentials and normal application endpoints. No external charge, refund, email or QR API request was initiated. Temporary databases and test servers were retired. No regular records, schema, shared configuration, Windows task, card layout or other team's code was changed.

## 1. Root cause and code change

`process_registration.php` validates the approved and active vendor, resolves its distributor and stores both IDs on the particular registration. `payment.php` and `renew.php` enter the same checkout. `cards_purchase()` checks ownership, status, plan, registration and amount, projecting `r.vendor_id` and `r.distributor_id`. That attribution correction was already present locally. NULL stays NULL. The shared plan resolver runs independently of referral selection.

The gateway order uses integer paise. Both delivery routes verify signatures and fetch payment data. `cards_settle()` checks order, transaction, INR, captured status, amount, method and refund state. It locks the order and applies the payment and either registration or renewal in one transaction. Only the initial registration calls `cards_register_paid()`.

**Before**, the loop supplied 20 and 10 as percentages, while the denominator expected basis points.

```php
foreach (['vendor' => 20, 'distributor' => 10] as $role => $percent) {
    // ...
    $credit = number_format(intdiv($card['paise'] * $percent, 10000) / 100, 2, '.', '');
}
```

₹50.00 becomes 5,000 paise. For the vendor, integer division of 5,000 × 20 by 10,000 returns 10 paise, stored as ₹0.10. For the distributor it returns 5 paise, stored as ₹0.05. Both were reproduced before editing. The conversion back to rupees is appropriate, but the percentage operand was 100 times too small for this denominator. Truncation could lose additional fractions. A later vendor-only rewrite could mask the original error.

**After**, the rate comes from the shared resolver in `config/app.php`, using the verified payment date. Active, date-effective `commission_rules` rows take precedence. The shared resolver uses central defaults if none is available and also on lookup errors, so monitor rule lookup failures. The selected rule ID is stored when available.

```php
$rule = resolve_active_commission_rule($db, $role, 'member_registration', $registered);
$percent = number_format($rule['commission_percent'], 2, '.', '');
$basisPoints = (int) str_replace('.', '', $percent);
$creditPaise = intdiv($card['paise'] * $basisPoints + 5000, 10000);
$credit = sprintf('%d.%02d', intdiv($creditPaise, 100), $creditPaise % 100);
```

20.00% becomes 2,000 basis points. 5,000 × 2,000 / 10,000 gives 1,000 paise, or ₹10.00. At 1,000 basis points the result is ₹5.00. Arithmetic on the normalized fee and percentage uses integers and rounds half up once to the nearest paisa. The existing shared price and rate APIs return numeric values, normalized to two decimal places before calculation. Team G stores rates as DECIMAL(5,2) percentage points and money as DECIMAL(12,2) rupees. Its triggers set pending amount to commission minus paid amount and generate the source key. They do not recompute the percentage. Admin writes percentages to the same rule table. Seed rates are 20.00 and 10.00.

## 2. Results

Expected and actual are shown in vendor / distributor order. Every row was checked against persisted ledger values and paid-card dates.

| Plan | Order in paise | Expected | Actual | Result |
|---|---:|---:|---:|---|
| Basic Health ₹50 | 5,000 | ₹10 / ₹5 | ₹10 / ₹5 | PASS |
| Standard Health ₹100 | 10,000 | ₹20 / ₹10 | ₹20 / ₹10 | PASS |
| Silver Health ₹150 | 15,000 | ₹30 / ₹15 | ₹30 / ₹15 | PASS |
| Premium Health ₹200 | 20,000 | ₹40 / ₹20 | ₹40 / ₹20 | PASS |
| Gold ₹299 | 29,900 | ₹59.80 / ₹29.90 | ₹59.80 / ₹29.90 | PASS |
| Legacy ₹120 configured on test tier | 12,000 | ₹24 / ₹12 | ₹24 / ₹12 | PASS |
| ₹50 at 12.35% / 0% | 5,000 | ₹6.18 / ₹0 | ₹6.18 / ₹0 | PASS |

The ₹120 test used an explicit test-only price setting. No unconditional acceptance of old prices was added. Historical price versioning still needs a shared product catalogue. A future 99.99% rule was ignored. A separate run with inactive rules returned the central 20% and 10% defaults.

### Regression and settlement

- **PASS — 206/206** assertions in `modules/cards/tests/payments.php`. Run with the disposable database procedure in `PAYMENTS.md`. Initial run failed at the ₹50 credit. After correction the old early-renewal fixture failed because 25 December 2027 follows the actual 14 December expiry. The original input now verifies a lapsed renewal. A registration on 14 January 2027 tests the original early-renewal expectation of 13 January 2029. Both checks pass.
- **PASS** for correctly priced orders, wrong amount by one paisa, pending status, failure, cancellation guard, retry, signature rejection, captured settlement, duplicate calls, immediate activation, inclusive expiry, early and expired renewals without additional commission across the fee matrix. Cancellation was a stored cancelled order fixture. An abandoned checkout stays pending. No external cancellation was attempted.
- **PASS** for repeat members with different referrals, later profile changes, self-registration with stale profile, vendor-only, distributor-only and missing recipients. HTTP registration with a linked vendor reached checkout with both correct IDs. Another vendor without a distributor stored NULL.
- **PASS** for duplicate transaction rejection and forced collision on the second credit. The failed transaction rolled back the payment, activation and first credit. Repeated signed callbacks and webhooks in both orders yielded exactly one payment-sourced entry per linked role. Tampered webhook returned 401. Both real HTTP entry points with a simulated fetch returned successful replay responses. Two concurrent PHP processes returned one settled and one already_processed. The unique gateway transaction constraint remains in force.
- **PASS** for direct, partial, pending, failed, repeated, over-limit and conflicting refund events. Before correction, ₹20 + ₹30 produced ₹30 because the handler took the maximum. It now sums completed refund IDs as DECIMAL under the payment lock. HTTP ₹20 + ₹30 plus a replay yielded ₹50 refunded. Existing inconsistent history is rejected for reconciliation. **FAIL** for automatic commission reversal. The same test still had ₹15 pending. Do not disburse disputed or refunded credits until finance reconciles them.
- **PASS** for payment history and authenticated Admin list and detail visibility of a fixture transaction. **PARTIAL** for reconciliation. Admin still counts multiple successful payments on one registration as possible duplicates without separating renewals. **FAIL** for automatic customer receipts. An order receipt identifier does not deliver a numbered payment receipt.
- **PASS** for membership-only calculations, unchanged free awareness fixtures and no paid path for diagnostic cards. **NOT RUN** for external Razorpay, external refund or email delivery, a live scheduler run, production deployment and PHHF runtime. No PHHF integration was found in the card handler.

### Designs and access

| Design | Fixture fee | Full view, identity, photo, browser print/PDF, mobile |
|---|---:|---|
| Home diagnosis | ₹0 | PASS |
| Basic Health | ₹50 | PASS |
| Standard Health | ₹100 | PASS |
| Silver Health | ₹150 | PASS |
| Premium Health | ₹200 | PASS |
| Gold navy | ₹299 | PASS |
| Gold emerald | ₹299 | PASS |
| Gold plum | ₹299 | PASS |

Verified authenticated card number, membership ID, dummy name, local test image rendering, registration and validity, case-specific theme, Gold benefits equality, a lapsed renewal, database reload and layout at desktop and 360 px. Browser print produced one page per pair without navigation. No physical printer was used. Other members' cards and blocked, upcoming and unpaid fixtures returned 404. Activation was checked against stored dates, including the distinct renewal start.

**PARTIAL — downloadable PDF.** Health and Gold downloads returned HTTP 200 with two pages, dates and embedded images, using temporary GD support. The existing standalone generator does not match the selected browser design. It has no Gold colour selector. Browser Print / Save as PDF preserves the chosen design. The default PHP CLI did not load GD.

**PARTIAL — QR.** The previous HTTP 500 was not reproduced with the tested tokens. Active and blocked requests returned HTTP 200 with Active and Suspended. A diagnostic card eligible in the dashboard showed Pending on the public verifier, which checks payment even for a free diagnostic card. The offline hash matrix failed OpenCV decoding on both downloads. The external QR service was deliberately not invoked. Use a trusted local QR encoder and verify the final URL by scanning. Review public member data disclosure before launch.

## 3. Cross-team findings and proposed corrections

These are proposals only. No external module or shared schema was edited.

1. **FAIL — Team F duplicate path.** Both Team B entry points used to call the vendor helper after commit, then delete the original payment-sourced row on helper success. Those calls and deletes are removed. In the separate Team F helper test, invoking `record_vendor_registration_commission()` after Team B returned created=true and produced two vendor rows before test rollback. The helper checks `vendor:<id>:member_registration:<registrationId>` while B writes `vendor:<id>:payment:<paymentId>`. These are distinct trigger keys. This proves the separate invocation can duplicate, not that a normal customer has received duplicate money. F’s `register_customer.php` still invokes the helper in its own flow.
2. **Team F and G proposal.** Agree a single settlement owner per registration. In `modules/vendors/commission_helper.php` require the exact settled initial payment ID, constrain by registration, verified status and gateway purpose, and lock the same payment first. Remove the latest-payment lookup that could select a renewal. Check for either source representation before inserting. Treat a matching award as already recorded, and flag conflicting recipient, amount or status for manual reconciliation. G should enforce a shared uniqueness rule for initial membership credits per payment and recipient role, independent of source label. Audit legacy conflicts before any migration. Never delete historical credits to deduplicate.
3. **FAIL — Team F reporting.** Authenticated vendor list and export each returned one row with a NULL member ID. The ledger showed ₹10. Both paths in `modules/vendors/ledger_query.php` should join payments first, then resolve the registration using the payment when the registration reference is absent. Keep the authenticated vendor predicate and existing permissions.

```sql
LEFT JOIN payments p ON p.id = cl.source_payment_id
LEFT JOIN member_registrations mr
  ON mr.id = COALESCE(cl.source_registration_id, p.registration_id)
 AND mr.vendor_id = cl.vendor_id
LEFT JOIN members m ON m.id = mr.member_id
```

4. **BLOCKED — Team E integration.** B credited the linked distributor. E’s `CommissionCalculator::isDistributorEligibleRegistration` returned false with a linked vendor. E and the client must reconcile that exclusion with the approved dual-credit requirement. E should consume the existing ledger for the exact registration, preserve its renewal exclusion and avoid recalculation. The checked-out distributor dashboard references `dist_get_commission_rates`, `dist_dashboard_metrics` and `dist_ledger_rows` without definitions found in this tree. End-to-end distributor reporting is unverified.
5. **PARTIAL — pricing and common gateway.** B supports its five paid plan keys. Native PDO rejected parameterized SHOW TABLES LIKE with SQLSTATE 42000, which previously hid price overrides. The two plan lookups now use information_schema. Admin currently writes health/gold card and renewal amount keys, while B reads tier-specific price keys, JSON or plan tables. Admin and G should publish one catalogue keyed by plan and version, with explicit renewal fees. Avoid mapping one Health price across four tiers. B shares checkout across payment and renewal. F has a separate gateway flow. A common site-wide gateway remains pending. PHHF should stay independent.
6. **BLOCKED — finance policy.** G and finance should define immutable reversal entries keyed to the original credit and gateway refund ID. Use the original stored percentage, round cumulative net entitlement once, and post only the change since the previous event. Agree how to recover paid amounts and handle disputes. Reconcile existing ₹0.10/₹0.05-style underpayments, missing rows, duplicate source types and historical refund mismatches on a backup before any authorized adjustment.
7. **Remaining Team B work.** Coordinate F/G deduplication, receipt issuance and idempotent delivery, local QR generation, diagnostic verification and PDF design parity. Recheck external test-mode delivery after approval, rerun cross-team tests and verify PHHF isolation with its owner. No live verification is inferred from simulated runs.

## 4. Local changes and release gate

| Changed during this correction under modules/cards/ | Work |
|---|---|
| includes/card_payments.php | Rate lookup, exact paise, payment lock order, checks for eligible plans and refunds |
| includes/plans.php | Native PDO-compatible pricing table discovery |
| verify_payment.php and webhook.php | One writer for callback and webhook, refund event handling |
| tests/payments.php | Price, rate, idempotency, rollback, renewal and refund regressions |
| PAYMENTS.md | Test setup, rate and refund documentation |
| COMMISSION_REVIEW.md | This report |

Previous local changes were preserved. Before this task the working tree already included edits to .env.example, PAYMENTS.md, dashboard.php, includes/card_language.php, includes/card_payments.php, includes/card_pdf_helper.php, paid_card.php, register.php, sample_cards_preview.html and tests/payments.php, plus untracked assets/css/card_faces.css under the card module. The environment example was left untouched.

PHP lint passed for all 30 files under modules/cards/. Git whitespace check passed. The complete working tree against HEAD has 13 tracked files changed, 558 insertions and 1,096 deletions, including earlier design work. Untracked files are the previous card stylesheet and this report. Nothing staged, committed, merged or pushed. No remote fetch was requested. Review the uncommitted baseline separately before selecting submission files.

**Readiness — hold final submission.** Team B’s isolated calculations and replay tests pass. Cross-team duplicate prevention, distributor policy and refund recovery remain financial release blockers.
