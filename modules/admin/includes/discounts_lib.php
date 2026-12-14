<?php
/**
 * Discount management helpers (central discount_purchases and
 * discount_transactions tables). Each purchase can have one entry from the
 * member and one from the Authorised Service Provider (ASP); the admin
 * compares them, verifies or rejects, and corrects with an audit trail.
 */

/*
 * One row per purchase with both entries side by side (alias d):
 *   match_state:   matched | mismatch | waiting_member | waiting_asp
 *   overall_status: verified | rejected | pending
 *   bill / discount / payable: ASP entry if present, else the member's (never counted twice)
 */
const DISCOUNT_PURCHASES_SQL = "(
    SELECT dp.purchase_id, dp.purchase_reference, dp.member_id, dp.asp_id, dp.created_at,
           m.member_code, m.full_name, sp.asp_code, sp.business_name,
           me.id AS me_id, me.bill_amount AS me_bill, me.discount_amount AS me_disc, me.status AS me_status, me.invoice_number AS me_inv, me.created_at AS me_at,
           ae.id AS ae_id, ae.bill_amount AS ae_bill, ae.discount_amount AS ae_disc, ae.status AS ae_status, ae.invoice_number AS ae_inv, ae.created_at AS ae_at,
           CASE WHEN me.id IS NULL THEN 'waiting_member'
                WHEN ae.id IS NULL THEN 'waiting_asp'
                WHEN me.bill_amount = ae.bill_amount AND me.discount_amount = ae.discount_amount THEN 'matched'
                ELSE 'mismatch' END AS match_state,
           CASE WHEN me.status = 'rejected' OR ae.status = 'rejected' THEN 'rejected'
                WHEN COALESCE(me.status, 'verified') = 'verified' AND COALESCE(ae.status, 'verified') = 'verified' THEN 'verified'
                ELSE 'pending' END AS overall_status,
           COALESCE(ae.bill_amount, me.bill_amount) AS bill,
           COALESCE(ae.discount_amount, me.discount_amount) AS discount,
           COALESCE(ae.payable_amount, me.payable_amount) AS payable
    FROM discount_purchases dp
    LEFT JOIN discount_transactions me ON me.purchase_id = dp.purchase_id AND me.entry_mode = 'member'
    LEFT JOIN discount_transactions ae ON ae.purchase_id = dp.purchase_id AND ae.entry_mode = 'ASP'
    LEFT JOIN members m ON m.id = dp.member_id
    LEFT JOIN service_providers sp ON sp.id = dp.asp_id
) d";

const MATCH_LABELS = [
    'matched' => 'Matched', 'mismatch' => 'Amounts differ',
    'waiting_member' => 'Waiting for member', 'waiting_asp' => 'Waiting for ASP',
];

function match_badge(string $state): string
{
    $key = ['matched' => 'active', 'mismatch' => 'rejected', 'waiting_member' => 'pending', 'waiting_asp' => 'pending'][$state] ?? 'hidden';
    return '<span class="badge badge-' . $key . '">' . e(MATCH_LABELS[$state] ?? $state) . '</span>';
}

function discount_status_badge(?string $status): string
{
    if ($status === null) {
        return '<span class="badge badge-hidden">Not submitted</span>';
    }
    $key = ['verified' => 'active', 'pending' => 'pending', 'rejected' => 'rejected'][$status] ?? 'hidden';
    return '<span class="badge badge-' . $key . '">' . e(ucfirst($status)) . '</span>';
}

function discount_percent_text($bill, $discount): string
{
    return ((float) $bill) > 0 ? number_format((float) $discount * 100 / (float) $bill, 2) . '%' : '—';
}
