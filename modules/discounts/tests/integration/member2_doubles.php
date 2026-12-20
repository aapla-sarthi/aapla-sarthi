<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_CLI_TESTS')) {
        exit(1);
    }
    // Define auth doubles only inside the isolated CLI runner, never alongside shared auth.
    if (function_exists('current_user_id') || function_exists('current_user_role')) {
        throw new RuntimeException('Expected an isolated test process.');
    } else {
        function current_user_id(): int|string|null
        {
            return \AaplaSarthi\Discounts\Tests\BridgeSession::$id;
        }

        function current_user_role(): ?string
        {
            return \AaplaSarthi\Discounts\Tests\BridgeSession::$role;
        }
    }
}

namespace AaplaSarthi\Discounts\Tests {
    use AaplaSarthi\Discounts as D;
    use Closure;
    use DateTimeImmutable;
    use PDO;
    use PDOException;
    use PDOStatement;
    use RuntimeException;

    final class BridgeSession
    {
        public static int|string|null $id = null;
        public static ?string $role = null;
    }

    /** No driver or connection. Emulate just the three prepared reads performed by Member 2. */
    final class BridgePdo extends PDO
    {
        public array $queries = [];
        public bool $active = true;
        public bool $throw = false;
        public array $members = [['id' => 11, 'user_id' => 101]];
        public array|false $partner = ['id' => '22', 'user_id' => 202];

        public function __construct(private Closure $activeTransaction) {}

        public function inTransaction(): bool
        {
            return ($this->activeTransaction)();
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if (!$this->inTransaction() || $this->throw) {
                throw new PDOException('private PDO detail');
            }
            $kind = match (true) {
                str_contains($query, 'FROM users u') => 'account',
                str_contains($query, 'FROM members m') => 'membership',
                str_contains($query, 'FROM service_providers') => 'provider',
                default => throw new RuntimeException('Unexpected query'),
            };
            return new BridgeStatement($this, $kind);
        }
    }

    final class BridgeStatement extends PDOStatement
    {
        public function __construct(private BridgePdo $db, private string $kind) {}

        public function execute(?array $params = null): bool
        {
            $this->db->queries[] = [$this->kind, $params];
            return true;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            return $this->db->active ? BridgeSession::$id : false;
        }

        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            return $this->db->members;
        }

        public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
            int $cursorOffset = 0): mixed
        {
            return $this->db->partner;
        }
    }

    final class BridgeStore extends MemoryStore implements D\DiscountTransactionStore
    {
        public BridgePdo $pdo;
        public bool $offline = false;
        public bool $throwOnLock = false;
        public array $lookups = [];
        public array $factsCalls = [];
        public array $overrides = [];
        public ?string $fault = null;

        public function __construct()
        {
            $this->pdo = new BridgePdo(fn(): bool => $this->inside && !$this->offline);
        }

        public function transactionPdo(): PDO
        {
            return $this->pdo;
        }

        public function lockPurchase(string $reference): ?array
        {
            $this->lookups[] = $reference;
            if ($this->throwOnLock) {
                throw new RuntimeException('private lookup detail');
            }
            return parent::lockPurchase($reference);
        }

        /** Fixed trusted test evidence. Never manufacture evidence from requested values. */
        public function facts(PDO $pdo, array $verified, string $day, array $requested): array|false|null
        {
            if ($pdo !== $this->pdo || !$pdo->inTransaction()) {
                throw new RuntimeException('Wrong connection or transaction');
            }
            $this->factsCalls[] = [$verified, $requested];
            if ($this->fault === 'missing') {
                return null;
            }
            if ($this->fault === 'denied') {
                return false;
            }
            if ($this->fault === 'exception') {
                throw new RuntimeException('private evidence detail');
            }
            if ($this->fault === 'lost') {
                $this->offline = true;
            }
            $today = new DateTimeImmutable($day);
            $facts = [
                'membership' => [
                    'member_id' => '11', 'lookup_code' => 'M-TEST',
                    'card_id' => 90, 'card_type' => 'health', 'package_id' => 'P2',
                    'payment_verified' => true, 'status' => 'active',
                    'activation_date' => $today->modify('-1 day')->format('Y-m-d'),
                    'expiry_date' => $today->modify('+1 day')->format('Y-m-d'),
                    'allowed_category_ids' => ['3'],
                ],
                'partner' => ['id' => 22, 'category_id' => '3', 'active' => true, 'authorised' => true],
                'offer' => [
                    'id' => 'O1', 'partner_id' => '22', 'category_id' => '3',
                    'approved' => true, 'conditions_met' => true, 'type' => 'percentage',
                    'min_percent' => '9', 'max_percent' => '11',
                ],
                'verified_context' => ['card_number' => null, 'service_delivered' => null],
            ];
            return array_replace_recursive($facts, $this->overrides);
        }

        public function send(Boundary $actor, array $request, bool $useActor = true): array
        {
            if ($useActor) {
                BridgeSession::$id = $actor->actor->userId;
                BridgeSession::$role = strtolower($actor->actor->entryMode);
            }
            $adapter = new D\Member2DiscountValidator($this->facts(...));
            return D\submit_discount($request, $actor, $adapter, $this);
        }
    }
}
