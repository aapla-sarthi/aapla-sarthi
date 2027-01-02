<?php
declare(strict_types=1);

/** ISO dates in the application timezone. The last date is inclusive. */
function paid_end(string $start): string
{
    $day = new DateTimeImmutable($start);
    // Clamp a leap-day anniversary like MySQL DATE_ADD before subtracting one day.
    $year = (int)$day->format('Y') + 1;
    $anniversary = $day->modify('+1 year');
    if ($day->format('m-d') === '02-29' && !checkdate(2, 29, $year)) {
        $anniversary = $anniversary->modify('-1 day');
    }
    return $anniversary->modify('-1 day')->format('Y-m-d');
}

function paid_next_start(string $expiry, string $renewed): string
{
    return max((new DateTimeImmutable($expiry))->modify('+1 day')->format('Y-m-d'), substr($renewed, 0, 10));
}

function paid_schedule(string $registered, array $renewals = []): array
{
    // Immediate activation on verified payment date for 365-day validity.
    $activationDay = (new DateTimeImmutable($registered))->format('Y-m-d');
    $from = $activationDay;
    $expiry = paid_end($activationDay);
    foreach ($renewals as $renewed) {
        if (!$renewed || $renewed < $registered) {
            throw new DomainException('Missing or inconsistent renewal time');
        }
        $next = paid_next_start($expiry, $renewed);
        if (substr($renewed, 0, 10) > $expiry) {
            $from = $next;
        }
        $expiry = paid_end($next);
    }
    return ['activation'=>$activationDay.' 00:00:00', 'from'=>$from, 'expiry'=>$expiry];
}

function paid_state(array $row, ?string $today = null): string
{
    if (!$row['payment_date'] || !$row['activation_date'] || !$row['expiry_date']) {
        return 'pending';
    }
    $today ??= date('Y-m-d');
    if ($today < substr($row['activation_date'], 0, 10)) {
        return 'inactive';
    }
    return $today > $row['expiry_date'] ? 'expired' : 'active';
}

function paid_date(?string $date): string
{
    return $date ? (new DateTimeImmutable($date))->format('d-m-Y') : '—';
}

function paid_period(array $card): string
{
    if (!$card['payment_date'] || !$card['activation_date'] || !$card['expiry_date']) {
        return '—';
    }
    return paid_date($card['valid_from'] ?? $card['activation_date']).' – '.paid_date($card['expiry_date']);
}

/** Preserve the original activation but show a new validity start after a lapse. */
function paid_add_starts(PDO $db, array &$cards): void
{
    if (!$cards) {
        return;
    }
    $marks = implode(',', array_fill(0, count($cards), '?'));
    $q = $db->prepare("SELECT card_id, renewed_at FROM card_renewals
        WHERE card_id IN ($marks) AND renewal_status='successful' ORDER BY renewed_at,id");
    $q->execute(array_column($cards, 'id'));
    $history = [];
    foreach ($q as $r) {
        $history[$r['card_id']][] = $r['renewed_at'];
    }
    foreach ($cards as &$c) {
        if (isset($history[$c['id']]) && $c['payment_date']) {
            try {
                $c['valid_from'] = paid_schedule($c['registration_date'], $history[$c['id']])['from'];
            } catch (DomainException $e) {
                error_log('Check renewal history for card '.(int)$c['id']);
            }
        }
    }
}

if (!function_exists('cards_table_has_column')) {
    /**
     * Check whether an optional column (e.g., district_code, registration_for) exists
     * on a table in the active database, keeping queries compatible with database/schema.sql.
     */
    function cards_table_has_column(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
            return false;
        }

        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
               AND COLUMN_NAME = :column_name
             LIMIT 1'
        );
        $stmt->execute([
            ':table_name'  => $table,
            ':column_name' => $column,
        ]);

        $cache[$cacheKey] = ($stmt->fetchColumn() !== false);
        return $cache[$cacheKey];
    }
}
