<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/matching.php';

/** Read stored Admin decisions separately from eligibility to verify. No state changes here. */
function discount_purchase_review_policy(array $purchase): array
{
    $entries = [];
    foreach (['member'=>'member_entry', 'ASP'=>'asp_entry'] as $mode => $key) {
        if (!array_key_exists($key, $purchase)) {
            throw new RuntimeException('Incomplete purchase snapshot.');
        }
        $entry = $purchase[$key];
        if ($entry !== null && (!is_array($entry) || !discount_entry_belongs($purchase, $entry, $mode)
            || !in_array($entry['status'] ?? null, ['pending','verified','rejected'], true))) {
            throw new RuntimeException('Invalid purchase submission.');
        }
        $entries[$mode] = $entry;
    }
    $member = $entries['member'];
    $asp = $entries['ASP'];
    $both = $member !== null && $asp !== null;
    $financial = discount_stored_amounts_comparison($purchase, $member, $asp);
    $clearance = $purchase['reconciliation_required'] ?? null;
    $rejected = ($member['status'] ?? null) === 'rejected' || ($asp['status'] ?? null) === 'rejected';
    $participantAuthored = ($purchase['participant_authored'] ?? true) === true;
    $verified = $participantAuthored && $financial === 'matched' && discount_has_paired_verification($member, $asp);
    $review = match (true) {
        $clearance === true => 'Held',
        $rejected => 'Rejected',
        !$both => 'Incomplete',
        $financial === 'mismatch' => 'Disputed',
        $verified => 'Verified',
        default => 'Pending',
    };
    $verification = match (true) {
        !$both => 'missing_submission',
        $financial === 'mismatch' => 'amount_mismatch',
        $financial !== 'matched' => 'invalid_amounts',
        !$participantAuthored => 'nonparticipant_submission',
        $rejected => 'review_required',
        $clearance !== false => 'clearance_required',
        $verified => 'already_verified',
        default => 'eligible',
    };
    return ['review'=>$review, 'verification'=>$verification, 'financial_comparison'=>$financial];
}

/** Both rows must carry attribution to the same verification action. */
function discount_has_paired_verification(array $member, array $asp): bool
{
    return $member['status'] === 'verified' && $asp['status'] === 'verified'
        && isset($member['verified_by'], $member['verified_at'])
        && $member['verified_by'] === ($asp['verified_by'] ?? null)
        && $member['verified_at'] === ($asp['verified_at'] ?? null);
}

/**
 * Prepare a review request from a trusted Admin identity and fresh purchase snapshot.
 * Returns intent only. Any future writer must recheck it under the purchase lock.
 * This function cannot approve a correction, save an audit record or change a submission.
 */
function discount_plan_admin_review(
    array $purchase,
    string $action,
    string $adminAccountId,
    ?string $submissionReference = null,
    ?array $financialProposal = null,
    ?string $reason = null,
): array {
    $admin = discount_id($adminAccountId);
    $policy = discount_purchase_review_policy($purchase);
    $intent = [
        'action'=>$action, 'admin_account_id'=>$admin,
        'purchase_id'=>discount_id($purchase['purchase_id']),
        'purchase_reference'=>$purchase['purchase_reference'],
    ];
    if ($action === 'verify') {
        if ($submissionReference !== null || $financialProposal !== null) {
            throw new InvalidArgumentException('Verification applies to the linked purchase.');
        }
        if ($policy['verification'] !== 'eligible') {
            return ['ok'=>false, 'reason'=>$policy['verification']];
        }
        return ['ok'=>true] + $intent + [
            'target_receipts'=>[$purchase['member_entry']['reference_id'], $purchase['asp_entry']['reference_id']],
            'target_status'=>'verified',
        ];
    }
    if (!in_array($action, ['reject','correct'], true) || $submissionReference === null || $submissionReference === '') {
        throw new InvalidArgumentException('Select one submission for an individual review.');
    }
    $matches = [];
    foreach ([$purchase['member_entry'], $purchase['asp_entry']] as $entry) {
        if ($entry !== null && $entry['reference_id'] === $submissionReference) {
            $matches[] = $entry;
        }
    }
    if (count($matches) !== 1) {
        return ['ok'=>false, 'reason'=>'submission_unavailable'];
    }
    $entry = $matches[0];
    $target = ['target_receipts'=>[$entry['reference_id']], 'entry_mode'=>$entry['entry_mode']];
    if ($action === 'reject') {
        if ($financialProposal !== null) {
            throw new InvalidArgumentException('Rejection cannot carry changes to amounts.');
        }
        if ($entry['status'] === 'rejected') {
            return ['ok'=>false, 'reason'=>'already_rejected'];
        }
        return ['ok'=>true] + $intent + $target + ['target_status'=>'rejected'];
    }

    // Calculate a candidate before any storage or approval policy exists. Derived values are server-owned.
    if ($financialProposal === null || array_diff(array_keys($financialProposal), ['bill_amount','discount_amount'])
        || $reason === null || preg_match('/[^\p{Z}\p{C}\s]/u', $reason) !== 1) {
        throw new InvalidArgumentException('A financial correction needs proposed amounts and an audit reason.');
    }
    require_once __DIR__ . '/../validation/validation.php';
    $proposed = Validation\calculateDiscount($financialProposal['bill_amount'] ?? null, $financialProposal['discount_amount'] ?? null);
    $originalAmounts = discount_canonical_amounts($entry);
    if ($originalAmounts === discount_canonical_amounts($proposed)) {
        return ['ok'=>false, 'reason'=>'no_change'];
    }
    $before = array_intersect_key($entry, array_flip([
        'id','entry_mode','reference_id','invoice_number','entered_by','status','created_at','verified_at','verified_by',
    ])) + $originalAmounts;
    return ['ok'=>true] + $intent + $target + [
        'before'=>$before, 'proposed_amounts'=>$proposed, 'reason'=>trim($reason), 'audit_required'=>true,
    ];
}
