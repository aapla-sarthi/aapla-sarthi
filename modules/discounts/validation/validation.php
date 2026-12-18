<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Validation;

use PDO;
use InvalidArgumentException;

/** Parse DECIMAL(12,2) rupee amounts into integer paise; never trust client floats. */
function parseMoney(mixed $value): int
{
    if (!is_string($value) && !is_int($value)) {
        throw new InvalidArgumentException('Enter a valid amount with at most two decimal places.');
    }
    $value = trim((string) $value);
    if (!preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', $value, $parts)) {
        throw new InvalidArgumentException('Enter a non-negative amount with at most ten whole digits and two decimal places.');
    }
    return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
}

function decimal(int $minor): string
{
    return intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
}

function calculateDiscount(mixed $bill, mixed $discount): array
{
    $b = parseMoney($bill);
    $d = parseMoney($discount);
    if ($b <= 0 || $d > $b) {
        throw new InvalidArgumentException('Bill must be positive and discount cannot exceed the bill.');
    }
    // Integer half-up rounding to two percentage decimal places, like SQL ROUND.
    $percent = intdiv($d * 10000 + intdiv($b, 2), $b);
    return ['bill_amount' => decimal($b), 'discount_amount' => decimal($d),
        'discount_percent' => decimal($percent), 'payable_amount' => decimal($b - $d)];
}

/** Pure input checks. Proposed contract: codes are strings; actor identity comes from session, not POST. */
function validateInput(array $input): array
{
    $errors = [];
    $data = [];
    foreach (['member_code' => 40, 'asp_code' => 30] as $key => $max) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            $errors[$key] = 'Enter a valid code.';
        } else { $data[$key] = trim($value); }
    }
    // Provisional length; invoice is absent from the current schema.
    $invoice = $input['invoice_number'] ?? '';
    if (!is_string($invoice) || strlen(trim($invoice)) > 100 || preg_match('/[\x00-\x1F\x7F]/', $invoice)) {
        $errors['invoice_number'] = 'Enter a valid invoice number (maximum 100 bytes).';
    } else { $data['invoice_number'] = trim($invoice) === '' ? null : trim($invoice); }
    $amounts = [];
    foreach (['bill_amount', 'discount_amount'] as $key) {
        try { $amounts[$key] = parseMoney($input[$key] ?? null); }
        catch (InvalidArgumentException $e) { $errors[$key] = $e->getMessage(); }
    }
    if (isset($amounts['bill_amount']) && $amounts['bill_amount'] === 0) { $errors['bill_amount'] = 'Bill amount must be greater than zero.'; }
    if (isset($amounts['bill_amount'], $amounts['discount_amount']) && $amounts['discount_amount'] > $amounts['bill_amount']) { $errors['discount_amount'] = 'Discount cannot exceed bill amount.'; }
    if (!$errors) { $data += calculateDiscount($input['bill_amount'], $input['discount_amount']); }
    return ['ok' => !$errors, 'errors' => $errors, 'data' => $errors ? null : $data];
}

/** Read-only schema adapter. Conservative eligibility policy pending Team B/G approval. */
function verifyMember(PDO $pdo, string $code, bool $goldOnly = false): ?array
{
    // Accept either members.member_code or member_cards.card_number; reject ambiguous matches.
    $sql = "SELECT DISTINCT m.id, m.user_id FROM members m
        JOIN member_cards c ON c.member_id = m.id
        JOIN member_registrations r ON r.id = c.registration_id AND r.member_id = m.id AND r.card_type = c.card_type
        WHERE (m.member_code = :member_code OR c.card_number = :card_number)
        AND m.status = 'active' AND c.status = 'active' AND r.status = 'successful'
        AND c.payment_date IS NOT NULL AND c.activation_date <= CURRENT_TIMESTAMP
        AND (c.expiry_date IS NULL OR c.expiry_date >= CURRENT_DATE)";
    if ($goldOnly) { $sql .= " AND c.card_type = 'gold' AND :prefix_code NOT LIKE 'H%'"; }
    $stmt = $pdo->prepare($sql . ' LIMIT 2');
    $params = ['member_code' => $code, 'card_number' => $code];
    if ($goldOnly) { $params['prefix_code'] = $code; }
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

function verifyASP(PDO $pdo, string $code): ?array
{
    $stmt = $pdo->prepare("SELECT id, user_id FROM service_providers WHERE asp_code = :code AND approval_status = 'approved' AND activation_status = 'active'");
    $stmt->execute(['code' => $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function ownsSubmission(string $role, string $userId, array $member, array $asp): bool
{
    $owner = match ($role) { 'member' => $member['user_id'] ?? null, 'asp' => $asp['user_id'] ?? null, default => null };
    return $owner !== null && $userId !== '' && (string) $owner === $userId;
}

/** Call only from a CSRF-protected controller. Load shared auth.php before calling. */
function validateSubmission(PDO $pdo, array $input, bool $goldOnly = false): array
{
    $role = \current_user_role();
    $userId = \current_user_id();
    $denied = ['ok' => false, 'errors' => ['authorization' => 'You are not authorised to submit this entry.'], 'data' => null];
    if (!in_array($role, ['member', 'asp'], true) || $userId === null) { return $denied; }
    $stmt = $pdo->prepare("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE u.id = :id AND u.status = 'active' AND r.name = :role AND r.is_active = 1");
    $stmt->execute(['id' => $userId, 'role' => $role]);
    if ($stmt->fetchColumn() === false) { return $denied; }
    $result = validateInput($input);
    if (!$result['ok']) { return $result; }
    $data = $result['data'];
    $member = verifyMember($pdo, $data['member_code'], $goldOnly);
    $asp = verifyASP($pdo, $data['asp_code']);
    // Check ownership before disclosing counterparty eligibility.
    if (($role === 'member' && ($member === null || !ownsSubmission($role, (string) $userId, $member, []))) ||
        ($role === 'asp' && ($asp === null || !ownsSubmission($role, (string) $userId, [], $asp)))) { return $denied; }
    $errors = [];
    if ($member === null) { $errors['member_code'] = 'Member or eligible card not found.'; }
    if ($asp === null) { $errors['asp_code'] = 'Approved active service provider not found.'; }
    if ($errors) { return ['ok' => false, 'errors' => $errors, 'data' => null]; }
    $data += ['member_id' => $member['id'], 'asp_id' => $asp['id'], 'entered_by' => $userId,
        'entry_mode' => $role === 'asp' ? 'ASP' : 'member'];
    return ['ok' => true, 'errors' => [], 'data' => $data];
}
