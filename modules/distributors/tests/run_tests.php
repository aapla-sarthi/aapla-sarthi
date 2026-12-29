<?php
/**
 * Unit Tests for Team E Pure Logic (No Database Required).
 * Run: php modules/distributors/tests/run_tests.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('CLI execution only.');
}

require_once dirname(__DIR__) . '/includes/CommissionCalculator.php';
require_once dirname(__DIR__) . '/includes/DateRangeFilter.php';
require_once dirname(__DIR__) . '/includes/Validation.php';

$passed = 0;
$failed = 0;

function assert_same(mixed $expected, mixed $actual, string $label): void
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

// 1. CommissionCalculator: verified payment at 10% distributor & 20% vendor rates
$verifiedPay = ['status' => 'successful', 'verification_status' => 'verified', 'refund_status' => 'none'];

$resDistVendor = CommissionCalculator::calculate($verifiedPay, '1000.00', '10.00');
assert_same(true, $resDistVendor['eligible'], 'Verified payment is eligible');
assert_same(10000, $resDistVendor['commission_paise'], 'Distributor 10% of Rs 1000.00 = 10000 paise');
assert_same('100.00', $resDistVendor['commission_rupees'], 'Distributor 10% of Rs 1000.00 = Rs 100.00');

$resDistMember = CommissionCalculator::calculate($verifiedPay, '200.00', '10.00');
assert_same('20.00', $resDistMember['commission_rupees'], 'Distributor 10% of Rs 200.00 = Rs 20.00');

$resVendor = CommissionCalculator::calculate($verifiedPay, '200.00', '20.00');
assert_same('40.00', $resVendor['commission_rupees'], 'Vendor 20% of Rs 200.00 = Rs 40.00');

// Half-up rounding test without float drift: 10.00% of Rs 19.95 (1995 paise) = 199.5 -> 200 paise (Rs 2.00)
$resRound = CommissionCalculator::calculate($verifiedPay, '19.95', '10.00');
assert_same(200, $resRound['commission_paise'], 'Half-up rounding on 19.95 at 10% gives 200 paise');

// 2. Payment status rejection (pending / failed / unverified / refunded)
foreach ([
    ['status' => 'pending', 'verification_status' => 'verified'],
    ['status' => 'failed', 'verification_status' => 'verified'],
    ['status' => 'successful', 'verification_status' => 'unverified'],
    ['status' => 'successful', 'verification_status' => 'verified', 'refund_status' => 'completed'],
] as $idx => $badPay) {
    $resBad = CommissionCalculator::calculate($badPay, '500.00', '10.00');
    assert_same(false, $resBad['eligible'], "Ineligible payment case #{$idx} rejected");
    assert_same(0, $resBad['commission_paise'], "Ineligible payment case #{$idx} yields 0 paise");
}

// 3. Idempotency keys & §21 status transitions
assert_same('distributor:5:member_registration:42', CommissionCalculator::buildIdempotencyKey('distributor', 5, 'member_registration', 42), 'Idempotency key format');
assert_same(true, CommissionCalculator::canTransition('pending', 'approved'), 'Pending -> Approved allowed');
assert_same(true, CommissionCalculator::canTransition('payable', 'paid'), 'Payable -> Paid allowed');
assert_same(false, CommissionCalculator::canTransition('cancelled', 'paid'), 'Cancelled -> Paid blocked');
assert_same(false, CommissionCalculator::canTransition('reversed', 'approved'), 'Reversed -> Approved blocked');

// 4. DateRangeFilter: IST boundaries & validation
$tz  = new DateTimeZone('Asia/Kolkata');
$ref = new DateTimeImmutable('2026-12-13 15:30:00', $tz); // Sunday

$daily = DateRangeFilter::resolve('daily', '', '', $ref);
assert_same(true, $daily['valid'], 'Daily filter valid');
assert_same('2026-12-13 00:00:00', $daily['start_datetime'], 'Daily start');
assert_same('2026-12-13 23:59:59', $daily['end_datetime'], 'Daily end');

$weekly = DateRangeFilter::resolve('weekly', '', '', $ref);
assert_same('2026-12-07', $weekly['start_date'], 'Weekly Monday start');
assert_same('2026-12-13', $weekly['end_date'], 'Weekly Sunday end');

$monthly = DateRangeFilter::resolve('monthly', '', '', $ref);
assert_same('2026-12-01', $monthly['start_date'], 'Monthly start');
assert_same('2026-12-31', $monthly['end_date'], 'Monthly end');

$yearly = DateRangeFilter::resolve('yearly', '', '', $ref);
assert_same('2026-01-01', $yearly['start_date'], 'Yearly start');
assert_same('2026-12-31', $yearly['end_date'], 'Yearly end');

$customValid = DateRangeFilter::resolve('custom', '2026-02-01', '2026-02-28', $ref);
assert_same(true, $customValid['valid'], 'Custom valid range');

$customInvalidOrder = DateRangeFilter::resolve('custom', '2026-12-15', '2026-12-01', $ref);
assert_same(false, $customInvalidOrder['valid'], 'Custom start > end rejected');

$customInvalidCal = DateRangeFilter::resolve('custom', '2026-02-30', '2026-03-01', $ref);
assert_same(false, $customInvalidCal['valid'], 'Custom invalid calendar date rejected');

$badPreset = DateRangeFilter::resolve("daily'; DROP TABLE distributors;--", '', '', $ref);
assert_same(false, $badPreset['valid'], 'Invalid preset rejected');

// 5. Validation & CSV formula protection
$valOk = DistributorValidation::validateRegistration([
    'full_name'      => 'Aarav Kulkarni & Sons 2',
    'contact_number' => '+91 98765-43210',
    'alt_contact'    => '',
    'email'          => 'aarav@example.com',
    'address'        => 'Shop 4, Main Market Road, Nashik, Maharashtra',
    'pincode'        => '422001',
    'terms_accepted' => true,
]);
assert_same(true, $valOk['valid'], 'Valid registration accepted');
assert_same('9876543210', $valOk['data']['contact_number'], 'Mobile normalized cleanly');

$valXssName = DistributorValidation::validateRegistration([
    'full_name'      => '<script>alert(1)</script>',
    'contact_number' => '9876543210',
    'email'          => 'aarav@example.com',
    'address'        => 'Shop 4, Main Market Road, Nashik',
    'pincode'        => '422001',
    'terms_accepted' => true,
]);
assert_same(false, $valXssName['valid'], 'Angle brackets in name rejected');

$valNoConsent = DistributorValidation::validateRegistration([
    'full_name'      => 'Aarav Kulkarni',
    'contact_number' => '9876543210',
    'email'          => 'aarav@example.com',
    'address'        => 'Shop 4, Main Market Road, Nashik',
    'pincode'        => '422001',
    'terms_accepted' => false,
]);
assert_same(false, $valNoConsent['valid'], 'Missing consent rejected');

assert_same("'=SUM(A1:A2)", DistributorValidation::sanitizeCsvCell('=SUM(A1:A2)'), 'CSV formula injection escaped');
assert_same('Normal Text', DistributorValidation::sanitizeCsvCell('Normal Text'), 'Normal CSV cell unchanged');

// Client Rule 1: Commission scope & renewal eligibility
assert_same(true, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'member_registration'], null), 'Direct member registration eligible');
assert_same(true, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'vendor_registration'], 15), 'Direct vendor registration eligible');
assert_same(false, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'member_registration'], 15), 'Vendor-registered member commission goes to Vendor, not Distributor');
assert_same(false, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'member', 'vendor_id' => 15], null), 'Embedded payment vendor_id also excludes Distributor member commission');
assert_same(false, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'renewal'], null), '365-day renewal excluded from Distributor commission');
assert_same(false, CommissionCalculator::isDistributorEligibleRegistration(['registration_type' => 'member_registration', 'is_renewal' => 1], null), 'is_renewal flag excluded from Distributor commission');

// Client Rule 3 & 4: Aadhaar KYC (no PAN) + Bank/UPI & Direct Vendor registration validation
$kycOk = DistributorValidation::validateKycAndPayout(
    [
        'aadhaar_number' => '234567890123',
        'upi_id'         => 'distributor@okaxis',
    ],
    ['error' => UPLOAD_ERR_OK, 'size' => 102400, 'name' => 'aadhaar.pdf']
);
assert_same(true, $kycOk['valid'], 'Aadhaar-only KYC + UPI payout accepted without PAN');

$kycBad = DistributorValidation::validateKycAndPayout(
    ['aadhaar_number' => '12345', 'upi_id' => ''],
    ['error' => UPLOAD_ERR_NO_FILE]
);
assert_same(false, $kycBad['valid'], 'Invalid Aadhaar and missing Bank/UPI rejected');

$vendorOk = DistributorValidation::validateVendorRegistration([
    'business_name'  => 'Sai Digital Kendra',
    'contact_person' => 'Ramesh Pawar',
    'contact_number' => '9822001122',
    'address'        => 'Shop 12, Station Road, Pune',
    'pincode'        => '411001',
    'terms_accepted' => true,
]);
assert_same(true, $vendorOk['valid'], 'Direct Vendor registration validation passes');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
