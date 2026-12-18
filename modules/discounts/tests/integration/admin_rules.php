<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;
use function AaplaSarthi\Discounts\Validation\calculateDiscount;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';

if (($argv[1] ?? null) === 'post') {
    // The actual Team D Admin boundary must reject writes before it loads a connection.
    new SprintDb();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action'=>'correct', 'bill_amount'=>'120.00', 'discount_amount'=>'12.34'];
    ob_start();
    register_shutdown_function(static function (): void {
        $body = ob_get_clean();
        $checks = [
            'Admin POST rejected with 405'=>http_response_code() === 405,
            'Admin POST never queries storage'=>SprintDb::$db->queries === [],
            'Admin POST emits no submitted details'=>!str_contains($body,'120.00'),
        ];
        foreach ($checks as $label=>$ok) echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
        if (in_array(false,$checks,true)) exit(1);
    });
    require dirname(__DIR__,2) . '/comparison.php';
    exit(1);
}

set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

function rule_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}

function rule_rejects(callable $action, string $exception, string $label): void
{
    try {
        $action();
    } catch (Throwable $error) {
        rule_check($error instanceof $exception, $label);
        return;
    }
    throw new RuntimeException($label);
}

function rule_submit(SprintDb $db, string $role, ?string $reference = null, string $discount = '10.00'): array
{
    SprintDb::$role = $role;
    $actor = D\resolve_discount_participant($db);
    $session = [];
    $tokens = new D\DiscountFormTokens($session,1800,100);
    $request = [
        'action'=>$reference === null ? 'initiate' : 'join',
        'purchase_reference'=>$reference,'form_token'=>$tokens->issue($actor,time()),'csrf_token'=>'csrf-ok',
        'member_code'=>'M-11','asp_code'=>'ASP-22','invoice_number'=>'ORIGINAL-INVOICE',
        'bill_amount'=>'100.00','discount_amount'=>$discount,'card_number'=>'H-123','service_delivered'=>'Eye exam',
    ];
    $deps = new D\DiscountDependencies($db,$db->facts(...));
    return D\submit_discount($request, new D\SessionDiscountBoundary($db,$tokens), ...$deps->components($db));
}

function rule_snapshot(SprintDb $db, string $reference, ?bool $hold = false): array
{
    SprintDb::$role = 'admin';
    $snapshot = D\get_discount_review($db,$reference);
    if ($snapshot === null) throw new RuntimeException('Expected review fixture.');
    return ['purchase_created_at'=>1000, 'reconciliation_required'=>$hold] + $snapshot;
}

function rule_totals(array ...$snapshots): array
{
    return D\discount_report_totals(D\discount_report_rows(array_map(D\discount_admin_record(...),$snapshots)));
}

function rule_history(SprintDb $db, string $role): array
{
    SprintDb::$role = $role;
    return D\History\loadHistory($db,$role,current_user_id(),D\History\filters([]))['summary'];
}

try {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    foreach (['member'=>'asp','asp'=>'member'] as $first=>$other) {
        $db = new SprintDb();
        $one = rule_submit($db,$first);
        rule_check($one['code'] === 'ACCEPTED', "$first creates the purchase");
        $ref = $one['purchase_reference'];
        $receipt = $one['reference_id'];
        $single = rule_snapshot($db,$ref);
        $singleRecord = D\discount_admin_record($single);
        rule_check($singleRecord['review'] === 'Incomplete' && $singleRecord['verification'] === 'missing_submission',
            "$first one-sided purchase is ineligible for verification");
        rule_check(D\discount_plan_admin_review($single,'verify','303') === ['ok'=>false,'reason'=>'missing_submission'],
            "$first one-sided verification intent is rejected");
        rule_check(!D\discount_discrepancies([$singleRecord]), "$first missing counterpart is not a discrepancy");
        $reject = D\discount_plan_admin_review($single,'reject','303',$receipt);
        rule_check($reject['ok'] && $reject['target_receipts'] === [$receipt] && $reject['target_status'] === 'rejected',
            "$first single submission can be individually rejected");
        rule_check(D\discount_plan_admin_review($single,'reject','303','SUB-WRONG')['reason'] === 'submission_unavailable',
            "$first unrelated receipt is refused");

        $original = $db->entries;
        $proposal = ['bill_amount'=>'120.00','discount_amount'=>'12.34'];
        $correction = D\discount_plan_admin_review($single,'correct','303',$receipt,$proposal,'Invoice entry error');
        rule_check($correction['ok'] && $correction['target_receipts'] === [$receipt] && $correction['audit_required'],
            "$first single submission can be targeted for an audited correction");
        rule_check($correction['before']['bill_amount'] === '100.00' && $correction['before']['discount_amount'] === '10.00'
            && $correction['before']['invoice_number'] === 'ORIGINAL-INVOICE'
            && $correction['before']['reference_id'] === $receipt && $correction['before']['status'] === 'pending',
            "$first correction preserves original snapshot and receipt");
        rule_check($correction['proposed_amounts'] === calculateDiscount('120.00','12.34')
            && $correction['admin_account_id'] === '303' && $correction['reason'] === 'Invoice entry error'
            && !isset($correction['target_status']) && !isset($correction['before']['form_token']),
            "$first correction recalculates derived values and claims no approval or workflow transition");
        rule_check($db->entries === $original && !$db->inTransaction(), "$first review planning performs zero writes");
        rule_check(D\discount_plan_admin_review($single,'correct','303',$receipt,
            ['bill_amount'=>'100','discount_amount'=>'10.0'],'Same amounts')['reason'] === 'no_change',
            "$first an unchanged correction produces no write intent");

        $missingRole = $first === 'member' ? 'ASP' : 'member';
        [$blockedReminders] = D\discount_reminder_rows($db,$single,$singleRecord,null);
        rule_check($blockedReminders[0]['draft'] === null && !$blockedReminders[0]['eligible'],
            "$first missing policy keeps the draft closed");
        [$dueReminders] = D\discount_reminder_rows($db,$single,$singleRecord,['initialDelay'=>60,'maxReminders'=>1]);
        $draft = $dueReminders[0]['draft'];
        rule_check($dueReminders[0]['eligible'] && $draft === D\discount_reminder_draft($ref,$missingRole)
            && str_contains($draft['subject'],$ref) && !str_contains($draft['body'],'ORIGINAL-INVOICE'),
            "$first approved test timing produces a draft only for the missing party");
        rule_check(str_contains($draft['body'],$draft['greeting']) && str_contains($draft['body'],$draft['message'])
            && str_contains($draft['body'],$draft['request']),
            "$first preview and copy use the same draft content");
        rule_rejects(fn()=>D\discount_plan_admin_review($single,'correct','303',$receipt,$proposal,' '),
            InvalidArgumentException::class, "$first correction without an audit reason is refused");
        rule_rejects(fn()=>D\discount_plan_admin_review($single,'correct','303',$receipt,$proposal+['payable_amount'=>'0.00'],'reason'),
            InvalidArgumentException::class, "$first correction rejects a supplied derived amount");
        rule_rejects(fn()=>D\discount_plan_admin_review($single,'correct','303',$receipt,['bill_amount'=>'10','discount_amount'=>'11'],'reason'),
            InvalidArgumentException::class, "$first correction rejects invalid money");

        // Simulate a legacy one-sided verification status read from shared storage.
        $slot = $first === 'member' ? 'member_entry' : 'asp_entry';
        $single[$slot]['status'] = 'verified';
        rule_check(rule_totals($single)['verified_count'] === 0 && rule_totals($single)['bill_total'] === '0.00',
            "$first legacy one-sided verified status is excluded from reports");

        $two = rule_submit($db,$other,$ref);
        rule_check($two['code'] === 'ACCEPTED' && $two['purchase_reference'] === $ref
            && $two['verification_at_submission'] === 'pending' && $two['comparison'] === 'matched',
            "$first matching second submission leaves verification pending");
        $pair = rule_snapshot($db,$ref);
        rule_check($pair['member_entry']['status'] === 'pending' && $pair['asp_entry']['status'] === 'pending'
            && D\discount_admin_record($pair)['review'] === 'Pending' && rule_totals($pair)['verified_count'] === 0,
            "$first matching pair cannot verify itself or enter reporting totals");
        $plan = D\discount_plan_admin_review($pair,'verify','303');
        rule_check($plan['ok'] && $plan['target_status'] === 'verified'
            && $plan['target_receipts'] === [$pair['member_entry']['reference_id'],$pair['asp_entry']['reference_id']],
            "$first explicit verify decision targets both receipts together");
        rule_check(D\discount_plan_admin_review(rule_snapshot($db,$ref,null),'verify','303')['reason'] === 'clearance_required',
            "$first unconfirmed clearance blocks a new verification");
        rule_check(D\discount_plan_admin_review(rule_snapshot($db,$ref,true),'verify','303')['reason'] === 'clearance_required',
            "$first recorded reconciliation hold blocks verification");

        $db->verifiedEntry(11);
        rule_check(rule_totals(rule_snapshot($db,$ref))['verified_count'] === 0 && rule_history($db,$first)['verified_count'] === 0,
            "$first partial verification is excluded in Admin and participant reports");
        $db->entries[12]['status'] = 'verified';
        rule_check(rule_totals(rule_snapshot($db,$ref))['verified_count'] === 0 && rule_history($db,$first)['verified_count'] === 0,
            "$first two status flags without a shared Admin decision contribute zero");
        $db->verifiedEntry(12);
        $verified = rule_snapshot($db,$ref);
        $totals = rule_totals($verified);
        $history = rule_history($db,$other);
        rule_check($totals === ['purchases'=>1,'verified_count'=>1,'bill_total'=>'100.00','discount_total'=>'10.00']
            && $history['verified_count'] === 1 && $history['bill_total'] === '100.00',
            "$first two verified entries count as exactly one purchase in Admin and history");
        rule_check(D\discount_plan_admin_review($verified,'verify','303')['reason'] === 'already_verified',
            "$first cannot verify the same effective purchase again");
        rule_check(rule_totals(rule_snapshot($db,$ref,true))['bill_total'] === '0.00', "$first known hold excludes previously verified values");

        $reportRows = D\discount_report_rows([D\discount_admin_record($verified)]);
        rule_rejects(fn()=>D\discount_report_totals([$reportRows[0],['ref'=>'PUR-ALIAS']+$reportRows[0]]),
            RuntimeException::class,"$first double counting the same purchase ID is refused even with a different reference");

        $db->entries[12] = calculateDiscount('100.00','9.99') + $db->entries[12];
        $mismatch = rule_snapshot($db,$ref);
        $mismatchRecord = D\discount_admin_record($mismatch);
        rule_check($mismatchRecord['review'] === 'Disputed'
            && D\discount_plan_admin_review($mismatch,'verify','303')['reason'] === 'amount_mismatch',
            "$first a one-paisa difference blocks verification");
        rule_check(rule_totals($mismatch)['bill_total'] === '0.00' && rule_history($db,$first)['bill_total'] === '0.00'
            && count(D\discount_discrepancies([$mismatchRecord])) >= 1,
            "$first mismatch stays visible but contributes no totals even if both slots say verified");
        $db->entries[12] = calculateDiscount('100.00','10.00') + $db->entries[12];
        $db->entries[12]['discount_percent'] = '9.99';
        rule_check(D\discount_plan_admin_review(rule_snapshot($db,$ref),'verify','303')['reason'] === 'amount_mismatch',
            "$first a derived amount disagreement also blocks verification");
        $db->entries[12] = calculateDiscount('100.00','10.00') + $db->entries[12];
        $db->entries[12]['status'] = 'rejected';
        $rejected = rule_snapshot($db,$ref);
        rule_check($rejected['member_entry']['status'] === $db->entries[$first === 'member' ? 11 : 12]['status']
            && D\discount_admin_record($rejected)['review'] === 'Rejected'
            && D\discount_plan_admin_review($rejected,'verify','303')['reason'] === 'review_required'
            && rule_totals($rejected)['discount_total'] === '0.00',
            "$first individual rejection stays separate and makes the purchase ineligible");
        rule_check(D\discount_plan_admin_review($rejected,'reject','303',$db->entries[12]['reference_id'])['reason'] === 'already_rejected',
            "$first repeated rejection does not generate another transition");

        $db = new SprintDb();
        $start = rule_submit($db,$first);
        $otherAmount = rule_submit($db,$other,$start['purchase_reference'],'9.99');
        rule_check($otherAmount['code'] === 'ACCEPTED' && $otherAmount['comparison'] === 'mismatch'
            && $otherAmount['verification_at_submission'] === 'pending', "$first full workflow saves mismatching independent submissions as pending");
    }

    $db = new SprintDb();
    $refs = [];
    for ($i=0; $i<2; $i++) {
        $started = rule_submit($db,'member');
        $refs[] = $started['purchase_reference'];
        rule_submit($db,'asp',$started['purchase_reference']);
    }
    foreach (array_keys($db->entries) as $id) $db->verifiedEntry($id);
    $purchases = array_map(fn($ref)=>rule_snapshot($db,$ref),$refs);
    rule_check(rule_totals(...$purchases)['bill_total'] === '200.00' && rule_history($db,'member')['verified_count'] === 2,
        'two separate verified purchases with the same amount each count once');
    rule_check(!D\approved_discount_dependencies()->ready(), 'production participants remain gated');
    $attempt = ['attempted_at'=>1000, 'attempt_status'=>'sent', 'sent_at'=>1060];
    rule_check(D\discount_reminder_attempt_display($attempt) === ['status'=>'Sent','date'=>date('d M Y H:i',1060)],
        'confirmed attempt displays its actual sent time');
    rule_check(D\discount_reminder_attempt_display(['sent_at'=>null]+$attempt)['status'] === 'Unconfirmed',
        'sent status without a delivery time does not imply confirmed delivery');
    rule_check(D\discount_reminder_attempt_display(['sent_at'=>999]+$attempt)['status'] === 'Unconfirmed',
        'a delivery timestamp before the attempt is unconfirmed');
    rule_check(D\discount_reminder_attempt_display(['attempt_status'=>'failed','sent_at'=>null]+$attempt)['status'] === 'Failed',
        'a failed attempt without a sent timestamp remains failed');
    rule_rejects(fn()=>D\discount_reminder_draft('PUR-001','admin'), InvalidArgumentException::class,
        'reminder draft rejects recipients outside the two participant roles');
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage().PHP_EOL);
    exit(1);
}
