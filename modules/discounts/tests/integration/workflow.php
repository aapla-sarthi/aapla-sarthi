<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Tests;

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_CLI_TESTS')) {
    exit(1);
}
$member = new Boundary();
$asp = new Boundary('asp');
$validator = new ValidationDouble();
$store = new MemoryStore();
$refs = new D\DiscountReferences();

$request = requestFor($member);
expect('all adapters missing', 'UNAVAILABLE', D\submit_discount($request)['code']);
expect('missing identity adapter', 'UNAVAILABLE', D\submit_discount($request, null, $validator, $store)['code']);
expect('missing validation', 'UNAVAILABLE', D\submit_discount($request, $member, null, $store)['code']);
expect('missing storage', 'UNAVAILABLE', D\submit_discount($request, $member, $validator)['code']);
$denied = new Boundary();
$deniedRequest = requestFor($denied);
$denied->post = false;
expect('POST required', 'INVALID_REQUEST', D\submit_discount($deniedRequest, $denied, $validator, $store)['code']);
$denied->post = true;
$denied->actor = null;
expect('guest refused', 'FORBIDDEN', D\submit_discount($deniedRequest, $denied, $validator, $store)['code']);
foreach ([
    ['csrf_token' => 'incorrect'], ['csrf_token' => null], ['csrf_token' => $request['form_token']],
    ['form_token' => 'invalid'], ['form_token' => str_repeat('0', 64)], ['form_token' => null],
] as $i => $override) {
    expect("security boundary $i", 'FORBIDDEN', D\submit_discount($override + $request, $member, $validator, $store)['code']);
}
foreach ([
    ['role' => 'asp'], ['entry_mode' => 'ASP'], ['entered_by' => 101], ['member_id' => 11],
    ['asp_id' => 22], ['status' => 'verified'], ['payable_amount' => '90.00'],
    ['invoice_number' => str_repeat('a', 101)], ['invoice_number' => []], ['bill_amount' => -1],
    ['discount_amount' => '1.005'], ['bill_amount' => 11.0], ['bill_amount' => null],
    ['bill_amount' => '0', 'discount_amount' => '0'], ['discount_amount' => '100.01'], ['discount_amount' => '-0.01'],
] as $i => $override) {
    expect("invalid or untrusted field $i", 'INVALID_INPUT', D\submit_discount($override + $request, $member, $validator, $store)['code']);
}
foreach ([
    ['action' => 'join'], ['action' => 'automatic'], ['purchase_reference' => $refs->purchase()],
    ['action' => 'join', 'purchase_reference' => 'bad'],
] as $i => $override) {
    expect("explicit purchase intent $i", 'ASSOCIATION_UNRESOLVED', D\submit_discount($override + $request, $member, $validator, $store)['code']);
}
expect('no validation for invalid requests', 0, $validator->calls);
expect('no transactions for invalid requests', 0, $store->attempts);
$validator->eligible = false;
expect('eligibility refused', 'INVALID_INPUT', D\submit_discount($request, $member, $validator, $store)['code']);
$validator->eligible = true;
$invalidValidator = clone $validator;
$invalidValidator->values['bill_amount'] = '999';
expect('inconsistent validation output', 'INVALID_INPUT', D\submit_discount($request, $member, $invalidValidator, $store)['code']);
$other = new Boundary();
$other->actor = new D\DiscountParticipant(333, 'member', 33);
expect('initiator profile mismatch', 'FORBIDDEN', D\submit_discount(requestFor($other), $other, $validator, $store)['code']);
expect('validation failures leave no purchases', [], $store->purchases);
foreach (['card_number', 'service_delivered'] as $field) {
    $form = [$field => 'example'] + requestFor($asp);
    expect("no silent loss of $field", 'UNAVAILABLE', D\submit_discount($form, $asp, $validator, $store)['code']);
    expect("$field passed to validation", 'example', $validator->lastDetails[$field]);
    expect("no $field write on incomplete validation", [], $store->purchases);
}
$context = ['service_delivered' => 'test service', 'card_number' => 'G-TEST'];
$validatedContext = clone $validator;
$validatedContext->values += $context;
expect('validated context supported by adapter', 'ACCEPTED',
    D\submit_discount($context + requestFor($asp), $asp, $validatedContext, $store)['code']);

foreach ([[$member, $asp, 'asp_pending', 'ASP'], [$asp, $member, 'member_pending', 'member']] as [$first, $second, $state, $missing]) {
    $store = new MemoryStore();
    $validator = new ValidationDouble();
    $start = requestFor($first);
    $a = D\submit_discount($start, $first, $validator, $store);
    $label = $first->actor->entryMode . ' first';
    expect("$label accepted", 'ACCEPTED', $a['code']);
    expect("$label progress", $state, $a['submission_status']);
    expect("$label missing", $missing, $a['missing_party']);
    expect("$label not compared", 'unresolved', $a['comparison']);
    expect("$label initiation", 'initiated', $a['association']);
    expect("$label valid purchase reference", true, $refs->acceptsPurchase($a['purchase_reference']));
    expect("$label valid receipt", true, $refs->acceptsSubmission($a['reference_id']));
    $ref = $a['purchase_reference'];
    $row = $store->purchases[$ref]['member_entry'] ?? $store->purchases[$ref]['asp_entry'];
    expect("$label optional invoice", null, $row['invoice_number']);
    expect("$label trusted user", $first->actor->userId, $row['entered_by']);
    expect("$label mode", $first->actor->entryMode, $row['entry_mode']);
    expect("$label pending review", 'pending', $row['status']);
    expect("$label single-side FK", true, ($row['member_id'] === null) !== ($row['asp_id'] === null));
    expect("$label reminder destination", $missing, D\evaluate_discount_reminder($store->purchases[$ref], null, 1010, 10, 1)['recipient_type']);

    $retry = ['bill_amount' => '100.00', 'invoice_number' => ' '] + $start;
    // A replay returns immutable acknowledgement fields only, never stale purchase state.
    $firstReplay = replayOf($a);
    expect("$label identical retry", $firstReplay, D\submit_discount($retry, $first, $validator, $store));
    expect("$label retry avoids revalidation", 1, $validator->calls);
    foreach ([
        ['bill_amount' => '200.00'], ['invoice_number' => 'changed'], ['service_delivered' => 'changed'],
        ['card_number' => 'changed'], ['asp_code' => 'another'], ['action' => 'join', 'purchase_reference' => $ref],
    ] as $i => $change) {
        expect("$label changed retry $i", 'RETRY_CONFLICT', D\submit_discount($change + $start, $first, $validator, $store)['code']);
    }
    expect("$label token reused by opposite role", 'FORBIDDEN', D\submit_discount($start, $second, $validator, $store)['code']);
    expect("$label other account cannot recover receipt", 'FORBIDDEN', D\submit_discount($start, $other, $validator, $store)['code']);
    expect("$label same role with new token", 'DUPLICATE_SUBMISSION', D\submit_discount(requestFor($first, $ref), $first, $validator, $store)['code']);
    expect("$label one accepted request so far", 1, count($store->receipts));

    $join = ['invoice_number' => 'INV-TEST'] + requestFor($second, $ref);
    $b = D\submit_discount($join, $second, $validator, $store);
    expect("$label other party succeeds", 'ACCEPTED', $b['code']);
    expect("$label second party receives no first entry inputs", false, isset($validator->lastDetails['member_entry']) || isset($validator->lastDetails['asp_entry']));
    expect("$label one shared purchase reference", $ref, $b['purchase_reference']);
    expect("$label independent receipt", true, $b['reference_id'] !== $a['reference_id']);
    expect("$label completed", 'both_submitted', $b['submission_status']);
    expect("$label associated", 'joined', $b['association']);
    expect("$label no missing party", null, $b['missing_party']);
    expect("$label agreement", 'matched', $b['comparison']);
    expect("$label remains pending", 'pending', $b['verification_at_submission']);
    expect("$label one purchase", 1, count($store->purchases));
    expect("$label two receipts", 2, count($store->receipts));
    $saved = $store->purchases[$ref];
    $joined = $second->actor->entryMode === 'member' ? $saved['member_entry'] : $saved['asp_entry'];
    expect("$label supplied invoice preserved", 'INV-TEST', $joined['invoice_number']);
    expect("$label no reminder after join", false, D\evaluate_discount_reminder($saved, null, 1060, 10, 1)['eligible']);
    expect("$label first receipt preserved", $firstReplay, D\submit_discount($start, $first, $validator, $store));
    expect("$label second receipt preserved", replayOf($b), D\submit_discount($join, $second, $validator, $store));
    expect("$label no private response fields", [], array_diff(array_keys($b), [
        'success', 'code', 'purchase_reference', 'reference_id', 'submission_status',
        'missing_party', 'comparison', 'association', 'verification_at_submission',
    ]));
}

$store = new MemoryStore();
$validator = new ValidationDouble();
$initial = D\submit_discount(requestFor($member), $member, $validator, $store);
$ref = $initial['purchase_reference'];
$join = requestFor($asp, $ref);
$invalidRef = D\submit_discount(requestFor($asp, $refs->purchase()), $asp, $validator, $store);
expect('correct format but unknown reference', 'ASSOCIATION_UNRESOLVED', $invalidRef['code']);
$wrongAsp = new Boundary('asp');
$wrongAsp->actor = new D\DiscountParticipant(203, 'asp', 23);
$wrongPair = clone $validator;
$wrongPair->values['asp_id'] = 23;
expect('possession is insufficient', $invalidRef, D\submit_discount(requestFor($wrongAsp, $ref), $wrongAsp, $wrongPair, $store));
$wrongPair->values['asp_id'] = 22;
$wrongPair->values['member_id'] = 12;
expect('inconsistent other party', $invalidRef, D\submit_discount($join, $asp, $wrongPair, $store));
expect('invalid joins create no receipts', 1, count($store->receipts));
$copy = $store->purchases[$ref];
foreach (['verified', 'rejected', 'unknown'] as $review) {
    $store->purchases[$ref]['member_entry']['status'] = $review;
    expect("refuse unapproved transition $review", 'REVIEW_REQUIRED', D\submit_discount($join, $asp, $validator, $store)['code']);
}
$store->purchases[$ref] = $copy;
$store->purchases[$ref]['member_entry']['purchase_id'] = '111';
expect('inconsistent stored link', $invalidRef, D\submit_discount($join, $asp, $validator, $store));
$store->purchases[$ref] = $copy;
$validator->values['discount_amount'] = '9.99';
$validator->values['payable_amount'] = '90.01';
$validator->values['discount_percent'] = '9.99';
$mismatch = D\submit_discount(['discount_amount' => '9.99'] + $join, $asp, $validator, $store);
expect('one-paisa discrepancy', 'mismatch', $mismatch['comparison']);
expect('conflict still has two entries', 'both_submitted', $mismatch['submission_status']);
expect('conflict never auto verifies', 'pending', $mismatch['verification_at_submission']);
expect('member original untouched', '10.00', $store->purchases[$ref]['member_entry']['discount_amount']);
expect('ASP original retained', '9.99', $store->purchases[$ref]['asp_entry']['discount_amount']);

$store = new MemoryStore();
$validator = new ValidationDouble();
for ($i = 1; $i <= 2; $i++) {
    $a = D\submit_discount(requestFor($member), $member, $validator, $store);
    $b = D\submit_discount(requestFor($asp, $a['purchase_reference']), $asp, $validator, $store);
    expect("identical legitimate purchase $i", 'matched', $b['comparison']);
}
expect('two independent completed purchases', 2, count($store->purchases));
expect('four independent receipts', 4, count($store->receipts));

// Each initiate explicitly confirms a different purchase, even for the same pair.
foreach ([[$member, $asp], [$asp, $member]] as [$first, $second]) {
    $store = new MemoryStore();
    $label = $first->actor->entryMode . ' first, overlapping';
    $otherBill = clone $validator;
    $otherBill->values = array_replace($otherBill->values, [
        'bill_amount' => '250.00', 'discount_amount' => '25.00', 'payable_amount' => '225.00',
    ]);
    $different = ['bill_amount' => '250', 'discount_amount' => '25', 'invoice_number' => 'ALT'];
    $a = D\submit_discount(requestFor($first), $first, $validator, $store);
    $b = D\submit_discount(requestFor($second), $second, $validator, $store);
    $c = D\submit_discount($different + requestFor($second), $second, $otherBill, $store);
    expect("$label three independent purchases", 3, count($store->purchases));
    expect("$label identical amount without invoice", 'initiated', $b['association']);
    expect("$label different amount", 'initiated', $c['association']);
    expect("$label same amounts never auto pair", 'unresolved', $b['comparison']);
    foreach ($store->purchases as $row) {
        expect("$label no automatic holds", false, $row['reconciliation_required']);
        expect("$label each pending reminder remains eligible", true,
            D\evaluate_discount_reminder($row, null, 1120, 60, 1)['eligible']);
    }
    $attempts = $store->attempts;
    $uncertain = ['action' => 'clarify'] + array_intersect_key(requestFor($first), array_flip(['csrf_token', 'form_token']));
    expect("$label unclear purchase", 'CLARIFICATION_REQUIRED',
        D\submit_discount($uncertain, $first, $validator, $store)['code']);
    expect("$label clarification creates no transaction", $attempts, $store->attempts);
    expect("$label clarification preserves entries", 3, count($store->receipts));
    // A trusted, external review flags exactly B. No browser request can assign holds.
    $store->purchases[$b['purchase_reference']]['reconciliation_required'] = true;
    $held = D\submit_discount(requestFor($first, $b['purchase_reference']), $first, $validator, $store);
    expect("$label targeted hold stops join", 'RECONCILIATION_REQUIRED', $held['code']);
    expect("$label targeted hold stops reminder", false,
        D\evaluate_discount_reminder($store->purchases[$b['purchase_reference']], null, 1120, 60, 1)['eligible']);
    $joinA = D\submit_discount(requestFor($second, $a['purchase_reference']), $second, $validator, $store);
    expect("$label explicitly joining A", 'ACCEPTED', $joinA['code']);
    expect("$label C still eligible", true,
        D\evaluate_discount_reminder($store->purchases[$c['purchase_reference']], null, 1120, 60, 1)['eligible']);
    $joinC = D\submit_discount($different + requestFor($first, $c['purchase_reference']), $first, $otherBill, $store);
    expect("$label explicitly joining C", 'ACCEPTED', $joinC['code']);
    expect("$label only targeted entry held", [false, true, false], array_column($store->purchases, 'reconciliation_required'));
    expect("$label exactly five independent entries", 5, count($store->receipts));
}

foreach (['purchaseCollisions', 'submissionCollisions'] as $fault) {
    $store = new MemoryStore();
    $store->$fault = 1;
    $request = requestFor($member);
    $success = D\submit_discount($request, $member, $validator, $store);
    expect("$fault recovered", 'ACCEPTED', $success['code']);
    expect("$fault restarted transaction", 2, $store->attempts);
    expect("$fault no orphan purchase", 1, count($store->purchases));
    expect("$fault preserved retry token", true, isset($store->receipts[$request['form_token']]));
    $store = new MemoryStore();
    $store->$fault = 10;
    $policy = new D\DiscountReferences('A', 'B', 2);
    expect("$fault bounded failure", 'UNAVAILABLE', D\submit_discount($request, $member, $validator, $store, $policy)['code']);
    expect("$fault bounded attempts", 2, $store->attempts);
    expect("$fault rollback each attempt", 2, $store->rollbacks);
    expect("$fault no incomplete purchases", [], $store->purchases);
}
foreach (['failSave', 'declineSave', 'failCommit'] as $fault) {
    $store = new MemoryStore();
    $store->$fault = true;
    $result = D\submit_discount(requestFor($member), $member, $validator, $store);
    expect("$fault safe response", [
        'success' => false, 'code' => 'UNAVAILABLE',
        'message' => 'Submission unavailable. Check your receipt before retrying the same request.',
    ], $result);
    expect("$fault no blind retry", 1, $store->attempts);
    expect("$fault discards receipt", [], $store->receipts);
    expect("$fault no orphaned purchase", [], $store->purchases);
}
$store = new MemoryStore();
$race = requestFor($member);
$store->competingCommit = static function () use ($race, $member, $validator, $store): void {
    expect('independent winner commits once', 'ACCEPTED', D\submit_discount($race, $member, $validator, $store)['code']);
};
$winner = D\submit_discount($race, $member, $validator, $store);
expect('simulated loser rolled back before retry', 1, $store->rollbacks);
expect('simulated winning retry recovered', 'REPLAYED', $winner['code']);
expect('simulated race one receipt', 1, count($store->receipts));
$store = new MemoryStore();
$store->loseAcknowledgement = true;
$retry = requestFor($asp);
expect('uncertain commit never acknowledges early', 'UNAVAILABLE', D\submit_discount($retry, $asp, $validator, $store)['code']);
expect('caller recovers saved acknowledgement', 'REPLAYED', D\submit_discount($retry, $asp, $validator, $store)['code']);
expect('lost acknowledgement one receipt', 1, count($store->receipts));
$store = new MemoryStore();
$start = D\submit_discount(requestFor($member), $member, $validator, $store);
$ref = $start['purchase_reference'];
$store->failSave = true;
expect('independent initiation failure', 'UNAVAILABLE', D\submit_discount(requestFor($asp), $asp, $validator, $store)['code']);
expect('separate failed start leaves existing purchase untouched', false, $store->purchases[$ref]['reconciliation_required']);
expect('failed join rolls back', 'UNAVAILABLE', D\submit_discount(requestFor($asp, $ref), $asp, $validator, $store)['code']);
expect('no partial second entry', null, $store->purchases[$ref]['asp_entry']);
expect('original submission survives', $start['reference_id'], $store->purchases[$ref]['member_entry']['reference_id']);
$store->failSave = false;
$store->submissionCollisions = 1;
$joined = D\submit_discount(requestFor($asp, $ref), $asp, $validator, $store);
expect('collision on join preserves original purchase', $ref, $joined['purchase_reference']);
expect('collision on join completes once', 2, count($store->receipts));
$store = new MemoryStore();
$request = requestFor($member);
Entropy::$failure = 'exception';
try {
    $failure = D\submit_discount($request, $member, $validator, $store);
    expect('generation failure mapped', 'UNAVAILABLE', $failure['code']);
    expect('generation failure private', false, str_contains(json_encode($failure), 'private entropy'));
    expect('generation failure atomic', [], $store->purchases);
} finally {
    Entropy::$failure = null;
}

// A syntactically valid token is insufficient. Grants bind account, role, profile and session.
$owner = new Boundary();
$validActor = $owner->actor;
$store = new MemoryStore();
$validator = new ValidationDouble();
$issued = requestFor($owner);
$tokens = [
    'never issued' => ['form_token' => $refs->formToken()],
    'other issuer' => ['form_token' => requestFor($asp)['form_token']],
];
foreach ($tokens as $name => $override) {
    expect("refuse $name", 'FORBIDDEN', D\submit_discount($override + $issued, $owner, $validator, $store)['code']);
}
foreach ([
    'different account' => new D\DiscountParticipant(999, 'member', 11),
    'different profile' => new D\DiscountParticipant(101, 'member', 88),
    'different role' => new D\DiscountParticipant(101, 'asp', 11),
] as $name => $identity) {
    $owner->actor = $identity;
    expect("refuse $name", 'FORBIDDEN', D\submit_discount($issued, $owner, $validator, $store)['code']);
}
$owner->actor = $validActor;
$owner->session++;
expect('changed session refuses old grant', 'FORBIDDEN', D\submit_discount($issued, $owner, $validator, $store)['code']);
$issued = requestFor($owner);
$owner->now += 60;
expect('expired token cannot start', 'FORBIDDEN', D\submit_discount($issued, $owner, $validator, $store)['code']);
expect('grant failures never touch storage', 0, $store->attempts);
expect('grant failures never touch validation', 0, $validator->calls);
$issued = requestFor($owner);
$owner->csrf = $issued['form_token'];
expect('even a valid CSRF must differ from form token', 'FORBIDDEN',
    D\submit_discount(['csrf_token' => $owner->csrf] + $issued, $owner, $validator, $store)['code']);
$owner->csrf = $issued['csrf_token'];
$ack = D\submit_discount($issued, $owner, $validator, $store);
expect('current grant accepted', 'ACCEPTED', $ack['code']);
$owner->csrf = 'rotated-test-csrf';
expect('old CSRF invalid on retry', 'FORBIDDEN', D\submit_discount($issued, $owner, $validator, $store)['code']);
$rotated = ['csrf_token' => $owner->csrf] + $issued;
expect('rotated CSRF preserves request identity', replayOf($ack), D\submit_discount($rotated, $owner, $validator, $store));
$owner->now += 60;
expect('expired grant cannot replay receipt', 'FORBIDDEN', D\submit_discount($rotated, $owner, $validator, $store)['code']);
expect('expired retry kept original only', 1, count($store->receipts));

$clarify = ['action' => 'clarify'] + array_intersect_key(requestFor($member), array_flip(['csrf_token', 'form_token']));
expect('clarification protected by identity', 'FORBIDDEN', D\submit_discount($clarify, $asp, $validator, $store)['code']);
expect('clarification cannot target a hold', 'INVALID_REQUEST',
    D\submit_discount(['reconciliation_required' => true] + $clarify, $member, $validator, $store)['code']);
expect('browser cannot clear a hold', 'INVALID_INPUT',
    D\submit_discount(['reconciliation_required' => false] + requestFor($member), $member, $validator, $store)['code']);
expect('clarification cannot change any records', 1, count($store->receipts));

// Simulate a fresh lock read seeing the winning join after an earlier miss, in both orders.
foreach ([[$member, $asp], [$asp, $member]] as [$first, $second]) {
    $store = new MemoryStore();
    $label = $first->actor->entryMode . ' first, stored pair';
    $start = requestFor($first);
    $a = D\submit_discount($start, $first, $validator, $store);
    $firstKey = $first->actor->entryMode === 'member' ? 'member_entry' : 'asp_entry';
    $otherKey = $firstKey === 'member_entry' ? 'asp_entry' : 'member_entry';
    // Model a pending purchase and retry record issued with the original prefixed format.
    $ref = 'PUR-' . str_repeat('a', 32);
    $legacyReceipt = 'SUB-' . str_repeat('b', 32);
    $store->purchases[$ref] = $store->purchases[$a['purchase_reference']];
    unset($store->purchases[$a['purchase_reference']]);
    $store->purchases[$ref]['purchase_reference'] = $ref;
    $store->purchases[$ref][$firstKey]['reference_id'] = $legacyReceipt;
    $oldReceipt = $store->receipts[$start['form_token']];
    $store->receipts[$start['form_token']] = new D\DiscountReceipt($oldReceipt->requestDigest, $ref, $legacyReceipt);
    $a = ['purchase_reference' => $ref, 'reference_id' => $legacyReceipt] + $a;
    $original = $store->purchases[$ref];
    $join = requestFor($second, $ref);

    // Merged Admin permits one-sided review. Acceptance policy remains a team decision.
    foreach (['verified', 'rejected', 'unknown'] as $state) {
        $store->purchases[$ref][$firstKey]['status'] = $state;
        expect("$label $state prevents late join", 'REVIEW_REQUIRED', D\submit_discount($join, $second, $validator, $store)['code']);
        expect("$label $state suppresses reminder", false,
            D\evaluate_discount_reminder($store->purchases[$ref], null, 1060, 60, 1)['eligible']);
    }

    // Our proposed ordinary path defers review. This fixture never performs an Admin action.
    $store->purchases[$ref] = $original;
    expect("$label pending remains remindable", true, D\evaluate_discount_reminder($original, null, 1060, 60, 1)['eligible']);
    foreach (['member_id', 'asp_id'] as $field) {
        $store->purchases[$ref] = [$field => null] + $original;
        expect("$label missing $field cannot join", 'ASSOCIATION_UNRESOLVED',
            D\submit_discount($join, $second, $validator, $store)['code']);
    }
    $store->purchases[$ref] = $original;
    unset($store->purchases[$ref][$otherKey]);
    expect("$label omitted slot is not empty", 'ASSOCIATION_UNRESOLVED', D\submit_discount($join, $second, $validator, $store)['code']);
    $store->purchases[$ref] = ['reconciliation_required' => 0] + $original;
    expect("$label missing Boolean clearance", 'ASSOCIATION_UNRESOLVED', D\submit_discount($join, $second, $validator, $store)['code']);
    $store->purchases[$ref] = $original;
    foreach (['discount_amount' => '10.0', 'payable_amount' => null, 'discount_percent' => 10] as $field => $value) {
        $store->purchases[$ref][$firstKey][$field] = $value;
        expect("$label rejects noncanonical stored $field", 'UNAVAILABLE',
            D\submit_discount($join, $second, $validator, $store)['code']);
        $store->purchases[$ref] = $original;
    }
    $rotatedRefs = new D\DiscountReferences('ORD', 'REC');
    $b = D\submit_discount($join, $second, $validator, $store, $rotatedRefs);
    expect("$label valid old reference joins", 'ACCEPTED', $b['code']);
    expect("$label both present before review", 'both_submitted', $b['submission_status']);
    expect("$label matched still pending", 'pending', $b['verification_at_submission']);
    expect("$label fresh submission uses six letters and digits", 1, preg_match('/\AS[2-9][2-9A-HJKM-NP-Z]{4}\z/', $b['reference_id']));
    expect("$label receipt has only immutable facts", ['requestDigest', 'purchaseReference', 'submissionReference'],
        array_keys(get_object_vars($store->receipts[$start['form_token']])));
    expect("$label replay preserves legacy references", replayOf($a), D\submit_discount($start, $first, $validator, $store, $rotatedRefs));

    $store->missFirstReceipt = true;
    $reads = $store->receiptReads;
    expect("$label recheck recovers winner", replayOf($b), D\submit_discount($join, $second, $validator, $store, $rotatedRefs));
    expect("$label recheck reads again", 2, $store->receiptReads - $reads);
    $store->missFirstReceipt = true;
    expect("$label different content on recheck", 'RETRY_CONFLICT', D\submit_discount(
        ['invoice_number' => 'different'] + $join, $second, $validator, $store, $rotatedRefs
    )['code']);
    expect("$label recovery preserves two entries", 2, count($store->receipts));

    // Current state changes cannot be reported as historical state during a retry.
    foreach (['member_entry', 'asp_entry'] as $key) {
        $store->purchases[$ref][$key]['status'] = 'verified';
    }
    foreach ([$member, $asp] as $role) {
        expect("$label duplicate priority " . $role->actor->entryMode, 'DUPLICATE_SUBMISSION',
            D\submit_discount(requestFor($role, $ref), $role, $validator, $store, $rotatedRefs)['code']);
    }
    $store->purchases[$ref][$firstKey]['invoice_number'] = 'corrected';
    expect("$label original ack after correction", replayOf($a), D\submit_discount($start, $first, $validator, $store));
    expect("$label original grant cannot change invoice", 'RETRY_CONFLICT', D\submit_discount(
        ['invoice_number' => 'corrected'] + $start, $first, $validator, $store
    )['code']);
    $separate = requestFor($first);
    $store->receipts[$separate['form_token']] = $store->receipts[$start['form_token']];
    expect("$label receipt also bound to original token", 'RETRY_CONFLICT',
        D\submit_discount($separate, $first, $validator, $store)['code']);
    $old = $store->receipts[$start['form_token']];
    $store->receipts[$start['form_token']] = new D\DiscountReceipt($old->requestDigest, 'malformed', $old->submissionReference);
    expect("$label corrupt receipt fails closed", 'UNAVAILABLE', D\submit_discount($start, $first, $validator, $store)['code']);
}

$store = new MemoryStore();
$race = requestFor($member);
$store->competingCommit = static function () use ($race, $member, $validator, $store): void {
    expect('original attempt rolled back before competing commit', 1, $store->rollbacks);
    expect('no orphan before competing commit', [], $store->purchases);
    $winner = D\submit_discount(['invoice_number' => 'winner'] + $race, $member, $validator, $store);
    expect('different request wins race', 'ACCEPTED', $winner['code']);
};
expect('conflicting loser never replays winner', 'RETRY_CONFLICT', D\submit_discount($race, $member, $validator, $store)['code']);
expect('conflicting loser left no extra purchase', 1, count($store->purchases));
expect('loser write and conflicting retry both rolled back', 2, $store->rollbacks);
expect('race has just one durable acknowledgement in the double', 1, count($store->receipts));

// Member 2 data and stored trigger values are independent fixtures.
foreach (['member_id', 'asp_id'] as $field) {
    foreach ([null, '0', '01', false] as $i => $value) {
        $store = new MemoryStore();
        $broken = clone $validator;
        $broken->values[$field] = $value;
        expect("require trusted $field $i", 'UNAVAILABLE', D\submit_discount(requestFor($member), $member, $broken, $store)['code']);
        expect("invalid $field $i creates nothing", [], $store->purchases);
    }
}
foreach ([
    ['payable_amount' => '89.99'], ['discount_percent' => '10.01'], ['discount_percent' => '999.00'],
    ['payable_amount' => '89.999'], ['discount_percent' => '10.001'], ['payable_amount' => 90.00],
    ['payable_amount' => '90.0'], ['discount_percent' => '100000.00'],
] as $i => $changes) {
    $store = new MemoryStore();
    $broken = clone $validator;
    $broken->values = $changes + $broken->values;
    expect("inconsistent calculation $i rejected", 'UNAVAILABLE',
        D\submit_discount(requestFor($member), $member, $broken, $store)['code']);
    expect("calculation $i no receipt", [], $store->receipts);
    expect("calculation $i no orphan", [], $store->purchases);
}
$store = new MemoryStore();
$initial = D\submit_discount(requestFor($member), $member, $validator, $store);
$ref = $initial['purchase_reference'];
$join = ['bill_amount' => '0100.000', 'discount_amount' => '10.000'] + requestFor($asp, $ref);
foreach ([
    ['payable_amount' => '89.99'], ['discount_percent' => '10.01'], ['bill_amount' => '100.01'],
    ['discount_amount' => '10.0'], ['payable_amount' => 90], ['discount_percent' => null],
] as $i => $changes) {
    $store->readbackOverrides = $changes;
    $result = D\submit_discount($join, $asp, $validator, $store);
    expect("bad readback $i rolls back", 'UNAVAILABLE', $result['code']);
    expect("bad readback $i no misleading comparison", false, isset($result['comparison']));
    expect("bad readback $i preserves original", null, $store->purchases[$ref]['asp_entry']);
    expect("bad readback $i no receipt", 1, count($store->receipts));
}
$store->readbackOverrides = [];
expect('equivalent inputs agree after verified storage', 'matched', D\submit_discount($join, $asp, $validator, $store)['comparison']);
$stored = $store->purchases[$ref]['asp_entry'];
foreach (['bill_amount' => '100.00', 'discount_amount' => '10.00', 'payable_amount' => '90.00', 'discount_percent' => '10.00'] as $key => $value) {
    expect("stored canonical $key", $value, $stored[$key]);
}

$store = new MemoryStore();
foreach (['card_number', 'service_delivered'] as $field) {
    foreach (['', '  ', false, [], null, 'unrelated'] as $i => $bad) {
        $broken = clone $validatedContext;
        $broken->values[$field] = $bad;
        expect("invalid validated context $field $i", 'UNAVAILABLE', D\submit_discount(
            $context + requestFor($member), $member, $broken, $store
        )['code']);
    }
    foreach (["\0x", "\u{00A0}", "\xFF", []] as $i => $bad) {
        expect("malformed entry $field $i", 'INVALID_INPUT', D\submit_discount(
            [$field => $bad] + requestFor($member), $member, $validator, $store
        )['code']);
    }
    $store->readbackOverrides = [$field => null];
    expect("lost $field on readback", 'UNAVAILABLE', D\submit_discount(
        $context + requestFor($member), $member, $validatedContext, $store
    )['code']);
    expect("lost $field has no saved purchase", [], $store->purchases);
}
$store->readbackOverrides = [];
$initial = D\submit_discount($context + requestFor($member), $member, $validatedContext, $store);
$ref = $initial['purchase_reference'];
$aspContext = ['card_number' => 'H-TEST', 'service_delivered' => 'independently entered service'];
$aspValidator = clone $validator;
$aspValidator->values += $aspContext;
$joined = D\submit_discount($aspContext + requestFor($asp, $ref), $asp, $aspValidator, $store);
expect('independent supplied context accepted', 'ACCEPTED', $joined['code']);
expect('original Member context retrieved', [
    'card_number' => 'G-TEST', 'service_delivered' => 'test service', 'card_id' => '90',
    'card_type' => 'health', 'package_id' => 'P2', 'category_id' => '3', 'offer_id' => 'O1',
],
    $store->purchases[$ref]['member_entry']['context']);
expect('ASP context retrieved', $aspContext + [
    'card_id' => '90', 'card_type' => 'health', 'package_id' => 'P2', 'category_id' => '3', 'offer_id' => 'O1',
], $store->purchases[$ref]['asp_entry']['context']);
