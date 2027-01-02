<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use PDO;
use Throwable;

require_once __DIR__ . '/member2_adapter.php';
require_once __DIR__ . '/../storage/transaction_store.php';
require_once __DIR__ . '/../storage/pdo_evidence.php';

/**
 * The provider selects the authoritative card, package, service and offer. Check its exact
 * card against Team G's tables, even when a member code can identify multiple memberships.
 * Never choose the first card or derive an offer from advertised discount text.
 */
final readonly class TrustedDiscountEligibility
{
    public function __construct(private Closure $provider) {}

    public function __invoke(PDO $pdo, array $verified, string $date, array $requested): array|false|null
    {
        if (!$pdo->inTransaction()) {
            return null;
        }
        $facts = ($this->provider)($pdo, $verified, $date, $requested);
        if ($facts === false || $facts === null) {
            return $facts;
        }
        if (!is_array($facts) || !isset($facts['membership']['card_id']) || !$pdo->inTransaction()) {
            return null;
        }
        $card = $facts['membership'];
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT c.card_number, c.card_type, m.member_code,
                   DATE(c.activation_date) AS active_from, c.expiry_date
            FROM member_cards c
            JOIN members m ON m.id = c.member_id AND m.status = 'active'
            JOIN member_registrations r ON r.id = c.registration_id
              AND r.member_id = c.member_id AND r.card_type = c.card_type AND r.status = 'successful'
            JOIN service_providers sp ON sp.id = CAST(:asp AS UNSIGNED)
              AND sp.asp_code = :asp_code AND sp.approval_status = 'approved' AND sp.activation_status = 'active'
            WHERE c.member_id = CAST(:member AS UNSIGNED) AND c.id = CAST(:card AS UNSIGNED)
              AND c.status = 'active' AND c.payment_date IS NOT NULL
              AND c.activation_date <= CURRENT_TIMESTAMP AND c.expiry_date >= CURRENT_DATE
            SQL, [
                'card' => discount_id($card['card_id']), 'member' => discount_id($verified['member_id']),
                'asp' => discount_id($verified['asp_id']), 'asp_code' => $verified['asp_code'],
            ])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['active_from'] !== ($card['activation_date'] ?? null)
            || $row['expiry_date'] !== ($card['expiry_date'] ?? null)
            || $row['card_type'] !== ($card['card_type'] ?? null)) {
            return null;
        }
        $prefix = match ($row['card_type']) { 'health' => 'H', 'gold' => 'G', default => null };
        if (!$prefix || !str_starts_with($row['card_number'], $prefix)) {
            return null;
        }
        if (($requested['card_number'] !== null && $row['card_number'] !== $requested['card_number'])
            || !in_array($verified['member_code'], [$row['member_code'], $row['card_number']], true)) {
            return false;
        }
        // Member2DiscountValidator also checks independently verified_context, category and offer bounds.
        return $facts;
    }
}

/** Only the trusted application composition root can supply these dependencies. */
final readonly class DiscountDependencies
{
    public function __construct(
        public ?DiscountStorageEvidence $evidence = null,
        public ?Closure $facts = null,
        public ?DiscountSubmissionEvents $submissionEvents = null,
    ) {}

    public function ready(): bool
    {
        return $this->evidence !== null && $this->facts !== null;
    }

    public function components(PDO $pdo): array
    {
        if (!$this->ready()) {
            return [null, null];
        }
        $resolver = new TrustedDiscountEligibility($this->facts);
        return [
            new Member2DiscountValidator($resolver(...)),
            new PdoDiscountTransactionStore($pdo, $this->evidence, $this->submissionEvents),
        ];
    }
}

function approved_discount_dependencies(?PDO $pdo = null): DiscountDependencies
{
    if ($pdo === null || !discount_schema_contract_available($pdo)) {
        return new DiscountDependencies();
    }
    $evidence = new PdoDiscountEvidence();
    $facts = static fn(PDO $db, array $verified, string $date, array $requested): array|false|null =>
        resolve_discount_offer_facts($db, $verified, $date, $requested);
    return new DiscountDependencies($evidence, $facts, $evidence);
}

/** Enable writes only when the existing shared-schema structures needed by this workflow exist. */
function discount_schema_contract_available(PDO $pdo): bool
{
    try {
        $tables = [
            'users', 'members', 'member_registrations', 'member_cards', 'payments',
            'service_providers', 'business_categories', 'card_plans', 'card_plan_categories',
            'discount_purchases', 'discount_transactions', 'discount_submission_evidence',
            'discount_request_events', 'discount_offers', 'discount_offer_card_plans',
            'discount_offer_asp_services', 'audit_logs',
        ];
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
        );
        if (!$statement || !$statement->execute($tables) || (int) $statement->fetchColumn() !== count($tables)) {
            return false;
        }
        $columns = [
            ['member_cards', 'plan_id'],
            ['discount_purchases', 'card_id'],
            ['discount_purchases', 'reconciliation_status'],
        ];
        $conditions = implode(' OR ', array_fill(0, count($columns), '(TABLE_NAME = ? AND COLUMN_NAME = ?)'));
        $params = array_merge(...$columns);
        $columnCheck = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (' . $conditions . ')'
        );
        return $columnCheck !== false && $columnCheck->execute($params)
            && (int) $columnCheck->fetchColumn() === count($columns);
    } catch (Throwable $error) {
        error_log('[Discount eligibility] Existing schema check failed: ' . get_class($error));
        return false;
    }
}

/**
 * Resolve one unambiguous card and live partner offer from the existing verified records.
 * Existing cards without an explicitly saved plan, and offers without explicit plan/partner
 * links, are intentionally ineligible rather than inferred from a card type or advertised text.
 */
function resolve_discount_offer_facts(PDO $pdo, array $verified, string $date, array $requested): array|false|null
{
    if (!$pdo->inTransaction()
        || !\AaplaSarthi\Discounts\Validation\isEligibilityDate($date)
        || ((!is_string($requested['card_number'] ?? null)) && ($requested['card_number'] ?? null) !== null)
        || ((!is_string($requested['service_delivered'] ?? null)) && ($requested['service_delivered'] ?? null) !== null)) {
        return null;
    }
    $now = $date . ' 23:59:59';
    $cardFilter = $requested['card_number'];
    $rows = discount_storage_query($pdo, <<<'SQL'
        SELECT m.id AS member_id, m.member_code, c.id AS card_id, c.card_number, c.card_type,
               DATE(c.activation_date) AS activation_date, c.expiry_date, cp.id AS package_id,
               cp.all_categories, sp.id AS partner_id, sp.category_id,
               o.id AS offer_id, o.discount_percent
        FROM members m
        JOIN users member_user ON member_user.id = m.user_id AND member_user.status = 'active'
        JOIN member_cards c ON c.member_id = m.id AND c.status = 'active'
          AND c.card_type IN ('health','gold') AND c.payment_date IS NOT NULL
          AND c.activation_date <= :active_at AND c.expiry_date >= :active_date
        JOIN member_registrations r ON r.id = c.registration_id AND r.member_id = m.id
          AND r.card_type = c.card_type AND r.status = 'successful' AND r.amount > 0
        JOIN payments p ON p.registration_id = r.id AND p.member_id = m.id
          AND p.status = 'successful' AND p.verification_status = 'verified'
          AND p.refund_status = 'none' AND p.refunded_amount = 0
        JOIN card_plans cp ON cp.id = c.plan_id AND cp.card_type = c.card_type
        JOIN service_providers sp ON sp.id = CAST(:partner_id AS UNSIGNED)
          AND sp.asp_code = :partner_code AND sp.approval_status = 'approved'
          AND sp.activation_status = 'active'
          AND (sp.tieup_start IS NULL OR sp.tieup_start <= :partner_start)
          AND (sp.tieup_end IS NULL OR sp.tieup_end >= :partner_end)
        JOIN business_categories bc ON bc.id = sp.category_id AND bc.is_active = 1
        JOIN discount_offers o ON o.asp_id = sp.id AND o.category_id = sp.category_id
          AND o.status = 'active' AND o.is_active = 1
          AND o.discount_percent > 0 AND o.discount_percent <= 100
          AND (o.valid_from IS NULL OR o.valid_from <= :offer_start)
          AND (o.valid_until IS NULL OR o.valid_until >= :offer_end)
        JOIN discount_offer_card_plans ocp ON ocp.offer_id = o.id AND ocp.plan_id = cp.id
        JOIN discount_offer_asp_services oas ON oas.offer_id = o.id AND oas.asp_id = sp.id
        WHERE m.id = CAST(:member_id AS UNSIGNED) AND m.status = 'active'
          AND (BINARY m.member_code = BINARY :member_code OR BINARY c.card_number = BINARY :lookup_code)
          AND (:filter_set = 0 OR BINARY c.card_number = BINARY :filter_card)
          AND c.activation_date <= :membership_activation AND c.expiry_date >= :membership_expiry
          AND sp.id = CAST(:validated_partner AS UNSIGNED)
        FOR UPDATE
        SQL, [
            'active_at'=>$now, 'active_date'=>$date,
            'partner_id'=>discount_id($verified['asp_id'] ?? null),
            'partner_code'=>$verified['asp_code'] ?? null,
            'partner_start'=>$date, 'partner_end'=>$date,
            'offer_start'=>$now, 'offer_end'=>$now,
            'member_id'=>discount_id($verified['member_id'] ?? null),
            'member_code'=>$verified['member_code'] ?? null,
            'lookup_code'=>$verified['member_code'] ?? null,
            'filter_set'=>$cardFilter === null ? 0 : 1,
            'filter_card'=>$cardFilter,
            'membership_activation'=>$now, 'membership_expiry'=>$date,
            'validated_partner'=>discount_id($verified['asp_id'] ?? null),
        ])->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
        return null;
    }
    $row = $rows[0];
    $categoryQuery = $row['all_categories']
        ? 'SELECT id FROM business_categories WHERE is_active = 1 ORDER BY id'
        : <<<'SQL'
            SELECT bc.id
            FROM business_categories bc
            WHERE bc.is_active = 1 AND EXISTS (
                SELECT 1
                FROM card_plan_categories pc
                JOIN business_categories allowed ON allowed.id = pc.category_id AND allowed.is_active = 1
                WHERE pc.plan_id = CAST(:plan_id AS UNSIGNED)
                  AND (allowed.id = bc.id OR bc.parent_id = allowed.id)
            )
            ORDER BY bc.id
            SQL;
    $categories = discount_storage_query($pdo, $categoryQuery, $row['all_categories']
        ? [] : ['plan_id'=>discount_id($row['package_id'])])->fetchAll(PDO::FETCH_COLUMN);
    $allowed = array_map(static fn(mixed $id): string => discount_id($id), $categories);
    if (!in_array(discount_id($row['category_id']), $allowed, true)) {
        return null;
    }
    $percent = number_format((float) $row['discount_percent'], 2, '.', '');
    return [
        'membership'=>[
            'member_id'=>discount_id($row['member_id']),
            'lookup_code'=>$verified['member_code'],
            'card_id'=>discount_id($row['card_id']),
            'card_type'=>$row['card_type'],
            'package_id'=>discount_id($row['package_id']),
            'status'=>'active',
            'payment_verified'=>true,
            'activation_date'=>$row['activation_date'],
            'expiry_date'=>$row['expiry_date'],
            'allowed_category_ids'=>$allowed,
        ],
        'partner'=>[
            'id'=>discount_id($row['partner_id']),
            'category_id'=>discount_id($row['category_id']),
            'authorised'=>true,
            'active'=>true,
        ],
        'offer'=>[
            'id'=>discount_id($row['offer_id']),
            'partner_id'=>discount_id($row['partner_id']),
            'category_id'=>discount_id($row['category_id']),
            'approved'=>true,
            'conditions_met'=>true,
            'type'=>'percentage',
            'min_percent'=>$percent,
            'max_percent'=>$percent,
        ],
        'verified_context'=>[
            'card_number'=>$cardFilter,
            'service_delivered'=>$requested['service_delivered'],
        ],
    ];
}
