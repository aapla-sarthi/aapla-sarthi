<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
try {
    require_once __DIR__ . '/../../config/auth.php';
    ini_set('display_errors', '0');
    header('Referrer-Policy: no-referrer');
    require_once __DIR__ . '/workflow/entry_controller.php';
    require_role(['member', 'asp']);
    $id = $_GET['result'] ?? null;
    $actor = D\resolve_discount_participant(get_db_connection());
    if (!$actor || !is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        throw new D\SubmissionRejected('FORBIDDEN');
    }
    $notice = D\DiscountFormTokens::current()->result($actor, $id, time());
    if ($notice === null) {
        http_response_code(404);
    }
} catch (D\SubmissionRejected) {
    http_response_code(403);
    exit('Receipt unavailable for this account.');
} catch (Throwable) {
    http_response_code(503);
    exit('Receipt unavailable. Check your history before retrying.');
}
$success = $notice['success'] ?? false;
$title = $success ? 'Submission receipt' : 'Discount entry';
$showSelection = is_file(__DIR__ . '/entry.php')
    && !in_array($notice['code'] ?? '', ['UNAVAILABLE', 'RETRY_CONFLICT', 'DUPLICATE_SUBMISSION'], true);
$pageTitle = $title . ' | Aapla Sarthi';
$basePath = '../../';
require __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/discount.css">
<section class="disc-page disc-result-page" aria-labelledby="discount-result-heading">
    <div class="disc-form disc-result-card">
        <h1 id="discount-result-heading"><?= e($title) ?></h1>
        <p class="disc-result-message" role="status"><?= e($notice['message'] ?? 'This message has expired. Check your transaction history.') ?></p>
        <?php if ($success): ?>
            <dl class="disc-result-references">
                <div class="disc-result-reference disc-result-reference-shared">
                    <dt>Shared purchase reference</dt>
                    <dd><?= e($notice['purchase_reference']) ?></dd>
                </div>
                <div class="disc-result-reference">
                    <dt>Your submission receipt</dt>
                    <dd><?= e($notice['reference_id']) ?></dd>
                </div>
            </dl>
            <p class="disc-result-help">Use the shared purchase reference to link both entries to this purchase. Keep the submission receipt for your records.</p>
        <?php elseif ($notice['can_retry'] ?? false): ?>
            <form action="entry_process.php" method="post">
                <?= csrf_input() ?>
                <input type="hidden" name="resume" value="<?= e($id) ?>">
                <button type="submit" class="btn btn-primary">Retry the original submission</button>
            </form>
        <?php endif; ?>
        <div class="disc-result-actions">
            <a class="btn <?= ($notice['can_retry'] ?? false) ? 'btn-outline' : 'btn-primary' ?>" href="history/index.php">View transaction history</a>
            <?php if ($showSelection): ?>
                <a class="btn btn-outline" href="entry.php">Return to purchase selection</a>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
