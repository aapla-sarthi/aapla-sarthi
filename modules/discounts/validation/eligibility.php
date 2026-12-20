<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Validation;

use InvalidArgumentException;

require_once __DIR__ . '/validation.php';

/** Normalized calendar date; timezone and date source are selected by the server. */
function isEligibilityDate(mixed $value): bool
{
    return is_string($value)
        && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $m) === 1
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** Opaque normalized ID, not a database field name or client-supplied identity. */
function isEligibilityKey(mixed $value): bool
{
    return is_string($value) && $value !== '' && trim($value) === $value
        && !preg_match('/[\x00-\x1F\x7F]/', $value);
}

/** An active membership with explicit validity. Provisional inclusive expiry-day policy. */
function checkMembershipValidity(array $membership, string $asOfDate): bool
{
    $start = $membership['activation_date'] ?? null;
    $end = $membership['expiry_date'] ?? null;
    return ($membership['status'] ?? null) === 'active'
        && ($membership['payment_verified'] ?? null) === true
        && isEligibilityDate($asOfDate) && isEligibilityDate($start) && isEligibilityDate($end)
        && $start <= $asOfDate && $asOfDate <= $end;
}

/** Categories are supplied by the approved package lookup, never inferred from prices/names. */
function checkCategoryEligibility(array $allowedCategories, mixed $category): bool
{
    return isEligibilityKey($category) && in_array($category, $allowedCategories, true);
}

/** Validate explicit percentage bounds. Fixed offers use equal min/max.
 * Provisional policy: round discount to nearest paise, half-up, at each bound.
 * Unsupported/non-percentage offers must be handled by an approved future adapter.
 */
function checkPercentageOffer(mixed $bill, mixed $discount, mixed $minimum, mixed $maximum): bool
{
    try {
        $b = parseMoney($bill);
        $d = parseMoney($discount);
        $lo = parseMoney($minimum);
        $hi = parseMoney($maximum);
        if ($b <= 0 || $d > $b || $lo > $hi || $hi > 10000) { return false; }
        // parseMoney caps b at 999999999999; multiplying by 10000 fits a 64-bit int.
        $minAmount = intdiv($b * $lo + 5000, 10000);
        $maxAmount = intdiv($b * $hi + 5000, 10000);
        return $d >= $minAmount && $d <= $maxAmount;
    } catch (InvalidArgumentException) {
        return false;
    }
}

/** Pure policy check, not a controller or an authentication/database adapter.
 * Call AFTER resolving and authorizing the specific membership and partner.
 * $membership, $partner, $offer and $asOfDate MUST come from trusted server lookups.
 * Offer conditions (including applicable service and dates) must be evaluated by
 * an approved server-side policy before setting conditions_met=true.
 * Not suitable for historical offline entry or mobile-number identity verification.
 */
function validateEligibility(
    array $membership, array $partner, array $offer, array $amounts, string $asOfDate
): array {
    $errors = [];
    if (!checkMembershipValidity($membership, $asOfDate)) {
        $errors['membership'] = 'Membership is not eligible for this transaction date.';
    }
    $partnerKey = $partner['id'] ?? null;
    $category = $partner['category_id'] ?? null;
    if (($partner['authorised'] ?? null) !== true || ($partner['active'] ?? null) !== true
        || !isEligibilityKey($partnerKey) || !isEligibilityKey($category)) {
        $errors['partner'] = 'An authorised active partner is required.';
    }
    $categories = $membership['allowed_category_ids'] ?? null;
    if (!is_array($categories) || !checkCategoryEligibility($categories, $category)) {
        $errors['category'] = 'Membership package does not cover this business category.';
    }
    if (($offer['approved'] ?? null) !== true || ($offer['conditions_met'] ?? null) !== true
        || !isEligibilityKey($partnerKey) || !isEligibilityKey($category)
        || ($offer['partner_id'] ?? null) !== $partnerKey || ($offer['category_id'] ?? null) !== $category
        || !isEligibilityKey($offer['id'] ?? null)) {
        $errors['offer'] = 'An approved applicable offer for this partner and category is required.';
    }
    if (($offer['type'] ?? null) !== 'percentage'
        || !checkPercentageOffer($amounts['bill_amount'] ?? null, $amounts['discount_amount'] ?? null,
            $offer['min_percent'] ?? null, $offer['max_percent'] ?? null)) {
        $errors['discount_amount'] = 'Discount does not satisfy the supported approved percentage offer.';
    }
    if ($errors) { return ['ok' => false, 'errors' => $errors, 'data' => null]; }
    // Ignore any client-supplied percentage, payable, offer ID or policy fields.
    $data = calculateDiscount($amounts['bill_amount'], $amounts['discount_amount']);
    $data['offer_id'] = $offer['id'];
    return ['ok' => true, 'errors' => [], 'data' => $data];
}
