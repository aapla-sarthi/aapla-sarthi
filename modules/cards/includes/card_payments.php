<?php
declare(strict_types=1);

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
    cards_query($db, "UPDATE member_cards c
        JOIN members m ON m.id=c.member_id
        JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id
        SET c.status=IF(c.expiry_date<CURDATE(),'expired','active')
        WHERE r.status='successful' AND c.payment_date IS NOT NULL AND c.expiry_date IS NOT NULL
        AND ((c.status IN ('pending','inactive') AND c.activation_date<=NOW())
          OR (c.status='active' AND c.expiry_date<CURDATE()))"
        . ($user === null ? '' : ' AND m.user_id=?'), $user === null ? [] : [$user]);
}

function cards_purchase(PDO $db, int $card, int $user, bool $renew, int $registration, bool $lock = false): array
{
    $row = cards_query($db, "SELECT c.*, r.status AS reg_status, r.amount,
            m.vendor_id, m.distributor_id, c.expiry_date<=DATE_ADD(CURDATE(), INTERVAL 30 DAY) AS due
        FROM member_cards c
        JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=c.member_id AND r.card_type=c.card_type
        JOIN members m ON m.id=c.member_id
        JOIN users u ON u.id=m.user_id
        WHERE c.id=? AND m.user_id=? AND u.status='active' AND m.status IN ('pending','approved','active')"
        . ($lock ? ' FOR UPDATE' : ''), [$card, $user])->fetch(PDO::FETCH_ASSOC);
    if (!$row || (!$renew && (int)$row['registration_id'] !== $registration)) {
        throw new DomainException('Card unavailable.');
    }
    $allowed = $renew
        ? $row['reg_status'] === 'successful' && $row['payment_date'] && $row['due']
            && in_array($row['status'], ['active','expired'], true)
        : $row['reg_status'] === 'pending' && !$row['payment_date'] && $row['status'] === 'pending';
    $fee = ['health'=>120, 'gold'=>200][$row['card_type']];
    if (!$allowed || $row['amount'] !== $fee . '.00') {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }
    $row['paise'] = $fee * 100;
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
            $data = $create(['amount'=>$card['paise'], 'currency'=>'INR', 'receipt'=>bin2hex(random_bytes(16))]);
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
    cards_query($db, "UPDATE member_cards SET status='inactive', payment_date=(SELECT payment_date FROM payments WHERE id=?),
        activation_date=DATE_ADD(payment_date, INTERVAL 30 DAY),
        expiry_date=DATE_ADD(activation_date, INTERVAL 1 YEAR)
        WHERE id=?", [$payment, $card['id']]);
    foreach (['vendor'=>20, 'distributor'=>10] as $role=>$percent) {
        if ($card[$role.'_id'] === null) {
            continue;
        }
        $credit = intdiv($card['paise'] * $percent, 10000);
        cards_query($db, "INSERT INTO commission_ledger
            (recipient_type,vendor_id,distributor_id,source_type,source_payment_id,
             commission_percent,commissionable_amount,commission_amount,pending_amount)
            VALUES (?,?,?,'payment',?,?,?,?,?)", [
                $role, $role === 'vendor' ? $card['vendor_id'] : null,
                $role === 'distributor' ? $card['distributor_id'] : null,
                $payment, $percent, $card['amount'], $credit, $credit
            ]);
    }
}

function cards_extend(PDO $db, array $card): void
{
    cards_query($db, "UPDATE member_cards SET status='active',
        expiry_date=DATE_ADD(GREATEST(expiry_date,CURDATE()), INTERVAL 1 YEAR),
        pdf_path=NULL, generated_at=NULL, generation_status='pending' WHERE id=?", [$card['id']]);
    cards_query($db, "INSERT INTO card_renewals
        (card_id,registration_id,old_expiry_date,new_expiry_date,renewal_status,renewed_at)
        SELECT id,registration_id,?,expiry_date,'successful',NOW() FROM member_cards WHERE id=?",
        [$card['expiry_date'], $card['id']]);
}

// Only pass a payment fetched directly from the gateway.
function cards_settle(PDO $db, array $remote, string $order, string $transaction): void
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
        $rows = cards_query($db, "SELECT p.*, c.id AS card_id, m.user_id FROM payments p
            JOIN member_cards c ON c.registration_id=p.registration_id AND c.member_id=p.member_id
            JOIN members m ON m.id=p.member_id
            WHERE p.gateway_order_id=? AND BINARY p.gateway_order_id=?
            AND p.gateway IN ('Razorpay','Razorpay-renewal') FOR UPDATE", [$order,$order])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new DomainException('Unknown or ambiguous order.');
        }
        $p = $rows[0];
        if ($p['status'] === 'successful' && $p['verification_status'] === 'verified' && $p['gateway_transaction_id'] === $transaction) {
            $db->commit();
            return;
        }
        $renew = $p['gateway'] === 'Razorpay-renewal';
        $card = cards_purchase($db, (int)$p['card_id'], (int)$p['user_id'], $renew, (int)$p['registration_id'], true);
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
            cards_register_paid($db, $card, (int)$p['id']);
        }
        cards_query($db, "UPDATE member_registrations r JOIN member_cards c ON c.registration_id=r.id
            SET r.status='successful', r.activation_date=c.activation_date, r.expiry_date=c.expiry_date
            WHERE c.id=?", [$card['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
