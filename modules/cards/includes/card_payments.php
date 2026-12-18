<?php
declare(strict_types=1);

require_once __DIR__.'/paid_dates.php';
require_once __DIR__.'/card_hooks.php';
if (is_file(dirname(__DIR__, 2) . '/notifications/includes/notifications_lib.php')) {
    require_once dirname(__DIR__, 2) . '/notifications/includes/notifications_lib.php';
}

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

    // Identify cards transitioning to 'active' so linked members receive an activation notification once.
    $activating = [];
    if (function_exists('notifications_safe_notify')) {
        try {
            $activating = cards_query($db, "SELECT c.id, c.card_number, c.card_type, m.user_id, u.email, m.full_name
                FROM member_cards c
                JOIN members m ON m.id=c.member_id
                LEFT JOIN users u ON u.id=m.user_id
                JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id
                WHERE r.status='successful' AND r.amount>0 AND r.registration_type<>'health_awareness'
                AND c.card_type=r.card_type AND c.payment_date IS NOT NULL
                AND c.activation_date IS NOT NULL AND c.expiry_date IS NOT NULL
                AND c.status IN ('pending','inactive') AND ($state)='active'"
                . ($user === null ? '' : ' AND m.user_id=?'), $user === null ? [] : [$user])->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            $activating = [];
        }
    }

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

    foreach ($activating as $act) {
        $actUid = (int) ($act['user_id'] ?? 0);
        if ($actUid > 0 && function_exists('notifications_safe_notify')) {
            notifications_safe_notify(
                $db,
                $actUid,
                ucfirst((string) $act['card_type']) . ' Card Activated',
                'Your Aapla Suvidha ' . ucfirst((string) $act['card_type']) . ' Card (' . $act['card_number'] . ') is now active for partner discounts.',
                'card',
                'card_activated:' . (int) $act['id']
            );
        }
    }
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
    $fees = cards_resolve_configured_fees($db);
    $type = (string) $row['card_type'];
    $configuredFee = $renew ? (float) ($fees[$type . '_renewal'] ?? $fees[$type] ?? 0) : (float) ($fees[$type] ?? 0);
    $feeFormatted = number_format($configuredFee, 2, '.', '');
    $expectedAmount = $renew ? $feeFormatted : (string) $row['amount'];
    if (!$allowed || (!$renew && $row['amount'] !== $feeFormatted) || $configuredFee <= 0) {
        throw new DomainException('Payment unavailable. Check the current card status and fee.');
    }
    $row['amount'] = $expectedAmount;
    $row['paise'] = (int) round($configuredFee * 100);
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
    $registered = cards_query($db, "SELECT payment_date FROM payments
        WHERE id=? AND registration_id=? AND status='successful' AND verification_status='verified'",
        [$payment, $card['registration_id']])->fetchColumn();
    if (!$registered) {
        throw new DomainException('Verified registration time missing.');
    }
    $dates = paid_schedule($registered);
    cards_query($db, "UPDATE member_cards SET status='inactive', payment_date=?, registration_date=?,
        activation_date=?, expiry_date=? WHERE id=?",
        [$registered, $registered, $dates['activation'], $dates['expiry'], $card['id']]);
    foreach (['vendor', 'distributor'] as $role) {
        if ($card[$role . '_id'] === null) {
            continue;
        }
        $partnerId = (int) $card[$role . '_id'];
        $regId = (int) $card['registration_id'];

        // Prevent duplicate commission entries across payment callbacks or Admin/Team E calculation flows.
        $existingLedgerId = cards_query(
            $db,
            "SELECT id FROM commission_ledger
             WHERE recipient_type = ? AND (source_payment_id = ? OR source_registration_id = ?)
             LIMIT 1",
            [$role, $payment, $regId]
        )->fetchColumn();
        if ($existingLedgerId !== false) {
            continue;
        }

        // Resolve active rate from central commission configuration + commission_rules (Vendor 20% / Distributor 10%).
        if (function_exists('resolve_active_commission_rule')) {
            $rule = resolve_active_commission_rule($db, $role, 'member_registration');
            $ruleId = $rule['rule_id'];
            $percent = (float) $rule['commission_percent'];
            $calc = calculate_commission_amount_decimal($card['amount'], $percent);
            $credit = number_format($calc['commission_amount'], 2, '.', '');
        } else {
            $defaultPercent = $role === 'vendor' ? 20.00 : 10.00;
            $ruleRow = cards_query(
                $db,
                "SELECT id, commission_percent
                 FROM commission_rules
                 WHERE recipient_type = ? AND transaction_type = 'member_registration'
                   AND is_active = 1 AND effective_from <= CURDATE()
                   AND (effective_to IS NULL OR effective_to >= CURDATE())
                 ORDER BY effective_from DESC, id DESC
                 LIMIT 1",
                [$role]
            )->fetch(PDO::FETCH_ASSOC);

            $ruleId = $ruleRow ? (int) $ruleRow['id'] : null;
            $percent = $ruleRow ? (float) $ruleRow['commission_percent'] : $defaultPercent;
            $creditPaise = (int) round(($card['paise'] * $percent) / 100);
            $credit = number_format($creditPaise / 100, 2, '.', '');
        }

        cards_query($db, "INSERT INTO commission_ledger
            (recipient_type, vendor_id, distributor_id, source_type, source_registration_id,
             source_payment_id, commission_rule_id, commission_percent, commissionable_amount,
             commission_amount, pending_amount)
            VALUES (?, ?, ?, 'member_registration', ?, ?, ?, ?, ?, ?, ?)", [
                $role,
                $role === 'vendor' ? $partnerId : null,
                $role === 'distributor' ? $partnerId : null,
                $regId,
                $payment,
                $ruleId,
                number_format($percent, 2, '.', ''),
                $card['amount'],
                $credit,
                $credit,
            ]);
        $ledgerId = (int) $db->lastInsertId();

        if ($ledgerId > 0 && function_exists('notifications_safe_notify')) {
            $table = $role === 'vendor' ? 'vendors' : 'distributors';
            $partnerUid = (int) (cards_query($db, "SELECT user_id FROM {$table} WHERE id = ? LIMIT 1", [$partnerId])->fetchColumn() ?: 0);
            if ($partnerUid > 0) {
                notifications_safe_notify(
                    $db,
                    $partnerUid,
                    'Commission Recorded',
                    sprintf('Commission of Rs %s (%s%%) has been recorded for member registration payment #%d.', $credit, number_format($percent, 2), $payment),
                    'commission',
                    'commission_ledger:' . $ledgerId
                );
            }
        }
    }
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
            SET r.status='successful', r.registration_date=c.registration_date, r.activation_date=c.activation_date, r.expiry_date=c.expiry_date
            WHERE c.id=?", [$card['id']]);
        $db->commit();

        // Dispatch notifications & logged email strictly AFTER commit so SMTP failures never roll back a verified payment.
        try {
            $memberInfo = cards_query(
                $db,
                'SELECT m.user_id, m.full_name, COALESCE(u.email, m.email) AS email FROM members m LEFT JOIN users u ON u.id = m.user_id WHERE m.id = ? LIMIT 1',
                [$card['member_id']]
            )->fetch(PDO::FETCH_ASSOC);
            if ($memberInfo) {
                $mUid = !empty($memberInfo['user_id']) ? (int) $memberInfo['user_id'] : null;
                $mName = (string) ($memberInfo['full_name'] ?? 'Member');
                $mEmail = trim((string) ($memberInfo['email'] ?? ''));
                $tierTitle = ucfirst((string) $card['card_type']);
                $notifTitle = $renew ? "{$tierTitle} Card Renewed" : "Payment Verified – {$tierTitle} Card";
                $notifMsg = $renew
                    ? "Your {$tierTitle} Card ({$card['card_number']}) renewal payment of Rs {$card['amount']} is verified."
                    : "Your payment of Rs {$card['amount']} for {$tierTitle} Card ({$card['card_number']}) is verified. Card activates 30 days after payment.";
                if ($mUid && function_exists('notifications_safe_notify')) {
                    notifications_safe_notify($db, $mUid, $notifTitle, $notifMsg, 'payment', 'payment:' . (int) $p['id']);
                }
                if ($mEmail !== '' && function_exists('send_logged_email')) {
                    send_logged_email(
                        $db,
                        $mEmail,
                        $mName,
                        $notifTitle . ' - Aapla Sarthi',
                        "Hello {$mName},\n\n{$notifMsg}\nTransaction ID: {$transaction}\n\nWarm regards,\nAapla Sarthi Team",
                        $renew ? 'card_renewal_confirmed' : 'card_payment_confirmed',
                        $mUid
                    );
                }
            }
        } catch (Throwable $ignored) {
            error_log('[Cards Notification Hook] Non-fatal post-commit alert error: ' . $ignored->getMessage());
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
