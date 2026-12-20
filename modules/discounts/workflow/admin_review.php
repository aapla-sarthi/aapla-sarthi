<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use RuntimeException;

require_once __DIR__ . '/reminders.php';
require_once __DIR__ . '/review_policy.php';
require_once __DIR__ . '/eligibility_resolver.php';
require_once __DIR__ . '/participant_resolver.php';
require_once __DIR__ . '/../storage/history.php';
require_once __DIR__ . '/../storage/review.php';
require_once __DIR__ . '/../storage/reminders.php';

/** Exact integer paise. A missing entry is never a zero-valued entry. */
function discount_difference(string $left, string $right): string
{
    $difference = abs((int) str_replace('.', '', discount_decimal($left))
        - (int) str_replace('.', '', discount_decimal($right)));
    return intdiv($difference, 100) . '.' . str_pad((string) ($difference % 100), 2, '0', STR_PAD_LEFT);
}

/** One read model across dashboard, comparison, discrepancy, reporting and reminder screens. */
function discount_admin_record(array $purchase): array
{
    $policy = discount_purchase_review_policy($purchase);
    $slots = [];
    foreach (['member_entry','asp_entry'] as $key) {
        $row = $purchase[$key];
        if ($row === null) {
            $slots[$key] = null;
            continue;
        }
        $amounts = discount_canonical_amounts($row);
        $slots[$key] = [
            'bill' => $amounts['bill_amount'], 'discount' => $amounts['discount_amount'],
            'payable' => $amounts['payable_amount'], 'percent' => $amounts['discount_percent'],
            'receipt' => $row['reference_id'], 'invoice' => $row['invoice_number'],
            'status' => ucfirst($row['status']),
        ];
    }
    $member = $slots['member_entry'];
    $asp = $slots['asp_entry'];
    $progress = \determine_submission_status($member !== null, $asp !== null);
    $missing = \missing_submission($member !== null, $asp !== null);
    $clearance = $purchase['reconciliation_required'] ?? null;
    $comparison = $clearance === false ? $policy['financial_comparison'] : 'unresolved';
    $differences = [];
    if ($member && $asp) {
        foreach (['bill', 'discount', 'payable', 'percent'] as $key) {
            if ($member[$key] !== $asp[$key]) {
                $differences[$key] = discount_difference($member[$key], $asp[$key]);
            }
        }
    }
    return $slots + $policy + [
        'purchase_id' => $purchase['purchase_id'],
        'ref' => $purchase['purchase_reference'], 'member' => $purchase['member_name'] ?? 'Member',
        'asp' => $purchase['asp_name'] ?? 'ASP', 'progress' => $progress, 'missing' => $missing,
        'comparison' => $comparison, 'differences' => $differences,
        'clearance' => $clearance,
        'date' => date('Y-m-d', $purchase['purchase_created_at']),
    ];
}

function discount_admin_transactions(array $records): array
{
    $rows = [];
    foreach ($records as $record) {
        foreach (['member','asp'] as $side) {
            $entry = $record[$side . '_entry'];
            if ($entry !== null) {
                $rows[] = $entry + [
                    'ref' => $record['ref'], 'person' => $record[$side],
                    'type' => $side === 'member' ? 'Member' : 'ASP',
                ];
            }
        }
    }
    return $rows;
}

/** Keep missing parties out of arithmetic. Show all reported differences, even during a hold. */
function discount_discrepancies(array $records): array
{
    $issues = [];
    foreach ($records as $record) {
        foreach ($record['differences'] as $key => $difference) {
            $issues[] = [
                'ref' => $record['ref'], 'member' => $record['member'], 'asp' => $record['asp'],
                'reason' => ucfirst($key) . ' differs', 'member_amount' => $record['member_entry'][$key],
                'asp_amount' => $record['asp_entry'][$key], 'difference' => $difference,
                'comparison' => $record['comparison'], 'review' => $record['review'], 'percentage' => $key === 'percent',
            ];
        }
    }
    return $issues;
}

/** This is a preview. Only an approved worker with a durable reservation can dispatch. */
function discount_reminder_preview(array $purchase, ?array $schedule, ?array $policy, int $now): array
{
    $blocked = static fn(string $reason): array => [
        'eligible' => false, 'reason' => $reason, 'recipient_type' => null, 'event_key' => null,
    ];
    if (!array_key_exists('member_entry', $purchase) || !array_key_exists('asp_entry', $purchase)
        || ($purchase['reconciliation_required'] ?? null) !== false) {
        return $blocked('unresolved');
    }
    if ($policy === null || !isset($policy['initialDelay'], $policy['maxReminders'])) {
        return $blocked('policy_pending');
    }
    return evaluate_discount_reminder($purchase, $schedule, $now, $policy['initialDelay'],
        $policy['maxReminders'], $policy['repeatDelay'] ?? null);
}

/** Describe one recorded attempt without treating contradictory evidence as a confirmed send. */
function discount_reminder_attempt_display(array $attempt): array
{
    $attempted = $attempt['attempted_at'];
    $sent = $attempt['sent_at'];
    if ($attempt['attempt_status'] === 'sent' && $sent !== null && $sent >= $attempted) {
        return ['status'=>'Sent', 'date'=>date('d M Y H:i',$sent)];
    }
    $status = $attempt['attempt_status'] === 'failed' && $sent === null ? 'Failed' : 'Unconfirmed';
    return ['status'=>$status, 'date'=>date('d M Y H:i',$attempted)];
}

/** Collect attempts for both roles, including completed purchases. Never send or reserve from a GET. */
function discount_reminder_rows(PDO $pdo, array $purchase, array $record, ?array $policy): array
{
    $history = [];
    $notices = [];
    foreach (['member','ASP'] as $role) {
        $schedule = get_discount_reminder_schedule($pdo, $purchase['purchase_id'], $role);
        if ($schedule !== null) {
            foreach (list_discount_reminder_attempts($pdo, $schedule['reminder_id']) as $attempt) {
                $history[] = [
                    'ref' => $record['ref'], 'recipient' => $role, 'number' => $attempt['attempt_number'],
                ] + discount_reminder_attempt_display($attempt);
            }
        }
        if ($role !== $record['missing']) {
            continue;
        }
        $decision = discount_reminder_preview($purchase, $schedule, $policy, time());
        $last = $schedule['last_reminder_sent_at'] ?? null;
        $notices[] = [
            'ref' => $record['ref'], 'member' => $record['member'], 'asp' => $record['asp'],
            'missing' => $role === 'member' ? 'Member' : 'ASP',
            'status' => ucfirst($schedule['reminder_status'] ?? 'not scheduled'),
            'last_sent' => $last === null ? 'No confirmed send' : date('d M Y H:i', $last),
            'eligible' => $decision['eligible'], 'reason' => $decision['reason'],
            'draft' => $decision['eligible'] ? discount_reminder_draft($record['ref'],$role) : null,
        ];
    }
    return [$notices, $history];
}

/** Shared repeatable, read-only snapshot. Do not retain a connection lock for the displayed page. */
function discount_admin_data(PDO $pdo, int $page, string $reference, bool $reminders,
    ?DiscountStorageEvidence $evidence, ?array $policy = null, bool $dashboard = false,
    ?DiscountAdminWriteEvidence $writer = null, ?array $report = null): array
{
    if ($page < 1 || $page > 999999 || $pdo->inTransaction() ||
        $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION ||
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') === false ||
        !$pdo->beginTransaction()) {
        throw new RuntimeException('Review snapshot unavailable.');
    }
    try {
        if (!discount_admin_authorised($pdo)) {
            throw new SubmissionRejected('FORBIDDEN');
        }
        $filters = $reference === '' ? [] : ['purchase_reference' => $reference];
        if ($report !== null) {
            $result = discount_admin_report($pdo, $page, $filters, $report, $evidence);
            if (!$pdo->commit()) {
                throw new RuntimeException('Report snapshot unavailable.');
            }
            return $result;
        }
        $list = list_admin_discount_purchases($pdo, 25, ($page - 1) * 25, $filters);
        $records = $notifications = $history = [];
        foreach ($list['items'] as $purchase) {
            if ($reference !== '') {
                // The database collation can find case variants. Match the workflow's exact reference.
                if ($purchase['purchase_reference'] !== $reference) {
                    continue;
                }
                $review = get_discount_review($pdo, $reference);
                if (!$review || $review['purchase_id'] !== $purchase['purchase_id']) {
                    throw new RuntimeException('Inconsistent review.');
                }
                $purchase = $review + $purchase;
            }
            $purchase['reconciliation_required'] = discount_reconciliation_for_review($pdo, $evidence, $purchase['purchase_id']);
            $record = discount_admin_record($purchase);
            if ($reference !== '' && $evidence !== null && $writer !== null) {
                $record['review_revision'] = discount_admin_revision($purchase, $writer->reviewVersion($pdo, $purchase['purchase_id']));
            }
            $records[] = $record;
            if ($reminders) {
                [$current, $events] = discount_reminder_rows($pdo, $purchase, $record, $policy);
                array_push($notifications, ...$current);
                array_push($history, ...$events);
            }
        }
        $counts = null;
        if ($dashboard) {
            $counts = discount_storage_query($pdo, "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'pending'), 0) AS pending,
                COALESCE(SUM(status = 'verified'), 0) AS verified,
                COALESCE(SUM(status = 'rejected'), 0) AS rejected FROM discount_transactions")->fetch(PDO::FETCH_ASSOC);
            if (!$counts) {
                throw new RuntimeException('Dashboard counts unavailable.');
            }
        }
        if (!$pdo->commit()) {
            throw new RuntimeException('Review unavailable.');
        }
        return [$records, $list['has_more'], $notifications, $history, $counts];
    } catch (\Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/** Apply report filters in the same snapshot as totals and page rows, with bounded batches. */
function discount_admin_report(PDO $pdo, int $page, array $filters, array $report, ?DiscountStorageEvidence $evidence): array
{
    $clearedOnly = ($report['financial_scope'] ?? 'all') === 'cleared';
    if ($clearedOnly && $evidence === null) {
        throw new RuntimeException('The cleared financial scope requires reconciliation evidence.');
    }
    if ($report['date'] !== '') {
        $filters += ['from_date'=>$report['date'], 'to_date'=>$report['date']];
    }
    $count = $bill = $discount = $verified = 0;
    $financialReportingAvailable = $evidence !== null;
    $offset = ($page - 1) * 25;
    $records = [];
    $after = null;
    do {
        $batch = list_admin_discount_purchases($pdo, 100, 0, $filters, $after);
        foreach ($batch['items'] as $purchase) {
            if (isset($filters['purchase_reference']) && $purchase['purchase_reference'] !== $filters['purchase_reference']) {
                continue;
            }
            $purchase['reconciliation_required'] = discount_reconciliation_for_review($pdo, $evidence, $purchase['purchase_id']);
            $record = discount_admin_record($purchase);
            $countsAsVerified = $record['review'] === 'Verified' && $record['clearance'] === false;
            if ($clearedOnly && !$countsAsVerified) {
                continue;
            }
            if ($report['status'] !== 'all' && strtolower($record['review']) !== $report['status']) {
                continue;
            }
            if ($report['q'] !== '' && !array_filter(
                [$record['ref'], $record['member'], $record['asp']],
                static fn(string $value): bool => stripos($value, $report['q']) !== false
            )) {
                continue;
            }
            if ($count >= $offset && count($records) < 25) {
                $records[] = $record;
            }
            $count++;
            if ($record['review'] === 'Verified' && $record['clearance'] === null) {
                $financialReportingAvailable = false;
            }
            if ($countsAsVerified) {
                $verified++;
                $bill = discount_report_add($bill, $record['member_entry']['bill']);
                $discount = discount_report_add($discount, $record['member_entry']['discount']);
            }
        }
        $after = end($batch['items']);
    } while ($after && $batch['has_more']);

    $summary = discount_report_summary($count, $verified, $bill, $discount);
    $summary['financial_reporting_available'] = $financialReportingAvailable;
    return [$records, $count > $offset + 25, [], [], null, $summary];
}

/** A reference and purchase ID must each identify only one report row. */
function discount_require_unique_report_purchases(array $rows): void
{
    $ids = $references = [];
    foreach ($rows as $row) {
        $id = discount_id($row['purchase_id']);
        $reference = discount_storage_reference($row['ref']);
        if (isset($ids[$id]) || isset($references[$reference])) {
            throw new RuntimeException('Duplicate purchase in report.');
        }
        $ids[$id] = $references[$reference] = true;
    }
}

function discount_report_rows(array $records): array
{
    discount_require_unique_report_purchases($records);
    return array_map(static function (array $record): array {
        $verified = $record['review'] === 'Verified';
        return [
            'purchase_id'=>$record['purchase_id'],
            'ref'=>$record['ref'], 'member'=>$record['member'], 'asp'=>$record['asp'], 'date'=>$record['date'],
            'status'=>$record['review'],
            'bill'=>$verified ? $record['member_entry']['bill'] : null,
            'discount'=>$verified ? $record['member_entry']['discount'] : null,
        ];
    }, $records);
}

/** Input is one bounded Admin page. Even 100 maximum DECIMAL(12,2) values fit a 64-bit integer. */
function discount_report_totals(array $rows): array
{
    discount_require_unique_report_purchases($rows);
    $bill = $discount = $verified = 0;
    foreach ($rows as $row) {
        if ($row['status'] === 'Verified') {
            $verified++;
            $bill = discount_report_add($bill, $row['bill']);
            $discount = discount_report_add($discount, $row['discount']);
        }
    }
    return discount_report_summary(count($rows), $verified, $bill, $discount);
}

function discount_report_add(int $subtotal, string $decimal): int
{
    $amount = (int) str_replace('.', '', discount_decimal($decimal));
    if ($amount > PHP_INT_MAX - $subtotal) {
        throw new RuntimeException('Report total exceeds supported capacity.');
    }
    return $subtotal + $amount;
}

function discount_report_summary(int $count, int $verified, int $bill, int $discount): array
{
    $format = static fn(int $amount): string => intdiv($amount,100) . '.' . str_pad((string) ($amount%100),2,'0',STR_PAD_LEFT);
    return ['purchases'=>$count, 'verified_count'=>$verified,
        'bill_total'=>$format($bill), 'discount_total'=>$format($discount)];
}
