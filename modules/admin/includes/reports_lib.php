<?php
require_once __DIR__ . '/card_plans_lib.php';
/**
 * Reports and Export (brief 13-L): one definition per report.
 * Each report reuses the same SQL and rules as its management page, so the numbers match.
 * All SQL here is fixed text; filters choose from these whitelists, never from input.
 *
 * Column types: text, label (enum shown as words), money, num, date, datetime.
 */
require_once __DIR__ . '/payments_lib.php';
require_once __DIR__ . '/discounts_lib.php';
require_once __DIR__ . '/commissions_lib.php';
require_once __DIR__ . '/partners_lib.php';

/** Approval-model status filters (vendors, distributors) for table alias $a. */
function approval_status_filters(string $a): array
{
    return [
        'pending'   => ['Pending', "{$a}.approval_status = 'pending'"],
        'approved'  => ['Approved', "{$a}.approval_status = 'approved' AND {$a}.activation_status <> 'blocked'"],
        'rejected'  => ['Rejected', "{$a}.approval_status = 'rejected'"],
        'suspended' => ['Suspended', "{$a}.activation_status = 'blocked'"],
    ];
}

/** Simple "column = value" filters from a list of values. */
function value_filters(string $expr, array $values): array
{
    $out = [];
    foreach ($values as $v) {
        $out[$v] = [ucfirst(str_replace('_', ' ', $v)), "{$expr} = '{$v}'"];
    }
    return $out;
}

function report_definitions(): array
{
    // Card series from the Card Plans: [type => [filter, summary column, label]].
    $seriesSql = [];
    foreach (card_series($GLOBALS['pdo']) as $type => $label) {
        $q = $GLOBALS['pdo']->quote($type);
        $seriesSql[$type] = [[$label, "r.card_type = {$q}"], ["SUM(r.card_type = {$q})", 'num'], $label];
    }

    $paid = PAYMENT_COUNTED_SQL;
    return [
        'registrations' => [
            'label' => 'Registrations',
            'hint'  => 'Member registrations of every card series, by registration date.',
            'from'  => 'FROM member_registrations r
                        LEFT JOIN members m ON m.id = r.member_id
                        LEFT JOIN vendors v ON v.id = r.vendor_id
                        LEFT JOIN distributors d ON d.id = r.distributor_id',
            'date'  => 'r.registration_date',
            'order' => 'r.registration_date DESC, r.id DESC',
            'cols'  => [
                'Date' => ['r.registration_date', 'datetime'], 'Member ID' => ['m.member_code', 'text'],
                'Member' => ['m.full_name', 'text'], 'Registered via' => ['r.registration_type', 'label'],
                'Card' => ['r.card_type', 'label'], 'Amount' => ['r.amount', 'money'], 'Status' => ['r.status', 'label'],
                'Vendor ID' => ['v.vendor_code', 'text'], 'Distributor ID' => ['d.distributor_code', 'text'],
            ],
            'filters' => value_filters('r.status', ['pending', 'successful', 'failed', 'cancelled', 'refunded'])
                + array_map(fn($l) => $l[0], $seriesSql),
            'summary' => [
                'Registrations' => ['COUNT(*)', 'num'],
                'Successful' => ["SUM(r.status = 'successful')", 'num'],
            ] + array_map(fn($l) => $l[1], array_column($seriesSql, null, 2)) + [
                'Amount (successful)' => ["SUM(IF(r.status = 'successful', r.amount, 0))", 'money'],
            ],
        ],
        'payments' => [
            'label' => 'Payments',
            'hint'  => 'Revenue counts only verified payments, minus refunds (same rule as the Payments page).',
            'from'  => PAYMENT_FROM,
            'date'  => 'COALESCE(p.payment_date, p.created_at)',
            'order' => 'COALESCE(p.payment_date, p.created_at) DESC, p.id DESC',
            'cols'  => [
                'Date' => ['COALESCE(p.payment_date, p.created_at)', 'datetime'], 'Order ID' => ['p.gateway_order_id', 'text'],
                'Transaction ID' => ['p.gateway_transaction_id', 'text'], 'Member ID' => ['m.member_code', 'text'],
                'Member' => ['m.full_name', 'text'], 'Card' => ['r.card_type', 'label'], 'Amount' => ['p.amount', 'money'],
                'Method' => ['p.payment_method', 'text'], 'Status' => ['p.status', 'label'],
                'Verification' => ['p.verification_status', 'label'], 'Refund' => ['p.refund_status', 'label'],
                'Refunded' => ['p.refunded_amount', 'money'],
            ],
            'filters' => value_filters('p.status', PAYMENT_STATUSES)
                + ['unverified' => ['Not verified', "p.verification_status <> 'verified'"]],
            'summary' => [
                'Payments' => ['COUNT(*)', 'num'],
                'Successful' => ["SUM(p.status = 'successful')", 'num'],
                'Failed' => ["SUM(p.status = 'failed')", 'num'],
                'Pending' => ["SUM(p.status = 'pending')", 'num'],
                'Net revenue (verified)' => ["SUM(IF({$paid}, p.amount - p.refunded_amount, 0))", 'money'],
                'Refunded' => ["SUM(IF({$paid}, p.refunded_amount, 0))", 'money'],
            ],
        ],
        'members' => [
            'label' => 'Members',
            'hint'  => 'Card is from the member\'s latest registration.',
            'from'  => 'FROM members m
                        LEFT JOIN vendors v ON v.id = m.vendor_id
                        LEFT JOIN distributors d ON d.id = m.distributor_id',
            'date'  => 'm.registered_at',
            'order' => 'm.registered_at DESC, m.id DESC',
            'cols'  => [
                'Registered' => ['m.registered_at', 'datetime'], 'Member ID' => ['m.member_code', 'text'],
                'Name' => ['m.full_name', 'text'], 'Mobile' => ['m.mobile', 'text'], 'Email' => ['m.email', 'text'],
                'District' => ['m.district', 'text'], 'Pincode' => ['m.pincode', 'text'],
                'Registered via' => ['m.registration_type', 'label'],
                'Card' => ['(SELECT r.card_type FROM member_registrations r WHERE r.member_id = m.id ORDER BY r.id DESC LIMIT 1)', 'label'],
                'Status' => ['m.status', 'label'], 'Vendor ID' => ['v.vendor_code', 'text'], 'Distributor ID' => ['d.distributor_code', 'text'],
            ],
            'filters' => value_filters('m.status', ['pending', 'approved', 'active', 'inactive', 'rejected', 'blocked']),
            'summary' => [
                'Members' => ['COUNT(*)', 'num'],
                'Active' => ["SUM(m.status = 'active')", 'num'],
                'Pending' => ["SUM(m.status = 'pending')", 'num'],
                'Blocked' => ["SUM(m.status = 'blocked')", 'num'],
            ],
        ],
        'vendors' => [
            'label' => 'Vendors',
            'hint'  => 'Authorised Vendors by application date.',
            'from'  => 'FROM vendors v LEFT JOIN distributors d ON d.id = v.distributor_id',
            'date'  => 'v.application_date',
            'order' => 'v.application_date DESC, v.id DESC',
            'cols'  => [
                'Applied' => ['v.application_date', 'datetime'], 'Vendor ID' => ['v.vendor_code', 'text'],
                'Business' => ['v.business_name', 'text'], 'Category' => ['v.business_category', 'text'],
                'Contact person' => ['v.contact_person', 'text'], 'Contact number' => ['v.contact_number', 'text'],
                'Email' => ['v.email', 'text'], 'Pincode' => ['v.pincode', 'text'], 'Distributor ID' => ['d.distributor_code', 'text'],
                'Approval' => ['v.approval_status', 'label'], 'Activation' => ['v.activation_status', 'label'],
                'Approved on' => ['v.approved_at', 'date'],
                'Members' => ['(SELECT COUNT(*) FROM members m WHERE m.vendor_id = v.id)', 'num'],
            ],
            'filters' => approval_status_filters('v'),
            'summary' => [
                'Vendors' => ['COUNT(*)', 'num'],
                'Approved' => ["SUM(v.approval_status = 'approved' AND v.activation_status <> 'blocked')", 'num'],
                'Pending' => ["SUM(v.approval_status = 'pending')", 'num'],
            ],
        ],
        'distributors' => [
            'label' => 'Distributors',
            'hint'  => 'Distributors by registration date.',
            'from'  => 'FROM distributors d',
            'date'  => 'd.registered_at',
            'order' => 'd.registered_at DESC, d.id DESC',
            'cols'  => [
                'Registered' => ['d.registered_at', 'datetime'], 'Distributor ID' => ['d.distributor_code', 'text'],
                'Name' => ['d.name', 'text'], 'Mobile' => ['d.mobile', 'text'], 'Email' => ['d.email', 'text'],
                'Pincode' => ['d.pincode', 'text'], 'Approval' => ['d.approval_status', 'label'],
                'Activation' => ['d.activation_status', 'label'], 'Approved on' => ['d.approved_at', 'date'],
                'Vendors' => ['(SELECT COUNT(*) FROM vendors v WHERE v.distributor_id = d.id)', 'num'],
                'Members' => ['(SELECT COUNT(*) FROM members m WHERE m.distributor_id = d.id)', 'num'],
            ],
            'filters' => approval_status_filters('d'),
            'summary' => [
                'Distributors' => ['COUNT(*)', 'num'],
                'Approved' => ["SUM(d.approval_status = 'approved' AND d.activation_status <> 'blocked')", 'num'],
                'Pending' => ["SUM(d.approval_status = 'pending')", 'num'],
            ],
        ],
        'asp' => [
            'label' => 'Authorised Service Providers',
            'hint'  => '"On website" uses the same rule as the public partner listing.',
            'from'  => 'FROM service_providers sp
                        LEFT JOIN business_categories c ON c.id = sp.category_id
                        LEFT JOIN business_categories sc ON sc.id = sp.subcategory_id',
            'date'  => 'sp.application_date',
            'order' => 'sp.application_date DESC, sp.id DESC',
            'cols'  => [
                'Applied' => ['sp.application_date', 'datetime'], 'ASP code' => ['sp.asp_code', 'text'],
                'Business' => ['sp.business_name', 'text'], 'Category' => ['c.name', 'text'], 'Subcategory' => ['sc.name', 'text'],
                'Contact person' => ['sp.contact_person', 'text'], 'Contact number' => ['sp.contact_number', 'text'],
                'City' => ['sp.city', 'text'], 'District' => ['sp.district', 'text'], 'Pincode' => ['sp.pincode', 'text'],
                'Member discount' => ['COALESCE(sp.discount_text, IF(sp.discount_percent IS NULL, NULL, CONCAT(sp.discount_percent, \'%\')))', 'text'],
                'Tie-up start' => ['sp.tieup_start', 'date'], 'Tie-up end' => ['sp.tieup_end', 'date'],
                'Approval' => ['sp.approval_status', 'label'], 'Activation' => ['sp.activation_status', 'label'],
                'On website' => ['IF(' . PARTNER_LIVE_SQL . ", 'Yes', 'No')", 'text'],
            ],
            'filters' => array_map(fn($sql) => [null, $sql], PARTNER_STATE_SQL)
                + ['live' => ['Showing on website', PARTNER_LIVE_SQL]],
            'summary' => [
                'Applications' => ['COUNT(*)', 'num'],
                'Approved' => ['SUM(' . PARTNER_STATE_SQL['approved'] . ')', 'num'],
                'Pending' => ['SUM(' . PARTNER_STATE_SQL['pending'] . ')', 'num'],
                'On website' => ['SUM(' . PARTNER_LIVE_SQL . ')', 'num'],
            ],
        ],
        'discounts' => [
            'label' => 'Discounts',
            'hint'  => 'One row per purchase. Amounts use the ASP entry when both entries exist, so nothing is counted twice.',
            'from'  => 'FROM ' . DISCOUNT_PURCHASES_SQL,
            'date'  => 'd.created_at',
            'order' => 'd.created_at DESC, d.purchase_id DESC',
            'cols'  => [
                'Date' => ['d.created_at', 'datetime'], 'Reference' => ['d.purchase_reference', 'text'],
                'Member ID' => ['d.member_code', 'text'], 'Member' => ['d.full_name', 'text'],
                'ASP code' => ['d.asp_code', 'text'], 'Business' => ['d.business_name', 'text'],
                'Bill' => ['d.bill', 'money'], 'Discount' => ['d.discount', 'money'], 'Payable' => ['d.payable', 'money'],
                'Member vs ASP' => ['d.match_state', 'label'], 'Status' => ['d.overall_status', 'label'],
            ],
            'filters' => value_filters('d.overall_status', ['pending', 'verified', 'rejected'])
                + ['mismatch' => ['Amounts differ', "d.match_state = 'mismatch'"]],
            'summary' => [
                'Purchases' => ['COUNT(*)', 'num'],
                'Verified' => ["SUM(d.overall_status = 'verified')", 'num'],
                'Verified bill' => ["SUM(IF(d.overall_status = 'verified', d.bill, 0))", 'money'],
                'Verified discount' => ["SUM(IF(d.overall_status = 'verified', d.discount, 0))", 'money'],
            ],
        ],
        'commissions' => [
            'label' => 'Commissions',
            'hint'  => 'Totals leave out cancelled and reversed entries (same rule as the Commissions page).',
            'from'  => COMMISSION_FROM,
            'date'  => 'c.calculation_date',
            'order' => 'c.calculation_date DESC, c.id DESC',
            'cols'  => [
                'Date' => ['c.calculation_date', 'datetime'], 'Entry' => ['c.id', 'num'], 'Recipient type' => ['c.recipient_type', 'label'],
                'Recipient ID' => ['COALESCE(d.distributor_code, v.vendor_code)', 'text'], 'Recipient' => ['COALESCE(d.name, v.business_name)', 'text'],
                'Transaction' => ['c.source_type', 'label'], 'Transaction ID' => ['p.gateway_transaction_id', 'text'],
                'Commissionable amount' => ['c.commissionable_amount', 'money'], 'Rate %' => ['c.commission_percent', 'num'],
                'Commission' => ['c.commission_amount', 'money'], 'Paid' => ['c.paid_amount', 'money'], 'Pending' => ['c.pending_amount', 'money'],
                'Status' => ['c.status', 'label'], 'Payment status' => ['c.payment_status', 'label'],
                'Payment reference' => ['c.payment_reference', 'text'],
            ],
            'filters' => ['distributor' => ['Distributor commission', "c.recipient_type = 'distributor'"],
                          'vendor' => ['Vendor commission', "c.recipient_type = 'vendor'"]]
                + value_filters('c.status', ['pending', 'approved', 'payable', 'paid', 'reversed', 'cancelled']),
            'summary' => [
                'Entries' => ['COUNT(*)', 'num'],
                'Total commission' => ['SUM(IF(' . COMMISSION_COUNTED_SQL . ', c.commission_amount, 0))', 'money'],
                'Paid' => ['SUM(IF(' . COMMISSION_COUNTED_SQL . ', c.paid_amount, 0))', 'money'],
                'Pending' => ['SUM(IF(' . COMMISSION_COUNTED_SQL . ', c.pending_amount, 0))', 'money'],
            ],
        ],
        'advertising' => [
            'label' => 'Advertising performance',
            'hint'  => 'Ads running at any time in the chosen dates. Clicks are the total since the ad was added (the database stores a running click count, not clicks per day).',
            'from'  => 'FROM advertisements a',
            // An ad is in the period when its run overlaps the chosen dates.
            'date_overlap' => ['a.start_date', 'a.end_date'],
            'order' => 'a.click_count DESC, a.id DESC',
            'cols'  => [
                'Advertisement' => ['a.title', 'text'],
                'Locations' => ["(SELECT GROUP_CONCAT(l.name ORDER BY l.name SEPARATOR ', ') FROM advertisement_location_map lm
                                  JOIN advertisement_locations l ON l.id = lm.location_id WHERE lm.advertisement_id = a.id)", 'text'],
                'Start' => ['a.start_date', 'date'], 'End' => ['a.end_date', 'date'],
                'Active' => ["IF(a.is_active, 'Yes', 'No')", 'text'],
                'Showing now' => ["IF(a.is_active AND (a.start_date IS NULL OR a.start_date <= NOW()) AND (a.end_date IS NULL OR a.end_date >= NOW()), 'Yes', 'No')", 'text'],
                'Clicks' => ['a.click_count', 'num'], 'Destination URL' => ['a.destination_url', 'text'],
            ],
            'filters' => [
                'active' => ['Active', 'a.is_active = 1'],
                'inactive' => ['Inactive', 'a.is_active = 0'],
                'now' => ['Showing now', 'a.is_active = 1 AND (a.start_date IS NULL OR a.start_date <= NOW()) AND (a.end_date IS NULL OR a.end_date >= NOW())'],
            ],
            'summary' => [
                'Advertisements' => ['COUNT(*)', 'num'],
                'Showing now' => ['SUM(a.is_active AND (a.start_date IS NULL OR a.start_date <= NOW()) AND (a.end_date IS NULL OR a.end_date >= NOW()))', 'num'],
                'Total clicks' => ['SUM(a.click_count)', 'num'],
            ],
        ],
    ];
}

/** Formats one value for the screen / print view. */
function report_cell($value, string $type): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    return match ($type) {
        'money'    => rupees($value),
        'num'      => is_numeric($value) && floor((float) $value) == $value ? number_format((float) $value) : (string) $value,
        'date'     => date('d M Y', strtotime((string) $value)),
        'datetime' => date('d M Y, H:i', strtotime((string) $value)),
        'label'    => ucfirst(str_replace('_', ' ', (string) $value)),
        default    => (string) $value,
    };
}
