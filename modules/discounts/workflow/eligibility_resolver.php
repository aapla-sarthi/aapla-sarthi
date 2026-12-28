<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use PDO;

require_once __DIR__ . '/member2_adapter.php';
require_once __DIR__ . '/../storage/transaction_store.php';

/** A single current plan/ASP offer candidate. False means no eligible candidate; null means ambiguous or unavailable. */
function discount_purchased_offer(PDO $pdo, array $verified, string $cardNumber): array|false|null
{
    if (!$pdo->inTransaction()) {
        return null;
    }
    require_once dirname(__DIR__, 2) . '/admin/includes/card_plans_lib.php';
    $rows = discount_storage_query($pdo, <<<'SQL'
        SELECT c.id AS card_id, c.card_number, c.card_type, p.id AS plan_id, p.plan_key,
               DATE(c.activation_date) AS activation_date, c.expiry_date, sp.category_id,
               o.id AS offer_id, o.offer_code, o.discount_percent, bc.name AS category_name,
               DATE(o.valid_from) AS offer_start_date, DATE(o.valid_until) AS offer_end_date
        FROM member_cards c
        JOIN member_registrations r ON r.id = c.registration_id AND r.member_id = c.member_id
            AND r.card_type = c.card_type AND r.status = 'successful'
        JOIN card_plans p ON p.id = c.plan_id AND p.card_type = c.card_type
        JOIN service_providers sp ON sp.id = :asp AND BINARY sp.asp_code = BINARY :asp_code
            AND sp.approval_status = 'approved' AND sp.activation_status = 'active'
        JOIN business_categories bc ON bc.id = sp.category_id AND bc.is_active = 1
        JOIN discount_offer_card_plans op ON op.plan_id = p.id
        JOIN discount_offer_asp_services oa ON oa.offer_id = op.offer_id AND oa.asp_id = sp.id
        JOIN discount_offers o ON o.id = op.offer_id AND o.status = 'active' AND o.is_active = 1
            AND (o.asp_id IS NULL OR o.asp_id = sp.id) AND (o.category_id IS NULL OR o.category_id = sp.category_id)
            AND (o.valid_from IS NULL OR o.valid_from <= CURRENT_TIMESTAMP)
            AND (o.valid_until IS NULL OR o.valid_until >= CURRENT_TIMESTAMP)
        WHERE c.member_id = :member AND c.card_number = :card AND BINARY c.card_number = BINARY :exact
            AND c.status = 'active' AND c.payment_date IS NOT NULL AND c.activation_date <= CURRENT_TIMESTAMP
            AND c.expiry_date >= CURRENT_DATE AND o.discount_percent IS NOT NULL
            AND ((c.card_type = 'health' AND c.card_number LIKE 'H%') OR (c.card_type = 'gold' AND c.card_number LIKE 'G%'))
        LIMIT 2 LOCK IN SHARE MODE
        SQL, ['asp'=>discount_id($verified['asp_id']), 'asp_code'=>$verified['asp_code'],
            'member'=>discount_id($verified['member_id']), 'card'=>$cardNumber, 'exact'=>$cardNumber])->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return false;
    }
    if (count($rows) !== 1) {
        return null;
    }
    $candidate = $rows[0];
    $category = filter_var($candidate['category_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    return $category !== false && \card_plan_covers($pdo, $candidate['plan_key'], $category) ? $candidate : null;
}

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
        if (!is_array($facts) || !isset($facts['membership']['card_id'], $facts['partner']['category_id']) || !$pdo->inTransaction()) {
            return null;
        }
        $card = $facts['membership'];
        $row = discount_storage_query($pdo, <<<'SQL'
            SELECT c.card_number, c.card_type, m.member_code,
                   DATE(c.activation_date) AS active_from, c.expiry_date, sp.category_id AS asp_category_id
            FROM member_cards c
            JOIN members m ON m.id = c.member_id AND m.status = 'active'
            JOIN member_registrations r ON r.id = c.registration_id
              AND r.member_id = c.member_id AND r.card_type = c.card_type AND r.status = 'successful'
            JOIN service_providers sp ON sp.id = CAST(:asp AS UNSIGNED)
              AND sp.asp_code = :asp_code AND sp.approval_status = 'approved' AND sp.activation_status = 'active'
            JOIN business_categories bc ON bc.id = sp.category_id AND bc.is_active = 1
            WHERE c.member_id = CAST(:member AS UNSIGNED) AND c.id = CAST(:card AS UNSIGNED)
              AND c.status = 'active' AND c.payment_date IS NOT NULL
              AND c.activation_date <= CURRENT_TIMESTAMP AND c.expiry_date >= CURRENT_DATE
            SQL, [
                'card' => discount_id($card['card_id']), 'member' => discount_id($verified['member_id']),
                'asp' => discount_id($verified['asp_id']), 'asp_code' => $verified['asp_code'],
            ])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['active_from'] !== ($card['activation_date'] ?? null)
            || $row['expiry_date'] !== ($card['expiry_date'] ?? null)
            || $row['card_type'] !== ($card['card_type'] ?? null)
            || discount_id($row['asp_category_id']) !== discount_id($facts['partner']['category_id'])) {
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

function approved_discount_dependencies(?PdoDiscountEvidence $evidenceOverride = null): DiscountDependencies
{
    require_once __DIR__ . '/activation.php';
    if (!discount_activation_ready('submissions')) {
        return new DiscountDependencies();
    }
    $settings = discount_activation_settings();
    $captureNotices = discount_feature_approved($settings, 'notices');
    [, $notice] = discount_notification_policy($settings);
    if ($captureNotices && $notice === null) {
        // An approved notification stream must not accept a submission without its durable event.
        return new DiscountDependencies();
    }
    $evidence = $evidenceOverride ?? new PdoDiscountEvidence(
        $notice?->scope ?? DiscountSubmissionNoticeScope::Submission
    );
    return new DiscountDependencies($evidence,
        static fn (PDO $pdo, array $verified, string $date, array $requested): array|false|null =>
            discount_approved_offer_facts($pdo, $verified, $date, $requested, $settings),
        // The submission probe covers the event table. SMTP and email logs are dispatch dependencies.
        $captureNotices ? $evidence : null);
}
