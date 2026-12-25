<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use RuntimeException;

require_once __DIR__ . '/transaction_store.php';
require_once __DIR__ . '/admin_actions.php';
require_once __DIR__ . '/reminders.php';

/** Team G's shared evidence tables. A caller must use the canonical purchase transaction. */
final class PdoDiscountEvidence implements DiscountStorageEvidence, DiscountPurchaseEvidenceInitializer, DiscountSubmissionEvents
{
    public function __construct(private readonly DiscountSubmissionNoticeScope $noticeScope = DiscountSubmissionNoticeScope::Submission) {}
    /** @var array<string, array{receipt_filename:string,receipt_storage_reference:string,receipt_mime_type:string,receipt_file_size_bytes:int}> */
    private array $receiptUploads = [];

    public function attachReceiptUpload(string $formToken, array $metadata): void
    {
        $this->receiptUploads[$formToken] = [
            'receipt_filename' => (string) ($metadata['receipt_filename'] ?? ''),
            'receipt_storage_reference' => (string) ($metadata['receipt_storage_reference'] ?? ''),
            'receipt_mime_type' => (string) ($metadata['receipt_mime_type'] ?? ''),
            'receipt_file_size_bytes' => (int) ($metadata['receipt_file_size_bytes'] ?? 0),
        ];
    }

    public function initialisePurchase(PDO $pdo, string $purchaseId): void
    {
        self::requireTransaction($pdo);
        // Only a new canonical purchase starts cleared. Never infer clearance for a migrated row.
        $row = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_reconciliation_history
                (purchase_id, member_submission_received, asp_submission_received, updated_status, reconciliation_details)
            SELECT p.purchase_id, FALSE, FALSE, p.reconciliation_status, JSON_OBJECT('team_d_clearance', 'clear')
            FROM discount_purchases p
            WHERE p.purchase_id = :id AND p.reconciliation_status = 'pending'
              AND NOT EXISTS (SELECT 1 FROM discount_transactions t WHERE t.purchase_id = p.purchase_id)
            SQL, ['id'=>discount_id($purchaseId)]);
        if ($row->rowCount() !== 1) {
            throw new RuntimeException('The initial reconciliation decision was not recorded.');
        }
    }

    public function reconciliationRequired(PDO $pdo, string $purchaseId): bool
    {
        $state = discount_storage_query($pdo, <<<'SQL'
            SELECT JSON_UNQUOTE(JSON_EXTRACT(reconciliation_details, '$.team_d_clearance'))
            FROM discount_reconciliation_history
            WHERE purchase_id = :id AND JSON_CONTAINS_PATH(reconciliation_details, 'one', '$.team_d_clearance')
            ORDER BY id DESC LIMIT 1
            SQL, ['id'=>discount_id($purchaseId)])->fetchColumn();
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
            SELECT r.processing_result, r.result_reference, p.purchase_reference, t.reference_id
            FROM discount_request_events r
            JOIN discount_transactions t ON t.id = r.transaction_id AND t.purchase_id = r.purchase_id
            JOIN discount_purchases p ON p.purchase_id = r.purchase_id
            JOIN discount_submission_evidence e ON e.transaction_id = t.id AND e.purchase_id = p.purchase_id
                AND e.submitted_by = t.entered_by AND e.submitted_as = t.entry_mode
            WHERE r.request_key = :key AND BINARY r.request_key = BINARY :exact
                AND BINARY t.form_token = BINARY r.request_key
                AND r.request_source = 'team_d' AND r.request_status = 'processed'
            SQL, ['key'=>$formToken, 'exact'=>$formToken])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $result = json_decode($row['processing_result'], true, flags: JSON_THROW_ON_ERROR);
        if (($result['purchase_reference'] ?? null) !== $row['purchase_reference']
            || $row['result_reference'] !== $row['reference_id']
            || !is_string($result['request_digest'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/', $result['request_digest']) !== 1) {
            throw new RuntimeException('Historical receipt linkage is inconsistent.');
        }
        return new DiscountReceipt($result['request_digest'], $row['purchase_reference'], $row['result_reference']);
    }

    public function persistSubmission(PDO $pdo, string $submissionId, string $formToken, DiscountReceipt $receipt, array $context): void
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT t.purchase_id, t.member_id AS slot_member_id, t.asp_id AS slot_asp_id, t.entry_mode, p.card_id,
                   p.member_submission_received, p.asp_submission_received
            FROM discount_transactions t
            JOIN discount_purchases p ON p.purchase_id = t.purchase_id
            JOIN discount_submission_evidence e ON e.transaction_id = t.id AND e.purchase_id = p.purchase_id
                AND e.submitted_by = t.entered_by AND e.submitted_as = t.entry_mode
                AND e.original_invoice_number <=> t.invoice_number
                AND e.original_bill_amount = t.bill_amount AND e.original_discount_amount = t.discount_amount
                AND e.original_payable_amount = t.payable_amount AND e.original_discount_percent = t.discount_percent
                AND e.submitted_at = t.created_at AND e.evidence_status = 'submitted'
            WHERE t.id = :id AND BINARY t.form_token = BINARY :token
                AND BINARY p.purchase_reference = BINARY :purchase AND BINARY t.reference_id = BINARY :receipt
                AND t.status = 'pending' AND t.verified_by IS NULL AND t.verified_at IS NULL
            SQL, ['id'=>discount_id($submissionId), 'token'=>$formToken,
                'purchase'=>$receipt->purchaseReference, 'receipt'=>$receipt->submissionReference])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || preg_match('/\A[0-9a-f]{64}\z/', $receipt->requestDigest) !== 1) {
            throw new RuntimeException('The database did not preserve the submitted original.');
        }
        $ownFlag = $row['entry_mode'] === 'member' ? 'member_submission_received' : 'asp_submission_received';
        if (discount_storage_uint($row[$ownFlag]) !== 1) {
            throw new RuntimeException('The shared reconciliation trigger did not record the new submission.');
        }
        $cardId = discount_id($context['card_id'] ?? null);
        if ($row['card_id'] !== null && discount_id($row['card_id']) !== $cardId) {
            throw new SubmissionRejected('RECONCILIATION_REQUIRED');
        }
        if ($row['card_id'] === null) {
            $binding = discount_storage_query($pdo, <<<'SQL'
                UPDATE discount_purchases p JOIN member_cards c ON c.id = :card AND c.member_id = p.member_id
                SET p.card_id = c.id WHERE p.purchase_id = :purchase AND p.card_id IS NULL AND c.plan_id IS NOT NULL
                SQL, ['card'=>$cardId, 'purchase'=>discount_id($row['purchase_id'])]);
            if ($binding->rowCount() !== 1) {
                throw new RuntimeException('The validated card could not be bound to the purchase.');
            }
        }
        $upload = $this->receiptUploads[$formToken] ?? null;

        if (is_array($upload)) {
            if (
                $upload['receipt_filename'] === ''
                || $upload['receipt_storage_reference'] === ''
                || $upload['receipt_mime_type'] === ''
                || $upload['receipt_file_size_bytes'] <= 0
            ) {
                throw new RuntimeException('Uploaded receipt metadata is incomplete.');
            }

            $receiptUpdate = discount_storage_query($pdo, <<<'SQL'
                UPDATE discount_submission_evidence
                SET receipt_filename = :filename,
                    receipt_storage_reference = :storage_reference,
                    receipt_mime_type = :mime_type,
                    receipt_file_size_bytes = :file_size,
                    receipt_status = 'received'
                WHERE transaction_id = :submission
                  AND purchase_id = :purchase
                  AND evidence_status = 'submitted'
                SQL, [
                    'filename' => $upload['receipt_filename'],
                    'storage_reference' => $upload['receipt_storage_reference'],
                    'mime_type' => $upload['receipt_mime_type'],
                    'file_size' => $upload['receipt_file_size_bytes'],
                    'submission' => discount_id($submissionId),
                    'purchase' => discount_id($row['purchase_id']),
                ]);

            if ($receiptUpdate->rowCount() !== 1) {
                throw new RuntimeException('Uploaded receipt could not be linked to submission evidence.');
            }
        }
        discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_request_events
                (request_key, purchase_id, transaction_id, request_source, request_status,
                 result_reference, processing_result, processed_at)
            VALUES (:token, :purchase, :submission, 'team_d', 'processed', :receipt, :result, CURRENT_TIMESTAMP)
            SQL, ['token'=>$formToken, 'purchase'=>discount_id($row['purchase_id']), 'submission'=>$submissionId,
                'receipt'=>$receipt->submissionReference, 'result'=>json_encode([
                    'request_digest'=>$receipt->requestDigest,
                    'purchase_reference'=>$receipt->purchaseReference,
                    'validated_context'=>$context,
                    'member_id'=>$row['slot_member_id'] === null ? null : discount_id($row['slot_member_id']),
                    'asp_id'=>$row['slot_asp_id'] === null ? null : discount_id($row['slot_asp_id']),
                ], JSON_THROW_ON_ERROR)]);
        if (discount_storage_uint($row['member_submission_received']) === 1
            && discount_storage_uint($row['asp_submission_received']) === 1) {
            pause_completed_discount_reminders($pdo, discount_id($row['purchase_id']));
        }
    }

    public function readContext(PDO $pdo, string $submissionId): array
    {
        self::requireTransaction($pdo);
        $payload = discount_storage_query($pdo, <<<'SQL'
            SELECT r.processing_result FROM discount_request_events r
            JOIN discount_transactions t ON t.id = r.transaction_id AND t.purchase_id = r.purchase_id
                AND BINARY t.form_token = BINARY r.request_key
            WHERE r.transaction_id = :id AND r.request_source = 'team_d' AND r.request_status = 'processed'
            SQL, ['id'=>discount_id($submissionId)])->fetchColumn();
        $context = is_string($payload) ? (json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['validated_context'] ?? null) : null;
        if (!is_array($context)) {
            throw new RuntimeException('Accepted request context is unavailable.');
        }
        return $context;
    }

    public function readOriginal(PDO $pdo, string $submissionId): array
    {
        self::requireTransaction($pdo);
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT t.id, e.purchase_id, r.result_reference AS reference_id, e.original_invoice_number AS invoice_number,
                   e.submitted_as AS entry_mode, e.submitted_by AS entered_by, r.processing_result,
                   e.original_bill_amount AS bill_amount, e.original_discount_amount AS discount_amount,
                   e.original_payable_amount AS payable_amount, e.original_discount_percent AS discount_percent,
                   JSON_UNQUOTE(JSON_EXTRACT(e.original_payload, '$.status')) AS status,
                   NULL AS verified_by, NULL AS verified_at, UNIX_TIMESTAMP(e.submitted_at) AS created_at
            FROM discount_submission_evidence e
            JOIN discount_transactions t ON t.id = e.transaction_id AND t.purchase_id = e.purchase_id
            JOIN discount_request_events r ON r.transaction_id = t.id AND r.purchase_id = t.purchase_id
                AND BINARY r.request_key = BINARY t.form_token AND BINARY r.result_reference = BINARY t.reference_id
            WHERE e.transaction_id = :id AND r.request_source = 'team_d' AND r.request_status = 'processed'
            SQL, ['id'=>discount_id($submissionId)])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            // A backfill of effective legacy amounts is not proof of an original accepted submission.
            throw new RuntimeException('The original canonical submission is unavailable.');
        }
        $result = json_decode($row['processing_result'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($result) || !array_key_exists('member_id', $result) || !array_key_exists('asp_id', $result)) {
            throw new RuntimeException('The original participant identity is unavailable.');
        }
        $row['member_id'] = $result['member_id'];
        $row['asp_id'] = $result['asp_id'];
        return discount_storage_entry($row);
    }

    public function capture(PDO $pdo, DiscountSubmissionEvent $event): void
    {
        self::requireTransaction($pdo);
        // Source events are durable inputs for policy. They are not a claim to send a message.
        $row = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO discount_notification_reservations
                (reservation_key, event_type, purchase_id, transaction_id, evidence_id)
            SELECT :key, :source_type, p.purchase_id, t.id, e.id
            FROM discount_transactions t
            JOIN discount_purchases p ON p.purchase_id = t.purchase_id
            JOIN discount_submission_evidence e ON e.transaction_id = t.id AND e.purchase_id = p.purchase_id
            JOIN discount_request_events r ON r.transaction_id = t.id AND r.purchase_id = p.purchase_id
                AND BINARY r.request_key = BINARY t.form_token
            WHERE t.id = :id AND p.purchase_id = :purchase_id AND t.entry_mode = :mode
                AND BINARY p.purchase_reference = BINARY :purchase AND BINARY t.reference_id = BINARY :submission
                AND r.request_source = 'team_d' AND r.request_status = 'processed'
            SQL, ['key'=>'discount-source:submission:' . $event->submissionId, 'source_type'=>$this->noticeScope->sourceEventType(),
                'id'=>$event->submissionId,
                'purchase_id'=>$event->purchaseId, 'mode'=>$event->entryMode,
                'purchase'=>$event->purchaseReference, 'submission'=>$event->receiptReference]);
        if ($row->rowCount() !== 1) {
            throw new RuntimeException('Committed notification event could not be prepared.');
        }

        discount_storage_query($pdo, <<<'SQL'
            INSERT IGNORE INTO discount_request_events (
                request_key, purchase_id, transaction_id, request_source,
                request_status, result_reference, processing_result, processed_at
            ) VALUES (
                :req_key, :purchase_id, :transaction_id, 'web',
                'processed', :result_ref, :proc_res, NOW()
            )
            SQL, [
                'req_key' => 'sub_event:' . $event->receiptReference,
                'purchase_id' => discount_id($event->purchaseId),
                'transaction_id' => discount_id($event->submissionId),
                'result_ref' => $event->receiptReference,
                'proc_res' => json_encode([
                    'purchase_reference' => $event->purchaseReference,
                    'submission_reference' => $event->receiptReference,
                    'entry_mode' => $event->entryMode,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
    }

    private static function requireTransaction(PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Discount evidence requires an active transaction.');
        }
    }
}

/** Uses the existing shared audit table and discount_correction_history under the purchase lock. */
final readonly class PdoDiscountReviewEvidence implements DiscountAdminWriteEvidence
{
    public function __construct(private PdoDiscountEvidence $evidence) {}

    public function reviewVersion(PDO $pdo, string $purchaseId): string
    {
        $version = discount_storage_query($pdo, <<<'SQL'
            SELECT COALESCE(MAX(id), 0) FROM audit_logs
            WHERE module = 'team_d_discount_review' AND record_id = :id
            SQL, ['id' => discount_id($purchaseId)])->fetchColumn();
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
                'bill' => $amounts['bill_amount'],
                'discount' => $amounts['discount_amount'],
                'status' => $entry['status'] === 'verified' ? 'pending' : $entry['status'],
                'id' => $entry['id'],
                'purchase' => $intent['purchase_id'],
                'role' => $entry['entry_mode'],
                'receipt' => $entry['reference_id'],
                'prior' => $entry['status'],
            ]);
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('Correction did not update the reviewed submission.');
        }
        discount_storage_query(
            $pdo,
            "UPDATE discount_submission_evidence SET evidence_status = 'corrected' WHERE transaction_id = :id",
            ['id' => discount_id($entry['id'])]
        );
    }

    public function appendAudit(PDO $pdo, array $event): void
    {
        if (!$pdo->inTransaction() || !in_array($event['action'], ['verify', 'reject', 'correct'], true)) {
            throw new RuntimeException('Audit must describe one transactional Admin decision.');
        }
        $written = discount_storage_query($pdo, <<<'SQL'
            INSERT INTO audit_logs (user_id, action, module, record_id, previous_values, new_values, request_method, created_at)
            VALUES (:actor, :action, 'team_d_discount_review', :id, :before, :after, 'POST', FROM_UNIXTIME(:at))
            SQL, [
                'actor' => discount_id($event['admin_account_id']),
                'action' => 'discount_' . $event['action'],
                'id' => discount_id($event['purchase_id']),
                'at' => discount_storage_uint($event['at']),
                'before' => json_encode($event['before'], JSON_THROW_ON_ERROR),
                'after' => json_encode([
                    'purchase' => $event['after'],
                    'target_receipts' => $event['target_receipts'],
                    'reason' => $event['reason'],
                    'original' => $event['original'],
                ], JSON_THROW_ON_ERROR),
            ]);
        if ($written->rowCount() !== 1) {
            throw new RuntimeException('Discount audit append was not confirmed.');
        }
        if ($event['action'] === 'correct') {
            $auditId = discount_id($pdo->lastInsertId());
            $original = $event['original'];
            $slot = $original['entry_mode'] === 'member' ? 'member_entry' : 'asp_entry';
            $correction = discount_storage_query($pdo, <<<'SQL'
                INSERT INTO discount_correction_history
                    (purchase_id, transaction_id, evidence_id, admin_user_id, previous_values, corrected_values,
                     correction_reason, previous_verification_status, updated_verification_status, audit_log_id, corrected_at)
                SELECT e.purchase_id, e.transaction_id, e.id, :actor, :before, :after, :reason,
                       :previous_status, :updated_status, :audit, FROM_UNIXTIME(:at)
                FROM discount_submission_evidence e WHERE e.transaction_id = :submission AND e.purchase_id = :purchase
                SQL, [
                    'actor'=>discount_id($event['admin_account_id']), 'submission'=>discount_id($original['id']),
                    'purchase'=>discount_id($event['purchase_id']), 'audit'=>$auditId, 'at'=>$event['at'],
                    'before'=>json_encode($event['before'][$slot], JSON_THROW_ON_ERROR),
                    'after'=>json_encode($event['after'][$slot], JSON_THROW_ON_ERROR),
                    'reason'=>$event['reason'], 'previous_status'=>$event['before'][$slot]['status'],
                    'updated_status'=>$event['after'][$slot]['status'],
                ]);
            if ($correction->rowCount() !== 1) {
                throw new RuntimeException('The shared correction history could not be recorded.');
            }
            if ($event['after'][$slot]['status'] === 'pending') {
                discount_storage_query($pdo, "UPDATE discount_submission_evidence SET evidence_status = 'corrected' WHERE transaction_id = :id",
                    ['id'=>discount_id($original['id'])]);
            }
        }
    }
}
