<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use RuntimeException;

require_once __DIR__ . '/transaction_store.php';
require_once __DIR__ . '/admin_actions.php';

/** Requires the reviewed evidence migration. The public dependency factory does not enable it. */
final class PdoDiscountEvidence implements DiscountStorageEvidence, DiscountPurchaseEvidenceInitializer, DiscountSubmissionEvents
{
    public function initialisePurchase(PDO $pdo, string $purchaseId): void
    {
        self::requireTransaction($pdo);
        discount_storage_query($pdo, "INSERT INTO discount_purchase_evidence (purchase_id, reconciliation) VALUES (:id, 'clear')", [
            'id'=>discount_id($purchaseId),
        ]);
    }

    public function reconciliationRequired(PDO $pdo, string $purchaseId): bool
    {
        $state = discount_storage_query($pdo, 'SELECT reconciliation FROM discount_purchase_evidence WHERE purchase_id = :id', [
            'id'=>discount_id($purchaseId),
        ])->fetchColumn();
        return match ($state) {
            'clear' => false,
            'held' => true,
            false => throw new DiscountReconciliationUnrecorded('No reconciliation decision is recorded.'),
            default => throw new RuntimeException('Authoritative reconciliation state is unavailable.'),
        };
    }

    public function readReceipt(PDO $pdo, string $formToken): ?DiscountReceipt
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT LOWER(HEX(e.request_digest)) AS digest, e.purchase_reference, e.submission_reference,
                   p.purchase_reference AS current_purchase, t.reference_id AS current_submission
            FROM discount_submission_evidence e
            JOIN discount_transactions t ON t.id = e.submission_id
            JOIN discount_purchases p ON p.purchase_id = t.purchase_id
            WHERE t.form_token = :token AND BINARY t.form_token = BINARY :exact
            SQL, ['token'=>$formToken,'exact'=>$formToken])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if ($row['purchase_reference'] !== $row['current_purchase'] || $row['submission_reference'] !== $row['current_submission']) {
            throw new RuntimeException('Historical receipt linkage is inconsistent.');
        }
        return new DiscountReceipt($row['digest'], $row['purchase_reference'], $row['submission_reference']);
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
                (submission_id, request_digest, purchase_reference, submission_reference, validated_context, original_entry)
            VALUES (:id, UNHEX(:digest), :purchase, :submission, :context, :original)
            SQL, [
                'id'=>$submissionId, 'digest'=>$receipt->requestDigest, 'purchase'=>$receipt->purchaseReference,
                'submission'=>$receipt->submissionReference, 'context'=>json_encode($context, JSON_THROW_ON_ERROR),
                'original'=>json_encode(discount_storage_entry($row), JSON_THROW_ON_ERROR),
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
            'SELECT validated_context, original_entry FROM discount_submission_evidence WHERE submission_id = :id',
            ['id'=>discount_id($submissionId)]
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Submission evidence is unavailable.');
        }
        $value = json_decode($row[$field], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new RuntimeException('Submission evidence is invalid.');
        }
        return $value;
    }

    public function capture(PDO $pdo, DiscountSubmissionEvent $event): void
    {
        self::requireTransaction($pdo);
        $eventRow = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_submission_events (submission_id)
            SELECT t.id FROM discount_transactions t
            JOIN discount_submission_evidence e ON e.submission_id = t.id
            WHERE t.id = :id AND t.purchase_id = :purchase_id AND t.entry_mode = :mode
                AND BINARY e.purchase_reference = BINARY :purchase AND BINARY e.submission_reference = BINARY :submission
            SQL, [
                'id'=>$event->submissionId, 'purchase_id'=>$event->purchaseId, 'mode'=>$event->entryMode,
                'purchase'=>$event->purchaseReference, 'submission'=>$event->receiptReference,
            ]);
        if ($eventRow->rowCount() !== 1) {
            throw new RuntimeException('Committed notification event could not be prepared.');
        }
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
