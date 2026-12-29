<?php
/**
 * Pure integer-paisa commission calculation engine for Team E (Distributor Module).
 *
 * Enforces Spec §9.D and §21:
 * - Calculates ONLY on server-verified successful transactions (not pending/failed/unverified/refunded).
 * - Uses exact integer paise (no floating-point currency drift).
 * - Reads configurable rates (defaults in config/DB: Distributor 10%, Vendor 20%).
 * - Builds deterministic idempotency keys to prevent duplicate commission entries.
 */
declare(strict_types=1);

final class CommissionCalculator
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_APPROVED  = 'approved';
    public const STATUS_PAYABLE   = 'payable';
    public const STATUS_PAID      = 'paid';
    public const STATUS_REVERSED  = 'reversed';
    public const STATUS_CANCELLED = 'cancelled';

    /** Official Spec §21 statuses in display/lifecycle order. */
    public const VALID_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_PAYABLE,
        self::STATUS_PAID,
        self::STATUS_REVERSED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Allowed Admin status transitions (§21).
     * Terminal states ('reversed', 'cancelled') cannot be paid later.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_PENDING  => [self::STATUS_APPROVED, self::STATUS_PAYABLE, self::STATUS_CANCELLED],
        self::STATUS_APPROVED => [self::STATUS_PAYABLE, self::STATUS_PAID, self::STATUS_REVERSED, self::STATUS_CANCELLED],
        self::STATUS_PAYABLE  => [self::STATUS_PAID, self::STATUS_REVERSED, self::STATUS_CANCELLED],
        self::STATUS_PAID     => [self::STATUS_REVERSED],
        self::STATUS_REVERSED => [],
        self::STATUS_CANCELLED => [],
    ];

    /**
     * Parse a decimal rupee string or numeric value (e.g. "200.00", 1000) into integer paise.
     * Rejects negative values, NaN, and more than 2 fractional digits.
     */
    public static function rupeesToPaise(string|int|float $amount): int
    {
        if (is_int($amount)) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Monetary amount cannot be negative.');
            }
            return $amount * 100;
        }

        $str = is_float($amount)
            ? number_format($amount, 2, '.', '')
            : trim($amount);

        if (!preg_match('/^\d+(?:\.(\d{1,2}))?$/', $str, $m)) {
            throw new InvalidArgumentException('Invalid monetary format; expected non-negative decimal with up to 2 decimal places.');
        }

        $parts = explode('.', $str, 2);
        $rupees = (int) $parts[0];
        $paiseStr = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);

        return ($rupees * 100) + (int) $paiseStr;
    }

    /**
     * Parse percentage (0.00 to 100.00) into integer basis points (e.g. 10.00% -> 1000 bps).
     */
    public static function percentToBasisPoints(string|int|float $percent): int
    {
        $str = is_float($percent)
            ? number_format($percent, 2, '.', '')
            : trim((string) $percent);

        if (!preg_match('/^\d+(?:\.(\d{1,2}))?$/', $str)) {
            throw new InvalidArgumentException('Invalid commission percentage format.');
        }

        $parts = explode('.', $str, 2);
        $whole = (int) $parts[0];
        $frac  = (int) str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);
        $bps   = ($whole * 100) + $frac;

        if ($bps < 0 || $bps > 10000) {
            throw new InvalidArgumentException('Commission percentage must be between 0.00 and 100.00.');
        }

        return $bps;
    }

    /**
     * Format integer paise to canonical two-decimal string (e.g. 10050 -> "100.50").
     */
    public static function paiseToRupees(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs  = abs($paise);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /**
     * Format integer paise for Indian UI display (e.g. "₹1,250.00").
     */
    public static function formatInr(int $paise): string
    {
        return '₹' . number_format($paise / 100, 2, '.', ',');
    }

    /**
     * Determine whether a payment record is eligible to earn commission (§9.D, §19, §21).
     */
    public static function isPaymentEligible(array $payment): bool
    {
        $status       = strtolower(trim((string) ($payment['status'] ?? '')));
        $verification = strtolower(trim((string) ($payment['verification_status'] ?? '')));
        $refundStatus = strtolower(trim((string) ($payment['refund_status'] ?? 'none')));

        return $status === 'successful'
            && $verification === 'verified'
            && !in_array($refundStatus, ['completed'], true);
    }

    /**
     * Client business rule:
     * - Distributor commission is paid only once on first-time registration (never on 365-day renewals).
     * - If an onboarded Vendor registers a Member, commission goes to the Vendor, not the Distributor.
     * - Distributor commission applies only to eligible direct referrals (or direct Vendor registrations).
     */
    public static function isDistributorEligibleRegistration(array $payment, ?int $vendorId = null): bool
    {
        $regType = strtolower(trim((string) ($payment['registration_type'] ?? 'member_registration')));
        if (in_array($regType, ['renewal', 'card_renewal', 'member_renewal'], true)) {
            return false;
        }
        if (!empty($payment['is_renewal']) || !empty($payment['renewal_id'])) {
            return false;
        }
        $effectiveVendorId = ($vendorId !== null && $vendorId > 0)
            ? $vendorId
            : (!empty($payment['vendor_id']) && is_numeric((string) $payment['vendor_id']) ? (int) $payment['vendor_id'] : null);
        if ($regType !== 'vendor_registration' && $effectiveVendorId !== null && $effectiveVendorId > 0) {
            return false;
        }
        return true;
    }

    /**
     * Calculate exact commission in paise from approved base and percentage.
     * Uses half-up integer arithmetic: (basePaise * rateBps + 5000) / 10000.
     *
     * @return array{
     *   eligible: bool,
     *   reason: string,
     *   commissionable_paise: int,
     *   commission_paise: int,
     *   commission_rupees: string,
     *   rate_bps: int,
     *   rate_percent: string
     * }
     */
    public static function calculate(
        array $payment,
        string|int|float $commissionableBaseRupees,
        string|int|float $ratePercent
    ): array {
        $basePaise = self::rupeesToPaise($commissionableBaseRupees);
        $rateBps   = self::percentToBasisPoints($ratePercent);
        $rateStr   = sprintf('%d.%02d', intdiv($rateBps, 100), $rateBps % 100);

        if (!self::isPaymentEligible($payment)) {
            return [
                'eligible'             => false,
                'reason'               => 'Payment is not verified and successful.',
                'commissionable_paise' => $basePaise,
                'commission_paise'     => 0,
                'commission_rupees'    => '0.00',
                'rate_bps'             => $rateBps,
                'rate_percent'         => $rateStr,
            ];
        }

        if ($basePaise <= 0 || $rateBps === 0) {
            return [
                'eligible'             => true,
                'reason'               => 'Zero base or zero rate.',
                'commissionable_paise' => $basePaise,
                'commission_paise'     => 0,
                'commission_rupees'    => '0.00',
                'rate_bps'             => $rateBps,
                'rate_percent'         => $rateStr,
            ];
        }

        // Exact half-up rounding in integer arithmetic (no float rounding error).
        $commissionPaise = intdiv(($basePaise * $rateBps) + 5000, 10000);

        return [
            'eligible'             => true,
            'reason'               => 'Verified eligible transaction.',
            'commissionable_paise' => $basePaise,
            'commission_paise'     => $commissionPaise,
            'commission_rupees'    => self::paiseToRupees($commissionPaise),
            'rate_bps'             => $rateBps,
            'rate_percent'         => $rateStr,
        ];
    }

    /**
     * Deterministic unique key preventing duplicate commission rows on callback replay.
     */
    public static function buildIdempotencyKey(
        string $recipientType,
        int $recipientId,
        string $sourceType,
        int $sourceId
    ): string {
        $rtype = strtolower(trim($recipientType));
        $stype = strtolower(trim($sourceType));
        if (!in_array($rtype, ['distributor', 'vendor'], true)) {
            throw new InvalidArgumentException('Recipient type must be distributor or vendor.');
        }
        if ($recipientId <= 0 || $sourceId <= 0) {
            throw new InvalidArgumentException('Recipient ID and Source ID must be positive integers.');
        }
        return sprintf('%s:%d:%s:%d', $rtype, $recipientId, $stype, $sourceId);
    }

    /**
     * Validate Admin commission settlement transition (§21).
     */
    public static function canTransition(string $currentStatus, string $nextStatus): bool
    {
        $curr = strtolower(trim($currentStatus));
        $next = strtolower(trim($nextStatus));
        return isset(self::ALLOWED_TRANSITIONS[$curr])
            && in_array($next, self::ALLOWED_TRANSITIONS[$curr], true);
    }
}
