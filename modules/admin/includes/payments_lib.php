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
        fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, array_values($r)));
    }
    exit;
}
