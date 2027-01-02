<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../validation/purchase_validation.php';
use function AaplaSarthi\Discounts\Validation\validatePurchaseSubmission;
use function AaplaSarthi\Discounts\Validation\validatePurchaseSelection;

// Isolated test doubles only. Do not include shared auth.php or connect to a database.
$actorRole = 'member'; $actorId = 5;
function current_user_role(): ?string { global $actorRole; return $actorRole; }
function current_user_id(): int|string|null { global $actorId; return $actorId; }
final class WrapperTestStatement extends PDOStatement {
    public function __construct(private WrapperTestPDO $db, private string $kind) {}
    public function execute(?array $params = null): bool {
        $this->db->executions[] = [$this->kind, $params];
        if ($this->db->throwOn === $this->kind) { throw new PDOException('Synthetic database failure'); }
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->db->actorActive ? 5 : false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->db->members; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->db->partner; }
}
final class WrapperTestPDO extends PDO {
    public array $executions = [];
    public bool $actorActive = true;
    public array $members = [['id'=>10,'user_id'=>5]];
    public array|false $partner = ['id'=>20,'user_id'=>6];
    public ?string $throwOn = null;
    public function __construct() {} // Deliberately no database connection.
    public function inTransaction(): bool { return true; }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $kind = match (true) {
            str_contains($query, 'FROM users u') => 'actor',
            str_contains($query, 'FROM members m') => 'member',
            str_contains($query, 'FROM service_providers') => 'partner',
            default => throw new LogicException('Unexpected query in test double'),
        };
        return new WrapperTestStatement($this, $kind);
    }
}
$passed=0; $failed=0;
function check(string $name, bool $ok): void {
    global $passed,$failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($ok) { ++$passed; } else { ++$failed; }
}
foreach ([
    ['new absent', ['purchase_mode'=>'new'], true],
    ['new empty', ['purchase_mode'=>'new','purchase_reference'=>''], true],
    ['new null', ['purchase_mode'=>'new','purchase_reference'=>null], true],
    ['new injected ref', ['purchase_mode'=>'new','purchase_reference'=>'PUR1'], false],
    ['missing mode', [], false], ['unknown mode',['purchase_mode'=>'update'],false],
    ['existing absent',['purchase_mode'=>'existing'],false],
    ['existing empty',['purchase_mode'=>'existing','purchase_reference'=>''],false],
    ['existing array',['purchase_mode'=>'existing','purchase_reference'=>[]],false],
    ['existing numeric',['purchase_mode'=>'existing','purchase_reference'=>123],false],
    ['existing control',['purchase_mode'=>'existing','purchase_reference'=>"PUR\n1"],false],
    ['existing space',['purchase_mode'=>'existing','purchase_reference'=>' PUR1'],false],
    ['existing too long',['purchase_mode'=>'existing','purchase_reference'=>str_repeat('x',101)],false],
    ['existing invalid utf8',['purchase_mode'=>'existing','purchase_reference'=>"\xff"],false],
    ['existing max length',['purchase_mode'=>'existing','purchase_reference'=>str_repeat('x',100)],true],
    ['existing valid',['purchase_mode'=>'existing','purchase_reference'=>'PUR-001'],true],
] as [$name,$in,$expected]) { check($name,validatePurchaseSelection($in)['ok']===$expected); }
$input=['member_code'=>'MEM1','asp_code'=>'ASP1','bill_amount'=>'1000','discount_amount'=>'250'];
$resolveFacts=function(PDO $db,array $data,string $day): array {
    $date=new DateTimeImmutable($day);
    return [
        'membership'=>['member_id'=>'10','lookup_code'=>'MEM1','status'=>'active','payment_verified'=>true,
            'activation_date'=>$date->modify('-1 day')->format('Y-m-d'),'expiry_date'=>$date->modify('+1 day')->format('Y-m-d'),
            'allowed_category_ids'=>['3'],'card_id'=>90,'card_type'=>'health','package_id'=>'P2','private'=>'secret'],
        'partner'=>['id'=>'20','category_id'=>'3','authorised'=>true,'active'=>true],
        'offer'=>['id'=>'O1','partner_id'=>'20','category_id'=>'3','approved'=>true,'conditions_met'=>true,'type'=>'percentage','min_percent'=>'20','max_percent'=>'30'],
    ];
};
$lookupCalls=0;
$row=['purchase_id'=>42,'purchase_reference'=>'PUR-001','member_id'=>10,'asp_id'=>20,'card_id'=>90,'offer_id'=>'O1','private'=>'secret'];
$lookup=function(PDO $db,string $ref,array $data) use (&$lookupCalls,$row): ?array {
    ++$lookupCalls; return $ref==='PUR-001' ? $row : null;
};
foreach ([['member',5,'member'],['asp',6,'ASP']] as [$actorRole,$actorId,$expectedMode]) {
    $before=$lookupCalls;
    $r=validatePurchaseSubmission(new WrapperTestPDO(),$input+['purchase_mode'=>'new','purchase_id'=>999,'card_id'=>999,'offer_id'=>'fake','discount_percent'=>'99'],$resolveFacts,$lookup);
    check("$actorRole new purchase",$r['ok'] && $r['data']['purchase_reference']===null && $r['data']['purchase_id']===null && $r['data']['entry_mode']===$expectedMode && $lookupCalls===$before);
    check("$actorRole returns trusted card and financial details",$r['ok'] && $r['data']['card_id']==='90' && $r['data']['package_id']==='P2' && $r['data']['category_id']==='3' && $r['data']['offer_id']==='O1' && $r['data']['discount_percent']==='25.00' && $r['data']['payable_amount']==='750.00');
    $r=validatePurchaseSubmission(new WrapperTestPDO(),$input+['purchase_mode'=>'existing','purchase_reference'=>'PUR-001','purchase_id'=>999],$resolveFacts,$lookup);
    check("$actorRole existing purchase",$r['ok'] && $r['data']['purchase_reference']==='PUR-001' && $r['data']['purchase_id']==='42' && $r['data']['invoice_number']===null && $lookupCalls===$before+1);
    check("$actorRole no private data",$r['ok'] && !str_contains(json_encode($r),'secret'));
}
$actorRole='member'; $actorId=5;
$existing=$input+['purchase_mode'=>'existing','purchase_reference'=>'PUR-001'];
foreach (['missing','wrong member','wrong ASP','wrong card','wrong offer','wrong reference','missing ID','unbound party','bad resolver','lookup exception'] as $case) {
    $bad=function() use ($case,$row): mixed { return match($case) {
        'missing'=>null,'wrong member'=>array_replace($row,['member_id'=>11]),'wrong ASP'=>array_replace($row,['asp_id'=>21]),
        'wrong card'=>array_replace($row,['card_id'=>91]),'wrong offer'=>array_replace($row,['offer_id'=>'O2']),
        'wrong reference'=>array_replace($row,['purchase_reference'=>'PUR-002']),'missing ID'=>array_replace($row,['purchase_id'=>null]),
        'unbound party'=>array_replace($row,['asp_id'=>null]),'bad resolver'=>true, default=>throw new RuntimeException('private exception'),
    }; };
    $r=validatePurchaseSubmission(new WrapperTestPDO(),$existing,$resolveFacts,$bad);
    check("reject $case",!$r['ok'] && $r['data']===null && !str_contains(json_encode($r),'private exception'));
}
foreach (['missing card','wrong type','missing package','expired','unapproved'] as $case) {
    $bad=function(PDO $db,array $d,string $day) use ($resolveFacts,$case): array {
        $f=$resolveFacts($db,$d,$day);
        switch($case){case 'missing card': unset($f['membership']['card_id']); break;case 'wrong type': $f['membership']['card_type']='unknown'; break;
        case 'missing package': unset($f['membership']['package_id']); break;case 'expired': $f['membership']['expiry_date']='2000-01-01'; break;case 'unapproved': $f['offer']['approved']=false; break;}
        return $f;
    };
    $before=$lookupCalls;
    $r=validatePurchaseSubmission(new WrapperTestPDO(),$existing,$bad,$lookup);
    check("reject $case before purchase lookup",!$r['ok'] && $r['data']===null && $lookupCalls===$before);
}
$actorId=999; $before=$lookupCalls;
$r=validatePurchaseSubmission(new WrapperTestPDO(),$existing,$resolveFacts,$lookup);
check('wrong account cannot lookup purchase',!$r['ok'] && $lookupCalls===$before);
$actorId=5;
$r=validatePurchaseSubmission(new WrapperTestPDO(),array_replace($existing,['discount_amount'=>'200','invoice_number'=>'INV-2']),$resolveFacts,$lookup);
check('second party may submit different independently valid amounts',$r['ok'] && $r['data']['discount_amount']==='200.00' && $r['data']['invoice_number']==='INV-2');
echo "$passed passed; $failed failed\n"; exit($failed ? 1 : 0);
