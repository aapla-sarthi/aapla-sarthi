<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/card_payments.php';

// Reconstruct from immutable payment and renewal timestamps, never from an
// already corrected expiry. Preserve the original renewal ledger for auditing.
function paid_backfill(PDO $db, bool $apply, callable $report): array
{
    $totals = ['checked'=>0, 'changed'=>0, 'review'=>0];
    $db->beginTransaction();
    try {
        $cards = cards_query($db, "SELECT c.*, r.registration_date AS registered, r.amount AS registration_amount,
            r.activation_date AS activated, r.expiry_date AS expires, CURDATE() AS today
            FROM member_cards c JOIN member_registrations r
            ON r.id=c.registration_id AND r.member_id=c.member_id AND r.card_type=c.card_type
            WHERE r.status='successful' AND r.amount>0 AND r.registration_type<>'health_awareness'
            ORDER BY c.id".($apply ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cards as $c) {
            ++$totals['checked'];
            $id = $c['id'];
            $payments = cards_query($db, "SELECT payment_date, amount FROM payments WHERE registration_id=?
                AND (member_id=? OR member_id IS NULL) AND status='successful' AND amount>0
                AND verification_status='verified' AND refund_status='none' AND refunded_amount=0
                AND (gateway IS NULL OR gateway<>'Razorpay-renewal')",
                [$c['registration_id'], $c['member_id']])->fetchAll(PDO::FETCH_ASSOC);
            $renewals = cards_query($db, "SELECT renewed_at,old_expiry_date,new_expiry_date FROM card_renewals WHERE card_id=?
                AND renewal_status='successful' ORDER BY renewed_at,id", [$id])->fetchAll(PDO::FETCH_ASSOC);
            try {
                if (count($payments)!==1 || !$payments[0]['payment_date'] ||
                    ($c['payment_date'] && $c['payment_date']!==$payments[0]['payment_date'])) {
                    throw new DomainException('Check initial verified payment');
                }
                if ($payments[0]['amount'] !== $c['registration_amount']) {
                    throw new DomainException('Initial payment amount differs from registration');
                }
                $registered = $payments[0]['payment_date'];
                foreach ($renewals as $index => $entry) {
                    if ($index && $entry['old_expiry_date'] !== $renewals[$index-1]['new_expiry_date']) {
                        throw new DomainException('Conflicting renewal history');
                    }
                }
                $dates = paid_schedule($registered, array_column($renewals, 'renewed_at'));
            } catch (DomainException $e) {
                ++$totals['review'];
                $report("REVIEW card $id: ".$e->getMessage());
                continue;
            }
            $act = $dates['activation'];
            $exp = $dates['expiry'];
            $state = in_array($c['status'], ['blocked','cancelled'], true) ? $c['status'] :
                paid_state(['payment_date'=>$registered,'activation_date'=>$act,'expiry_date'=>$exp], $c['today']);
            if ([$c['registration_date'],$c['registered'],$c['payment_date'],$c['activation_date'],
                $c['activated'],$c['expiry_date'],$c['expires'],$c['status']] ===
                [$registered,$registered,$registered,$act,$act,$exp,$exp,$state]) {
                continue;
            }
            ++$totals['changed'];
            $report("Card $id: {$c['registration_date']} / {$c['activation_date']} / {$c['expiry_date']} / {$c['status']} -> $registered / $act / $exp / $state");
            if ($apply) {
                cards_query($db, "UPDATE member_cards SET registration_date=?, payment_date=?,
                    activation_date=?, expiry_date=?, status=?, pdf_path=NULL, generation_status='pending',
                    generated_at=NULL WHERE id=?", [$registered,$registered,$act,$exp,$state,$id]);
                cards_query($db, "UPDATE member_registrations SET registration_date=?,activation_date=?,
                    expiry_date=? WHERE id=?", [$registered,$act,$exp,$c['registration_id']]);
            }
        }
        $db->commit();
        return $totals;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $db = cards_payment_db();
    $target = cards_query($db, 'SELECT DATABASE()')->fetchColumn();
    $apply = $argc===2 && $argv[1]==='--apply='.$target;
    if ($argc>1 && !$apply && $argv[1]!=='--preview') {
        exit("Use --preview or --apply=<configured database name>\n");
    }
    echo ($apply ? 'APPLY ' : 'PREVIEW ').$target."\n";
    $stats = paid_backfill($db, $apply, static function ($line) { echo $line."\n"; });
    echo json_encode($stats)."\n";
    exit($stats['review'] ? 2 : 0);
}
