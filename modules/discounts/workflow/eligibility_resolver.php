<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use Closure;
use PDO;

require_once __DIR__ . '/member2_adapter.php';
require_once __DIR__ . '/../storage/transaction_store.php';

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

function approved_discount_dependencies(): DiscountDependencies
{
    // Pending Team G storage and policy approval. No discovery from POST, session, or test fixtures.
    return new DiscountDependencies();
}
