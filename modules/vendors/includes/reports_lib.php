<?php
declare(strict_types=1);

/**
 * Aapla Sarthi — Team F (Member 8)
 * Vendor Reporting Engine & CSV Security Helper Library
 *
 * Security Guarantees:
 * - Vendor authentication enforced via config/auth.php (require_role(['vendor'])).
 * - Vendor identity resolved strictly from session user_id -> vendors.id (never GET/POST).
 * - All SQL queries use PDO prepared statements (safe under ATTR_EMULATE_PREPARES=false).
 * - CSV cells are protected against formula/DDE injection (OWASP CWE-1236).
 */

require_once __DIR__ . '/../../../config/auth.php';
require_once __DIR__ . '/../../../config/db.php';
require_once __DIR__ . '/../../../config/security.php';
prevent_direct_file_access(__FILE__);

const VENDOR_REPORT_PERIODS = ['daily', 'weekly', 'monthly', 'yearly', 'custom', 'all'];
const VENDOR_REPORT_STATUSES = ['all', 'successful', 'pending', 'failed', 'cancelled', 'refunded'];
const VENDOR_REPORT_CARDS = ['all', 'health', 'gold', 'none'];
const VENDOR_REPORT_PAYMENT_METHODS = ['all', 'cash', 'online'];

function vendor_report_payment_method_label(?string $method, ?string $gateway): string
{
    $m = strtolower(trim((string) ($method ?? '')));
    $g = strtolower(trim((string) ($gateway ?? '')));
    if ($m === 'cash' || $g === 'vendor_cash' || $g === 'cash') {
        return 'Cash';
    }
    if ($m !== '') {
        return ucfirst($m);
    }
    if ($g !== '') {
        return str_starts_with($g, 'razorpay') ? 'Razorpay' : ucfirst($g);
    }
    return '—';
}

/**
 * Authenticate the current request as an approved, active Authorised Vendor.
 * Never accepts vendor_id from URL or POST inputs.
 *
 * @return array<string, mixed>
 */
function require_authenticated_vendor(PDO $pdo): array
{
    $loginTarget = is_file(__DIR__ . '/../login.php') ? 'login.php' : null;
    require_role(['vendor'], $loginTarget);

    $userId = current_user_id();
    if ($userId === null || !is_numeric((string) $userId) || (int) $userId <= 0) {
        deny_unauthorized_access(401, 'Invalid authenticated vendor session.', $loginTarget);
    }

    $stmt = $pdo->prepare(
        'SELECT
           v.id,
           v.user_id,
           v.vendor_code,
           v.business_name,
           v.business_category,
           v.contact_person,
           v.contact_number,
           v.email,
           v.pincode,
           v.approval_status,
           v.activation_status,
           u.status AS user_status
         FROM vendors v
         INNER JOIN users u ON u.id = v.user_id
         WHERE v.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([(int) $userId]);
    $vendor = $stmt->fetch();

    if (!$vendor) {
        deny_unauthorized_access(403, 'Authorised Vendor profile not found for this account.');
    }

    if (
        $vendor['user_status'] !== 'active'
        || $vendor['approval_status'] !== 'approved'
        || $vendor['activation_status'] !== 'active'
    ) {
        deny_unauthorized_access(
            403,
            'Your Authorised Vendor account is currently '
            . (string) $vendor['approval_status'] . ' / ' . (string) $vendor['activation_status'] . '.'
        );
    }

    return $vendor;
}

/**
 * Validate YYYY-MM-DD date string strictly.
 */
function parse_strict_ymd(string $value): ?DateTimeImmutable
{
    $trimmed = trim($value);
    if ($trimmed === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
    if ($dt === false || $dt->format('Y-m-d') !== $trimmed) {
        return null;
    }
    return $dt;
}

/**
 * Resolve and validate date filters for daily, weekly, monthly, yearly, custom, and all periods.
 * Rejects invalid or inverted custom date ranges explicitly.
 *
 * @return array{
 *   valid: bool,
 *   period: string,
 *   start: ?string,
 *   end: ?string,
 *   from_input: string,
 *   to_input: string,
 *   label: string,
 *   error: ?string
 * }
 */
function resolve_vendor_report_range(string $periodInput, string $fromInput = '', string $toInput = ''): array
{
    $period = strtolower(trim($periodInput));
    if (!in_array($period, VENDOR_REPORT_PERIODS, true)) {
        $period = 'monthly';
    }

    $today = new DateTimeImmutable('today');
    $fromTrimmed = trim($fromInput);
    $toTrimmed = trim($toInput);

    switch ($period) {
        case 'daily':
            $startDt = $today;
            $endDt = $today->setTime(23, 59, 59);
            return [
                'valid' => true,
                'period' => 'daily',
                'start' => $startDt->format('Y-m-d H:i:s'),
                'end' => $endDt->format('Y-m-d H:i:s'),
                'from_input' => $startDt->format('Y-m-d'),
                'to_input' => $endDt->format('Y-m-d'),
                'label' => 'Daily (' . $startDt->format('d M Y') . ')',
                'error' => null,
            ];

        case 'weekly':
            $startDt = $today->modify('-6 days');
            $endDt = $today->setTime(23, 59, 59);
            return [
                'valid' => true,
                'period' => 'weekly',
                'start' => $startDt->format('Y-m-d H:i:s'),
                'end' => $endDt->format('Y-m-d H:i:s'),
                'from_input' => $startDt->format('Y-m-d'),
                'to_input' => $endDt->format('Y-m-d'),
                'label' => 'Weekly (' . $startDt->format('d M Y') . ' – ' . $endDt->format('d M Y') . ')',
                'error' => null,
            ];

        case 'yearly':
            $year = (int) $today->format('Y');
            $startDt = $today->setDate($year, 1, 1);
            $endDt = $today->setDate($year, 12, 31)->setTime(23, 59, 59);
            return [
                'valid' => true,
                'period' => 'yearly',
                'start' => $startDt->format('Y-m-d H:i:s'),
                'end' => $endDt->format('Y-m-d H:i:s'),
                'from_input' => $startDt->format('Y-m-d'),
                'to_input' => $endDt->format('Y-m-d'),
                'label' => 'Yearly (' . $year . ')',
                'error' => null,
            ];

        case 'all':
            return [
                'valid' => true,
                'period' => 'all',
                'start' => null,
                'end' => null,
                'from_input' => '',
                'to_input' => '',
                'label' => 'All Time',
                'error' => null,
            ];

        case 'custom':
            $validFrom = parse_strict_ymd($fromTrimmed);
            $validTo = parse_strict_ymd($toTrimmed);

            if ($validFrom === null || $validTo === null) {
                return [
                    'valid' => false,
                    'period' => 'custom',
                    'start' => null,
                    'end' => null,
                    'from_input' => $fromTrimmed,
                    'to_input' => $toTrimmed,
                    'label' => 'Custom Range (Invalid)',
                    'error' => 'Please provide valid Start Date and End Date in YYYY-MM-DD format.',
                ];
            }

            if ($validFrom > $validTo) {
                return [
                    'valid' => false,
                    'period' => 'custom',
                    'start' => null,
                    'end' => null,
                    'from_input' => $fromTrimmed,
                    'to_input' => $toTrimmed,
                    'label' => 'Custom Range (Invalid)',
                    'error' => 'Invalid custom date range: Start Date cannot be later than End Date.',
                ];
            }

            $endDt = $validTo->setTime(23, 59, 59);
            return [
                'valid' => true,
                'period' => 'custom',
                'start' => $validFrom->format('Y-m-d H:i:s'),
                'end' => $endDt->format('Y-m-d H:i:s'),
                'from_input' => $validFrom->format('Y-m-d'),
                'to_input' => $validTo->format('Y-m-d'),
                'label' => 'Custom (' . $validFrom->format('d M Y') . ' – ' . $validTo->format('d M Y') . ')',
                'error' => null,
            ];

        default: // monthly
            $startDt = $today->modify('first day of this month');
            $endDt = $today->modify('last day of this month')->setTime(23, 59, 59);
            return [
                'valid' => true,
                'period' => 'monthly',
                'start' => $startDt->format('Y-m-d H:i:s'),
                'end' => $endDt->format('Y-m-d H:i:s'),
                'from_input' => $startDt->format('Y-m-d'),
                'to_input' => $endDt->format('Y-m-d'),
                'label' => 'Monthly (' . $startDt->format('M Y') . ')',
                'error' => null,
            ];
    }
}

/**
 * Sanitize and normalize report filter inputs.
 *
 * @return array{
 *   range: array<string, mixed>,
 *   status: string,
 *   card_type: string,
 *   search: string
 * }
 */
function parse_vendor_report_filters(array $query): array
{
    $period = is_string($query['period'] ?? null) ? $query['period'] : 'monthly';
    $from = is_string($query['from'] ?? null) ? $query['from'] : '';
    $to = is_string($query['to'] ?? null) ? $query['to'] : '';

    $range = resolve_vendor_report_range($period, $from, $to);

    $status = strtolower(trim((string) ($query['status'] ?? 'all')));
    if (!in_array($status, VENDOR_REPORT_STATUSES, true)) {
        $status = 'all';
    }

    $cardType = strtolower(trim((string) ($query['card_type'] ?? 'all')));
    if (!in_array($cardType, VENDOR_REPORT_CARDS, true)) {
        $cardType = 'all';
    }

    $paymentMethod = strtolower(trim((string) ($query['payment_method'] ?? 'all')));
    if (!in_array($paymentMethod, VENDOR_REPORT_PAYMENT_METHODS, true)) {
        $paymentMethod = 'all';
    }

    $search = trim((string) ($query['q'] ?? ''));
    if (mb_strlen($search) > 100) {
        $search = mb_substr($search, 0, 100);
    }

    return [
        'range' => $range,
        'status' => $status,
        'card_type' => $cardType,
        'payment_method' => $paymentMethod,
        'search' => $search,
    ];
}

/**
 * Escape LIKE wildcards safely for PDO LIKE clauses using '!' escape char.
 */
function vendor_report_escape_like(string $term): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
}

/**
 * Build shared SQL FROM/JOIN/WHERE clauses strictly scoped to $vendorId.
 *
 * @return array{from: string, where: string, params: array<int, mixed>}
 */
function build_vendor_report_sql_parts(int $vendorId, array $filters): array
{
    $from = '
        FROM member_registrations mr
        INNER JOIN members m ON m.id = mr.member_id
        LEFT JOIN payments p ON p.id = (
            SELECT p2.id
            FROM payments p2
            WHERE p2.registration_id = mr.id
            ORDER BY p2.id DESC
            LIMIT 1
        )
        LEFT JOIN commission_ledger cl ON cl.id = (
            SELECT cl2.id
            FROM commission_ledger cl2
            WHERE cl2.recipient_type = "vendor"
              AND cl2.vendor_id = ?
              AND (
                cl2.source_registration_id = mr.id
                OR EXISTS (
                  SELECT 1
                  FROM payments px
                  WHERE px.registration_id = mr.id
                    AND px.id = cl2.source_payment_id
                )
              )
            ORDER BY cl2.id DESC
            LIMIT 1
        )
    ';

    $params = [$vendorId, $vendorId, $vendorId];
    $where = ['mr.vendor_id = ?', '(m.vendor_id = ? OR m.vendor_id IS NULL)'];

    $range = $filters['range'];
    if (!empty($range['start'])) {
        $where[] = 'COALESCE(cl.calculation_date, mr.registration_date) >= ?';
        $params[] = $range['start'];
    }
    if (!empty($range['end'])) {
        $where[] = 'COALESCE(cl.calculation_date, mr.registration_date) <= ?';
        $params[] = $range['end'];
    }

    if ($filters['status'] !== 'all') {
        $where[] = 'mr.status = ?';
        $params[] = $filters['status'];
    }

    if ($filters['card_type'] !== 'all') {
        $where[] = 'mr.card_type = ?';
        $params[] = $filters['card_type'];
    }

    $pmFilter = (string) ($filters['payment_method'] ?? 'all');
    if ($pmFilter === 'cash') {
        $where[] = '(p.payment_method = "cash" OR p.gateway = "vendor_cash")';
    } elseif ($pmFilter === 'online') {
        $where[] = 'p.id IS NOT NULL AND COALESCE(p.payment_method, "") <> "cash" AND COALESCE(p.gateway, "") <> "vendor_cash"';
    }

    if ($filters['search'] !== '') {
        $like = '%' . vendor_report_escape_like($filters['search']) . '%';
        $where[] = '(m.full_name LIKE ? ESCAPE "!" OR m.member_code LIKE ? ESCAPE "!" OR COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT("REG-", mr.id)) LIKE ? ESCAPE "!")';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    return [
        'from' => $from,
        'where' => ' WHERE ' . implode(' AND ', $where),
        'params' => $params,
    ];
}

/**
 * Fetch summary counts and financial totals for the authenticated vendor only.
 *
 * @return array{
 *   total_records: int,
 *   approved_count: int,
 *   pending_count: int,
 *   rejected_count: int,
 *   total_revenue: float,
 *   total_commission: float,
 *   commission_paid: float,
 *   commission_pending: float
 * }
 */
function fetch_vendor_report_summary(PDO $pdo, int $vendorId, array $filters): array
{
    $sqlParts = build_vendor_report_sql_parts($vendorId, $filters);

    $sql = '
        SELECT
            COUNT(*) AS total_records,
            COALESCE(SUM(CASE WHEN mr.status = "successful" THEN 1 ELSE 0 END), 0) AS approved_count,
            COALESCE(SUM(CASE WHEN mr.status = "pending" THEN 1 ELSE 0 END), 0) AS pending_count,
            COALESCE(SUM(CASE WHEN mr.status IN ("failed", "cancelled", "refunded") THEN 1 ELSE 0 END), 0) AS rejected_count,
            COALESCE(SUM(CASE WHEN mr.status = "successful" AND mr.card_type IN ("health", "gold") THEN 1 ELSE 0 END), 0) AS paid_card_conversions,
            COALESCE(SUM(CASE WHEN mr.status = "successful" AND mr.card_type = "health" THEN 1 ELSE 0 END), 0) AS health_conversions,
            COALESCE(SUM(CASE WHEN mr.status = "successful" AND mr.card_type = "gold" THEN 1 ELSE 0 END), 0) AS gold_conversions,
            COALESCE(SUM(CASE WHEN mr.status = "successful" AND mr.card_type = "none" THEN 1 ELSE 0 END), 0) AS awareness_conversions,
            COALESCE(SUM(CASE WHEN mr.status = "successful" THEN COALESCE(cl.commissionable_amount, mr.amount) ELSE 0.00 END), 0.00) AS total_revenue,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> "cancelled" AND mr.status <> "refunded" AND COALESCE(p.status, "") <> "refunded" THEN cl.commission_amount ELSE 0.00 END), 0.00) AS total_commission,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> "cancelled" AND mr.status <> "refunded" AND COALESCE(p.status, "") <> "refunded" THEN cl.paid_amount ELSE 0.00 END), 0.00) AS commission_paid,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> "cancelled" AND mr.status <> "refunded" AND COALESCE(p.status, "") <> "refunded" THEN cl.pending_amount ELSE 0.00 END), 0.00) AS commission_pending
        ' . $sqlParts['from'] . $sqlParts['where'];

    $stmt = $pdo->prepare($sql);
    $stmt->execute($sqlParts['params']);
    $row = $stmt->fetch() ?: [];

    $totalRecords = (int) ($row['total_records'] ?? 0);
    $approvedCount = (int) ($row['approved_count'] ?? 0);
    $totalCommission = round((float) ($row['total_commission'] ?? 0.00), 2);
    $conversionRate = $totalRecords > 0 ? round(($approvedCount / $totalRecords) * 100.0, 1) : 0.0;
    $avgCommission = $approvedCount > 0 ? round($totalCommission / $approvedCount, 2) : 0.00;

    return [
        'total_records'         => $totalRecords,
        'approved_count'        => $approvedCount,
        'pending_count'         => (int) ($row['pending_count'] ?? 0),
        'rejected_count'        => (int) ($row['rejected_count'] ?? 0),
        'conversion_rate'       => $conversionRate,
        'paid_card_conversions' => (int) ($row['paid_card_conversions'] ?? 0),
        'health_conversions'    => (int) ($row['health_conversions'] ?? 0),
        'gold_conversions'      => (int) ($row['gold_conversions'] ?? 0),
        'awareness_conversions' => (int) ($row['awareness_conversions'] ?? 0),
        'total_revenue'         => round((float) ($row['total_revenue'] ?? 0.00), 2),
        'total_commission'      => $totalCommission,
        'commission_paid'       => round((float) ($row['commission_paid'] ?? 0.00), 2),
        'commission_pending'    => round((float) ($row['commission_pending'] ?? 0.00), 2),
        'avg_commission'        => $avgCommission,
    ];
}

/**
 * Fetch date-wise aggregated reporting summary rows (conversion volume & commission earnings)
 * for the authenticated vendor only (used for filtered reporting CSV export).
 *
 * @return array<int, array<string, mixed>>
 */
function fetch_vendor_reporting_summary_rows(PDO $pdo, int $vendorId, array $filters): array
{
    $sqlParts = build_vendor_report_sql_parts($vendorId, $filters);
    $groupByMonth = in_array($filters['range']['period'], ['yearly', 'all'], true);
    $dateExpr = $groupByMonth
        ? 'DATE_FORMAT(COALESCE(cl.calculation_date, mr.registration_date), "%Y-%m")'
        : 'DATE(COALESCE(cl.calculation_date, mr.registration_date))';

    $sql = "
        SELECT
            {$dateExpr} AS period_key,
            COUNT(*) AS total_enrolments,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' THEN 1 ELSE 0 END), 0) AS successful_conversions,
            COALESCE(SUM(CASE WHEN mr.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
            COALESCE(SUM(CASE WHEN mr.status IN ('failed', 'cancelled', 'refunded') THEN 1 ELSE 0 END), 0) AS rejected_count,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' AND mr.card_type = 'health' THEN 1 ELSE 0 END), 0) AS health_cards,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' AND mr.card_type = 'gold' THEN 1 ELSE 0 END), 0) AS gold_cards,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' AND mr.card_type = 'none' THEN 1 ELSE 0 END), 0) AS awareness_count,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' THEN COALESCE(cl.commissionable_amount, mr.amount) ELSE 0.00 END), 0.00) AS total_revenue,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> 'cancelled' AND mr.status <> 'refunded' AND COALESCE(p.status, '') <> 'refunded' THEN cl.commission_amount ELSE 0.00 END), 0.00) AS total_commission,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> 'cancelled' AND mr.status <> 'refunded' AND COALESCE(p.status, '') <> 'refunded' THEN cl.paid_amount ELSE 0.00 END), 0.00) AS commission_paid,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> 'cancelled' AND mr.status <> 'refunded' AND COALESCE(p.status, '') <> 'refunded' THEN cl.pending_amount ELSE 0.00 END), 0.00) AS commission_pending
        {$sqlParts['from']}
        {$sqlParts['where']}
        GROUP BY {$dateExpr}
        ORDER BY period_key DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($sqlParts['params']);
    return $stmt->fetchAll();
}

/**
 * Decide whether the trend chart buckets by month instead of by day.
 *
 * Daily buckets are only used when the range fits in the chart's 31-bucket cap.
 * Yearly / all-time ranges, and custom ranges longer than 31 days, are bucketed by month
 * so the chart always covers the whole selected range.
 *
 * @param array<string, mixed> $range Range array from resolve_vendor_report_range().
 */
function vendor_report_chart_groups_by_month(array $range): bool
{
    $period = (string) ($range['period'] ?? '');
    if (in_array($period, ['yearly', 'all'], true)) {
        return true;
    }
    if ($period === 'custom' && !empty($range['start']) && !empty($range['end'])) {
        try {
            $days = (new DateTimeImmutable((string) $range['start']))
                ->diff(new DateTimeImmutable((string) $range['end']))
                ->days;
            return $days >= 31; // 32+ calendar days
        } catch (Throwable $e) {
            return false;
        }
    }
    return false;
}

/**
 * Fetch date-wise chart series and card mix breakdown for the authenticated vendor only.
 *
 * @return array{
 *   trend: array<int, array{date_key: string, label: string, total_count: int, total_revenue: float, total_commission: float}>,
 *   card_mix: array{health: int, gold: int, none: int}
 * }
 */
function fetch_vendor_report_charts(PDO $pdo, int $vendorId, array $filters): array
{
    $sqlParts = build_vendor_report_sql_parts($vendorId, $filters);
    $groupByMonth = vendor_report_chart_groups_by_month($filters['range']);
    $maxBuckets = $groupByMonth ? 60 : 31;
    $dateExpr = $groupByMonth
        ? 'DATE_FORMAT(COALESCE(cl.calculation_date, mr.registration_date), "%Y-%m")'
        : 'DATE(COALESCE(cl.calculation_date, mr.registration_date))';

    // Newest buckets first so the LIMIT can never cut off the most recent activity;
    // the rows are flipped back to chronological order below.
    $trendSql = "
        SELECT
            {$dateExpr} AS date_key,
            COUNT(*) AS total_count,
            COALESCE(SUM(CASE WHEN mr.status = 'successful' THEN COALESCE(cl.commissionable_amount, mr.amount) ELSE 0.00 END), 0.00) AS total_revenue,
            COALESCE(SUM(CASE WHEN cl.id IS NOT NULL AND cl.status <> 'cancelled' AND mr.status <> 'refunded' AND COALESCE(p.status, '') <> 'refunded' THEN cl.commission_amount ELSE 0.00 END), 0.00) AS total_commission
        {$sqlParts['from']}
        {$sqlParts['where']}
        GROUP BY {$dateExpr}
        ORDER BY date_key DESC
        LIMIT {$maxBuckets}
    ";

    $trendStmt = $pdo->prepare($trendSql);
    $trendStmt->execute($sqlParts['params']);
    $trendRaw = array_reverse($trendStmt->fetchAll());

    $trend = [];
    foreach ($trendRaw as $item) {
        $key = (string) $item['date_key'];
        $label = $groupByMonth
            ? date('M Y', strtotime($key . '-01'))
            : date('d M', strtotime($key));
        $trend[] = [
            'date_key' => $key,
            'label' => $label,
            'total_count' => (int) $item['total_count'],
            'total_revenue' => round((float) $item['total_revenue'], 2),
            'total_commission' => round((float) $item['total_commission'], 2),
        ];
    }

    $cardSql = '
        SELECT
            mr.card_type,
            COUNT(*) AS card_count
        ' . $sqlParts['from'] . $sqlParts['where'] . '
        GROUP BY mr.card_type
    ';
    $cardStmt = $pdo->prepare($cardSql);
    $cardStmt->execute($sqlParts['params']);

    $cardMix = ['health' => 0, 'gold' => 0, 'none' => 0];
    foreach ($cardStmt->fetchAll() as $row) {
        $type = (string) ($row['card_type'] ?? '');
        if (array_key_exists($type, $cardMix)) {
            $cardMix[$type] = (int) $row['card_count'];
        }
    }

    return [
        'trend' => $trend,
        'card_mix' => $cardMix,
    ];
}

/**
 * Fetch 12-column vendor report rows (paginated or full export) scoped strictly to $vendorId.
 *
 * @return array<int, array<string, mixed>>
 */
function fetch_vendor_report_rows(
    PDO $pdo,
    int $vendorId,
    array $filters,
    ?int $limit = null,
    int $offset = 0
): array {
    $sqlParts = build_vendor_report_sql_parts($vendorId, $filters);

    $sql = '
        SELECT
            COALESCE(cl.calculation_date, mr.registration_date) AS report_date,
            COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT("REG-", mr.id)) AS transaction_id,
            m.full_name AS member_name,
            m.member_code AS member_code,
            mr.card_type AS card_type,
            mr.amount AS registration_amount,
            COALESCE(cl.commissionable_amount, IF(mr.status = "successful", mr.amount, 0.00)) AS member_revenue,
            COALESCE(cl.commission_percent, 0.00) AS commission_percent,
            CASE WHEN cl.status = "cancelled" OR mr.status = "refunded" OR COALESCE(p.status, "") = "refunded" THEN 0.00 ELSE COALESCE(cl.commission_amount, 0.00) END AS total_commission,
            CASE WHEN cl.status = "cancelled" OR mr.status = "refunded" OR COALESCE(p.status, "") = "refunded" THEN 0.00 ELSE COALESCE(cl.paid_amount, 0.00) END AS commission_paid,
            CASE WHEN cl.status = "cancelled" OR mr.status = "refunded" OR COALESCE(p.status, "") = "refunded" THEN 0.00 ELSE COALESCE(cl.pending_amount, 0.00) END AS commission_pending,
            COALESCE(cl.payment_status, p.status, mr.status) AS payment_status,
            p.payment_method AS payment_method,
            p.gateway AS payment_gateway,
            mr.status AS registration_status,
            m.status AS member_status,
            p.verification_status AS verification_status
        ' . $sqlParts['from'] . $sqlParts['where'] . '
        ORDER BY COALESCE(cl.calculation_date, mr.registration_date) DESC, mr.id DESC';

    $params = $sqlParts['params'];
    if ($limit !== null) {
        $sql .= ' LIMIT ? OFFSET ?';
        $params[] = max(1, $limit);
        $params[] = max(0, $offset);
    }

    $stmt = $pdo->prepare($sql);
    foreach ($params as $index => $value) {
        $paramType = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue($index + 1, $value, $paramType);
    }
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * Neutralize CSV / Spreadsheet Formula Injection (OWASP CWE-1236).
 *
 * Any field starting with '=', '+', '-', '@', Tab (0x09), CR (0x0D), LF (0x0A),
 * or leading whitespace followed by a formula trigger character is prefixed with
 * a single quote (') so Excel, LibreOffice Calc, and Google Sheets treat it strictly
 * as literal text. Multi-line cells also neutralize embedded line starts.
 */
if (!function_exists('sanitize_csv_cell')) {
    function sanitize_csv_cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $text = (string) $value;
        if ($text === '' || preg_match('/^-?\d+(?:\.\d+)?$/D', $text) === 1) {
            return $text;
        }
        if (preg_match('/^\'(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
            $rest = substr($text, 1);
            return "'" . (preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $rest) ?? $rest);
        }
        $text = preg_replace('/([^\r\n][\r\n]+)([\x00-\x20\s\p{Cf}]*[=+\-@])/u', "$1'$2", $text) ?? $text;
        if (preg_match('/^(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $text) === 1) {
            return "'" . $text;
        }
        return $text;
    }
}