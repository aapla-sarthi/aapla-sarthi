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
$pageTitle = 'Discount entry | Aapla Sarthi';
$basePath = '../../';
require __DIR__ . '/../../includes/header.php';
?>
<main class="container" style="max-width:44rem;margin:3rem auto;padding:1.5rem;overflow-wrap:anywhere">
    <h1>Discount entry</h1>
    <p role="status"><?= e($notice['message'] ?? 'This message has expired. Check your transaction history.') ?></p>
    <?php if ($notice['success'] ?? false): ?>
        <dl>
            <dt>Shared purchase reference</dt><dd><strong><?= e($notice['purchase_reference']) ?></strong></dd>
            <dt>Your submission receipt</dt><dd><?= e($notice['reference_id']) ?></dd>
        </dl>
        <p>Use the shared purchase reference to identify this purchase. Keep your receipt for your records.</p>
    <?php elseif ($notice['can_retry'] ?? false): ?>
        <form action="entry_process.php" method="post">
            <?= csrf_input() ?>
            <input type="hidden" name="resume" value="<?= e($id) ?>">
            <button type="submit">Retry the original submission</button>
        </form>
    <?php endif; ?>
    <p><a href="history/index.php">Check your transaction history</a></p>
    <?php if (is_file(__DIR__ . '/entry.php') && !in_array($notice['code'] ?? '', ['UNAVAILABLE','RETRY_CONFLICT','DUPLICATE_SUBMISSION'], true)): ?>
        <a href="entry.php">Return to purchase selection</a>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
