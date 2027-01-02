<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Validation;

use PDO;
use Throwable;

require_once __DIR__ . '/submission_eligibility.php';

/** Proposed form contract. Reference format is opaque; generation belongs to Member 6. */
function validatePurchaseSelection(array $input): array
{
    $mode = $input['purchase_mode'] ?? null;
    $ref = $input['purchase_reference'] ?? null;
    if (!in_array($mode, ['new', 'existing'], true)) {
        return ['ok'=>false, 'errors'=>['purchase_mode'=>'Select a new or existing purchase.'], 'data'=>null];
    }
    if ($mode === 'new') {
        if ($ref !== null && $ref !== '') {
            return ['ok'=>false, 'errors'=>['purchase_reference'=>'A new purchase must not include a reference.'], 'data'=>null];
        }
        $ref = null;
    } elseif (!is_string($ref) || strlen($ref) > 100 || trim($ref) !== $ref || $ref === ''
        || preg_match('//u', $ref) !== 1 || preg_match('/[\p{C}]/u', $ref) !== 0) {
        return ['ok'=>false, 'errors'=>['purchase_reference'=>'Select a valid purchase reference.'], 'data'=>null];
    }
    return ['ok'=>true, 'errors'=>[], 'data'=>['purchase_mode'=>$mode, 'purchase_reference'=>$ref]];
}

/** Internal check. $verified is a successful server-side eligibility result, not POST.
 * $purchase is loaded by Member 3/6, never by the browser. Both parties must be bound.
 * Pending status, duplicate checks and locking are deliberately owned by Member 6/3.
 */
function bindPurchaseSelection(array $selection, array $verified, ?array $purchase): array
{
    $selection = validatePurchaseSelection($selection);
    if (!$selection['ok']) { return $selection; }
    $selection = $selection['data'];
    $denied = ['ok'=>false, 'errors'=>['purchase_reference'=>'Purchase is unavailable for this submission.'], 'data'=>null];
    $memberId = normalizedRecordId($verified['member_id'] ?? null);
    $aspId = normalizedRecordId($verified['asp_id'] ?? null);
    $cardId = normalizedRecordId($verified['card_id'] ?? null);
    $offerId = $verified['offer_id'] ?? null;
    if ($memberId === null || $aspId === null || $cardId === null || !isEligibilityKey($offerId)) { return $denied; }
    if ($selection['purchase_mode'] === 'new') {
        return $purchase === null ? ['ok'=>true, 'errors'=>[], 'data'=>$selection + ['purchase_id'=>null]] : $denied;
    }
    $id = normalizedRecordId($purchase['purchase_id'] ?? null);
    if ($id === null || ($purchase['purchase_reference'] ?? null) !== $selection['purchase_reference']
        || normalizedRecordId($purchase['member_id'] ?? null) !== $memberId
        || normalizedRecordId($purchase['asp_id'] ?? null) !== $aspId
        || normalizedRecordId($purchase['card_id'] ?? null) !== $cardId
        || ($purchase['offer_id'] ?? null) !== $offerId) { return $denied; }
    return ['ok'=>true, 'errors'=>[], 'data'=>$selection + ['purchase_id'=>$id]];
}

/** Extract only approved service-level metadata. Never expose a raw member/card/offer row. */
function purchaseServiceDetails(array $facts): ?array
{
    $card = $facts['membership'] ?? null;
    $partner = $facts['partner'] ?? null;
    $offer = $facts['offer'] ?? null;
    if (!is_array($card) || !is_array($partner) || !is_array($offer)) { return null; }
    $cardId = normalizedRecordId($card['card_id'] ?? null);
    $cardType = $card['card_type'] ?? null;
    $packageId = $card['package_id'] ?? null;
    $category = $partner['category_id'] ?? null;
    if ($cardId === null || !in_array($cardType, ['health','gold'], true)
        || !isEligibilityKey($packageId) || !isEligibilityKey($category)
        || !isEligibilityKey($offer['id'] ?? null)) { return null; }
    // These values must describe the SAME card and offer whose eligibility was checked.
    return ['card_id'=>$cardId, 'card_type'=>$cardType, 'package_id'=>$packageId,
        'category_id'=>$category, 'offer_id'=>$offer['id']];
}

/** Proposed entry point for Member 6. No writes, generation, matching or duplicate checks.
 * Protected POST controller must enforce authentication, role and CSRF first.
 * resolveFacts(PDO, verified data, server date): trusted eligibility facts, with card metadata.
 * resolvePurchase(PDO, reference, verified data): trusted purchase row or null.
 * Both callbacks are application-owned, never supplied by the client.
 */
function validatePurchaseSubmission(PDO $pdo, array $input, callable $resolveFacts, callable $resolvePurchase): array
{
    $selection = validatePurchaseSelection($input);
    if (!$selection['ok']) { return $selection; }
    try {
        $verified = validateSubmission($pdo, $input);
        if (!$verified['ok']) { return $verified; }
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $facts = $resolveFacts($pdo, $verified['data'], $date);
        if (!is_array($facts)) { return unavailableEligibility(); }
        $eligible = applySubmissionEligibility($verified, $facts, $date);
        if (!$eligible['ok']) { return $eligible; }
        $details = purchaseServiceDetails($facts);
        if ($details === null) { return unavailableEligibility(); }
        $data = $eligible['data'] + $details;
        $purchase = $selection['data']['purchase_mode'] === 'existing'
            ? $resolvePurchase($pdo, $selection['data']['purchase_reference'], $data) : null;
        if ($purchase !== null && !is_array($purchase)) { return unavailableEligibility(); }
        $bound = bindPurchaseSelection($selection['data'], $data, $purchase);
        if (!$bound['ok']) { return $bound; }
        return ['ok'=>true, 'errors'=>[], 'data'=>$data + $bound['data']];
    } catch (Throwable $e) {
        error_log('[Discount validation] Purchase validation failed: ' . get_class($e));
        return unavailableEligibility();
    }
}
