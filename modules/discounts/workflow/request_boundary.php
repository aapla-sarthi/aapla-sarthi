<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;

require_once __DIR__ . '/form_tokens.php';
require_once __DIR__ . '/participant_resolver.php';

final readonly class SessionDiscountBoundary implements DiscountRequestBoundary
{
    public function __construct(private PDO $pdo, private DiscountFormTokens $tokens) {}

    public function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    }

    public function currentParticipant(): ?DiscountParticipant
    {
        return resolve_discount_participant($this->pdo);
    }

    public function verifyCsrf(string $csrfToken): bool
    {
        return \verify_csrf_token($csrfToken);
    }

    public function acceptsFormToken(DiscountParticipant $actor, string $formToken): bool
    {
        return $this->tokens->accepts($actor, $formToken, time());
    }
}
