<?php
/**
 * Central Commission Calculator (Integer Paise & Basis Points)
 *
 * Uses exact integer arithmetic (no floating-point currency drift) with half-up rounding:
 *   commission_paise = intdiv((base_paise * rate_bps) + 5000, 10000)
 * where 1000 bps = 10.00% and 2000 bps = 20.00%.
 */
declare(strict_types=1);

namespace AaplaSarthi\Commission;

use InvalidArgumentException;

final class CommissionCalculator
{
    public static function rupeesToPaise(string|int|float $amount): int
    {
        if (is_int($amount)) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Monetary amount cannot be negative.');
            }
            return $amount * 100;
        }
        $str = is_float($amount) ? number_format($amount, 2, '.', '') : trim($amount);
        if (!preg_match('/^\d+(?:\.(\d{1,2}))?$/', $str)) {
            throw new InvalidArgumentException('Invalid monetary format.');
        }
        $parts = explode('.', $str, 2);
        return ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);
    }

    public static function percentToBasisPoints(string|int|float $percent): int
    {
        $str = is_float($percent) ? number_format($percent, 2, '.', '') : trim((string) $percent);
        if (!preg_match('/^\d{1,3}(?:\.(\d{1,2}))?$/', $str)) {
            throw new InvalidArgumentException('Invalid percentage format.');
        }
        $parts = explode('.', $str, 2);
        $bps = ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);
        if ($bps < 0 || $bps > 10000) {
            throw new InvalidArgumentException('Percentage must be between 0.00 and 100.00.');
        }
        return $bps;
    }

    public static function paiseToRupees(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /**
     * Calculate exact commission using integer paise and basis points (half-up).
     *
     * @return array{base_paise: int, rate_bps: int, rate_percent: string, commission_paise: int, commission_rupees: string}
     */
    public static function calculate(string|int|float $baseRupees, string|int|float $ratePercent): array
    {
        $basePaise = self::rupeesToPaise($baseRupees);
        $rateBps = self::percentToBasisPoints($ratePercent);
        $commissionPaise = $basePaise > 0 && $rateBps > 0
            ? intdiv(($basePaise * $rateBps) + 5000, 10000)
            : 0;

        return [
            'base_paise'        => $basePaise,
            'rate_bps'          => $rateBps,
            'rate_percent'      => self::paiseToRupees($rateBps),
            'commission_paise'  => $commissionPaise,
            'commission_rupees' => self::paiseToRupees($commissionPaise),
        ];
    }
}
