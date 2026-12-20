<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Validation;

use PDO;
use Throwable;

require_once __DIR__ . '/eligibility.php';

/** Internal helper: database IDs may be returned by PDO as int or decimal string. */
function normalizedRecordId(mixed $id): ?string
{
    if (!is_int($id) && !is_string($id)) { return null; }
    $id = (string) $id;
    return preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1 ? $id : null;
}

function unavailableEligibility(): array
{
    return ['ok' => false, 'errors' => ['eligibility' => 'Eligibility could not be verified. Please try again or contact support.'], 'data' => null];
}

/**
 * Internal bridge. $verified is the output of validateSubmission(), NOT request data.
 * $facts MUST be independently loaded by a trusted server-side resolver for this
 * specific member, membership lookup code and ASP. Never accept this from POST.
 * The resolver must establish payment verification, the selected membership's
 * category permissions, partner approval and offer applicability from trusted records.
 * This bridge is for current online entries, not historical/offline eligibility.
 */
function applySubmissionEligibility(array $verified, array $facts, string $serverDate): array
{
    if (($verified['ok'] ?? null) === false && is_array($verified['errors'] ?? null)) {
        return ['ok' => false, 'errors' => $verified['errors'], 'data' => null];
    }
    $data = $verified['data'] ?? null;
    if (($verified['ok'] ?? null) !== true || !is_array($data) || !isEligibilityDate($serverDate)) {
        return unavailableEligibility();
    }
    $member = $facts['membership'] ?? null;
    $partner = $facts['partner'] ?? null;
    $offer = $facts['offer'] ?? null;
    $memberId = normalizedRecordId($data['member_id'] ?? null);
    $aspId = normalizedRecordId($data['asp_id'] ?? null);
    if (!is_array($member) || !is_array($partner) || !is_array($offer)
        || $memberId === null || $aspId === null
        || !isEligibilityKey($data['member_code'] ?? null)
        || !isEligibilityKey($data['asp_code'] ?? null)
        || normalizedRecordId($member['member_id'] ?? null) !== $memberId
        || ($member['lookup_code'] ?? null) !== $data['member_code']
        || normalizedRecordId($partner['id'] ?? null) !== $aspId
        || normalizedRecordId($data['entered_by'] ?? null) === null
        || !in_array($data['entry_mode'] ?? null, ['member', 'ASP'], true)) {
        return unavailableEligibility();
    }
    // Normalize database IDs to the string keys expected by phase 2.
    $partner['id'] = $aspId;
    $offer['partner_id'] = normalizedRecordId($offer['partner_id'] ?? null);
    $policy = validateEligibility($member, $partner, $offer, $data, $serverDate);
    if (!$policy['ok']) { return $policy; }
    // Explicit output allowlist. Never return raw eligibility records or PII.
    return ['ok' => true, 'errors' => [], 'data' => [
        'member_code' => $data['member_code'], 'asp_code' => $data['asp_code'],
        'member_id' => $data['member_id'], 'asp_id' => $data['asp_id'],
        'entered_by' => $data['entered_by'], 'entry_mode' => $data['entry_mode'],
        'invoice_number' => $data['invoice_number'] ?? null,
    ] + $policy['data']];
}

/**
 * Proposed entry point for Member 6 (not an HTTP controller).
 * Call only after common authentication, role and CSRF checks, with a trusted
 * server-owned resolver callable. Never construct the resolver from request data.
 * Resolver signature: fn(PDO $pdo, array $verifiedData, string $serverDate): array
 * The current schema lacks the complete package/offer facts; do not supply guessed
 * facts or wire this into production until the approved resolver and policy exist.
 */
function validateEligibleSubmission(PDO $pdo, array $input, callable $resolveFacts): array
{
    try {
        $verified = validateSubmission($pdo, $input);
        if (!$verified['ok']) { return $verified; }
        $serverDate = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $facts = $resolveFacts($pdo, $verified['data'], $serverDate);
        return is_array($facts) ? applySubmissionEligibility($verified, $facts, $serverDate) : unavailableEligibility();
    } catch (Throwable $e) {
        // Do not disclose SQL, personal records or credentials in validation responses.
        error_log('[Discount validation] Eligibility resolution failed: ' . get_class($e));
        return unavailableEligibility();
    }
}
