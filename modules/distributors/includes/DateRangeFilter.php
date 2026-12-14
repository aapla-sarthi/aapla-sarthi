<?php
/**
 * Date range validation & IST boundary resolver for Team E reports (§9.C).
 *
 * Supports: daily, weekly, monthly, yearly, custom (start_date..end_date), and all.
 * Never interpolates user input into SQL; returns normalized DateTime bounds for PDO parameters.
 */
declare(strict_types=1);

final class DateRangeFilter
{
    public const PRESETS = ['daily', 'weekly', 'monthly', 'yearly', 'custom', 'all'];
    public const TIMEZONE = 'Asia/Kolkata';

    /**
     * Resolve a requested preset and optional custom dates into strict SQL datetime bounds.
     *
     * @return array{
     *   valid: bool,
     *   preset: string,
     *   start_date: ?string,
     *   end_date: ?string,
     *   start_datetime: ?string,
     *   end_datetime: ?string,
     *   label: string,
     *   error: ?string
     * }
     */
    public static function resolve(
        string $preset = 'monthly',
        string $customStart = '',
        string $customEnd = '',
        ?DateTimeImmutable $now = null
    ): array {
        $tz = new DateTimeZone(self::TIMEZONE);
        $ref = $now ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);

        $normalized = strtolower(trim($preset));
        if (!in_array($normalized, self::PRESETS, true)) {
            return self::errorResult('monthly', 'Unsupported date filter selected.');
        }

        if ($normalized === 'all') {
            return [
                'valid'          => true,
                'preset'         => 'all',
                'start_date'     => null,
                'end_date'       => null,
                'start_datetime' => null,
                'end_datetime'   => null,
                'label'          => 'All Time',
                'error'          => null,
            ];
        }

        if ($normalized === 'daily') {
            $d = $ref->format('Y-m-d');
            return self::okResult('daily', $d, $d, 'Today (' . $ref->format('d M Y') . ')');
        }

        if ($normalized === 'weekly') {
            // Monday-to-Sunday ISO week in IST.
            $start = $ref->modify('monday this week');
            $end   = $ref->modify('sunday this week');
            return self::okResult(
                'weekly',
                $start->format('Y-m-d'),
                $end->format('Y-m-d'),
                'This Week (' . $start->format('d M') . ' – ' . $end->format('d M Y') . ')'
            );
        }

        if ($normalized === 'monthly') {
            $start = $ref->modify('first day of this month');
            $end   = $ref->modify('last day of this month');
            return self::okResult(
                'monthly',
                $start->format('Y-m-d'),
                $end->format('Y-m-d'),
                'This Month (' . $ref->format('F Y') . ')'
            );
        }

        if ($normalized === 'yearly') {
            $year = $ref->format('Y');
            return self::okResult(
                'yearly',
                $year . '-01-01',
                $year . '-12-31',
                'Year ' . $year
            );
        }

        // Custom range: both dates required and strictly validated as YYYY-MM-DD.
        $s = trim($customStart);
        $e = trim($customEnd);
        if ($s === '' || $e === '') {
            return self::errorResult('custom', 'Both Start Date and End Date are required for a Custom Date Range.');
        }

        $startObj = self::parseStrictDate($s, $tz);
        $endObj   = self::parseStrictDate($e, $tz);
        if ($startObj === null || $endObj === null) {
            return self::errorResult('custom', 'Invalid date provided. Use YYYY-MM-DD calendar dates.');
        }

        if ($startObj > $endObj) {
            return self::errorResult('custom', 'Start Date cannot be later than End Date.');
        }

        return self::okResult(
            'custom',
            $startObj->format('Y-m-d'),
            $endObj->format('Y-m-d'),
            $startObj->format('d M Y') . ' – ' . $endObj->format('d M Y')
        );
    }

    public static function parseStrictDate(string $input, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $input, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $input) {
            return null;
        }
        return $dt;
    }

    private static function okResult(string $preset, string $startDate, string $endDate, string $label): array
    {
        return [
            'valid'          => true,
            'preset'         => $preset,
            'start_date'     => $startDate,
            'end_date'       => $endDate,
            'start_datetime' => $startDate . ' 00:00:00',
            'end_datetime'   => $endDate . ' 23:59:59',
            'label'          => $label,
            'error'          => null,
        ];
    }

    private static function errorResult(string $preset, string $message): array
    {
        return [
            'valid'          => false,
            'preset'         => $preset,
            'start_date'     => null,
            'end_date'       => null,
            'start_datetime' => null,
            'end_datetime'   => null,
            'label'          => 'Invalid Date Range',
            'error'          => $message,
        ];
    }
}
