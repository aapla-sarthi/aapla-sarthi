<?php
/**
 * Central Commission Service (Shared across Cards, Vendors, Distributors, and Admin).
 *
 * Enforces:
 * 1. Only verified successful non-renewal, non-free payments earn commission.
 * 2. Authoritative rates come from commission_rules (Vendor = 20%, Distributor = 10% fallback).
 * 3. Non-stacking rule: Vendor-referred member registrations credit the Vendor (20%);
 *    direct Distributor-referred registrations (no Vendor) credit the Distributor (10%).
 * 4. Idempotent ledger creation via commission_key + DB transaction.
 * 5. Cancellations & reversals always set pending_amount = 0.00 cleanly.
 */
declare(strict_types=1);

namespace AaplaSarthi\Commission;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/CommissionCalculator.php';

final class CommissionService
{
    public const DEFAULT_VENDOR_RATE = '20.00';
    public const DEFAULT_DISTRIBUTOR_RATE = '10.00';

    /**
     * Fetch the active commission rule matching recipient, transaction type, and effective timestamp.
     *
     * @return array{id: int|null, percent: string}
     */
    public static function resolveActiveRule(PDO $pdo, string $recipientType, string $transactionType, ?string $asOfDate = null): array
    {
        $asOf = $asOfDate ?? date('Y-m-d H:i:s');
        try {
            $stmt = $pdo->prepare(
                "SELECT id, commission_percent
                   FROM commission_rules
                  WHERE recipient_type = ?
                    AND transaction_type = ?
                    AND is_active = 1
                    AND effective_from <= ?
                    AND (effective_to IS NULL OR effective_to >= ?)
                  ORDER BY effective_from DESC, id DESC
                  LIMIT 1"
            );
            $stmt->execute([$recipientType, $transactionType, $asOf, $asOf]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'id'      => (int) $row['id'],
                    'percent' => number_format((float) $row['commission_percent'], 2, '.', ''),
                ];
            }
        } catch (Throwable $e) {
            error_log('[CommissionService::resolveActiveRule] ' . $e->getMessage());
        }

        return [
            'id'      => null,
            'percent' => $recipientType === 'vendor' ? self::DEFAULT_VENDOR_RATE : self::DEFAULT_DISTRIBUTOR_RATE,
        ];
    }

    /**
     * Record eligible commission for a verified member registration payment.
     *
     * @return array{created: bool, reason: string, ledger_id?: int, recipient_type?: string, amount?: string, rate?: string}
     */
    public static function recordForMemberPayment(PDO $pdo, int $paymentId, ?int $actorUserId = null): array
    {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pStmt = $pdo->prepare(
                "SELECT p.*, mr.member_id AS reg_member_id,
                        COALESCE(mr.vendor_id, m.vendor_id) AS vendor_id,
                        COALESCE(mr.distributor_id, m.distributor_id) AS distributor_id,
                        mr.registration_type, mr.amount AS reg_amount
                   FROM payments p
                   INNER JOIN member_registrations mr ON mr.id = p.registration_id
                   INNER JOIN members m ON m.id = mr.member_id
                  WHERE p.id = ?
                  FOR UPDATE"
            );
            $pStmt->execute([$paymentId]);
            $row = $pStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException('Payment record not found.');
            }

            if (
                strtolower((string) ($row['status'] ?? '')) !== 'successful'
                || strtolower((string) ($row['verification_status'] ?? '')) !== 'verified'
                || strtolower((string) ($row['refund_status'] ?? 'none')) === 'completed'
            ) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Payment is not verified and successful.'];
            }

            if ((float) $row['amount'] <= 0) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Free registration does not generate commission.'];
            }

            if ((string) ($row['gateway'] ?? '') === 'Razorpay-renewal') {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Renewal payments do not generate commission.'];
            }
            if ((string) ($row['refund_status'] ?? 'none') !== 'none' || (float) ($row['refunded_amount'] ?? 0) > 0) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Refunded payments do not generate commission.'];
            }
            $regType = strtolower((string) ($row['registration_type'] ?? 'self'));
            if ($regType === 'health_awareness') {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Free health awareness registration is not commissionable.'];
            }

            $vendorId = !empty($row['vendor_id']) ? (int) $row['vendor_id'] : null;
            $distributorId = !empty($row['distributor_id']) ? (int) $row['distributor_id'] : null;

            // Non-stacking rule: Vendor attribution takes precedence for member registrations
            $recipientType = null;
            if ($vendorId !== null && $vendorId > 0) {
                $recipientType = 'vendor';
                $distributorId = null;
            } elseif ($distributorId !== null && $distributorId > 0) {
                $recipientType = 'distributor';
            }

            if ($recipientType === null) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'No eligible vendor or distributor referral linked.'];
            }

            $calcDate = (string) ($row['verified_at'] ?? $row['created_at'] ?? date('Y-m-d H:i:s'));
            $rule = self::resolveActiveRule($pdo, $recipientType, 'member_registration', $calcDate);
            $calc = CommissionCalculator::calculate((string) $row['amount'], $rule['percent']);

            $recipientId = $recipientType === 'vendor' ? (int) $vendorId : (int) $distributorId;
            $regId = (int) $row['registration_id'];
            $commKey = "{$recipientType}:{$recipientId}:payment:" . ($regId > 0 ? $regId : $paymentId);

            $dupStmt = $pdo->prepare(
                "SELECT id FROM commission_ledger
                  WHERE commission_key = ?
                     OR source_payment_id = ?
                     OR (source_registration_id = ? AND source_type IN ('payment', 'member_registration'))
                  LIMIT 1"
            );
            $dupStmt->execute([$commKey, $paymentId, $regId]);
            $existingId = $dupStmt->fetchColumn();
            if ($existingId) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return ['created' => false, 'reason' => 'Commission already recorded.', 'ledger_id' => (int) $existingId];
            }

            $ins = $pdo->prepare(
                "INSERT INTO commission_ledger
                    (recipient_type, distributor_id, vendor_id, source_type, source_registration_id,
                     source_payment_id, commission_rule_id, commission_key, commission_percent,
                     commissionable_amount, commission_amount, status, payment_status,
                     calculation_date, paid_amount, pending_amount, calculated_by)
                 VALUES (?, ?, ?, 'payment', ?, ?, ?, ?, ?, ?, ?, 'pending', 'pending', ?, '0.00', ?, ?)"
            );
            $ins->execute([
                $recipientType,
                $recipientType === 'distributor' ? $distributorId : null,
                $recipientType === 'vendor' ? $vendorId : null,
                (int) $row['registration_id'],
                $paymentId,
                $rule['id'],
                $commKey,
                $calc['rate_percent'],
                CommissionCalculator::paiseToRupees($calc['base_paise']),
                $calc['commission_rupees'],
                $calcDate,
                $calc['commission_rupees'],
                $actorUserId,
            ]);
            $ledgerId = (int) $pdo->lastInsertId();

            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'created'        => true,
                'reason'         => 'Commission recorded.',
                'ledger_id'      => $ledgerId,
                'recipient_type' => $recipientType,
                'amount'         => $calc['commission_rupees'],
                'rate'           => $calc['rate_percent'],
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Cancel or reverse a commission entry safely, setting pending_amount = 0.00.
     */
    public static function cancelOrReverse(PDO $pdo, int $ledgerId, string $targetStatus, ?int $adminUserId, string $reason): void
    {
        if (!in_array($targetStatus, ['cancelled', 'reversed'], true)) {
            throw new RuntimeException('Invalid cancellation status.');
        }
        $stmt = $pdo->prepare(
            "UPDATE commission_ledger
                SET status = ?, payment_status = 'cancelled', pending_amount = 0.00
              WHERE id = ?"
        );
        $stmt->execute([$targetStatus, $ledgerId]);

        if ($adminUserId !== null) {
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, new_values, request_method)
                 VALUES (?, ?, 'commission_ledger', ?, ?, 'POST')"
            )->execute([
                $adminUserId,
                'commission_' . $targetStatus,
                $ledgerId,
                json_encode(['status' => $targetStatus, 'reason' => $reason], JSON_UNESCAPED_UNICODE),
            ]);
        }
    }
}
