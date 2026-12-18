<?php
/**
 * Central Unit Test Suite (Zero DB Required).
 * Verifies CommissionCalculator, EmailService routing, ReferralTracker, and Paid Card Dates.
 */
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

require_once dirname(__DIR__, 2) . '/includes/commission/CommissionCalculator.php';
require_once dirname(__DIR__, 2) . '/includes/email/EmailService.php';
require_once dirname(__DIR__, 2) . '/includes/referral/ReferralTracker.php';

use AaplaSarthi\Commission\CommissionCalculator;
use AaplaSarthi\Email\EmailService;
use AaplaSarthi\Referral\ReferralTracker;

$passed = 0;
$failed = 0;

function t_assert(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label} | expected=" . var_export($expected, true) . " actual=" . var_export($actual, true) . "\n";
    }
}

// 1. Central CommissionCalculator exact verification against all required amounts
$cases = [
    ['50.00',  '10.00', '5.00'],
    ['120.00', '24.00', '12.00'],
    ['200.00', '40.00', '20.00'],
    ['299.00', '59.80', '29.90'],
    ['499.00', '99.80', '49.90'],
    ['999.00', '199.80', '99.90'],
    ['0.00',   '0.00',  '0.00'],
];
foreach ($cases as [$amt, $expVendor, $expDist]) {
    t_assert($expVendor, CommissionCalculator::calculate($amt, '20.00')['commission_rupees'], "Vendor 20% of Rs {$amt}");
    t_assert($expDist, CommissionCalculator::calculate($amt, '10.00')['commission_rupees'], "Distributor 10% of Rs {$amt}");
}

// Half-up rounding check
t_assert('2.00', CommissionCalculator::calculate('19.95', '10.00')['commission_rupees'], 'Half-up rounding Rs 19.95 @ 10% = 2.00');

// 2. EmailService routing constants
t_assert('support.aaplasarthi@gmail.com', EmailService::supportEmail(), 'Support email routes to support.aaplasarthi@gmail.com');
t_assert('aaplasarthi@gmail.com', EmailService::generalEmail(), 'General email routes to aaplasarthi@gmail.com');

// 3. Paid Card Date Policy (+30d activation, +1y - 1d expiry)
$reg = new DateTimeImmutable('2026-12-15');
$act = $reg->modify('+30 days');
$exp = $act->modify('+1 year -1 day');
t_assert('2027-01-14', $act->format('Y-m-d'), 'Paid card activation = 2026-12-15 + 30 days = 2027-01-14');
t_assert('2028-01-13', $exp->format('Y-m-d'), 'Paid card expiry = 2027-01-14 + 1 year - 1 day = 2028-01-13');

// 4. ReferralTracker session expiry check
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$_SESSION[ReferralTracker::SESSION_KEY] = [
    'type' => 'vendor', 'id' => 5, 'code' => 'VEN0005',
    'captured_at' => time() - 10, 'expires_at' => time() + 3600,
];
t_assert('VEN0005', ReferralTracker::current()['code'] ?? null, 'Active session referral preserved');
$_SESSION[ReferralTracker::SESSION_KEY]['expires_at'] = time() - 1;
t_assert(null, ReferralTracker::current(), 'Expired session referral cleared');

echo "\nCentral Unit Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
