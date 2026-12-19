<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Tests;

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_CLI_TESTS')) {
    exit(1);
}
require_once __DIR__ . '/../../workflow/member2_adapter.php';
require_once __DIR__ . '/member2_doubles.php';

$member = new Boundary();
$asp = new Boundary('asp');
$refs = new D\DiscountReferences();

// A01–05, A16, A18–21, A27. Exercise the actual Member 2 library in both directions.
foreach ([[$member, $asp, 'asp_pending'], [$asp, $member, 'member_pending']] as [$starter, $joiner, $pending]) {
    $name = $starter->actor->entryMode . ' first';
    $store = new BridgeStore();
    $start = requestFor($starter);
    $first = $store->send($starter, $start);
    expect("$name start", 'ACCEPTED', $first['code']);
    expect("$name pending", $pending, $first['submission_status']);
    expect("$name new skips lookup", [], $store->lookups);
    expect("$name actor and codes", [
        ['account', ['id' => $starter->actor->userId, 'role' => strtolower($starter->actor->entryMode)]],
        ['membership', ['member_code' => 'M-TEST', 'card_number' => 'M-TEST']],
        ['provider', ['code' => 'ASP-TEST']],
    ], $store->pdo->queries);
    $ref = $first['purchase_reference'];
    expect("$name automatic number", true, $refs->acceptsPurchase($ref));
    expect("$name replay", replayOf($first), $store->send($starter, $start));
    expect("$name changed input", 'RETRY_CONFLICT',
        $store->send($starter, ['invoice_number' => 'OTHER'] + $start)['code']);
    expect("$name retries skip validation", 1, count($store->factsCalls));
    $join = ['invoice_number' => ' INV-2 '] + requestFor($joiner, $ref);
    $second = $store->send($joiner, $join);
    expect("$name join", 'ACCEPTED', $second['code']);
    expect("$name exact reference", $ref, $second['purchase_reference']);
    expect("$name single locked read", [$ref], $store->lookups);
    expect("$name distinct receipts", true, $refs->acceptsSubmission($first['reference_id'])
        && $refs->acceptsSubmission($second['reference_id']) && $first['reference_id'] !== $second['reference_id']);
    expect("$name complete", 'both_submitted', $second['submission_status']);
    expect("$name match", 'matched', $second['comparison']);
    expect("$name no automatic verification", 'pending', $second['verification_at_submission']);
    foreach (['member_entry' => 'member', 'asp_entry' => 'ASP'] as $slot => $role) {
        $row = $store->purchases[$ref][$slot];
        expect("$name $slot owner", true, D\discount_entry_belongs($store->purchases[$ref], $row, $role));
        expect("$name $slot invoice", $starter->actor->entryMode === $role ? null : 'INV-2', $row['invoice_number']);
        expect("$name $slot author", $role === 'member' ? '101' : '202', $row['entered_by']);
    }
    expect("$name join replay", replayOf($second), $store->send($joiner, $join));
    expect("$name replay avoids relock", [$ref], $store->lookups);
    expect("$name duplicate", 'DUPLICATE_SUBMISSION', $store->send($joiner, requestFor($joiner, $ref))['code']);
    expect("$name receipt count", 2, count($store->receipts));
    $separate = $store->send($starter, requestFor($starter));
    $independent = $store->send($joiner, requestFor($joiner));
    expect("$name separate starts", 3, count($store->purchases));
    expect("$name no implicit pairing", false, $separate['purchase_reference'] === $independent['purchase_reference']);
    expect("$name no unrelated hold", false, $store->purchases[$separate['purchase_reference']]['reconciliation_required']);
}

// A06–07, A26. These assertions describe the current policy, not final dispute rules.
$store = new BridgeStore();
$first = $store->send($member, requestFor($member));
$ref = $first['purchase_reference'];
$join = requestFor($asp, $ref);
expect('below fixture offer', 'INVALID_INPUT', $store->send($asp, ['discount_amount' => '8.99'] + $join)['code']);
$store->overrides = ['membership' => ['expiry_date' => '2000-01-01']];
expect('expired before join', 'INVALID_INPUT', $store->send($asp, $join)['code']);
$store->overrides = ['offer' => ['conditions_met' => false]];
expect('expired offer on join', 'INVALID_INPUT', $store->send($asp, $join)['code']);
expect('ineligible joins never look up purchase', [], $store->lookups);
expect('no second entry', null, $store->purchases[$ref]['asp_entry']);
expect('rejected attempt leaves missing role', 'ASP',
    D\evaluate_discount_reminder($store->purchases[$ref], null, 1060, 60, 1)['recipient_type']);
$store->overrides = [];
$report = ['discount_amount' => '9.990', 'bill_amount' => '0100.000'] + $join;
$second = $store->send($asp, $report);
expect('one paisa mismatch', 'mismatch', $second['comparison']);
expect('independent amount', '9.99', $store->factsCalls[array_key_last($store->factsCalls)][0]['discount_amount']);
expect('derived readback', ['100.00', '9.99', '90.01', '9.99'],
    array_values(D\discount_canonical_amounts($store->purchases[$ref]['asp_entry'])));
expect('first report preserved', '10.00', $store->purchases[$ref]['member_entry']['discount_amount']);
expect('no reminder after mismatch', false, D\evaluate_discount_reminder($store->purchases[$ref], null, 1060, 60, 1)['eligible']);
$store = new BridgeStore();
$ref = $store->send($asp, requestFor($asp))['purchase_reference'];
$differentBill = ['bill_amount' => '250', 'discount_amount' => '25'] + requestFor($member, $ref);
expect('ASP first different bill', 'mismatch', $store->send($member, $differentBill)['comparison']);
expect('ASP amount independent', '100.00', $store->purchases[$ref]['asp_entry']['bill_amount']);

// A08–10. Boundary and current_user_* must agree before resolving sensitive facts.
$store = new BridgeStore();
$req = requestFor($member);
foreach ([[null, null], [101, 'admin'], [202, 'asp'], [999, 'member']] as $i => [$id, $role]) {
    BridgeSession::$id = $id;
    BridgeSession::$role = $role;
    expect("identity mismatch $i", 'FORBIDDEN', $store->send($member, $req, false)['code']);
}
$other = new Boundary();
$other->actor = new D\DiscountParticipant(101, 'member', 55);
expect('profile mismatch', 'FORBIDDEN', $store->send($other, requestFor($other))['code']);
$store->pdo->active = false;
expect('disabled account', 'FORBIDDEN', $store->send($member, $req)['code']);
$store->pdo->active = true;
$store->pdo->partner = false;
expect('unknown ASP', 'INVALID_INPUT', $store->send($member, $req)['code']);
$store->pdo->members = [];
expect('unknown member', 'FORBIDDEN', $store->send($member, $req)['code']);
expect('no sensitive facts on auth failure', [], $store->factsCalls);
$store = new BridgeStore();
foreach ([
    ['member_code' => null], ['asp_code' => null], ['member_code' => str_repeat('X', 41)],
    ['asp_code' => str_repeat('A', 31)], ['bill_amount' => 100.0], ['discount_amount' => '10.001'],
    ['invoice_number' => str_repeat('é', 51)], ['invoice_number' => "INV\n2"],
] as $i => $bad) {
    expect("input rejected $i", 'INVALID_INPUT', $store->send($member, $bad + $req)['code']);
}
expect('A17 Unicode invoice 100 bytes', 'ACCEPTED',
    $store->send($member, ['invoice_number' => str_repeat('é', 50)] + $req)['code']);
expect('unknown reference', 'ASSOCIATION_UNRESOLVED', $store->send($asp, requestFor($asp, $refs->purchase()))['code']);
$store = new BridgeStore();
$clarify = ['action' => 'clarify', 'csrf_token' => $member->csrf, 'form_token' => $member->issue()];
expect('clarification short circuit', 'CLARIFICATION_REQUIRED', $store->send($member, $clarify)['code']);
expect('no transaction for clarification', 0, $store->attempts);
expect('no validation SQL for clarification', [], $store->pdo->queries);
expect('cannot inject mode', 'INVALID_INPUT', $store->send($member, ['purchase_mode' => 'existing'] + $req)['code']);
expect('cannot inject PDO', 'INVALID_INPUT', $store->send($member, ['pdo' => $store->pdo] + $req)['code']);
expect('cannot inject lookup', 'INVALID_INPUT', $store->send($member, ['resolve_purchase' => 'x'] + $req)['code']);
expect('CSRF before validation', 'FORBIDDEN', $store->send($member, ['csrf_token' => 'wrong'] + $req)['code']);
expect('no reads for injected requests', [], $store->pdo->queries);
$store->pdo->partner['id'] = '18446744073709551616';
expect('invalid counterpart ID', 'UNAVAILABLE', $store->send($member, $req)['code']);
expect('invalid counterpart cannot reach resolver', [], $store->factsCalls);

// A11–15. Authoritative card, service and package evidence must refer to this exact selection.
foreach ([
    ['membership', 'card_type', 'unknown', 'UNAVAILABLE'],
    ['membership', 'card_id', null, 'UNAVAILABLE'],
    ['membership', 'lookup_code', 'OTHER', 'UNAVAILABLE'],
    ['membership', 'member_id', 33, 'UNAVAILABLE'],
    ['membership', 'expiry_date', null, 'UNAVAILABLE'],
    ['membership', 'payment_verified', null, 'UNAVAILABLE'],
    ['membership', 'payment_verified', false, 'INVALID_INPUT'],
    ['membership', 'status', 'inactive', 'INVALID_INPUT'],
    ['membership', 'activation_date', '2999-01-01', 'INVALID_INPUT'],
    ['membership', 'allowed_category_ids', ['99'], 'INVALID_INPUT'],
    ['partner', 'id', 23, 'UNAVAILABLE'],
    ['partner', 'active', false, 'INVALID_INPUT'],
    ['offer', 'approved', false, 'INVALID_INPUT'],
    ['offer', 'conditions_met', null, 'UNAVAILABLE'],
    ['offer', 'max_percent', null, 'UNAVAILABLE'],
    ['offer', 'type', 'unsupported', 'INVALID_INPUT'],
    ['verified_context', 'service_delivered', 'unexpected', 'UNAVAILABLE'],
] as $i => [$category, $key, $value, $code]) {
    $store = new BridgeStore();
    $store->overrides = [$category => [$key => $value]];
    expect("evidence $i", $code, $store->send($member, $req)['code']);
    expect("no purchase for failed evidence $i", [], $store->purchases);
}
foreach (['H-TEST' => 'health', 'G-TEST' => 'gold'] as $card => $type) {
    $store = new BridgeStore();
    $context = ['card_number' => $card, 'service_delivered' => 'Test visit'];
    $request = ['service_delivered' => ' Test visit '] + $context + requestFor($asp);
    expect("$type no blind echo", 'UNAVAILABLE', $store->send($asp, $request)['code']);
    expect("$type requested values", $context, $store->factsCalls[0][1]);
    $store->overrides = ['membership' => ['card_type' => $type], 'verified_context' => $context];
    $ok = $store->send($asp, $request);
    expect("$type evidence accepted", 'ACCEPTED', $ok['code']);
    expect("$type context readback", $context + [
        'card_id' => '90', 'card_type' => $type, 'package_id' => 'P2', 'category_id' => '3', 'offer_id' => 'O1',
    ], $store->purchases[$ok['purchase_reference']]['asp_entry']['context']);
    $store->readbackOverrides = ['offer_id' => 'O2'];
    expect("$type storage drift", 'UNAVAILABLE',
        $store->send($member, $context + requestFor($member, $ok['purchase_reference']))['code']);
    expect("$type drift rolls back", null, $store->purchases[$ok['purchase_reference']]['member_entry']);
    $store->readbackOverrides = [];
    expect("$type different card", 'UNAVAILABLE',
        $store->send($member, ['card_number' => 'OTHER'] + $context + requestFor($member))['code']);
}

// A22–24. Simulate rollback, a competing writer, stale/foreign association and trigger drift.
$store = new BridgeStore();
$store->purchaseCollisions = 1;
$a = $store->send($member, $req);
expect('retry after purchase collision', 'ACCEPTED', $a['code']);
expect('revalidate on retry', 2, count($store->factsCalls));
$ref = $a['purchase_reference'];
$join = requestFor($asp, $ref);
$original = $store->purchases[$ref];
foreach ([
    ['member_id' => 88], ['asp_id' => 44], ['asp_id' => null],
    ['purchase_reference' => $refs->purchase()], ['purchase_id' => null],
] as $i => $change) {
    $store->purchases[$ref] = $change + $original;
    expect("wrong association $i", 'ASSOCIATION_UNRESOLVED', $store->send($asp, $join)['code']);
}
$store->purchases[$ref] = ['reconciliation_required' => true] + $original;
expect('held purchase', 'RECONCILIATION_REQUIRED', $store->send($asp, $join)['code']);
$store->purchases[$ref] = $original;
$store->purchases[$ref]['member_entry']['status'] = 'verified';
expect('one-sided review', 'REVIEW_REQUIRED', $store->send($asp, $join)['code']);
$store->purchases[$ref] = $original;
$store->readbackOverrides = ['payable_amount' => '89.99'];
expect('trigger discrepancy', 'UNAVAILABLE', $store->send($asp, $join)['code']);
expect('readback failure rolled back', $original, $store->purchases[$ref]);
$store->readbackOverrides = [];
$store->lookups = [];
$store->submissionCollisions = 1;
$store->competingCommit = static function () use ($store, $ref): void {
    $store->purchases[$ref]['reconciliation_required'] = true;
};
expect('fresh hold after competing commit', 'RECONCILIATION_REQUIRED', $store->send($asp, $join)['code']);
expect('fresh lock on each attempt', [$ref, $ref, $ref], $store->lookups);
expect('no stale receipt', 1, count($store->receipts));
$store->purchases[$ref] = $original;
$store->competingCommit = static function () use ($store, $asp, $join): void {
    expect('concurrent winner', 'ACCEPTED', $store->send($asp, $join)['code']);
};
expect('same-token competing join', 'REPLAYED', $store->send($asp, $join)['code']);
expect('two receipts only', 2, count($store->receipts));
$store = new BridgeStore();
$ref = $store->send($asp, requestFor($asp))['purchase_reference'];
$store->competingCommit = static function () use ($store, $member, $ref): void {
    expect('other token wins', 'ACCEPTED', $store->send($member, requestFor($member, $ref))['code']);
};
expect('race with distinct token', 'DUPLICATE_SUBMISSION', $store->send($member, requestFor($member, $ref))['code']);
expect('one per side after competing claims', 2, count($store->receipts));

// A25 and infrastructure failures. Do not replace the real validator to test envelope errors.
foreach ([
    [], ['ok' => true, 'errors' => [], 'data' => []], ['ok' => true, 'errors' => [], 'data' => null],
    ['ok' => 1, 'errors' => [], 'data' => []], ['ok' => false, 'errors' => [], 'data' => null],
    ['ok' => false, 'errors' => ['unknown' => 'private'], 'data' => null],
    ['ok' => false, 'errors' => ['authorization' => []], 'data' => null],
    ['ok' => false, 'errors' => ['member_code' => 'private'], 'data' => []],
] as $i => $response) {
    $code = null;
    try {
        D\member2_validation_data($response);
    } catch (D\SubmissionRejected $error) {
        $code = $error->getMessage();
    }
    expect("malformed envelope $i", 'UNAVAILABLE', $code);
}
$store = new BridgeStore();
$adapter = new D\Member2DiscountValidator($store->facts(...));
expect('no transactional store', D\discount_failure('UNAVAILABLE'),
    D\submit_discount($req, $member, $adapter, new MemoryStore()));
foreach (['missing', 'denied', 'exception', 'lost', 'pdo', 'offline', 'lookup'] as $fault) {
    $store = new BridgeStore();
    $store->fault = $fault;
    $store->pdo->throw = $fault === 'pdo';
    $store->offline = $fault === 'offline';
    $store->throwOnLock = $fault === 'lookup';
    $request = $fault === 'lookup' ? requestFor($member, $refs->purchase()) : $req;
    expect("safe error $fault", D\discount_failure($fault === 'denied' ? 'INVALID_INPUT' : 'UNAVAILABLE'),
        $store->send($member, $request));
    expect("no receipt $fault", [], $store->receipts);
    expect("rollback $fault", 1, $store->rollbacks);
}
