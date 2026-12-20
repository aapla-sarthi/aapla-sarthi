<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/review_policy.php';
require_once __DIR__ . '/../storage/transaction_store.php';

interface DiscountAdminActionStore
{
    /** Commit all work together, or throw. Use DiscountOutcomeUnknown if the outcome cannot be confirmed. */
    public function atomic(callable $operation): array;

    /** Acquire the purchase lock used by participant writes. A successful read has both slots. */
    public function lockPurchase(string $reference): ?array;

    /** Unique revision of the latest durable review under the parent lock, including the initial version. */
    public function reviewVersion(string $purchaseId): string;

    /** Preserve on the same transaction and return the immutable first accepted version. */
    public function preserveOriginal(array $entry): array;

    /** Apply only the described intent and read back the effective locked purchase. */
    public function apply(array $intent, array $purchase, int $at): array;

    /** Append once on the same transaction as the action. Throw if the append cannot be confirmed. */
    public function appendAudit(array $event): void;
}

function discount_admin_entry_snapshot(array $entry): array
{
    $identity = [
        'id','purchase_id','reference_id','entry_mode','member_id','asp_id','entered_by','created_at','invoice_number',
    ];
    $metadata = ['status','verified_by','verified_at'];
    $fields = array_merge($identity, $metadata);
    $snapshot = [];
    foreach ($fields as $field) {
        if (!array_key_exists($field, $entry)) {
            throw new RuntimeException('Review entry is incomplete.');
        }
        $snapshot[$field] = $entry[$field];
    }
    return $snapshot + discount_canonical_amounts($entry);
}

function discount_admin_purchase_snapshot(array $purchase): array
{
    discount_purchase_review_policy($purchase);
    return [
        'purchase_id'=>discount_id($purchase['purchase_id']),
        'purchase_reference'=>discount_storage_reference($purchase['purchase_reference']),
        'member_id'=>discount_id($purchase['member_id']),
        'asp_id'=>discount_id($purchase['asp_id']),
        'reconciliation_required'=>$purchase['reconciliation_required'] ?? null,
        'participant_authored'=>$purchase['participant_authored'] ?? true,
        'member_entry'=>$purchase['member_entry'] === null ? null : discount_admin_entry_snapshot($purchase['member_entry']),
        'asp_entry'=>$purchase['asp_entry'] === null ? null : discount_admin_entry_snapshot($purchase['asp_entry']),
    ];
}

/** Reject edits against an outdated review page. No auth secrets or raw form data enter this token. */
function discount_admin_revision(array $purchase, string $reviewVersion): string
{
    if ($reviewVersion === '' || strlen($reviewVersion) > 128 || preg_match('/[\p{C}]/u', $reviewVersion) !== 0) {
        throw new RuntimeException('The durable review version is unavailable.');
    }
    return hash('sha256', serialize([$reviewVersion, discount_admin_purchase_snapshot($purchase)]));
}

function discount_admin_original(array $original, array $current): array
{
    $original = discount_admin_entry_snapshot($original);
    $mutable = array_flip(['status','verified_by','verified_at','bill_amount','discount_amount','payable_amount','discount_percent']);
    if (array_diff_key($original, $mutable) !== array_diff_key($current, $mutable)
        || $original['status'] !== 'pending' || $original['verified_by'] !== null || $original['verified_at'] !== null) {
        throw new RuntimeException('The original accepted submission is unavailable.');
    }
    return $original;
}

/** Check the provider's effective readback before recording the audit and committing. */
function discount_admin_check_applied(array $intent, array $before, array $after, int $at): void
{
    $expected = $before;
    foreach (['member_entry','asp_entry'] as $slot) {
        $entry = $before[$slot];
        if ($entry === null || !in_array($entry['reference_id'], $intent['target_receipts'], true)) {
            continue;
        }
        $expected[$slot] = match ($intent['action']) {
            'verify' => array_replace($entry, ['status'=>'verified','verified_by'=>$intent['admin_account_id'],'verified_at'=>$at]),
            'reject' => array_replace($entry, ['status'=>'rejected','verified_by'=>null,'verified_at'=>null]),
            'correct' => array_replace($entry, discount_canonical_amounts($intent['proposed_amounts']), [
                'status'=>$entry['status'] === 'verified' ? 'pending' : $entry['status'],
                'verified_by'=>null, 'verified_at'=>null,
            ]),
        };
    }
    if ($after !== $expected) {
        throw new RuntimeException('Admin write readback differs from the reviewed action.');
    }
}

/**
 * The session and CSRF callbacks must use shared auth. An actor or approval from POST is never used.
 * @param Closure():?string $authorise Active Admin account ID, or null
 * @param Closure(string):bool $csrf
 * @param Closure():int $clock
 */
function discount_apply_admin_action(
    array $post,
    Closure $authorise,
    Closure $csrf,
    Closure $clock,
    ?DiscountAdminActionStore $store,
): array {
    try {
        $actor = $authorise();
        if ($actor === null || !is_string($post['csrf_token'] ?? null) || !$csrf($post['csrf_token'])) {
            return ['code'=>'FORBIDDEN'];
        }
        $actor = discount_id($actor);
        $command = discount_parse_admin_action($post);
        if ($store === null) {
            return ['code'=>'UNAVAILABLE'];
        }
        return $store->atomic(static function () use ($store, $command, $actor, $authorise, $clock): array {
            $locked = $store->lockPurchase($command['reference']);
            // Recheck the active role with the write transaction open before using the locked record.
            if ($authorise() !== $actor) {
                return ['code'=>'FORBIDDEN'];
            }
            if ($locked === null) {
                return ['code'=>'NOT_FOUND'];
            }
            $before = discount_admin_purchase_snapshot($locked);
            if ($before['purchase_reference'] !== $command['reference']) {
                throw new RuntimeException('The Admin action could not confirm its purchase.');
            }
            $version = $store->reviewVersion($before['purchase_id']);
            if (!hash_equals(discount_admin_revision($before, $version), $command['revision'])) {
                return ['code'=>'STALE'];
            }
            $intent = discount_plan_admin_review(
                $before, $command['action'], $actor, $command['receipt'], $command['amounts'], $command['reason'],
            );
            if (!$intent['ok']) {
                return ['code'=>'BLOCKED','reason'=>$intent['reason']];
            }
            $at = $clock();
            if (!is_int($at) || $at < 0) {
                throw new RuntimeException('The Admin action clock is unavailable.');
            }
            $original = null;
            if ($intent['action'] === 'correct') {
                $target = $before[$intent['entry_mode'] === 'member' ? 'member_entry' : 'asp_entry'];
                $original = discount_admin_original($store->preserveOriginal($target), $target);
            }
            $after = discount_admin_purchase_snapshot($store->apply($intent, $before, $at));
            discount_admin_check_applied($intent, $before, $after, $at);
            $store->appendAudit([
                'action'=>$intent['action'], 'purchase_id'=>$intent['purchase_id'],
                'purchase_reference'=>$intent['purchase_reference'], 'admin_account_id'=>$actor,
                'target_receipts'=>$intent['target_receipts'], 'at'=>$at, 'reason'=>$command['reason'],
                'before'=>$before, 'after'=>$after, 'original'=>$original,
            ]);
            $updatedVersion = $store->reviewVersion($before['purchase_id']);
            discount_admin_revision($after, $updatedVersion);
            if ($updatedVersion === $version) {
                throw new RuntimeException('The durable review version did not advance.');
            }
            return ['code'=>'SAVED'];
        });
    } catch (DiscountOutcomeUnknown) {
        return ['code'=>'OUTCOME_UNKNOWN'];
    } catch (InvalidArgumentException) {
        return ['code'=>'INVALID_REQUEST'];
    } catch (Throwable) {
        return ['code'=>'UNAVAILABLE'];
    }
}

function discount_parse_admin_action(array $post): array
{
    $fields = ['csrf_token','action','reference','revision','submission_reference','reason','bill_amount','discount_amount'];
    if (!discount_request_within_limits($post) || array_diff(array_keys($post), $fields)
        || !in_array($post['action'] ?? null, ['verify','reject','correct'], true)
        || !is_string($post['reference'] ?? null) || !is_string($post['revision'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $post['revision']) !== 1) {
        throw new InvalidArgumentException('Invalid Admin action.');
    }
    $action = $post['action'];
    $individual = $action !== 'verify';
    $correction = $action === 'correct';
    $allowed = array_slice($fields, 0, $correction ? count($fields) : ($individual ? 6 : 4));
    if (array_diff(array_keys($post), $allowed) || ($individual && !is_string($post['submission_reference'] ?? null))) {
        throw new InvalidArgumentException('Invalid action target.');
    }
    if (array_key_exists('reason', $post) && !is_string($post['reason'])) {
        throw new InvalidArgumentException('Invalid review reason.');
    }
    $reason = isset($post['reason']) ? trim($post['reason']) : null;
    $reason = !$correction && $reason === '' ? null : $reason;
    if ($reason !== null && (preg_match('/[\p{C}]/u', $reason) !== 0 || preg_match('/[^\p{Z}\s]/u', $reason) !== 1)) {
        throw new InvalidArgumentException('Invalid review reason.');
    }
    $amounts = null;
    if ($correction) {
        if ($reason === null || !is_string($post['bill_amount'] ?? null) || !is_string($post['discount_amount'] ?? null)) {
            throw new InvalidArgumentException('Correction needs two amounts and a reason.');
        }
        require_once __DIR__ . '/../validation/validation.php';
        $calculated = Validation\calculateDiscount($post['bill_amount'], $post['discount_amount']);
        $amounts = array_intersect_key($calculated, ['bill_amount'=>true,'discount_amount'=>true]);
    }
    return [
        'action'=>$action, 'reference'=>discount_storage_reference($post['reference']), 'revision'=>$post['revision'],
        'receipt'=>$individual ? discount_storage_reference($post['submission_reference']) : null,
        'amounts'=>$amounts, 'reason'=>$reason,
    ];
}
