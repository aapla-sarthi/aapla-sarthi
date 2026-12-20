<?php
declare(strict_types=1);
namespace AaplaSarthi\Discounts\History;

use PDO;
use InvalidArgumentException;
use RuntimeException;
use DateTimeImmutable;
use Throwable;
use function AaplaSarthi\Discounts\{discount_profile_sql,discount_stored_amounts_match_sql};

require_once __DIR__.'/../workflow/participant_resolver.php';

const STATUSES = ['all'=>'All purchases','member_pending'=>'Member submission pending','asp_pending'=>'ASP submission pending','both_submitted'=>'Both submitted','neither_submitted'=>'Neither submitted'];
const REVIEWS = ['all'=>'All review states','pending'=>'Pending / incomplete','verified'=>'Both verified, amounts match','rejected'=>'At least one rejected','disputed'=>'Amounts differ','held'=>'Reconciliation hold'];

function id(mixed $value): string {
    if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]{0,19}\z/', (string)$value) || (strlen((string)$value) === 20 && strcmp((string)$value, '18446744073709551615') > 0)) throw new InvalidArgumentException('Invalid account.');
    return (string)$value;
}
function dateValue(mixed $v): string {
    if (!is_string($v) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $v)) throw new InvalidArgumentException('Use a valid date.');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v || $v < '1000-01-01' || $v > '9999-12-30') throw new InvalidArgumentException('Use a valid date.');
    return $v;
}
function filters(array $input, ?DateTimeImmutable $now = null): array {
    $now ??= new DateTimeImmutable('today');
    $f = ['period'=>'all','from'=>'','to'=>'','q'=>'','progress'=>'all','review'=>'all','financial_scope'=>'all','page'=>1];
    foreach ($f as $k=>$default) {
        if (!array_key_exists($k,$input)) continue;
        if (!is_string($input[$k]) && !is_int($input[$k])) throw new InvalidArgumentException('Invalid filter.');
        if ($k==='page') {
            if (!preg_match('/\A[1-9][0-9]{0,5}\z/', (string)$input[$k])) throw new InvalidArgumentException('Invalid page.');
            $f[$k]=(int)$input[$k];
        } else $f[$k]=trim((string)$input[$k]);
    }
    if (!isset(STATUSES[$f['progress']], REVIEWS[$f['review']]) || strlen($f['q'])>100 || !preg_match('//u',$f['q']) || preg_match('/[\x00-\x1f\x7f]/',$f['q'])) throw new InvalidArgumentException('Invalid search or status.');
    if (!in_array($f['financial_scope'], ['all', 'cleared'], true)) {
        throw new InvalidArgumentException('Invalid financial scope.');
    }
    $today=$now->format('Y-m-d');
    switch ($f['period']) {
        case 'all': $f['from']=$f['to']=''; break;
        case 'today': $f['from']=$f['to']=$today; break;
        case 'week': $f['from']=$now->modify('monday this week')->format('Y-m-d'); $f['to']=$today; break;
        case 'month': $f['from']=$now->format('Y-m-01'); $f['to']=$today; break;
        case 'custom':
            $f['from']=dateValue($f['from']); $f['to']=dateValue($f['to']);
            if ($f['from']>$f['to']) throw new InvalidArgumentException('Start date must precede end date.');
            break;
        default: throw new InvalidArgumentException('Invalid date range.');
    }
    return $f;
}
/** No role or profile comes from URL parameters. Account scope is repeated in every query. */
function profileSql(string $role): string {
    return discount_profile_sql($role, false);
}
/** Build one row per purchase. Opposite-side financial values are used only for comparison, never returned. */
function queryPlan(string $role, mixed $account, array $f, bool $withClearance = false): array {
    $clearedOnly = ($f['financial_scope'] ?? 'all') === 'cleared';
    if ($clearedOnly && !$withClearance) {
        throw new RuntimeException('The cleared financial scope requires reconciliation evidence.');
    }
    $account=id($account);
    $profile=profileSql($role);
    $own=$role==='member'?'m':'a'; $party=$role==='member'?'member_id':'asp_id';
    $name=$role==='member'?'sp.business_name':'NULL'; // ASP view intentionally exposes member code, not name/contact.
    $code=$role==='member'?'sp.asp_code':'mem.member_code';
    $match=discount_stored_amounts_match_sql();
    $progress="CASE WHEN m.id IS NOT NULL AND a.id IS NOT NULL THEN 'both_submitted' WHEN m.id IS NOT NULL THEN 'asp_pending' WHEN a.id IS NOT NULL THEN 'member_pending' ELSE 'neither_submitted' END";
    $clearance = $withClearance ? "(SELECT JSON_UNQUOTE(JSON_EXTRACT(h.reconciliation_details, '$.team_d_clearance'))
        FROM discount_reconciliation_history h WHERE h.purchase_id=p.purchase_id
        AND JSON_CONTAINS_PATH(h.reconciliation_details, 'one', '$.team_d_clearance') ORDER BY h.id DESC LIMIT 1)" : 'NULL';
    $held = $withClearance ? "WHEN $clearance = 'held' THEN 'held' " : '';
    // Before one's own submission, no opposite-side amounts or comparison result are revealed.
    $review="CASE WHEN $own.id IS NULL THEN 'pending' {$held}WHEN m.status='rejected' OR a.status='rejected' THEN 'rejected' WHEN m.id IS NOT NULL AND a.id IS NOT NULL AND NOT ($match) THEN 'disputed' WHEN ($match) AND m.status='verified' AND a.status='verified' AND m.verified_by=a.verified_by AND m.verified_at=a.verified_at AND m.entered_by=mem.user_id AND a.entered_by=sp.user_id THEN 'verified' ELSE 'pending' END";
    $base="SELECT p.purchase_id,p.purchase_reference,p.created_at AS purchase_date,$name AS counterparty_name,$code AS counterparty_code,
        $own.reference_id AS submission_reference,$own.created_at AS submission_date,$own.invoice_number,
        $own.bill_amount,$own.discount_amount,$own.discount_percent,$own.payable_amount,$own.status AS own_verification,
        $progress AS progress,$review AS review,$clearance AS clearance
        FROM discount_purchases p
        JOIN ($profile) actor ON actor.id=p.$party
        LEFT JOIN members mem ON mem.id=p.member_id
        LEFT JOIN service_providers sp ON sp.id=p.asp_id
        LEFT JOIN discount_transactions m ON m.purchase_id=p.purchase_id AND m.entry_mode='member' AND m.member_id=p.member_id AND m.asp_id IS NULL
        LEFT JOIN discount_transactions a ON a.purchase_id=p.purchase_id AND a.entry_mode='ASP' AND a.asp_id=p.asp_id AND a.member_id IS NULL";
    $params=['account'=>$account,'role'=>$role]; $where=[];
    if ($f['from']!=='') { $where[]='purchase_date >= :date_from AND purchase_date < :date_end'; $params['date_from']=$f['from'].' 00:00:00'; $params['date_end']=(new DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d').' 00:00:00'; }
    if ($f['q']!=='') {
        // Escape LIKE wildcards and escape character. Distinct placeholders for native PDO.
        $q='%'.strtr($f['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $where[]="(purchase_reference LIKE :q1 ESCAPE '!' OR submission_reference LIKE :q2 ESCAPE '!' OR counterparty_code LIKE :q3 ESCAPE '!' OR counterparty_name LIKE :q4 ESCAPE '!')";
        foreach (['q1','q2','q3','q4'] as $key) $params[$key]=$q;
    }
    if ($f['progress']!=='all') {$where[]='progress=:progress';$params['progress']=$f['progress'];}
    if ($f['review']!=='all') {$where[]='review=:review';$params['review']=$f['review'];}
    $include = $withClearance ? "review='verified' AND clearance='clear'" : "review='verified'";
    if ($clearedOnly) {
        $where[] = $include;
    }
    $source=" FROM ($base) scoped".($where?' WHERE '.implode(' AND ',$where):'');
    $availability = $withClearance ? ", COUNT(CASE WHEN review='verified' AND (clearance IS NULL OR clearance <> 'clear') THEN 1 END) = 0 AS financial_reporting_available" : '';
    $summary="SELECT COUNT(*) AS purchases,COALESCE(SUM(CASE WHEN $include THEN 1 ELSE 0 END),0) AS verified_count,COALESCE(SUM(CASE WHEN $include THEN bill_amount ELSE 0 END),0) AS bill_total,COALESCE(SUM(CASE WHEN $include THEN discount_amount ELSE 0 END),0) AS discount_total,COALESCE(SUM(CASE WHEN $include THEN payable_amount ELSE 0 END),0) AS payable_total".$availability.$source;
    $page="SELECT purchase_reference,purchase_date,counterparty_name,counterparty_code,submission_reference,submission_date,invoice_number,bill_amount,discount_amount,discount_percent,payable_amount,own_verification,progress,review,clearance".$source.' ORDER BY purchase_date DESC,purchase_id DESC LIMIT :lim OFFSET :off';
    return ['profile'=>$profile,'profile_params'=>['account'=>$account,'role'=>$role],'summary'=>$summary,'page'=>$page,'params'=>$params];
}
function pageBounds(int $count,int $requested,int $size=15): array {
    if ($count<0 || $requested<1 || $size<1 || $size>100) throw new InvalidArgumentException('Invalid pagination.');
    $pages=max(1,intdiv($count,$size)+($count%$size?1:0)); $page=min($requested,$pages);
    return ['page'=>$page,'pages'=>$pages,'offset'=>($page-1)*$size,'size'=>$size];
}
function displayMoney(mixed $value): string {
    if ($value===null) return '—';
    if ((!is_string($value)&&!is_int($value)) || !preg_match('/\A([0-9]{1,40})(?:\.([0-9]{1,2}))?\z/',(string)$value,$m)) throw new RuntimeException('Invalid amount from storage.');
    $whole=preg_replace('/\B(?=(\d{3})+(?!\d))/',',',$m[1]);
    return '₹'.$whole.'.'.str_pad($m[2]??'',2,'0');
}
function h(mixed $v): string {return htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
/** Read-only, consistent MySQL/MariaDB snapshot. Caller provides current shared session role/account. */
function loadHistory(PDO $pdo,string $role,mixed $account,array $f,bool $withClearance=false): array {
    $plan=queryPlan($role,$account,$f,$withClearance);
    if ($pdo->inTransaction()) throw new RuntimeException('History requires its own read snapshot.');
    if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION ||
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') === false ||
        !$pdo->beginTransaction()) throw new RuntimeException('History snapshot unavailable.');
    try {
        $auth=$pdo->prepare($plan['profile']); $auth->execute($plan['profile_params']);
        if (count($auth->fetchAll(PDO::FETCH_COLUMN))!==1) throw new HistoryDenied('History is not available for this account.');
        $s=$pdo->prepare($plan['summary']); $s->execute($plan['params']); $summary=$s->fetch(PDO::FETCH_ASSOC);
        if (!is_array($summary)) throw new RuntimeException('Missing summary.');
        $bounds=pageBounds((int)$summary['purchases'],$f['page']);
        $q=$pdo->prepare($plan['page']); foreach($plan['params'] as $k=>$v) $q->bindValue(':'.$k,$v,PDO::PARAM_STR);
        $q->bindValue(':lim',$bounds['size'],PDO::PARAM_INT);$q->bindValue(':off',$bounds['offset'],PDO::PARAM_INT);$q->execute();
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['missing_party'] = \missing_submission(
                in_array($row['progress'], ['asp_pending','both_submitted'],true),
                in_array($row['progress'], ['member_pending','both_submitted'],true)
            );
            $row['comparison'] = 'unresolved'; // This read has no authoritative hold evidence.
        }
        unset($row);
        if (!$pdo->commit()) throw new RuntimeException('History snapshot unavailable.');
        return ['summary'=>$summary,'rows'=>$rows,'pagination'=>$bounds];
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
final class HistoryDenied extends RuntimeException {}
