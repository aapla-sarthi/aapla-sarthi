<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../validation/submission_eligibility.php';
use function AaplaSarthi\Discounts\Validation\validateEligibleSubmission;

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
$input=['member_code'=>'MEM1','asp_code'=>'ASP1','bill_amount'=>'1000','discount_amount'=>'250'];
$calls=0;
$resolver=function(PDO $db, array $data, string $day) use (&$calls): array {
    ++$calls;
    // Synthetic fixtures only, dates relative to the server-selected date.
    $date=new DateTimeImmutable($day);
    return [
        'membership'=>['member_id'=>'10','lookup_code'=>'MEM1','status'=>'active','payment_verified'=>true,
            'activation_date'=>$date->modify('-1 day')->format('Y-m-d'),'expiry_date'=>$date->modify('+1 day')->format('Y-m-d'),'allowed_category_ids'=>['3']],
        'partner'=>['id'=>'20','category_id'=>'3','authorised'=>true,'active'=>true],
        'offer'=>['id'=>'O1','partner_id'=>'20','category_id'=>'3','approved'=>true,'conditions_met'=>true,'type'=>'percentage','min_percent'=>'20','max_percent'=>'30'],
    ];
};
$db=new WrapperTestPDO();
$r=validateEligibleSubmission($db,$input+['entered_by'=>999,'entry_mode'=>'ASP','offer_id'=>'fake','discount_percent'=>'99'],$resolver);
check('member wrapper accepts eligible submission', $r['ok'] && $r['data']['entered_by']===5 && $r['data']['entry_mode']==='member');
check('wrapper ignores client-derived fields', $r['ok'] && $r['data']['offer_id']==='O1' && $r['data']['discount_percent']==='25.00' && $r['data']['payable_amount']==='750.00');
check('prepared query parameters match actor and codes', $db->executions===[['actor',['id'=>5,'role'=>'member']],['member',['member_code'=>'MEM1','card_number'=>'MEM1']],['partner',['code'=>'ASP1']]]);
$actorRole='asp'; $actorId=6;
$r=validateEligibleSubmission(new WrapperTestPDO(),$input,$resolver);
check('ASP wrapper accepts own submission', $r['ok'] && $r['data']['entered_by']===6 && $r['data']['entry_mode']==='ASP');
$actorRole='member'; $actorId=5;
foreach (['guest','admin','wrong owner','disabled actor','unknown member','ambiguous member','unknown partner','invalid bill'] as $case) {
    $db=new WrapperTestPDO(); $in=$input; $actorRole='member'; $actorId=5;
    switch ($case) {
        case 'guest': $actorId=null; break;
        case 'admin': $actorRole='admin'; break;
        case 'wrong owner': $actorId=7; break;
        case 'disabled actor': $db->actorActive=false; break;
        case 'unknown member': $db->members=[]; break;
        case 'ambiguous member': $db->members[]=['id'=>11,'user_id'=>7]; break;
        case 'unknown partner': $db->partner=false; break;
        case 'invalid bill': $in['bill_amount']='0'; break;
    }
    $before=$calls; $r=validateEligibleSubmission($db,$in,$resolver);
    check("$case rejected before eligibility resolver", !$r['ok'] && $r['data']===null && $calls===$before);
}
$actorRole='member'; $actorId=5;
foreach (['missing facts','wrong membership','unapproved offer','resolver exception','database exception'] as $case) {
    $db=new WrapperTestPDO();
    if ($case==='database exception') { $db->throwOn='actor'; }
    $bad=function(PDO $pdo,array $data,string $day) use ($resolver,$case): mixed {
        if ($case==='resolver exception') { throw new RuntimeException('Synthetic private failure'); }
        if ($case==='missing facts') { return null; }
        $facts=$resolver($pdo,$data,$day);
        if ($case==='wrong membership') { $facts['membership']['member_id']='11'; }
        if ($case==='unapproved offer') { $facts['offer']['approved']=false; }
        return $facts;
    };
    $r=validateEligibleSubmission($db,$input,$bad);
    check("$case fails closed", !$r['ok'] && $r['data']===null && !str_contains(json_encode($r),'Synthetic'));
}
echo "$passed passed; $failed failed\n"; exit($failed ? 1 : 0);
