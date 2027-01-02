<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_CLI_TESTS')) {
    exit(1);
}

// Test process only. Leave PHP's global entropy functions untouched.
function random_bytes(int $length): string
{
    return match (Tests\Entropy::$failure) {
        'exception' => throw new \RuntimeException('private entropy diagnostic'),
        'short' => '',
        default => \random_bytes($length),
    };
}

function random_int(int $min, int $max): int
{
    if (Tests\Entropy::$failure === 'exception') {
        throw new \RuntimeException('private entropy diagnostic');
    }
    return \random_int($min, $max);
}

namespace AaplaSarthi\Discounts\Tests;

use AaplaSarthi\Discounts as D;
use RuntimeException;
use Throwable;

final class Entropy
{
    public static ?string $failure = null;
}

final class Boundary implements D\DiscountRequestBoundary
{
    public bool $post = true;
    public ?D\DiscountParticipant $actor;
    public int $session = 1;
    public int $now = 1000;
    public string $csrf = 'cli-only-csrf';
    private array $issued = [];

    public function __construct(string $role = 'member')
    {
        $this->actor = match ($role) {
            'member' => new D\DiscountParticipant(101, 'member', 11),
            'asp' => new D\DiscountParticipant(202, 'asp', 22),
            default => throw new \InvalidArgumentException('Invalid fixture role.'),
        };
    }

    public function issue(): string
    {
        $token = (new D\DiscountReferences())->formToken();
        $this->issued[$token] = [
            $this->actor->userId, $this->actor->entryMode, $this->actor->profileId, $this->session,
            $this->now + 60, // Short test lifetime, never a production setting.
        ];
        return $token;
    }

    public function isPost(): bool
    {
        return $this->post;
    }

    public function currentParticipant(): ?D\DiscountParticipant
    {
        return $this->actor;
    }

    public function verifyCsrf(string $csrfToken): bool
    {
        return hash_equals($this->csrf, $csrfToken);
    }

    public function acceptsFormToken(D\DiscountParticipant $actor, string $formToken): bool
    {
        $grant = $this->issued[$formToken] ?? null;
        return $grant !== null && $this->now < $grant[4]
            && [$actor->userId, $actor->entryMode, $actor->profileId, $this->session] === array_slice($grant, 0, 4);
    }
}

final class ValidationDouble implements D\DiscountValidator
{
    public int $calls = 0;
    public bool $eligible = true;
    public array $values = [
        'member_id' => 11, 'asp_id' => '22',
        'bill_amount' => '100.00', 'discount_amount' => '10.00',
        'payable_amount' => '90.00', 'discount_percent' => '10.00',
        'card_id' => '90', 'card_type' => 'health', 'package_id' => 'P2',
        'category_id' => '3', 'offer_id' => 'O1',
    ];
    public array $lastDetails = [];

    public function validate(D\DiscountParticipant $actor, array $details): ?array
    {
        $this->calls++;
        $this->lastDetails = $details;
        return $this->eligible ? $this->values : null;
    }
}

/** In-memory snapshots approximate rollback. No PDO, locks, scheduler or outgoing mail. */
class MemoryStore implements D\DiscountStore
{
    public array $purchases = [];
    public array $receipts = [];
    public int $attempts = 0;
    public int $rollbacks = 0;
    public int $purchaseCollisions = 0;
    public int $submissionCollisions = 0;
    public bool $failSave = false;
    public bool $declineSave = false;
    public bool $failCommit = false;
    public ?\Closure $competingCommit = null;
    public bool $missFirstReceipt = false;
    public int $receiptReads = 0;
    public array $readbackOverrides = [];
    private ?string $lockedToken = null;
    public bool $loseAcknowledgement = false;
    protected bool $inside = false;
    private int $nextId = 1;

    public function atomic(callable $operation): array
    {
        $this->attempts++;
        $snapshot = [$this->purchases, $this->receipts, $this->nextId];
        $this->inside = true;
        try {
            $response = $operation();
            if ($this->competingCommit !== null) {
                throw new D\SubmissionRace();
            }
            if ($this->failCommit) {
                throw new RuntimeException('private commit diagnostic');
            }
        } catch (Throwable $error) {
            $this->rollbacks++;
            [$this->purchases, $this->receipts, $this->nextId] = $snapshot;
            if ($error instanceof D\SubmissionRace && $this->competingCommit !== null) {
                // Model a separate winner only after fully undoing the first attempt.
                $winner = $this->competingCommit;
                $this->competingCommit = null;
                $this->lockedToken = null;
                $this->inside = false;
                $winner();
            }
            throw $error;
        } finally {
            $this->lockedToken = null;
            $this->inside = false;
        }
        if ($this->loseAcknowledgement) {
            $this->loseAcknowledgement = false;
            throw new RuntimeException('private connection diagnostic');
        }
        return $response;
    }

    public function lockReceipt(string $formToken): ?D\DiscountReceipt
    {
        if (!$this->inside || ($this->lockedToken !== null && $this->lockedToken !== $formToken)) {
            throw new RuntimeException('Unexpected token lock');
        }
        $this->lockedToken = $formToken;
        $this->receiptReads++;
        if ($this->missFirstReceipt) {
            $this->missFirstReceipt = false;
            return null;
        }
        return $this->receipts[$formToken] ?? null;
    }

    public function createPurchase(string $reference, string $memberId, string $aspId, string $cardId): string
    {
        if ($this->lockedToken === null) {
            throw new RuntimeException('Write outside unit of work');
        }
        if ($this->purchaseCollisions > 0 || isset($this->purchases[$reference])) {
            $this->purchaseCollisions--;
            throw new D\ReferenceCollision();
        }
        $id = (string) $this->nextId++;
        $this->purchases[$reference] = [
            'purchase_id' => $id, 'purchase_reference' => $reference,
            'member_id' => $memberId, 'asp_id' => $aspId,
            'card_id' => $cardId, 'offer_id' => null,
            'member_entry' => null, 'asp_entry' => null, 'reconciliation_required' => false,
        ];
        return $id;
    }

    public function lockPurchase(string $reference): ?array
    {
        if ($this->lockedToken === null) {
            throw new RuntimeException('Purchase before token');
        }
        return $this->purchases[$reference] ?? null;
    }

    public function saveSubmission(array $entry, array $context, D\DiscountReceipt $receipt): array|false
    {
        if ($this->lockedToken !== $entry['form_token']) {
            throw new RuntimeException('Write outside unit of work');
        }
        $ref = $receipt->purchaseReference;
        $key = $entry['entry_mode'] === 'member' ? 'member_entry' : 'asp_entry';
        if (isset($this->receipts[$entry['form_token']]) || $this->purchases[$ref][$key] !== null) {
            throw new D\SubmissionRace();
        }
        if ($this->submissionCollisions > 0) {
            $this->submissionCollisions--;
            throw new D\ReferenceCollision();
        }
        foreach ($this->receipts as $old) {
            if ($old->submissionReference === $entry['reference_id']) {
                throw new D\ReferenceCollision();
            }
        }
        // Independent expected values for test fixtures only. Never echo derived inputs as proof.
        [$payable, $percent] = match ([$entry['bill_amount'], $entry['discount_amount']]) {
            ['100.00', '10.00'] => ['90.00', '10.00'],
            ['100.00', '9.99'] => ['90.01', '9.99'],
            ['250.00', '25.00'] => ['225.00', '10.00'],
            default => throw new RuntimeException('Missing canonical fixture'),
        };
        $this->purchases[$ref][$key] = array_replace($entry, [
            'payable_amount' => $payable, 'discount_percent' => $percent,
            'created_at' => 1000, 'context' => $context,
        ]);
        $this->purchases[$ref]['offer_id'] ??= $context['offer_id'] ?? null;
        $this->receipts[$entry['form_token']] = $receipt;
        if ($this->failSave) {
            throw new RuntimeException('private storage diagnostic');
        }
        $row = $this->purchases[$ref][$key];
        return $this->declineSave ? false : $this->readbackOverrides + $row['context'] + array_intersect_key(
            $row, array_flip(['bill_amount', 'discount_amount', 'payable_amount', 'discount_percent'])
        );
    }
}

function requestFor(Boundary $owner, ?string $reference = null): array
{
    return [
        'action' => $reference === null ? 'initiate' : 'join',
        'purchase_reference' => $reference,
        'form_token' => $owner->issue(),
        'csrf_token' => $owner->csrf,
        'member_code' => 'M-TEST', 'asp_code' => 'ASP-TEST',
        'bill_amount' => '100', 'discount_amount' => '10.0',
    ];
}

function snapshot(): array
{
    $common = [
        'purchase_id' => 5, 'status' => 'pending', 'created_at' => 1000,
        'bill_amount' => '100.00', 'discount_amount' => '10.0', 'payable_amount' => '90.00',
    ];
    return [
        'purchase_id' => '5', 'purchase_reference' => 'test-reference', 'reconciliation_required' => false,
        'member_id' => '11', 'asp_id' => '22', 'card_id' => '90', 'offer_id' => 'O1',
        'member_entry' => $common + ['entry_mode' => 'member', 'member_id' => 11, 'asp_id' => null],
        'asp_entry' => $common + ['entry_mode' => 'ASP', 'member_id' => null, 'asp_id' => 22],
    ];
}

function replayOf(array $initial): array
{
    return [
        'success' => true, 'code' => 'REPLAYED',
        'purchase_reference' => $initial['purchase_reference'], 'reference_id' => $initial['reference_id'],
    ];
}
