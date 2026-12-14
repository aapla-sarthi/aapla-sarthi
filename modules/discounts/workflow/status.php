<?php
declare(strict_types=1);

/**
 * Tracks submission presence only. Labels are provisional until Team G's final schema is verified.
 */
function determine_submission_status(bool $memberSubmitted, bool $aspSubmitted): string
{
    if ($memberSubmitted && $aspSubmitted) {
        return 'both_submitted';
    }

    if ($memberSubmitted) {
        return 'asp_pending';
    }

    if ($aspSubmitted) {
        return 'member_pending';
    }

    return 'neither_submitted';
}

/** Return Team G's proposed recipient_type for a single outstanding submission. */
function missing_submission(bool $memberSubmitted, bool $aspSubmitted): ?string
{
    return match (determine_submission_status($memberSubmitted, $aspSubmitted)) {
        'asp_pending' => 'ASP',
        'member_pending' => 'member',
        default => null,
    };
}

/** Only an append by the missing role can advance progress. No Admin transitions here. */
function can_record_submission(string $progress, string $entryMode, string $newStatus): bool
{
    if ($newStatus !== 'pending') {
        return false;
    }

    return match ($entryMode) {
        'member' => in_array($progress, ['neither_submitted', 'member_pending'], true),
        'ASP' => in_array($progress, ['neither_submitted', 'asp_pending'], true),
        default => false,
    };
}
