<?php
/**
 * Aapla Sarthi - Team F (Member 1)
 * Vendor Commission Calculation Engine & Lifecycle Management
 *
 * Responsibilities:
 * - Calculate 20% (or active DB rule) vendor commission strictly on verified,
 *   successful member registrations.
 * - Enforce idempotency using commission_key + DB transaction locking.
 * - Manage the 6-state commission lifecycle mapped safely to schema.sql ENUMs.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
prevent_direct_file_access(__FILE__);

if (!defined('VENDOR_DEFAULT_COMMISSION_PERCENT')) {
    define('VENDOR_DEFAULT_COMMISSION_PERCENT', 20.00);
}

/**
 * Valid logical commission lifecycle states (Requirements Section 21).
 */
if (!defined('COMMISSION_LOGICAL_STATUSES')) {
    define('COMMISSION_LOGICAL_STATUSES', [
        'pending',
        'approved',
        'payable',
        'paid',
        'reversed',
        'cancelled',
    ]);
}

/**
 * Fetch the active Admin-configured vendor commission rule for member registrations.
 * Falls back to 20.00% if no active rule is seeded in commission_rules yet.
 *
 * @return array{rule_id: ?int, commission_percent: float}
 */
function get_active_vendor_commission_rule(PDO $pdo, ?string $asOfDate = null): array
{
    $date = $asOfDate ?? date('Y-m-d');

    $sql = "
        SELECT id, commission_percent
        FROM commission_rules
        WHERE recipient_type = 'vendor'
          AND transaction_type = 'member_registration'
          AND is_active = 1
          AND effective_from <= :as_of_date_start
          AND (effective_to IS NULL OR effective_to >= :as_of_date_end)
        ORDER BY effective_from DESC, id DESC
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':as_of_date_start' => $date,
        ':as_of_date_end'   => $date,
    ]);
    $rule = $stmt->fetch();

    if ($rule) {
        return [
            'rule_id'            => (int) $rule['id'],
            'commission_percent' => round((float) $rule['commission_percent'], 2),
        ];
    }

    return [
        'rule_id'            => null,
        'commission_percent' => VENDOR_DEFAULT_COMMISSION_PERCENT,
    ];
}

/**
 * Pure calculation helper for vendor commission.
 *
 * @return array{commissionable_amount: float, commission_percent: float, commission_amount: float}
 */
function calculate_vendor_commission_amount(float $commissionableAmount, float $commissionPercent): array
{
    if ($commissionableAmount < 0) {
        throw new InvalidArgumentException('Commissionable amount cannot be negative.');
    }
    if ($commissionPercent < 0 || $commissionPercent > 100) {
        throw new InvalidArgumentException('Commission percentage must be between 0 and 100.');
    }

    $base = round($commissionableAmount, 2);
    $rate = round($commissionPercent, 2);
    $commission = round(($base * $rate) / 100, 2);

    return [
        'commissionable_amount' => $base,
        'commission_percent'    => $rate,
        'commission_amount'     => $commission,
    ];
}

/**
 * Create (idempotently) a vendor commission ledger entry for a verified, successful
 * member registration.
 *
 * Rules enforced:
 * 1. Registration must belong to a valid vendor (vendor_id IS NOT NULL) and be 'successful'.
 * 2. Payment must be 'successful' and server-side 'verified'.
 * 3. Idempotent: if a ledger row already exists for this vendor + registration,
 *    returns the existing record without inserting a duplicate.
 *
 * @return array{success: bool, created: bool, commission_id: ?int, message: string, data?: array<string, mixed>}
 */
function record_vendor_registration_commission(
    PDO $pdo,
    int $registrationId,
    ?int $calculatedByUserId = null
): array {
    $startedTx = false;
    $commissionKey = null;

    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        // 1. Lock & fetch the registration + verified payment
        $regSql = "
            SELECT
                mr.id AS registration_id,
                mr.vendor_id,
                mr.status AS registration_status,
                mr.amount AS registration_amount,
                mr.registration_date,
                p.id AS payment_id,
                p.amount AS payment_amount,
                p.refunded_amount,
                p.status AS payment_status,
                p.verification_status
            FROM member_registrations mr
            INNER JOIN payments p ON p.registration_id = mr.id
            WHERE mr.id = :registration_id
              AND p.status = 'successful'
              AND p.verification_status = 'verified'
            ORDER BY p.id DESC
            LIMIT 1
            FOR UPDATE
        ";

        $regStmt = $pdo->prepare($regSql);
        $regStmt->execute([':registration_id' => $registrationId]);
        $row = $regStmt->fetch();

        if (!$row) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return [
                'success'       => false,
                'created'       => false,
                'commission_id' => null,
                'message'       => 'No verified successful payment found for this registration.',
            ];
        }

        if ($row['vendor_id'] === null) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return [
                'success'       => false,
                'created'       => false,
                'commission_id' => null,
                'message'       => 'Self-registration has no associated vendor; no vendor commission applicable.',
            ];
        }

        if ($row['registration_status'] !== 'successful') {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return [
                'success'       => false,
                'created'       => false,
                'commission_id' => null,
                'message'       => 'Registration status must be successful before accruing commission.',
            ];
        }

        $vendorId = (int) $row['vendor_id'];
        $paymentId = (int) $row['payment_id'];

        // 2. Idempotency check (matches trg_commission_ledger_before_insert key format)
        $commissionKey = sprintf('vendor:%d:member_registration:%d', $vendorId, $registrationId);

        $dupStmt = $pdo->prepare("
            SELECT id, commission_amount, status, payment_status
            FROM commission_ledger
            WHERE commission_key = :commission_key
               OR source_payment_id = :payment_id
               OR (source_registration_id = :reg_id AND source_type IN ('payment', 'member_registration'))
            LIMIT 1
        ");
        $dupStmt->execute([
            ':commission_key' => $commissionKey,
            ':payment_id'     => (int) $row['payment_id'],
            ':reg_id'         => $registrationId,
        ]);
        $existing = $dupStmt->fetch();

        if ($existing) {
            if ($startedTx) {
                $pdo->commit();
            }
            return [
                'success'       => true,
                'created'       => false,
                'commission_id' => (int) $existing['id'],
                'message'       => 'Commission already recorded for this registration (idempotent).',
                'data'          => $existing,
            ];
        }

        // 3. Determine commissionable base (verified net amount) & active rule
        $netAmount = max(0.00, (float) $row['payment_amount'] - (float) $row['refunded_amount']);
        if ($netAmount <= 0.0) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return [
                'success'       => false,
                'created'       => false,
                'commission_id' => null,
                'message'       => 'Net verified amount is zero (fully refunded); no commission accrues.',
            ];
        }
        $regDate = substr((string) $row['registration_date'], 0, 10);
        $rule = get_active_vendor_commission_rule($pdo, $regDate);
        $calc = calculate_vendor_commission_amount($netAmount, $rule['commission_percent']);

        // 4. Insert into commission_ledger (trigger populates pending_amount & commission_key)
        $insertSql = "
            INSERT INTO commission_ledger (
                recipient_type,
                distributor_id,
                vendor_id,
                source_type,
                source_registration_id,
                source_payment_id,
                source_discount_id,
                commission_rule_id,
                commission_percent,
                commissionable_amount,
                commission_amount,
                status,
                payment_status,
                paid_amount,
                pending_amount,
                calculated_by
            ) VALUES (
                'vendor',
                NULL,
                :vendor_id,
                'member_registration',
                :source_registration_id,
                :source_payment_id,
                NULL,
                :commission_rule_id,
                :commission_percent,
                :commissionable_amount,
                :commission_amount,
                'pending',
                'pending',
                0.00,
                :pending_amount,
                :calculated_by
            )
        ";

        $insertStmt = $pdo->prepare($insertSql);
        $insertStmt->execute([
            ':vendor_id'              => $vendorId,
            ':source_registration_id' => $registrationId,
            ':source_payment_id'      => $paymentId,
            ':commission_rule_id'     => $rule['rule_id'],
            ':commission_percent'     => $calc['commission_percent'],
            ':commissionable_amount'  => $calc['commissionable_amount'],
            ':commission_amount'      => $calc['commission_amount'],
            ':pending_amount'         => $calc['commission_amount'],
            ':calculated_by'          => $calculatedByUserId ?? current_user_id(),
        ]);

        $commissionId = (int) $pdo->lastInsertId();

        log_audit(
            $pdo,
            'vendor_commission_created',
            'commission_ledger',
            $commissionId,
            sprintf('vendor_id=%d registration_id=%d amount=%.2f', $vendorId, $registrationId, $calc['commission_amount'])
        );

        if ($startedTx) {
            $pdo->commit();
        }

        return [
            'success'       => true,
            'created'       => true,
            'commission_id' => $commissionId,
            'message'       => 'Vendor commission recorded successfully.',
            'data'          => $calc,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // A concurrent request may have inserted the same commission_key first
        // (unique-key violation, SQLSTATE 23000): treat as idempotent success.
        if ($e instanceof PDOException && (string) $e->getCode() === '23000' && $commissionKey !== null) {
            try {
                $again = $pdo->prepare('SELECT id, commission_amount, status, payment_status FROM commission_ledger WHERE commission_key = :k LIMIT 1');
                $again->execute([':k' => $commissionKey]);
                $dup = $again->fetch();
                if ($dup) {
                    return [
                        'success'       => true,
                        'created'       => false,
                        'commission_id' => (int) $dup['id'],
                        'message'       => 'Commission already recorded for this registration (idempotent).',
                        'data'          => $dup,
                    ];
                }
            } catch (Throwable $inner) {
                error_log('[Team F Commission] duplicate lookup failed: ' . $inner->getMessage());
            }
        }

        error_log('[Team F Commission] record_vendor_registration_commission failed: ' . $e->getMessage());
        return [
            'success'       => false,
            'created'       => false,
            'commission_id' => null,
            'message'       => 'Unable to record commission due to an internal error.',
        ];
    }
}

/**
 * Transition a vendor commission entry across the 6-state lifecycle:
 * Pending -> Approved -> Payable -> Paid
 * Any non-final state -> Cancelled; Paid/Approved -> Reversed (for refunds).
 *
 * Maps logical states to schema.sql ENUMs without altering table definitions.
 *
 * @return array{success: bool, message: string}
 */
function update_vendor_commission_status(
    PDO $pdo,
    int $commissionId,
    string $targetLogicalStatus,
    ?float $payoutAmount = null,
    ?string $paymentReference = null,
    ?string $notes = null
): array {
    $target = strtolower(trim($targetLogicalStatus));
    if (!in_array($target, COMMISSION_LOGICAL_STATUSES, true)) {
        return ['success' => false, 'message' => 'Invalid target commission status.'];
    }

    $startedTx = false;

    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $stmt = $pdo->prepare("
            SELECT id, vendor_id, commission_amount, paid_amount, pending_amount, status, payment_status
            FROM commission_ledger
            WHERE id = :id AND recipient_type = 'vendor'
            FOR UPDATE
        ");
        $stmt->execute([':id' => $commissionId]);
        $row = $stmt->fetch();

        if (!$row) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'message' => 'Vendor commission record not found.'];
        }

        $currentStatus = (string) $row['status'];
        $commissionAmount = (float) $row['commission_amount'];
        $currentPaid = (float) $row['paid_amount'];

        // Allowed state transitions
        $allowedTransitions = [
            'pending'   => ['approved', 'payable', 'cancelled'],
            'approved'  => ['payable', 'paid', 'reversed', 'cancelled'],
            'paid'      => ['reversed'],
            'cancelled' => [],
        ];

        if (!in_array($target, $allowedTransitions[$currentStatus] ?? [], true)) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return [
                'success' => false,
                'message' => sprintf("Transition from '%s' to '%s' is not allowed.", $currentStatus, $target),
            ];
        }

        // A commission with money already paid out can only be reversed, never silently cancelled.
        if ($target === 'cancelled' && $currentPaid > 0) {
            if ($startedTx) {
                $pdo->rollBack();
            }
            return ['success' => false, 'message' => 'A commission with payouts already made cannot be cancelled; reverse it instead.'];
        }

        // Map logical status -> schema ENUMs
        $newStatus = $currentStatus;
        $newPaymentStatus = (string) $row['payment_status'];
        $newPaidAmount = $currentPaid;

        switch ($target) {
            case 'approved':
            case 'payable':
                $newStatus = 'approved';
                $newPaymentStatus = $currentPaid > 0 ? 'partially_paid' : 'pending';
                break;

            case 'paid':
                $payNow = $payoutAmount !== null ? round($payoutAmount, 2) : round($commissionAmount - $currentPaid, 2);
                if ($payNow <= 0) {
                    throw new InvalidArgumentException('Payout amount must be greater than zero.');
                }
                $newPaidAmount = round($currentPaid + $payNow, 2);
                if ($newPaidAmount > $commissionAmount) {
                    throw new InvalidArgumentException('Total paid amount cannot exceed commission amount.');
                }

                $isFullyPaid = abs($commissionAmount - $newPaidAmount) < 0.01;
                $newStatus = $isFullyPaid ? 'paid' : 'approved';
                $newPaymentStatus = $isFullyPaid ? 'paid' : 'partially_paid';

                // Record payout in commission_payouts
                $payoutStmt = $pdo->prepare("
                    INSERT INTO commission_payouts (
                        commission_id, payout_amount, payout_status, payout_reference, payout_date, processed_by, notes
                    ) VALUES (
                        :commission_id, :payout_amount, 'paid', :payout_reference, NOW(), :processed_by, :notes
                    )
                ");
                $payoutStmt->execute([
                    ':commission_id'    => $commissionId,
                    ':payout_amount'    => $payNow,
                    ':payout_reference' => $paymentReference,
                    ':processed_by'     => current_user_id(),
                    ':notes'            => $notes,
                ]);
                break;

            case 'reversed':
            case 'cancelled':
                $newStatus = 'cancelled';
                $newPaymentStatus = 'cancelled';
                break;
        }

        $updStmt = $pdo->prepare("
            UPDATE commission_ledger
            SET status = :status,
                payment_status = :payment_status,
                paid_amount = :paid_amount,
                payment_reference = COALESCE(:payment_reference, payment_reference)
            WHERE id = :id
        ");
        $updStmt->execute([
            ':status'            => $newStatus,
            ':payment_status'    => $newPaymentStatus,
            ':paid_amount'       => $newPaidAmount,
            ':payment_reference' => $paymentReference,
            ':id'                => $commissionId,
        ]);

        log_audit(
            $pdo,
            'vendor_commission_' . $target,
            'commission_ledger',
            $commissionId,
            $notes ?? sprintf('status=%s payment_status=%s paid=%.2f', $newStatus, $newPaymentStatus, $newPaidAmount)
        );

        if ($startedTx) {
            $pdo->commit();
        }

        return ['success' => true, 'message' => sprintf('Commission updated to %s.', $target)];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Team F Commission] update_vendor_commission_status failed: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update commission status.'];
    }
}