<?php
/**
 * Aapla Sarthi - Tie-up Request Domain Helpers
 *
 * Shared validation, unique reference generation, single-use submission token
 * protection, database persistence, and Admin review workflow for tie_up_requests.
 */

declare(strict_types=1);

if (is_file(__DIR__ . '/../config/app.php')) {
    require_once __DIR__ . '/../config/app.php';
    prevent_direct_file_access(__FILE__);
}

if (!function_exists('tie_up_allowed_statuses')) {
    /**
     * Return valid statuses for tie_up_requests.
     *
     * @return list<string>
     */
    function tie_up_allowed_statuses(): array
    {
        return ['pending', 'approved', 'rejected'];
    }
}

if (!function_exists('tie_up_clean_single_line')) {
    /**
     * Normalize a single-line text input (removes null bytes, trims, collapses spaces).
     */
    function tie_up_clean_single_line(mixed $value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $clean = str_replace("\0", '', trim((string) $value));
        return preg_replace('/\s+/u', ' ', $clean) ?? $clean;
    }
}

if (!function_exists('tie_up_clean_multiline')) {
    /**
     * Normalize a multiline text input while keeping intentional line breaks.
     */
    function tie_up_clean_multiline(mixed $value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $clean = str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], trim((string) $value));
        return preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean;
    }
}

if (!function_exists('tie_up_validate_request')) {
    /**
     * Validate and normalize public Request New Tie-up form input.
     *
     * Fields match includes/header.php:
     * - Name (requester_name)
     * - Mobile number (mobile)
     * - Area / PIN code (area_pincode)
     * - Business category needed (business_category)
     * - Business name (optional) (business_name)
     * - Suggestions (suggestions)
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, ?string>, 1: array<string, string>}
     */
    function tie_up_validate_request(array $input): array
    {
        $requesterName = tie_up_clean_single_line($input['requester_name'] ?? '');
        $mobileDigits  = preg_replace('/\D+/', '', tie_up_clean_single_line($input['mobile'] ?? '')) ?? '';
        $areaPincode   = tie_up_clean_single_line($input['area_pincode'] ?? '');
        $category      = tie_up_clean_single_line($input['business_category'] ?? '');
        $businessName  = tie_up_clean_single_line($input['business_name'] ?? '');
        $suggestions   = tie_up_clean_multiline($input['suggestions'] ?? '');

        $errors = [];

        if ($requesterName === '' || mb_strlen($requesterName) < 2 || mb_strlen($requesterName) > 150) {
            $errors['requester_name'] = 'Please enter your name (2 to 150 characters).';
        }

        if (!preg_match('/^[6-9]\d{9}$/', $mobileDigits)) {
            $errors['mobile'] = 'Please enter a valid 10-digit Indian mobile number.';
        }

        if ($areaPincode === '' || mb_strlen($areaPincode) < 2 || mb_strlen($areaPincode) > 150) {
            $errors['area_pincode'] = 'Please enter your area or PIN code (2 to 150 characters).';
        } elseif (!preg_match('/[A-Za-z0-9]/', $areaPincode)) {
            $errors['area_pincode'] = 'Area / PIN code must contain letters or digits.';
        } elseif (ctype_digit($areaPincode) && !preg_match('/^[1-9]\d{5}$/', $areaPincode)) {
            $errors['area_pincode'] = 'PIN code must be a valid 6-digit number.';
        }

        if ($category === '' || mb_strlen($category) < 2 || mb_strlen($category) > 150) {
            $errors['business_category'] = 'Please enter the business category needed (2 to 150 characters).';
        }

        if ($businessName !== '' && mb_strlen($businessName) > 200) {
            $errors['business_name'] = 'Business name must be 200 characters or fewer.';
        }

        if ($suggestions !== '' && mb_strlen($suggestions) > 1000) {
            $errors['suggestions'] = 'Suggestions must be 1000 characters or fewer.';
        }

        $clean = [
            'requester_name'    => $requesterName,
            'mobile'            => $mobileDigits,
            'area_pincode'      => $areaPincode,
            'business_category' => $category,
            'business_name'     => $businessName !== '' ? $businessName : null,
            'suggestions'       => $suggestions !== '' ? $suggestions : null,
        ];

        return [$clean, $errors];
    }
}

if (!function_exists('tie_up_generate_reference')) {
    /**
     * Generate a unique server-side request reference number (e.g., TUR-20261217-A1B2C3).
     */
    function tie_up_generate_reference(?string $datePrefix = null): string
    {
        $date = $datePrefix ?? date('Ymd');
        return 'TUR-' . $date . '-' . strtoupper(bin2hex(random_bytes(3)));
    }
}

if (!function_exists('tie_up_issue_form_token')) {
    /**
     * Issue and store a single-use form submission token in the session.
     */
    function tie_up_issue_form_token(): string
    {
        if (function_exists('start_secure_session') && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            start_secure_session();
        }
        $token = bin2hex(random_bytes(32));
        if (!isset($_SESSION['tie_up_form_tokens']) || !is_array($_SESSION['tie_up_form_tokens'])) {
            $_SESSION['tie_up_form_tokens'] = [];
        }
        $_SESSION['tie_up_form_tokens'][$token] = time();
        if (count($_SESSION['tie_up_form_tokens']) > 10) {
            $_SESSION['tie_up_form_tokens'] = array_slice($_SESSION['tie_up_form_tokens'], -10, null, true);
        }
        return $token;
    }
}

if (!function_exists('tie_up_consume_form_token')) {
    /**
     * Atomically validate and consume a single-use submission token from the session.
     */
    function tie_up_consume_form_token(?string $token): bool
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return false;
        }
        if (empty($_SESSION['tie_up_form_tokens']) || !is_array($_SESSION['tie_up_form_tokens'])) {
            return false;
        }
        if (!array_key_exists($token, $_SESSION['tie_up_form_tokens'])) {
            return false;
        }
        unset($_SESSION['tie_up_form_tokens'][$token]);
        return true;
    }
}

if (!function_exists('tie_up_table_exists')) {
    /**
     * Check whether the tie_up_requests table exists in the connected database.
     */
    function tie_up_table_exists(PDO $pdo): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['tie_up_requests']);
        return (int) $stmt->fetchColumn() > 0;
    }
}

if (!function_exists('tie_up_get_category_suggestions')) {
    /**
     * Fetch active business categories to offer as optional autocomplete suggestions.
     *
     * @return list<string>
     */
    function tie_up_get_category_suggestions(PDO $pdo): array
    {
        try {
            $stmt = $pdo->query(
                'SELECT c.name
                 FROM business_categories c
                 JOIN business_categories p ON p.id = c.parent_id
                 WHERE c.is_active = 1 AND p.is_active = 1 AND p.parent_id IS NULL
                 GROUP BY c.name
                 ORDER BY MIN(p.sort_order) ASC, MIN(c.sort_order) ASC, c.name ASC'
            );
            $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
            return array_values(array_filter(array_map('strval', $names ?: [])));
        } catch (Throwable $ex) {
            error_log('[Aapla Sarthi Tie-up] Category lookup failed: ' . $ex->getMessage());
            return [];
        }
    }
}

if (!function_exists('tie_up_create_request')) {
    /**
     * Persist a validated tie-up request as Pending and write an audit log entry.
     *
     * @param array<string, ?string> $clean
     * @return array{id: int, request_reference: string}
     */
    function tie_up_create_request(PDO $pdo, array $clean, string $submissionToken): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $submissionToken)) {
            throw new RuntimeException('Invalid submission token. Please refresh the page and try again.');
        }

        // Prevent duplicate insert even if the same submission_token races.
        $dupCheck = $pdo->prepare('SELECT id FROM tie_up_requests WHERE submission_token = ? LIMIT 1');
        $dupCheck->execute([$submissionToken]);
        if ($dupCheck->fetchColumn()) {
            throw new RuntimeException('This tie-up request has already been submitted.');
        }

        $sql = 'INSERT INTO tie_up_requests
                  (request_reference, submission_token, requester_name, mobile, area_pincode,
                   business_category, business_name, suggestions, status, submitted_at)
                VALUES
                  (:ref, :token, :name, :mobile, :area_pincode,
                   :category, :business_name, :suggestions, :status, NOW())';

        $attempts = 0;
        while ($attempts < 5) {
            $attempts++;
            $ref = tie_up_generate_reference();
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':ref'           => $ref,
                    ':token'         => $submissionToken,
                    ':name'          => $clean['requester_name'],
                    ':mobile'        => $clean['mobile'],
                    ':area_pincode'  => $clean['area_pincode'],
                    ':category'      => $clean['business_category'],
                    ':business_name' => $clean['business_name'],
                    ':suggestions'   => $clean['suggestions'],
                    ':status'        => 'pending',
                ]);
                $newId = (int) $pdo->lastInsertId();

                if (function_exists('log_audit')) {
                    log_audit(
                        $pdo,
                        'tie_up_request_submitted',
                        'tie_up_requests',
                        $newId,
                        sprintf(
                            'Ref %s | Category: %s | Area/PIN: %s%s',
                            $ref,
                            (string) $clean['business_category'],
                            (string) $clean['area_pincode'],
                            $clean['business_name'] ? ' | Business: ' . $clean['business_name'] : ''
                        )
                    );
                }

                return ['id' => $newId, 'request_reference' => $ref];
            } catch (PDOException $ex) {
                // Retry only on request_reference collision; fail fast on submission_token duplicate.
                if ($ex->getCode() === '23000') {
                    $dupCheck->execute([$submissionToken]);
                    if ($dupCheck->fetchColumn()) {
                        throw new RuntimeException('This tie-up request has already been submitted.');
                    }
                    if ($attempts < 5) {
                        continue;
                    }
                }
                throw $ex;
            }
        }

        throw new RuntimeException('Unable to generate a unique request reference. Please try again.');
    }
}

if (!function_exists('tie_up_build_admin_filter')) {
    /**
     * Build a safe prepared WHERE clause for Admin listing search and status filter.
     *
     * @return array{0: string, 1: list<string>}
     */
    function tie_up_build_admin_filter(string $status, string $q): array
    {
        $where = [];
        $params = [];

        $normalizedStatus = strtolower(trim($status));
        if (in_array($normalizedStatus, tie_up_allowed_statuses(), true)) {
            $where[] = 'tr.status = ?';
            $params[] = $normalizedStatus;
        }

        $cleanQuery = tie_up_clean_single_line($q);
        if ($cleanQuery !== '') {
            $like = '%' . $cleanQuery . '%';
            $where[] = '(tr.request_reference LIKE ? OR tr.business_name LIKE ? OR tr.requester_name LIKE ? OR tr.mobile LIKE ? OR tr.area_pincode LIKE ? OR tr.business_category LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }
}

if (!function_exists('tie_up_find_request')) {
    /**
     * Fetch one tie-up request with reviewer identity (if reviewed).
     *
     * @return array<string, mixed>|null
     */
    function tie_up_find_request(PDO $pdo, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT tr.*, COALESCE(u.email, u.mobile) AS reviewed_by_name
             FROM tie_up_requests tr
             LEFT JOIN users u ON u.id = tr.reviewed_by
             WHERE tr.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!function_exists('tie_up_apply_review_action')) {
    /**
     * Approve or reject a Pending tie-up request atomically inside a transaction.
     *
     * @return array{id: int, request_reference: string, status: string}
     */
    function tie_up_apply_review_action(
        PDO $pdo,
        int $adminId,
        int $id,
        string $action,
        string $rejectionReason = ''
    ): array {
        $action = strtolower(trim($action));
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw new RuntimeException('Unknown review action.');
        }
        if ($adminId <= 0) {
            throw new RuntimeException('Valid administrator account is required.');
        }
        if ($id <= 0) {
            throw new RuntimeException('Invalid tie-up request ID.');
        }

        $cleanReason = tie_up_clean_multiline($rejectionReason);
        if ($action === 'reject') {
            if ($cleanReason === '') {
                throw new RuntimeException('Please enter a rejection reason before rejecting this request.');
            }
            if (mb_strlen($cleanReason) > 500) {
                $cleanReason = mb_substr($cleanReason, 0, 500);
            }
        }

        $newStatus = $action === 'approve' ? 'approved' : 'rejected';

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT * FROM tie_up_requests WHERE id = ? FOR UPDATE');
            $lock->execute([$id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                throw new RuntimeException('Tie-up request not found.');
            }

            if (($row['status'] ?? '') !== 'pending') {
                throw new RuntimeException(
                    sprintf('Cannot %s: request %s is already %s.', $action, $row['request_reference'], $row['status'])
                );
            }

            $upd = $pdo->prepare(
                'UPDATE tie_up_requests
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(), rejection_reason = ?
                 WHERE id = ? AND status = ?'
            );
            $upd->execute([
                $newStatus,
                $adminId,
                $action === 'reject' ? $cleanReason : null,
                $id,
                'pending',
            ]);

            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('This request was already reviewed by another administrator.');
            }

            $auditAction = $action === 'approve' ? 'tie_up_request_approved' : 'tie_up_request_rejected';
            $note = $row['request_reference']
                . ($row['business_name'] ? ' - ' . $row['business_name'] : '')
                . ($action === 'reject' ? '. Reason: ' . $cleanReason : '');

            if (function_exists('admin_audit')) {
                admin_audit(
                    $pdo,
                    $auditAction,
                    'tie_up_requests',
                    $id,
                    $note,
                    ['Status' => 'pending'],
                    ['Status' => $newStatus]
                );
            } elseif (function_exists('log_audit')) {
                log_audit($pdo, $auditAction, 'tie_up_requests', $id, $note);
            }

            $pdo->commit();
            return [
                'id' => $id,
                'request_reference' => (string) $row['request_reference'],
                'status' => $newStatus,
            ];
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
    }
}
