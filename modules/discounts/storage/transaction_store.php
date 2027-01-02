<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../workflow/submission.php';
require_once __DIR__ . '/purchase_rows.php';
require_once __DIR__ . '/../workflow/notification_contracts.php';

/** Team G's approved storage for evidence absent from the shared schema. Use only the supplied PDO. */
interface DiscountStorageEvidence
{
    /** Return the immutable acknowledgement, or null for confirmed absence. */
    public function readReceipt(PDO $pdo, string $formToken): ?DiscountReceipt;

    /** Return a confirmed clearance or hold. Throw when there is no authoritative result. */
    public function reconciliationRequired(PDO $pdo, string $purchaseId): bool;

    /** Persist the receipt, validated context and approved audit/event records in this transaction. */
    public function persistSubmission(
        PDO $pdo,
        string $submissionId,
        string $formToken,
        DiscountReceipt $receipt,
        array $context,
    ): void;

    /** Read the exact saved context, including explicit null fields. */
    public function readContext(PDO $pdo, string $submissionId): array;
}

interface DiscountPurchaseEvidenceInitializer
{
    /** Record explicit initial state only for a purchase created in this transaction. */
    public function initialisePurchase(PDO $pdo, string $purchaseId): void;
}

/** The purchase has no recorded reconciliation decision. Infrastructure errors use a different exception. */
final class DiscountReconciliationUnrecorded extends RuntimeException {}

/** @internal Converted to a workflow retry only after rollback. */
final class DiscountWriteConflict extends RuntimeException
{
    public function __construct(public readonly bool $isReferenceCollision, PDOException $cause)
    {
        parent::__construct('Concurrent discount write.', 0, $cause);
    }
}

final class PdoDiscountTransactionStore implements DiscountTransactionStore
{
    private bool $active = false;
    private bool $usable = true;
    private ?string $lockName = null;
    private ?string $formToken = null;
    private ?array $purchase = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly DiscountStorageEvidence $evidence,
        private readonly ?DiscountSubmissionEvents $submissionEvents = null,
    ) {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) {
            throw new InvalidArgumentException('Discount storage requires a nonpersistent MySQL PDO in exception mode.');
        }
    }

    public function atomic(callable $operation): array
    {
        if (!$this->usable || $this->active || $this->pdo->inTransaction()) {
            throw new RuntimeException('Cannot start a discount transaction on this connection.');
        }
        // A repeated receipt read sees the latest commit. The next transaction alone uses this level.
        discount_storage_query($this->pdo, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if (!$this->pdo->beginTransaction()) {
            throw new RuntimeException('Could not start the discount transaction.');
        }
        $this->active = true;
        $committing = false;
        try {
            $result = $operation();
            if (!is_array($result) || !$this->pdo->inTransaction()) {
                throw new RuntimeException('Discount transaction did not complete its work.');
            }
            $committing = true;
            if (!$this->pdo->commit()) {
                throw new RuntimeException('Discount commit acknowledgement failed.');
            }
            return $result;
        } catch (Throwable $error) {
            try {
                $rolledBack = $this->pdo->inTransaction()
                    ? $this->pdo->rollBack()
                    : $error instanceof PDOException && self::mysqlCode($error) === 1213;
            } catch (Throwable $rollbackError) {
                $this->usable = false;
                throw new DiscountOutcomeUnknown('Discount rollback could not be confirmed.', 0, $rollbackError);
            }
            if ($committing || !$rolledBack) {
                $this->usable = false;
                throw new DiscountOutcomeUnknown('Discount transaction outcome is unavailable.', 0, $error);
            }
            if ($error instanceof DiscountWriteConflict) {
                throw $error->isReferenceCollision
                    ? new ReferenceCollision('Generated discount reference already exists.', 0, $error)
                    : new SubmissionRace('Discount token or submission slot was claimed.', 0, $error);
            }
            if ($error instanceof PDOException && in_array(self::mysqlCode($error), [1205, 1213], true)) {
                throw new SubmissionRace('Concurrent discount transaction.', 0, $error);
            }
            if ($error instanceof SubmissionRejected) {
                throw $error;
            }
            throw new DiscountRolledBack('Discount transaction rolled back.', 0, $error);
        } finally {
            $this->active = false;
            $this->purchase = null;
            $this->releaseToken();
        }
    }

    public function transactionPdo(): PDO
    {
        if (!$this->active || !$this->pdo->inTransaction()) {
            throw new RuntimeException('An active discount transaction is required.');
        }
        return $this->pdo;
    }

    public function lockReceipt(string $formToken): ?DiscountReceipt
    {
        $pdo = $this->transactionPdo();
        if (preg_match('/\A[0-9a-f]{64}\z/', $formToken) !== 1) {
            throw new InvalidArgumentException('Invalid discount form token.');
        }
        if ($this->formToken === null) {
            // A named lock serialises even the first use of a token, before any purchase or slot is locked.
            $this->lockName = hash('sha256', 'aapla-sarthi:discount:' . $formToken);
            $acquired = discount_storage_query($pdo, 'SELECT GET_LOCK(:lock_name, 5)', [
                'lock_name' => $this->lockName,
            ])->fetchColumn();
            if (in_array($acquired, [0, '0'], true)) {
                $this->lockName = null;
            }
            if (!in_array($acquired, [1, '1'], true)) {
                throw new RuntimeException('Could not lock the discount form token.');
            }
            $this->formToken = $formToken;
        } elseif ($this->formToken !== $formToken) {
            throw new RuntimeException('Each discount transaction uses one form token.');
        }
        $stored = discount_storage_query($pdo, 'SELECT form_token FROM discount_transactions WHERE form_token = :token', [
            'token' => $formToken,
        ])->fetchColumn();
        $receipt = $this->evidence->readReceipt($pdo, $formToken);
        if ($stored === false && $receipt === null) {
            return null;
        }
        if ($stored !== $formToken || $receipt === null || preg_match('/\A[0-9a-f]{64}\z/', $receipt->requestDigest) !== 1) {
            throw new RuntimeException('Stored discount receipt is unavailable.');
        }
        return $receipt;
    }

    public function createPurchase(string $reference, string $memberId, string $aspId, string $cardId): string
    {
        $pdo = $this->requireToken();
        if ($this->purchase !== null) {
            throw new RuntimeException('A discount purchase is already locked for this transaction.');
        }
        $params = [
            'reference' => discount_storage_reference($reference),
            'member_id' => discount_id($memberId),
            'asp_id' => discount_id($aspId),
            'card_id' => discount_id($cardId),
        ];
        try {
            $created = discount_storage_query($pdo, <<<'SQL'
                INSERT INTO discount_purchases (purchase_reference, member_id, asp_id, card_id)
                SELECT :reference, :member_id, :asp_id, c.id
                FROM member_cards c
                WHERE c.id = CAST(:card_id AS UNSIGNED)
                  AND c.member_id = CAST(:selected_member_id AS UNSIGNED)
                SQL, $params + ['selected_member_id'=>$params['member_id']]);
            if ($created->rowCount() !== 1) {
                throw new RuntimeException('The selected membership card could not be bound to the purchase.');
            }
        } catch (PDOException $error) {
            if (self::mysqlCode($error) === 1062
                && discount_storage_query($pdo, 'SELECT 1 FROM discount_purchases WHERE purchase_reference = :reference', [
                    'reference' => $reference,
                ])->fetchColumn() !== false) {
                throw new DiscountWriteConflict(true, $error);
            }
            throw $error;
        }
        $id = discount_id($pdo->lastInsertId());
        if ($this->evidence instanceof DiscountPurchaseEvidenceInitializer) {
            $this->evidence->initialisePurchase($pdo, $id);
        }
        $this->purchase = [
            'purchase_id' => $id,
            'purchase_reference' => $reference,
            'member_id' => $params['member_id'],
            'asp_id' => $params['asp_id'],
            'card_id' => $params['card_id'],
            'offer_id' => null,
            'reconciliation_required' => false,
            'member_entry' => null,
            'asp_entry' => null,
        ];
        return $id;
    }

    public function lockPurchase(string $reference): ?array
    {
        $pdo = $this->requireToken();
        $this->requirePurchaseScope($reference);
        // Lock the parent first. Cooperating Admin and reminder writes must use the same order.
        if (!discount_lock_purchase_parent($pdo, $reference)) {
            return null;
        }
        $purchase = discount_purchase_rows($pdo, $reference, true);
        if ($purchase === null) {
            throw new RuntimeException('The locked discount purchase could not be read.');
        }
        $purchase['reconciliation_required'] = $this->evidence->reconciliationRequired($pdo, $purchase['purchase_id']);
        return $this->purchase = $purchase;
    }

    public function saveSubmission(array $entry, array $context, DiscountReceipt $receipt): array|false
    {
        $pdo = $this->requireToken();
        $purchase = $this->purchase;
        $mode = $entry['entry_mode'] ?? '';
        if ($purchase === null || $purchase['reconciliation_required'] !== false
            || !is_string($mode) || !discount_entry_belongs($purchase, $entry, $mode)
            || ($entry['form_token'] ?? null) !== $this->formToken || ($entry['status'] ?? null) !== 'pending'
            || $purchase['purchase_reference'] !== $receipt->purchaseReference
            || ($entry['reference_id'] ?? null) !== $receipt->submissionReference
            || preg_match('/\A[0-9a-f]{64}\z/', $receipt->requestDigest) !== 1
            || !array_key_exists('invoice_number', $entry)) {
            throw new RuntimeException('Invalid discount submission for the locked purchase.');
        }
        $slot = $mode === 'member' ? 'member_entry' : 'asp_entry';
        if ($purchase[$slot] !== null) {
            throw new SubmissionRejected('DUPLICATE_SUBMISSION');
        }
        $expected = [
            'purchase_id' => $purchase['purchase_id'],
            'reference_id' => discount_storage_reference($receipt->submissionReference),
            'invoice_number' => $entry['invoice_number'],
            'entry_mode' => $mode,
            'entered_by' => discount_id($entry['entered_by'] ?? null),
            'member_id' => $mode === 'member' ? $purchase['member_id'] : null,
            'asp_id' => $mode === 'ASP' ? $purchase['asp_id'] : null,
            'status' => 'pending',
        ] + discount_canonical_amounts($entry);
        $id = $this->insertSubmission($pdo, $expected + ['form_token' => $this->formToken]);
        $columns = DISCOUNT_ENTRY_COLUMNS;
        $row = discount_storage_query($pdo, <<<SQL
            SELECT dt.purchase_id, dt.form_token, {$columns}
            FROM discount_transactions dt WHERE dt.id = CAST(:id AS UNSIGNED)
            SQL, ['id' => $id])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['form_token'] !== $this->formToken) {
            throw new RuntimeException('The saved discount submission could not be read.');
        }
        $actual = discount_storage_entry($row);
        foreach ($expected as $field => $value) {
            if ($actual[$field] !== $value) {
                throw new RuntimeException('Stored discount values differ from the validated submission.');
            }
        }
        $this->evidence->persistSubmission($pdo, $id, $this->formToken, $receipt, $context);
        $this->submissionEvents?->capture($pdo, new DiscountSubmissionEvent(
            $purchase['purchase_id'], $id, $receipt->purchaseReference, $receipt->submissionReference, $mode,
        ));
        $storedReceipt = $this->evidence->readReceipt($pdo, $this->formToken);
        $storedContext = $this->evidence->readContext($pdo, $id);
        if ($storedReceipt === null || $storedReceipt->requestDigest !== $receipt->requestDigest
            || $storedReceipt->purchaseReference !== $receipt->purchaseReference
            || $storedReceipt->submissionReference !== $receipt->submissionReference) {
            throw new RuntimeException('Stored discount acknowledgement differs from the original.');
        }
        foreach ($context as $field => $value) {
            if (!array_key_exists($field, $storedContext) || $storedContext[$field] !== $value) {
                throw new RuntimeException('Stored discount context differs from the validated context.');
            }
        }
        $this->purchase[$slot] = $actual;
        return discount_canonical_amounts($actual) + array_intersect_key($storedContext, $context);
    }

    private function insertSubmission(PDO $pdo, array $values): string
    {
        try {
            discount_storage_query($pdo, <<<'SQL'
                INSERT INTO discount_transactions (
                    purchase_id, reference_id, form_token, invoice_number, entry_mode, entered_by, member_id, asp_id,
                    bill_amount, discount_amount, payable_amount, discount_percent, status
                ) VALUES (
                    :purchase_id, :reference_id, :form_token, :invoice_number, :entry_mode, :entered_by, :member_id, :asp_id,
                    :bill_amount, :discount_amount, :payable_amount, :discount_percent, :status
                )
                SQL, $values);
        } catch (PDOException $error) {
            if (self::mysqlCode($error) !== 1062) {
                throw $error;
            }
            // Inspect the actual unique keys. MySQL and MariaDB format duplicate messages differently.
            $conflict = discount_storage_query($pdo, <<<'SQL'
                SELECT (
                    EXISTS (SELECT 1 FROM discount_transactions WHERE form_token = :form_token)
                    OR EXISTS (
                        SELECT 1 FROM discount_transactions
                        WHERE purchase_id = CAST(:purchase_id AS UNSIGNED) AND entry_mode = :entry_mode
                    )
                ) AS competing,
                EXISTS (SELECT 1 FROM discount_transactions WHERE reference_id = :reference_id) AS reference_collision
                SQL, array_intersect_key($values, array_flip([
                    'form_token', 'purchase_id', 'entry_mode', 'reference_id',
                ])))->fetch(PDO::FETCH_ASSOC);
            if ($conflict !== false && (int) $conflict['competing'] === 1) {
                throw new DiscountWriteConflict(false, $error);
            }
            if ($conflict !== false && (int) $conflict['reference_collision'] === 1) {
                throw new DiscountWriteConflict(true, $error);
            }
            throw $error;
        }
        return discount_id($pdo->lastInsertId());
    }

    private function requireToken(): PDO
    {
        $pdo = $this->transactionPdo();
        if ($this->formToken === null) {
            throw new RuntimeException('Lock the discount form token before the purchase.');
        }
        return $pdo;
    }

    private function requirePurchaseScope(string $reference): void
    {
        if ($this->purchase !== null && $this->purchase['purchase_reference'] !== $reference) {
            throw new RuntimeException('Each discount transaction operates on one purchase.');
        }
    }

    private function releaseToken(): void
    {
        $name = $this->lockName;
        $this->lockName = $this->formToken = null;
        if ($name === null) {
            return;
        }
        try {
            if ($this->pdo->inTransaction()) {
                throw new RuntimeException('Discount transaction is still open.');
            }
            $released = discount_storage_query($this->pdo, 'SELECT RELEASE_LOCK(:lock_name)', [
                'lock_name' => $name,
            ])->fetchColumn();
            if (!in_array($released, [1, '1'], true)) {
                throw new RuntimeException('Discount lock release was not confirmed.');
            }
        } catch (Throwable $error) {
            $this->usable = false;
            throw new RuntimeException('Discount connection could not be released safely.', 0, $error);
        }
    }

    private static function mysqlCode(PDOException $error): int
    {
        return (int) ($error->errorInfo[1] ?? 0);
    }
}
