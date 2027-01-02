<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use RuntimeException;

require_once __DIR__ . '/transaction_store.php';
require_once __DIR__ . '/admin_actions.php';

/** Stores transaction evidence and idempotency using the shared schema tables. */
final class PdoDiscountEvidence implements DiscountStorageEvidence, DiscountPurchaseEvidenceInitializer, DiscountSubmissionEvents
{
    public function initialisePurchase(PDO $pdo, string $purchaseId): void
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT dp.member_id, dp.card_id, c.member_id AS card_member_id
            FROM discount_purchases dp
            JOIN member_cards c ON c.id = dp.card_id
            WHERE dp.purchase_id = :id
            FOR UPDATE
            SQL, ['id'=>discount_id($purchaseId)])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['card_id'] === null
            || discount_id($row['member_id']) !== discount_id($row['card_member_id'])) {
            throw new RuntimeException('Purchase membership binding could not be verified.');
        }
    }

    public function reconciliationRequired(PDO $pdo, string $purchaseId): bool
    {
        $state = discount_storage_query($pdo, 'SELECT reconciliation_status FROM discount_purchases WHERE purchase_id = :id', [
            'id'=>discount_id($purchaseId),
        ])->fetchColumn();
        return match ($state) {
            'pending', 'neither_submitted', 'missing_member', 'missing_asp', 'matched' => false,
            'mismatch' => true,
            false => throw new DiscountReconciliationUnrecorded('No reconciliation decision is recorded.'),
            default => throw new RuntimeException('Authoritative reconciliation state is unavailable.'),
        };
    }

    public function readReceipt(PDO $pdo, string $formToken): ?DiscountReceipt
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT e.original_payload, ev.processing_result, ev.result_reference,
                   ev.purchase_id AS event_purchase_id, ev.transaction_id AS event_transaction_id,
                   t.purchase_id AS current_purchase_id, t.id AS current_transaction_id,
                   p.purchase_reference AS current_purchase, t.reference_id AS current_submission, t.form_token
            FROM discount_request_events ev
            JOIN discount_transactions t ON t.id = ev.transaction_id
            JOIN discount_purchases p ON p.purchase_id = t.purchase_id
            JOIN discount_submission_evidence e ON e.transaction_id = t.id AND e.purchase_id = p.purchase_id
            WHERE ev.request_key = :token AND BINARY ev.request_key = BINARY :exact
              AND ev.request_source = 'web' AND ev.request_status = 'processed'
            SQL, ['token'=>$formToken,'exact'=>$formToken])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $payload = self::decodeObject($row['original_payload']);
        $result = self::decodeObject($row['processing_result']);
        $digest = $payload['request_digest'] ?? null;
        $purchaseReference = $payload['purchase_reference'] ?? null;
        $submissionReference = $payload['submission_reference'] ?? null;
        if ($row['form_token'] !== $formToken
            || $row['current_purchase'] !== $purchaseReference
            || $row['current_submission'] !== $submissionReference
            || $row['result_reference'] !== $submissionReference
            || discount_id($row['event_purchase_id']) !== discount_id($row['current_purchase_id'])
            || discount_id($row['event_transaction_id']) !== discount_id($row['current_transaction_id'])
            || ($result['request_digest'] ?? null) !== $digest
            || ($result['purchase_reference'] ?? null) !== $purchaseReference
            || ($result['submission_reference'] ?? null) !== $submissionReference
            || !is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1
            || !is_string($purchaseReference) || !is_string($submissionReference)) {
            throw new RuntimeException('Historical receipt linkage is inconsistent.');
        }
        return new DiscountReceipt($digest, $purchaseReference, $submissionReference);
    }

    public function persistSubmission(PDO $pdo, string $submissionId, string $formToken, DiscountReceipt $receipt, array $context): void
    {
        self::requireTransaction($pdo);
        $columns = DISCOUNT_ENTRY_COLUMNS;
        $row = discount_storage_query($pdo, <<<SQL
            SELECT {$columns}, dt.form_token, dt.purchase_id, p.purchase_reference
            FROM discount_transactions dt
            JOIN discount_purchases p ON p.purchase_id = dt.purchase_id
            WHERE dt.id = :id
            SQL, ['id'=>discount_id($submissionId)])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['form_token'] !== $formToken || $row['status'] !== 'pending'
            || $row['verified_by'] !== null || $row['verified_at'] !== null
            || $row['purchase_reference'] !== $receipt->purchaseReference || $row['reference_id'] !== $receipt->submissionReference
            || preg_match('/\A[0-9a-f]{64}\z/', $receipt->requestDigest) !== 1) {
            throw new RuntimeException('Submission evidence must match the original pending entry.');
        }
        discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_submission_evidence
                (transaction_id, purchase_id, submitted_by, submitted_as, original_invoice_number,
                 original_bill_amount, original_discount_amount, original_payable_amount, original_discount_percent,
                 original_payload, receipt_status, evidence_status, submitted_at)
            VALUES (:id, :purchase_id, :submitter, :mode, :invoice, :bill, :discount, :payable, :percent,
                    :payload, 'none', 'submitted', CURRENT_TIMESTAMP)
            SQL, [
                'id'=>$submissionId, 'purchase_id'=>$row['purchase_id'], 'submitter'=>$row['entered_by'],
                'mode'=>$row['entry_mode'], 'invoice'=>$row['invoice_number'],
                'bill'=>$row['bill_amount'], 'discount'=>$row['discount_amount'],
                'payable'=>$row['payable_amount'], 'percent'=>$row['discount_percent'],
                'payload'=>json_encode([
                    'version'=>1, 'request_digest'=>$receipt->requestDigest,
                    'purchase_reference'=>$receipt->purchaseReference,
                    'submission_reference'=>$receipt->submissionReference,
                    'validated_context'=>$context, 'original_entry'=>discount_storage_entry($row),
                ], JSON_THROW_ON_ERROR),
            ]);
    }

    public function readContext(PDO $pdo, string $submissionId): array
    {
        return $this->readEvidence($pdo, $submissionId, 'validated_context');
    }

    public function readOriginal(PDO $pdo, string $submissionId): array
    {
        return $this->readEvidence($pdo, $submissionId, 'original_entry');
    }

    private function readEvidence(PDO $pdo, string $submissionId, string $field): array
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo,
            'SELECT original_payload FROM discount_submission_evidence WHERE transaction_id = :id',
            ['id'=>discount_id($submissionId)]
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Submission evidence is unavailable.');
        }
        $payload = self::decodeObject($row['original_payload']);
        if (!array_key_exists($field, $payload)) {
            throw new RuntimeException('Submission evidence is invalid.');
        }
        $value = $payload[$field];
        if (!is_array($value)) {
            throw new RuntimeException('Submission evidence is invalid.');
        }
        return $value;
    }

    public function capture(PDO $pdo, DiscountSubmissionEvent $event): void
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT t.form_token, t.entry_mode, t.reference_id, p.purchase_reference, e.original_payload
            FROM discount_transactions t
            JOIN discount_purchases p ON p.purchase_id = t.purchase_id
            JOIN discount_submission_evidence e ON e.transaction_id = t.id AND e.purchase_id = p.purchase_id
            WHERE t.id = :id AND t.purchase_id = :purchase_id
            SQL, ['id'=>$event->submissionId,'purchase_id'=>$event->purchaseId])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['form_token'] === '' || $row['entry_mode'] !== $event->entryMode
            || $row['reference_id'] !== $event->receiptReference || $row['purchase_reference'] !== $event->purchaseReference) {
            throw new RuntimeException('Committed notification event could not be prepared.');
        }
        $payload = self::decodeObject($row['original_payload']);
        $digest = $payload['request_digest'] ?? null;
        if (!is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1
            || ($payload['purchase_reference'] ?? null) !== $event->purchaseReference
            || ($payload['submission_reference'] ?? null) !== $event->receiptReference) {
            throw new RuntimeException('Committed submission evidence is inconsistent.');
        }
        $processing = json_encode([
            'request_digest'=>$digest, 'purchase_reference'=>$event->purchaseReference,
            'submission_reference'=>$event->receiptReference,
        ], JSON_THROW_ON_ERROR);
        $inserted = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_request_events
                (request_key, purchase_id, transaction_id, request_source, request_status,
                 result_reference, processing_result, processed_at)
            VALUES (:token, :purchase_id, :transaction_id, 'web', 'processed',
                    :reference, :result, CURRENT_TIMESTAMP)
            SQL, [
                'token'=>$row['form_token'], 'purchase_id'=>$event->purchaseId,
                'transaction_id'=>$event->submissionId, 'reference'=>$event->receiptReference,
                'result'=>$processing,
            ]);
        if ($inserted->rowCount() !== 1) {
            throw new RuntimeException('Committed notification event could not be prepared.');
        }
    }

    private static function decodeObject(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            throw new RuntimeException('Submission evidence is unavailable.');
        }
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new RuntimeException('Submission evidence is invalid.');
        }
        return $value;
    }

    private static function requireTransaction(PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Discount evidence requires an active transaction.');
        }
    }
}

/** Uses the existing shared audit table under the purchase lock, in the same commit as the review. */
final readonly class PdoDiscountReviewEvidence implements DiscountAdminWriteEvidence
{
    public function __construct(private PdoDiscountEvidence $evidence) {}

    public function reviewVersion(PDO $pdo, string $purchaseId): string
    {
        $version = discount_storage_query($pdo, <<<'SQL'
            SELECT COALESCE(MAX(id), 0) FROM audit_logs
            WHERE module = 'team_d_discount_review' AND record_id = :id
            SQL, ['id'=>discount_id($purchaseId)])->fetchColumn();
        return $version === 0 || $version === '0' ? '0' : discount_id($version);
    }

    public function preserveOriginal(PDO $pdo, array $entry): array
    {
        return $this->evidence->readOriginal($pdo, $entry['id']);
    }

    public function applyCorrection(PDO $pdo, array $intent, array $purchase, int $at): void
    {
        $entry = $purchase[$intent['entry_mode'] === 'member' ? 'member_entry' : 'asp_entry'];
        if (!$pdo->inTransaction() || $entry === null || $intent['target_receipts'] !== [$entry['reference_id']]) {
            throw new RuntimeException('Correction must target one locked submission.');
        }
        $amounts = discount_canonical_amounts($intent['proposed_amounts']);
        $updated = discount_storage_query($pdo, <<<'SQL'
            UPDATE discount_transactions
            SET bill_amount = :bill, discount_amount = :discount, status = :status, verified_at = NULL, verified_by = NULL
            WHERE id = :id AND purchase_id = :purchase AND entry_mode = :role AND BINARY reference_id = BINARY :receipt
                AND status = :prior
            SQL, [
                'bill'=>$amounts['bill_amount'], 'discount'=>$amounts['discount_amount'],
                'status'=>$entry['status'] === 'verified' ? 'pending' : $entry['status'], 'id'=>$entry['id'],
                'purchase'=>$intent['purchase_id'], 'role'=>$entry['entry_mode'],
                'receipt'=>$entry['reference_id'], 'prior'=>$entry['status'],
            ]);
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('Correction did not update the reviewed submission.');
        }
    }

    public function appendAudit(PDO $pdo, array $event): void
    {
        if (!$pdo->inTransaction() || !in_array($event['action'], ['verify','reject','correct'], true)) {
            throw new RuntimeException('Audit must describe one transactional Admin decision.');
        }
        $written = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO audit_logs (user_id, action, module, record_id, previous_values, new_values, request_method, created_at)
            VALUES (:actor, :action, 'team_d_discount_review', :id, :before, :after, 'POST', FROM_UNIXTIME(:at))
            SQL, [
                'actor'=>discount_id($event['admin_account_id']), 'action'=>'discount_' . $event['action'],
                'id'=>discount_id($event['purchase_id']), 'at'=>discount_storage_uint($event['at']),
                'before'=>json_encode($event['before'], JSON_THROW_ON_ERROR),
                'after'=>json_encode([
                    'purchase'=>$event['after'], 'target_receipts'=>$event['target_receipts'],
                    'reason'=>$event['reason'], 'original'=>$event['original'],
                ], JSON_THROW_ON_ERROR),
            ]);
        if ($written->rowCount() !== 1) {
            throw new RuntimeException('Discount audit append was not confirmed.');
        }
    }
}
