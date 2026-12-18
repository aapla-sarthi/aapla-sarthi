<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || PDO::getAvailableDrivers() !== []) exit(1);
define('DISCOUNT_SPRINT_TESTS', true);
require __DIR__ . '/sprint_fixtures.php';
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

$checks = 0;
function check_sprint(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
    echo "PASS $message\n";
}

function sprint_input(D\DiscountFormTokens $tokens, D\DiscountParticipant $actor, ?string $reference = null): array
{
    return [
        'action'=>$reference === null ? 'initiate' : 'join', 'purchase_reference'=>$reference,
        'form_token'=>$tokens->issue($actor, time()), 'csrf_token'=>'csrf-ok',
        'member_code'=>'M-11', 'asp_code'=>'ASP-22', 'bill_amount'=>'100.00','discount_amount'=>'10.00',
        'card_number'=>'H-123','service_delivered'=>'Eye exam','invoice_number'=>'',
    ];
}

function sprint_post(SprintDb $db, D\DiscountFormTokens $tokens, array $post): array
{
    $boundary = new D\SessionDiscountBoundary($db, $tokens);
    $actor = $boundary->currentParticipant();
    $deps = new D\DiscountDependencies($db, $db->facts(...));
    $id = D\process_discount_entry($post, $boundary, $tokens, ...$deps->components($db));
    return $tokens->result($actor, $id, time()) + ['handle'=>$id];
}

try {
    $_SERVER['REQUEST_METHOD']='POST';
    $member = new D\DiscountParticipant(101, 'member', 11);
    $asp = new D\DiscountParticipant(202, 'asp', 22);
    foreach (['member','asp'] as $first) {
        $db = new SprintDb();
        $sessionA = $sessionB = [];
        $a = new D\DiscountFormTokens($sessionA, 1800, 100);
        $b = new D\DiscountFormTokens($sessionB, 1800, 100);
        SprintDb::$role=$first;
        [$starter,$other] = $first === 'member' ? [$member,$asp] : [$asp,$member];
        $boundary = new D\SessionDiscountBoundary($db,$a);
        check_sprint($boundary->currentParticipant() == $starter, "$first uses profile, not account ID");
        $post = sprint_input($a,$starter);
        $secondTab = sprint_input($a,$starter);
        check_sprint($post['form_token'] !== $secondTab['form_token'], "$first distinct tab tokens");
        check_sprint(!$b->accepts($starter,$post['form_token'],time()), "$first cross-session denied");
        check_sprint(!$a->accepts($other,$post['form_token'],time()), "$first cross-account denied");
        check_sprint(!$a->accepts(new D\DiscountParticipant($starter->userId,$first,55),$post['form_token'],time()), "$first wrong profile denied");
        check_sprint(sprint_post($db,$a,['csrf_token'=>'invalid']+$post)['code']==='FORBIDDEN', "$first bad CSRF");
        check_sprint(sprint_post($db,$a,['role'=>'admin']+$post)['code']==='INVALID_INPUT', "$first reject role injection");
        check_sprint(sprint_post($db,$a,['payable_amount'=>'0']+$post)['code']==='INVALID_INPUT', "$first reject financial override");
        $clarify=['action'=>'clarify','csrf_token'=>'csrf-ok','form_token'=>$post['form_token']];
        check_sprint(D\submit_discount($clarify,$boundary)['code']==='CLARIFICATION_REQUIRED', "$first clarify without write providers");
        check_sprint(D\submit_discount($clarify+['bill_amount'=>'2'],$boundary)['code']==='INVALID_REQUEST', "$first strict clarification");
        $_SERVER['REQUEST_METHOD']='GET';
        check_sprint(D\submit_discount($clarify,$boundary)['code']==='INVALID_REQUEST', "$first POST only");
        $_SERVER['REQUEST_METHOD']='POST';
        check_sprint(!D\approved_discount_dependencies()->ready(), "$first production write gate closed");
        check_sprint(D\submit_discount($post,$boundary,...D\approved_discount_dependencies()->components($db))['code']==='UNAVAILABLE', "$first no storage evidence");
        $db->noFacts=true;
        check_sprint(sprint_post($db,$a,$post)['code']==='UNAVAILABLE', "$first unavailable facts");
        $db->noFacts=false;
        $db->card='H-999';
        check_sprint(sprint_post($db,$a,$post)['code']==='INVALID_INPUT', "$first wrong selected card");
        $db->card='H-123';
        $db->badReadback=true;
        check_sprint(sprint_post($db,$a,$post)['code']==='UNAVAILABLE', "$first reject trigger drift");
        check_sprint(!$db->purchases && !$db->receipts && !$db->entries && !$db->context, "$first complete rollback");
        $db->badReadback=false;
        $one=sprint_post($db,$a,$post);
        check_sprint($one['code']==='ACCEPTED', "$first starts purchase");
        $ref=$one['purchase_reference'];
        check_sprint((new D\DiscountReferences())->acceptsPurchase($ref), "$first automatic public reference");
        check_sprint($db->entries[11]['invoice_number']===null, "$first optional invoice");
        check_sprint($db->context[11]['service_delivered']==='Eye exam' && $db->context[11]['card_id']==='41', "$first validated service and card");
        check_sprint(!str_contains(json_encode($one),$post['form_token']) && !isset($one['requestDigest']), "$first receipt privacy");
        check_sprint($a->result($starter,$one['handle'],time())===null, "$first success flash read once");
        $db->active=false;
        check_sprint(D\submit_discount($post,$boundary,...(new D\DiscountDependencies($db,$db->facts(...)))->components($db))['code']==='FORBIDDEN', "$first revoked account cannot replay");
        $db->active=true;
        $again=sprint_post($db,$a,['csrf_token'=>'rotated']+$post);
        check_sprint($again['code']==='REPLAYED' && $again['reference_id']===$one['reference_id'], "$first rotated CSRF recovers receipt");
        check_sprint(sprint_post($db,$a,['invoice_number'=>'CHANGED']+$post)['code']==='RETRY_CONFLICT', "$first reject changed retry");
        check_sprint(sprint_post($db,$a,sprint_input($a,$starter,$ref))['code']==='DUPLICATE_SUBMISSION', "$first reject occupied role");
        check_sprint(count($db->entries)===1 && count($db->purchases)===1, "$first no duplicate writes");
        SprintDb::$role='admin';
        $p=D\get_discount_review($db,$ref);
        $p['purchase_created_at']=1000;
        $r=D\discount_admin_record($p);
        check_sprint($r['missing']===$other->entryMode && $r['comparison']==='unresolved', "$first correct missing party");
        check_sprint(D\discount_discrepancies([$r])===[], "$first absent amount is not zero");
        $policy=['initialDelay'=>60,'maxReminders'=>1];
        check_sprint(!D\discount_reminder_preview($p,null,$policy,1060)['eligible'], "$first no assumed clearance");
        $p['reconciliation_required']=false;
        check_sprint(!D\discount_reminder_preview($p,null,null,1060)['eligible'], "$first no default schedule");
        $due=D\discount_reminder_preview($p,null,$policy,1060);
        check_sprint($due['eligible'] && $due['recipient_type']===$other->entryMode, "$first missing participant eligible under fixture policy");
        check_sprint($due['event_key']===D\discount_reminder_preview($p,null,$policy,1061)['event_key'], "$first stable occurrence key");
        SprintDb::$role=strtolower($other->entryMode);
        $model=D\discount_entry_form($db,$b);
        check_sprint($model['pending']===[['purchase_reference'=>$ref,'created_at'=>1000]], "$first private pending purchase projection");
        check_sprint(!$model['ready'] && $model['form_token']===null, "$first no production write grant before approval");
        try { D\discount_admin_data($db,1,'',false,$db); $caught=false; }
        catch (D\SubmissionRejected $e) { $caught=true; }
        check_sprint($caught && !$db->inTransaction(), "$first participant denied dashboard and transaction closed");
        check_sprint(D\get_discount_review($db,$ref)===null, "$first participant denied Admin read");
        $join=sprint_input($b,$other,$ref);
        check_sprint(sprint_post($db,$b,['purchase_reference'=>'PUR-'.str_repeat('a',32)]+$join)['code']==='ASSOCIATION_UNRESOLVED', "$first incorrect purchase number");
        $profileColumn = 'purchase_'.strtolower($other->entryMode).'_id';
        $db->purchases[$ref][$profileColumn]='99';
        check_sprint(sprint_post($db,$b,$join)['code']==='ASSOCIATION_UNRESOLVED', "$first reference bound to another participant");
        $db->purchases[$ref][$profileColumn]=$other->profileId;
        $db->entries[11]['entered_by']='303';
        check_sprint(D\discount_entry_form($db,$b)['pending']===[], "$first proxy entry omitted from pending selector");
        check_sprint(sprint_post($db,$b,$join)['code']==='REVIEW_REQUIRED', "$first proxy entry cannot act as an independent submission");
        $proxy=D\discount_purchase_rows($db,$ref);
        $proxy['reconciliation_required']=false;
        check_sprint(!D\discount_reminder_preview($proxy,null,$policy,1060)['eligible'],
            "$first proxy entry cannot start a missing-party reminder");
        $db->entries[11]['entered_by']=$starter->userId;
        $db->hold=true;
        check_sprint(sprint_post($db,$b,$join)['code']==='RECONCILIATION_REQUIRED', "$first targeted hold");
        $db->hold=false;
        $db->entries[11]['status']='verified';
        check_sprint(sprint_post($db,$b,$join)['code']==='REVIEW_REQUIRED', "$first one-sided Admin conflict exposed");
        $db->entries[11]['status']='pending';
        $join['invoice_number']='ASP-9';
        if ($first==='asp') $join['discount_amount']='9.99';
        $two=sprint_post($db,$b,$join);
        check_sprint($two['code']==='ACCEPTED' && $two['purchase_reference']===$ref, "$first second participant joins");
        check_sprint(count($db->entries)===2 && $db->entries[11]['purchase_id']===$db->entries[12]['purchase_id'], "$first shared parent and separate rows");
        check_sprint($one['reference_id']!==$two['reference_id'] && count($db->receipts)===2, "$first separate receipts");
        check_sprint($db->entries[12]['invoice_number']==='ASP-9' && $db->entries[11]['invoice_number']===null, "$first independent invoices");
        SprintDb::$role='admin';
        [$records]=D\discount_admin_data($db,1,$ref,false,$db);
        $item=$records[0];
        check_sprint($item['progress']==='both_submitted' && $item['missing']===null, "$first complete progress");
        check_sprint($item['comparison']===($first==='member'?'matched':'mismatch'), "$first exact money comparison");
        check_sprint(($item['differences']['discount']??null)===($first==='member'?null:'0.01'), "$first penny discrepancy");
        check_sprint(count(D\discount_admin_transactions($records))===2, "$first Admin separates slots");
        $complete=D\get_discount_review($db,$ref);
        $complete['reconciliation_required']=false;
        check_sprint(D\discount_reminder_preview($complete,null,$policy,2000)['reason']==='both_submitted', "$first suppress stale reminder");
        $db->verifiedEntry(11);
        $db->verifiedEntry(12);
        if ($first === 'member') {
            $db->entries[11]['entered_by']='303';
            $proxy = D\get_discount_review($db,$ref);
            $proxy['reconciliation_required'] = false;
            [$proxyRecords]=D\discount_admin_data($db,1,'',false,$db);
            check_sprint(D\discount_purchase_review_policy($proxy)['verification']==='nonparticipant_submission'
                && D\discount_report_totals(D\discount_report_rows($proxyRecords))['verified_count']===0,
                'a proxy-authored slot blocks verification and contributes nothing to verified totals');
            $db->entries[11]['entered_by']=$starter->userId;
        }
        [$records]=D\discount_admin_data($db,1,'',false,$db);
        $summary=D\discount_report_totals(D\discount_report_rows($records));
        check_sprint($summary['purchases']===1 && $summary['bill_total']===($first==='member'?'100.00':'0.00'), "$first one purchase, disputed excluded");
        check_sprint($summary['discount_total']===($first==='member'?'10.00':'0.00'), "$first exact discount total");
        $report = ['q'=>'', 'date'=>'', 'status'=>'all', 'group'=>'all'];
        [, , , , , $disabledReport] = D\discount_admin_data($db,1,'',false,null,report:$report);
        check_sprint(!$disabledReport['financial_reporting_available'] && $disabledReport['purchases'] === 1
            && $disabledReport['bill_total'] === '0.00', "$first no financial report without approved evidence");
        if ($first === 'member') {
            [, , , , , $clearedReport] = D\discount_admin_data($db,1,'',false,$db,report:$report);
            check_sprint($clearedReport['financial_reporting_available'] && $clearedReport['verified_count'] === 1
                && $clearedReport['bill_total'] === '100.00', 'one cleared verified purchase counts once');
            $db->holdUnrecorded = true;
            [, , , , , $unresolvedReport] = D\discount_admin_data($db,1,'',false,$db,report:$report);
            $db->holdUnrecorded = false;
            check_sprint(!$unresolvedReport['financial_reporting_available'] && $unresolvedReport['verified_count'] === 0,
                'an unrecorded hold decision withholds totals even with an evidence provider');
        }
        $db->hold=true;
        [$held]=D\discount_admin_data($db,1,$ref,false,$db);
        $heldRows=D\discount_report_rows($held);
        check_sprint($heldRows[0]['status']==='Held' && D\discount_report_totals($heldRows)['verified_count']===0, "$first held amounts excluded from Admin totals");
        $db->hold=false;
        $legacyReference = 'PUR-' . str_repeat('a', 32);
        $db->purchases[$ref]['purchase_reference'] = $legacyReference;
        [$wrongCase]=D\discount_admin_data($db,1,strtolower($legacyReference),false,$db);
        $db->purchases[$ref]['purchase_reference'] = $ref;
        check_sprint($wrongCase===[], "$first exact reference despite loose database collation");
        try { D\discount_report_rows([$records[0],$records[0]]); $caught=false; } catch (RuntimeException) { $caught=true; }
        check_sprint($caught, "$first duplicate report fails closed");
        SprintDb::$role=$first;
        $history=D\History\loadHistory($db,$first,current_user_id(),D\History\filters([]));
        check_sprint($history['rows'][0]['missing_party']===null && $history['rows'][0]['progress']==='both_submitted'
            && $history['rows'][0]['comparison']==='unresolved', "$first history reflects both saved entries");
        check_sprint($history['rows'][0]['submission_reference']===$one['reference_id']
            && $history['summary']['discount_total']===($first==='member'?'10.00':'0.00'),
            "$first history uses its own receipt and excludes mismatching pairs");
        $db->lost=true;
        $uncertain=sprint_post($db,$a,$secondTab);
        check_sprint($uncertain['code']==='UNAVAILABLE' && $uncertain['can_retry'], "$first independent tab lost acknowledgement");
        check_sprint($a->recover($other,$uncertain['handle'],time())===null, "$first private recovery owner");
        check_sprint(sprint_post($db,$a,['bill_amount'=>'120.00']+$secondTab)['code']==='RETRY_CONFLICT', "$first cannot edit uncertain submission");
        for ($j=0;$j<70;$j++) $a->flash($starter,D\discount_failure('INVALID_REQUEST'),time());
        check_sprint(count($sessionA['team_d']['messages'])===65, "$first bounded notices retain one recovery");
        check_sprint($a->recover($starter,$uncertain['handle'],time())['bill_amount']==='100.00', "$first original amount survives notice eviction");
        $resume=['resume'=>$uncertain['handle'],'csrf_token'=>'rotated'];
        check_sprint(sprint_post($db,$a,$resume+['bill_amount'=>'999'])['code']==='INVALID_REQUEST', "$first retry rejects extra fields");
        $recovered=sprint_post($db,$a,$resume);
        check_sprint($recovered['code']==='REPLAYED' && $recovered['purchase_reference']!==$ref, "$first separate sale recovered after lost response");
        check_sprint(count($db->purchases)===2 && count($db->entries)===3, "$first no new sale on retry");
        check_sprint($a->recover($starter,$uncertain['handle'],time())===null, "$first cleared recovery");
        check_sprint(!$a->accepts($starter,$post['form_token'],time()+1801), "$first expired grant");
        check_sprint($sessionA['team_d']['grants']===[], "$first expired grant cleanup");
    }
    $db = new SprintDb();
    SprintDb::$role='member';
    $login=[];
    $grants=new D\DiscountFormTokens($login,1800,100);
    $gold=sprint_input($grants,$member);
    $gold['card_number']=$db->verifiedCard=$db->card='G-123';
    check_sprint(sprint_post($db,$grants,$gold)['code']==='UNAVAILABLE' && !$db->entries,
        'health record with gold prefix cannot prove eligibility');
    $db->cardType='gold';
    $db->verifiedCard='G-456';
    check_sprint(sprint_post($db,$grants,$gold)['code']==='UNAVAILABLE' && !$db->purchases,
        'verified context must match the selected card');
    $db->verifiedCard='G-123';
    check_sprint(sprint_post($db,$grants,$gold)['code']==='ACCEPTED'
        && $db->context[11]['card_number']==='G-123' && $db->context[11]['card_type']==='gold',
        'verified gold card preserved through storage readback');
    $newLogin=new D\DiscountFormTokens($login,1800,101);
    check_sprint(!$newLogin->accepts($member,$gold['form_token'],time()), 'new login invalidates old grants');
    check_sprint(sprint_post($db,$newLogin,$gold)['code']==='FORBIDDEN' && count($db->entries)===1,
        'same account cannot replay through a different login');

    foreach (['INVALID_REQUEST','FORBIDDEN','INVALID_INPUT','CLARIFICATION_REQUIRED','ASSOCIATION_UNRESOLVED',
              'RECONCILIATION_REQUIRED','RETRY_CONFLICT','DUPLICATE_SUBMISSION','REVIEW_REQUIRED','UNAVAILABLE','unknown'] as $code) {
        $notice=D\discount_public_result(['code'=>$code,'message'=>'secret SQL','form_token'=>'secret']);
        check_sprint($notice===D\discount_failure($code) && !str_contains(json_encode($notice),'secret'), "public $code redaction");
    }
    $module=dirname(__DIR__,2);
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module));
    $count=0;
    foreach ($files as $f) {
        if ($f->getExtension()!=='php' || str_contains(str_replace('\\','/',$f->getPathname()),'/tests/')) continue;
        $source=file_get_contents($f->getPathname());
        if (preg_match('~(?:require|include).*?(?:tests/|doubles\.php)|EvidenceDouble|ScriptedPdo|\?role=|TEMP[-_]PUR|DEMO REPORT~i',$source)) {
            throw new RuntimeException('Unexpected test reference in '.$f->getFilename());
        }
        ++$count;
    }
    check_sprint($count>=30,'production imports and preview scan');
    echo "Sprint integration: $checks passed, 0 failed\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage().PHP_EOL);
    exit(1);
}
