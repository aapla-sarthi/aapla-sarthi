<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use RuntimeException;

require_once __DIR__ . '/../workflow/admin_actions.php';

/** Shared, approved storage operations whose local tables or policy are still pending. Never commit inside them. */
interface DiscountAdminWriteEvidence
{
    /** Must change on every appendAudit. A known initial version is permitted for an untouched purchase. */
    public function reviewVersion(PDO $pdo, string $purchaseId): string;

    public function preserveOriginal(PDO $pdo, array $entry): array;

    /** Save only the selected submission's effective amounts. Preserve its original receipt and identity. */
    public function applyCorrection(PDO $pdo, array $intent, array $purchase, int $at): void;

    public function appendAudit(PDO $pdo, array $event): void;
}

final readonly class PdoDiscountAdminActionStore implements DiscountAdminActionStore
{
    private PdoDiscountTransactionStore $transaction;

    public function __construct(
        PDO $pdo,
        private DiscountStorageEvidence $storageEvidence,
        private DiscountAdminWriteEvidence $reviewEvidence,
    ) {
        $this->transaction = new PdoDiscountTransactionStore($pdo, $storageEvidence);
    }

    public function atomic(callable $operation): array
    {
        return $this->transaction->atomic($operation);
    }

    public function lockPurchase(string $reference): ?array
    {
        return discount_lock_purchase_parent($this->transaction->transactionPdo(), $reference)
            ? $this->readLocked($reference) : null;
    }

    public function reviewVersion(string $purchaseId): string
    {
        return $this->reviewEvidence->reviewVersion($this->transaction->transactionPdo(), $purchaseId);
    }

    public function preserveOriginal(array $entry): array
    {
        return $this->reviewEvidence->preserveOriginal($this->transaction->transactionPdo(), $entry);
    }

    public function apply(array $intent, array $purchase, int $at): array
    {
        $pdo = $this->transaction->transactionPdo();
        if ($intent['action'] === 'correct') {
            $this->reviewEvidence->applyCorrection($pdo, $intent, $purchase, $at);
        } else {
            $verify = $intent['action'] === 'verify';
            foreach ([$purchase['member_entry'], $purchase['asp_entry']] as $entry) {
                if ($entry === null || !in_array($entry['reference_id'], $intent['target_receipts'], true)) {
                    continue;
                }
                discount_storage_query($pdo, <<<'SQL'
                    UPDATE discount_transactions
                    SET status = :status, verified_by = CAST(:verifier AS UNSIGNED), verified_at = FROM_UNIXTIME(:verified)
                    WHERE id = CAST(:id AS UNSIGNED) AND purchase_id = CAST(:purchase AS UNSIGNED)
                      AND entry_mode = :role AND reference_id = :receipt AND status = :prior
                    SQL, [
                        'status'=>$intent['target_status'], 'verifier'=>$verify ? $intent['admin_account_id'] : null,
                        'verified'=>$verify ? $at : null, 'id'=>$entry['id'], 'purchase'=>$intent['purchase_id'],
                        'role'=>$entry['entry_mode'], 'receipt'=>$entry['reference_id'], 'prior'=>$entry['status'],
                    ]);
            }
        }
        return $this->readLocked($intent['purchase_reference']);
    }

    public function appendAudit(array $event): void
    {
        $this->reviewEvidence->appendAudit($this->transaction->transactionPdo(), $event);
    }

    private function readLocked(string $reference): array
    {
        $pdo = $this->transaction->transactionPdo();
        $purchase = discount_purchase_rows($pdo, $reference, true);
        if ($purchase === null) {
            throw new RuntimeException('Locked Admin review purchase could not be read.');
        }
        // Individual review does not require a recorded hold decision. Paired verification still does.
        $purchase['reconciliation_required'] = discount_reconciliation_for_review($pdo, $this->storageEvidence, $purchase['purchase_id']);
        return $purchase;
    }
}

function approved_discount_admin_write_evidence(string $action = 'verify'): ?DiscountAdminWriteEvidence
{
function approved_discount_admin_write_evidence(string $action = 'verify'): ?DiscountAdminWriteEvidence
{
    if (defined('DISCOUNT_SPRINT_TESTS') || defined('DISCOUNT_CLI_TESTS') || \PDO::getAvailableDrivers() === []) {
        return null;
    }

    require_once __DIR__ . '/../workflow/activation.php';
    require_once __DIR__ . '/pdo_evidence.php';

    if (!in_array($action, ['verify', 'reject', 'correct'], true)) {
        return null;
    }

    return discount_activation_ready($action === 'correct' ? 'correction' : $action)
        ? new PdoDiscountReviewEvidence(new PdoDiscountEvidence()) : null;
}
}
