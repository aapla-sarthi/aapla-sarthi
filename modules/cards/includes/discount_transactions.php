<?php
/**
 * Aapla Sarthi - Member Discount Transactions Helper (Team B)
 *
 * Crash-safe wrapper around discount_transactions / member_discount_transactions
 * using SHOW TABLES / SHOW COLUMNS inside try/catch so dashboard.php never fails
 * even if the shared discount tables have not been migrated yet.
 */

declare(strict_types=1);

if (!function_exists('cards_discount_table_info')) {
    /**
     * Detect an available discount transactions table and its columns safely.
     *
     * @return array{table: string, columns: array<string, int>}|null
     */
    function cards_discount_table_info(PDO $pdo): ?array
    {
        foreach (['discount_transactions', 'member_discount_transactions'] as $candidate) {
            try {
                $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($candidate));
                if (!$stmt || $stmt->fetchColumn() === false) {
                    continue;
                }
                $colsStmt = $pdo->query("SHOW COLUMNS FROM `{$candidate}`");
                $cols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
                return [
                    'table'   => $candidate,
                    'columns' => array_flip(array_map('strtolower', $cols)),
                ];
            } catch (Throwable $e) {
                continue;
            }
        }

        return null;
    }
}

if (!function_exists('cards_discount_table_available')) {
    /**
     * Check whether a shared discount transactions table exists in the DB.
     */
    function cards_discount_table_available(PDO $pdo): bool
    {
        return cards_discount_table_info($pdo) !== null;
    }
}

if (!function_exists('cards_discount_normalize_status')) {
    /**
     * Normalize raw DB status + entry_mode into one of the 5 official UI badges.
     */
    function cards_discount_normalize_status(string $rawStatus, string $entryMode = '', bool $isDuplicate = false): string
    {
        if ($isDuplicate) {
            return 'Duplicate Flagged';
        }

        $s = strtolower(trim($rawStatus));
        $m = strtolower(trim($entryMode));

        if (in_array($s, ['duplicate', 'duplicate_flagged'], true)) {
            return 'Duplicate Flagged';
        }
        if (in_array($s, ['rejected', 'disputed'], true)) {
            return 'Disputed';
        }
        if (in_array($s, ['verified', 'confirmed', 'approved'], true)) {
            return 'Confirmed';
        }
        if ($s === 'member_confirmation_pending' || ($s === 'pending' && $m === 'asp')) {
            return 'Member Confirmation Pending';
        }

        return 'Partner Confirmation Pending';
    }
}

if (!function_exists('cards_discount_resolve_member_id')) {
    function cards_discount_resolve_member_id(PDO $pdo, int $userId): ?int
    {
        try {
            $stmt = $pdo->prepare('SELECT id FROM members WHERE user_id = :uid LIMIT 1');
            $stmt->execute([':uid' => $userId]);
            $id = $stmt->fetchColumn();
            return $id !== false ? (int) $id : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('cards_get_member_discount_transactions')) {
    /**
     * Fetch discount transactions for the logged-in member safely.
     *
     * @param array<int, int|string> $cardIds
     * @param array<int, string>     $memberCodes
     * @return array<int, array<string, mixed>>
     */
    function cards_get_member_discount_transactions(PDO $pdo, int $userId, array $cardIds = [], array $memberCodes = []): array
    {
        $info = cards_discount_table_info($pdo);
        if ($info === null) {
            return [];
        }

        $table  = $info['table'];
        $colSet = $info['columns'];
        $memberId = cards_discount_resolve_member_id($pdo, $userId);

        if ($memberId === null && $cardIds === [] && $memberCodes === []) {
            return [];
        }

        try {
            $joins = '';
            $hasPurchases = false;
            $hasProviders = false;

            if (isset($colSet['purchase_id'])) {
                $pChk = $pdo->query("SHOW TABLES LIKE 'discount_purchases'");
                $hasPurchases = ($pChk && $pChk->fetchColumn() !== false);
                if ($hasPurchases) {
                    $joins .= ' LEFT JOIN discount_purchases dp ON dp.purchase_id = dt.purchase_id ';
                }
            }

            if (isset($colSet['asp_id']) || $hasPurchases) {
                $spChk = $pdo->query("SHOW TABLES LIKE 'service_providers'");
                $hasProviders = ($spChk && $spChk->fetchColumn() !== false);
                if ($hasProviders) {
                    $aspExpr = $hasPurchases ? 'COALESCE(dt.asp_id, dp.asp_id)' : 'dt.asp_id';
                    $joins .= " LEFT JOIN service_providers sp ON sp.id = {$aspExpr} ";
                }
            }

            $whereParts = [];
            $params = [];

            if ($memberId !== null) {
                $mConds = [];
                if (isset($colSet['member_id'])) {
                    $mConds[] = 'dt.member_id = ?';
                    $params[] = $memberId;
                }
                if ($hasPurchases) {
                    $mConds[] = 'dp.member_id = ?';
                    $params[] = $memberId;
                }
                if (isset($colSet['entered_by'])) {
                    $mConds[] = 'dt.entered_by = ?';
                    $params[] = $userId;
                }
                if ($mConds !== []) {
                    $whereParts[] = '(' . implode(' OR ', $mConds) . ')';
                }
            }

            if (isset($colSet['card_id']) && $cardIds !== []) {
                $cleanIds = array_values(array_filter(array_map('intval', $cardIds), static fn (int $v): bool => $v > 0));
                if ($cleanIds !== []) {
                    $marks = implode(',', array_fill(0, count($cleanIds), '?'));
                    $whereParts[] = "dt.card_id IN ({$marks})";
                    array_push($params, ...$cleanIds);
                }
            }

            if (isset($colSet['member_code']) && $memberCodes !== []) {
                $cleanCodes = array_values(array_filter(array_map('strval', $memberCodes), static fn (string $v): bool => $v !== ''));
                if ($cleanCodes !== []) {
                    $marks = implode(',', array_fill(0, count($cleanCodes), '?'));
                    $whereParts[] = "dt.member_code IN ({$marks})";
                    array_push($params, ...$cleanCodes);
                }
            }

            if ($whereParts === []) {
                return [];
            }

            $txnCol = isset($colSet['reference_id']) ? 'dt.reference_id' : (isset($colSet['transaction_id']) ? 'dt.transaction_id' : "CONCAT('TXN-', dt.id)");
            $partnerCol = isset($colSet['partner_name'])
                ? ($hasProviders ? "COALESCE(NULLIF(dt.partner_name, ''), sp.business_name, 'Partner Outlet')" : "COALESCE(NULLIF(dt.partner_name, ''), 'Partner Outlet')")
                : ($hasProviders ? "COALESCE(sp.business_name, 'Partner Outlet')" : "'Partner Outlet'");
            $dateCol = isset($colSet['visit_date']) ? 'COALESCE(dt.visit_date, dt.created_at)' : (isset($colSet['created_at']) ? 'dt.created_at' : 'NOW()');
            $entryCol = isset($colSet['entry_mode']) ? 'dt.entry_mode' : "''";
            $invCol = isset($colSet['invoice_number']) ? 'dt.invoice_number' : 'NULL';
            $noteCol = isset($colSet['dispute_reason']) ? 'dt.dispute_reason' : (isset($colSet['notes']) ? 'dt.notes' : 'NULL');

            $sql = "SELECT dt.id, {$txnCol} AS txn_ref, {$partnerCol} AS partner_name,
                           {$dateCol} AS txn_date, dt.bill_amount, dt.discount_percent,
                           dt.discount_amount, dt.payable_amount, dt.status AS raw_status,
                           {$entryCol} AS entry_mode, {$invCol} AS invoice_number, {$noteCol} AS note
                    FROM `{$table}` dt
                    {$joins}
                    WHERE " . implode(' OR ', $whereParts) . '
                    ORDER BY dt.id DESC
                    LIMIT 50';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $result = [];
            foreach ($rows as $r) {
                $status = cards_discount_normalize_status((string) ($r['raw_status'] ?? 'pending'), (string) ($r['entry_mode'] ?? ''));
                $result[] = [
                    'id'               => (int) ($r['id'] ?? 0),
                    'transaction_id'   => (string) ($r['txn_ref'] ?? ('TXN-' . ($r['id'] ?? '0'))),
                    'partner_name'     => (string) ($r['partner_name'] ?? 'Partner Outlet'),
                    'date_time'        => (string) ($r['txn_date'] ?? ''),
                    'bill_amount'      => (float) ($r['bill_amount'] ?? 0),
                    'discount_percent' => (float) ($r['discount_percent'] ?? 0),
                    'discount_amount'  => (float) ($r['discount_amount'] ?? 0),
                    'payable_amount'   => (float) ($r['payable_amount'] ?? 0),
                    'status'           => $status,
                    'invoice_number'   => (string) ($r['invoice_number'] ?? ''),
                    'note'             => (string) ($r['note'] ?? ''),
                    'can_confirm'      => $status === 'Member Confirmation Pending',
                    'can_dispute'      => in_array($status, ['Member Confirmation Pending', 'Partner Confirmation Pending'], true),
                ];
            }

            return $result;
        } catch (Throwable $e) {
            error_log('[Cards Discount] Fetch error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('cards_handle_member_discount_action')) {
    /**
     * Handle Confirm, Dispute, and Log Member Discount Visit POST actions safely.
     *
     * @return array{ok: bool, type: string, message: string}
     */
    function cards_handle_member_discount_action(PDO $pdo, int $userId, array $post): array
    {
        $action   = strtolower(trim((string) ($post['discount_action'] ?? '')));
        $memberId = cards_discount_resolve_member_id($pdo, $userId);

        if ($memberId === null) {
            return ['ok' => false, 'type' => 'error', 'message' => 'Member profile not found.'];
        }

        $info = cards_discount_table_info($pdo);

        if ($action === 'confirm' || $action === 'dispute') {
            if ($info === null) {
                return ['ok' => false, 'type' => 'info', 'message' => 'Waiting for Admin/DB discount table sync before confirming or disputing transactions.'];
            }

            $txnId = (int) ($post['transaction_id'] ?? 0);
            if ($txnId <= 0) {
                return ['ok' => false, 'type' => 'error', 'message' => 'Invalid discount transaction selected.'];
            }

            $table  = $info['table'];
            $colSet = $info['columns'];

            try {
                // Verify ownership before updating.
                $ownerWhere = [];
                $ownerParams = [$txnId];
                if (isset($colSet['member_id'])) {
                    $ownerWhere[] = 'dt.member_id = ?';
                    $ownerParams[] = $memberId;
                }
                if (isset($colSet['purchase_id'])) {
                    $pChk = $pdo->query("SHOW TABLES LIKE 'discount_purchases'");
                    if ($pChk && $pChk->fetchColumn() !== false) {
                        $ownerWhere[] = 'dp.member_id = ?';
                        $ownerParams[] = $memberId;
                        $join = ' LEFT JOIN discount_purchases dp ON dp.purchase_id = dt.purchase_id ';
                    } else {
                        $join = '';
                    }
                } else {
                    $join = '';
                }
                if (isset($colSet['entered_by'])) {
                    $ownerWhere[] = 'dt.entered_by = ?';
                    $ownerParams[] = $userId;
                }

                if ($ownerWhere === []) {
                    return ['ok' => false, 'type' => 'error', 'message' => 'Unable to verify transaction ownership.'];
                }

                $check = $pdo->prepare(
                    "SELECT dt.id, dt.status FROM `{$table}` dt {$join}
                     WHERE dt.id = ? AND (" . implode(' OR ', $ownerWhere) . ') LIMIT 1'
                );
                $check->execute($ownerParams);
                $row = $check->fetch(PDO::FETCH_ASSOC);

                if (!$row) {
                    return ['ok' => false, 'type' => 'error', 'message' => 'Discount transaction not found on your account.'];
                }

                if ($action === 'confirm') {
                    // Never bypass Team D's matching & Admin verification workflow by marking 'verified' directly.
                    // Delegate to Team D's workflow if available, or transition to partner_confirmation_pending.
                    $statusCol = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
                    $statusType = (string) ($statusCol['Type'] ?? '');
                    $nextStatus = str_contains($statusType, "'partner_confirmation_pending'")
                        ? 'partner_confirmation_pending'
                        : 'pending';
                    $set = ['status = ?'];
                    $updParams = [$nextStatus];
                    if (isset($colSet['member_confirmed'])) {
                        $set[] = 'member_confirmed = 1';
                    }
                    if (isset($colSet['member_confirmed_at'])) {
                        $set[] = 'member_confirmed_at = NOW()';
                    }
                    $updParams[] = $txnId;

                    $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $set) . ' WHERE id = ?')->execute($updParams);
                    if (function_exists('log_audit')) {
                        log_audit($pdo, 'member_discount_confirmed_pending_match', $table, $txnId, 'Member confirmed; awaiting partner/Admin match');
                    }
                    return ['ok' => true, 'type' => 'success', 'message' => 'Confirmation recorded. Transaction sent for partner matching & verification.'];
                }

                // Dispute action
                $reason = trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', (string) ($post['dispute_reason'] ?? ''))) ?? '');
                $reason = mb_substr($reason, 0, 250);

                $set = ['status = ?'];
                $updParams = ['rejected'];
                if ($reason !== '' && isset($colSet['dispute_reason'])) {
                    $set[] = 'dispute_reason = ?';
                    $updParams[] = $reason;
                } elseif ($reason !== '' && isset($colSet['notes'])) {
                    $set[] = 'notes = ?';
                    $updParams[] = $reason;
                }
                if (isset($colSet['verified_by'])) {
                    $set[] = 'verified_by = ?';
                    $updParams[] = $userId;
                }
                if (isset($colSet['verified_at'])) {
                    $set[] = 'verified_at = NOW()';
                }
                $updParams[] = $txnId;

                $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $set) . ' WHERE id = ?')->execute($updParams);

                if (function_exists('log_audit')) {
                    log_audit($pdo, 'member_discount_disputed', $table, $txnId, $reason !== '' ? $reason : 'Disputed by member');
                }

                return ['ok' => true, 'type' => 'warning', 'message' => 'Transaction marked as Disputed for Admin review.'];
            } catch (Throwable $e) {
                error_log('[Cards Discount] Action error: ' . $e->getMessage());
                return ['ok' => false, 'type' => 'error', 'message' => 'Unable to update the transaction right now.'];
            }
        }

        if ($action === 'log_visit') {
            $partnerInput = trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', (string) ($post['partner_name'] ?? ''))) ?? '');
            $visitDate    = trim((string) ($post['visit_date'] ?? date('Y-m-d')));
            $billRaw      = (string) ($post['bill_amount'] ?? '');
            $discPctRaw   = (string) ($post['discount_percent'] ?? '');
            $invoiceRef   = trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', (string) ($post['invoice_number'] ?? ''))) ?? '');

            if ($partnerInput === '' || mb_strlen($partnerInput) > 150) {
                return ['ok' => false, 'type' => 'error', 'message' => 'Please enter the Partner / Business Name (max 150 characters).'];
            }

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate) || $visitDate > date('Y-m-d')) {
                return ['ok' => false, 'type' => 'error', 'message' => 'Please enter a valid visit date (today or earlier).'];
            }

            if (!is_numeric($billRaw) || (float) $billRaw <= 0) {
                return ['ok' => false, 'type' => 'error', 'message' => 'Bill Amount must be greater than ₹0.'];
            }

            if (!is_numeric($discPctRaw) || (float) $discPctRaw < 0 || (float) $discPctRaw > 100) {
                return ['ok' => false, 'type' => 'error', 'message' => 'Discount % must be between 0 and 100.'];
            }

            $billAmount     = round((float) $billRaw, 2);
            $inputPct       = round((float) $discPctRaw, 2);
            $discountAmount = round($billAmount * ($inputPct / 100), 2);
            $payableAmount  = round($billAmount - $discountAmount, 2);
            $exactPercent   = $billAmount > 0 ? round(($discountAmount * 100) / $billAmount, 2) : 0.00;
            $txnRef         = 'TXN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            if ($info === null) {
                return [
                    'ok'      => false,
                    'type'    => 'info',
                    'message' => 'Waiting for Admin/DB discount table sync. Your visit (' . $txnRef . ') will be loggable once the shared discount_transactions table is enabled.',
                ];
            }

            $table  = $info['table'];
            $colSet = $info['columns'];

            try {
                // Duplicate-entry protection (same member, same bill amount, same day or invoice)
                $dupSql = "SELECT id FROM `{$table}` WHERE member_id = ? AND bill_amount = ? AND DATE(created_at) = ?";
                $dupParams = [$memberId, number_format($billAmount, 2, '.', ''), $visitDate];
                if ($invoiceRef !== '' && isset($colSet['invoice_number'])) {
                    $dupSql = "SELECT id FROM `{$table}` WHERE member_id = ? AND ((bill_amount = ? AND DATE(created_at) = ?) OR invoice_number = ?)";
                    $dupParams[] = $invoiceRef;
                }
                $dupStmt = $pdo->prepare($dupSql . ' LIMIT 1');
                $dupStmt->execute($dupParams);
                if ($dupStmt->fetchColumn() !== false) {
                    return ['ok' => false, 'type' => 'warning', 'message' => 'Duplicate entry flagged: a matching discount visit was already recorded.'];
                }

                // Resolve optional service_providers.id if user entered a matching ASP code or business name
                $aspId = null;
                try {
                    $spStmt = $pdo->prepare(
                        "SELECT id FROM service_providers
                         WHERE approval_status = 'approved' AND activation_status = 'active'
                           AND (UPPER(asp_code) = UPPER(?) OR LOWER(business_name) = LOWER(?))
                         LIMIT 1"
                    );
                    $spStmt->execute([$partnerInput, $partnerInput]);
                    $spFound = $spStmt->fetchColumn();
                    if ($spFound !== false) {
                        $aspId = (int) $spFound;
                    }
                } catch (Throwable $e) {
                    $aspId = null;
                }

                $pdo->beginTransaction();

                $purchaseId = null;
                if (isset($colSet['purchase_id'])) {
                    $pChk = $pdo->query("SHOW TABLES LIKE 'discount_purchases'");
                    if ($pChk && $pChk->fetchColumn() !== false) {
                        $pRef = 'PUR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
                        $pIns = $pdo->prepare('INSERT INTO discount_purchases (purchase_reference, member_id, asp_id) VALUES (?, ?, ?)');
                        $pIns->execute([$pRef, $memberId, $aspId]);
                        $purchaseId = (int) $pdo->lastInsertId();
                    }
                }

                $insCols = [];
                $insVals = [];
                $insParams = [];

                $addCol = static function (string $col, mixed $val) use (&$insCols, &$insVals, &$insParams, $colSet): void {
                    if (isset($colSet[$col])) {
                        $insCols[] = "`{$col}`";
                        $insVals[] = '?';
                        $insParams[] = $val;
                    }
                };

                if ($purchaseId !== null) {
                    $addCol('purchase_id', $purchaseId);
                }
                $addCol('reference_id', $txnRef);
                $addCol('transaction_id', $txnRef);
                $addCol('form_token', bin2hex(random_bytes(24)));
                $addCol('invoice_number', $invoiceRef !== '' ? $invoiceRef : null);
                $addCol('entry_mode', 'member');
                $addCol('entered_by', $userId);
                $addCol('member_id', $memberId);
                $addCol('partner_name', $partnerInput);
                $addCol('visit_date', $visitDate);
                $addCol('bill_amount', number_format($billAmount, 2, '.', ''));
                $addCol('discount_amount', number_format($discountAmount, 2, '.', ''));
                $addCol('payable_amount', number_format($payableAmount, 2, '.', ''));
                $addCol('discount_percent', number_format($exactPercent, 2, '.', ''));
                $addCol('status', 'pending');

                $sql = sprintf(
                    'INSERT INTO `%s` (%s) VALUES (%s)',
                    $table,
                    implode(', ', $insCols),
                    implode(', ', $insVals)
                );
                $pdo->prepare($sql)->execute($insParams);
                $pdo->commit();

                return [
                    'ok'      => true,
                    'type'    => 'success',
                    'message' => 'Discount visit recorded (' . $txnRef . '). Status: Partner Confirmation Pending.',
                ];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[Cards Discount] Log visit error: ' . $e->getMessage());
                return ['ok' => false, 'type' => 'error', 'message' => 'Could not record the discount visit right now. Please try again.'];
            }
        }

        return ['ok' => false, 'type' => 'error', 'message' => 'Unsupported discount action.'];
    }
}
