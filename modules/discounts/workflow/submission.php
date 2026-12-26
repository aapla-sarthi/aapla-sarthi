<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/matching.php';
require_once __DIR__ . '/references.php';

/** Server-side adapters only. There is intentionally no HTTP endpoint or default identity. */
interface DiscountRequestBoundary
{
    public function isPost(): bool;
    public function currentParticipant(): ?DiscountParticipant;
    public function verifyCsrf(string $csrfToken): bool;
    /** Verify issuance, expiry, session and account/role/profile ownership, including retries. */
    public function acceptsFormToken(DiscountParticipant $actor, string $formToken): bool;
}

interface DiscountValidator
{
    /**
     * Member 2 resolves both profiles, checks eligibility and calculates amounts.
     * @param array{member_code:?string,asp_code:?string,card_number:?string,service_delivered:?string,
     *   invoice_number:?string,bill_amount:string,discount_amount:string,
     *   action:'initiate'|'join',purchase_reference:?string,
     *   pdo?:\PDO,resolve_purchase?:\Closure():?array} $details
     * @return array{member_id:int|string,asp_id:int|string,bill_amount:string,discount_amount:string,
     *   payable_amount:string,discount_percent:string,card_number?:?string,service_delivered?:?string,
     *   card_id?:string,card_type?:string,package_id?:string,category_id?:string,offer_id?:string}|null
     */
    public function validate(DiscountParticipant $actor, array $details): ?array;
}

interface DiscountStore
{
    /**
     * One connection, one transaction. Return the callback result only after commit.
     * Roll back on any failure. Only confirmed rollbacks may signal a retry.
     * @param callable():array $operation
     */
    public function atomic(callable $operation): array;

    /**
     * Serialise by token FIRST, including a previously absent token. Hold to transaction end.
     * Repeated calls under the same lock must read the latest committed receipt.
     */
    public function lockReceipt(string $formToken): ?DiscountReceipt;

    /** Create only this explicitly confirmed purchase. Leave all other purchases untouched. */
    public function createPurchase(string $reference, string $memberId, string $aspId): string;

    /**
     * Lock the selected purchase and read both slots. Missing purchase returns null.
     * @return array{purchase_id:int|string,purchase_reference:string,member_id:int|string|null,
     *   asp_id:int|string|null,reconciliation_required:bool,member_entry:?array,asp_entry:?array}|null
     */
    public function lockPurchase(string $reference): ?array;

    /**
     * Save entry, acknowledgement, context and any required events in the same transaction.
     * Read back the actual stored values after triggers. A failure must return false or throw.
     * @param array{purchase_id:int|string,reference_id:string,form_token:string,invoice_number:?string,
     *   entry_mode:'member'|'ASP',entered_by:string,member_id:?string,asp_id:?string,bill_amount:string,
     *   discount_amount:string,payable_amount:string,discount_percent:string,status:'pending'} $entry
     * @param array{card_number:?string,service_delivered:?string,card_id?:string,card_type?:string,
     *   package_id?:string,category_id?:string,offer_id?:string} $context
     * @return array{bill_amount:string,discount_amount:string,payable_amount:string,discount_percent:string,
     *   card_number:?string,service_delivered:?string,card_id?:string,card_type?:string,
     *   package_id?:string,category_id?:string,offer_id?:string}|false
     */
    public function saveSubmission(array $entry, array $context, DiscountReceipt $receipt): array|false;
}

/** Member 3 exposes the same connection used by atomic(), only during its transaction. */
interface DiscountTransactionStore extends DiscountStore
{
    public function transactionPdo(): \PDO;
}

/** Only signal these AFTER rollback. Other failures, including uncertain commits, are not retried. */
final class ReferenceCollision extends RuntimeException {}
final class SubmissionRace extends RuntimeException {}
final class SubmissionRejected extends RuntimeException {}
final class DiscountRolledBack extends RuntimeException {}
final class DiscountOutcomeUnknown extends RuntimeException {}

enum DiscountAttemptStatus
{
    case BeforeWrite;
    case RolledBack;
    case Rejected;
    case Uncertain;
    case Accepted;
    case Replayed;
}

/** Internal recovery evidence. Never serialise this into the public result. */
final class DiscountAttempt
{
    public DiscountAttemptStatus $status = DiscountAttemptStatus::BeforeWrite;
    public bool $receiptAbsent = false;
    public bool $writeStarted = false;
}

/** Store only the original acknowledgement. Replays must never trigger new writes or emails. */
final readonly class DiscountReceipt
{
    public function __construct(
        public string $requestDigest,
        public string $purchaseReference,
        public string $submissionReference,
    ) {}

    /** @return array{success:true,code:'REPLAYED'|'ACCEPTED',purchase_reference:string,reference_id:string} */
    public function result(bool $replayed): array
    {
        return [
            'success' => true,
            'code' => $replayed ? 'REPLAYED' : 'ACCEPTED',
            'purchase_reference' => $this->purchaseReference,
            'reference_id' => $this->submissionReference,
        ];
    }
}

/** Fixed error vocabulary. Never return a raw exception, SQL text, token or counterpart amount. */
function discount_failure(string $code): array
{
    $messages = [
        'INVALID_REQUEST' => 'Check your form and try again.',
        'FORBIDDEN' => 'This submission is not authorised.',
        'INVALID_INPUT' => 'Check the transaction details and eligibility.',
        'CLARIFICATION_REQUIRED' => 'Choose an existing purchase or confirm a separate purchase.',
        'ASSOCIATION_UNRESOLVED' => 'The purchase could not be confirmed for this entry.',
        'RECONCILIATION_REQUIRED' => 'The purchase needs review before another entry can be added.',
        'RETRY_CONFLICT' => 'The request differs from the original submission.',
        'DUPLICATE_SUBMISSION' => 'This side has already submitted for that purchase.',
        'REVIEW_REQUIRED' => 'The current review state prevents this submission.',
        'UNAVAILABLE' => 'Submission unavailable. Check your receipt before retrying the same request.',
    ];
    if (!isset($messages[$code])) {
        $code = 'UNAVAILABLE';
    }
    return ['success' => false, 'code' => $code, 'message' => $messages[$code]];
}

/**
 * Technical decoded request limits. These are independent of approved business field lengths.
 * The same limits bound each saved recovery request. Count bytes and reject without truncating.
 */
function discount_request_within_limits(array $request): bool
{
    if (count($request) > 16) {
        return false;
    }
    $bytes = 0;
    foreach ($request as $key => $value) {
        if (strlen((string) $key) > 64 || (!is_string($value) && !is_int($value) && $value !== null)) {
            return false;
        }
        $size = strlen((string) $value);
        $bytes += strlen((string) $key) + $size;
        if ($size > 4096 || $bytes > 8192) {
            return false;
        }
    }
    return true;
}

/**
 * Allow only entry fields. The server supplies account, role, profile IDs, status and derived amounts.
 * @return array{member_code:?string,card_number:?string,asp_code:?string,invoice_number:?string,
 *   service_delivered:?string,bill_amount:string,discount_amount:string}
 */
function discount_request_details(array $request): array
{
    if (!discount_request_within_limits($request)) {
        throw new InvalidArgumentException('Request exceeds transport limits.');
    }
    $details = [];
    foreach (['member_code', 'card_number', 'asp_code', 'invoice_number', 'service_delivered', 'service_category', 'service_date', 'service_description'] as $key) {
        $value = $request[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Expected text.');
        }
        $details[$key] = $value === null || trim($value) === '' ? null : trim($value);
    }
    foreach (['card_number', 'service_delivered', 'service_category', 'service_description'] as $field) {
        $value = $request[$field] ?? null;
        if ($value !== null && (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
            || ($details[$field] !== null && preg_match('/[^\p{Z}\p{C}\s]/u', $value) !== 1))) {
            throw new InvalidArgumentException('Invalid entry context.');
        }
    }
    if ($details['service_category'] !== null && mb_strlen($details['service_category']) > 120) {
        throw new InvalidArgumentException('Invalid service category.');
    }
    if ($details['service_description'] !== null && mb_strlen($details['service_description']) > 500) {
        throw new InvalidArgumentException('Invalid service description.');
    }
    if ($details['service_date'] !== null) {
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $details['service_date'], $dm) !== 1
            || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
            throw new InvalidArgumentException('Invalid service date.');
        }
    }
    if ($details['invoice_number'] !== null
        && preg_match('/\A.{1,100}\z/us', $details['invoice_number']) !== 1) {
        throw new InvalidArgumentException('Invalid invoice.');
    }
    $details += discount_bill_fields($request);
    $meta = ['action', 'purchase_reference', 'csrf_token', 'form_token'];
    if (array_diff(array_keys($request), array_keys($details), $meta)) {
        throw new InvalidArgumentException('Unexpected field.');
    }
    return $details;
}

/**
 * Entry point for a trusted composition root. Missing adapters can never accept a request.
 * @param array{action:'initiate'|'join'|'clarify',csrf_token:string,form_token:string,
 *   purchase_reference?:?string,member_code?:?string,asp_code?:?string,card_number?:?string,
 *   invoice_number?:?string,service_delivered?:?string,bill_amount?:string|int,discount_amount?:string|int} $request
 * @return array{success:false,code:string,message:string}|array{success:true,code:'ACCEPTED'|'REPLAYED',
 *   purchase_reference:string,reference_id:string,submission_status?:string,missing_party?:?string,
 *   comparison?:string,association?:string,verification_at_submission?:'pending'}
 */
function submit_discount(
    array $request,
    ?DiscountRequestBoundary $boundary = null,
    ?DiscountValidator $validator = null,
    ?DiscountStore $store = null,
    ?DiscountReferences $references = null,
    ?DiscountAttempt $attempt = null,
): array {
    if ($boundary === null) {
        return discount_failure('UNAVAILABLE');
    }
    $workflow = new DiscountWorkflow($boundary, $validator, $store, $references ?? new DiscountReferences());
    return $workflow->submit($request, $attempt ?? new DiscountAttempt());
}

final readonly class DiscountWorkflow
{
    public function __construct(
        private DiscountRequestBoundary $boundary,
        private ?DiscountValidator $validator,
        private ?DiscountStore $store,
        private DiscountReferences $references,
    ) {}

    public function submit(array $request, ?DiscountAttempt $attempt = null): array
    {
        $attempt ??= new DiscountAttempt();
        $attempt->status = DiscountAttemptStatus::BeforeWrite;
        $attempt->receiptAbsent = $attempt->writeStarted = false;
        try {
            $actor = $this->authorise($request);
            $token = $request['form_token'];
            $action = $request['action'] ?? null;
            $reference = $request['purchase_reference'] ?? null;
            // Clarification never creates, merges or flags records. No purchase data is returned.
            if ($action === 'clarify') {
                if (array_diff(array_keys($request), ['action', 'csrf_token', 'form_token'])) {
                    return discount_failure('INVALID_REQUEST');
                }
                return discount_failure('CLARIFICATION_REQUIRED');
            }
            if (!discount_request_within_limits($request)) {
                return discount_failure('INVALID_INPUT');
            }
            // A protected clarification requires no storage or eligibility provider.
            if ($this->validator === null || $this->store === null) {
                return discount_failure('UNAVAILABLE');
            }
            if ($action === 'initiate' && ($reference === null || $reference === '')) {
                $reference = null;
            } elseif ($action !== 'join' || !is_string($reference) || !$this->references->acceptsPurchase($reference)) {
                return discount_failure('ASSOCIATION_UNRESOLVED');
            }

            try {
                $details = discount_request_details($request);
                // Bind the token to every accepted input. A rotated CSRF token is immaterial.
                $digest = hash('sha256', json_encode([
                    'discount-v1', $token, $actor->userId, $actor->entryMode, $actor->profileId, $action, $reference, $details,
                ], JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException | JsonException) {
                return discount_failure('INVALID_INPUT');
            }

            for ($number = 1; $number <= $this->references->maxAttempts; $number++) {
                $attempt->receiptAbsent = $attempt->writeStarted = false;
                try {
                    $result = $this->store->atomic(function () use ($actor, $details, $reference, $token, $digest, $attempt): array {
                        $previous = $this->store->lockReceipt($token);
                        if ($previous !== null) {
                            return $this->replay($previous, $digest, $reference);
                        }
                        $attempt->receiptAbsent = true;
                        return $this->record($actor, $details, $reference, $token, $digest, $attempt);
                    });
                    $attempt->status = $result['code'] === 'REPLAYED'
                        ? DiscountAttemptStatus::Replayed : DiscountAttemptStatus::Accepted;
                    return $result;
                } catch (ReferenceCollision | SubmissionRace) {
                    $attempt->status = DiscountAttemptStatus::RolledBack;
                    // A race can have a winner. Recheck the receipt under a fresh lock.
                    $attempt->receiptAbsent = false;
                }
            }
        } catch (SubmissionRejected $e) {
            $attempt->status = $e->getMessage() === 'UNAVAILABLE'
                ? ($attempt->writeStarted ? DiscountAttemptStatus::RolledBack : DiscountAttemptStatus::BeforeWrite)
                : DiscountAttemptStatus::Rejected;
            return discount_failure($e->getMessage());
        } catch (DiscountOutcomeUnknown) {
            $attempt->status = DiscountAttemptStatus::Uncertain;
        } catch (DiscountRolledBack) {
            $attempt->status = $attempt->writeStarted ? DiscountAttemptStatus::RolledBack : DiscountAttemptStatus::BeforeWrite;
        } catch (Throwable) {
            // Unclassified stores cannot establish rollback after a write was attempted.
            $attempt->status = $attempt->writeStarted ? DiscountAttemptStatus::Uncertain : DiscountAttemptStatus::BeforeWrite;
        }
        return discount_failure('UNAVAILABLE');
    }

    private function authorise(array $request): DiscountParticipant
    {
        if (!$this->boundary->isPost()) {
            throw new SubmissionRejected('INVALID_REQUEST');
        }
        $actor = $this->boundary->currentParticipant();
        $csrf = $request['csrf_token'] ?? null;
        $token = $request['form_token'] ?? null;
        if ($actor === null || !is_string($csrf) || $csrf === '' || !$this->boundary->verifyCsrf($csrf)
            || !is_string($token) || !$this->references->acceptsFormToken($token)
            || hash_equals($csrf, $token) || !$this->boundary->acceptsFormToken($actor, $token)) {
            throw new SubmissionRejected('FORBIDDEN');
        }
        return $actor;
    }

    private function replay(DiscountReceipt $previous, string $digest, ?string $reference): array
    {
        if (!hash_equals($previous->requestDigest, $digest)) {
            throw new SubmissionRejected('RETRY_CONFLICT');
        }
        if (!$this->references->acceptsPurchase($previous->purchaseReference)
            || !$this->references->acceptsSubmission($previous->submissionReference)
            || ($reference !== null && $previous->purchaseReference !== $reference)) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        return $previous->result(true);
    }

    private function record(
        DiscountParticipant $actor,
        array $details,
        ?string $reference,
        string $token,
        string $digest,
        DiscountAttempt $attempt,
    ): array {
        // Only initiate has a null reference here. Keep server context out of the retry digest.
        $validation = $details + [
            'action' => $reference === null ? 'initiate' : 'join',
            'purchase_reference' => $reference,
        ];
        $locked = null;
        if ($this->store instanceof DiscountTransactionStore) {
            $validation['pdo'] = $this->store->transactionPdo();
            // Lazy, per attempt, after token locking. Never pass the other side's amounts.
            $validation['resolve_purchase'] = function () use ($reference, &$locked): ?array {
                if ($reference === null) {
                    throw new SubmissionRejected('UNAVAILABLE');
                }
                $locked ??= $this->store->lockPurchase($reference);
                return $locked === null ? null : array_intersect_key($locked, array_flip([
                    'purchase_id', 'purchase_reference', 'member_id', 'asp_id',
                ]));
            };
        }
        $validated = $this->validator->validate($actor, $validation);
        if ($validated === null) {
            throw new SubmissionRejected('INVALID_INPUT');
        }
        $memberId = discount_id($validated['member_id'] ?? null);
        $aspId = discount_id($validated['asp_id'] ?? null);
        if (!$actor->owns($validated)) {
            throw new SubmissionRejected('FORBIDDEN');
        }
        // Member 2 supplies the calculated amounts. The store must independently confirm them.
        if (discount_decimal($validated['bill_amount'] ?? null) !== $details['bill_amount']
            || discount_decimal($validated['discount_amount'] ?? null) !== $details['discount_amount']) {
            throw new SubmissionRejected('INVALID_INPUT');
        }
        $amounts = discount_canonical_amounts($validated);
        $context = $this->validatedContext($details, $validated);

        $mode = $actor->entryMode;
        if ($reference === null) {
            $reference = $this->references->purchase();
            $attempt->writeStarted = true;
            $id = $this->store->createPurchase($reference, $memberId, $aspId);
            $association = 'initiated';
            $purchase = [
                'purchase_id' => discount_id($id),
                'purchase_reference' => $reference,
                'member_id' => $memberId,
                'asp_id' => $aspId,
                'member_entry' => null,
                'asp_entry' => null,
                'reconciliation_required' => false,
            ];
        } else {
            $purchase = $this->existingPurchase($actor, $validated, $reference, $locked);
            $association = 'joined';
        }
        $member = $purchase['member_entry'];
        $asp = $purchase['asp_entry'];
        $own = $mode === 'member' ? $member : $asp;
        $other = $mode === 'member' ? $asp : $member;
        // Both roles get identical precedence. Re-read under the already-held token lock
        // before reporting a duplicate, even if the other side has since been reviewed.
        if ($own !== null) {
            $winner = $this->store->lockReceipt($token);
            if ($winner !== null) {
                $attempt->receiptAbsent = false;
                return $this->replay($winner, $digest, $reference);
            }
            throw new SubmissionRejected('DUPLICATE_SUBMISSION');
        }
        if ($other !== null) {
            if (($other['status'] ?? null) !== 'pending' || ($purchase['participant_authored'] ?? true) !== true) {
                throw new SubmissionRejected('REVIEW_REQUIRED');
            }
            // A stored slot must already contain the canonical values read from the database.
            discount_canonical_amounts($other);
        }
        $before = \determine_submission_status($member !== null, $asp !== null);
        if (!\can_record_submission($before, $mode, 'pending')) {
            throw new SubmissionRejected('REVIEW_REQUIRED');
        }
        $entry = [
            'purchase_id' => $purchase['purchase_id'],
            'reference_id' => $this->references->submission(),
            'form_token' => $token,
            'invoice_number' => $details['invoice_number'],
            'entry_mode' => $mode,
            'entered_by' => $actor->userId,
            'member_id' => $mode === 'member' ? $memberId : null,
            'asp_id' => $mode === 'ASP' ? $aspId : null,
            'status' => 'pending',
        ] + $amounts;
        if ($mode === 'member') {
            $member = $entry;
        } else {
            $asp = $entry;
        }
        $comparison = discount_stored_amounts_comparison($purchase, $member, $asp);
        if ($member !== null && $asp !== null && $comparison === 'unresolved') {
            throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
        }
        $receipt = new DiscountReceipt($digest, $reference, $entry['reference_id']);
        $attempt->writeStarted = true;
        $stored = $this->store->saveSubmission($entry, $context, $receipt);
        if ($stored === false || discount_canonical_amounts($stored) !== $amounts) {
            throw new SubmissionRejected('UNAVAILABLE');
        }
        foreach ($context as $field => $value) {
            if (!array_key_exists($field, $stored) || $stored[$field] !== $value) {
                throw new SubmissionRejected('UNAVAILABLE');
            }
        }

        // Only the initial response carries this transient snapshot. Current state needs a fresh read.
        return $receipt->result(false) + [
            'submission_status' => \determine_submission_status($member !== null, $asp !== null),
            'missing_party' => \missing_submission($member !== null, $asp !== null),
            'comparison' => $comparison,
            'association' => $association,
            'verification_at_submission' => 'pending',
        ];
    }

    /** Keep validated service metadata together. Storage must confirm every supplied field. */
    private function validatedContext(array $details, array $validated): array
    {
        $context = ['card_number' => null, 'service_delivered' => null];
        foreach ($context as $field => $_) {
            $value = $validated[$field] ?? null;
            // Require exact preservation of the trimmed entry. Eligibility belongs to Member 2.
            if ($value !== $details[$field]) {
                throw new SubmissionRejected('UNAVAILABLE');
            }
            $context[$field] = $value;
        }
        foreach (['service_category', 'service_date', 'service_description'] as $optField) {
            if (($details[$optField] ?? null) !== null) {
                $value = $validated[$optField] ?? null;
                if ($value !== $details[$optField]) {
                    throw new SubmissionRejected('UNAVAILABLE');
                }
                $context[$optField] = $value;
            }
        }
        $metadata = ['card_id', 'card_type', 'package_id', 'category_id', 'offer_id'];
        if (array_intersect($metadata, array_keys($validated))) {
            foreach ($metadata as $field) {
                $value = $validated[$field] ?? null;
                if (!is_string($value) || $value === '') {
                    throw new SubmissionRejected('UNAVAILABLE');
                }
                $context[$field] = $value;
            }
        }
        return $context;
    }

    private function existingPurchase(
        DiscountParticipant $actor,
        array $validated,
        string $reference,
        ?array $purchase,
    ): array {
        $purchase ??= $this->store->lockPurchase($reference);
        $association = discount_association($actor, $validated, $purchase, $reference);
        if ($association === 'reconciliation_required') {
            throw new SubmissionRejected('RECONCILIATION_REQUIRED');
        }
        if ($association !== 'associated') {
            // Do not reveal whether a reference belongs to somebody else.
            throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
        }
        if (!array_key_exists('member_entry', $purchase) || !array_key_exists('asp_entry', $purchase)) {
            throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
        }
        $member = $purchase['member_entry'];
        $asp = $purchase['asp_entry'];
        foreach (['member' => $member, 'ASP' => $asp] as $side => $existing) {
            if ($existing === null) {
                continue;
            }
            if (!is_array($existing) || !discount_entry_belongs($purchase, $existing, $side)) {
                throw new SubmissionRejected('ASSOCIATION_UNRESOLVED');
            }
        }
        return $purchase;
    }
}
