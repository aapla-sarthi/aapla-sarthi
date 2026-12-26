<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

function check_hardening(bool $condition, string $name): void
{
    if (!$condition) throw new RuntimeException($name);
    echo "PASS $name\n";
}

function hardening_request(string $token, ?string $reference = null): array
{
    return [
        'action' => $reference === null ? 'initiate' : 'join', 'purchase_reference'=>$reference,
        'form_token'=>$token, 'csrf_token'=>'csrf-ok', 'member_code'=>'M-11', 'asp_code'=>'ASP-22',
        'bill_amount'=>'100.00', 'discount_amount'=>'10.00', 'card_number'=>'H-123',
        'service_delivered'=>'Eye exam', 'invoice_number'=>'',
    ];
}

function hardening_post(SprintDb $db, D\DiscountFormTokens $tokens, array $post): array
{
    $boundary = new D\SessionDiscountBoundary($db, $tokens);
    $dependencies = new D\DiscountDependencies($db, $db->facts(...));
    $id = D\process_discount_entry($post, $boundary, $tokens, ...$dependencies->components($db));
    return $tokens->result($boundary->currentParticipant(), $id, time()) + ['handle'=>$id];
}

function hardening_history(SprintDb $db, string $role, array $filters = []): array
{
    SprintDb::$role = $role;
    return D\History\loadHistory($db, $role, current_user_id(), D\History\filters($filters));
}

try {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $db = new SprintDb();
    $member = new D\DiscountParticipant(101, 'member', 11);
    $session = [];
    $tokens = new D\DiscountFormTokens($session, 1800, 100);
    $token = $tokens->issue($member, time());
    $input = hardening_request($token);
    $boundary = new D\SessionDiscountBoundary($db, $tokens);
    [$validation, $store] = (new D\DiscountDependencies($db, $db->facts(...)))->components($db);
    $trace = new D\DiscountAttempt();

    $db->beginFails = true;
    $result = D\submit_discount($input, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'UNAVAILABLE' && $trace->status === D\DiscountAttemptStatus::BeforeWrite
        && !$trace->receiptAbsent && !$db->purchases, 'failed transaction setup classified before writes');
    $db->beginFails = false;
    $db->noFacts = true;
    $result = hardening_post($db, $tokens, $input);
    check_hardening($result['code'] === 'UNAVAILABLE' && !$result['can_retry'], 'missing facts do not create recovery');
    check_hardening($tokens->pendingRetry($member, $token, time()) === null && !$db->purchases, 'no recovery data retained for missing facts');
    $result = D\submit_discount($input, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'UNAVAILABLE' && $trace->status === D\DiscountAttemptStatus::BeforeWrite
        && $trace->receiptAbsent && !$trace->writeStarted, 'validation infrastructure failure classified before writes');

    $db->noFacts = false;
    $db->aspCategory = '4';
    $result = D\submit_discount($input, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'UNAVAILABLE' && !$db->purchases && !$trace->writeStarted,
        'offer facts cannot substitute an ASP category different from the active shared profile');
    $db->aspCategory = '3';
    $db->card = 'H-999';
    $result = D\submit_discount($input, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'INVALID_INPUT' && $trace->status === D\DiscountAttemptStatus::Rejected
        && $trace->receiptAbsent, 'definitive rejection classified after locked receipt lookup');
    $db->card = 'H-123';
    $db->badReadback = true;
    $result = D\submit_discount($input, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'UNAVAILABLE' && $trace->status === D\DiscountAttemptStatus::RolledBack
        && $trace->receiptAbsent && $trace->writeStarted, 'readback failure classified as a confirmed rollback');
    $rolledBack = hardening_post($db, $tokens, $input);
    check_hardening(!$rolledBack['can_retry'] && !$db->purchases && !$db->receipts && !$db->context && !$db->entries,
        'confirmed rollback leaves no recovery or partial transaction');

    // The connection cannot confirm rollback in this attempt. The server must hold the original request.
    $db->rollbackUnknown = true;
    $unknown = hardening_post($db, $tokens, $input);
    $resume = ['resume'=>$unknown['handle'], 'csrf_token'=>'rotated'];
    check_hardening($unknown['code'] === 'UNAVAILABLE' && $unknown['can_retry'], 'unconfirmed rollback retains recovery');
    $db->badReadback = $db->rollbackUnknown = false;
    check_hardening(hardening_post($db, $tokens, ['bill_amount'=>'101.00']+$input)['code'] === 'RETRY_CONFLICT',
        'uncertainty still blocks changed retries');
    $db->unavailableReceipt = true;
    $retry = hardening_post($db, $tokens, $resume);
    check_hardening($retry['code'] === 'UNAVAILABLE' && $retry['can_retry'] && $retry['handle'] === $unknown['handle'],
        'receipt lookup failure retains the existing recovery link');

    $db->unavailableReceipt = false;
    $db->card = $db->verifiedCard = 'H-999';
    $rejected = hardening_post($db, $tokens, $resume);
    check_hardening($rejected['code'] === 'INVALID_INPUT' && !$rejected['can_retry'], 'confirmed invalid retry returns the rejection');
    check_hardening($tokens->recover($member, $unknown['handle'], time()) === null, 'definite rejection after receipt absence clears stale recovery');
    $corrected = ['card_number'=>'H-999'] + $input;
    $accepted = hardening_post($db, $tokens, $corrected);
    check_hardening($accepted['code'] === 'ACCEPTED' && count($db->entries) === 1 && count($db->purchases) === 1,
        'corrected input can use the original grant exactly once');
    check_hardening(hardening_post($db, $tokens, $resume)['code'] === 'FORBIDDEN' && count($db->entries) === 1,
        'obsolete link cannot create a transaction');

    $newInput = hardening_request($tokens->issue($member, time()));
    $db->card = $db->verifiedCard = 'H-123';
    $db->lost = true;
    $unknown = hardening_post($db, $tokens, $newInput);
    check_hardening($unknown['can_retry'] && count($db->receipts) === 2, 'actual lost commit acknowledgement retains original request');
    $db->noFacts = true;
    $replayed = hardening_post($db, $tokens, ['resume'=>$unknown['handle'], 'csrf_token'=>'rotated']);
    check_hardening($replayed['code'] === 'REPLAYED' && !$replayed['can_retry'] && count($db->entries) === 2,
        'receipt replay succeeds without new eligibility evidence or writes');
    check_hardening($tokens->recover($member, $unknown['handle'], time()) === null, 'successful replay clears stale recovery');
    $result = D\submit_discount($corrected, $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'REPLAYED' && $trace->status === D\DiscountAttemptStatus::Replayed,
        'successful receipt replay has its own internal classification');
    $db->noFacts = false;
    $result = D\submit_discount(hardening_request($tokens->issue($member, time())), $boundary, $validation, $store, attempt: $trace);
    check_hardening($result['code'] === 'ACCEPTED' && $trace->status === D\DiscountAttemptStatus::Accepted,
        'successful write has its own internal classification');

    $section = str_repeat('x', 4096);
    check_hardening(D\discount_request_within_limits(['service_delivered'=>$section]), 'per-field byte limit inclusive');
    check_hardening(!D\discount_request_within_limits(['service_delivered'=>$section.'x']), 'oversized service rejected');
    check_hardening(D\discount_request_within_limits(['a'=>$section, 'b'=>substr($section,2)]), 'total decoded size limit inclusive');
    check_hardening(!D\discount_request_within_limits(['a'=>$section, 'b'=>substr($section,1)]), 'over total decoded byte limit rejected');
    check_hardening(!D\discount_request_within_limits(['x'=>['nested']]), 'nested payload rejected');
    $newToken = $tokens->issue($member,time());
    $input = hardening_request($newToken);
    $db->events = [];
    $invalid = hardening_post($db, $tokens, ['service_delivered'=>$section.'x']+$input);
    check_hardening($invalid['code'] === 'INVALID_INPUT' && !$invalid['can_retry'] && !$db->events, 'oversized input rejected before starting a transaction');
    check_hardening($tokens->pendingRetry($member,$newToken,time()) === null, 'oversized input is never stored for recovery');

    $grants = [];
    $loginA = new D\DiscountFormTokens($grants, 1800, 100, str_repeat('a',64));
    $before = $loginA->issue($member, time());
    $refresh = new D\DiscountFormTokens($grants, 1800, 100, str_repeat('a',64));
    check_hardening($refresh->accepts($member, $before,time()), 'stable login identifier retains a live grant');
    $loginB = new D\DiscountFormTokens($grants, 1800, 100, str_repeat('b',64));
    check_hardening(!$loginB->accepts($member, $before,time()), 'unique login identifier invalidates grants after same-second authentication');
    $dependencies = new D\DiscountDependencies($db,$db->facts(...));
    check_hardening(D\discount_entry_grant($member,$tokens,$dependencies)['code'] === 'UNAVAILABLE',
        'legacy login cannot receive a write grant even with business dependencies');
    check_hardening(D\discount_entry_grant($member,$loginB,D\approved_discount_dependencies())['code'] === 'UNAVAILABLE',
        'unique login does not bypass missing production providers');
    $model = D\discount_entry_form($db,$loginB);
    $page = D\discount_entry_form($db,$loginB,25);
    check_hardening($model['form_token'] === null && $page['form_token'] === null && !$grants['team_d']['grants'],
        'entry render and pagination do not allocate tokens');
    $one = D\discount_entry_grant($member,$loginB,$dependencies);
    $two = D\discount_entry_grant($member,$loginB,$dependencies);
    check_hardening($one['code'] === 'FORM_READY' && $two['code'] === 'FORM_READY'
        && $one['form_token'] !== $two['form_token'], 'explicit form opening allocates separate grants');
    for ($i=2; $i<64; $i++) $loginB->issue($member,time());
    $limited = D\discount_entry_grant($member,$loginB,$dependencies);
    check_hardening($limited['code'] === 'FORM_LIMIT' && str_contains($limited['message'],'Use an existing form'),
        'grant exhaustion returns a friendly error');
    check_hardening($loginB->accepts($member,$one['form_token'],time()) && count($grants['team_d']['grants']) === 64,
        'grant exhaustion preserves existing forms');
    $loginB->clean(time()+1801);
    check_hardening(D\discount_entry_grant($member,$loginB,$dependencies)['code'] === 'FORM_READY',
        'expired grants free capacity');

    foreach (['member','asp'] as $first) {
        $db = new SprintDb();
        $other = $first === 'member' ? 'asp' : 'member';
        $subjects = ['member'=>$member, 'asp'=>new D\DiscountParticipant(202,'asp',22)];
        $a = $b = [];
        $forms = ['member'=>new D\DiscountFormTokens($a,1800,100), 'asp'=>new D\DiscountFormTokens($b,1800,100)];
        $none = hardening_history($db,$first);
        check_hardening(!$none['rows'] && $none['summary']['purchases'] === 0, "$first empty history starts with no purchase");
        $emptyRef = 'PUR-'.str_repeat('a',32);
        $db->purchases[$emptyRef] = ['purchase_id'=>'1','purchase_reference'=>$emptyRef,
            'purchase_member_id'=>'11','purchase_asp_id'=>'22'];
        $empty = hardening_history($db,$first)['rows'][0];
        check_hardening($empty['progress'] === 'neither_submitted' && $empty['submission_reference'] === null,
            "$first existing purchase with no submissions");
        // Submit a new purchase alongside the empty record to exercise totals across multiple parents.
        $one = hardening_post($db,$forms[$first],hardening_request($forms[$first]->issue($subjects[$first],time())));
        $ref = $one['purchase_reference'];
        $pending = hardening_history($db,$first)['rows'][0];
        check_hardening($pending['progress'] === ($first === 'member' ? 'asp_pending' : 'member_pending')
            && $pending['submission_reference'] === $one['reference_id'], "$first sees actual pending progress and own receipt");
        $waiting = hardening_history($db,$other)['rows'][0];
        check_hardening($waiting['purchase_reference'] === $ref && $waiting['submission_reference'] === null
            && $waiting['invoice_number'] === null && $waiting['bill_amount'] === null,
            "$other sees no opposite-party receipt, invoice or amount before submitting");
        $two = hardening_post($db,$forms[$other],hardening_request($forms[$other]->issue($subjects[$other],time()),$ref));
        foreach ([$first=>$one, $other=>$two] as $role=>$receipt) {
            $history = hardening_history($db,$role);
            check_hardening($history['rows'][0]['progress'] === 'both_submitted'
                && $history['rows'][0]['submission_reference'] === $receipt['reference_id'],
                "$first first, $role sees completed progress and own receipt");
            check_hardening($history['summary']['bill_total'] === '0.00', "$first first, $role excludes unverified pairs");
        }
        $db->verifiedEntry(11);
        $db->verifiedEntry(12);
        $totals = hardening_history($db,$first)['summary'];
        check_hardening($totals === ['purchases'=>2,'verified_count'=>1,'bill_total'=>'100.00',
            'discount_total'=>'10.00','payable_total'=>'90.00'], "$first matching verified pair counts once across purchases");

        $db->hold = true;
        SprintDb::$role = 'admin';
        [$review] = D\discount_admin_data($db,1,$ref,false,$db);
        check_hardening($review[0]['comparison'] === 'unresolved'
            && D\discount_report_totals(D\discount_report_rows($review))['bill_total'] === '0.00',
            "$first hold blocks Admin matching and totals");
        check_hardening(hardening_history($db,$first)['rows'][0]['comparison'] === 'unresolved',
            "$first history does not claim comparison clearance without a hold provider");
        $db->hold = false;

        $db->entries[12]['discount_amount'] = $db->entries[12]['discount_percent'] = '9.99';
        $db->entries[12]['payable_amount'] = '90.01';
        $dispute = hardening_history($db,$other,['review'=>'disputed']);
        check_hardening(count($dispute['rows']) === 1 && $dispute['rows'][0]['review'] === 'disputed'
            && $dispute['summary']['discount_total'] === '0.00', "$first mismatching pair is disputed and excluded from totals");
        $db->entries[12]['status'] = 'rejected';
        $rejected = hardening_history($db,$first,['review'=>'rejected']);
        check_hardening($rejected['rows'][0]['review'] === 'rejected' && $rejected['summary']['verified_count'] === 0,
            "$first rejected pair supersedes dispute and has no verified total");

        SprintDb::$role = 'admin';
        $db->events = [];
        [$records,,,, $counts] = D\discount_admin_data($db,1,'',false,$db,dashboard:true);
        check_hardening($db->events === ['begin','admin list','dashboard counts','commit'],
            "$first dashboard counts and rows share one authorised snapshot");
        check_hardening($counts === ['total'=>2,'verified'=>1,'rejected'=>1,'pending'=>0]
            && count(D\discount_admin_transactions($records)) === 2, "$first dashboard counts match entries");
        $db->unavailableCounts = true;
        $db->events = [];
        try {
            D\discount_admin_data($db,1,'',false,$db,dashboard:true);
            throw new LogicException('Expected count failure');
        } catch (RuntimeException) {
            check_hardening(!$db->inTransaction() && $db->events === ['begin','admin list','dashboard counts','rollback'],
                "$first dashboard count failure closes the snapshot and fails safely");
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage().PHP_EOL);
    exit(1);
}
