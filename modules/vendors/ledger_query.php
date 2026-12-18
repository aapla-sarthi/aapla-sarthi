<?php
/**
 * Aapla Sarthi - Team F (Member 1)
 * Centralized, IDOR-Safe SQL Query Layer for Authorised Vendors
 *
 * Security Guarantee:
 * - Every function resolves vendor_id strictly from the authenticated session
 *   (users.id -> vendors.id). Never accepts vendor_id from GET/POST.
 * - Uses PDO prepared statements exclusively.
 *
 * Consumers:
 * - Member 6 (dashboard.php)   : get_vendor_dashboard_kpis()
 * - Member 7 (members.php)     : get_vendor_members_paginated()
 * - Member 7 (ledger.php)      : get_vendor_ledger_paginated()
 * - Member 8 (reports.php,
 *             export_csv.php)  : get_vendor_ledger_for_export(), get_vendor_report_summary()
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
prevent_direct_file_access(__FILE__);

/**
 * Resolve the authenticated vendor's primary key (vendors.id) from the session.
 * Terminates with HTTP 403 if the user is not an approved, active vendor.
 */
function get_authenticated_vendor_id(PDO $pdo): int
{
    require_role(['vendor']);

    $userId = current_user_id();
    if ($userId === null) {
        deny_unauthorized_access(401, 'Authentication required.');
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM vendors
        WHERE user_id = :user_id
          AND approval_status = 'approved'
          AND activation_status = 'active'
        LIMIT 1
    ");
    $stmt->execute([':user_id' => (int) $userId]);
    $vendorId = $stmt->fetchColumn();

    if ($vendorId === false) {
        deny_unauthorized_access(403, 'Active vendor profile not found for this account.');
    }

    return (int) $vendorId;
}

/**
 * Fetch the full authenticated vendor profile record safely from session identity.
 * Used by vendor portal pages (ledger.php, reports.php, profile.php).
 */
function get_authenticated_vendor_record(PDO $pdo): array
{
    $vendorId = get_authenticated_vendor_id($pdo);
    $stmt = $pdo->prepare('SELECT * FROM vendors WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $vendorId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        deny_unauthorized_access(403, 'Vendor record could not be loaded.');
    }
    return $row;
}

/**
 * Build reusable SQL date-range boundaries for:
 * daily | weekly | monthly | yearly | custom | all
 *
 * @return array{start: ?string, end: ?string}
 */
function resolve_date_filter_range(
    string $period = 'all',
    ?string $customStart = null,
    ?string $customEnd = null
): array {
    $period = strtolower(trim($period));

    return match ($period) {
        'daily'   => [
            'start' => date('Y-m-d 00:00:00'),
            'end'   => date('Y-m-d 23:59:59'),
        ],
        'weekly'  => [
            'start' => date('Y-m-d 00:00:00', strtotime('monday this week')),
            'end'   => date('Y-m-d 23:59:59', strtotime('sunday this week')),
        ],
        'monthly' => [
            'start' => date('Y-m-01 00:00:00'),
            'end'   => date('Y-m-t 23:59:59'),
        ],
        'yearly'  => [
            'start' => date('Y-01-01 00:00:00'),
            'end'   => date('Y-12-31 23:59:59'),
        ],
        'custom'  => [
            'start' => ($customStart !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customStart))
                ? $customStart . ' 00:00:00'
                : null,
            'end'   => ($customEnd !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customEnd))
                ? $customEnd . ' 23:59:59'
                : null,
        ],
        default   => ['start' => null, 'end' => null],
    };
}

/**
 * Member 6 (dashboard.php):
 * Fetch all 9 real-time KPIs bound strictly to the logged-in vendor.
 *
 * @return array{
 *   daily_members: int,
 *   weekly_members: int,
 *   monthly_members: int,
 *   yearly_members: int,
 *   total_members: int,
 *   total_member_revenue: float,
 *   total_commission: float,
 *   commission_paid: float,
 *   commission_pending: float
 * }
 */
function get_vendor_dashboard_kpis(PDO $pdo): array
{
    $vendorId = get_authenticated_vendor_id($pdo);

    // 1. Member registration counts & revenue (successful registrations only)
    $memberSql = "
        SELECT
            SUM(CASE WHEN DATE(registration_date) = CURDATE() THEN 1 ELSE 0 END) AS daily_members,
            SUM(CASE WHEN YEARWEEK(registration_date, 1) = YEARWEEK(CURDATE(), 1) THEN 1 ELSE 0 END) AS weekly_members,
            SUM(CASE WHEN YEAR(registration_date) = YEAR(CURDATE()) AND MONTH(registration_date) = MONTH(CURDATE()) THEN 1 ELSE 0 END) AS monthly_members,
            SUM(CASE WHEN YEAR(registration_date) = YEAR(CURDATE()) THEN 1 ELSE 0 END) AS yearly_members,
            COUNT(id) AS total_members,
            COALESCE(SUM(amount), 0.00) AS total_member_revenue
        FROM member_registrations
        WHERE vendor_id = :vendor_id
          AND status = 'successful'
    ";
    $mStmt = $pdo->prepare($memberSql);
    $mStmt->execute([':vendor_id' => $vendorId]);
    $mRow = $mStmt->fetch() ?: [];

    // 2. Commission totals (excluding cancelled/reversed entries)
    $commSql = "
        SELECT
            COALESCE(SUM(commission_amount), 0.00) AS total_commission,
            COALESCE(SUM(paid_amount), 0.00) AS commission_paid,
            COALESCE(SUM(pending_amount), 0.00) AS commission_pending
        FROM commission_ledger
        WHERE recipient_type = 'vendor'
          AND vendor_id = :vendor_id
          AND status <> 'cancelled'
    ";
    $cStmt = $pdo->prepare($commSql);
    $cStmt->execute([':vendor_id' => $vendorId]);
    $cRow = $cStmt->fetch() ?: [];

    return [
        'daily_members'        => (int) ($mRow['daily_members'] ?? 0),
        'weekly_members'       => (int) ($mRow['weekly_members'] ?? 0),
        'monthly_members'      => (int) ($mRow['monthly_members'] ?? 0),
        'yearly_members'       => (int) ($mRow['yearly_members'] ?? 0),
        'total_members'        => (int) ($mRow['total_members'] ?? 0),
        'total_member_revenue' => round((float) ($mRow['total_member_revenue'] ?? 0.00), 2),
        'total_commission'     => round((float) ($cRow['total_commission'] ?? 0.00), 2),
        'commission_paid'      => round((float) ($cRow['commission_paid'] ?? 0.00), 2),
        'commission_pending'   => round((float) ($cRow['commission_pending'] ?? 0.00), 2),
    ];
}

/**
 * Member 7 (members.php):
 * Server-side paginated list of members registered under the logged-in vendor.
 *
 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
 */
function get_vendor_members_paginated(
    PDO $pdo,
    int $page = 1,
    int $perPage = 15,
    string $search = ''
): array {
    $vendorId = get_authenticated_vendor_id($pdo);
    $page = max(1, $page);
    $perPage = max(1, min(100, $perPage));
    $offset = ($page - 1) * $perPage;

    $where = "WHERE m.vendor_id = :vendor_id";
    $params = [':vendor_id' => $vendorId];

    $search = trim($search);
    if ($search !== '') {
        $where .= " AND (m.full_name LIKE :q_name OR m.member_code LIKE :q_code OR m.mobile LIKE :q_mobile)";
        $like = '%' . $search . '%';
        $params[':q_name'] = $like;
        $params[':q_code'] = $like;
        $params[':q_mobile'] = $like;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM members m {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $dataSql = "
        SELECT
            m.id,
            m.member_code,
            m.full_name,
            m.mobile,
            m.email,
            m.pincode,
            m.status AS member_status,
            m.registered_at,
            mr.card_type,
            mr.amount AS registration_amount,
            mr.status AS registration_status,
            mc.card_number,
            mc.status AS card_status,
            mc.activation_date
        FROM members m
        LEFT JOIN member_registrations mr
               ON mr.member_id = m.id AND mr.vendor_id = m.vendor_id
        LEFT JOIN member_cards mc
               ON mc.registration_id = mr.id
        {$where}
        ORDER BY m.registered_at DESC, m.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $dataStmt = $pdo->prepare($dataSql);
    foreach ($params as $key => $val) {
        $dataStmt->bindValue($key, $val);
    }
    $dataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $dataStmt->execute();

    return [
        'rows'        => $dataStmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int) ceil($total / $perPage),
    ];
}

/**
 * Member 7 (ledger.php):
 * Paginated 12-column Vendor Ledger bound strictly to the logged-in vendor.
 *
 * 12 Mandatory Columns:
 * 1. ledger_date           (Date)
 * 2. transaction_id        (Transaction ID)
 * 3. member_name           (Member Name)
 * 4. member_id             (Member ID / member_code)
 * 5. card_type             (Card Type)
 * 6. registration_amount   (Registration Amount)
 * 7. member_revenue        (Member Revenue / commissionable_amount)
 * 8. commission_percentage (Commission Percentage)
 * 9. total_commission      (Total Commission)
 * 10. commission_paid      (Commission Paid)
 * 11. commission_pending   (Commission Pending)
 * 12. payment_status       (Payment Status)
 *
 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
 */
function get_vendor_ledger_paginated(
    PDO $pdo,
    int $page = 1,
    int $perPage = 20,
    string $period = 'all',
    ?string $customStart = null,
    ?string $customEnd = null,
    ?string $paymentStatus = null
): array {
    $vendorId = get_authenticated_vendor_id($pdo);
    $page = max(1, $page);
    $perPage = max(1, min(100, $perPage));
    $offset = ($page - 1) * $perPage;

    $range = resolve_date_filter_range($period, $customStart, $customEnd);

    $where = "WHERE cl.recipient_type = 'vendor' AND cl.vendor_id = :vendor_id";
    $params = [':vendor_id' => $vendorId];

    if ($range['start'] !== null) {
        $where .= " AND cl.calculation_date >= :start_date";
        $params[':start_date'] = $range['start'];
    }
    if ($range['end'] !== null) {
        $where .= " AND cl.calculation_date <= :end_date";
        $params[':end_date'] = $range['end'];
    }
    if ($paymentStatus !== null && in_array($paymentStatus, ['pending', 'paid', 'partially_paid', 'cancelled'], true)) {
        $where .= " AND cl.payment_status = :payment_status";
        $params[':payment_status'] = $paymentStatus;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM commission_ledger cl {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT
            cl.id AS ledger_id,
            cl.calculation_date AS ledger_date,
            COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT('REG-', mr.id)) AS transaction_id,
            m.full_name AS member_name,
            m.member_code AS member_id,
            mr.card_type,
            mr.amount AS registration_amount,
            cl.commissionable_amount AS member_revenue,
            cl.commission_percent AS commission_percentage,
            cl.commission_amount AS total_commission,
            cl.paid_amount AS commission_paid,
            cl.pending_amount AS commission_pending,
            cl.payment_status,
            cl.status AS commission_status
        FROM commission_ledger cl
        LEFT JOIN member_registrations mr ON mr.id = cl.source_registration_id
        LEFT JOIN members m ON m.id = mr.member_id
        LEFT JOIN payments p ON p.id = cl.source_payment_id
        {$where}
        ORDER BY cl.calculation_date DESC, cl.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    return [
        'rows'        => $stmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int) ceil($total / $perPage),
    ];
}

/**
 * Member 8 (reports.php):
 * Aggregated date-wise summary for vendor performance reports.
 *
 * @return array{
 *   total_transactions: int,
 *   total_revenue: float,
 *   total_commission: float,
 *   commission_paid: float,
 *   commission_pending: float
 * }
 */
function get_vendor_report_summary(
    PDO $pdo,
    string $period = 'monthly',
    ?string $customStart = null,
    ?string $customEnd = null
): array {
    $vendorId = get_authenticated_vendor_id($pdo);
    $range = resolve_date_filter_range($period, $customStart, $customEnd);

    $where = "WHERE recipient_type = 'vendor' AND vendor_id = :vendor_id AND status <> 'cancelled'";
    $params = [':vendor_id' => $vendorId];

    if ($range['start'] !== null) {
        $where .= " AND calculation_date >= :start_date";
        $params[':start_date'] = $range['start'];
    }
    if ($range['end'] !== null) {
        $where .= " AND calculation_date <= :end_date";
        $params[':end_date'] = $range['end'];
    }

    $stmt = $pdo->prepare("
        SELECT
            COUNT(id) AS total_transactions,
            COALESCE(SUM(commissionable_amount), 0.00) AS total_revenue,
            COALESCE(SUM(commission_amount), 0.00) AS total_commission,
            COALESCE(SUM(paid_amount), 0.00) AS commission_paid,
            COALESCE(SUM(pending_amount), 0.00) AS commission_pending
        FROM commission_ledger
        {$where}
    ");
    $stmt->execute($params);
    $row = $stmt->fetch() ?: [];

    return [
        'total_transactions' => (int) ($row['total_transactions'] ?? 0),
        'total_revenue'      => round((float) ($row['total_revenue'] ?? 0.00), 2),
        'total_commission'   => round((float) ($row['total_commission'] ?? 0.00), 2),
        'commission_paid'    => round((float) ($row['commission_paid'] ?? 0.00), 2),
        'commission_pending' => round((float) ($row['commission_pending'] ?? 0.00), 2),
    ];
}

/**
 * Member 8 (export_csv.php):
 * Unpaginated 12-column ledger dataset filtered by date range for CSV export.
 *
 * @return array<int, array<string, mixed>>
 */
function get_vendor_ledger_for_export(
    PDO $pdo,
    string $period = 'all',
    ?string $customStart = null,
    ?string $customEnd = null
): array {
    $vendorId = get_authenticated_vendor_id($pdo);
    $range = resolve_date_filter_range($period, $customStart, $customEnd);

    $where = "WHERE cl.recipient_type = 'vendor' AND cl.vendor_id = :vendor_id";
    $params = [':vendor_id' => $vendorId];

    if ($range['start'] !== null) {
        $where .= " AND cl.calculation_date >= :start_date";
        $params[':start_date'] = $range['start'];
    }
    if ($range['end'] !== null) {
        $where .= " AND cl.calculation_date <= :end_date";
        $params[':end_date'] = $range['end'];
    }

    $sql = "
        SELECT
            cl.calculation_date AS ledger_date,
            COALESCE(p.gateway_transaction_id, p.gateway_order_id, CONCAT('REG-', mr.id)) AS transaction_id,
            m.full_name AS member_name,
            m.member_code AS member_id,
            mr.card_type,
            mr.amount AS registration_amount,
            cl.commissionable_amount AS member_revenue,
            cl.commission_percent AS commission_percentage,
            cl.commission_amount AS total_commission,
            cl.paid_amount AS commission_paid,
            cl.pending_amount AS commission_pending,
            cl.payment_status
        FROM commission_ledger cl
        LEFT JOIN member_registrations mr ON mr.id = cl.source_registration_id
        LEFT JOIN members m ON m.id = mr.member_id
        LEFT JOIN payments p ON p.id = cl.source_payment_id
        {$where}
        ORDER BY cl.calculation_date DESC, cl.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll();
}