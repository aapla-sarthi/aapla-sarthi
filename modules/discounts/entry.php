<?php
/**
 * Discount Entry form (Team D, Member 1: Entry Interface)
 * This page only DISPLAYS the form. entry_process.php (Member 6) handles the submission.
 */

$basePath  = '../../';
$pageTitle = 'Discount Entry';
$activeNav = 'discounts';

// Team G's shared security and login. Must come BEFORE any HTML output.
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';
start_secure_session();

// Only logged-in members and ASPs may use this form (Team G's require_role).
// TEMP (remove before the PR): until member/ASP test accounts exist, open the page
// with ?role=member or ?role=asp to preview it without logging in.
$previewRole = $_GET['role'] ?? '';
if (!is_logged_in() && in_array($previewRole, ['member', 'asp'], true)) {
    $userRole = $previewRole;
} else {
    require_role(['member', 'asp']);
    $userRole = (string) current_user_role();
}
$isMember = ($userRole === 'member');

require_once __DIR__ . '/../../includes/header.php';

// A fresh token every time the form is shown (blocks duplicate submissions).
$formToken = bin2hex(random_bytes(32));
$_SESSION['disc_form_token'] = $formToken;

// TODO: replace with Adarsh's function that returns the pending purchases
//       for the logged-in user. Each row: ['ref' => ..., 'other' => ..., 'date' => ...]
$pendingPurchases = [];
// TEMP test row (uncomment to test the dropdown, remove before the PR):
// $pendingPurchases = [['ref' => 'PUR-TEST-0001', 'other' => 'ASP-0001', 'date' => '2026-12-14']];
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
        <input type="hidden" name="form_token" value="<?php echo as_e($formToken); ?>">

        <fieldset class="disc-choice">
            <legend>Purchase</legend>
            <label>
                <input type="radio" name="purchase_mode" value="new" id="mode-new" checked>
                Create a new purchase
            </label>
            <label>
                <input type="radio" name="purchase_mode" value="existing" id="mode-existing">
                Select an existing pending purchase
            </label>
        </fieldset>

        <div class="disc-fields">

            <!-- NEW purchase: the other party's ID. Your own ID comes from your login. -->
            <div class="disc-field disc-only-new">
                <?php if ($isMember): ?>
                    <label for="asp_code">Authorised Service Provider Code</label>
                    <input type="text" id="asp_code" name="asp_code" autocomplete="off">
                    <span class="disc-error" data-for="asp_code"></span>
                <?php else: ?>
                    <label for="member_id">Member ID</label>
                    <input type="text" id="member_id" name="member_id" autocomplete="off">
                    <span class="disc-error" data-for="member_id"></span>
                <?php endif; ?>
                <small class="disc-hint">Your own ID is taken from your login.</small>
            </div>

            <!-- EXISTING purchase: pick from the pending list. Nothing is typed. -->
            <div class="disc-field disc-only-existing">
                <label for="purchase_reference">Pending purchase</label>
                <select id="purchase_reference" name="purchase_reference">
                    <option value="">-- Select a purchase --</option>
                    <?php foreach ($pendingPurchases as $p): ?>
                        <option value="<?php echo as_e($p['ref']); ?>">
                            <?php echo as_e($p['ref'] . ' | ' . $p['other'] . ' | ' . $p['date']); ?>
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