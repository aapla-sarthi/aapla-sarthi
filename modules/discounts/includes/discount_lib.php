<?php
/**
 * Team D / Team G Shared Integration:
 * Discount submission helpers for Members and Authorised Service Providers (ASPs).
 *
 * Uses central tables:
 *   - discount_purchases
 *   - discount_transactions
 *   - discount_submission_reminders
 * And shared Team G infrastructure:
 *   - config/auth.php, config/db.php, config/security.php
 *   - modules/notifications/includes/notifications_lib.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/auth.php';
require_once __DIR__ . '/../../../config/db.php';
require_once __DIR__ . '/../../../config/security.php';
if (is_file(__DIR__ . '/../../notifications/includes/notifications_lib.php')) {
    require_once __DIR__ . '/../../notifications/includes/notifications_lib.php';
}

/**
 * Resolves the authenticated Member or ASP profile for the current logged-in user.
 */
function discounts_resolve_actor(PDO $pdo, int $userId, string $role): array
{
    if ($role === 'member') {
        $stmt = $pdo->prepare(
            "SELECT m.id, m.user_id, m.member_code AS actor_code, m.full_name AS actor_name, m.mobile, m.email, m.status
             FROM members m
             INNER JOIN users u ON u.id = m.user_id AND u.status = 'active'
             WHERE m.user_id = ?
             ORDER BY m.id DESC
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'mode' => 'member', 'error' => 'No active member profile is linked to your account yet.'];
        }
        $memberStatusOk = in_array((string) $row['status'], ['active', 'approved'], true);
        $cardChk = $pdo->prepare(
            "SELECT 1
             FROM member_cards mc
             INNER JOIN member_registrations r ON r.id = mc.registration_id AND r.member_id = mc.member_id
             WHERE mc.member_id = ?
               AND r.status = 'successful'
               AND r.registration_type <> 'health_awareness'
               AND (
                   (mc.card_type IN ('health', 'gold') AND mc.status = 'active' AND mc.payment_date IS NOT NULL AND r.amount > 0)
                   OR (mc.card_type = 'diagnostic' AND mc.status IN ('pending', 'inactive', 'active') AND r.amount = 0)
               )
               AND DATE(mc.activation_date) <= CURDATE()
               AND (mc.expiry_date IS NULL OR mc.expiry_date >= CURDATE())
               AND NOT EXISTS (
                   SELECT 1 FROM payments pr
                   WHERE pr.registration_id = r.id
                     AND pr.gateway IN ('Razorpay', 'Razorpay-renewal')
                     AND pr.verification_status = 'verified'
                     AND pr.status = 'refunded'
               )
             LIMIT 1"
        );
        $cardChk->execute([(int) $row['id']]);
        $hasEligibleCard = ($cardChk->fetchColumn() !== false);
        $eligible = $memberStatusOk && $hasEligibleCard;
        return [
            'ok' => $eligible,
            'mode' => 'member',
            'entry_mode' => 'member',
            'actor_id' => (int) $row['id'],
            'user_id' => $userId,
            'actor_code' => (string) $row['actor_code'],
            'actor_name' => (string) $row['actor_name'],
            'email' => (string) ($row['email'] ?? ''),
            'status' => (string) $row['status'],
            'error' => $eligible ? '' : 'Your member card must be paid, activated (past any waiting period), and within validity dates before submitting discount claims.',
        ];
    }

    if ($role === 'asp') {
        $stmt = $pdo->prepare(
            "SELECT sp.id, sp.user_id, sp.asp_code AS actor_code, sp.business_name AS actor_name,
                    sp.contact_number AS mobile, sp.email, sp.approval_status, sp.activation_status
             FROM service_providers sp
             INNER JOIN users u ON u.id = sp.user_id AND u.status = 'active'
             WHERE sp.user_id = ?
             ORDER BY sp.id DESC
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'mode' => 'asp', 'error' => 'No Authorised Service Provider profile is linked to your account.'];
        }
        $eligible = ((string) $row['approval_status'] === 'approved' && (string) $row['activation_status'] === 'active');
        return [
            'ok' => $eligible,
            'mode' => 'asp',
            'entry_mode' => 'ASP',
            'actor_id' => (int) $row['id'],
            'user_id' => $userId,
            'actor_code' => (string) $row['actor_code'],
            'actor_name' => (string) $row['actor_name'],
            'email' => (string) ($row['email'] ?? ''),
            'status' => (string) $row['approval_status'] . ' / ' . (string) $row['activation_status'],
            'error' => $eligible ? '' : 'Your Authorised Service Provider account must be approved and active to submit discounts.',
        ];
    }

    return ['ok' => false, 'mode' => $role, 'error' => 'Only active Members or Authorised Service Providers can submit discounts.'];
}

/**
 * Lists approved & active service providers for Member selection.
 */
function discounts_active_asps(PDO $pdo): array
{
    return $pdo->query(
        "SELECT id, asp_code, business_name, city, district, discount_text, discount_percent
         FROM public_partners
         ORDER BY business_name ASC"
    )->fetchAll();
}

/**
 * Generates an unused random purchase or transaction reference.
 */
function discounts_generate_reference(string $prefix): string
{
    return strtoupper($prefix) . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
}

/**
 * Submits a Member or ASP discount entry inside a database transaction,
 * reusing/linking `discount_purchases` and inserting into `discount_transactions`.
 */
function discounts_submit_entry(PDO $pdo, array $actor, array $input): array
{
    if (empty($actor['ok']) || empty($actor['actor_id']) || empty($actor['user_id'])) {
        throw new RuntimeException((string) ($actor['error'] ?? 'You are not eligible to submit discount entries.'));
    }

    $entryMode = (string) $actor['entry_mode']; // 'member' | 'ASP'
    $actorId = (int) $actor['actor_id'];
    $userId = (int) $actor['user_id'];

    $purchaseRefInput = strtoupper(trim((string) ($input['purchase_reference'] ?? '')));
    $invoiceNumber = mb_substr(trim((string) ($input['invoice_number'] ?? '')), 0, 100);
    $formToken = trim((string) ($input['form_token'] ?? ''));
    if ($formToken === '' || strlen($formToken) > 128) {
        $formToken = bin2hex(random_bytes(24));
    }

    $billRaw = trim((string) ($input['bill_amount'] ?? ''));
    $discRaw = trim((string) ($input['discount_amount'] ?? ''));
    if (!is_numeric($billRaw) || !is_numeric($discRaw)) {
        throw new RuntimeException('Please enter valid numeric bill and discount amounts.');
    }

    $billAmount = round((float) $billRaw, 2);
    $discountAmount = round((float) $discRaw, 2);
    if ($billAmount <= 0) {
        throw new RuntimeException('Bill amount must be greater than zero.');
    }
    if ($discountAmount < 0) {
        throw new RuntimeException('Discount amount cannot be negative.');
    }
    if ($discountAmount > $billAmount) {
        throw new RuntimeException('Discount amount cannot exceed the total bill amount.');
    }

    $payableAmount = round($billAmount - $discountAmount, 2);
    $discountPercent = round(($discountAmount * 100) / $billAmount, 2);

    // Duplicate-click / form-replay check prior to transaction.
    $dupTokenStmt = $pdo->prepare('SELECT id FROM discount_transactions WHERE form_token = ? LIMIT 1');
    $dupTokenStmt->execute([$formToken]);
    if ($dupTokenStmt->fetchColumn()) {
        throw new RuntimeException('This form submission has already been recorded. Please refresh before submitting another entry.');
    }

    $memberId = $entryMode === 'member' ? $actorId : null;
    $aspId = $entryMode === 'ASP' ? $actorId : null;

    $pdo->beginTransaction();
    try {
        $purchaseId = 0;
        $purchaseRef = '';
        $counterpartyMemberId = $memberId;
        $counterpartyAspId = $aspId;

        if ($purchaseRefInput !== '') {
            $ps = $pdo->prepare('SELECT purchase_id, purchase_reference, member_id, asp_id FROM discount_purchases WHERE purchase_reference = ? LIMIT 1 FOR UPDATE');
            $ps->execute([$purchaseRefInput]);
            $existingPurchase = $ps->fetch();
            if (!$existingPurchase) {
                throw new RuntimeException('No existing purchase was found with reference ' . $purchaseRefInput . '.');
            }

            $purchaseId = (int) $existingPurchase['purchase_id'];
            $purchaseRef = (string) $existingPurchase['purchase_reference'];
            $dpMemberId = $existingPurchase['member_id'] !== null ? (int) $existingPurchase['member_id'] : null;
            $dpAspId = $existingPurchase['asp_id'] !== null ? (int) $existingPurchase['asp_id'] : null;

            if ($entryMode === 'member') {
                if ($dpMemberId === null || $dpMemberId !== $actorId) {
                    throw new RuntimeException('You cannot submit a confirmation for another member\'s or unassigned purchase.');
                }
            } else {
                if ($dpAspId === null || $dpAspId !== $actorId) {
                    throw new RuntimeException('You cannot submit a confirmation for another service provider\'s or unassigned purchase.');
                }
            }

            $dupSideStmt = $pdo->prepare('SELECT id FROM discount_transactions WHERE purchase_id = ? AND entry_mode = ? LIMIT 1');
            $dupSideStmt->execute([$purchaseId, $entryMode]);
            if ($dupSideStmt->fetchColumn()) {
                throw new RuntimeException('Your side (' . $entryMode . ') has already been submitted for purchase ' . $purchaseRef . '.');
            }

            $counterpartyMemberId = $dpMemberId;
            $counterpartyAspId = $dpAspId;
        } else {
            if ($entryMode === 'member') {
                $targetAspId = (int) ($input['asp_id'] ?? 0);
                if ($targetAspId <= 0) {
                    throw new RuntimeException('Please select an Authorised Service Provider or enter an existing purchase reference.');
                }
                $aspChk = $pdo->prepare("SELECT id FROM service_providers WHERE id = ? AND approval_status = 'approved' AND activation_status = 'active' LIMIT 1");
                $aspChk->execute([$targetAspId]);
                if (!$aspChk->fetchColumn()) {
                    throw new RuntimeException('The selected Authorised Service Provider is not currently active.');
                }
                $counterpartyAspId = $targetAspId;
            } else {
                $lookup = trim((string) ($input['member_lookup'] ?? ''));
                if ($lookup === '') {
                    throw new RuntimeException('Please enter the customer Member Code or Mobile Number, or enter an existing purchase reference.');
                }
                $memChk = $pdo->prepare(
                    "SELECT id, status FROM members
                     WHERE UPPER(member_code) = UPPER(?) OR mobile = ?
                     ORDER BY id DESC
                     LIMIT 1"
                );
                $memChk->execute([$lookup, $lookup]);
                $memRow = $memChk->fetch();
                if (!$memRow) {
                    throw new RuntimeException('No member found matching "' . $lookup . '".');
                }
                if (!in_array((string) $memRow['status'], ['active', 'approved'], true)) {
                    throw new RuntimeException('That member account is not active (status: ' . $memRow['status'] . ').');
                }
                $memCardChk = $pdo->prepare(
                    "SELECT 1
                     FROM member_cards mc
                     INNER JOIN member_registrations r ON r.id = mc.registration_id AND r.member_id = mc.member_id
                     WHERE mc.member_id = ?
                       AND r.status = 'successful'
                       AND r.registration_type <> 'health_awareness'
                       AND (
                           (mc.card_type IN ('health', 'gold') AND mc.status = 'active' AND mc.payment_date IS NOT NULL AND r.amount > 0)
                           OR (mc.card_type = 'diagnostic' AND mc.status IN ('pending', 'inactive', 'active') AND r.amount = 0)
                       )
                       AND DATE(mc.activation_date) <= CURDATE()
                       AND (mc.expiry_date IS NULL OR mc.expiry_date >= CURDATE())
                       AND NOT EXISTS (
                           SELECT 1 FROM payments pr
                           WHERE pr.registration_id = r.id
                             AND pr.gateway IN ('Razorpay', 'Razorpay-renewal')
                             AND pr.verification_status = 'verified'
                             AND pr.status = 'refunded'
                       )
                     LIMIT 1"
                );
                $memCardChk->execute([(int) $memRow['id']]);
                if ($memCardChk->fetchColumn() === false) {
                    throw new RuntimeException('This member does not have an active, paid, and currently valid membership card.');
                }
                $counterpartyMemberId = (int) $memRow['id'];
            }

            $purchaseRef = discounts_generate_reference('PUR');
            $insPurchase = $pdo->prepare(
                'INSERT INTO discount_purchases (purchase_reference, member_id, asp_id)
                 VALUES (?, ?, ?)'
            );
            $insPurchase->execute([$purchaseRef, $counterpartyMemberId, $counterpartyAspId]);
            $purchaseId = (int) $pdo->lastInsertId();
        }

        $txRef = discounts_generate_reference('DSC');
        // Note: trg_discount_transactions_before_insert requires member_id=NULL for ASP mode and asp_id=NULL for member mode.
        $insTx = $pdo->prepare(
            "INSERT INTO discount_transactions
             (purchase_id, reference_id, form_token, invoice_number, entry_mode, entered_by,
              member_id, asp_id, bill_amount, discount_amount, payable_amount, discount_percent, status)
             VALUES
             (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')"
        );
        $insTx->execute([
            $purchaseId,
            $txRef,
            $formToken,
            $invoiceNumber !== '' ? $invoiceNumber : null,
            $entryMode,
            $userId,
            $entryMode === 'member' ? $actorId : null,
            $entryMode === 'ASP' ? $actorId : null,
            number_format($billAmount, 2, '.', ''),
            number_format($discountAmount, 2, '.', ''),
            number_format($payableAmount, 2, '.', ''),
            number_format($discountPercent, 2, '.', ''),
        ]);
        $txId = (int) $pdo->lastInsertId();

        // Update reminder state for current submitter ('paused') and counterparty ('pending' if not submitted yet).
        $pdo->prepare(
            "INSERT INTO discount_submission_reminders (purchase_id, recipient_type, reminder_status, next_reminder_at)
             VALUES (?, ?, 'paused', NULL)
             ON DUPLICATE KEY UPDATE reminder_status = 'paused', next_reminder_at = NULL"
        )->execute([$purchaseId, $entryMode]);

        $counterMode = $entryMode === 'member' ? 'ASP' : 'member';
        $counterExists = $pdo->prepare('SELECT id FROM discount_transactions WHERE purchase_id = ? AND entry_mode = ? LIMIT 1');
        $counterExists->execute([$purchaseId, $counterMode]);
        $bothSubmitted = (bool) $counterExists->fetchColumn();
        if (!$bothSubmitted) {
            $pdo->prepare(
                "INSERT INTO discount_submission_reminders (purchase_id, recipient_type, reminder_status, next_reminder_at)
                 VALUES (?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 24 HOUR))
                 ON DUPLICATE KEY UPDATE reminder_status = 'pending', next_reminder_at = DATE_ADD(NOW(), INTERVAL 24 HOUR)"
            )->execute([$purchaseId, $counterMode]);
        }

        log_audit(
            $pdo,
            'submit_discount_entry',
            'discount_transactions',
            $txId,
            "{$purchaseRef} ({$entryMode}) Bill={$billAmount}, Discount={$discountAmount}"
        );

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Post-commit notifications & logged emails (never fail/rollback the committed transaction).
    $billFmt = number_format($billAmount, 2);
    $discFmt = number_format($discountAmount, 2);
    $payFmt = number_format($payableAmount, 2);

    if (function_exists('notifications_safe_notify')) {
        notifications_safe_notify(
            $pdo,
            $userId,
            'Discount Entry Submitted',
            "Your discount entry {$txRef} for purchase {$purchaseRef} (Bill ₹{$billFmt}, Discount ₹{$discFmt}, Payable ₹{$payFmt}) was submitted.",
            'discount',
            $txRef
        );
    }

    if (!empty($actor['email']) && function_exists('send_logged_email')) {
        send_logged_email(
            $pdo,
            (string) $actor['email'],
            (string) $actor['actor_name'],
            "Discount Entry Submitted ({$purchaseRef}) - Aapla Sarthi",
            "Hello {$actor['actor_name']},\n\nYour {$entryMode} discount entry ({$txRef}) for purchase {$purchaseRef} has been recorded.\nBill Amount: INR {$billFmt}\nDiscount Amount: INR {$discFmt}\nPayable Amount: INR {$payFmt}\n\nIt will be verified after both Member and Service Provider entries are matched.\n\nRegards,\nAapla Sarthi",
            'discount_submitted',
            $userId
        );
    }

    // Notify counterparty user + email when available.
    if ($counterMode === 'ASP' && $counterpartyAspId) {
        $cs = $pdo->prepare('SELECT sp.user_id, COALESCE(u.email, sp.email) AS email, sp.business_name AS name FROM service_providers sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.id = ? LIMIT 1');
        $cs->execute([$counterpartyAspId]);
        $cRow = $cs->fetch();
    } elseif ($counterMode === 'member' && $counterpartyMemberId) {
        $cs = $pdo->prepare('SELECT m.user_id, COALESCE(u.email, m.email) AS email, m.full_name AS name FROM members m LEFT JOIN users u ON u.id = m.user_id WHERE m.id = ? LIMIT 1');
        $cs->execute([$counterpartyMemberId]);
        $cRow = $cs->fetch();
    } else {
        $cRow = null;
    }

    if ($cRow) {
        $cUid = !empty($cRow['user_id']) ? (int) $cRow['user_id'] : null;
        $cMsg = $bothSubmitted
            ? "Both entries are now submitted for discount purchase {$purchaseRef}. It is queued for Admin verification."
            : "{$actor['actor_name']} submitted a discount claim for purchase {$purchaseRef} (Bill ₹{$billFmt}, Discount ₹{$discFmt}). Please log in to submit your confirmation entry.";
        if ($cUid && function_exists('notifications_safe_notify')) {
            notifications_safe_notify($pdo, $cUid, $bothSubmitted ? 'Discount Ready for Verification' : 'Discount Confirmation Requested', $cMsg, 'discount', $purchaseRef, false);
        }
        if (!empty($cRow['email']) && function_exists('send_logged_email')) {
            send_logged_email(
                $pdo,
                (string) $cRow['email'],
                (string) ($cRow['name'] ?? ''),
                ($bothSubmitted ? 'Discount Ready for Verification' : 'Discount Confirmation Needed') . " ({$purchaseRef}) - Aapla Sarthi",
                "Hello " . ($cRow['name'] ?: 'Partner') . ",\n\n{$cMsg}\n\nReference: {$purchaseRef}\n\nRegards,\nAapla Sarthi",
                $bothSubmitted ? 'discount_ready_verification' : 'discount_confirmation_requested',
                $cUid
            );
        }
    }

    if (function_exists('notifications_safe_notify_admins')) {
        notifications_safe_notify_admins(
            $pdo,
            $bothSubmitted ? 'Discount Ready for Verification' : 'New Discount Entry Submitted',
            "{$actor['actor_name']} ({$entryMode}) submitted {$txRef} under purchase {$purchaseRef} (Bill ₹{$billFmt}, Discount ₹{$discFmt}).",
            'discount',
            $purchaseRef
        );
    }

    return [
        'purchase_id' => $purchaseId,
        'purchase_reference' => $purchaseRef,
        'transaction_id' => $txId,
        'reference_id' => $txRef,
        'both_submitted' => $bothSubmitted,
    ];
}

/**
 * Loads discount purchase history strictly owned by the given Member or ASP.
 */
function discounts_fetch_history(PDO $pdo, array $actor): array
{
    if (empty($actor['actor_id'])) {
        return [];
    }
    $col = $actor['entry_mode'] === 'member' ? 'dp.member_id' : 'dp.asp_id';
    $stmt = $pdo->prepare(
        "SELECT dp.purchase_id, dp.purchase_reference, dp.member_id, dp.asp_id, dp.created_at,
                m.member_code, m.full_name AS member_name,
                sp.asp_code, sp.business_name AS asp_name,
                me.id AS me_id, me.reference_id AS me_ref, me.bill_amount AS me_bill, me.discount_amount AS me_disc,
                me.payable_amount AS me_pay, me.discount_percent AS me_pct, me.invoice_number AS me_inv, me.status AS me_status, me.created_at AS me_at,
                ae.id AS ae_id, ae.reference_id AS ae_ref, ae.bill_amount AS ae_bill, ae.discount_amount AS ae_disc,
                ae.payable_amount AS ae_pay, ae.discount_percent AS ae_pct, ae.invoice_number AS ae_inv, ae.status AS ae_status, ae.created_at AS ae_at
         FROM discount_purchases dp
         LEFT JOIN discount_transactions me ON me.purchase_id = dp.purchase_id AND me.entry_mode = 'member'
         LEFT JOIN discount_transactions ae ON ae.purchase_id = dp.purchase_id AND ae.entry_mode = 'ASP'
         LEFT JOIN members m ON m.id = dp.member_id
         LEFT JOIN service_providers sp ON sp.id = dp.asp_id
         WHERE {$col} = ?
         ORDER BY dp.purchase_id DESC
         LIMIT 100"
    );
    $stmt->execute([(int) $actor['actor_id']]);
    return $stmt->fetchAll();
}
