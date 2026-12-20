# Member 2 — purchase-reference validation handoff

This is an additive review contribution, based on the approved purchase-reference workflow and main snapshot `15569bd`. It supersedes earlier proposed entry points for this workflow, but does not modify them. No reference generation, database writes, matching, duplicate prevention, pending-list selection, reminder logic, shared config or schema changes are included. Member 6/3 own those functions. Do not deploy this library as a standalone endpoint.

## Proposed controller contract (confirm with Member 6 and Member 1)

Load the common authentication and role checks, verify CSRF, then load `modules/discounts/validation/purchase_validation.php`. Namespace: `AaplaSarthi\Discounts\Validation`.

```php
$result = \AaplaSarthi\Discounts\Validation\validatePurchaseSubmission(
    $pdo, $input, $resolveFacts, $resolvePurchase
);
```

`$input` is an array of the following fields. The controller can supply the two party codes from trusted records if its UI only sends a reference; never accept a request-supplied actor role or user ID.

| Field | Required | Meaning |
|---|---|---|
| purchase_mode | yes | `new` or `existing` |
| purchase_reference | existing only | opaque server-generated reference, exact canonical string; absent/null/empty for new |
| member_code | yes | Membership lookup code per existing validator |
| asp_code | yes | ASP lookup code |
| bill_amount | yes | decimal rupees as string (integer rupees also accepted) |
| discount_amount | yes | decimal rupees as string (integer rupees also accepted) |
| invoice_number | no | optional string, max 100 bytes; empty/null normalizes to null |

The 100-byte reference cap is conservative for the current `VARCHAR(100)` schema; confirm the generator format (likely ASCII) with Member 6. Do not accept a client-provided `purchase_id`, `card_id`, `offer_id`, `entry_mode`, `entered_by`, payable or percentage as authoritative. The server calculates derived amounts. Both roles independently submit their own amounts; this validator never reads or compares the first party's amounts.

## Trusted callback contracts

`$resolveFacts(PDO $pdo, array $verifiedData, string $serverDate): array` is application-owned. Use the existing phase 2/3 membership, partner and offer facts documented in `MEMBER2_ELIGIBILITY_README.md` and `MEMBER2_INTEGRATION_README.md`, with three additional membership keys: `card_id` (positive integer or canonical decimal string), `card_type` (`health`/`gold`), `package_id` (nonempty canonical string). These must describe the very same selected card whose ownership, verified payment, validity and eligible categories have been established by the resolver. `partner.category_id` and `offer.id` are service metadata. Offer conditions must be evaluated on the server for the actual service; this contract does not invent a separate service ID or table. Confirm whether Member 6 requires a more specific service identifier.

`$resolvePurchase(PDO $pdo, string $reference, array $verifiedData): ?array` is application-owned. For existing purchases return the trusted row with `purchase_id`, `purchase_reference`, `member_id`, `asp_id` from `discount_purchases` or null when unavailable. The new-purchase path never calls it. Both party IDs must match the verified IDs; an unbound or partially bound purchase fails closed. Although the current schema allows one null party, both IDs are required by this proposed workflow; confirm with Member 6. The resolver should use prepared statements or Member 3's approved retrieval interface. The validator does not decide whether the purchase is pending or whether the current actor already submitted; Member 6/3 must check pending status and duplicate eligibility and recheck authorization and authoritative facts atomically during the final write. Do not expose raw callback data to the browser.

## Return contract

All functions return `['ok'=>bool, 'errors'=>array, 'data'=>array|null]` except `purchaseServiceDetails` (internal metadata helper). On failure `data` is null and errors are field-keyed. On success example (synthetic illustration):

```json
{"ok":true,"errors":[],"data":{"member_code":"MEM1","asp_code":"ASP1","member_id":10,"asp_id":20,"entered_by":5,"entry_mode":"member","invoice_number":null,"bill_amount":"1000.00","discount_amount":"250.00","discount_percent":"25.00","payable_amount":"750.00","offer_id":"O1","card_id":"90","card_type":"health","package_id":"P2","category_id":"3","purchase_mode":"existing","purchase_reference":"PUR-001","purchase_id":"42"}}
```

IDs returned by legacy PDO lookup may be int or decimal string; `purchase_id` and `card_id` are canonical strings. New purchase returns null for both `purchase_id` and `purchase_reference`: Member 6 generates the reference and Member 3 stores the purchase. Do not directly insert this service-level payload into `discount_transactions`: the schema stores both party IDs on the purchase, but only the submitting party's ID on each submission. Card/package/category/offer metadata is not a claimed set of columns in the current discount transaction table. Member 3/6 map to approved columns and retain metadata only as approved.

## Tests and blockers

Run from repo root using PHP 8.2+ (64-bit):

```sh
for f in validation eligibility submission_eligibility wrapper purchase_validation; do
  php "modules/discounts/tests/member2_${f}_test.php" || break
done
```

Expected 27 + 65 + 33 + 17 + 39 = 181 passes. Verified on PHP 8.4.24. Tests are CLI-only and use synthetic records and PDO/auth doubles; no real login, DB, or transaction writes are tested. Expected diagnostic log messages for deliberate exception paths are not failures.

Live database integration still requires approved package/category and offer retrieval, actual card eligibility and payment rules, shared authentication verification, and Member 6/3 callback interfaces. The core workflow source is not present in the reviewed snapshots; this is a proposed contract, not a verified integration with it. Existing eligibility code rejects amounts outside approved offers; confirm whether an otherwise well-formed but out-of-offer second report should instead be accepted for dispute review. Offline/historical eligibility and mobile/photo verification are not implemented here. No database or shared configuration changes were made. No push/commit/merge was performed. Review with Adarsh before deployment.
