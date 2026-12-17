<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;

require_once __DIR__ . '/status.php';

/** Preserve unsigned BIGINT IDs exactly, including values larger than PHP_INT_MAX. */
function discount_id(mixed $value): string
{
    if (!is_int($value) && !is_string($value)) {
        throw new InvalidArgumentException('Expected an integer identifier.');
    }
    $id = (string) $value;
    if (preg_match('/\A[1-9][0-9]{0,19}\z/', $id) !== 1
        || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
        throw new InvalidArgumentException('Invalid identifier.');
    }
    return $id;
}

/** Canonical non-negative DECIMAL(12,2). No binary floats or rounding. */
function discount_decimal(mixed $value): string
{
    if ((!is_string($value) && !is_int($value))
        || preg_match('/\A([0-9]+)(?:\.([0-9]{1,2})0*)?\z/', (string) $value, $parts) !== 1) {
        throw new InvalidArgumentException('Invalid decimal amount.');
    }
    $whole = ltrim($parts[1], '0');
    if (strlen($whole) > 10) {
        throw new InvalidArgumentException('Amount exceeds decimal capacity.');
    }
    return ($whole === '' ? '0' : $whole) . '.' . str_pad($parts[2] ?? '', 2, '0');
}

/** Enforce the schema's input bounds without calculating the discount or payable. */
function discount_bill_fields(array $entry): array
{
    $bill = discount_decimal($entry['bill_amount'] ?? null);
    $discount = discount_decimal($entry['discount_amount'] ?? null);
    // Pad to ten digits, a decimal point and two fractional digits for exact lexical comparison.
    if ($bill === '0.00' || strcmp(str_pad($discount, 13, '0', STR_PAD_LEFT), str_pad($bill, 13, '0', STR_PAD_LEFT)) > 0) {
        throw new InvalidArgumentException('Amounts outside the schema bounds.');
    }
    return ['bill_amount' => $bill, 'discount_amount' => $discount];
}

/**
 * Exact transport contract for Member 2 output and Member 3's post-trigger read.
 * Both adapters must supply canonical decimal strings. Calculations belong to them.
 * @return array{bill_amount:string,discount_amount:string,payable_amount:string,discount_percent:string}
 */
function discount_canonical_amounts(array $row): array
{
    $amounts = discount_bill_fields($row);
    foreach (['payable_amount', 'discount_percent'] as $field) {
        $amounts[$field] = discount_decimal($row[$field] ?? null);
    }
    foreach ($amounts as $field => $value) {
        if ($value !== $row[$field]) {
            throw new InvalidArgumentException('Noncanonical financial response.');
        }
    }
    if (strlen($amounts['discount_percent']) > 8) {
        throw new InvalidArgumentException('Percentage exceeds decimal capacity.');
    }
    return $amounts;
}

/** Constructed by a trusted adapter from Team G's session and an authorised profile lookup. */
final readonly class DiscountParticipant
{
    public string $userId;
    public string $profileId;
    public string $entryMode;

    public function __construct(int|string $userId, string $role, int|string $profileId)
    {
        $this->userId = discount_id($userId);
        $this->profileId = discount_id($profileId);
        $this->entryMode = match ($role) {
            'member' => 'member',
            'asp' => 'ASP',
            default => throw new InvalidArgumentException('Unsupported submission role.'),
        };
    }

    public function owns(array $parties): bool
    {
        $field = $this->entryMode === 'member' ? 'member_id' : 'asp_id';
        return $this->profileId === discount_id($parties[$field] ?? null);
    }
}

/** A reference locates a candidate only. Both trusted participant IDs must agree. */
function discount_association(
    DiscountParticipant $actor,
    array $validated,
    ?array $purchase,
    string $reference,
): string {
    if ($purchase === null || $reference === '' || ($purchase['purchase_reference'] ?? null) !== $reference) {
        return 'unresolved';
    }
    try {
        discount_id($purchase['purchase_id'] ?? null);
        if (!$actor->owns($purchase) || !$actor->owns($validated)) {
            return 'forbidden';
        }
        foreach (['member_id', 'asp_id'] as $key) {
            if (discount_id($purchase[$key] ?? null) !== discount_id($validated[$key] ?? null)) {
                return 'unresolved';
            }
        }
    } catch (InvalidArgumentException) {
        return 'unresolved';
    }
    return match ($purchase['reconciliation_required'] ?? null) {
        false => 'associated',
        true => 'reconciliation_required',
        default => 'unresolved',
    };
}

/** Check the purchase FK and the single participant column allowed for this side. */
function discount_entry_belongs(array $purchase, array $entry, string $mode): bool
{
    if (!in_array($mode, ['member', 'ASP'], true) || ($entry['entry_mode'] ?? null) !== $mode) {
        return false;
    }
    $key = $mode === 'member' ? 'member_id' : 'asp_id';
    $other = $mode === 'member' ? 'asp_id' : 'member_id';
    try {
        return discount_id($purchase['purchase_id'] ?? null) === discount_id($entry['purchase_id'] ?? null)
            && discount_id($purchase[$key] ?? null) === discount_id($entry[$key] ?? null)
            && array_key_exists($other, $entry) && $entry[$other] === null;
    } catch (InvalidArgumentException) {
        return false;
    }
}

/** Compare only independently entered bill and discount. Derived figures are checked on write. */
function assess_discount_match(array $purchase, ?array $member, ?array $asp): string
{
    if ($member === null || $asp === null || ($purchase['reconciliation_required'] ?? null) !== false
        || !discount_entry_belongs($purchase, $member, 'member')
        || !discount_entry_belongs($purchase, $asp, 'ASP')) {
        return 'unresolved';
    }

    try {
        $left = discount_bill_fields($member);
        $right = discount_bill_fields($asp);
    } catch (InvalidArgumentException) {
        return 'unresolved';
    }
    return $left === $right ? 'matched' : 'mismatch';
}

/** Compare all four stored financial values for a linked, canonical pair. */
function discount_stored_amounts_comparison(array $purchase, ?array $member, ?array $asp): string
{
    if ($member === null || $asp === null || !discount_entry_belongs($purchase, $member, 'member')
        || !discount_entry_belongs($purchase, $asp, 'ASP')) {
        return 'unresolved';
    }
    try {
        return discount_canonical_amounts($member) === discount_canonical_amounts($asp) ? 'matched' : 'mismatch';
    } catch (InvalidArgumentException) {
        return 'unresolved';
    }
}

/**
 * Reporting projection for the fixed, role-scoped Member and ASP joins in History.
 * The schema permits one linked row per role and purchase. The caller supplies each alias in SQL.
 */
function discount_stored_amounts_match_sql(): string
{
    return 'm.id IS NOT NULL AND a.id IS NOT NULL AND m.bill_amount=a.bill_amount AND m.discount_amount=a.discount_amount'
        . ' AND m.payable_amount=a.payable_amount AND m.discount_percent=a.discount_percent';
}
