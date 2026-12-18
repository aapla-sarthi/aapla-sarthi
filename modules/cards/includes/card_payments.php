<?php
declare(strict_types=1);

require_once __DIR__ . '/paid_dates.php';
require_once __DIR__ . '/plans.php';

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

    $dbPlanKey = strtolower(trim((string) ($row['reg_plan_key'] ?? ($row['plan_key'] ?? ''))));
    if ($dbPlanKey !== '' && isset($plans[$dbPlanKey])) {
        return $plans[$dbPlanKey];
    }

    if (!$renew && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        $checkoutPlan = $_SESSION['cards_checkout_plan'] ?? null;
        if (
            is_array($checkoutPlan)
            && (int) ($checkoutPlan['registration_id'] ?? 0) === (int) ($row['registration_id'] ?? 0)
            && !empty($checkoutPlan['plan_key'])
            && isset($plans[(string) $checkoutPlan['plan_key']])
        ) {
            return $plans[(string) $checkoutPlan['plan_key']];
        }

        $sessionPlan = strtolower(trim((string) ($_SESSION['cards_selected_plan'] ?? '')));
        if ($sessionPlan !== '' && isset($plans[$sessionPlan])) {
            $candidate = $plans[$sessionPlan];
            if ($candidate['card_type'] === ($row['card_type'] ?? '')) {
                return $candidate;
            }
        }
    }

    $rowAmount = number_format((float) ($row['amount'] ?? 0), 2, '.', '');
    $rowCardType = strtolower(trim((string) ($row['card_type'] ?? 'health')));
    foreach ($plans as $plan) {
        if (
            $plan['card_type'] === $rowCardType
            && number_format((float) $plan['price'], 2, '.', '') === $rowAmount
        ) {
            return $plan;
        }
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

    $row = cards_query($db, "SELECT c.*, r.status AS reg_status, r.amount{$regPlanSelect},
            m.vendor_id, m.distributor_id, c.expiry_date<=DATE_ADD(CURDATE(), INTERVAL 30 DAY) AS due
        FROM member_cards c
        JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=c.member_id AND r.card_type=c.card_type
        JOIN members m ON m.id=c.member_id
        JOIN users u ON u.id=m.user_id
        WHERE c.id=? AND m.user_id=? AND u.status='active' AND m.status IN ('pending','approved','active')"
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

    if (!$allowed) {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }

    if (!$renew && number_format((float) $row['amount'], 2, '.', '') !== $expectedAmount) {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }

    $row['amount']          = $expectedAmount;
    $row['paise']           = (int) round((float) $plan['price'] * 100);
    $row['plan_key']        = (string) $plan['key'];
    $row['plan_name']       = (string) $plan['full_name'];
    $row['plan_categories'] = $plan['categories'];
    $row['validity_days']   = (int) $plan['validity_days'];

    return $row;
}

function cards_order(PDO $db, int $id, int $user, bool $renew, int $registration, callable $create): array
{
    $db->beginTransaction();
    try {
        // Serialize checkout attempts for this card and reuse unfinished orders.
        $card = cards_purchase($db, $id, $user, $renew, $registration, true);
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

function cards_register_paid(PDO $db, array $card, int $payment): void
{
    $registered = cards_query($db, "SELECT payment_date FROM payments
        WHERE id=? AND registration_id=? AND status='successful' AND verification_status='verified'",
        [$payment, $card['registration_id']])->fetchColumn();
    if (!$registered) {
        throw new DomainException('Verified registration time missing.');
    }

    $dates = paid_schedule($registered);
    $initialStatus = paid_state([
        'payment_date'    => $registered,
        'activation_date' => $dates['activation'],
        'expiry_date'     => $dates['expiry'],
    ]);

    $setCols = [
        'status=?',
        'payment_date=?',
        'registration_date=?',
        'activation_date=?',
        'expiry_date=?',
    ];
    $setParams = [$initialStatus, $registered, $registered, $dates['activation'], $dates['expiry']];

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

    require_once dirname(__DIR__, 3) . '/includes/commission/CommissionService.php';
    \AaplaSarthi\Commission\CommissionService::recordForMemberPayment($db, $payment);
}

function cards_extend(PDO $db, array $card): void
{
    $renewed = cards_query($db, 'SELECT NOW()')->fetchColumn();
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
function cards_settle(PDO $db, array $remote, string $order, string $transaction): array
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
        // Idempotency guard by transaction ID across all orders.
        $existingTx = cards_query($db, "SELECT id, registration_id, gateway_order_id, status, verification_status, gateway
            FROM payments WHERE gateway_transaction_id=? LIMIT 1 FOR UPDATE", [$transaction])->fetch(PDO::FETCH_ASSOC);

        if ($existingTx && $existingTx['status'] === 'successful' && $existingTx['verification_status'] === 'verified') {
            if ($existingTx['gateway_order_id'] !== $order) {
                throw new DomainException('Duplicate payment transaction.');
            }
            $existingCardId = (int) cards_query($db, 'SELECT id FROM member_cards WHERE registration_id=? LIMIT 1', [$existingTx['registration_id']])->fetchColumn();
            $db->commit();
            return [
                'status'          => 'already_processed',
                'payment_id'      => (int) $existingTx['id'],
                'card_id'         => $existingCardId,
                'registration_id' => (int) $existingTx['registration_id'],
                'renew'           => $existingTx['gateway'] === 'Razorpay-renewal',
            ];
        }

        $rows = cards_query($db, "SELECT p.*, c.id AS card_id, m.user_id FROM payments p
            JOIN member_cards c ON c.registration_id=p.registration_id AND c.member_id=p.member_id
            JOIN members m ON m.id=p.member_id
            WHERE p.gateway_order_id=? AND BINARY p.gateway_order_id=?
            AND p.gateway IN ('Razorpay','Razorpay-renewal') FOR UPDATE", [$order, $order])->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) !== 1) {
            throw new DomainException('Unknown or ambiguous order.');
        }

        $p = $rows[0];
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

        $renew = $p['gateway'] === 'Razorpay-renewal';
        $card = cards_purchase($db, (int) $p['card_id'], (int) $p['user_id'], $renew, (int) $p['registration_id'], true);

        if ($p['status'] !== 'pending' || $p['refund_status'] !== 'none' || $p['refunded_amount'] !== '0.00'
            || $p['amount'] !== $card['amount'] || ($remote['amount'] ?? null) !== $card['paise']) {
            throw new DomainException('Payment mismatch.');
        }

        cards_query($db, "UPDATE payments SET status='successful', verification_status='verified',
            payment_date=NOW(), verification_date=NOW(), gateway_transaction_id=?, payment_method=? WHERE id=?",
            [$transaction, $remote['method'] ?? null, $p['id']]);

        if ($renew) {
            cards_extend($db, $card);
        } else {
            cards_register_paid($db, $card, (int) $p['id']);
        }

        cards_query($db, "UPDATE member_registrations r JOIN member_cards c ON c.registration_id=r.id
            SET r.status='successful', r.registration_date=c.registration_date, r.activation_date=c.activation_date, r.expiry_date=c.expiry_date
            WHERE c.id=?", [$card['id']]);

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

/**
 * Safely record a refund webhook event without failing if optional refund tables/columns differ.
 */
function cards_record_refund(PDO $db, string $transaction, string $refundId, int $refundAmountPaise, string $refundStatus = 'completed'): void
{
    if ($transaction === '' || $refundId === '') {
        return;
    }

    try {
        $db->beginTransaction();
        $p = cards_query(
            $db,
            'SELECT id, amount, refunded_amount, status FROM payments WHERE gateway_transaction_id=? LIMIT 1 FOR UPDATE',
            [$transaction]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            $db->commit();
            return;
        }

        $refundInr = round($refundAmountPaise / 100, 2);
        $totalAmount = (float) $p['amount'];
        $newRefunded = min($totalAmount, max((float) $p['refunded_amount'], $refundInr));
        $isFull = $newRefunded >= $totalAmount && $totalAmount > 0;

        $paymentStatus = $refundStatus === 'completed'
            ? ($isFull ? 'refunded' : 'partially_refunded')
            : (string) $p['status'];
        $dbRefundStatus = in_array($refundStatus, ['pending', 'completed', 'failed'], true) ? $refundStatus : 'pending';

        cards_query(
            $db,
            'UPDATE payments SET status=?, refund_status=?, refunded_amount=? WHERE id=?',
            [$paymentStatus, $dbRefundStatus, number_format($newRefunded, 2, '.', ''), $p['id']]
        );

        try {
            $exists = cards_query(
                $db,
                'SELECT id FROM payment_refunds WHERE gateway_refund_id=? LIMIT 1',
                [$refundId]
            )->fetchColumn();

            if ($exists === false && $refundInr > 0) {
                cards_query(
                    $db,
                    'INSERT INTO payment_refunds (payment_id, gateway_refund_id, amount, status, processed_at)
                     VALUES (?, ?, ?, ?, NOW())',
                    [$p['id'], $refundId, number_format($refundInr, 2, '.', ''), $dbRefundStatus]
                );
            } elseif ($exists !== false) {
                cards_query(
                    $db,
                    'UPDATE payment_refunds SET status=?, processed_at=NOW() WHERE id=?',
                    [$dbRefundStatus, $exists]
                );
            }
        } catch (Throwable $e) {
            error_log('[Cards Refund] Optional payment_refunds write skipped: ' . $e->getMessage());
        }

        if ($refundStatus === 'completed' && $isFull) {
            require_once dirname(__DIR__, 3) . '/includes/commission/CommissionService.php';
            $cRows = cards_query(
                $db,
                "SELECT id FROM commission_ledger WHERE source_payment_id=? AND status IN ('pending','approved') AND paid_amount = 0",
                [$p['id']]
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($cRows as $cid) {
                \AaplaSarthi\Commission\CommissionService::cancelOrReverse(
                    $db,
                    (int) $cid,
                    'reversed',
                    null,
                    'Full gateway refund ' . $refundId
                );
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[Cards Refund] Refund recording error: ' . $e->getMessage());
    }
}
