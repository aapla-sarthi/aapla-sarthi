<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Tests;

use AaplaSarthi\Discounts as D;
use InvalidArgumentException;
use TypeError;

if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_CLI_TESTS')) {
    exit(1);
}

foreach ([
    [false, false, 'neither_submitted', null],
    [true, false, 'asp_pending', 'ASP'],
    [false, true, 'member_pending', 'member'],
    [true, true, 'both_submitted', null],
] as [$member, $asp, $state, $missing]) {
    expect("progress $state", $state, \determine_submission_status($member, $asp));
    expect("missing side $state", $missing, \missing_submission($member, $asp));
    foreach (['member', 'ASP'] as $mode) {
        $canAppend = $mode === 'member' ? !$member : !$asp;
        expect("$mode append to $state", $canAppend, \can_record_submission($state, $mode, 'pending'));
    }
}
expectThrow('strict Member flag', TypeError::class, fn() => \determine_submission_status(1, false));
expectThrow('strict ASP flag', TypeError::class, fn() => \determine_submission_status(false, 'false'));
expect('no auto verification', false, \can_record_submission('member_pending', 'member', 'verified'));
expect('no auto rejection', false, \can_record_submission('asp_pending', 'ASP', 'rejected'));
expect('unknown progress refused', false, \can_record_submission('unknown', 'member', 'pending'));
expect('unknown mode refused', false, \can_record_submission('neither_submitted', 'admin', 'pending'));

$refs = new D\DiscountReferences();
$purchases = $submissions = $tokens = [];
for ($i = 0; $i < 128; $i++) {
    $purchases[] = $refs->purchase();
    $submissions[] = $refs->submission();
    $tokens[] = $refs->formToken();
}
foreach ([
    ['purchase', $purchases, '/\AP[2-9][2-9A-HJKM-NP-Z]{4}\z/', 6],
    ['submission', $submissions, '/\AS[2-9][2-9A-HJKM-NP-Z]{4}\z/', 6],
    ['form token', $tokens, '/\A[0-9a-f]{64}\z/', 64],
] as [$name, $batch, $pattern, $length]) {
    expect("$name format", 128, count(preg_grep($pattern, $batch)));
    expect("$name length", [$length], array_values(array_unique(array_map('strlen', $batch))));
}
expect('private form token varies across sample', 128, count(array_unique($tokens)));
foreach ([
    ['P7K4M2', true, false], ['S4M8R2', false, true], ['p7k4m2', false, false],
    ['PUR-20261218-12ABCD34', true, false], ['DSC-20261218-A123B456', false, true],
    ['PUR-20261218-12abcd34', false, false], ['DSC-20261218-A123B4567', false, false],
    ['PABCDE', false, false], ['S2A1BC', false, false], ['P8OBCC', false, false],
    ['099999', false, false], ['100000', true, false], ['399999', true, false],
    ['400000', false, true], ['999999', false, true], ['1000000', false, false],
    ["123456\n", false, false], ['１２３４５６', false, false],
] as $index => [$reference, $purchase, $submission]) {
    expect("purchase format accepts case $index", $purchase, $refs->acceptsPurchase($reference));
    expect("receipt format accepts case $index", $submission, $refs->acceptsSubmission($reference));
}
expect('public identifiers cannot substitute for tokens', false, $refs->acceptsFormToken($purchases[0]));
expect('submission reference cannot locate a purchase', false, $refs->acceptsPurchase($submissions[0]));
expect('token with trailing newline refused', false, $refs->acceptsFormToken($tokens[0] . "\n"));
$custom = new D\DiscountReferences(str_repeat('A', 67), 'B2', 1);
expect('legacy purchase at maximum length accepted', true,
    $custom->acceptsPurchase(str_repeat('A', 67) . '-' . str_repeat('b', 32)));
expect('legacy custom receipt accepted', true, $custom->acceptsSubmission('B2-' . str_repeat('b', 32)));
foreach ([['', 'S'], ['P', 'P'], ['P!', 'S'], ['P', str_repeat('X', 68)], ['P', 'S', 0], ['P', 'S', 6]] as $i => $config) {
    expectThrow("invalid reference configuration $i", InvalidArgumentException::class, fn() => new D\DiscountReferences(...$config));
}
foreach (['exception', 'short'] as $fault) {
    Entropy::$failure = $fault;
    try {
        expectThrow("entropy $fault", D\ReferenceGenerationFailed::class, fn() => $refs->formToken());
    } finally {
        Entropy::$failure = null;
    }
}

foreach ([
    ['000.000', '0.00'], [22, '22.00'], ['5.1', '5.10'], ['5.1200', '5.12'], ['9999999999.99', '9999999999.99'],
] as [$input, $expected]) {
    expect("exact decimal $input", $expected, D\discount_decimal($input));
}
foreach ([false, null, [], -1, '1.001', '1.019', '1e3', '10000000000.00', '1,00', 0.1, INF, NAN, '', ' 1'] as $i => $bad) {
    expectThrow("invalid decimal $i", InvalidArgumentException::class, fn() => D\discount_decimal($bad));
}
expect('unsigned BIGINT preserved', '18446744073709551615', D\discount_id('18446744073709551615'));
foreach (['18446744073709551616', -1, 0, true, '01', '1.0', null] as $i => $id) {
    expectThrow("invalid id $i", InvalidArgumentException::class, fn() => D\discount_id($id));
}
expectThrow('admin cannot submit as a party', InvalidArgumentException::class, fn() => new D\DiscountParticipant(9, 'admin', 11));
expectThrow('vendor cannot submit as ASP', InvalidArgumentException::class, fn() => new D\DiscountParticipant(9, 'vendor', 22));

$pair = snapshot();
$member = $pair['member_entry'];
$asp = $pair['asp_entry'];
$actor = new D\DiscountParticipant(101, 'member', 11);
expect('verified association', 'associated', D\discount_association($actor, $pair, $pair, 'test-reference'));
$held = ['reconciliation_required' => true] + $pair;
expect('unresolved purchase cannot be associated', 'reconciliation_required', D\discount_association($actor, $pair, $held, 'test-reference'));
expect('unresolved purchase cannot be compared', 'unresolved', D\assess_discount_match($held, $member, $asp));
expect('missing purchase', 'unresolved', D\discount_association($actor, $pair, null, 'test-reference'));
expect('incorrect reference', 'unresolved', D\discount_association($actor, $pair, $pair, 'other'));
expect('unverified counterpart', 'unresolved', D\discount_association($actor, $pair, ['asp_id' => null] + $pair, 'test-reference'));
expect('wrong participant', 'forbidden', D\discount_association($actor, $pair, ['member_id' => 12] + $pair, 'test-reference'));
expect('member absent', 'unresolved', D\assess_discount_match($pair, null, $asp));
expect('asp absent', 'unresolved', D\assess_discount_match($pair, $member, null));
expect('reversed roles', 'unresolved', D\assess_discount_match($pair, $asp, $member));
expect('equivalent decimals', 'matched', D\assess_discount_match($pair, $member, ['bill_amount' => '0100.0', 'discount_amount' => 10] + $asp));
expect('zero bill is unresolved', 'unresolved', D\assess_discount_match($pair, $member, ['bill_amount' => '0'] + $asp));
expect('excessive discount is unresolved', 'unresolved', D\assess_discount_match($pair, $member, ['discount_amount' => '100.01'] + $asp));
expect('equal maximum inputs are representable', ['bill_amount' => '9999999999.99', 'discount_amount' => '9999999999.99'],
    D\discount_bill_fields(['bill_amount' => '9999999999.99', 'discount_amount' => '9999999999.99']));
expect('different decimal widths compare exactly', ['bill_amount' => '10.00', 'discount_amount' => '9.99'],
    D\discount_bill_fields(['bill_amount' => '10', 'discount_amount' => '9.99']));
// Calculated fields are checked against storage separately, never used to infer a discrepancy.
expect('derived values cannot change independent agreement', 'matched', D\assess_discount_match(
    $pair, $member, ['payable_amount' => '88.00', 'discount_percent' => '12.00'] + $asp
));
foreach (['bill_amount', 'discount_amount'] as $field) {
    expect("compare $field", 'mismatch', D\assess_discount_match($pair, $member, [$field => '99.99'] + $asp));
}
foreach (['purchase_id' => 6, 'asp_id' => 30, 'member_id' => 11, 'entry_mode' => 'member', 'bill_amount' => '100.001'] as $field => $value) {
    expect("refuse invalid pair $field", 'unresolved', D\assess_discount_match($pair, $member, [$field => $value] + $asp));
}

$memberOnly = ['asp_entry' => null] + $pair;
$aspOnly = ['member_entry' => null] + $pair;
// The sample clock, limits and delays below are test inputs only.
$decision = D\evaluate_discount_reminder($memberOnly, null, 1060, 60, 1);
expect('at exact threshold', true, $decision['eligible']);
expect('member first reminds ASP', 'ASP', $decision['recipient_type']);
expect('ASP first reminds member', 'member', D\evaluate_discount_reminder($aspOnly, null, 1061, 60, 1)['recipient_type']);
expect('one second early', 'too_early', D\evaluate_discount_reminder($memberOnly, null, 1059, 60, 1)['reason']);
expect('stable event across repeated checks', $decision['event_key'], D\evaluate_discount_reminder($memberOnly, null, 1065, 60, 1)['event_key']);
expect('both received', 'both_submitted', D\evaluate_discount_reminder($pair, null, 1100, 60, 1)['reason']);
expect('no submissions', 'neither_submitted', D\evaluate_discount_reminder(['asp_entry' => null] + $aspOnly, null, 1100, 60, 1)['reason']);
foreach ([null, -1, '1000', 1200] as $i => $badTime) {
    $input = ['member_entry' => ['created_at' => $badTime] + $member] + $memberOnly;
    expect("invalid start $i", 'invalid_timestamp', D\evaluate_discount_reminder($input, null, 1100, 60, 1)['reason']);
}
foreach ([
    ['reconciliation_required' => true], ['asp_id' => null],
    ['member_entry' => ['status' => 'verified'] + $member],
    ['member_entry' => ['status' => 'rejected'] + $member],
    ['member_entry' => ['entry_mode' => 'ASP'] + $member],
] as $i => $override) {
    expect("unsafe reminder context $i", false, D\evaluate_discount_reminder($override + $memberOnly, null, 1100, 60, 1)['eligible']);
}
$queue = [
    'purchase_id' => 5, 'recipient_type' => 'ASP', 'reminder_status' => 'pending',
    'reminder_count' => 1, 'last_reminder_sent_at' => 1060, 'next_reminder_at' => 1100,
];
expect('repeat too early', false, D\evaluate_discount_reminder($memberOnly, $queue, 1119, 60, 2, 60)['eligible']);
expect('repeat at threshold has own key', 'discount:5:ASP:2', D\evaluate_discount_reminder($memberOnly, $queue, 1120, 60, 2, 60)['event_key']);
expect('counterpart arrived after scheduling', false, D\evaluate_discount_reminder($pair, $queue, 1120, 60, 2, 60)['eligible']);
expect('schedule now held after queueing', false, D\evaluate_discount_reminder(
    ['reconciliation_required' => true] + $memberOnly, $queue, 1120, 60, 2, 60
)['eligible']);
expect('limit reached', false, D\evaluate_discount_reminder($memberOnly, $queue, 1120, 60, 1)['eligible']);
expect('reject policy above database counter capacity', 'invalid_policy_or_clock',
    D\evaluate_discount_reminder($memberOnly, null, 1120, 60, 4294967296, 60)['reason']);
expect('last representable reminder occurrence', 'discount:5:ASP:4294967295', D\evaluate_discount_reminder(
    $memberOnly, ['reminder_count' => 4294967294] + $queue, 1120, 60, 4294967295, 60
)['event_key']);
foreach ([
    ['reminder_status' => 'paused'], ['reminder_status' => 'failed'], ['reminder_status' => 'sent'],
    ['last_reminder_sent_at' => 1500], ['next_reminder_at' => 1300], ['next_reminder_at' => null],
    ['recipient_type' => 'member'], ['purchase_id' => 18], ['reminder_count' => -1],
] as $i => $override) {
    expect("schedule guard $i", false, D\evaluate_discount_reminder($memberOnly, $override + $queue, 1120, 60, 2, 60)['eligible']);
}
foreach ([[-1, 10, 1], [1120, -1, 1], [1120, 10, 0], [1120, 10, 2], [1120, 10, 2, 0]] as $i => $policy) {
    expect("invalid reminder policy $i", false, D\evaluate_discount_reminder($memberOnly, null, ...$policy)['eligible']);
}

// The default pending SQL row is equivalent to no schedule until the first send.
$initial = ['reminder_count' => 0, 'last_reminder_sent_at' => null, 'next_reminder_at' => null] + $queue;
foreach ([1059, 1060, 1061] as $now) {
    expect("default schedule respects initial threshold $now",
        D\evaluate_discount_reminder($memberOnly, null, $now, 60, 1),
        D\evaluate_discount_reminder($memberOnly, $initial, $now, 60, 1));
}
expect('explicit initial time cannot shorten delay', 'too_early', D\evaluate_discount_reminder(
    $memberOnly, ['next_reminder_at' => 1010] + $initial, 1059, 60, 1
)['reason']);
expect('explicit initial time can defer reminder', 'too_early', D\evaluate_discount_reminder(
    $memberOnly, ['next_reminder_at' => 1080] + $initial, 1060, 60, 1
)['reason']);
foreach (['next_reminder_at', 'last_reminder_sent_at', 'reminder_count'] as $field) {
    $malformed = $initial;
    unset($malformed[$field]);
    expect("missing schedule property $field", false, D\evaluate_discount_reminder($memberOnly, $malformed, 1100, 60, 1)['eligible']);
}
foreach ([
    ['reminder_count' => '0'], ['last_reminder_sent_at' => 1010], ['next_reminder_at' => '1050'],
    ['next_reminder_at' => 999], ['reminder_count' => 1], ['reminder_count' => false],
] as $i => $override) {
    expect("reject malformed initial schedule $i", false,
        D\evaluate_discount_reminder($memberOnly, $override + $initial, 1100, 60, 2, 10)['eligible']);
}
foreach ([0, '0', null, 'false'] as $i => $flag) {
    $untrusted = ['reconciliation_required' => $flag] + $memberOnly;
    expect("strict review flag $i", 'unresolved', D\discount_association($actor, $pair, $untrusted, 'test-reference'));
    expect("no reminder with ambiguous flag $i", false, D\evaluate_discount_reminder($untrusted, null, 1100, 60, 1)['eligible']);
}

$current = new D\DiscountReferences('NEW', 'ACK', 3, ['ORD'], ['REC']);
$hex = str_repeat('b', 32);
expect('legacy default purchase accepted', true, $current->acceptsPurchase('PUR-' . $hex));
expect('legacy default submission accepted', true, $current->acceptsSubmission('SUB-' . $hex));
expect('previous configured purchase prefix retained', true, $current->acceptsPurchase('ORD-' . $hex));
expect('previous configured submission prefix retained', true, $current->acceptsSubmission('REC-' . $hex));
expect('legacy custom prefixes are read-only', 1, preg_match('/\AP[2-9][2-9A-HJKM-NP-Z]{4}\z/', $current->purchase()));
expect('unlisted prefix refused', false, $refs->acceptsPurchase('ORD-' . $hex));
expect('historical roles stay distinct', false, $current->acceptsPurchase('REC-' . $hex));
expect('legacy prefix stays case sensitive', false, $current->acceptsPurchase('pur-' . $hex));
foreach ([['SUB', 'ACK'], ['NEW', 'PUR'], ['N', 'A', 3, ['OLD'], ['OLD']], ['N', 'A', 3, ['.*']],
    ['N', 'A', 3, [null]], ['N', 'A', 3, ['key' => 'LEGACY']]] as $i => $config) {
    expectThrow("reject ambiguous history $i", InvalidArgumentException::class, fn() => new D\DiscountReferences(...$config));
}
expect('private scalar diagnostic redacted', 'string [redacted]', diagnostic($tokens[0]));
expect('nested diagnostic redacted', 'array(1)', diagnostic(['private' => [$tokens[0]]]));
expect('numeric identifiers redacted', 'integer [redacted]', diagnostic(12345));
expectThrow('unsupported fixture role rejected', InvalidArgumentException::class, fn() => new Boundary('admin'));
foreach ([[0, 'member', 11], [101, 'asp', '01'], ['101x', 'member', 11]] as $i => $identity) {
    expectThrow("malformed authenticated participant $i", InvalidArgumentException::class,
        fn() => new D\DiscountParticipant(...$identity));
}
