<?php
/**
 * Discount entry interface by Team D, Member 1.
 * Team D's shared controller handles form grants, validation and submission.
 */
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

$basePath = '../../';
$pageTitle = 'Discount Entry';
$activeNav = 'discounts';

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Open the discount entry page to start.');
}

$model = null;
$error = null;
try {
    require_once __DIR__ . '/../../config/auth.php';
    ini_set('display_errors', '0');
    header('Referrer-Policy: no-referrer');
    require_role(['member', 'asp']);
    require_once __DIR__ . '/workflow/entry_controller.php';

    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>999999]]);
    if ($page === false) {
        http_response_code(400);
        $error = 'Choose a valid page number.';
    } else {
        $model = D\discount_entry_form(get_db_connection(), D\DiscountFormTokens::current(), ($page - 1) * 25);
    }
} catch (D\SubmissionRejected) {
    http_response_code(403);
    $error = 'Discount entry is unavailable for this account.';
} catch (Throwable) {
    http_response_code(503);
    $error = 'Purchase selection is temporarily unavailable. Please try again later.';
}

if (isset($_GET['lang']) && !is_string($_GET['lang'])) unset($_GET['lang']);
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/discount.css">

<main class="disc-page">
    <h1>Discount Entry</h1>
    <?php if ($model === null): ?>
        <p role="alert"><?= e($error) ?></p>
        <p><a href="entry.php">Return to discount entry</a></p>
    <?php else: ?>
        <p class="disc-role">
            You are entering as
            <strong><?= $model['role'] === 'member' ? 'Member' : 'Authorised Service Provider' ?></strong>.
        </p>
        <?php if (!$model['ready']): ?>
            <p role="status">Discount submissions are temporarily unavailable. You can still view your pending purchases.</p>
        <?php else: ?>
            <noscript><p>Enable JavaScript to open a secure form and submit your entry.</p></noscript>
        <?php endif; ?>
        <p><a href="history/index.php">Check your transaction history</a></p>

        <form id="discount-form" class="disc-form" method="post" action="entry_process.php" novalidate
              data-ready="<?= $model['ready'] ? '1' : '0' ?>">
            <input type="hidden" name="csrf_token" value="<?= e($model['csrf_token']) ?>">
            <input type="hidden" name="form_token" value="" autocomplete="off">

            <fieldset class="disc-choice">
                <legend>Purchase</legend>
                <label>
                    <input type="radio" name="action" value="initiate" id="mode-new">
                    Start a separate new purchase
                </label>
                <label>
                    <input type="radio" name="action" value="join" id="mode-existing">
                    Select an existing pending purchase
                </label>
                <label>
                    <input type="radio" name="action" value="clarify" id="mode-clarify">
                    I’m unsure which purchase to use
                </label>
                <span class="disc-error" data-for="action" aria-live="polite"></span>
            </fieldset>

            <div id="pending-purchases" class="disc-field">
                <label for="purchase_reference">Pending purchase</label>
                <select id="purchase_reference" name="purchase_reference" disabled>
                    <option value="">Choose a reference</option>
                    <?php foreach ($model['pending'] as $purchase): ?>
                        <option value="<?= e($purchase['purchase_reference']) ?>">
                            <?= e($purchase['purchase_reference'] . ' · ' . date('d M Y, H:i', $purchase['created_at'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$model['pending']): ?>
                    <small class="disc-hint">No pending purchases on this page.</small>
                <?php endif; ?>
                <span class="disc-error" data-for="purchase_reference" aria-live="polite"></span>
                <?php if ($page > 1 || $model['has_more']): ?>
                    <nav class="disc-pages" aria-label="Pending purchases">
                        <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
                        <?php if ($model['has_more']): ?><a href="?page=<?= $page + 1 ?>">Next</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>

            <fieldset id="discount-details" class="disc-fields" disabled hidden>
                <legend>Transaction details</legend>
                <div class="disc-field">
                    <label for="member_code">Member Code</label>
                    <input type="text" id="member_code" name="member_code" autocomplete="off" required>
                    <span class="disc-error" data-for="member_code" aria-live="polite"></span>
                </div>
                <div class="disc-field">
                    <label for="asp_code">Authorised Service Provider Code</label>
                    <input type="text" id="asp_code" name="asp_code" autocomplete="off" required>
                    <span class="disc-error" data-for="asp_code" aria-live="polite"></span>
                </div>
                <div class="disc-field">
                    <label for="card_number">H or G card number</label>
                    <input type="text" id="card_number" name="card_number" autocomplete="off" required>
                    <span class="disc-error" data-for="card_number" aria-live="polite"></span>
                </div>
                <div class="disc-field">
                    <label for="service_delivered">Service delivered</label>
                    <input type="text" id="service_delivered" name="service_delivered" autocomplete="off">
                </div>
                <div class="disc-field">
                    <label for="invoice_number">Invoice number (optional)</label>
                    <input type="text" id="invoice_number" name="invoice_number" autocomplete="off">
                </div>
                <div class="disc-field">
                    <label for="bill_amount">Total bill amount (&#8377;)</label>
                    <input type="text" id="bill_amount" name="bill_amount" inputmode="decimal" autocomplete="off" required>
                    <span class="disc-error" data-for="bill_amount" aria-live="polite"></span>
                </div>
                <div class="disc-field">
                    <label for="discount_amount">Discount amount (&#8377;)</label>
                    <input type="text" id="discount_amount" name="discount_amount" inputmode="decimal" autocomplete="off" required>
                    <span class="disc-error" data-for="discount_amount" aria-live="polite"></span>
                </div>
                <div class="disc-calc">
                    <div>Discount percentage: <strong id="out-percent">&mdash;</strong></div>
                    <div>Total payable amount: <strong id="out-payable">&mdash;</strong></div>
                </div>
            </fieldset>

            <button type="submit" class="disc-submit" disabled>Continue</button>
            <p id="grant-status" role="status" aria-live="polite"></p>
        </form>
    <?php endif; ?>
</main>

<script src="assets/discount.js" defer></script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
