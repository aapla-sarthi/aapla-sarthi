<?php
require_once __DIR__ . '/card_plans_lib.php';
/**
 * Payment management helpers (central payments, payment_refunds,
 * member_registrations, members tables). Payments are written by the
 * Health/Gold Card module after server-side gateway verification; the admin
 * views, reconciles and reports them but never marks a payment paid by hand.
 */

const PAYMENT_STATUSES = ['pending', 'successful', 'failed', 'cancelled', 'refunded', 'partially_refunded'];
const VERIFICATION_STATUSES = ['unverified', 'verified', 'failed'];
const REFUND_STATUSES = ['none', 'requested', 'pending', 'completed', 'failed'];

// Joins used by every payment query (alias p = payments, r = registration, m = member).
const PAYMENT_FROM = 'FROM payments p
    LEFT JOIN member_registrations r ON r.id = p.registration_id
    LEFT JOIN members m ON m.id = COALESCE(p.member_id, r.member_id)';

// Money that counts as revenue: verified payments that went through (refunds subtracted separately).
const PAYMENT_COUNTED_SQL = "p.verification_status = 'verified' AND p.status IN ('successful', 'partially_refunded', 'refunded')";

/**
 * Reconciliation checks: key => [title, explanation, WHERE condition].
 * Each lists payments (or registrations) that need the admin's attention.
 */
function reconciliation_checks(): array
{
    return [
        'paid_unverified' => [
            'Marked paid but not verified with the gateway',
            'A payment must never count as paid until the server verifies it with the gateway.',
            "p.status IN ('successful', 'partially_refunded', 'refunded') AND p.verification_status <> 'verified'",
        ],
        'missing_transaction' => [
            'Paid without a gateway transaction ID',
            'Every successful payment needs the gateway transaction ID for tracing.',
            "p.status = 'successful' AND (p.gateway_transaction_id IS NULL OR p.gateway_transaction_id = '')",
        ],
        'paid_registration_not_done' => [
            'Paid and verified, but the registration is not marked successful',
            'The member paid; their registration and card may not have been completed.',
            PAYMENT_COUNTED_SQL . " AND p.status = 'successful' AND (r.id IS NULL OR r.status <> 'successful')",
        ],
        'amount_mismatch' => [
            'Paid amount differs from the registration amount',
            'The amount charged does not match the amount on the registration.',
            "p.status = 'successful' AND r.id IS NOT NULL AND p.amount <> r.amount",
        ],
        'duplicate_payment' => [
            'More than one successful payment for the same registration',
            'Possible duplicate charge; check with the gateway and refund if needed.',
            "p.status = 'successful' AND (SELECT COUNT(*) FROM payments p2 WHERE p2.registration_id = p.registration_id AND p2.status = 'successful') > 1",
        ],
        'refund_mismatch' => [
            'Refunded amount does not match completed refunds',
            'payments.refunded_amount should equal the completed refunds recorded for it.',
            "p.refunded_amount <> COALESCE((SELECT SUM(pr.amount) FROM payment_refunds pr WHERE pr.payment_id = p.id AND pr.status = 'completed'), 0)",
        ],
        'stuck_pending' => [
            'Pending for more than 24 hours',
            'The gateway status should be checked again for these.',
            "p.status = 'pending' AND p.created_at < (NOW() - INTERVAL 24 HOUR)",
        ],
    ];
}

/** Registrations marked successful without any verified, successful payment. */
const REGISTRATION_WITHOUT_PAYMENT_SQL = "SELECT r.id, r.card_type, r.amount, r.registration_date, m.member_code, m.full_name
    FROM member_registrations r LEFT JOIN members m ON m.id = r.member_id
    WHERE r.status = 'successful' AND r.amount > 0
      AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.registration_id = r.id
                      AND p.status IN ('successful', 'partially_refunded') AND p.verification_status = 'verified')
    ORDER BY r.registration_date DESC LIMIT 50";

function rupees($amount): string
{
    return '₹' . number_format((float) $amount, 2);
}

/** Builds WHERE + params from the list filters (GET). */
function payment_filters(): array
{
    $where = [];
    $params = [];
    foreach (['status' => PAYMENT_STATUSES, 'verification' => VERIFICATION_STATUSES, 'refund' => REFUND_STATUSES] as $f => $allowed) {
        $v = get($f);
        if (in_array($v, $allowed, true)) {
            $col = ['status' => 'p.status', 'verification' => 'p.verification_status', 'refund' => 'p.refund_status'][$f];
            $where[] = "{$col} = ?";
            $params[] = $v;
        }
    }
    if (get('card') !== '' && isset(card_series($GLOBALS['pdo'])[get('card')])) {
        $where[] = 'r.card_type = ?';
        $params[] = get('card');
    }
    foreach (['from' => '>=', 'to' => '<='] as $f => $op) {
        $d = get($f);
        if ($d !== '' && DateTime::createFromFormat('!Y-m-d', $d)) {
            $where[] = "COALESCE(p.payment_date, p.created_at) {$op} ?";
            $params[] = $d . ($f === 'from' ? ' 00:00:00' : ' 23:59:59');
        }
    }
    $q = get('q');
    if ($q !== '') {
        $where[] = '(p.gateway_order_id LIKE ? OR p.gateway_transaction_id LIKE ? OR m.member_code LIKE ? OR m.full_name LIKE ? OR m.mobile LIKE ?)';
        array_push($params, ...array_fill(0, 5, "%{$q}%"));
    }
    return [$where, $params];
}

function payment_status_badge(string $status): string
{
    $key = ['successful' => 'active', 'pending' => 'pending', 'failed' => 'rejected', 'cancelled' => 'cancelled',
            'refunded' => 'hidden', 'partially_refunded' => 'hidden', 'verified' => 'active', 'unverified' => 'pending',
            'none' => 'hidden', 'requested' => 'pending', 'completed' => 'active'][$status] ?? 'hidden';
    return '<span class="badge badge-' . e($key) . '">' . e(ucfirst(str_replace('_', ' ', $status))) . '</span>';
}

/** Sends rows as a CSV download (UTF-8, Excel-friendly, formula-safe) and stops. */
function send_csv(string $filename, array $header, iterable $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header);
    foreach ($rows as $r) {
        fputcsv($out, array_map('sanitize_csv_cell', array_values($r)));
    }
    exit;
}

/** True when a payment row belongs to the pending/verified Vendor cash workflow. */
function is_vendor_cash_payment(array $p): bool
{
    return in_array((string) ($p['gateway'] ?? ''), ['vendor_cash', 'Cash-Vendor'], true)
        && strtolower(trim((string) ($p['payment_method'] ?? ''))) === 'cash';
}

/** Return count of pending unverified Vendor cash payments awaiting Admin approval. */
function admin_pending_cash_count(PDO $pdo): int
{
    return (int) $pdo->query(
        "SELECT COUNT(*) FROM payments
         WHERE gateway IN ('vendor_cash', 'Cash-Vendor')
           AND payment_method = 'cash'
           AND status = 'pending'
           AND verification_status = 'unverified'"
    )->fetchColumn();
}

/** Fetch pending unverified Vendor cash payments with registration & Vendor details for Admin review. */
function admin_pending_cash_payments(PDO $pdo, int $limit = 100): array
{
    $safeLimit = max(1, min(500, $limit));
    $sql = "SELECT p.id, p.registration_id, p.member_id, p.gateway, p.gateway_order_id,
                   p.gateway_transaction_id, p.amount, p.payment_method, p.status,
                   p.verification_status, p.created_at,
                   r.card_type, r.status AS registration_status, r.registration_date, r.vendor_id,
                   m.member_code, m.full_name, m.mobile, m.status AS member_status,
                   v.vendor_code, v.business_name AS vendor_business_name
            FROM payments p
            JOIN member_registrations r ON r.id = p.registration_id
            JOIN members m ON m.id = r.member_id
            LEFT JOIN vendors v ON v.id = r.vendor_id
            WHERE p.gateway IN ('vendor_cash', 'Cash-Vendor')
              AND p.payment_method = 'cash'
              AND p.status = 'pending'
              AND p.verification_status = 'unverified'
            ORDER BY p.created_at ASC, p.id ASC
            LIMIT {$safeLimit}";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** Fetch Admin verification audit metadata for an approved cash payment, if present. */
function admin_cash_approval_meta(PDO $pdo, int $paymentId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT a.user_id, a.created_at, a.new_values, u.email AS admin_email
         FROM audit_logs a
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.module = 'payments'
           AND a.action = 'admin_cash_payment_approved'
           AND a.record_id = ?
         ORDER BY a.id DESC
         LIMIT 1"
    );
    $stmt->execute([(string) $paymentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $decoded = json_decode((string) ($row['new_values'] ?? ''), true);
    return [
        'admin_user_id'     => $row['user_id'] !== null ? (int) $row['user_id'] : null,
        'admin_email'       => (string) ($row['admin_email'] ?? ''),
        'verification_date' => is_array($decoded) && !empty($decoded['verification_date'])
            ? (string) $decoded['verification_date']
            : (string) ($row['created_at'] ?? ''),
    ];
}

/**
 * Atomically approve a pending Vendor cash payment (NEW-SEC-02 Option B).
 * Locks payment, registration, member, and card inside one transaction, reuses
 * cards_register_paid() + cards_issue_receipt(), activates Member + Card, and records
 * Vendor-only commission (FUNC-02 Option B) idempotently.
 *
 * @return array{payment_id: int, registration_id: int, member_id: int, card_id: int, amount: string, transaction_id: string, verification_date: string}
 */
function admin_approve_cash_payment(PDO $pdo, int $paymentId, int $adminUserId): array
{
    if ($paymentId <= 0 || $adminUserId <= 0) {
        throw new DomainException('Invalid payment or administrator identifier.');
    }

    require_once dirname(__DIR__, 2) . '/cards/includes/card_payments.php';

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }

    try {
        $pStmt = $pdo->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1 FOR UPDATE');
        $pStmt->execute([$paymentId]);
        $p = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            throw new DomainException('Payment record not found.');
        }
        if (!is_vendor_cash_payment($p)) {
            throw new DomainException('Only pending Vendor Cash or Cash-Vendor payments can be approved manually.');
        }
        if ($p['status'] === 'successful' && $p['verification_status'] === 'verified') {
            throw new DomainException('This cash payment has already been approved.');
        }
        if ($p['status'] !== 'pending' || $p['verification_status'] !== 'unverified'
            || $p['refund_status'] !== 'none' || (float) $p['refunded_amount'] > 0) {
            throw new DomainException('Cancelled, failed, or refunded payments cannot be approved.');
        }

        $regId = (int) $p['registration_id'];
        $regStmt = $pdo->prepare(
            "SELECT r.*, m.user_id AS member_user_id, m.status AS member_status, m.member_code, m.full_name,
                    u.status AS member_user_status,
                    v.id AS resolved_vendor_id, v.approval_status AS vendor_approval_status, v.activation_status AS vendor_activation_status
             FROM member_registrations r
             JOIN members m ON m.id = r.member_id
             LEFT JOIN users u ON u.id = m.user_id
             LEFT JOIN vendors v ON v.id = r.vendor_id
             WHERE r.id = ?
             LIMIT 1
             FOR UPDATE"
        );
        $regStmt->execute([$regId]);
        $reg = $regStmt->fetch(PDO::FETCH_ASSOC);

        if (!$reg) {
            throw new DomainException('Linked member registration record not found.');
        }
        if ($p['member_id'] !== null && (int) $p['member_id'] !== (int) $reg['member_id']) {
            throw new DomainException('Payment member mismatch requires reconciliation.');
        }
        if ($reg['status'] !== 'pending') {
            throw new DomainException('Only pending member registrations can be approved.');
        }
        if (!in_array((string) $reg['card_type'], ['health', 'gold'], true)
            || (string) $reg['registration_type'] === 'health_awareness'
            || (float) $reg['amount'] <= 0) {
            throw new DomainException('Registration type or amount is not eligible for cash approval.');
        }
        if (number_format((float) $p['amount'], 2, '.', '') !== number_format((float) $reg['amount'], 2, '.', '')) {
            throw new DomainException('Payment amount does not match the registration fee.');
        }
        if (empty($reg['vendor_id']) || (int) $reg['vendor_id'] <= 0 || empty($reg['resolved_vendor_id'])) {
            throw new DomainException('Cash payment requires a valid associated Vendor.');
        }
        if (in_array((string) $reg['member_status'], ['blocked', 'rejected'], true)
            || ($reg['member_user_status'] !== null && $reg['member_user_status'] !== 'active')) {
            throw new DomainException('Blocked or rejected member accounts cannot be activated.');
        }

        // Reject if another verified successful payment already exists for this registration.
        $otherPaidStmt = $pdo->prepare(
            "SELECT id FROM payments
             WHERE registration_id = ? AND id <> ?
               AND status IN ('successful', 'partially_refunded')
               AND verification_status = 'verified'
             LIMIT 1 FOR UPDATE"
        );
        $otherPaidStmt->execute([$regId, $paymentId]);
        if ($otherPaidStmt->fetchColumn() !== false) {
            throw new DomainException('Another verified payment already settled this registration.');
        }

        $memberId = (int) $reg['member_id'];
        $cardStmt = $pdo->prepare(
            'SELECT * FROM member_cards WHERE registration_id = ? AND member_id = ? LIMIT 1 FOR UPDATE'
        );
        $cardStmt->execute([$regId, $memberId]);
        $cardRow = $cardStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cardRow) {
            throw new DomainException('Membership card record not found for this registration.');
        }
        if ($cardRow['status'] !== 'pending') {
            throw new DomainException('Only pending membership cards can be activated by cash approval.');
        }
        if ((string) $cardRow['card_type'] !== (string) $reg['card_type']) {
            throw new DomainException('Card tier does not match the registration tier.');
        }

        $planLookupRow = [
            'reg_plan_key'    => $reg['plan_key'] ?? null,
            'card_plan_key'   => $cardRow['plan_key'] ?? null,
            'card_number'     => $cardRow['card_number'] ?? '',
            'card_type'       => $reg['card_type'],
            'amount'          => $reg['amount'],
            'registration_id' => $regId,
        ];
        $plan = cards_resolve_purchase_plan($pdo, $planLookupRow, false);
        $expectedAmount = number_format((float) $plan['price'], 2, '.', '');
        if ($expectedAmount !== number_format((float) $reg['amount'], 2, '.', '')
            || (string) $plan['card_type'] !== (string) $reg['card_type']) {
            throw new DomainException('Registered fee does not match an active membership plan.');
        }

        $txId = trim((string) ($p['gateway_transaction_id'] ?? ''));
        if ($txId === '') {
            $txChk = $pdo->prepare('SELECT 1 FROM payments WHERE gateway_transaction_id = ? LIMIT 1');
            for ($i = 0; $i < 20; $i++) {
                $candidate = 'CASH_ADM_' . strtoupper(bin2hex(random_bytes(5)));
                $txChk->execute([$candidate]);
                if ($txChk->fetchColumn() === false) {
                    $txId = $candidate;
                    break;
                }
            }
            if ($txId === '') {
                $txId = 'CASH_ADM_' . $paymentId . '_' . strtoupper(bin2hex(random_bytes(4)));
            }
        }

        $nowTs = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
        $updPay = $pdo->prepare(
            "UPDATE payments
             SET status = 'successful',
                 verification_status = 'verified',
                 gateway_transaction_id = ?,
                 payment_date = COALESCE(payment_date, ?),
                 verification_date = ?
             WHERE id = ? AND status = 'pending' AND verification_status = 'unverified'"
        );
        $updPay->execute([$txId, $nowTs, $nowTs, $paymentId]);
        if ($updPay->rowCount() !== 1) {
            throw new DomainException('Cash payment status changed concurrently. Refresh and inspect.');
        }

        $cardArg = [
            'id'              => (int) $cardRow['id'],
            'registration_id' => $regId,
            'member_id'       => $memberId,
            'vendor_id'       => (int) $reg['vendor_id'],
            'distributor_id'  => $reg['distributor_id'] !== null ? (int) $reg['distributor_id'] : null,
            'plan_key'        => (string) $plan['key'],
            'plan_name'       => (string) $plan['full_name'],
            'amount'          => $expectedAmount,
            'paise'           => (int) str_replace('.', '', $expectedAmount),
        ];

        // Activates member_cards, issues Vendor-only commission (FUNC-02 Option B), enforces duplicate locks.
        cards_register_paid($pdo, $cardArg, $paymentId, $adminUserId);

        $pdo->prepare(
            "UPDATE member_registrations r
             JOIN member_cards c ON c.registration_id = r.id
             SET r.status = 'successful',
                 r.registration_date = c.registration_date,
                 r.activation_date = c.activation_date,
                 r.expiry_date = c.expiry_date
             WHERE c.id = ?"
        )->execute([(int) $cardRow['id']]);

        $pdo->prepare(
            "UPDATE members
             SET status = 'active'
             WHERE id = ? AND status IN ('pending', 'approved', 'inactive')"
        )->execute([$memberId]);

        cards_issue_receipt($pdo, $paymentId, $cardArg, false);

        $prevAudit = [
            'status'              => 'pending',
            'verification_status' => 'unverified',
            'member_status'       => (string) $reg['member_status'],
            'card_status'         => (string) $cardRow['status'],
        ];
        $newAudit = [
            'status'                => 'successful',
            'verification_status'   => 'verified',
            'verification_date'     => $nowTs,
            'approved_by_admin_id'  => $adminUserId,
            'registration_id'       => $regId,
            'member_id'             => $memberId,
            'vendor_id'             => (int) $reg['vendor_id'],
            'member_status'         => 'active',
            'card_status'           => 'active',
            'gateway_transaction_id'=> $txId,
        ];
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null;
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500) ?: null;
        $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'), 0, 10) ?: null;
        $pdo->prepare(
            "INSERT INTO audit_logs
                (user_id, action, module, record_id, previous_values, new_values, ip_address, user_agent, request_method)
             VALUES (?, 'admin_cash_payment_approved', 'payments', ?, ?, ?, ?, ?, ?)"
        )->execute([
            $adminUserId,
            (string) $paymentId,
            json_encode($prevAudit, JSON_THROW_ON_ERROR),
            json_encode($newAudit, JSON_THROW_ON_ERROR),
            $ip,
            $ua,
            $method,
        ]);

        if (function_exists('log_system_event')) {
            $cid = function_exists('security_correlation_id') ? security_correlation_id() : 'n/a';
            log_system_event(
                $pdo,
                'admin_cash_payment_approved',
                'payments',
                sprintf(
                    '[cid=%s] Admin #%d verified cash payment #%d (reg #%d, vendor #%d, amount INR %s)',
                    $cid,
                    $adminUserId,
                    $paymentId,
                    $regId,
                    (int) $reg['vendor_id'],
                    $expectedAmount
                ),
                $adminUserId
            );
        }

        if ($startedTx) {
            $pdo->commit();
        }

        return [
            'payment_id'        => $paymentId,
            'registration_id'   => $regId,
            'member_id'         => $memberId,
            'card_id'           => (int) $cardRow['id'],
            'amount'            => $expectedAmount,
            'transaction_id'    => $txId,
            'verification_date' => $nowTs,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
