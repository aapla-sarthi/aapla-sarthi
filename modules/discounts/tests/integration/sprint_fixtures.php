<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli' || !defined('DISCOUNT_SPRINT_TESTS') || PDO::getAvailableDrivers() !== []) {
    exit(1);
}
require_once __DIR__ . '/../../workflow/entry_controller.php';
require_once __DIR__ . '/../../workflow/admin_review.php';
require_once __DIR__ . '/../../history/history_service.php';

// Offline CLI only. Never load .env, open a session or resolve the footer's social links.
define('AAPLA_SARTHI_ROOT', __DIR__);
function as_db(): ?PDO { return null; }
if (!defined('DISCOUNT_SHARED_AUTH_TEST')) {
    function is_logged_in(): bool { return true; }
    function current_user_id(): string { return ['member'=>'101','asp'=>'202','admin'=>'303'][SprintDb::$role]; }
    function current_user_role(): string { return SprintDb::$role; }
    function has_role(string|array $roles): bool { return in_array(current_user_role(), (array)$roles, true); }
    function require_role(string|array $roles, ?string $path = null): void {
        if (!has_role($roles)) throw new RuntimeException('Wrong fixture role');
    }
    function verify_csrf_token(?string $token): bool { return $token === 'csrf-ok' || $token === 'rotated'; }
    function generate_csrf_token(): string { return 'csrf-ok'; }
}
function get_db_connection(): PDO { return SprintDb::$db; }

/** Script the expected SQL responses. No parent constructor, database driver or connection. */
final class SprintStatement extends PDOStatement
{
    private array $rows = [];
    private array $bound = [];
    public function __construct(private SprintDb $db, private string $sql) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[ltrim((string)$param, ':')] = $value;
        return true;
    }
    public function execute(?array $params = null): bool
    {
        $this->rows = $this->db->answer($this->sql, $params ?? $this->bound);
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return array_values(array_shift($this->rows) ?? [])[$column] ?? false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) return array_map(static fn($r) => array_values($r)[0], $this->rows);
        return $this->rows;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return array_shift($this->rows) ?? false;
    }
    public function rowCount(): int
    {
        return str_contains($this->sql, 'INSERT INTO discount_purchases') ? 1 : 0;
    }
}

final class SprintDb extends PDO implements D\DiscountStorageEvidence
{
    public function verifiedEntry(int $id): void
    {
        $this->entries[$id] = array_replace($this->entries[$id], [
            'status'=>'verified', 'verified_by'=>'303', 'verified_at'=>1100,
        ]);
    }

    public static self $db;
    public static string $role = 'member';
    public array $purchases = [], $entries = [], $receipts = [], $context = [], $queries = [], $events = [], $loginInstances = [];
    public bool $unavailablePending = false, $unavailableReceipt = false, $unavailableCounts = false, $rollbackUnknown = false, $beginFails = false;
    public bool $active = true, $lost = false, $badReadback = false, $hold = false, $noFacts = false;
    public bool $holdUnrecorded = false;
    public string $card = 'H-123', $cardType = 'health', $verifiedCard = 'H-123';
    public array $schedules = [], $attempts = [];
    public array $noticeEvents = [], $adminAudit = [], $adminOriginals = [];
    private ?array $before = null;
    private string $last = '0';
    public function __construct() { self::$db = $this; }
    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql', PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT => false,
        };
    }
    public function inTransaction(): bool { return $this->before !== null; }
    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) throw new LogicException('Nested transaction');
        if ($this->beginFails) return false;
        $this->events[] = 'begin';
        $this->before = [$this->purchases, $this->entries, $this->receipts, $this->context,
            $this->noticeEvents, $this->adminAudit, $this->adminOriginals];
        return true;
    }
    public function commit(): bool
    {
        $this->events[] = 'commit';
        $this->before = null;
        if ($this->lost) {
            $this->lost = false;
            throw new PDOException('Synthetic lost acknowledgement');
        }
        return true;
    }
    public function rollBack(): bool
    {
        $this->events[] = 'rollback';
        [$this->purchases, $this->entries, $this->receipts, $this->context,
            $this->noticeEvents, $this->adminAudit, $this->adminOriginals] = $this->before;
        $this->before = null;
        return !$this->rollbackUnknown;
    }
    public function exec(string $statement): int|false
    {
        if (!str_starts_with($statement, 'SET TRANSACTION')) throw new LogicException('Unknown statement');
        return 0;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new SprintStatement($this, $query);
    }
    public function lastInsertId(?string $name = null): string|false { return $this->last; }
    public function readReceipt(PDO $pdo, string $formToken): ?D\DiscountReceipt
    {
        if ($pdo !== $this || !$pdo->inTransaction()) throw new LogicException('Wrong transaction');
        if ($this->unavailableReceipt) throw new RuntimeException('Receipt read unavailable');
        return $this->receipts[$formToken] ?? null;
    }
    public function reconciliationRequired(PDO $pdo, string $purchaseId): bool
    {
        if ($this->holdUnrecorded) {
            throw new D\DiscountReconciliationUnrecorded();
        }
        return $this->hold;
    }
    public function persistSubmission(PDO $pdo, string $submissionId, string $formToken, D\DiscountReceipt $receipt, array $context): void
    {
        if ($pdo !== $this || !$pdo->inTransaction()) throw new LogicException('Wrong transaction');
        $this->receipts[$formToken] = $receipt;
        $this->context[$submissionId] = $context;
    }
    public function readContext(PDO $pdo, string $submissionId): array { return $this->context[$submissionId]; }

    public function facts(PDO $pdo, array $verified, string $date, array $requested): ?array
    {
        if ($pdo !== $this || !$pdo->inTransaction()) throw new LogicException('Wrong transaction');
        if ($this->noFacts) return null;
        return [
            'membership'=>[
                'member_id'=>'11','lookup_code'=>'M-11','card_id'=>'41','card_type'=>$this->cardType,'package_id'=>'P2',
                'payment_verified'=>true,'status'=>'active','activation_date'=>'2020-01-01','expiry_date'=>'2099-12-31',
                'allowed_category_ids'=>['3'],
            ],
            'partner'=>['id'=>'22','category_id'=>'3','active'=>true,'authorised'=>true],
            'offer'=>['id'=>'O2','partner_id'=>'22','category_id'=>'3','approved'=>true,'conditions_met'=>true,
                'type'=>'percentage','min_percent'=>'9','max_percent'=>'11'],
            'verified_context'=>['card_number'=>$this->verifiedCard,'service_delivered'=>'Eye exam'],
        ];
    }

    public function answer(string $sql, array $args): array
    {
        // Shared session activity stays separate from the discount storage boundary.
        if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
            return [[0]];
        }
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
            return [[0]];
        }
        if (preg_match('/\ASELECT COUNT\(\*\)\s+FROM login_instances\b/', $sql)) {
            $instance = $this->loginInstances[(string) ($args[0] ?? '')] ?? null;
            return [[(int) ($instance !== null && $instance['revoked'] === false)]];
        }
        if (preg_match('/\AINSERT INTO login_instances\b/', $sql)) {
            $this->loginInstances[(string) $args[0]] = [
                'user_id'=>(string) $args[1], 'role'=>strtolower((string) $args[2]), 'revoked'=>false,
            ];
            return [];
        }
        if (preg_match('/\AUPDATE login_instances\b/', $sql)) {
            if (str_contains($sql, 'SET revoked_at = COALESCE')) {
                $instance = (string) ($args[0] ?? '');
                if (isset($this->loginInstances[$instance])) {
                    $this->loginInstances[$instance]['revoked'] = true;
                }
            }
            return [];
        }
        if (preg_match('/\ASELECT li\.login_instance_id\b/', $sql)) {
            $instance = (string) ($args[0] ?? '');
            $row = $this->loginInstances[$instance] ?? null;
            if ($row !== null && !$row['revoked']
                && $row['user_id'] === (string) ($args[1] ?? '')
                && $row['role'] === strtolower((string) ($args[2] ?? ''))
                && $row['role'] === strtolower((string) ($args[3] ?? ''))) {
                return [['login_instance_id'=>$instance]];
            }
            return [];
        }
        $this->queries[] = $sql;
        if (str_starts_with(ltrim($sql), 'SELECT p.id FROM')) {
            if (!$this->active || $args['role'] !== self::$role || $args['account'] !== current_user_id()
                || !str_contains($sql, 'r.is_active') || !str_contains($sql, 'u.status')) return [];
            return [['id'=>self::$role === 'member' ? 11 : 22]];
        }
        if (str_contains($sql, 'FROM users u')) return $this->active ? [[current_user_id()]] : [];
        if (str_contains($sql, 'FROM members m')) return [['id'=>11,'user_id'=>101]];
        if (str_contains($sql, 'FROM service_providers WHERE asp_code')) return [['id'=>22,'user_id'=>202]];
        if (str_starts_with(ltrim($sql), 'SELECT c.card_number, c.card_type') && str_contains($sql, 'FROM member_cards c')) {
            if ($args !== ['card'=>'41','member'=>'11','asp'=>'22','asp_code'=>'ASP-22']) return [];
            return [['card_number'=>$this->card,'member_code'=>'M-11','card_type'=>$this->cardType,
                'active_from'=>'2020-01-01','expiry_date'=>'2099-12-31']];
        }
        if (str_starts_with($sql, 'SET TRANSACTION')) return [];
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return [[1]];
        if (str_contains($sql, 'SELECT form_token')) {
            return isset($this->receipts[$args['token']]) ? [[$args['token']]] : [];
        }
        if (str_contains($sql, 'INSERT INTO discount_purchases')) {
            $this->last = (string)(count($this->purchases)+1);
            $this->purchases[$args['reference']] = [
                'purchase_id'=>$this->last, 'purchase_reference'=>$args['reference'],
                'purchase_member_id'=>$args['member_id'], 'purchase_asp_id'=>$args['asp_id'],
                'purchase_card_id'=>$args['card_id'], 'entry_offer_id'=>null,
            ];
            return [];
        }
        if (str_contains($sql, 'INSERT INTO discount_transactions')) {
            $this->last = (string)(count($this->entries)+11);
            $this->entries[$this->last] = $args + [
                'id'=>$this->last,'created_at'=>1000,'verified_at'=>null,'verified_by'=>null,
            ];
            return [];
        }
        if (str_starts_with($sql, 'UPDATE discount_transactions')) {
            if (!$this->inTransaction()) throw new LogicException('Admin write outside transaction');
            $entry = $this->entries[$args['id']] ?? null;
            if ($entry !== null && $entry['purchase_id'] === $args['purchase'] && $entry['reference_id'] === $args['receipt']
                && $entry['entry_mode'] === $args['role'] && $entry['status'] === $args['prior']) {
                $this->entries[$args['id']] = array_replace($entry, [
                    'status'=>$args['status'], 'verified_at'=>$args['verified'], 'verified_by'=>$args['verifier'],
                ]);
            }
            return [];
        }
        if (str_contains($sql, 'WHERE dt.id = CAST')) {
            $row = $this->entries[$args['id']];
            if ($this->badReadback) $row['payable_amount'] = '0.10';
            return [$row];
        }
        if (str_contains($sql, 'SELECT purchase_reference FROM discount_purchases')) {
            return isset($this->purchases[$args['reference']]) ? [[$args['reference']]] : [];
        }
        if (str_contains($sql, 'LEFT JOIN discount_transactions dt')) {
            if (!str_contains($sql, 'dt.entered_by = member_profile.user_id')
                || !str_contains($sql, 'dt.entered_by = asp_profile.user_id')) {
                throw new LogicException('The stored snapshot must check submission authors.');
            }
            $parent = $this->purchases[$args['reference']] ?? null;
            $rows = [];
            foreach ($this->entries as $entry) {
                if ($parent && $entry['purchase_id'] === $parent['purchase_id']) {
                    $roleAccount = $entry['entry_mode'] === 'member' ? '101' : '202';
                    $context = $this->context[$entry['id']] ?? [];
                    $rows[] = array_replace($parent, $entry, [
                        'entry_offer_id'=>$context['offer_id'] ?? $parent['entry_offer_id'],
                        'participant_authored'=>(int)(($entry['entered_by'] ?? $roleAccount) === $roleAccount),
                    ]);
                }
            }
            return $rows;
        }
        if (str_contains($sql, 'JOIN discount_transactions other_entry')) {
            if ($this->unavailablePending) throw new RuntimeException('Pending lookup unavailable');
            if (!str_contains($sql, 'own_entry.id IS NULL') || !str_contains($sql, "other_entry.status = 'pending'")
                || !str_contains($sql, 'profile.user_id') || !str_contains($sql, 'other_entry.entered_by = other_profile.user_id')
                || $args['account_id'] !== current_user_id()
                || !preg_match('/LIMIT ([0-9]+) OFFSET ([0-9]+)/', $sql, $page)) {
                throw new LogicException('Incorrect pending lookup scope');
            }
            $column = $args['own_mode'] === 'member' ? 'purchase_member_id' : 'purchase_asp_id';
            $rows = [];
            foreach ($this->purchases as $purchase) {
                if ($purchase[$column] !== $args['profile_id'] || !$purchase['purchase_member_id'] || !$purchase['purchase_asp_id']) continue;
                $entries = array_column(array_filter($this->entries, static fn($entry)=>
                    $entry['purchase_id'] === $purchase['purchase_id']), null, 'entry_mode');
                $other = $entries[$args['other_mode']] ?? null;
                $account = $args['other_mode'] === 'member' ? '101' : '202';
                if (!isset($entries[$args['own_mode']]) && ($other['status'] ?? null) === 'pending'
                    && ($other['entered_by'] ?? $account) === $account) {
                    $rows[] = ['purchase_reference'=>$purchase['purchase_reference'],
                        'created_at'=>$purchase['created_at'] ?? '1000','bill_amount'=>'SECRET'];
                }
            }
            return array_slice(array_reverse($rows), (int)$page[2], (int)$page[1]);
        }
        if (str_contains($sql, 'FROM discount_submission_reminders')) return $this->schedules[$args['recipient_type']] ?? [];
        if (str_contains($sql, 'FROM discount_submission_reminder_attempts')) return $this->attempts[$args['reminder_id']] ?? [];
        if (str_contains($sql, 'AS member_owner')) {
            if (!$this->inTransaction()) throw new LogicException('Admin list requires a snapshot');
            $this->events[] = 'admin list';
            return $this->listRows();
        }
        if (str_contains($sql, 'AS total,')) {
            if (!$this->inTransaction()) throw new LogicException('Dashboard counts require the Admin snapshot');
            $this->events[] = 'dashboard counts';
            if ($this->unavailableCounts) throw new RuntimeException('Dashboard count unavailable');
            $entries = $this->before[1];
            $counts = array_count_values(array_column($entries,'status'));
            return [['total'=>count($entries)] + $counts + ['pending'=>0,'verified'=>0,'rejected'=>0]];
        }
        if (str_contains($sql, 'FROM (SELECT p.purchase_id')) {
            return $this->historyQuery($sql, $args);
        }
        throw new LogicException('Unexpected fixture query');
    }

    /** Simulate the history projection and aggregates from the current read snapshot. */
    private function historyQuery(string $sql, array $args): array
    {
        $role = current_user_role();
        $ownAlias = $role === 'member' ? 'm' : 'a';
        $profileColumn = $role === 'member' ? 'member_id' : 'asp_id';
        $profile = $role === 'member' ? '11' : '22';
        if (!$this->inTransaction() || $args['account'] !== current_user_id() || $args['role'] !== $role
            || !str_contains($sql, 'actor.id=p.' . $profileColumn)) {
            throw new LogicException('Wrong history scope');
        }
        foreach (['reference_id AS submission_reference', 'invoice_number', 'bill_amount',
            'discount_amount','payable_amount','discount_percent','status AS own_verification'] as $field) {
            if (!str_contains($sql, "$ownAlias.$field")) throw new LogicException('Wrong history projection');
        }
        foreach (['m.entry_mode=\'member\' AND m.member_id=p.member_id AND m.asp_id IS NULL',
            'a.entry_mode=\'ASP\' AND a.asp_id=p.asp_id AND a.member_id IS NULL',
            "THEN 'both_submitted' WHEN m.id IS NOT NULL THEN 'asp_pending' WHEN a.id IS NOT NULL THEN 'member_pending'",
            "WHEN $ownAlias.id IS NULL THEN 'pending'", "m.status='verified' AND a.status='verified'",
            'm.verified_by=a.verified_by AND m.verified_at=a.verified_at',
            'm.entered_by=mem.user_id AND a.entered_by=sp.user_id'] as $clause) {
            if (!str_contains($sql, $clause)) throw new LogicException('Wrong history lifecycle query');
        }
        $money = ['bill_amount','discount_amount','payable_amount','discount_percent'];
        foreach ($money as $column) {
            if (!str_contains($sql, "m.$column=a.$column")) throw new LogicException('Missing amount comparison');
        }
        $rows = [];
        foreach ($this->before[0] as $purchase) {
            if ((string)$purchase['purchase_'.$profileColumn] !== $profile) continue;
            $member = $asp = null;
            foreach ($this->before[1] as $entry) {
                if ($entry['purchase_id'] !== $purchase['purchase_id']) continue;
                if ($entry['entry_mode'] === 'member' && $entry['member_id'] === $purchase['purchase_member_id'] && $entry['asp_id'] === null) {
                    $member = $entry;
                } elseif ($entry['entry_mode'] === 'ASP' && $entry['asp_id'] === $purchase['purchase_asp_id'] && $entry['member_id'] === null) {
                    $asp = $entry;
                }
            }
            $own = $role === 'member' ? $member : $asp;
            $pair = $member !== null && $asp !== null;
            $equal = $pair && !array_diff_assoc(array_intersect_key($member, array_flip($money)),
                array_intersect_key($asp, array_flip($money)));
            $progress = match (true) {
                $pair => 'both_submitted', $member !== null => 'asp_pending', $asp !== null => 'member_pending',
                default => 'neither_submitted',
            };
            $review = match (true) {
                $own === null => 'pending',
                ($member['status'] ?? '') === 'rejected' || ($asp['status'] ?? '') === 'rejected' => 'rejected',
                $pair && !$equal => 'disputed',
                $equal && $member['status'] === 'verified' && $asp['status'] === 'verified'
                    && $member['entered_by'] === '101' && $asp['entered_by'] === '202'
                    && isset($member['verified_by'], $member['verified_at'])
                    && $member['verified_by'] === ($asp['verified_by'] ?? null)
                    && $member['verified_at'] === ($asp['verified_at'] ?? null) => 'verified',
                default => 'pending',
            };
            if (($args['progress'] ?? $progress) !== $progress || ($args['review'] ?? $review) !== $review) continue;
            $rows[] = [
                'purchase_reference'=>$purchase['purchase_reference'], 'purchase_date'=>'2026-12-15',
                'counterparty_name'=>$role === 'member' ? '<script>unsafe</script>' : null, 'counterparty_code'=>'Partner',
                'submission_reference'=>$own['reference_id'] ?? null, 'own_verification'=>$own['status'] ?? null,
                'submission_date'=>$own ? '2026-12-15' : null, 'invoice_number'=>$own['invoice_number'] ?? null,
                'progress'=>$progress, 'review'=>$review,
            ] + array_fill_keys($money, null);
            $index = array_key_last($rows);
            if ($own !== null) $rows[$index] = array_intersect_key($own, array_flip($money)) + $rows[$index];
        }
        if (!str_contains($sql, 'AS purchases,')) {
            return array_slice(array_reverse($rows), $args['off'], $args['lim']);
        }
        $verified = array_filter($rows, static fn(array $r) => $r['review'] === 'verified');
        $summary = ['purchases'=>count($rows), 'verified_count'=>count($verified)];
        foreach (['bill','discount','payable'] as $field) {
            $column = $field . '_amount';
            if (!str_contains($sql, "review='verified' THEN $column")) throw new LogicException('History sums the wrong column');
            $paise = array_sum(array_map(static fn($row) => (int)str_replace('.', '', $row[$column]), $verified));
            $summary[$field.'_total'] = intdiv($paise, 100) . '.' . str_pad((string)($paise % 100), 2, '0', STR_PAD_LEFT);
        }
        return [$summary];
    }

    private function listRows(): array
    {
        $result = [];
        foreach ($this->purchases as $ref => $parent) {
            $row = $parent + ['member_id'=>'11','asp_id'=>'22','member_name'=>'<script>unsafe</script>',
                'asp_name'=>'Clinic','purchase_created_at'=>'1000','participant_authored'=>1];
            foreach (['member','asp'] as $side) {
                $row[$side.'_submission_status']='pending';
                $row[$side.'_entry_reference_id']=null;
                foreach ($this->entries as $entry) {
                    if ($entry['purchase_id'] !== $parent['purchase_id'] || strtolower($entry['entry_mode']) !== $side) continue;
                    $row[$side.'_submission_status']='submitted';
                    $row[$side.'_owner']=$entry[$side.'_id'];
                    $row[$side.'_other']=null;
                    $row[$side.'_invoice']=$entry['invoice_number'];
                    $row[$side.'_verifier']=$entry['verified_by'] ?? null;
                    $account = $side === 'member' ? '101' : '202';
                    if (($entry['entered_by'] ?? $account) !== $account) $row['participant_authored'] = 0;
                    foreach ($entry as $key=>$value) $row[$side.'_entry_'.$key]=$value;
                }
            }
            $result[]=$row;
        }
        return $result;
    }
}
