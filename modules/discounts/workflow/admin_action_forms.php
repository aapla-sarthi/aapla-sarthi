<?php
declare(strict_types=1);

function discount_admin_action_result(mixed $result): void
{
    $message = match ($result) {
        'SAVED' => 'Review saved.',
        'STALE' => 'The purchase changed. Review the current details before submitting again.',
        'BLOCKED' => 'The current purchase or submission is ineligible for that action.',
        'OUTCOME_UNKNOWN' => 'The save could not be confirmed. Check the latest review and audit before retrying.',
        default => null,
    };
    if ($message !== null) {
        ?><p class="notice" role="status"><?= h($message) ?></p><?php
    }
}

function discount_admin_action_fields(array $record, string $action, ?string $receipt = null): void
{
    ?>
    <input type="hidden" name="csrf_token" value="<?= h(generate_csrf_token()) ?>">
    <input type="hidden" name="reference" value="<?= h($record['ref']) ?>">
    <input type="hidden" name="revision" value="<?= h($record['review_revision']) ?>">
    <input type="hidden" name="action" value="<?= h($action) ?>">
    <?php if ($receipt !== null): ?>
        <input type="hidden" name="submission_reference" value="<?= h($receipt) ?>">
    <?php endif;
}

function discount_admin_action_forms(array $record, array $actions): void
{
    ?>
    <section class="filters" aria-label="Admin review actions">
        <?php if ($record['verification'] === 'eligible' && in_array('verify', $actions, true)): ?>
            <form method="post" action="admin_action.php">
                <?php discount_admin_action_fields($record, 'verify'); ?>
                <button type="submit">Verify matched purchase</button>
            </form>
        <?php endif; ?>
        <?php foreach (['member_entry'=>'Member','asp_entry'=>'ASP'] as $slot => $role): ?>
            <?php
                $entry = $record[$slot];
                $canReject = $entry !== null && $entry['status'] !== 'Rejected' && in_array('reject', $actions, true);
                $canCorrect = $entry !== null && in_array('correct', $actions, true);
                if (!$canReject && !$canCorrect) { continue; }
            ?>
            <details>
                <summary>Review <?= h($role) ?> submission</summary>
                <?php if ($canReject): ?>
                    <form method="post" action="admin_action.php">
                        <?php discount_admin_action_fields($record, 'reject', $entry['receipt']); ?>
                        <label>Reason <input name="reason" maxlength="4096"></label>
                        <button type="submit">Reject <?= h($role) ?> submission</button>
                    </form>
                <?php endif; ?>
                <?php if ($canCorrect): ?>
                    <form method="post" action="admin_action.php">
                        <?php discount_admin_action_fields($record, 'correct', $entry['receipt']); ?>
                        <label>Bill <input name="bill_amount" value="<?= h($entry['bill']) ?>" inputmode="decimal" required></label>
                        <label>Discount <input name="discount_amount" value="<?= h($entry['discount']) ?>" inputmode="decimal" required></label>
                        <label>Reason <input name="reason" maxlength="4096" required></label>
                        <button type="submit">Save <?= h($role) ?> correction</button>
                    </form>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>
    <?php
}
