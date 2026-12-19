<?php
/**
 * Card plans the Admin manages (tables card_plans and card_plan_categories in database/schema.sql).
 * Admin -> Card Plans adds, edits, closes and deletes plans; every page that shows or sells
 * a card should read them from here instead of fixed values in its own code.
 *
 * Any module can use this file on its own (it needs only a PDO connection):
 *
 *     require_once __DIR__ . '/../admin/includes/card_plans_lib.php';
 *     foreach (card_plan_list($pdo, 'mr') as $plan) {          // open plans, in the Admin's order
 *         $plan['plan_key'];      // 'basic_health' - store this with the registration
 *         $plan['name'], $plan['description'], $plan['savings'];  // in the chosen language (English if empty)
 *         $plan['benefits'];      // list of plain-text lines; escape with e()
 *         $plan['price'], $plan['renewal_price'];               // '150.00'; renewal_price is never empty
 *         $plan['card_type'], $plan['card_prefix'];             // card series: 'health' / 'H'
 *     }
 *     $plan = card_plan_get($pdo, 'gold');                     // one plan, open or closed, or null
 *     card_plan_covers($pdo, 'basic_health', $categoryId);      // may this card be used at that partner category?
 *     [$activation, $expiry] = card_plan_dates($plan, '2026-12-15');   // ['2027-01-14', '2028-01-13']
 */

/** True when the card plan tables exist (database/schema.sql imported). */
function card_plans_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        $s = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                          AND TABLE_NAME IN ('card_plans', 'card_plan_categories')");
        $ready = (int) $s->fetchColumn() === 2;
    }
    return $ready;
}

/** One database row as a plan in the given language. */
function card_plan_from_row(array $r, string $lang): array
{
    $texts = json_decode((string) ($r['texts'] ?? ''), true) ?: [];
    $en = (array) ($texts['en'] ?? []);
    $tr = (array) ($texts[$lang] ?? []);
    $pick = fn(string $f, $default) => ($tr[$f] ?? null) ?: (($en[$f] ?? null) ?: $default);
    return [
        'id'              => (int) $r['id'],
        'plan_key'        => (string) $r['plan_key'],
        'card_type'       => (string) $r['card_type'],
        'card_prefix'     => (string) $r['card_prefix'],
        'name'            => (string) $pick('name', $r['name']),
        'description'     => (string) $pick('description', ''),
        'savings'         => (string) $pick('savings', ''),
        'benefits'        => array_values(array_filter((array) $pick('benefits', []), 'is_string')),
        'price'           => (string) $r['price'],
        'renewal_price'   => (string) ($r['renewal_price'] ?? '') !== '' ? (string) $r['renewal_price'] : (string) $r['price'],
        'activation_days' => (int) $r['activation_days'],
        'validity_months' => (int) $r['validity_months'],
        'all_categories'  => (bool) $r['all_categories'],
        'category_ids'    => array_map('intval', array_filter(explode(',', (string) ($r['category_ids'] ?? '')))),
        'category_names'  => array_values(array_filter(explode('||', (string) ($r['category_names'] ?? '')))),
        'active'          => (bool) $r['is_active'],
        'display_order'   => (int) $r['display_order'],
        'texts'           => $texts,
    ];
}

const CARD_PLAN_SELECT = "SELECT p.*,
       (SELECT GROUP_CONCAT(x.category_id ORDER BY x.category_id) FROM card_plan_categories x WHERE x.plan_id = p.id) AS category_ids,
       (SELECT GROUP_CONCAT(c.name ORDER BY c.sort_order, c.name SEPARATOR '||') FROM card_plan_categories x
          JOIN business_categories c ON c.id = x.category_id WHERE x.plan_id = p.id) AS category_names
       FROM card_plans p";

/** Plans in the Admin's order. Only open plans unless $includeClosed. Empty list before the tables exist. */
function card_plan_list(PDO $pdo, string $lang = 'en', bool $includeClosed = false): array
{
    if (!card_plans_ready($pdo)) {
        return [];
    }
    $rows = $pdo->query(CARD_PLAN_SELECT . ($includeClosed ? '' : ' WHERE p.is_active = 1') . ' ORDER BY p.display_order, p.id')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => card_plan_from_row($r, $lang), $rows);
}

/** One plan by its key (open or closed), or null. */
function card_plan_get(PDO $pdo, string $planKey, string $lang = 'en'): ?array
{
    if (!card_plans_ready($pdo)) {
        return null;
    }
    $s = $pdo->prepare(CARD_PLAN_SELECT . ' WHERE p.plan_key = ?');
    $s->execute([$planKey]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    return $r ? card_plan_from_row($r, $lang) : null;
}

/** Whether a card of this plan gives discounts at partners of this category (or its subcategory). */
function card_plan_covers(PDO $pdo, string $planKey, int $categoryId): bool
{
    $plan = card_plan_get($pdo, $planKey);
    if (!$plan) {
        return false;
    }
    if ($plan['all_categories']) {
        return true;
    }
    $s = $pdo->prepare('SELECT parent_id FROM business_categories WHERE id = ?');
    $s->execute([$categoryId]);
    $parent = $s->fetchColumn();
    return in_array($categoryId, $plan['category_ids'], true) || ($parent && in_array((int) $parent, $plan['category_ids'], true));
}

/**
 * Activation and expiry (Y-m-d) of a card registered on $registrationDate:
 * activation = registration + activation days; expiry = activation + validity months - 1 day.
 */
function card_plan_dates(array $plan, string $registrationDate): array
{
    $activation = (new DateTimeImmutable(substr($registrationDate, 0, 10)))->modify('+' . (int) $plan['activation_days'] . ' days');
    $end = $activation->modify('+' . (int) $plan['validity_months'] . ' months');
    if ((int) $end->format('d') !== (int) $activation->format('d')) {
        $end = $end->modify('last day of previous month');   // 31 Jan + 1 month -> 28/29 Feb, like MySQL
    }
    return [$activation->format('Y-m-d'), $end->modify('-1 day')->format('Y-m-d')];
}

/**
 * Card series in use: [card_type => label], for filters. Taken from the plans and from cards already issued.
 */
function card_series(PDO $pdo): array
{
    $out = [];
    if (card_plans_ready($pdo)) {
        foreach ($pdo->query('SELECT card_type, MIN(card_prefix) FROM card_plans GROUP BY card_type ORDER BY MIN(display_order)')->fetchAll(PDO::FETCH_NUM) as [$t, $p]) {
            $out[$t] = ucfirst($t) . " ({$p})";
        }
    }
    foreach ($pdo->query('SELECT DISTINCT card_type FROM member_cards')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $out[$t] ??= ucfirst($t);
    }
    return $out ?: ['health' => 'Health (H)', 'gold' => 'Gold (G)'];
}
