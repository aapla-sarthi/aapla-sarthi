<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';
require __DIR__ . '/../../storage/admin_actions.php';
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

function member5_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

final class AdminTestEvidence implements D\DiscountAdminWriteEvidence, D\DiscountSubmissionEvents
{
    public bool $failCapture = false, $failAudit = false, $badVersion = false, $corruptCorrection = false, $missingOriginal = false;

    public function capture(PDO $pdo, D\DiscountSubmissionEvent $event): void
    {
        $db = $this->tx($pdo);
        if (isset($db->noticeEvents[$event->submissionId])) throw new LogicException('Duplicate committed event');
        $db->noticeEvents[$event->submissionId] = $event;
        if ($this->failCapture) throw new RuntimeException('Synthetic capture outage');
    }

    public function reviewVersion(PDO $pdo, string $purchaseId): string
    {
        return $this->badVersion ? '0' : (string) count(array_filter($this->tx($pdo)->adminAudit,
            static fn(array $record): bool => $record['purchase_id'] === $purchaseId));
    }

    public function preserveOriginal(PDO $pdo, array $entry): array
    {
        $db = $this->tx($pdo);
        if ($this->missingOriginal) throw new RuntimeException('No authoritative original');
        return $db->adminOriginals[$entry['id']] ??= $entry;
    }

    public function applyCorrection(PDO $pdo, array $intent, array $purchase, int $at): void
    {
        $db = $this->tx($pdo);
        $entry = $purchase[$intent['entry_mode'] === 'member' ? 'member_entry' : 'asp_entry'];
        if (!isset($db->adminOriginals[$entry['id']])) throw new LogicException('Original not saved before mutation');
        $db->entries[$entry['id']] = array_replace($db->entries[$entry['id']], $intent['proposed_amounts'], [
            'status'=>$entry['status'] === 'verified' ? 'pending' : $entry['status'],
            'verified_at'=>null, 'verified_by'=>null,
        ]);
        if ($this->corruptCorrection) $db->entries[$entry['id']]['invoice_number'] = 'Overwritten';
    }

    public function appendAudit(PDO $pdo, array $event): void
    {
        $db = $this->tx($pdo);
        $db->adminAudit[] = $event;
        if ($this->failAudit) throw new RuntimeException('Synthetic audit failure after write');
    }

    private function tx(PDO $pdo): SprintDb
    {
        if (!$pdo instanceof SprintDb || !$pdo->inTransaction()) throw new LogicException('Evidence requires same active transaction');
        return $pdo;
    }
}

function member5_submit(SprintDb $db, AdminTestEvidence $provider, string $role, ?string $ref = null, string $discount = '10.00', bool $replay = false): array
{
    SprintDb::$role = $role;
    $actor = D\resolve_discount_participant($db);
    $session = [];
    $tokens = new D\DiscountFormTokens($session, 1800, 100);
    $deps = new D\DiscountDependencies($db, $db->facts(...), $provider);
    $boundary = new D\SessionDiscountBoundary($db, $tokens);
    $request = [
        'action'=>$ref === null ? 'initiate' : 'join','purchase_reference'=>$ref,
        'form_token'=>$tokens->issue($actor,time()),'csrf_token'=>'csrf-ok',
        'member_code'=>'M-11','asp_code'=>'ASP-22','invoice_number'=>'ORIGINAL',
        'bill_amount'=>'100.00','discount_amount'=>$discount,'card_number'=>'H-123','service_delivered'=>'Eye exam',
    ];
    [$validator,$store] = $deps->components($db);
    $result = D\submit_discount($request, $boundary, $validator, $store);
    // An HTTP retry constructs fresh transactional components after a connection loses acknowledgement.
    return $replay ? [$result,D\submit_discount($request,$boundary,...$deps->components($db))] : $result;
}

function member5_snapshot(SprintDb $db, string $ref): array
{
    SprintDb::$role = 'admin';
    $row = D\get_discount_review($db, $ref);
    if ($row === null) throw new RuntimeException('Fixture purchase is missing');
    return ['purchase_created_at'=>1000,'reconciliation_required'=>$db->holdUnrecorded ? null : $db->hold] + $row;
}

function member5_totals(array $purchase): array
{
    return D\discount_report_totals(D\discount_report_rows([D\discount_admin_record($purchase)]));
}

function member5_command(SprintDb $db, string $ref, string $action, ?string $receipt = null): array
{
    // The approved review renderer obtains version and snapshot together from one read transaction.
    $version = (string) count($db->adminAudit);
    $post = [
        'csrf_token'=>'csrf-ok','action'=>$action,'reference'=>$ref,
        'revision'=>D\discount_admin_revision(member5_snapshot($db,$ref),$version),
    ];
    return $receipt === null ? $post : $post + ['submission_reference'=>$receipt];
}

function member5_apply(SprintDb $db, AdminTestEvidence $provider, array $post, bool $revokeOnLock = false): array
{
    $auth = static function () use ($db, $revokeOnLock): ?string {
        $lock = $db->inTransaction();
        if ($revokeOnLock && $lock) $db->active = false;
        return D\discount_admin_authorised($db, $lock) ? current_user_id() : null;
    };
    $store = new D\PdoDiscountAdminActionStore($db, $db, $provider);
    return D\discount_apply_admin_action($post, $auth, verify_csrf_token(...), static fn(): int=>1300, $store);
}

$_SERVER['REQUEST_METHOD'] = 'POST';
member5_check(D\approved_discount_admin_write_evidence() === null, 'Admin production write gate closed');
foreach (['member'=>'asp','asp'=>'member'] as $first=>$second) {
    $db = new SprintDb();
    $provider = new AdminTestEvidence();
    [$one,$replay] = member5_submit($db,$provider,$first,replay:true);
    member5_check($one['code'] === 'ACCEPTED' && $replay['code'] === 'REPLAYED' && count($db->noticeEvents) === 1,
        "$first capture once within accepted submission and ignore replay");
    $ref = $one['purchase_reference'];
    $notice = array_values($db->noticeEvents)[0];
    member5_check(get_object_vars($notice) === [
        'purchaseId'=>'1','submissionId'=>'11','purchaseReference'=>$ref,'receiptReference'=>$one['reference_id'],
        'entryMode'=>$first === 'asp' ? 'ASP' : 'member',
    ], "$first committed event freezes identity and exports no amounts, context or tokens");

    $verify = member5_command($db,$ref,'verify');
    member5_check(member5_apply($db,$provider,$verify) === ['code'=>'BLOCKED','reason'=>'missing_submission']
        && !$db->adminAudit, "$first one-sided verification blocked");
    $db->holdUnrecorded = true;
    $correction = member5_command($db,$ref,'correct',$one['reference_id']) + [
        'bill_amount'=>'100.00','discount_amount'=>'9.99','reason'=>'Receipt accurately recorded',
    ];
    $original = $db->entries[11];
    member5_check(member5_apply($db,$provider,$correction) === ['code'=>'SAVED']
        && $db->entries[11]['discount_amount'] === '9.99' && count($db->entries) === 1,
        "$first individual correction can save with an unrecorded hold decision");
    member5_check($db->adminOriginals[11]['discount_amount'] === $original['discount_amount']
        && $db->adminAudit[0]['original'] === $db->adminOriginals[11] && $db->adminAudit[0]['admin_account_id'] === '303'
        && $db->adminAudit[0]['target_receipts'] === [$one['reference_id']] && $db->adminAudit[0]['reason'] === $correction['reason'],
        "$first original, exact target and actor retained in audit");
    member5_check(member5_apply($db,$provider,$correction) === ['code'=>'STALE'] && count($db->adminAudit) === 1,
        "$first identical Admin POST cannot repeat the write");

    $db->holdUnrecorded = false;
    $two = member5_submit($db,$provider,$second,$ref);
    member5_check($two['code'] === 'ACCEPTED' && count($db->noticeEvents) === 2
        && $db->noticeEvents[12]->purchaseId === $notice->purchaseId
        && $db->noticeEvents[12]->receiptReference !== $notice->receiptReference, "$first counterpart accepted and separately captured");
    $verify = member5_command($db,$ref,'verify');
    member5_check(member5_apply($db,$provider,$verify) === ['code'=>'BLOCKED','reason'=>'amount_mismatch']
        && member5_totals(member5_snapshot($db,$ref))['bill_total'] === '0.00', "$first mismatched purchase cannot verify or enter totals");
    $correction = member5_command($db,$ref,'correct',$one['reference_id']) + [
        'bill_amount'=>'100.00','discount_amount'=>'10.00','reason'=>'Updated source confirmed',
    ];
    member5_check(member5_apply($db,$provider,$correction) === ['code'=>'SAVED']
        && $db->adminOriginals[11]['discount_amount'] === '10.00', "$first repeated correction retains first accepted version");
    $snapshot = member5_snapshot($db,$ref);
    member5_check(D\discount_purchase_review_policy($snapshot)['financial_comparison'] === 'matched'
        && member5_totals($snapshot)['verified_count'] === 0, "$first new financial match stays pending until Admin verification");

    $db->holdUnrecorded = true;
    $verify = member5_command($db,$ref,'verify');
    member5_check(member5_apply($db,$provider,$verify) === ['code'=>'BLOCKED','reason'=>'clearance_required'],
        "$first matching pair still needs explicit reconciliation clearance");
    $db->holdUnrecorded = false;
    $verify = member5_command($db,$ref,'verify');
    member5_check(member5_apply($db,$provider,$verify) === ['code'=>'SAVED'], "$first explicit matching verification commits");
    $totals = member5_totals(member5_snapshot($db,$ref));
    member5_check($totals['verified_count'] === 1 && $totals['bill_total'] === '100.00' && $totals['discount_total'] === '10.00',
        "$first two verified linked rows contribute a single purchase");
    member5_check($db->entries[11]['verified_by'] === '303' && $db->entries[12]['verified_at'] === 1300,
        "$first records Admin and verification time");
    $fresh = member5_command($db,$ref,'verify');
    [$rendered] = D\discount_admin_data($db,1,$ref,false,$db,writer:$provider);
    member5_check($rendered[0]['review_revision'] === $fresh['revision'] && $rendered[0]['verification'] === 'already_verified',
        "$first exact comparison supplies a durable revision and current verification state to the enabled form");
    member5_check(member5_apply($db,$provider,$verify) === ['code'=>'STALE']
        && member5_apply($db,$provider,$fresh) === ['code'=>'BLOCKED','reason'=>'already_verified']
        && count($db->adminAudit) === 3, "$first replay and new verify do not create duplicate audits or totals");

    $correctVerified = member5_command($db,$ref,'correct',$one['reference_id']) + [
        'bill_amount'=>'100.00','discount_amount'=>'10.01','reason'=>'Rechecked one receipt',
    ];
    member5_check(member5_apply($db,$provider,$correctVerified) === ['code'=>'SAVED']
        && $db->entries[11]['status'] === 'pending' && $db->entries[11]['verified_by'] === null
        && $db->entries[12]['status'] === 'verified' && member5_totals(member5_snapshot($db,$ref))['verified_count'] === 0,
        "$first corrected amounts lose old verification and never implicitly verify either party");

    $db = new SprintDb();
    $provider = new AdminTestEvidence();
    $one = member5_submit($db,$provider,$first);
    $ref = $one['purchase_reference'];
    $db->holdUnrecorded = true;
    $reject = member5_command($db,$ref,'reject',$one['reference_id']);
    member5_check(member5_apply($db,$provider,$reject) === ['code'=>'SAVED'] && count($db->entries) === 1
        && $db->entries[11]['status'] === 'rejected' && $db->entries[11]['discount_amount'] === '10.00',
        "$first Admin can reject just the existing submission without a recorded hold decision");
    member5_check($db->adminAudit[0]['before'][$first === 'member' ? 'member_entry' : 'asp_entry']['status'] === 'pending'
        && $db->adminAudit[0]['target_receipts'] === [$one['reference_id']], "$first individual rejection audit prior state");
}

$db = new SprintDb();
$provider = new AdminTestEvidence();
$provider->failCapture = true;
$result = member5_submit($db,$provider,'member');
member5_check($result['code'] === 'UNAVAILABLE' && !$db->entries && !$db->receipts && !$db->noticeEvents
    && !$db->purchases && !$db->context && !$db->inTransaction(), 'capture failure rolls back participant rows, receipt and outbox');

$db = new SprintDb();
$provider = new AdminTestEvidence();
$db->lost = true;
[$ambiguous,$retried] = member5_submit($db,$provider,'asp',replay:true);
member5_check($ambiguous['code'] === 'UNAVAILABLE' && $retried['code'] === 'REPLAYED' && count($db->noticeEvents) === 1,
    'commit acknowledgement loss and identical retry keep one committed notification event');

$db = new SprintDb();
$one = member5_submit($db,$provider = new AdminTestEvidence(),'member');
$ref = $one['purchase_reference'];
$cmd = member5_command($db,$ref,'correct',$one['reference_id']) + [
    'bill_amount'=>'99.95','discount_amount'=>'9.99','reason'=>'Reconciled invoice',
];
$snapshot = $db->entries;
foreach (['failAudit','badVersion','corruptCorrection','missingOriginal'] as $flag) {
    $provider->$flag = true;
    member5_check(member5_apply($db,$provider,$cmd) === ['code'=>'UNAVAILABLE'] && !$db->adminAudit
        && !$db->adminOriginals && $db->entries === $snapshot && !$db->inTransaction(), "$flag rolls back amounts, original and audit");
    $provider->$flag = false;
}
$noChange = ['bill_amount'=>'100.00','discount_amount'=>'10.00'] + $cmd;
member5_check(member5_apply($db,$provider,$noChange) === ['code'=>'BLOCKED','reason'=>'no_change'] && !$db->adminAudit, 'no-op correction does not alter original or audit');
member5_check(member5_apply($db,$provider,['submission_reference'=>'some-other-receipt']+$cmd) === [
    'code'=>'BLOCKED','reason'=>'submission_unavailable',
], 'cannot change an unrelated submission');
foreach ([
    'forged actor'=>['admin_account_id'=>'1'],'derived amounts'=>['payable_amount'=>'0.00'],
    'invalid decimal'=>['discount_amount'=>'9.999'],'oversized reason'=>['reason'=>str_repeat('x',4097)],
    'empty reason'=>['reason'=>''],'array reference'=>['reference'=>[$ref]],
] as $label=>$fields) {
    $db->queries=[];
    member5_check(member5_apply($db,$provider,$fields+$cmd) === ['code'=>'INVALID_REQUEST']
        && !array_filter($db->queries, static fn(string $query)=> str_contains($query,'discount_purchases')), "$label rejected before purchase lookup");
}
$db->queries=[];
member5_check(member5_apply($db,$provider,['csrf_token'=>'bad']+$cmd) === ['code'=>'FORBIDDEN']
    && count($db->queries) === 1, 'bad CSRF never reads or writes purchase');
SprintDb::$role='member';
$db->queries=[];
member5_check(member5_apply($db,$provider,$cmd) === ['code'=>'FORBIDDEN'] && !$db->queries, 'participant role denied before lookup');
SprintDb::$role='admin';
$db->queries=[];
member5_check(member5_apply($db,$provider,$cmd,true) === ['code'=>'FORBIDDEN'] && !$db->adminAudit
    && in_array(true,array_map(static fn($query)=>str_contains($query,'LOCK IN SHARE MODE') && str_contains($query,'FROM users u'),$db->queries),true),
    'role revocation caught on transactional Admin recheck');
$db->active=true;

$initial = $cmd;
member5_check(member5_apply($db,$provider,$initial) === ['code'=>'SAVED'], 'first effective correction committed');
$restore = ['reason'=>'Restored original values','bill_amount'=>'100.00','discount_amount'=>'10.00']
    + member5_command($db,$ref,'correct',$one['reference_id']);
member5_check(member5_apply($db,$provider,$restore) === ['code'=>'SAVED']
    && member5_apply($db,$provider,$initial) === ['code'=>'STALE'], 'durable review version blocks replay after values return to original');

$two = member5_submit($db,$provider,'asp',$ref);
$reject = member5_command($db,$ref,'reject',$one['reference_id']);
$db->lost = true;
member5_check(member5_apply($db,$provider,$reject) === ['code'=>'OUTCOME_UNKNOWN'] && count($db->adminAudit) === 3
    && $db->entries[11]['status'] === 'rejected' && $db->entries[12]['status'] === 'pending',
    'lost commit acknowledgement surfaces uncertainty with only target affected');
member5_check(member5_apply($db,$provider,$reject) === ['code'=>'STALE'] && count($db->adminAudit) === 3, 'retry after uncertain commit does not reapply');
$rejectCorrection = ['reason'=>'Fix recorded values','bill_amount'=>'100.00','discount_amount'=>'10.01']
    + member5_command($db,$ref,'correct',$one['reference_id']);
member5_check(member5_apply($db,$provider,$rejectCorrection) === ['code'=>'SAVED']
    && $db->entries[11]['status'] === 'rejected' && $db->entries[12]['status'] === 'pending',
    'correction does not reopen a rejected submission');
