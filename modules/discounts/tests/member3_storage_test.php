<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    define('DISCOUNT_CLI_TESTS', true);

    function has_role(string $role): bool
    {
        return $role === 'admin' && \AaplaSarthi\Discounts\Tests\Storage\Fixtures::$admin;
    }
}

namespace AaplaSarthi\Discounts\Tests\Storage {
    use AaplaSarthi\Discounts as D;
    use AaplaSarthi\Discounts\Tests\Boundary;
    use AaplaSarthi\Discounts\Tests\BridgeSession;
    use AaplaSarthi\Discounts\Tests\ValidationDouble;
    use Closure;
    use PDO;
    use PDOException;
    use PDOStatement;
    use RuntimeException;
    use Throwable;

    require_once __DIR__ . '/../storage/transaction_store.php';
    require_once __DIR__ . '/../storage/review.php';
    require_once __DIR__ . '/../storage/history.php';
    require_once __DIR__ . '/../storage/reminders.php';
    require_once __DIR__ . '/../workflow/member2_adapter.php';
    require_once __DIR__ . '/integration/doubles.php';
    require_once __DIR__ . '/integration/member2_doubles.php';

    const PURCHASE_ID = '18446744073709551614';
    const PURCHASE_REFERENCE = 'PUR-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    const CONTEXT = [
        'card_number' => null, 'service_delivered' => 'Eye exam', 'card_id' => '90',
        'card_type' => 'health', 'package_id' => 'P2', 'category_id' => '3', 'offer_id' => 'O1',
    ];
    const AMOUNTS = [
        'bill_amount' => '100.00', 'discount_amount' => '10.00',
        'payable_amount' => '90.00', 'discount_percent' => '10.00',
    ];

    final class Fixtures
    {
        public static bool $admin = false;
        public static int $checks = 0;
    }

    function same(mixed $expected, mixed $actual, string $label): void
    {
        if ($expected !== $actual) {
            throw new \LogicException($label);
        }
        Fixtures::$checks++;
    }

    function raises(string $type, callable $action): void
    {
        try {
            $action();
        } catch (Throwable $error) {
            same($type, $error::class, 'exception class');
            return;
        }
        same($type, null, 'expected exception');
    }

    /** Scripts responses to prepared statements. No driver, connection or database is created. */
    final class ScriptedPdo extends PDO
    {
        public array $steps = [];
        public array $events = [];
        public string $lastSql = '';
        public array $insertIds = [];
        public array $evidence = [];
        public bool $loseCommit = false;
        private ?array $before = null;

        public function __construct() {}

        public function getAttribute(int $attribute): mixed
        {
            return match ($attribute) {
                PDO::ATTR_DRIVER_NAME => 'mysql',
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
                default => throw new \LogicException('Unexpected PDO attribute.'),
            };
        }

        public function beginTransaction(): bool
        {
            same(null, $this->before, 'begin on idle connection');
            $this->before = $this->evidence;
            $this->events[] = 'begin';
            return true;
        }

        public function inTransaction(): bool
        {
            return $this->before !== null;
        }

        public function rollBack(): bool
        {
            $this->events[] = 'rollback';
            $this->evidence = $this->before;
            $this->before = null;
            return true;
        }

        public function commit(): bool
        {
            $this->events[] = 'commit';
            $this->before = null;
            if ($this->loseCommit) {
                throw mysqlError(2013);
            }
            return true;
        }

        public function lastInsertId(?string $name = null): string|false
        {
            return array_shift($this->insertIds) ?? false;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return new ScriptedStatement($this, $query);
        }

        public function expect(
            string $fragment,
            array|Closure $params = [],
            array|Closure|Throwable $response = [],
        ): void
        {
            $this->steps[] = [$fragment, $params, $response];
        }

        public function run(string $sql, array $params): array
        {
            $this->lastSql = $sql;
            [$fragment, $expected, $response] = array_shift($this->steps)
                ?? throw new \LogicException('Unexpected statement.');
            same(true, str_contains($sql, $fragment), 'query order: ' . $fragment);
            if ($expected instanceof Closure) {
                $expected = $expected($params);
            }
            ksort($params);
            ksort($expected);
            same($expected, $params, 'bound values: ' . $fragment);
            preg_match_all('/:(\w+)/', $sql, $placeholders);
            sort($placeholders[1]);
            same($placeholders[1], array_keys($params), 'exact placeholders: ' . $fragment);
            if ($fragment === 'SELECT RELEASE_LOCK') {
                same(false, $this->inTransaction(), 'release after transaction end');
            }
            if ($fragment === 'SELECT GET_LOCK') {
                same(true, $this->inTransaction(), 'lock during transaction');
            }
            $this->events[] = $fragment;
            if ($response instanceof Throwable) {
                throw $response;
            }
            return $response instanceof Closure ? $response() : $response;
        }
    }

    final class ScriptedStatement extends PDOStatement
    {
        private array $rows = [];

        public function __construct(private ScriptedPdo $pdo, private string $sql) {}

        public function execute(?array $params = null): bool
        {
            $this->rows = $this->pdo->run($this->sql, $params ?? []);
            return true;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            $row = array_shift($this->rows);
            return $row === null ? false : array_values($row)[$column];
        }

        public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
            int $cursorOffset = 0): mixed
        {
            return array_shift($this->rows) ?? false;
        }

        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            return $this->rows;
        }

        public function rowCount(): int
        {
            return 1;
        }
    }

    final class EvidenceDouble implements D\DiscountStorageEvidence
    {
        public ?bool $hold = false;
        public bool $dropContext = false;

        public function __construct(private ScriptedPdo $connection) {}

        public function readReceipt(PDO $pdo, string $formToken): ?D\DiscountReceipt
        {
            same($this->connection, $pdo, 'receipt PDO identity');
            same(true, $pdo->inTransaction(), 'receipt within transaction');
            return $this->connection->evidence['receipts'][$formToken] ?? null;
        }

        public function reconciliationRequired(PDO $pdo, string $purchaseId): bool
        {
            same($this->connection, $pdo, 'hold PDO identity');
            same(PURCHASE_ID, $purchaseId, 'hold purchase ID');
            return $this->hold ?? throw new RuntimeException('Authoritative clearance is missing.');
        }

        public function persistSubmission(
            PDO $pdo,
            string $submissionId,
            string $formToken,
            D\DiscountReceipt $receipt,
            array $context,
        ): void {
            same($this->connection, $pdo, 'storage PDO identity');
            same(true, $pdo->inTransaction(), 'evidence within transaction');
            $this->connection->evidence['receipts'][$formToken] = $receipt;
            $this->connection->evidence['context'][$submissionId] = $context;
        }

        public function readContext(PDO $pdo, string $submissionId): array
        {
            same($this->connection, $pdo, 'context PDO identity');
            $stored = $this->connection->evidence['context'][$submissionId];
            if ($this->dropContext) {
                unset($stored['card_number']);
            }
            return $stored;
        }
    }

    function mysqlError(int $number): PDOException
    {
        $error = new PDOException('Simulated database diagnostic.');
        $error->errorInfo = ['HY000', $number, 'Simulated database diagnostic.'];
        return $error;
    }

    function fixture(): array
    {
        $pdo = new ScriptedPdo();
        $evidence = new EvidenceDouble($pdo);
        return [$pdo, $evidence, new D\PdoDiscountTransactionStore($pdo, $evidence)];
    }

    function lockName(string $token): array
    {
        return ['lock_name' => hash('sha256', 'aapla-sarthi:discount:' . $token)];
    }

    function scriptToken(ScriptedPdo $pdo, string $token, bool $exists = false): void
    {
        $pdo->expect('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->expect('SELECT GET_LOCK', lockName($token), [[1]]);
        $pdo->expect('SELECT form_token', ['token' => $token], $exists ? [[$token]] : []);
    }

    function submission(string $role): array
    {
        $member = $role === 'member';
        return [
            'purchase_id' => PURCHASE_ID,
            'reference_id' => $member ? 'SUB-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' : 'SUB-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'form_token' => str_repeat($member ? 'a' : 'b', 64),
            'invoice_number' => $member ? null : 'BILL-9',
            'entry_mode' => $role,
            'entered_by' => $member ? '101' : '202',
            'member_id' => $member ? '11' : null,
            'asp_id' => $member ? null : '22',
            'status' => 'pending',
        ] + AMOUNTS;
    }

    function dbEntry(array $entry, string $id): array
    {
        return ['id' => $id, 'created_at' => '1760000000', 'verified_by' => null, 'verified_at' => null] + $entry;
    }

    function purchaseRow(array $entry): array
    {
        unset($entry['form_token']);
        return [
            'purchase_id' => PURCHASE_ID, 'purchase_reference' => PURCHASE_REFERENCE,
            'purchase_member_id' => 11, 'purchase_asp_id' => '22',
            'purchase_card_id' => '90', 'entry_offer_id' => 'O1',
            'participant_authored' => 1,
        ] + $entry;
    }

    function scriptPurchase(ScriptedPdo $pdo, ?Throwable $error = null): void
    {
        $pdo->expect('INSERT INTO discount_purchases', [
            'reference' => PURCHASE_REFERENCE, 'member_id' => '11', 'asp_id' => '22',
            'card_id' => '90', 'selected_member_id' => '11',
        ], $error ?? []);
        if ($error === null) {
            $pdo->insertIds[] = PURCHASE_ID;
        }
    }

    function scriptSave(ScriptedPdo $pdo, array $entry, array $readback): void
    {
        $pdo->expect('INSERT INTO discount_transactions', $entry);
        $pdo->insertIds[] = $readback['id'];
        $pdo->expect('dt.id = CAST(:id AS UNSIGNED)', ['id' => $readback['id']], [$readback]);
    }

    function save(D\PdoDiscountTransactionStore $store, array $entry): array
    {
        $receipt = new D\DiscountReceipt(str_repeat('0', 64), PURCHASE_REFERENCE, $entry['reference_id']);
        return $store->saveSubmission($entry, CONTEXT, $receipt);
    }

    function start(D\PdoDiscountTransactionStore $store, array $entry): array
    {
        return $store->atomic(static function () use ($store, $entry): array {
            same(null, $store->lockReceipt($entry['form_token']), 'confirmed receipt absence');
            same(PURCHASE_ID, $store->createPurchase(PURCHASE_REFERENCE, '11', '22', '90'), 'unsigned purchase ID');
            return save($store, $entry);
        });
    }

    function listedEntry(string $alias, ?array $entry): array
    {
        $columns = [];
        foreach (['reference_id', 'status', 'created_at', 'verified_at', ...array_keys(AMOUNTS)] as $field) {
            $columns[$alias . '_' . $field] = $entry[$field] ?? null;
        }
        return $columns;
    }

    function checkPurchaseLists(): void
    {
        $pdo = new ScriptedPdo();
        $member = new D\DiscountParticipant(101, 'member', 11);
        $asp = new D\DiscountParticipant(202, 'asp', 22);
        $purchase = [
            'purchase_reference' => PURCHASE_REFERENCE, 'purchase_created_at' => '1760000000',
            'member_submission_status' => 'submitted', 'asp_submission_status' => 'submitted',
        ];
        $memberRow = dbEntry(submission('member'), '90');
        $aspRow = [
            'status' => 'verified', 'verified_at' => '1760000100', 'discount_amount' => '8.00',
            'payable_amount' => '92.00', 'discount_percent' => '8.00',
        ] + dbEntry(submission('ASP'), '91');
        foreach ([[$member, 'members', 'member_id', $memberRow], [$asp, 'service_providers', 'asp_id', $aspRow]]
            as [$actor, $table, $profile, $ownRow]) {
            $pdo->expect("JOIN {$table} profile", [
                'profile_id' => $actor->profileId, 'account_id' => $actor->userId, 'own_mode' => $actor->entryMode,
                'from_date' => '2025-10-01 00:00:00', 'to_date' => '2025-10-31 23:59:59',
                'verification_status' => $ownRow['status'],
            ], [$purchase + listedEntry('own_entry', $ownRow)]);
            $page = D\list_discount_history($pdo, $actor, filters: [
                'from_date' => '2025-10-01', 'to_date' => '2025-10-31', 'verification_status' => $ownRow['status'],
            ]);
            same([
                'items' => [[
                    'purchase_reference' => PURCHASE_REFERENCE, 'purchase_created_at' => 1760000000,
                    'submission_status' => 'both_submitted', 'missing_party' => null,
                    'entry_mode' => $actor->entryMode, 'comparison' => 'unresolved',
                    'reference_id' => $ownRow['reference_id'], 'status' => $ownRow['status'], 'created_at' => 1760000000,
                    'verified_at' => $actor->entryMode === 'ASP' ? 1760000100 : null,
                ] + array_replace(AMOUNTS, array_intersect_key($ownRow, AMOUNTS))],
                'has_more' => false,
            ], $page, 'history exposes only the caller submission and purchase progress');
            same(true, str_contains($pdo->lastSql, "profile.id = dp.{$profile} AND profile.user_id = CAST(:account_id AS UNSIGNED)"),
                'history rechecks ownership from the trusted account');
            same(true, str_contains($pdo->lastSql, 'own_entry.status = :verification_status'), 'history filters the caller entry');
            same(false, str_contains($pdo->lastSql, 'form_token'), 'history SQL excludes private form tokens');
        }

        $pdo->expect('own_entry.entry_mode = :own_mode', ['profile_id' => '11', 'account_id' => '101', 'own_mode' => 'member'], [
            ['member_submission_status' => 'pending'] + $purchase + listedEntry('own_entry', null),
        ]);
        $missing = D\list_discount_history($pdo, $member)['items'][0];
        same('member_pending', $missing['submission_status'], 'history includes a purchase awaiting the caller');
        same('member', $missing['missing_party'], 'missing party from submission presence');
        same(null, $missing['reference_id'], 'missing submission has no receipt');
        same(array_fill_keys(array_keys(AMOUNTS), null), array_intersect_key($missing, AMOUNTS), 'missing submission has no amounts');

        same(['items' => [], 'has_more' => false], D\list_admin_discount_purchases($pdo), 'Admin purchase list checks role before SQL');
        Fixtures::$admin = true;
        $adminRow = ['purchase_id' => PURCHASE_ID, 'member_id' => 11, 'asp_id' => '22', 'participant_authored' => 1]
            + $purchase + listedEntry('member_entry', $memberRow) + listedEntry('asp_entry', $aspRow);
        $pdo->expect('ORDER BY dp.created_at DESC, dp.purchase_id DESC LIMIT 2 OFFSET 3', [
            'member_id' => '11', 'asp_id' => '22', 'submission_status' => 'both_submitted',
            'member_status' => 'verified', 'asp_status' => 'verified',
        ], [$adminRow, ['purchase_id' => '42', 'purchase_reference' => 'PUR-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'] + $adminRow]);
        $list = D\list_admin_discount_purchases($pdo, 1, 3, [
            'member_id' => 11, 'asp_id' => '22', 'submission_status' => 'both_submitted', 'verification_status' => 'verified',
        ]);
        same(true, $list['has_more'], 'Admin pagination detects a next purchase');
        same(1, count($list['items']), 'two role entries occupy one item');
        same(PURCHASE_ID, $list['items'][0]['purchase_id'], 'large Admin purchase ID remains exact');
        same($memberRow['reference_id'], $list['items'][0]['member_entry']['reference_id'], 'Admin sees Member receipt');
        same($aspRow['reference_id'], $list['items'][0]['asp_entry']['reference_id'], 'Admin sees ASP receipt');
        same('100.00', $list['items'][0]['member_entry']['bill_amount'], 'Admin sees Member financial detail');
        same('92.00', $list['items'][0]['asp_entry']['payable_amount'], 'Admin sees independent ASP financial detail');
        same(true, str_contains($pdo->lastSql, 'member_entry.status = :member_status OR asp_entry.status = :asp_status'),
            'Admin verification filter considers either entry');

        $pdo->expect('CAST(dp.purchase_reference AS BINARY) = CAST(:exact_reference AS BINARY)', [
            'purchase_reference' => PURCHASE_REFERENCE, 'exact_reference' => PURCHASE_REFERENCE,
        ]);
        same(['items' => [], 'has_more' => false], D\list_admin_discount_purchases($pdo, filters: [
            'purchase_reference' => PURCHASE_REFERENCE,
        ]), 'exact reference filter can return an empty page');
        $pdo->expect('FROM discount_purchases dp', [], mysqlError(2006));
        raises(PDOException::class, static fn() => D\list_admin_discount_purchases($pdo));
        Fixtures::$admin = false;

        foreach ([
            ['asp_id' => '22'],
            ['from_date' => '2025-02-29'],
            ['from_date' => '2025-11-01', 'to_date' => '2025-10-31'],
            ['submission_status' => 'verified'],
            ['verification_status' => 'both_submitted'],
        ] as $filters) {
            raises(\InvalidArgumentException::class, static fn() => D\list_discount_history($pdo, $member, filters: $filters));
        }
        raises(\InvalidArgumentException::class, static fn() => D\list_discount_history($pdo, $member, limit: 101));
        same([], $pdo->steps, 'purchase list queries completed');
    }

    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        checkPurchaseLists();
        foreach ([['member', 'ASP'], ['ASP', 'member']] as [$first, $second]) {
            [$pdo, , $store] = fixture();
            $firstEntry = submission($first);
            $secondEntry = submission($second);
            $firstRow = dbEntry($firstEntry, '18446744073709551613');
            $secondRow = dbEntry($secondEntry, '18446744073709551612');
            raises(RuntimeException::class, $store->transactionPdo(...));
            scriptToken($pdo, $firstEntry['form_token']);
            scriptPurchase($pdo);
            scriptSave($pdo, $firstEntry, $firstRow);
            $pdo->expect('SELECT RELEASE_LOCK', lockName($firstEntry['form_token']), [[1]]);
            same(AMOUNTS + CONTEXT, start($store, $firstEntry), "$first starts with exact readback");
            same(['commit', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'commit before releasing token');

            scriptToken($pdo, $secondEntry['form_token']);
            $pdo->expect('WHERE purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [[PURCHASE_REFERENCE]]);
            $pdo->expect('WHERE dp.purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [purchaseRow($firstRow)]);
            scriptSave($pdo, $secondEntry, $secondRow);
            $pdo->expect('SELECT RELEASE_LOCK', lockName($secondEntry['form_token']), [[1]]);
            $store->atomic(static function () use ($pdo, $store, $first, $firstEntry, $secondEntry): array {
                same($pdo, $store->transactionPdo(), 'same PDO for Member 2');
                $store->lockReceipt($secondEntry['form_token']);
                $locked = $store->lockPurchase(PURCHASE_REFERENCE);
                $slot = $first === 'member' ? 'member_entry' : 'asp_entry';
                same($firstEntry['reference_id'], $locked[$slot]['reference_id'], 'first submission stays separate');
                same(null, $locked[$first === 'member' ? 'asp_entry' : 'member_entry'], 'other slot starts empty');
                same(1760000000, $locked[$slot]['created_at'], 'entry timestamp in seconds');
                same(false, $locked['reconciliation_required'], 'clearance from authoritative fixture');
                return save($store, $secondEntry);
            });
            same(2, count($pdo->evidence['receipts']), 'two distinct receipts');
            same(null, D\get_discount_review($pdo, PURCHASE_REFERENCE), 'non-Admin denied before SQL');
            Fixtures::$admin = true;
            $pdo->expect('LEFT JOIN discount_transactions dt', ['reference' => PURCHASE_REFERENCE], [
                purchaseRow($firstRow), purchaseRow($secondRow),
            ]);
            $review = D\get_discount_review($pdo, PURCHASE_REFERENCE);
            same('member', $review['member_entry']['entry_mode'], 'Admin has Member slot');
            same('ASP', $review['asp_entry']['entry_mode'], 'Admin has ASP slot');
            same(null, $review['member_entry']['invoice_number'], 'optional Member invoice stays null');
            same('BILL-9', $review['asp_entry']['invoice_number'], 'ASP invoice stays independent');
            same(false, array_key_exists('form_token', $review['asp_entry']), 'private token is absent');
            same(null, $review['reconciliation_required'], 'review has no fabricated clearance');
            $wrongCase = strtoupper(PURCHASE_REFERENCE);
            $pdo->expect('LEFT JOIN discount_transactions dt', ['reference' => $wrongCase], [purchaseRow($firstRow)]);
            same(null, D\get_discount_review($pdo, $wrongCase), 'case-folded DB match is inaccessible');
            Fixtures::$admin = false;
            same([], $pdo->steps, 'both submission paths used every expected statement');
        }

        $entry = submission('member');
        $token = $entry['form_token'];
        [$pdo, , $store] = fixture();
        $pdo->expect('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->expect('SELECT GET_LOCK', lockName($token), [[0]]);
        raises(D\DiscountRolledBack::class, static fn() => start($store, $entry));
        same(['SELECT GET_LOCK', 'rollback'], array_slice($pdo->events, -2), 'lock timeout stops before purchase access');
        same([], $pdo->steps, 'a timed-out attempt has no lock to release');

        foreach (['trigger changed amount', 'context lost a null field'] as $fault) {
            [$pdo, $evidence, $store] = fixture();
            $readback = dbEntry($entry, '90');
            if ($fault === 'trigger changed amount') {
                $readback['payable_amount'] = '89.99';
            } else {
                $evidence->dropContext = true;
            }
            scriptToken($pdo, $token);
            scriptPurchase($pdo);
            scriptSave($pdo, $entry, $readback);
            $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
            raises(D\DiscountRolledBack::class, static fn() => start($store, $entry));
            same(['rollback', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), $fault);
            same([], $pdo->evidence, 'failed save leaves no acknowledgement or context');
            same([], $pdo->steps, 'failed save stops at rollback');
        }

        [$pdo, , $store] = fixture();
        scriptToken($pdo, $token, true);
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        raises(D\DiscountRolledBack::class, static fn() => $store->atomic(static fn() => [$store->lockReceipt($token)]));
        same(['rollback', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'existing token without evidence fails safely');

        [$pdo, $evidence, $store] = fixture();
        $evidence->hold = null;
        scriptToken($pdo, $token);
        $pdo->expect('WHERE purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [[PURCHASE_REFERENCE]]);
        $pdo->expect('WHERE dp.purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [
            purchaseRow(dbEntry(submission('ASP'), '90')),
        ]);
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        raises(D\DiscountRolledBack::class, static fn() =>
            $store->atomic(static function () use ($store, $token): array {
                $store->lockReceipt($token);
                return [$store->lockPurchase(PURCHASE_REFERENCE)];
            }));
        same(['rollback', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'missing hold decision blocks the join');

        [$pdo, , $store] = fixture();
        scriptToken($pdo, $token);
        scriptPurchase($pdo, mysqlError(1062));
        $pdo->expect('SELECT 1 FROM discount_purchases', ['reference' => PURCHASE_REFERENCE], [[1]]);
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        raises(D\ReferenceCollision::class, static fn() => start($store, $entry));
        same(['rollback', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'reference retry after rollback and release');

        scriptToken($pdo, $token);
        scriptPurchase($pdo);
        $pdo->expect('INSERT INTO discount_transactions', $entry, mysqlError(1062));
        $pdo->expect('AS competing', array_intersect_key($entry, array_flip(['purchase_id', 'entry_mode', 'reference_id', 'form_token'])), [
            ['competing' => '1', 'reference_collision' => '0'],
        ]);
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        raises(D\SubmissionRace::class, static fn() => start($store, $entry));
        same(['rollback', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'slot or token retry after rollback and release');
        same([], $pdo->steps, 'one adapter can retry after a confirmed rollback');

        [$pdo, , $store] = fixture();
        $pdo->loseCommit = true;
        scriptToken($pdo, $token);
        scriptPurchase($pdo);
        scriptSave($pdo, $entry, dbEntry($entry, '90'));
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        raises(D\DiscountOutcomeUnknown::class, static fn() => start($store, $entry));
        raises(RuntimeException::class, static fn() => $store->atomic(static fn() => []));
        same(['commit', 'SELECT RELEASE_LOCK'], array_slice($pdo->events, -2), 'lost commit acknowledgement never retries');

        [$pdo, , $store] = fixture();
        $boundary = new Boundary();
        $validator = new ValidationDouble();
        $token = $boundary->issue();
        $request = [
            'action' => 'initiate', 'form_token' => $token, 'csrf_token' => $boundary->csrf,
            'bill_amount' => '100.00', 'discount_amount' => '10.00',
        ];
        $digest = hash('sha256', json_encode([
            'discount-v1', $token, '101', 'member', '11', 'initiate', null, D\discount_request_details($request),
        ], JSON_THROW_ON_ERROR));
        $receipt = new D\DiscountReceipt($digest, PURCHASE_REFERENCE, $entry['reference_id']);
        $pdo->evidence['receipts'][$token] = $receipt;
        foreach ([$request, ['invoice_number' => 'CHANGED'] + $request] as $index => $retry) {
            scriptToken($pdo, $token, true);
            $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
            $response = D\submit_discount($retry, $boundary, $validator, $store);
            same($index === 0 ? 'REPLAYED' : 'RETRY_CONFLICT', $response['code'], 'workflow replay uses immutable acknowledgement');
        }
        same(0, $validator->calls, 'receipt recovery skips validation and write');
        scriptToken($pdo, $token, true);
        $pdo->expect('SELECT form_token', ['token' => $token], [[$token]]);
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        $store->atomic(static function () use ($store, $token, $receipt): array {
            same($receipt, $store->lockReceipt($token), 'first locked receipt read');
            same($receipt, $store->lockReceipt($token), 'second receipt read without reacquiring named lock');
            return [];
        });
        same([], $pdo->steps, 'replays finish without purchase access');

        [$pdo, , $store] = fixture();
        $boundary = new Boundary('asp');
        BridgeSession::$id = '202';
        BridgeSession::$role = 'asp';
        $token = $boundary->issue();
        $request = [
            'action' => 'join', 'purchase_reference' => PURCHASE_REFERENCE,
            'form_token' => $token, 'csrf_token' => $boundary->csrf,
            'member_code' => 'M-TEST', 'asp_code' => 'ASP-TEST', 'service_delivered' => 'Eye exam',
            'bill_amount' => '100.00', 'discount_amount' => '10.00', 'invoice_number' => 'BILL-9',
        ];
        scriptToken($pdo, $token);
        $pdo->expect('FROM users u', ['id' => '202', 'role' => 'asp'], [['id' => '202']]);
        $pdo->expect('FROM members m', ['member_code' => 'M-TEST', 'card_number' => 'M-TEST'], [['id' => 11, 'user_id' => 101]]);
        $pdo->expect('FROM service_providers', ['code' => 'ASP-TEST'], [['id' => '22', 'user_id' => '202']]);
        $pdo->expect('WHERE purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [[PURCHASE_REFERENCE]]);
        $pdo->expect('WHERE dp.purchase_reference = :reference FOR UPDATE', ['reference' => PURCHASE_REFERENCE], [
            purchaseRow(dbEntry(submission('member'), '90')),
        ]);
        $generated = null;
        $joinEntry = ['form_token' => $token] + submission('ASP');
        $pdo->expect('INSERT INTO discount_transactions', static function (array $params) use ($joinEntry, &$generated): array {
            $generated = $params['reference_id'];
            same(true, (new D\DiscountReferences())->acceptsSubmission($generated), 'workflow generates the submission reference');
            return ['reference_id' => $generated] + $joinEntry;
        });
        $pdo->insertIds[] = '91';
        $pdo->expect('dt.id = CAST(:id AS UNSIGNED)', ['id' => '91'], static function () use ($joinEntry, &$generated): array {
            return [dbEntry(['reference_id' => $generated] + $joinEntry, '91')];
        });
        $pdo->expect('SELECT RELEASE_LOCK', lockName($token), [[1]]);
        $validator = new D\Member2DiscountValidator(static function (PDO $db, array $ids, string $date, array $asked) use ($pdo): array {
            same($pdo, $db, 'Member 2 resolver receives the write PDO');
            same(true, $db->inTransaction(), 'Member 2 resolver runs inside the transaction');
            same(['card_number' => null, 'service_delivered' => 'Eye exam'], $asked, 'resolver receives requested context');
            $day = new \DateTimeImmutable($date);
            return [
                'membership' => [
                    'member_id' => '11', 'lookup_code' => 'M-TEST', 'card_id' => 90, 'card_type' => 'health',
                    'package_id' => 'P2', 'payment_verified' => true, 'status' => 'active',
                    'activation_date' => $day->modify('-1 day')->format('Y-m-d'),
                    'expiry_date' => $day->modify('+1 day')->format('Y-m-d'), 'allowed_category_ids' => ['3'],
                ],
                'partner' => ['id' => '22', 'category_id' => '3', 'active' => true, 'authorised' => true],
                'offer' => [
                    'id' => 'O1', 'partner_id' => '22', 'category_id' => '3', 'approved' => true, 'conditions_met' => true,
                    'type' => 'percentage', 'min_percent' => '9', 'max_percent' => '11',
                ],
                'verified_context' => ['card_number' => null, 'service_delivered' => 'Eye exam'],
            ];
        });
        $joined = D\submit_discount($request, $boundary, $validator, $store);
        same('ACCEPTED', $joined['code'], 'Member 6 and Member 2 compose with Member 3 storage');
        same('both_submitted', $joined['submission_status'], 'workflow completes the original purchase');
        same(PURCHASE_REFERENCE, $joined['purchase_reference'], 'workflow keeps the existing purchase reference');
        same($generated, $joined['reference_id'], 'workflow returns the stored second receipt');
        same(CONTEXT, $pdo->evidence['context']['91'], 'storage preserves the real adapter context keys');
        same([], $pdo->steps, 'workflow join consumes the exact SQL sequence');

        [$pdo] = fixture();
        $pdo->expect('profile.id = dp.asp_id AND profile.user_id = CAST(:account_id AS UNSIGNED)', [
            'account_id' => '202', 'profile_id' => '22', 'own_mode' => 'ASP', 'other_mode' => 'member',
        ], [['purchase_reference' => PURCHASE_REFERENCE, 'created_at' => '1760000000']]);
        same([['purchase_reference' => PURCHASE_REFERENCE, 'created_at' => 1760000000]],
            D\list_pending_discount_purchases($pdo, new D\DiscountParticipant(202, 'asp', 22)), 'pending picker exposes only reference and time');
        $params = ['purchase_id' => PURCHASE_ID, 'recipient_type' => 'ASP'];
        $pdo->expect('FROM discount_submission_reminders', $params);
        same(null, D\get_discount_reminder_schedule($pdo, PURCHASE_ID, 'ASP'), 'confirmed absent schedule');
        $pdo->expect('FROM discount_submission_reminders', $params, mysqlError(2006));
        raises(PDOException::class, static fn() => D\get_discount_reminder_schedule($pdo, PURCHASE_ID, 'ASP'));
        $pdo->expect('ORDER BY attempt_number', ['reminder_id' => '7'], [
            ['attempt_number' => '1', 'attempt_status' => 'sent', 'attempted_at' => '1760000000', 'sent_at' => '1760000001'],
        ]);
        same([['attempt_number' => 1, 'attempt_status' => 'sent', 'attempted_at' => 1760000000, 'sent_at' => 1760000001]],
            D\list_discount_reminder_attempts($pdo, '7'), 'attempts contain normalised times and count');
        same([], $pdo->steps, 'read queries completed');
        printf("Member 3 storage: %d checks passed.\n", Fixtures::$checks);
    } catch (Throwable $error) {
        fprintf(STDERR, "Member 3 storage test failed at %s:%d (%s): %s\n",
            basename($error->getFile()), $error->getLine(), $error::class, $error->getMessage());
        exit(1);
    }
}
