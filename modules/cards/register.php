<?php
/**
 * Aapla Sarthi - Paid Discount Card Registration (Team B)
 *
 * Supports all 5 Aapla Suvidha paid plans via ?plan=<plan_key> while remaining
 * backwards-compatible with ?card=health and ?card=gold (or $selectedPlanKey /
 * $selectedCardType when included from index.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/plans.php';

$flashes           = cards_take_flashes();
$old               = cards_take_old_input();
$diagnosticSuccess = $_SESSION['cards_diagnostic_success'] ?? null;
unset($_SESSION['cards_diagnostic_success']);

$pdo = null;
try {
    $pdo = get_db_connection();
} catch (Throwable $e) {
    $pdo = null;
}

$plans = cards_get_plans($pdo);

$rawSelection = '';
if (isset($selectedPlanKey) && (string) $selectedPlanKey !== '') {
    $rawSelection = (string) $selectedPlanKey;
} elseif (!empty($old['plan_key'])) {
    $rawSelection = (string) $old['plan_key'];
} elseif (!empty($_GET['plan'])) {
    $rawSelection = (string) $_GET['plan'];
} elseif (isset($selectedCardType) && (string) $selectedCardType !== '') {
    $rawSelection = (string) $selectedCardType;
} elseif (!empty($old['card_type'])) {
    $rawSelection = (string) $old['card_type'];
} elseif (!empty($_GET['card'])) {
    $rawSelection = (string) $_GET['card'];
}

$isDiagnosticSelected = (strtolower(trim($rawSelection)) === 'diagnostic');
if ($isDiagnosticSelected) {
    $planParam   = 'diagnostic';
    $activePlan  = [
        'key'           => 'diagnostic',
        'name'          => '10% Discount Card In Home Diagnosis',
        'full_name'     => 'Aapla Suvidha 10% Discount Card In Home Diagnosis',
        'price'         => 0.00,
        'card_type'     => 'diagnostic',
        'series'        => 'Home Diagnosis (10% Discount)',
        'validity_days' => 180,
        'categories'    => ['10% Discount on Home Diagnosis Only'],
    ];
    $cardParam   = 'diagnostic';
    $activePrice = '0';
    $activeCats  = '10% Discount on Home Diagnosis Only';
} else {
    $planParam    = cards_resolve_plan_key($rawSelection, $pdo);
    $activePlan   = $plans[$planParam];
    $cardParam    = (string) $activePlan['card_type'];
    $activePrice  = number_format((float) $activePlan['price'], 0);
    $activeCats   = implode(', ', $activePlan['categories']);
}

$isLoggedInMember = is_logged_in() && current_user_role() === 'member';
$loggedInEmail    = '';
$loggedInMobile   = '';
$loggedInName     = '';

if ($isLoggedInMember && $pdo instanceof PDO) {
    try {
        $stmt = $pdo->prepare(
            'SELECT u.email, u.mobile, m.full_name
             FROM users u
             LEFT JOIN members m ON m.user_id = u.id
             WHERE u.id = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => (int) current_user_id()]);
        $row = $stmt->fetch();
        if ($row) {
            $loggedInEmail  = (string) ($row['email'] ?? '');
            $loggedInMobile = (string) ($row['mobile'] ?? '');
            $loggedInName   = (string) ($row['full_name'] ?? '');
        }
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Cards] Logged-in prefill skipped: ' . $e->getMessage());
    }
}

$districts = [
    'Ahmednagar', 'Akola', 'Amravati', 'Aurangabad [Chh. Sambhajinagar]', 'Beed',
    'Bhandara', 'Buldhana', 'Chandrapur', 'Dhule', 'Gadchiroli', 'Gondia', 'Hingoli',
    'Jalgaon', 'Jalna', 'Kolhapur', 'Latur', 'Mumbai City', 'Mumbai Suburban',
    'Nagpur', 'Nanded', 'Nandurbar', 'Nashik', 'Osmanabad [Dharashiv]', 'Palghar',
    'Parbhani', 'Pune', 'Raigad', 'Ratnagiri', 'Sangli', 'Satara', 'Sindhudurg',
    'Solapur', 'Thane', 'Wardha', 'Washim', 'Yavatmal',
];

$basePath  = '../../';
$pageTitle = (string) $activePlan['full_name'] . ' Registration';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-narrow">
        <div class="as-page-intro">
            <span class="as-badge as-badge-blue">Aapla Suvidha Digital Membership</span>
            <h1>Aapla Suvidha Membership Registration</h1>
            <p>One Membership, Unlimited Discount Opportunities &bull; 365-Day Validity &bull; Not an Insurance Card</p>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <?php
            $fType = (string) ($flash['type'] ?? 'info');
            $alertClass = match ($fType) {
                'error'   => 'as-alert-error',
                'success' => 'as-alert-success',
                'warning' => 'as-alert-warning',
                default   => 'as-alert-info',
            };
            $alertIcon = $fType === 'error' ? '!' : ($fType === 'success' ? '&#10003;' : 'i');
            ?>
            <div class="as-alert <?php echo $alertClass; ?>" role="alert">
                <span class="as-alert-icon" aria-hidden="true"><?php echo $alertIcon; ?></span>
                <div class="as-alert-body">
                    <strong><?php echo e($flash['message']); ?></strong>
                    <?php if (!empty($flash['errors'])): ?>
                        <ul>
                            <?php foreach ($flash['errors'] as $err): ?>
                                <li><?php echo e($err); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if (is_array($diagnosticSuccess) && !empty($diagnosticSuccess['card_number'])): ?>
            <div class="as-receipt-card" role="status">
                <div class="as-receipt-top">
                    <div>
                        <span class="as-badge as-badge-diagnostic">10% Discount Card In Home Diagnosis &bull; &#8377;0 Card Fee (No Payment Required)</span>
                        <h2 style="margin:6px 0 0;color:#065F46;font-size:1.3rem;">Registration Completed Successfully</h2>
                    </div>
                    <span class="as-survey-code"><?php echo e((string) $diagnosticSuccess['card_number']); ?></span>
                </div>
                <p style="margin:0 0 10px;font-size:14.5px;">
                    Applicant: <strong><?php echo e((string) ($diagnosticSuccess['full_name'] ?? '')); ?></strong>
                    <?php if (!empty($diagnosticSuccess['member_code'])): ?>
                        &middot; Member ID: <strong><?php echo e((string) $diagnosticSuccess['member_code']); ?></strong>
                    <?php endif; ?>
                </p>
                <p style="margin:0 0 14px;font-size:13.5px;">
                    <strong>Status:</strong> Pending Activation (30-Day Waiting Period) &bull;
                    <strong>Activates:</strong> <?php echo e((string) ($diagnosticSuccess['activation_date'] ?? '')); ?> &bull;
                    <strong>6-Month Validity Until:</strong> <?php echo e((string) ($diagnosticSuccess['expiry_date'] ?? '')); ?>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <a href="login.php" class="btn btn-primary">Member Login</a>
                    <a href="index.php" class="btn btn-outline">Back to Cards</a>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($isLoggedInMember): ?>
            <div class="as-alert as-alert-info" role="status">
                <span class="as-alert-icon" aria-hidden="true">i</span>
                <div class="as-alert-body">
                    <strong>Signed in as <?php echo e($loggedInName !== '' ? $loggedInName : 'Member'); ?>.</strong>
                    This card application will be linked directly to your existing member account.
                </div>
            </div>
        <?php endif; ?>

        <div class="as-panel as-panel-accent">
            <form method="post" action="process_registration.php" enctype="multipart/form-data" novalidate>
                <?php echo csrf_input(); ?>
                <input type="hidden" name="card_type" id="selectedCardTypeInput" value="<?php echo e($cardParam); ?>">

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">1</span> Choose Your Membership Plan <span class="as-req">*</span></h2>
                    <div class="as-tier-selector as-tier-selector--5" role="radiogroup" aria-label="Membership Plan">
                        <?php foreach ($plans as $pKey => $plan): ?>
                            <?php
                            $isSelected = ($planParam === $pKey);
                            $isGoldPlan = ($plan['card_type'] ?? 'health') === 'gold';
                            $pPrice     = number_format((float) $plan['price'], 0);
                            $pCats      = implode(', ', $plan['categories']);
                            $pSeries    = (string) $plan['series'] . ($isGoldPlan ? ' (Healthcare + General)' : ' (Healthcare)');
                            ?>
                            <label class="as-tier-option <?php echo $isGoldPlan ? 'is-gold' : ''; ?> <?php echo $isSelected ? 'is-selected' : ''; ?>"
                                   data-tier="<?php echo e($pKey); ?>"
                                   data-plan-key="<?php echo e($pKey); ?>"
                                   data-plan-name="<?php echo e((string) $plan['full_name']); ?>"
                                   data-plan-price="<?php echo e($pPrice); ?>"
                                   data-plan-series="<?php echo e($pSeries); ?>"
                                   data-plan-categories="<?php echo e($pCats); ?>"
                                   data-card-type="<?php echo e((string) $plan['card_type']); ?>">
                                <div class="as-tier-option-top">
                                    <span class="as-tier-option-name">
                                        <input type="radio" name="plan_key" value="<?php echo e($pKey); ?>" <?php echo $isSelected ? 'checked' : ''; ?>>
                                        <?php echo e((string) $plan['name']); ?>
                                    </span>
                                    <strong class="as-tier-option-price">&#8377;<?php echo e($pPrice); ?></strong>
                                </div>
                                <p class="as-tier-option-cats">
                                    <?php echo e($pCats); ?>
                                </p>
                            </label>
                        <?php endforeach; ?>

                        <div class="as-tier-group-heading">
                            <span class="as-badge as-badge-diagnostic">Category</span>
                            <h3>Basic Facility Health Card</h3>
                        </div>

                        <label class="as-tier-option is-diagnostic <?php echo $isDiagnosticSelected ? 'is-selected' : ''; ?>"
                               data-tier="diagnostic"
                               data-plan-key="diagnostic"
                               data-plan-name="Aapla Suvidha 10% Discount Card In Home Diagnosis"
                               data-plan-price="0"
                               data-plan-series="Home Diagnosis (10% Discount)"
                               data-plan-categories="10% Discount on Home Diagnosis Only"
                               data-card-type="diagnostic">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="plan_key" value="diagnostic" <?php echo $isDiagnosticSelected ? 'checked' : ''; ?>>
                                    10% Discount Card In Home Diagnosis
                                </span>
                                <strong class="as-tier-option-price">&#8377;0</strong>
                            </div>
                            <p class="as-tier-option-cats">
                                10% Discount on Home Diagnosis Only &bull; Card Fee: &#8377;0 (Free) &bull; 30-day wait &bull; 6 months validity
                            </p>
                        </label>
                    </div>

                    <div id="feeSummaryBox" class="as-fee-summary <?php echo $cardParam === 'gold' ? 'is-gold' : ($isDiagnosticSelected ? 'is-diagnostic' : ''); ?>" aria-live="polite">
                        <div class="as-fee-summary-main">
                            <div style="font-weight:800;font-size:15.5px;color:#13213F;" id="feePlanName">
                                <?php echo e((string) $activePlan['full_name']); ?>
                            </div>
                            <div id="diagnosticCategoryLine" class="as-fee-summary-cats <?php echo $isDiagnosticSelected ? '' : 'as-hidden'; ?>">
                                <strong>Category:</strong> Basic Facility Health Card
                            </div>
                            <div class="as-fee-summary-cats">
                                <strong id="feeBenefitLabel"><?php echo $isDiagnosticSelected ? 'Benefit:' : 'Eligible Categories:'; ?></strong>
                                <span id="feeCategories"><?php echo e($isDiagnosticSelected ? '10% Discount on Home Diagnosis Only' : $activeCats); ?></span>
                            </div>
                            <div class="as-fee-summary-meta">
                                <span>Series: <strong id="feeSeries"><?php echo e($isDiagnosticSelected ? (string) $activePlan['series'] : ((string) $activePlan['series'] . ($cardParam === 'gold' ? ' (Healthcare + General)' : ' (Healthcare)'))); ?></strong></span>
                                <span>Waiting Period: <strong id="feeWaitRule"><?php echo $isDiagnosticSelected ? '30 Days' : '30 days after payment'; ?></strong></span>
                                <span>Validity: <strong id="feeValidityRule"><?php echo $isDiagnosticSelected ? '6 Months' : '365 Days (Unlimited Usage)'; ?></strong></span>
                            </div>
                            <div id="diagnosticDatesSummary" class="as-diagnostic-note <?php echo $isDiagnosticSelected ? '' : 'as-hidden'; ?>" style="margin-top:10px;margin-bottom:0;">
                                <strong>Card Registration:</strong> 1 Dec 2026 &bull; <strong>Card Validity From:</strong> 1 Jan 2027 To 30 Jun 2027
                            </div>
                        </div>
                        <div class="as-fee-summary-right">
                            <div id="feeTotalLabel" style="font-size:11.5px;font-weight:700;text-transform:uppercase;color:#5A6478;"><?php echo $isDiagnosticSelected ? 'Card Registration Fee (Free)' : 'Final Payable Amount'; ?></div>
                            <div class="as-fee-summary-total" id="feeTotal"><?php echo $isDiagnosticSelected ? '&#8377;0 (Free)' : ('&#8377;' . e($activePrice)); ?></div>
                        </div>
                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">2</span> Personal Details</h2>
                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="full_name">Full Name <span class="as-req">*</span></label>
                            <input class="as-input" id="full_name" name="full_name" type="text" required maxlength="200"
                                   placeholder="Full name as on ID proof"
                                   value="<?php echo e((string) ($old['full_name'] ?? $loggedInName)); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="date_of_birth">Date of Birth <span class="as-req">*</span></label>
                            <input class="as-input" id="date_of_birth" name="date_of_birth" type="date" required
                                   value="<?php echo e((string) ($old['date_of_birth'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field">
                        <label class="as-label">Gender <span class="as-req">*</span></label>
                        <?php $genderOld = (string) ($old['gender'] ?? ''); ?>
                        <div class="as-pills">
                            <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'] as $gVal => $gLabel): ?>
                                <label class="as-pill">
                                    <input type="radio" name="gender" value="<?php echo e($gVal); ?>" <?php echo $genderOld === $gVal ? 'checked' : ''; ?>>
                                    <?php echo e($gLabel); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="mobile">Mobile Number (10 digits) <span class="as-req">*</span></label>
                            <input class="as-input" id="mobile" name="mobile" type="tel" required maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="10-digit Indian mobile"
                                   value="<?php echo e((string) ($old['mobile'] ?? $loggedInMobile)); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="alternate_mobile">Alternate Mobile Number</label>
                            <input class="as-input" id="alternate_mobile" name="alternate_mobile" type="tel" maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="Optional 10-digit number"
                                   value="<?php echo e((string) ($old['alternate_mobile'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="email">Email Address <span class="as-req">*</span></label>
                            <input class="as-input" id="email" name="email" type="email" required maxlength="190"
                                   placeholder="member@example.com"
                                   value="<?php echo e((string) ($old['email'] ?? $loggedInEmail)); ?>">
                        </div>
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="vendor_code">Authorised Vendor Code (Optional)</label>
                            <input class="as-input" id="vendor_code" name="vendor_code" type="text" maxlength="30"
                                   placeholder="e.g. VEN0001" style="text-transform:uppercase;"
                                   value="<?php echo e((string) ($old['vendor_code'] ?? '')); ?>">
                        </div>
                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">3</span> Address &amp; ID Photograph</h2>
                    <div class="as-field">
                        <label class="as-label" for="address">Full Address <span class="as-req">*</span></label>
                        <textarea class="as-textarea" id="address" name="address" rows="2" required maxlength="1000" placeholder="House No, Street, Area, Taluka..."><?php echo e((string) ($old['address'] ?? '')); ?></textarea>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="landmark">Landmark</label>
                            <input class="as-input" id="landmark" name="landmark" type="text" maxlength="150"
                                   placeholder="Nearby landmark (optional)"
                                   value="<?php echo e((string) ($old['landmark'] ?? '')); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="pincode">Pincode (6 digits) <span class="as-req">*</span></label>
                            <input class="as-input" id="pincode" name="pincode" type="tel" required maxlength="6" inputmode="numeric" data-digits-only
                                   placeholder="e.g. 411001"
                                   value="<?php echo e((string) ($old['pincode'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="district">District <span class="as-req">*</span></label>
                            <select class="as-select" id="district" name="district" required>
                                <option value="">-- Select District --</option>
                                <?php $distOld = (string) ($old['district'] ?? ''); ?>
                                <?php foreach ($districts as $dist): ?>
                                    <option value="<?php echo e($dist); ?>" <?php echo $distOld === $dist ? 'selected' : ''; ?>>
                                        <?php echo e($dist); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="district_code">District Code (Optional)</label>
                            <input class="as-input" id="district_code" name="district_code" type="text" maxlength="20"
                                   placeholder="Auto-derived if blank (e.g. PUN)" style="text-transform:uppercase;"
                                   value="<?php echo e((string) ($old['district_code'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field" style="margin-bottom:0;">
                        <label class="as-label" for="photograph">ID Size Photograph (JPEG, PNG, or WebP &bull; Max 2 MB) <span class="as-req">*</span></label>
                        <div class="as-upload-box">
                            <div id="photoPreviewBox" class="as-upload-preview" aria-label="Photograph preview">
                                <span>No Photo</span>
                            </div>
                            <div class="as-upload-controls">
                                <input class="as-input" id="photograph" name="photograph" type="file"
                                       accept="image/jpeg,image/png,image/webp" required>
                                <p id="photoFileInfo" class="as-hint">Accepted: JPEG, PNG, or WebP up to 2 MB (passport-size photo recommended).</p>
                                <p id="photoSizeWarn" class="as-hint as-hidden" style="color:#B91C1C;font-weight:700;">
                                    Selected file exceeds 2 MB. Please choose a smaller image.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!$isLoggedInMember): ?>
                    <div class="as-form-section">
                        <h2 class="as-section-heading"><span class="as-step-num">4</span> Member Portal Password</h2>
                        <div class="as-grid-2">
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="password">Create Password (min 8 chars) <span class="as-req">*</span></label>
                                <div class="as-password-wrap">
                                    <input class="as-input" id="password" name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
                                    <button type="button" class="as-toggle-pw" data-toggle-password="password" aria-pressed="false">Show</button>
                                </div>
                            </div>
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="password_confirm">Confirm Password <span class="as-req">*</span></label>
                                <div class="as-password-wrap">
                                    <input class="as-input" id="password_confirm" name="password_confirm" type="password" required minlength="8" autocomplete="new-password" placeholder="Re-enter password">
                                    <button type="button" class="as-toggle-pw" data-toggle-password="password_confirm" aria-pressed="false">Show</button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="as-form-section">
                    <h2 class="as-section-heading">
                        <span class="as-step-num"><?php echo $isLoggedInMember ? '4' : '5'; ?></span> Terms &amp; Conditions
                    </h2>
                    <div class="as-terms-box">
                        <p style="margin:0 0 8px;">
                            <strong>Important Terms:</strong> Aapla Suvidha is <strong>NOT AN INSURANCE CARD</strong>. Discounts apply
                            <strong>only at participating partner outlets displaying the Aapla Sarthi sticker</strong>,
                            <strong>only to the named cardholder</strong> (non-transferable, valid ID proof may be required), and the card activates
                            <strong>after a 30-day pending period</strong> following verified payment.
                        </p>
                        <p style="margin:0;">
                            Membership fees are non-refundable and provide unlimited discount opportunities for 365 days from activation with no wallet balance or recharge.
                        </p>
                    </div>

                    <label class="as-agree-box">
                        <input type="checkbox" name="terms_accepted" value="1" <?php echo !empty($old['terms_accepted']) ? 'checked' : ''; ?> required>
                        <span>I accept the Terms &amp; Conditions and confirm that all submitted details are accurate. <span class="as-req">*</span></span>
                    </label>

                    <div class="as-form-actions">
                        <button type="submit" id="registerSubmitBtn" class="btn btn-primary" style="flex:1;min-width:240px;">
                            <?php echo $isDiagnosticSelected ? 'Register 10% Discount Card In Home Diagnosis (&#8377;0)' : ('Proceed to Payment (&#8377;' . e($activePrice) . ')'); ?>
                        </button>
                        <a href="index.php" class="btn btn-outline">Back to Plans</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>

<script src="assets/js/cards.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var feeBox = document.getElementById('feeSummaryBox');
    var diagCategoryLine = document.getElementById('diagnosticCategoryLine');
    var benefitLabel = document.getElementById('feeBenefitLabel');
    var feeCategories = document.getElementById('feeCategories');
    var waitRule = document.getElementById('feeWaitRule');
    var validityRule = document.getElementById('feeValidityRule');
    var diagDates = document.getElementById('diagnosticDatesSummary');
    var feeTotalLabel = document.getElementById('feeTotalLabel');
    var feeTotal = document.getElementById('feeTotal');
    var submitBtn = document.getElementById('registerSubmitBtn');
    var radios = document.querySelectorAll('input[name="plan_key"]');

    function syncDiagnosticSummary() {
        var checked = document.querySelector('input[name="plan_key"]:checked');
        var isDiag = Boolean(checked && checked.value === 'diagnostic');
        if (feeBox) {
            feeBox.classList.toggle('is-diagnostic', isDiag);
        }
        if (diagCategoryLine) {
            diagCategoryLine.classList.toggle('as-hidden', !isDiag);
        }
        if (benefitLabel) {
            benefitLabel.textContent = isDiag ? 'Benefit:' : 'Eligible Categories:';
        }
        if (feeCategories && isDiag) {
            feeCategories.textContent = '10% Discount on Home Diagnosis Only';
        }
        if (waitRule) {
            waitRule.textContent = isDiag ? '30 Days' : '30 days after payment';
        }
        if (validityRule) {
            validityRule.textContent = isDiag ? '6 Months' : '365 Days (Unlimited Usage)';
        }
        if (diagDates) {
            diagDates.classList.toggle('as-hidden', !isDiag);
        }
        if (feeTotalLabel) {
            feeTotalLabel.textContent = isDiag ? 'Card Registration Fee (Free)' : 'Final Payable Amount';
        }
        if (feeTotal && isDiag) {
            feeTotal.textContent = '₹0 (Free)';
        }
        if (submitBtn && isDiag) {
            submitBtn.textContent = 'Register 10% Discount Card In Home Diagnosis (₹0)';
        }
    }

    radios.forEach(function (r) {
        r.addEventListener('change', syncDiagnosticSummary);
    });
    syncDiagnosticSummary();
});
</script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
