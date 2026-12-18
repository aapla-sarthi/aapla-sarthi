<?php
/**
 * Commission Management helpers (brief 13-E and section 21).
 *
 * Commissions are calculated by the Distributor module (Team E) and the Vendor module (Team F)
 * into commission_ledger, using the rates the Admin sets here in commission_rules.
 * The Admin approves entries, records payouts, makes adjustments (with a reason, kept in
 * audit_logs) and exports reports. No commission rule is assumed here: rates come only
 * from commission_rules.
 */

const COMMISSION_RECIPIENTS = ['distributor' => 'Distributor', 'vendor' => 'Vendor'];
const COMMISSION_TRANSACTIONS = [
    'vendor_registration' => 'Vendor registration',
    'member_registration' => 'Member registration',
    'discount'            => 'Discount',
];
const COMMISSION_SOURCES = COMMISSION_TRANSACTIONS + ['payment' => 'Payment'];
/** Recipient | transaction pairs the brief names a commission for (sections 9-D and 10-C). */
const COMMISSION_BRIEF_RATES = ['distributor|vendor_registration', 'distributor|member_registration', 'vendor|member_registration'];
const COMMISSION_PAYMENT_STATUSES = ['pending', 'partially_paid', 'paid', 'cancelled'];

/** Status changes the Admin can make by hand. "Paid" is set only by recording payouts. */
const COMMISSION_TRANSITIONS = [
    'pending'  => ['approved', 'cancelled'],
    'approved' => ['payable', 'reversed', 'cancelled'],
    'payable'  => ['reversed', 'cancelled'],
    'paid'     => ['reversed'],
];

/** Entries counted in totals (cancelled and reversed entries are not owed). */
const COMMISSION_COUNTED_SQL = "c.status NOT IN ('cancelled', 'reversed')";

const COMMISSION_FROM = 'FROM commission_ledger c
    LEFT JOIN distributors d ON d.id = c.distributor_id
    LEFT JOIN vendors v ON v.id = c.vendor_id
    LEFT JOIN payments p ON p.id = c.source_payment_id
    LEFT JOIN member_registrations r ON r.id = COALESCE(c.source_registration_id, p.registration_id)
    LEFT JOIN members m ON m.id = r.member_id';

const COMMISSION_SELECT = "SELECT c.*,
    COALESCE(d.distributor_code, v.vendor_code) AS recipient_code,
    COALESCE(d.name, v.business_name) AS recipient_name,
    p.gateway_transaction_id, p.status AS pay_status, p.verification_status AS pay_verification,
    p.refund_status AS pay_refund, m.member_code, m.full_name AS member_name";

/** A source payment that is not verified and successful, or has been refunded. */
const COMMISSION_SOURCE_PROBLEM_SQL = "(c.source_payment_id IS NOT NULL AND (p.verification_status <> 'verified'
    OR p.status NOT IN ('successful', 'partially_refunded') OR p.refund_status = 'completed'))";

/** Statuses the central schema allows for commission_ledger.status, in brief order. */
function commission_statuses(PDO $pdo): array
{
    static $cache = null;
    if ($cache === null) {
        $type = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'commission_ledger' AND COLUMN_NAME = 'status'")->fetchColumn();
        preg_match_all("/'([^']+)'/", $type, $m);
        $order = ['pending', 'approved', 'payable', 'paid', 'reversed', 'cancelled'];
        $cache = array_values(array_intersect($order, $m[1]));
    }
    return $cache;
}

/** Status changes allowed from $status, limited to statuses the schema has. */
function commission_next_statuses(PDO $pdo, string $status, float $paid): array
{
    $next = array_intersect(COMMISSION_TRANSITIONS[$status] ?? [], commission_statuses($pdo));
    if ($paid > 0) {
        $next = array_diff($next, ['cancelled']);   // money already paid: reverse instead
    }
    return array_values($next);
}

/** Status to use for an approved entry that still has money to pay. */
function commission_open_status(PDO $pdo): string
{
    return in_array('payable', commission_statuses($pdo), true) ? 'payable' : 'approved';
}

/** payment_status that matches the amounts. */
function commission_payment_state(float $amount, float $paid): string
{
    if ($paid <= 0) {
        return 'pending';
    }
    return $paid >= $amount ? 'paid' : 'partially_paid';
}

function commission_badge(string $status): string
{
    $key = ['pending' => 'pending', 'approved' => 'approved', 'payable' => 'approved', 'paid' => 'active',
            'reversed' => 'hidden', 'cancelled' => 'cancelled', 'partially_paid' => 'pending'][$status] ?? 'hidden';
    return '<span class="badge badge-' . $key . '">' . e(ucfirst(str_replace('_', ' ', $status))) . '</span>';
}

/** Commission the rate gives on the base (to show when an entry was adjusted). Uses central integer-paise math. */
function commission_by_rate($base, $percent): float
{
    $calc = calculate_commission_amount_decimal((float) $base, (float) $percent);
    return $calc['commission_amount'];
}

/** Loads one ledger entry with its recipient and source, or null. */
function load_commission(PDO $pdo, int $id): ?array
{
    $s = $pdo->prepare(COMMISSION_SELECT . ' ' . COMMISSION_FROM . ' WHERE c.id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Valid Y-m-d date or null. */
function valid_ymd(string $v): ?string
{
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}

/** Money input as a 2-decimal string, or null if not a valid non-negative amount. */
function money_input(string $v): ?string
{
    $v = trim($v);
    return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $v) ? number_format((float) $v, 2, '.', '') : null;
}
