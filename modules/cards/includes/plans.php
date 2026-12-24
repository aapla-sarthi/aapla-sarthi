<?php
/**
 * Aapla Sarthi - Aapla Suvidha Plans, Pricing & Partner Lookup Helper (Team B)
 *
 * Central source of truth for the 5 official Aapla Suvidha paid membership
 * plans, admin-configurable pricing overrides (with safe DB fallbacks), and
 * area/PIN code partner availability queries.
 */

declare(strict_types=1);

if (!function_exists('cards_default_plans')) {
    /**
     * Return the 5 official Aapla Suvidha paid membership plans (365-day validity).
     *
     * @return array<string, array<string, mixed>>
     */
    function cards_default_plans(): array
    {
        return [
            'basic_health' => [
                'key'           => 'basic_health',
                'name'          => 'Basic Health',
                'full_name'     => 'Aapla Suvidha Basic Health Card',
                'price'         => 50.00,
                'card_type'     => 'health',
                'series'        => 'H-Series',
                'validity_days' => 365,
                'badge'         => 'Starter Tier',
                'description'   => 'Essential diagnostic lab & pathology discount access for 365 days.',
                'categories'    => [
                    'Diagnostic Centres',
                ],
                'is_featured'   => false,
            ],
            'standard_health' => [
                'key'           => 'standard_health',
                'name'          => 'Standard Health',
                'full_name'     => 'Aapla Suvidha Standard Health Card',
                'price'         => 100.00,
                'card_type'     => 'health',
                'series'        => 'H-Series',
                'validity_days' => 365,
                'badge'         => 'Popular Health',
                'description'   => 'Save on diagnostic tests plus everyday medicines at partner pharmacies.',
                'categories'    => [
                    'Diagnostic Centres',
                    'Medical Stores',
                ],
                'is_featured'   => false,
            ],
            'silver_health' => [
                'key'           => 'silver_health',
                'name'          => 'Silver Health',
                'full_name'     => 'Aapla Suvidha Silver Health Card',
                'price'         => 150.00,
                'card_type'     => 'health',
                'series'        => 'H-Series',
                'validity_days' => 365,
                'badge'         => 'Hospital Cover',
                'description'   => 'Includes diagnostic centres, medical stores, and participating hospitals.',
                'categories'    => [
                    'Diagnostic Centres',
                    'Medical Stores',
                    'Hospitals',
                ],
                'is_featured'   => false,
            ],
            'premium_health' => [
                'key'           => 'premium_health',
                'name'          => 'Premium Health',
                'full_name'     => 'Aapla Suvidha Premium Health Card',
                'price'         => 200.00,
                'card_type'     => 'health',
                'series'        => 'H-Series',
                'validity_days' => 365,
                'badge'         => 'All Healthcare',
                'description'   => 'Complete healthcare discount coverage including doctor clinics & OPD.',
                'categories'    => [
                    'Diagnostic Centres',
                    'Medical Stores',
                    'Hospitals',
                    'Doctor Clinics',
                ],
                'is_featured'   => false,
            ],
            'gold' => [
                'key'           => 'gold',
                'name'          => 'Aapla Suvidha Gold Card',
                'full_name'     => 'Aapla Suvidha Gold Card',
                'price'         => 299.00,
                'card_type'     => 'gold',
                'series'        => 'G-Series',
                'validity_days' => 365,
                'badge'         => 'All-In-One Plan',
                'description'   => 'All healthcare discounts plus everyday savings across lifestyle & local businesses.',
                'categories'    => [
                    'Diagnostic Centres',
                    'Medical Stores',
                    'Hospitals',
                    'Doctor Clinics',
                    'Resorts',
                    'Beauty Parlours',
                    'Salons',
                    'Kirana Stores',
                    'Vegetable & Fruit Shops',
                    'Mechanics',
                    'Vehicle Washing Centres',
                    'Other registered partner businesses',
                ],
                'is_featured'   => true,
            ],
        ];
    }
}

if (!function_exists('cards_get_plans')) {
    /**
     * Return all 5 paid plans, applying any admin-configured pricing overrides
     * from database settings/pricing tables safely inside try/catch.
     *
     * @return array<string, array<string, mixed>>
     */
    function cards_get_plans(?PDO $pdo = null): array
    {
        $plans = cards_default_plans();

        if (!$pdo instanceof PDO) {
            return $plans;
        }

        // Prefer Admin -> Card Plans (card_plans + card_plan_categories) when available so
        // added, edited, renamed, and closed plans reflect live on cards/index.php & register.php.
        try {
            $adminPlansLib = dirname(__DIR__, 2) . '/admin/includes/card_plans_lib.php';
            if (is_file($adminPlansLib)) {
                require_once $adminPlansLib;
                if (function_exists('card_plans_ready') && function_exists('card_plan_list') && card_plans_ready($pdo)) {
                    $lang = function_exists('as_lang') ? as_lang() : 'en';
                    $dbPlans = card_plan_list($pdo, $lang);
                    if ($dbPlans !== []) {
                        $mapped = [];
                        foreach ($dbPlans as $dp) {
                            if (array_key_exists('active', $dp) && !$dp['active']) {
                                continue;
                            }
                            $k = (string) ($dp['plan_key'] ?? '');
                            if ($k === '') {
                                continue;
                            }
                            $validityMonths = max(1, (int) ($dp['validity_months'] ?? 12));
                            $validityDays   = $validityMonths % 12 === 0
                                ? (int) (($validityMonths / 12) * 365)
                                : max(30, $validityMonths * 30);
                            $cats = !empty($dp['category_names'])
                                ? array_values((array) $dp['category_names'])
                                : (!empty($dp['benefits']) ? array_values((array) $dp['benefits']) : ['Authorised Partner Outlets']);
                            $mapped[$k] = [
                                'key'           => $k,
                                'name'          => (string) $dp['name'],
                                'full_name'     => (string) $dp['name'],
                                'price'         => round((float) $dp['price'], 2),
                                'renewal_price' => round((float) $dp['renewal_price'], 2),
                                'card_type'     => (string) ($dp['card_type'] ?? 'health'),
                                'series'        => (string) ($dp['card_prefix'] ?? 'H') . '-Series',
                                'validity_days' => $validityDays,
                                'badge'         => (string) ($dp['savings'] !== '' ? $dp['savings'] : 'Active Plan'),
                                'description'   => (string) ($dp['description'] ?? ''),
                                'categories'    => $cats,
                                'is_featured'   => ($k === 'gold'),
                            ];
                        }
                        if ($mapped !== []) {
                            return $mapped;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Fall through safely to legacy table/settings lookup.
        }

        $planKeys = array_keys($plans);

        // 1. Check dedicated pricing table (card_plans / plan_pricing) if present.
        foreach (['card_plans', 'plan_pricing'] as $pricingTable) {
            try {
                $tblStmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:tbl');
                $tblStmt->execute([':tbl' => $pricingTable]);
                if ($tblStmt->fetchColumn() === false) {
                    continue;
                }

                $colsStmt = $pdo->query("SHOW COLUMNS FROM `{$pricingTable}`");
                $cols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
                $colSet = array_flip(array_map('strtolower', $cols));

                $keyCol = isset($colSet['plan_key']) ? 'plan_key' : (isset($colSet['code']) ? 'code' : (isset($colSet['slug']) ? 'slug' : null));
                $priceCol = isset($colSet['price']) ? 'price' : (isset($colSet['amount']) ? 'amount' : (isset($colSet['fee']) ? 'fee' : null));

                if ($keyCol === null || $priceCol === null) {
                    continue;
                }

                $whereActive = isset($colSet['is_active']) ? ' WHERE is_active = 1' : '';
                $q = $pdo->query("SELECT `{$keyCol}` AS k, `{$priceCol}` AS p FROM `{$pricingTable}`{$whereActive}");
                if ($q) {
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $pk = strtolower(trim((string) ($row['k'] ?? '')));
                        $pv = $row['p'] ?? null;
                        if (isset($plans[$pk]) && is_numeric($pv) && (float) $pv > 0) {
                            $plans[$pk]['price'] = round((float) $pv, 2);
                        }
                    }
                }
            } catch (Throwable $e) {
                // Safe fallback to defaults.
            }
        }

        // 2. Check website_settings / settings key-value overrides safely (highest precedence).
        foreach (['website_settings', 'settings'] as $settingsTable) {
            try {
                $tblStmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:tbl');
                $tblStmt->execute([':tbl' => $settingsTable]);
                if ($tblStmt->fetchColumn() === false) {
                    continue;
                }

                $colsStmt = $pdo->query("SHOW COLUMNS FROM `{$settingsTable}`");
                $cols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
                $colSet = array_flip(array_map('strtolower', $cols));

                $keyCol = isset($colSet['setting_key']) ? 'setting_key' : (isset($colSet['key_name']) ? 'key_name' : (isset($colSet['name']) ? 'name' : null));
                $valCol = isset($colSet['setting_value']) ? 'setting_value' : (isset($colSet['value']) ? 'value' : null);

                if ($keyCol === null || $valCol === null) {
                    continue;
                }

                $candidateKeys = ['cards_plan_prices'];
                foreach ($planKeys as $pk) {
                    $candidateKeys[] = 'card_plan_price_' . $pk;
                    $candidateKeys[] = 'plan_price_' . $pk;
                    $candidateKeys[] = $pk . '_price';
                }

                $placeholders = implode(', ', array_fill(0, count($candidateKeys), '?'));
                $q = $pdo->prepare("SELECT `{$keyCol}` AS k, `{$valCol}` AS v FROM `{$settingsTable}` WHERE `{$keyCol}` IN ({$placeholders})");
                $q->execute($candidateKeys);

                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $k = strtolower(trim((string) ($row['k'] ?? '')));
                    $v = trim((string) ($row['v'] ?? ''));

                    if ($k === 'cards_plan_prices' && $v !== '') {
                        $decoded = json_decode($v, true);
                        if (is_array($decoded)) {
                            foreach ($decoded as $pKey => $pVal) {
                                $pKeyNorm = strtolower(trim((string) $pKey));
                                if (isset($plans[$pKeyNorm]) && is_numeric($pVal) && (float) $pVal > 0) {
                                    $plans[$pKeyNorm]['price'] = round((float) $pVal, 2);
                                }
                            }
                        }
                        continue;
                    }

                    foreach ($planKeys as $pk) {
                        if (
                            $k === 'card_plan_price_' . $pk
                            || $k === 'plan_price_' . $pk
                            || $k === $pk . '_price'
                        ) {
                            if (is_numeric($v) && (float) $v > 0) {
                                $plans[$pk]['price'] = round((float) $v, 2);
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // Never fail registration or landing page if settings table/columns differ.
            }
        }

        return $plans;
    }
}

if (!function_exists('cards_resolve_plan_key')) {
    /**
     * Resolve a plan_key or legacy card_type ('health' | 'gold') to a valid plan key.
     */
    function cards_resolve_plan_key(string $planOrCard, ?PDO $pdo = null): string
    {
        $normalized = strtolower(trim($planOrCard));
        $plans = cards_get_plans($pdo);

        if (isset($plans[$normalized])) {
            return $normalized;
        }

        if ($normalized === 'health') {
            return 'basic_health';
        }

        if ($normalized === 'gold') {
            return 'gold';
        }

        return 'basic_health';
    }
}

if (!function_exists('cards_get_plan')) {
    /**
     * Fetch a single plan definition by plan key (or legacy card_type).
     *
     * @return array<string, mixed>|null
     */
    function cards_get_plan(string $key, ?PDO $pdo = null): ?array
    {
        $normalized = strtolower(trim($key));
        $plans = cards_get_plans($pdo);

        if (isset($plans[$normalized])) {
            return $plans[$normalized];
        }

        if ($normalized === 'health') {
            return $plans['basic_health'] ?? null;
        }

        return null;
    }
}

if (!function_exists('cards_category_unlock_plan')) {
    /**
     * Determine the lowest-tier plan that unlocks a given partner category name.
     *
     * @return array{plan_key: string, plan_name: string, price: float}
     */
    function cards_category_unlock_plan(string $categoryName, ?PDO $pdo = null): array
    {
        $plans = cards_get_plans($pdo);
        $lower = strtolower(trim($categoryName));

        $order = ['basic_health', 'standard_health', 'silver_health', 'premium_health', 'gold'];

        // Keyword matching to map DB category names to official plan tiers.
        $tierMap = [
            'basic_health'    => ['diagnostic', 'pathology', 'lab', 'imaging', 'scan', 'x-ray'],
            'standard_health' => ['medical store', 'pharmacy', 'chemist', 'drug'],
            'silver_health'   => ['hospital', 'nursing home', 'multispeciality'],
            'premium_health'  => ['clinic', 'doctor', 'opd', 'physician', 'dental'],
        ];

        foreach ($order as $planKey) {
            if ($planKey === 'gold') {
                continue;
            }
            foreach ($tierMap[$planKey] as $kw) {
                if (str_contains($lower, $kw)) {
                    $p = $plans[$planKey];
                    return [
                        'plan_key'  => $p['key'],
                        'plan_name' => $p['name'],
                        'price'     => (float) $p['price'],
                    ];
                }
            }
        }

        $gold = $plans['gold'];
        return [
            'plan_key'  => $gold['key'],
            'plan_name' => $gold['name'],
            'price'     => (float) $gold['price'],
        ];
    }
}

if (!function_exists('cards_get_area_partners')) {
    /**
     * Safely query public Authorised Service Providers by area, city, district, or PIN code.
     * Detects available tables & columns via SHOW TABLES / SHOW COLUMNS inside try/catch
     * so it never throws SQL errors even if schema varies.
     *
     * @return array{
     *   query: string,
     *   total: int,
     *   categories: array<int, array{name: string, count: int, plan_key: string, plan_name: string, price: float}>,
     *   partners: array<int, array<string, mixed>>
     * }
     */
    function cards_get_area_partners(PDO $pdo, string $query): array
    {
        $cleanQuery = trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', $query)) ?? $query);

        $emptyResult = [
            'query'      => $cleanQuery,
            'total'      => 0,
            'categories' => [],
            'partners'   => [],
        ];

        $sourceTable = null;
        foreach (['public_partners', 'service_providers'] as $candidate) {
            try {
                $stmt = $pdo->prepare('SHOW TABLES LIKE :tbl');
                $stmt->execute([':tbl' => $candidate]);
                if ($stmt->fetchColumn() !== false) {
                    $sourceTable = $candidate;
                    break;
                }
            } catch (Throwable $e) {
                continue;
            }
        }

        if ($sourceTable === null) {
            return $emptyResult;
        }

        try {
            $colsStmt = $pdo->query("SHOW COLUMNS FROM `{$sourceTable}`");
            $cols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
            $colSet = array_flip(array_map('strtolower', $cols));
        } catch (Throwable $e) {
            return $emptyResult;
        }

        $selectParts = [];
        $selectParts[] = isset($colSet['id']) ? 'p.id' : '0 AS id';
        $selectParts[] = isset($colSet['business_name']) ? 'p.business_name' : (isset($colSet['name']) ? 'p.name AS business_name' : "'' AS business_name");
        $selectParts[] = isset($colSet['address']) ? 'p.address' : "'' AS address";
        $selectParts[] = isset($colSet['city']) ? 'p.city' : "'' AS city";
        $selectParts[] = isset($colSet['district']) ? 'p.district' : "'' AS district";
        $selectParts[] = isset($colSet['pincode']) ? 'p.pincode' : "'' AS pincode";
        $selectParts[] = isset($colSet['discount_text']) ? 'p.discount_text' : "'' AS discount_text";
        $selectParts[] = isset($colSet['discount_percent']) ? 'p.discount_percent' : 'NULL AS discount_percent';
        $selectParts[] = isset($colSet['contact_number']) ? 'p.contact_number' : "'' AS contact_number";

        $joinSql = '';
        $whereParts = [];
        $hasCategoriesTable = false;
        try {
            $cTbl = $pdo->query("SHOW TABLES LIKE 'business_categories'");
            $hasCategoriesTable = ($cTbl && $cTbl->fetchColumn() !== false);
        } catch (Throwable $e) {
            $hasCategoriesTable = false;
        }

        if ($hasCategoriesTable && isset($colSet['category_id'])) {
            $joinSql .= ' LEFT JOIN business_categories bc ON bc.id = p.category_id ';
            if (isset($colSet['subcategory_id'])) {
                $joinSql .= ' LEFT JOIN business_categories bsc ON bsc.id = p.subcategory_id ';
            }
            if (isset($colSet['is_active']) || $sourceTable === 'public_partners') {
                $joinSql .= ' LEFT JOIN business_categories bc_parent ON bc_parent.id = bc.parent_id ';
                $whereParts[] = "(bc.id IS NULL OR (bc.is_active = 1 AND bc_parent.id IS NOT NULL AND bc_parent.parent_id IS NULL AND bc_parent.is_active = 1 AND LOWER(bc_parent.name) IN ('healthcare', 'general business')))";
                if (isset($colSet['subcategory_id'])) {
                    $whereParts[] = '(bsc.id IS NULL OR bsc.is_active = 1)';
                }
            }
        }

        if (isset($colSet['category_name'])) {
            $selectParts[] = $sourceTable === 'public_partners' && $hasCategoriesTable
                ? 'COALESCE(bc.name, p.category_name) AS category_name'
                : 'p.category_name';
        } elseif (isset($colSet['category_id'])) {
            if ($hasCategoriesTable) {
                $selectParts[] = 'COALESCE(bc.name, "Other Partner") AS category_name';
            } else {
                $selectParts[] = '"Other Partner" AS category_name';
            }
        } elseif (isset($colSet['category'])) {
            $selectParts[] = 'p.category AS category_name';
        } else {
            $selectParts[] = '"Other Partner" AS category_name';
        }

        if ($sourceTable !== 'public_partners') {
            if (isset($colSet['approval_status'])) {
                $whereParts[] = "p.approval_status = 'approved'";
            }
            if (isset($colSet['activation_status'])) {
                $whereParts[] = "p.activation_status = 'active'";
            } elseif (isset($colSet['status'])) {
                $whereParts[] = "p.status = 'active'";
            }
            if (isset($colSet['is_published'])) {
                $whereParts[] = 'p.is_published = 1';
            }
            if (isset($colSet['tieup_end'])) {
                $whereParts[] = '(p.tieup_end IS NULL OR p.tieup_end >= CURDATE())';
            }
            if (isset($colSet['tieup_start'])) {
                $whereParts[] = '(p.tieup_start IS NULL OR p.tieup_start <= CURDATE())';
            }
        }

        $params = [];
        if ($cleanQuery !== '') {
            $searchCols = [];
            if (ctype_digit($cleanQuery) && isset($colSet['pincode'])) {
                $searchCols[] = 'p.pincode LIKE :q';
                $params[':q'] = $cleanQuery . '%';
            } else {
                foreach (['city', 'district', 'address', 'business_name', 'area'] as $sc) {
                    if (isset($colSet[$sc])) {
                        $searchCols[] = "p.`{$sc}` LIKE :q";
                    }
                }
                $params[':q'] = '%' . $cleanQuery . '%';
            }
            if ($searchCols !== []) {
                $whereParts[] = '(' . implode(' OR ', $searchCols) . ')';
            } else {
                $params = [];
            }
        }

        $whereSql = $whereParts !== [] ? (' WHERE ' . implode(' AND ', $whereParts)) : '';
        $sql = 'SELECT ' . implode(', ', $selectParts) . " FROM `{$sourceTable}` p{$joinSql}{$whereSql} ORDER BY p.business_name ASC LIMIT 100";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Cards] Area partner lookup error: ' . $e->getMessage());
            return $emptyResult;
        }

        $categoryCounts = [];
        $partners = [];

        foreach ($rows as $row) {
            $catName = trim((string) ($row['category_name'] ?? ''));
            if ($catName === '') {
                $catName = 'Other Partner';
            }

            if (!isset($categoryCounts[$catName])) {
                $unlock = cards_category_unlock_plan($catName, $pdo);
                $categoryCounts[$catName] = [
                    'name'      => $catName,
                    'count'     => 0,
                    'plan_key'  => $unlock['plan_key'],
                    'plan_name' => $unlock['plan_name'],
                    'price'     => $unlock['price'],
                ];
            }
            $categoryCounts[$catName]['count']++;

            if (count($partners) < 12) {
                $unlock = cards_category_unlock_plan($catName, $pdo);
                $partners[] = [
                    'id'               => (int) ($row['id'] ?? 0),
                    'business_name'    => (string) ($row['business_name'] ?? ''),
                    'category_name'    => $catName,
                    'address'          => (string) ($row['address'] ?? ''),
                    'city'             => (string) ($row['city'] ?? ''),
                    'district'         => (string) ($row['district'] ?? ''),
                    'pincode'          => (string) ($row['pincode'] ?? ''),
                    'discount_text'    => (string) ($row['discount_text'] ?? ''),
                    'discount_percent' => $row['discount_percent'] !== null ? (float) $row['discount_percent'] : null,
                    'plan_key'         => $unlock['plan_key'],
                    'plan_name'        => $unlock['plan_name'],
                ];
            }
        }

        uasort($categoryCounts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'query'      => $cleanQuery,
            'total'      => count($rows),
            'categories' => array_values($categoryCounts),
            'partners'   => $partners,
        ];
    }
}

if (!function_exists('cards_get_support_number')) {
    /**
     * Resolve customer support phone number from config/app.php or website_settings,
     * with a clean fallback.
     */
    function cards_get_support_number(?PDO $pdo = null): string
    {
        if (function_exists('app_config')) {
            $cfgVal = trim((string) app_config('support_phone', ''));
            if ($cfgVal !== '') {
                return $cfgVal;
            }
        }
        if (function_exists('env_value')) {
            $envVal = trim((string) env_value('SUPPORT_PHONE', ''));
            if ($envVal !== '') {
                return $envVal;
            }
        }
        if ($pdo instanceof PDO) {
            foreach (['website_settings', 'settings'] as $tbl) {
                try {
                    $chk = $pdo->prepare('SHOW TABLES LIKE :tbl');
                    $chk->execute([':tbl' => $tbl]);
                    if ($chk->fetchColumn() === false) {
                        continue;
                    }
                    $q = $pdo->prepare(
                        "SELECT setting_value FROM `{$tbl}`
                         WHERE setting_key IN ('support_phone','customer_support_number','contact_phone')
                           AND setting_value IS NOT NULL AND setting_value <> ''
                         LIMIT 1"
                    );
                    $q->execute();
                    $val = trim((string) $q->fetchColumn());
                    if ($val !== '') {
                        return $val;
                    }
                } catch (Throwable $e) {
                    // Safe fallback
                }
            }
        }

        return '+91 1800-000-0000';
    }
}
