<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/matching.php';

/** History follows Team G login eligibility. Submissions (including replay) follow Member 2's active check. */
function discount_profile_sql(string $role, bool $submission): string
{
    $profile = match ($role) {
        'member' => 'members',
        'asp' => 'service_providers',
        default => throw new InvalidArgumentException('Unsupported discount role.'),
    };
    $status = $role === 'asp'
        ? "p.approval_status = 'approved' AND p.activation_status = 'active'"
        : ($submission ? "p.status = 'active'" : "p.status IN ('approved','active')");
    return "SELECT p.id FROM $profile p
            JOIN users u ON u.id = p.user_id
            JOIN user_roles ur ON ur.user_id = u.id
            JOIN roles r ON r.id = ur.role_id
            WHERE u.id = CAST(:account AS UNSIGNED) AND u.status = 'active'
              AND r.name = :role AND r.is_active = 1 AND $status";
}

/** Always read the shared session and current RBAC/profile rows, even when recovering a receipt. */
function resolve_discount_participant(PDO $pdo): ?DiscountParticipant
{
    $id = \current_user_id();
    $role = \current_user_role();
    if ($id === null || !in_array($role, ['member', 'asp'], true)) {
        return null;
    }
    $account = discount_id($id);
    $stmt = $pdo->prepare(discount_profile_sql($role, true));
    if (!$stmt || !$stmt->execute(['account' => $account, 'role' => $role])) {
        throw new RuntimeException('Participant validation unavailable.');
    }
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return count($ids) === 1 ? new DiscountParticipant($account, $role, discount_id($ids[0])) : null;
}

/** Read-only Admin pages also recheck the active role, independent of stale session flags. */
function discount_admin_authorised(PDO $pdo, bool $lock = false): bool
{
    if (!\has_role('admin') || ($account = \current_user_id()) === null) {
        return false;
    }
    if ($lock && !$pdo->inTransaction()) {
        throw new RuntimeException('Admin role locking needs a transaction.');
    }
    $stmt = $pdo->prepare("SELECT u.id FROM users u
        JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id
        WHERE u.id=CAST(:account AS UNSIGNED) AND u.status='active' AND r.name='admin' AND r.is_active=1"
        . ($lock ? ' LOCK IN SHARE MODE' : ''));
    if (!$stmt || !$stmt->execute(['account' => discount_id($account)])) {
        throw new RuntimeException('Admin validation unavailable.');
    }
    return $stmt->fetchColumn() !== false;
}
