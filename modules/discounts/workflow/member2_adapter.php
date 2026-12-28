<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use PDO;

require_once __DIR__ . '/submission.php';
require_once __DIR__ . '/../validation/purchase_validation.php';

/** Map only known Member 2 responses. Never forward field messages or exception text. */
function member2_validation_data(array $result): array
{
    $errors = $result['errors'] ?? null;
    if (!is_array($errors) || !array_key_exists('data', $result)) {
        throw new SubmissionRejected('UNAVAILABLE');
    }
    if (($result['ok'] ?? null) === true && $errors === [] && is_array($result['data'])) {
        $data = $result['data'];
        foreach ([
            'member_code', 'asp_code', 'member_id', 'asp_id', 'entry_mode', 'entered_by',
            'bill_amount', 'discount_amount', 'payable_amount', 'discount_percent', 'invoice_number',
            'purchase_mode', 'purchase_reference', 'purchase_id', 'card_id', 'card_type',
            'package_id', 'category_id', 'offer_id',
        ] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new SubmissionRejected('UNAVAILABLE');
            }
        }
        return $data;
    }
    if (($result['ok'] ?? null) !== false || $result['data'] !== null || !$errors) {
        throw new SubmissionRejected('UNAVAILABLE');
    }
    $code = 'INVALID_INPUT';
    foreach ($errors as $key => $message) {
        if (!is_string($message) || $message === '') {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        $code = match ($key) {
            'authorization' => 'FORBIDDEN',
            'purchase_mode', 'purchase_reference' => 'ASSOCIATION_UNRESOLVED',
            'member_code', 'asp_code', 'bill_amount', 'discount_amount', 'invoice_number',
            'membership', 'partner', 'category', 'offer' => $code,
            default => throw new SubmissionRejected('UNAVAILABLE'), // includes eligibility lookup failures
        };
    }
    throw new SubmissionRejected($code);
}

/** The server supplies one trusted eligibility resolver. There is no fallback validator. */
final readonly class Member2DiscountValidator implements DiscountValidator
{
    /**
     * @param Closure(PDO,array,string,array): (array|false|null) $resolveFacts
     * Receives verified parties, Member 2's business date and the requested card/service.
     * Return independently verified facts including verified_context, false for a confirmed
     * refusal, or null for missing evidence. Never copy request data as proof.
     */
    public function __construct(private Closure $resolveFacts) {}

    public function validate(DiscountParticipant $actor, array $details): ?array
    {
        $pdo = $details['pdo'] ?? null;
        $lookup = $details['resolve_purchase'] ?? null;
        if (!$pdo instanceof PDO || !$pdo->inTransaction() || !$lookup instanceof Closure
            || !array_key_exists('purchase_reference', $details)) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        $reference = $details['purchase_reference'];
        $mode = match ($details['action'] ?? null) {
            'initiate' => 'new',
            'join' => 'existing',
            default => throw new SubmissionRejected('ASSOCIATION_UNRESOLVED'),
        };
        if (($mode === 'new' && $reference !== null)
            || ($mode === 'existing' && (!is_string($reference) || $reference === ''))) {
            throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
        }
        $input = [
            'purchase_mode' => $mode, 'purchase_reference' => $reference,
            'member_code' => $details['member_code'], 'asp_code' => $details['asp_code'],
            'bill_amount' => $details['bill_amount'], 'discount_amount' => $details['discount_amount'],
            'invoice_number' => $details['invoice_number'],
        ];
        $requested = [
            'card_number' => $details['card_number'],
            'service_delivered' => $details['service_delivered'],
        ];
        foreach (['service_category', 'service_date'] as $optField) {
            if (($details[$optField] ?? null) !== null) {
                $requested[$optField] = $details[$optField];
            }
        }

        // Member 2 converts callback errors to a generic unavailable response. Remember only
        // confirmed refusals locally. Nothing here survives an atomic() retry.
        $refusal = $context = $binding = null;
        $facts = function (PDO $db, array $verified, string $date) use (
            $actor, $requested, &$refusal, &$context
        ): ?array {
            // The non-submitting profile must also fit the workflow's unsigned ID range.
            discount_id($verified['member_id']);
            discount_id($verified['asp_id']);
            if (discount_id($verified['entered_by']) !== $actor->userId
                || $verified['entry_mode'] !== $actor->entryMode || !$actor->owns($verified)) {
                $refusal = 'FORBIDDEN';
                return null;
            }
            $resolved = ($this->resolveFacts)($db, $verified, $date, $requested);
            if ($resolved === false) {
                $refusal = 'INVALID_INPUT';
                return null;
            }
            if (!is_array($resolved) || !self::hasEvidence($resolved)) {
                return null;
            }
            $proof = $resolved['verified_context'] ?? null;
            if (!is_array($proof)) {
                return null;
            }
            foreach ($requested as $key => $value) {
                if (!array_key_exists($key, $proof) || $proof[$key] !== $value) {
                    return null;
                }
            }
            $context = array_intersect_key($proof, $requested) + [
                'card_id' => discount_id($resolved['membership']['card_id']),
                'card_type' => $resolved['membership']['card_type'],
                'package_id' => $resolved['membership']['package_id'],
                'category_id' => $resolved['partner']['category_id'],
                'offer_id' => $resolved['offer']['id'],
            ];
            return $resolved;
        };
        $purchase = static function (PDO $db, string $selected, array $verified) use (
            $lookup, $reference, &$binding
        ): ?array {
            if ($selected !== $reference || !$db->inTransaction()) {
                throw new SubmissionRejected('UNAVAILABLE');
            }
            $binding = $lookup();
            return $binding;
        };
        $result = Validation\validatePurchaseSubmission($pdo, $input, $facts, $purchase);
        if (!$pdo->inTransaction()) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        if ($refusal !== null) {
            throw new SubmissionRejected($refusal);
        }
        $data = member2_validation_data($result);
        if ($context === null || $data['purchase_mode'] !== $mode || $data['purchase_reference'] !== $reference
            || $data['member_code'] !== $input['member_code'] || $data['asp_code'] !== $input['asp_code']
            || $data['invoice_number'] !== $input['invoice_number']) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        $memberId = discount_id($data['member_id']);
        $aspId = discount_id($data['asp_id']);
        if (discount_id($data['entered_by']) !== $actor->userId
            || $data['entry_mode'] !== $actor->entryMode || !$actor->owns($data)) {
            throw new SubmissionRejected('FORBIDDEN');
        }
        foreach (['card_id', 'card_type', 'package_id', 'category_id', 'offer_id'] as $key) {
            if ($context[$key] !== $data[$key]) {
                throw new SubmissionRejected('UNAVAILABLE');
            }
        }
        if ($mode === 'existing') {
            if ($binding === null || $binding['purchase_reference'] !== $reference
                || discount_id($binding['purchase_id']) !== $data['purchase_id']
                || discount_id($binding['member_id']) !== $memberId || discount_id($binding['asp_id']) !== $aspId) {
                throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
            }
        } elseif ($binding !== null || $data['purchase_id'] !== null) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        // The request boundary validates this optional participant note. It is not proof of eligibility.
        if (($details['service_description'] ?? null) !== null) {
            $context['service_description'] = $details['service_description'];
        }
        return ['member_id' => $memberId, 'asp_id' => $aspId] + discount_canonical_amounts($data) + $context;
    }

    /** Incomplete facts are an infrastructure gap, not evidence of ineligibility. */
    private static function hasEvidence(array $facts): bool
    {
        $member = $facts['membership'] ?? null;
        $partner = $facts['partner'] ?? null;
        $offer = $facts['offer'] ?? null;
        return isset($member['member_id'], $member['lookup_code'], $member['card_id'], $member['card_type'],
            $member['package_id'], $member['status'], $partner['id'], $partner['category_id'],
            $offer['id'], $offer['partner_id'], $offer['category_id'], $offer['type'])
            && is_bool($member['payment_verified'] ?? null)
            && Validation\isEligibilityDate($member['activation_date'] ?? null)
            && Validation\isEligibilityDate($member['expiry_date'] ?? null)
            && is_array($member['allowed_category_ids'] ?? null)
            && is_bool($partner['active'] ?? null) && is_bool($partner['authorised'] ?? null)
            && is_bool($offer['approved'] ?? null) && is_bool($offer['conditions_met'] ?? null)
            && ($offer['type'] !== 'percentage' || isset($offer['min_percent'], $offer['max_percent']));
    }
}
