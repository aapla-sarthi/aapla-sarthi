<?php
/**
 * SchemaAdapter inspects live MySQL tables/columns from an allowlisted set
 * so Team E works cleanly across both Team G's admin_draft_tables.sql and
 * Team G's central database/schema.sql without inventing unauthorized DDL.
 */
declare(strict_types=1);

final class SchemaAdapter
{
    private const ALLOWED_TABLES = [
        'users',
        'roles',
        'user_roles',
        'login_instances',
        'distributors',
        'distributor_tokens',
        'vendors',
        'members',
        'member_registrations',
        'member_cards',
        'card_renewals',
        'payments',
        'commission_rules',
        'commission_ledger',
        'commission_payouts',
        'password_resets',
        'videos',
        'website_settings',
        'email_logs',
        'admin_activity_logs',
        'audit_logs',
        'advertisements',
        'advertisement_locations',
        'advertisement_location_map',
    ];

    private PDO $pdo;

    /** @var array<string, bool> */
    private array $tableCache = [];

    /** @var array<string, array<string, array{nullable: bool, type: string, column_type: string}>> */
    private array $columnCache = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function hasTable(string $table): bool
    {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            throw new InvalidArgumentException("Table {$table} is not in SchemaAdapter allowlist.");
        }
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        $exists = ((int) $stmt->fetchColumn()) > 0;
        $this->tableCache[$table] = $exists;

        return $exists;
    }

    /**
     * @return array<string, array{nullable: bool, type: string, column_type: string}>
     */
    public function getColumns(string $table): array
    {
        if (!$this->hasTable($table)) {
            return [];
        }
        if (isset($this->columnCache[$table])) {
            return $this->columnCache[$table];
        }

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, IS_NULLABLE, DATA_TYPE, COLUMN_TYPE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        $cols = [];
        foreach ($stmt->fetchAll() as $row) {
            $cols[(string) $row['COLUMN_NAME']] = [
                'nullable'    => strtoupper((string) $row['IS_NULLABLE']) === 'YES',
                'type'        => strtolower((string) $row['DATA_TYPE']),
                'column_type' => strtolower((string) $row['COLUMN_TYPE']),
            ];
        }
        $this->columnCache[$table] = $cols;

        return $cols;
    }

    /**
     * Return allowed ENUM values for a column, or [] if unavailable/non-ENUM.
     *
     * @return list<string>
     */
    public function enumValues(string $table, string $column): array
    {
        $cols = $this->getColumns($table);
        $colType = $cols[$column]['column_type'] ?? '';
        if (!str_starts_with($colType, 'enum(')) {
            return [];
        }
        if (!preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $colType, $m)) {
            return [];
        }

        return array_map(static fn (string $v): string => str_replace(["\\'", "\\\\"], ["'", "\\"], $v), $m[1]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        $cols = $this->getColumns($table);
        return isset($cols[$column]);
    }

    public function isColumnNullable(string $table, string $column): bool
    {
        $cols = $this->getColumns($table);
        return $cols[$column]['nullable'] ?? true;
    }

    /**
     * Map logical distributor columns across admin_draft_tables.sql and database/schema.sql.
     *
     * @return array<string, mixed>
     */
    public function distributorMap(): array
    {
        $cols = $this->getColumns('distributors');
        return [
            'exists'                => $cols !== [],
            'name_col'              => isset($cols['full_name']) ? 'full_name' : 'name',
            'phone_col'             => isset($cols['contact_number']) ? 'contact_number' : 'mobile',
            'note_col'              => isset($cols['admin_note']) ? 'admin_note' : (isset($cols['rejection_reason']) ? 'rejection_reason' : null),
            'has_alt_contact'       => isset($cols['alt_contact']),
            'has_user_id'           => isset($cols['user_id']),
            'has_status'            => isset($cols['status']),
            'has_approval_status'   => isset($cols['approval_status']),
            'has_activation_status' => isset($cols['activation_status']),
            'has_terms_accepted'    => isset($cols['terms_accepted']),
            'has_terms_accepted_at' => isset($cols['terms_accepted_at']),
            'has_registered_at'     => isset($cols['registered_at']),
            'code_nullable'         => $cols['distributor_code']['nullable'] ?? true,
        ];
    }

    public function userSchemaMode(): string
    {
        if (!$this->hasTable('users')) {
            return 'missing';
        }
        $hasPassword = $this->hasColumn('users', 'password_hash');
        $hasRoleCol  = $this->hasColumn('users', 'role');
        if ($hasPassword && $hasRoleCol) {
            return 'admin_draft';
        }
        if ($hasPassword && $this->hasTable('roles') && $this->hasTable('user_roles')) {
            return 'rbac_tables';
        }
        return 'no_password_hash';
    }

    public function auditTable(): ?string
    {
        if ($this->hasTable('audit_logs')) {
            return 'audit_logs';
        }
        if ($this->hasTable('admin_activity_logs')) {
            return 'admin_activity_logs';
        }
        return null;
    }
}
