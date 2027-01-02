<?php
declare(strict_types=1);

require_once __DIR__ . '/paid_dates.php';
require_once __DIR__ . '/plans.php';
require_once __DIR__ . '/receipts.php';

function cards_query(PDO $db, string $sql, array $values = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function cards_payment_db(): PDO
{
    $db = get_db_connection();
    cards_query($db, 'SET time_zone = ?', [date('P')]);
    return $db;
}

function cards_refresh_status(PDO $db, ?int $user = null): void
{
    $state = "CASE WHEN DATE(c.activation_date)>CURDATE() THEN 'inactive'
        WHEN c.expiry_date<CURDATE() THEN 'expired' ELSE 'active' END";
    cards_query($db, "UPDATE member_cards c
        JOIN members m ON m.id=c.member_id
        JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id
        SET c.status=$state
        WHERE r.status='successful' AND r.amount>0 AND r.registration_type<>'health_awareness'
        AND c.card_type=r.card_type AND c.payment_date IS NOT NULL
        AND c.activation_date IS NOT NULL AND c.expiry_date IS NOT NULL
        AND c.status IN ('pending','inactive','active','expired')
        AND c.status<>$state"
        . ($user === null ? '' : ' AND m.user_id=?'), $user === null ? [] : [$user]);
}

/**
 * Resolve the Aapla Suvidha plan for a card/registration row using DB plan_key (if present),
 * session checkout state, or matching card_type + amount.
 *
 * @return array<string, mixed>
 */
function cards_resolve_purchase_plan(PDO $db, array $row, bool $renew = false): array
{
    $plans = cards_get_plans($db);

    $dbPlanKey = strtolower(trim((string) ($row['reg_plan_key'] ?? $row['card_plan_key'] ?? $row['plan_key'] ?? '')));
    $planAliases = [
        'health_basic'    => 'basic_health',
        'health_standard' => 'standard_health',
        'health_silver'   => 'silver_health',
        'health_premium'  => 'premium_health',
        'gold_365'        => 'gold',
    ];
    if (isset($planAliases[$dbPlanKey])) {
        $dbPlanKey = $planAliases[$dbPlanKey];
    }
    if ($dbPlanKey !== '') {
        return $plans[$dbPlanKey] ?? throw new DomainException('Plan unavailable. Contact support.');
    }

    $cardNo = strtoupper(trim((string) ($row['card_number'] ?? '')));
    if (str_starts_with($cardNo, 'G-RSRT-') && isset($plans['resort_gold'])) {
        return $plans['resort_gold'];
    }
    if (str_starts_with($cardNo, 'G-BTYG-') && isset($plans['beauty_gold'])) {
        return $plans['beauty_gold'];
    }

    // Older schemas lack plan_key. Use the original registration audit, never
    // an unrelated plan selected in a later browser session.
    if (!$renew && !empty($row['registration_id'])) {
        $details = cards_query($db, "SELECT new_values FROM audit_logs WHERE module='member_registrations'
            AND action='member_card_registered' AND record_id=? ORDER BY id LIMIT 1",
            [(string)$row['registration_id']])->fetchColumn();
        $note = json_decode((string)$details,true)['details'] ?? '';
        if (preg_match('/^Plan: ([a-z0-9_]+),/', $note, $match)) {
            return $plans[$match[1]] ?? throw new DomainException('Plan unavailable. Contact support.');
        }
    }

    $rowAmount = number_format((float) ($row['amount'] ?? 0), 2, '.', '');
    $rowCardType = strtolower(trim((string) ($row['card_type'] ?? 'health')));
    $matches = [];
    foreach ($plans as $plan) {
        if (
            $plan['card_type'] === $rowCardType
            && number_format((float) $plan['price'], 2, '.', '') === $rowAmount
        ) {
            $matches[] = $plan;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (!$renew) {
        throw new DomainException('Plan or fee has changed. Contact support before paying.');
    }

    $fallbackKey = cards_resolve_plan_key($rowCardType, $db);
    return $plans[$fallbackKey];
}

function cards_purchase(PDO $db, int $card, int $user, bool $renew, int $registration, bool $lock = false): array
{
    $regPlanSelect = '';
    if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_registrations', 'plan_key')) {
        $regPlanSelect .= ', r.plan_key AS reg_plan_key';
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_cards', 'plan_key')) {
        $regPlanSelect .= ', c.plan_key AS card_plan_key';
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_registrations', 'registration_reference')) {
        $regPlanSelect .= ', r.registration_reference';
    }

    $row = cards_query($db, "SELECT c.*, r.status AS reg_status, r.amount{$regPlanSelect},
            r.vendor_id, r.distributor_id, c.expiry_date<=DATE_ADD(CURDATE(), INTERVAL 30 DAY) AS due
        FROM member_cards c
        JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=c.member_id AND r.card_type=c.card_type
        JOIN members m ON m.id=c.member_id
        JOIN users u ON u.id=m.user_id
        WHERE c.id=? AND m.user_id=? AND r.registration_type<>'health_awareness'
        AND c.card_type IN ('health','gold') AND r.amount>0 AND u.status='active' AND m.status IN ('pending','approved','active')"
        . ($lock ? ' FOR UPDATE' : ''), [$card, $user])->fetch(PDO::FETCH_ASSOC);

    if (!$row || (!$renew && (int) $row['registration_id'] !== $registration)) {
        throw new DomainException('Card unavailable.');
    }

    $allowed = $renew
        ? $row['reg_status'] === 'successful' && $row['payment_date'] && $row['due']
            && in_array($row['status'], ['active', 'expired'], true)
        : $row['reg_status'] === 'pending' && !$row['payment_date'] && $row['status'] === 'pending';

    $plan = cards_resolve_purchase_plan($db, $row, $renew);
    $expectedAmount = number_format((float) $plan['price'], 2, '.', '');

    if (!$allowed || $plan['card_type'] !== $row['card_type']) {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }

    if (!$renew && number_format((float) $row['amount'], 2, '.', '') !== $expectedAmount) {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }

    $row['amount']          = $expectedAmount;
    $row['paise']           = (int) str_replace('.', '', $expectedAmount);
    $row['plan_key']        = (string) $plan['key'];
    $row['plan_name']       = (string) $plan['full_name'];
    $row['plan_categories'] = $plan['categories'];
    $row['validity_days']   = (int) $plan['validity_days'];

    return $row;
}

function cards_order(PDO $db, int $id, int $user, bool $renew, int $registration, callable $create, ?array $review = null): array
{
    $db->beginTransaction();
    try {
        // Serialize checkout attempts for this card and reuse unfinished orders.
        $card = cards_purchase($db, $id, $user, $renew, $registration, true);
        if (!$renew && $review !== null) {
            // Recheck under the card lock after the network calls. A concurrent
            // checkout, failure or webhook invalidates the earlier decision.
            $latest = cards_query($db, "SELECT id,gateway_order_id,status,amount FROM payments
                WHERE registration_id=? AND NOT (gateway IN ('Cash-Vendor','vendor_cash')
                AND status='cancelled' AND verification_status='unverified' AND gateway_transaction_id IS NULL)
            ORDER BY id DESC LIMIT 1 FOR UPDATE", [$registration])->fetch(PDO::FETCH_ASSOC);
            $seen = $review['order'];
            if (($latest['id']??null)!==($seen['id']??null) || ($latest && (
                $latest['gateway_order_id']!==$seen['gateway_order_id'] || $latest['status']!==$seen['status']
                || $latest['amount']!==$card['amount']))) {
                throw new DomainException('Payment status changed. Check payment status again.');
            }
            if ($latest) {
                $db->commit();
                return [$card,$latest['gateway_order_id']];
            }
        }
        $gateway = $renew ? 'Razorpay-renewal' : 'Razorpay';
        $params = [$card['registration_id'], $card['member_id'], $gateway, $card['amount']];
        $order = cards_query($db, "SELECT gateway_order_id FROM payments
            WHERE registration_id=? AND member_id=? AND gateway=? AND amount=? AND status='pending'
            ORDER BY id DESC LIMIT 1 FOR UPDATE", $params)->fetchColumn();
        if ($order) {
            error_log('[Cards Checkout] Pending order reused');
        } else {
            error_log('[Cards Checkout] Order creation started');
            $data = $create(['amount' => $card['paise'], 'currency' => 'INR', 'receipt' => bin2hex(random_bytes(16))]);
            $order = $data['id'] ?? '';
            if (!is_string($order) || !preg_match('/^order_[a-zA-Z0-9]+$/D', $order) || ($data['amount'] ?? null) !== $card['paise']
                || ($data['currency'] ?? null) !== 'INR' || ($data['status'] ?? null) !== 'created') {
                throw new UnexpectedValueException('Unexpected order response.');
            }
            cards_query($db, 'INSERT INTO payments (registration_id,member_id,gateway,amount,gateway_order_id)
                VALUES (?,?,?,?,?)', [...$params, $order]);
        }
        $db->commit();
        return [$card, $order];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function cards_register_paid(PDO $db, array $card, int $payment, ?int $calculatedBy = null): void
{
    $registered = cards_query($db, "SELECT payment_date FROM payments
        WHERE id=? AND registration_id=? AND status='successful' AND verification_status='verified' FOR UPDATE",
        [$payment, $card['registration_id']])->fetchColumn();
    if (!$registered) {
        throw new DomainException('Verified registration time missing.');
    }

    cards_query($db, 'SELECT id FROM member_registrations WHERE id=? FOR UPDATE', [$card['registration_id']])->fetchColumn();

    $dates = paid_schedule($registered);

    $setCols = [
        "status='active'",
        'payment_date=?',
        'registration_date=?',
        'activation_date=?',
        'expiry_date=?',
    ];
    $setParams = [$registered, $registered, $dates['activation'], $dates['expiry']];

    if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_cards', 'issue_date')) {
        $setCols[] = 'issue_date=?';
        $setParams[] = substr($registered, 0, 10);
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_cards', 'activated_at')) {
        $setCols[] = 'activated_at=?';
        $setParams[] = $registered;
    }

    $setParams[] = $card['id'];
    cards_query($db, 'UPDATE member_cards SET ' . implode(', ', $setCols) . ' WHERE id=?', $setParams);

    // Approved policy (FUNC-02 Option B): when a Vendor is associated with the Member registration,
    // award commission strictly to the Vendor and 0% to any Distributor (including parent Distributor).
    $hasAssociatedVendor = $card['vendor_id'] !== null && (int) $card['vendor_id'] > 0;
    $hasCalculatedBy = function_exists('cards_table_has_column') && cards_table_has_column($db, 'commission_ledger', 'calculated_by');

    foreach (['vendor', 'distributor'] as $role) {
        if ($role === 'distributor' && $hasAssociatedVendor) {
            continue;
        }
        if ($card[$role . '_id'] === null || (int) $card[$role . '_id'] <= 0) {
            continue;
        }
        $recipientId = (int) $card[$role . '_id'];
        // Prevent double commission across payment-sourced and registration-sourced writers.
        if (cards_query($db, "SELECT l.id FROM commission_ledger l
            LEFT JOIN payments p ON p.id = l.source_payment_id
            WHERE l.recipient_type=? AND l.status<>'cancelled'
            AND (
                (l.source_type='member_registration' AND (l.source_payment_id=? OR l.source_registration_id=?))
                OR (l.source_payment_id IS NOT NULL AND l.source_payment_id<>? AND p.registration_id=?)
            ) LIMIT 1 FOR UPDATE",
            [$role, $payment, $card['registration_id'], $payment, $card['registration_id']])->fetchColumn()) {
            throw new DomainException('Existing registration commission requires reconciliation.');
        }
        // Reject colliding cancelled row on this exact payment key rather than treating cancelled as active or leaking SQL errors.
        $paymentCommissionKey = sprintf('%s:%d:payment:%d', $role, $recipientId, $payment);
        if (cards_query($db, "SELECT id FROM commission_ledger WHERE commission_key=? AND status='cancelled' LIMIT 1 FOR UPDATE", [$paymentCommissionKey])->fetchColumn()) {
            throw new DomainException('Cancelled commission entry for this payment requires reconciliation.');
        }
        $planKeyForComm = (string) ($card['plan_key'] ?? '');
        if (in_array($planKeyForComm, ['resort_gold', 'beauty_gold'], true)) {
            $rule = [
                'rule_id'            => null,
                'commission_percent' => $role === 'vendor' ? 10.00 : 20.00,
            ];
        } else {
            // The shared rule is a percentage (20.00 = 20%), effective on the payment date.
            $rule = resolve_active_commission_rule($db, $role, 'member_registration', $registered);
        }
        $percent = number_format($rule['commission_percent'], 2, '.', '');
        $basisPoints = (int) str_replace('.', '', $percent);
        // Round once, half up to the nearest paisa. Bind a decimal string to DECIMAL(12,2).
        $creditPaise = intdiv($card['paise'] * $basisPoints + 5000, 10000);
        $credit = sprintf('%d.%02d', intdiv($creditPaise, 100), $creditPaise % 100);
        $cols = 'recipient_type,vendor_id,distributor_id,source_type,source_payment_id,commission_rule_id,commission_percent,commissionable_amount,commission_amount,pending_amount';
        $placeholders = "?,?,?,'payment',?,?,?,?,?,?";
        $vals = [
            $role,
            $role === 'vendor' ? $card['vendor_id'] : null,
            $role === 'distributor' ? $card['distributor_id'] : null,
            $payment,
            $rule['rule_id'],
            $percent,
            $card['amount'],
            $credit,
            $credit,
        ];
        if ($hasCalculatedBy && $calculatedBy !== null && $calculatedBy > 0) {
            $cols .= ',calculated_by';
            $placeholders .= ',?';
            $vals[] = $calculatedBy;
        }
        cards_query($db, "INSERT INTO commission_ledger ($cols) VALUES ($placeholders)", $vals);
    }
}

function cards_extend(PDO $db, array $card, int $payment): void
{
    $renewed = cards_query($db, 'SELECT payment_date FROM payments WHERE id=?', [$payment])->fetchColumn();
    $expiry = paid_end(paid_next_start($card['expiry_date'], $renewed));
    cards_query($db, "UPDATE member_cards SET status='active', expiry_date=?,
        pdf_path=NULL, generated_at=NULL, generation_status='pending' WHERE id=?", [$expiry, $card['id']]);
    cards_query($db, "INSERT INTO card_renewals
        (card_id,registration_id,old_expiry_date,new_expiry_date,renewal_status,renewed_at)
        VALUES (?,?,?,?,'successful',?)",
        [$card['id'], $card['registration_id'], $card['expiry_date'], $expiry, $renewed]);
}

/**
 * Only pass a payment fetched directly from the gateway.
 * Returns settlement metadata including whether the payment was newly settled or already_processed.
 *
 * @return array{status: string, payment_id: int, card_id: int, registration_id: int, renew: bool}
 */
function cards_settle(PDO $db, array $remote, string $order, string $transaction, bool $reconciled = false): array
{
    if (($remote['id'] ?? null) !== $transaction || ($remote['order_id'] ?? null) !== $order
        || ($remote['currency'] ?? null) !== 'INR' || ($remote['status'] ?? null) !== 'captured'
        || ($remote['captured'] ?? false) !== true || ($remote['amount_refunded'] ?? null) !== 0
        || ($remote['refund_status'] ?? null) !== null || empty($remote['method'])
        || !is_string($remote['method']) || strlen($remote['method']) > 50) {
        throw new DomainException('Capture not confirmed.');
    }

    $db->beginTransaction();
    try {
        // Lock the order before checking the transaction. Concurrent deliveries of
        // the same capture then serialize without competing for a missing ID gap.
        $rows = cards_query($db, "SELECT p.*, c.id AS card_id, m.user_id FROM payments p
            JOIN member_cards c ON c.registration_id=p.registration_id AND c.member_id=p.member_id
            JOIN members m ON m.id=p.member_id
            WHERE p.gateway_order_id=? AND BINARY p.gateway_order_id=?
            AND p.gateway IN ('Razorpay','Razorpay-renewal') FOR UPDATE", [$order, $order])->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) !== 1) {
            throw new DomainException('Unknown or ambiguous order.');
        }

        $p = $rows[0];
        if (($remote['amount'] ?? null) !== (int) str_replace('.', '', $p['amount'])) {
            throw new DomainException('Payment mismatch.');
        }
        if ($p['status'] === 'successful' && $p['verification_status'] === 'verified' && $p['gateway_transaction_id'] === $transaction) {
            $db->commit();
            return [
                'status'          => 'already_processed',
                'payment_id'      => (int) $p['id'],
                'card_id'         => (int) $p['card_id'],
                'registration_id' => (int) $p['registration_id'],
                'renew'           => $p['gateway'] === 'Razorpay-renewal',
            ];
        }

        if (cards_query($db, 'SELECT id FROM payments WHERE gateway_transaction_id=? AND id<>?',
            [$transaction, $p['id']])->fetchColumn()) {
            throw new DomainException('Duplicate payment transaction.');
        }

        $renew = $p['gateway'] === 'Razorpay-renewal';
        $card = cards_purchase($db, (int) $p['card_id'], (int) $p['user_id'], $renew, (int) $p['registration_id'], true);

        // A failed attempt may be followed by a different captured payment on
        // the same order. Explicit cancellations require a gateway reconciliation.
        $retry = !$renew && ($p['status']==='failed' || ($reconciled && $p['status']==='cancelled'));
        if ((!$retry && $p['status'] !== 'pending') || $p['refund_status'] !== 'none' || $p['refunded_amount'] !== '0.00'
            || $p['amount'] !== $card['amount'] || ($remote['amount'] ?? null) !== $card['paise']) {
            throw new DomainException('Payment mismatch.');
        }

        if ($retry) {
            cards_query($db, "INSERT INTO audit_logs(module,action,record_id,previous_values)
                VALUES('cards','payment_attempt_reconciled',?,?)", [(string)$p['id'],json_encode([
                    'status'=>$p['status'],'transaction'=>$p['gateway_transaction_id']
                ],JSON_THROW_ON_ERROR)]);
        }
        cards_query($db, "UPDATE payments SET status='successful', verification_status='verified',
            payment_date=NOW(), verification_date=NOW(), gateway_transaction_id=?, payment_method=? WHERE id=?",
            [$transaction, $remote['method'] ?? null, $p['id']]);

        if ($renew) {
            cards_extend($db, $card, (int)$p['id']);
        } else {
            cards_register_paid($db, $card, (int) $p['id']);
        }

        cards_query($db, "UPDATE member_registrations r JOIN member_cards c ON c.registration_id=r.id
            SET r.status='successful', r.registration_date=c.registration_date, r.activation_date=c.activation_date, r.expiry_date=c.expiry_date
            WHERE c.id=?", [$card['id']]);

        cards_issue_receipt($db, (int)$p['id'], $card, $renew);
        $db->commit();

        return [
            'status'          => 'settled',
            'payment_id'      => (int) $p['id'],
            'card_id'         => (int) $card['id'],
            'registration_id' => (int) $p['registration_id'],
            'renew'           => $renew,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Mark a pending payment as failed without overwriting an already-successful payment.
 */
function cards_mark_payment_failed(PDO $db, string $order, string $transaction = ''): void
{
    if ($order === '') {
        return;
    }

    try {
        if ($transaction !== '') {
            cards_query(
                $db,
                "UPDATE payments
                 SET status='failed', verification_status='failed', gateway_transaction_id=COALESCE(gateway_transaction_id, ?)
                 WHERE gateway_order_id=? AND status='pending'",
                [$transaction, $order]
            );
        } else {
            cards_query(
                $db,
                "UPDATE payments
                 SET status='failed', verification_status='failed'
                 WHERE gateway_order_id=? AND status='pending'",
                [$order]
            );
        }
    } catch (Throwable $e) {
        error_log('[Cards Payment] Failed status update error: ' . $e->getMessage());
    }
}

/** Record signed gateway events, never initiate a refund or alter commission history. */
function cards_record_refund(PDO $db, string $transaction, string $refundId, int $refundAmountPaise, string $refundStatus = 'completed'): void
{
    if ($transaction === '' || $refundId === '' || $refundAmountPaise <= 0
        || !in_array($refundStatus, ['pending', 'completed', 'failed'], true)) {
        throw new DomainException('Invalid refund event.');
    }

    $db->beginTransaction();
    try {
        // Serialize all refunds of the same payment, including distinct partial refunds.
        $payment = cards_query($db, "SELECT id, registration_id, gateway, amount, refunded_amount FROM payments
            WHERE gateway_transaction_id=? AND gateway IN ('Razorpay','Razorpay-renewal')
            AND verification_status='verified' AND status IN ('successful','partially_refunded','refunded')
            FOR UPDATE", [$transaction])->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            throw new DomainException('Verified card payment unavailable.');
        }
        $amount = sprintf('%d.%02d', intdiv($refundAmountPaise, 100), $refundAmountPaise % 100);
        $existing = cards_query($db, 'SELECT id,payment_id,amount,status FROM payment_refunds
            WHERE gateway_refund_id=? FOR UPDATE', [$refundId])->fetch(PDO::FETCH_ASSOC);
        if ($existing && ($existing['payment_id'] !== $payment['id'] || $existing['amount'] !== $amount)) {
            throw new DomainException('Conflicting refund event.');
        }
        if ($existing && ($existing['status'] === $refundStatus || $refundStatus === 'pending')) {
            $db->commit();
            return;
        }
        if ($existing && $existing['status'] !== 'pending') {
            throw new DomainException('Conflicting final refund status.');
        }

        $sum = "SELECT COALESCE(SUM(amount),0) FROM payment_refunds WHERE payment_id=? AND status='completed'";
        $prior = cards_query($db, $sum, [$payment['id']])->fetchColumn();
        if ($prior !== $payment['refunded_amount']) {
            throw new DomainException('Existing refund history requires reconciliation.');
        }
        if (!$existing) {
            cards_query($db, "INSERT INTO payment_refunds (payment_id,gateway_refund_id,amount,status,processed_at)
                VALUES (?,?,?,?,IF(?='pending',NULL,NOW()))",
                [$payment['id'],$refundId,$amount,$refundStatus,$refundStatus]);
        } else {
            cards_query($db, 'UPDATE payment_refunds SET status=?, processed_at=NOW() WHERE id=?',
                [$refundStatus,$existing['id']]);
        }

        // Match Admin reconciliation exactly. SUM over DECIMAL stays in rupees.
        $total = cards_query($db, $sum, [$payment['id']])->fetchColumn();
        $totalPaise = (int) str_replace('.', '', $total);
        $paidPaise = (int) str_replace('.', '', $payment['amount']);
        if ($totalPaise > $paidPaise || $refundAmountPaise > $paidPaise) {
            throw new DomainException('Refund exceeds captured amount.');
        }
        $status = $totalPaise === 0 ? 'successful' : ($totalPaise === $paidPaise ? 'refunded' : 'partially_refunded');
        $pending = cards_query($db, "SELECT 1 FROM payment_refunds WHERE payment_id=? AND status='pending' LIMIT 1",
            [$payment['id']])->fetchColumn();
        $summary = $pending ? 'pending' : ($totalPaise > 0 ? 'completed' : 'failed');
        cards_query($db, 'UPDATE payments SET status=?,refund_status=?,refunded_amount=? WHERE id=?',
            [$status,$summary,$total,$payment['id']]);
        if ($status === 'refunded' && $summary === 'completed') {
            $hasNewerNonRefunded = cards_query(
                $db,
                "SELECT 1 FROM payments
                 WHERE registration_id=? AND id>? AND verification_status='verified'
                   AND status IN ('successful','partially_refunded')
                 LIMIT 1",
                [$payment['registration_id'], $payment['id']]
            )->fetchColumn();

            if ($payment['gateway'] === 'Razorpay' || !$hasNewerNonRefunded) {
                cards_query(
                    $db,
                    "UPDATE member_cards SET status='cancelled'
                     WHERE registration_id=? AND status IN ('pending','inactive','active')",
                    [$payment['registration_id']]
                );
                if ($payment['gateway'] === 'Razorpay') {
                    cards_query(
                        $db,
                        "UPDATE member_registrations SET status='refunded'
                         WHERE id=? AND status='successful'",
                        [$payment['registration_id']]
                    );
                }
            }

            cards_query(
                $db,
                "UPDATE commission_ledger SET status='cancelled', payment_status='cancelled'
                 WHERE source_payment_id=? AND status IN ('pending','approved') AND paid_amount=0",
                [$payment['id']]
            );
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
