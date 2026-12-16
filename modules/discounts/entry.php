<?php
/**
 * Discount Entry form (Team D, Member 1: Entry Interface)
 * This page only DISPLAYS the form. entry_process.php (Member 6) handles the submission.
 *
 * Field names follow Adarsh's central workflow:
 *   action (initiate | join), asp_code (Member user) or member_code (ASP user),
 *   purchase_reference, invoice_number, bill_amount, discount_amount,
 *   csrf_token, form_token
 * The user's own ID and role are NOT posted: they come from the login and the database.
 */

$basePath  = '../../';
$pageTitle = 'Discount Entry';
$activeNav = 'discounts';

// Team G's shared security and login. Must come BEFORE any HTML output.
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';
start_secure_session();

// Only logged-in members and ASPs may use this form (Team G's require_role).
// TEMP (remove before the PR): until member/ASP test accounts and login pages exist,
// open the page with ?role=member or ?role=asp to preview it without logging in.
$previewRole = $_GET['role'] ?? '';
if (!is_logged_in() && in_array($previewRole, ['member', 'asp'], true)) {
    $userRole = $previewRole;
} else {
    require_role(['member', 'asp']);
    $userRole = (string) current_user_role();
}
$isMember = ($userRole === 'member');

require_once __DIR__ . '/../../includes/header.php';

// TODO: Adarsh is moving to separately tracked form tokens (ownership + expiry).
//       Replace this with his token-issuing function when it is ready.
$formToken = bin2hex(random_bytes(32));
$_SESSION['disc_form_token'] = $formToken;

// Pending purchases of the logged-in user (their own submission still pending).
// TODO: connect Adarsh's list_pending_discount_purchases() once Member 3 has built it
//       (confirm the exact argument with Adarsh). Each row has these keys:
//       purchase_reference, counterparty_name, counterparty_code, created_at, submission_status
$pendingPurchases = [];
// TEMP test row (uncomment to test the dropdown, remove before the PR):
// $pendingPurchases = [[
//     'purchase_reference' => 'PUR-TEST-0001', 'counterparty_name' => 'Test ASP',
//     'counterparty_code' => 'ASP-0001', 'created_at' => '2026-12-15', 'submission_status' => 'pending',
// ]];
?>
<link rel="stylesheet" href="assets/discount.css">

<section class="disc-page">
    <h1>Discount Entry</h1>
    <p class="disc-role">
        You are entering as:
        <strong><?php echo $isMember ? 'Member' : 'Authorised Service Provider'; ?></strong>
    </p>

    <form id="discount-form" class="disc-form" method="POST" action="entry_process.php" novalidate>
        <?php echo csrf_input(); ?>
        <input type="hidden" name="form_token" value="<?php echo e($formToken); ?>">

        <fieldset class="disc-choice">
            <legend>Purchase</legend>
            <label>
                <input type="radio" name="action" value="initiate" id="mode-new" checked>
                Create a new purchase
            </label>
            <label>
                <input type="radio" name="action" value="join" id="mode-existing">
                Select an existing pending purchase
            </label>
        </fieldset>

        <div class="disc-fields">

            <!-- NEW purchase: the other party's code. Your own ID comes from your login. -->
            <div class="disc-field disc-only-new">
                <?php if ($isMember): ?>
                    <label for="asp_code">Authorised Service Provider Code</label>
                    <input type="text" id="asp_code" name="asp_code" autocomplete="off">
                    <span class="disc-error" data-for="asp_code"></span>
                <?php else: ?>
                    <label for="member_code">Member Code</label>
                    <input type="text" id="member_code" name="member_code" autocomplete="off">
                    <span class="disc-error" data-for="member_code"></span>
                <?php endif; ?>
                <small class="disc-hint">Your own ID is taken from your login.</small>
            </div>

            <!-- EXISTING purchase: pick from the pending list. Nothing is typed. -->
            <div class="disc-field disc-only-existing">
                <label for="purchase_reference">Pending purchase</label>
                <select id="purchase_reference" name="purchase_reference">
                    <option value="">-- Select a purchase --</option>
                    <?php foreach ($pendingPurchases as $p): ?>
                        <option value="<?php echo e($p['purchase_reference']); ?>">
                            <?php echo e(
                                $p['purchase_reference'] . ' | '
                                . $p['counterparty_name'] . ' (' . $p['counterparty_code'] . ') | '
                                . $p['created_at']
                            ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (empty($pendingPurchases)): ?>
                    <small class="disc-hint">There are no pending purchases for you right now.</small>
                <?php endif; ?>
                <span class="disc-error" data-for="purchase_reference"></span>
            </div>

            <div class="disc-field">
                <label for="invoice_number">Invoice Number (optional)</label>
                <input type="text" id="invoice_number" name="invoice_number" autocomplete="off">
                <span class="disc-error" data-for="invoice_number"></span>
            </div>

            <div class="disc-field">
                <label for="bill_amount">Total Bill Amount (&#8377;)</label>
                <input type="text" id="bill_amount" name="bill_amount" inputmode="decimal" autocomplete="off">
                <span class="disc-error" data-for="bill_amount"></span>
            </div>

            <div class="disc-field">
                <label for="discount_amount">Discount Amount (&#8377;)</label>
                <input type="text" id="discount_amount" name="discount_amount" inputmode="decimal" autocomplete="off">
                <span class="disc-error" data-for="discount_amount"></span>
            </div>

            <div class="disc-calc">
                <div>Discount Percentage: <strong id="out-percent">&mdash;</strong></div>
                <div>Total Payable Amount: <strong id="out-payable">&mdash;</strong></div>
            </div>
        </div>

        <button type="submit" class="disc-submit">Submit Discount</button>
    </form>
</section>

<script src="assets/discount.js"></script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
