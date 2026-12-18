<?php
/**
 * Team E (Distributor Module) Database Repository & Domain Services.
 *
 * Uses PDO prepared statements exclusively and scopes all distributor reads/exports
 * strictly to the authenticated distributor ID (IDOR / BOLA protection).
 */
declare(strict_types=1);

/**
 * Normalize distributor status cleanly across both schema designs.
 */
function dist_effective_status(array $row): string
{
    if (isset($row['status']) && $row['status'] !== '') {
        return strtolower((string) $row['status']);
    }
    $approval   = strtolower((string) ($row['approval_status'] ?? 'pending'));
    $activation = strtolower((string) ($row['activation_status'] ?? 'inactive'));
    if ($activation === 'blocked') {
        return 'suspended';
    }
    if ($approval === 'approved' && $activation === 'active') {
        return 'approved';
    }
    if ($approval === 'approved' && $activation === 'inactive') {
        return 'approved';
    }
    return $approval;
}

function dist_normalize_row(array $row, array $map): array
{
    $row['full_name']      = (string) ($row[$map['name_col']] ?? $row['full_name'] ?? $row['name'] ?? '');
    $row['contact_number'] = (string) ($row[$map['phone_col']] ?? $row['contact_number'] ?? $row['mobile'] ?? '');
    $row['admin_note']     = $map['note_col'] ? (string) ($row[$map['note_col']] ?? '') : '';
    $row['status']         = dist_effective_status($row);
    return $row;
}
