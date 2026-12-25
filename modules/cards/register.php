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
require_once __DIR__ . '/includes/card_language.php';
require_once __DIR__ . '/includes/plans.php';

$flashes           = cards_take_flashes();
$old               = cards_take_old_input();
$diagnosticSuccess = $_SESSION['cards_diagnostic_success'] ?? null;
unset($_SESSION['cards_diagnostic_success']);
$cashPendingSuccess = $_SESSION['cards_cash_pending'] ?? null;
unset($_SESSION['cards_cash_pending']);

$refFromQuery = strtoupper(trim((string) ($_GET['ref'] ?? '')));
if ($refFromQuery !== '') {
    $_SESSION['referral_vendor_code'] = $refFromQuery;
}
$prefilledVendorCode = strtoupper(trim((string) ($_GET['ref'] ?? $_SESSION['referral_vendor_code'] ?? '')));
$vendorCodeValue     = strtoupper(trim((string) ($old['vendor_code'] ?? '')));
if ($vendorCodeValue === '' && $prefilledVendorCode !== '') {
    $vendorCodeValue = $prefilledVendorCode;
}
$regModeOld      = strtolower(trim((string) ($old['registration_mode'] ?? '')));
$isVendorRegMode = ($vendorCodeValue !== '') || ($regModeOld === 'vendor');
$payOptFromQuery = strtolower(trim((string) ($_GET['pay'] ?? '')));

$isCashPaymentSelected = $isVendorRegMode && ($old['payment_method'] ?? '') === 'cash_vendor';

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
        'name'          => '20% Discount Card In Home Diagnosis',
        'full_name'     => 'Aapla Suvidha 20% Discount Card In Home Diagnosis',
        'price'         => 0.00,
        'card_type'     => 'diagnostic',
        'series'        => 'Home Diagnosis (20% Discount)',
        'validity_days' => 180,
        'categories'    => ['20% Discount on Home Diagnosis Only'],
    ];
    $cardParam   = 'diagnostic';
    $activePrice = '0';
    $activeCats  = cards_text('20% Discount on Home Diagnosis Only');
} else {
    $planParam    = cards_resolve_plan_key($rawSelection, $pdo);
    $activePlan   = $plans[$planParam];
    $cardParam    = (string) $activePlan['card_type'];
    $activePrice  = number_format((float) $activePlan['price'], 0);
    $activeCats   = implode(', ', array_map('cards_text', $activePlan['categories']));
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

$districts = cards_maharashtra_districts();

$basePath  = '../../';
$pageTitle = cards_text((string) $activePlan['full_name']) . ' ' . cards_text('Registration');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-narrow">
        <div class="as-page-intro">
            <span class="as-badge as-badge-blue"><?= cards_label('Aapla Suvidha Digital Membership') ?></span>
            <h1><?= cards_label('Aapla Suvidha Membership Registration') ?></h1>
            <p><?= cards_label('One Membership, Unlimited Discount Opportunities • 365-Day Validity • Not an Insurance Card') ?></p>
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
                    <strong><?php echo cards_label($flash['message']); ?></strong>
                    <?php if (!empty($flash['errors'])): ?>
                        <ul>
                            <?php foreach ($flash['errors'] as $err): ?>
                                <li><?php echo cards_label($err); ?></li>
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
                        <span class="as-badge as-badge-diagnostic"><?= cards_label('20% Discount Card In Home Diagnosis • ₹0 Card Fee (No Payment Required)') ?></span>
                        <h2 style="margin:6px 0 0;color:#065F46;font-size:1.3rem;"><?= cards_label('Registration Completed Successfully') ?></h2>
                    </div>
                    <span class="as-survey-code"><?php echo e((string) $diagnosticSuccess['card_number']); ?></span>
                </div>
                <p style="margin:0 0 10px;font-size:14.5px;">
                    <?= cards_label('Applicant:') ?> <strong><?php echo e((string) ($diagnosticSuccess['full_name'] ?? '')); ?></strong>
                    <?php if (!empty($diagnosticSuccess['member_code'])): ?>
                        <?= cards_label('· Member ID:') ?> <strong><?php echo e((string) $diagnosticSuccess['member_code']); ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($diagnosticSuccess['registration_reference'])): ?>
                        <?= cards_label('· Registration Ref:') ?> <strong><?php echo e((string) $diagnosticSuccess['registration_reference']); ?></strong>
                    <?php endif; ?>
                </p>
                <p style="margin:0 0 14px;font-size:13.5px;">
                    <strong><?= cards_label('Status:') ?></strong> <?= cards_label('Pending Activation (30-Day Waiting Period) •') ?>
                    <strong><?= cards_label('Activates:') ?></strong> <?php echo e((string) ($diagnosticSuccess['activation_date'] ?? '')); ?> &bull;
                    <strong><?= cards_label('6-Month Validity Until:') ?></strong> <?php echo e((string) ($diagnosticSuccess['expiry_date'] ?? '')); ?>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <a href="login.php" class="btn btn-primary"><?= cards_label('Member Login') ?></a>
                    <a href="index.php" class="btn btn-outline"><?= cards_label('Back to Cards') ?></a>
                </div>
            </div>
        <?php endif; ?>

        <?php if (is_array($cashPendingSuccess) && !empty($cashPendingSuccess['card_number'])): ?>
            <div class="as-receipt-card" role="status">
                <div class="as-receipt-top">
                    <div>
                        <span class="as-badge as-badge-blue"><?= cards_label('Pay Cash to Authorised Vendor • Pending Cash Confirmation') ?></span>
                        <h2 style="margin:6px 0 0;color:#173A8A;font-size:1.3rem;"><?= cards_label('Registration Saved — Pay Cash to Vendor') ?></h2>
                    </div>
                    <span class="as-survey-code"><?php echo e((string) $cashPendingSuccess['card_number']); ?></span>
                </div>
                <p style="margin:0 0 10px;font-size:14.5px;">
                    <?= cards_label('Applicant:') ?> <strong><?php echo e((string) ($cashPendingSuccess['full_name'] ?? '')); ?></strong>
                    <?php if (!empty($cashPendingSuccess['member_code'])): ?>
                        <?= cards_label('· Member ID:') ?> <strong><?php echo e((string) $cashPendingSuccess['member_code']); ?></strong>
                    <?php endif; ?>
                </p>
                <p style="margin:0 0 14px;font-size:13.5px;">
                    <strong><?= cards_label('Payable Cash:') ?></strong> ₹<?php echo e((string) ($cashPendingSuccess['amount'] ?? '0')); ?> &bull;
                    <strong><?= cards_label('Vendor Code:') ?></strong> <code><?php echo e((string) ($cashPendingSuccess['vendor_code'] ?? '')); ?></code> &bull;
                    <strong><?= cards_label('Ref:') ?></strong> <code><?php echo e((string) ($cashPendingSuccess['order_ref'] ?? '')); ?></code><br>
                    <?= cards_label('Please hand over the cash in person to your Authorised Vendor. Your membership remains pending until cash receipt is verified.') ?>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <a href="login.php" class="btn btn-primary"><?= cards_label('Member Login') ?></a>
                    <a href="index.php" class="btn btn-outline"><?= cards_label('Back to Cards') ?></a>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$isLoggedInMember): ?>
            <div class="as-alert as-alert-info" style="display:block" id="continue">
                <strong>Continue an existing registration</strong>
                <p>If you have already started registration, sign in to check your payment status and continue.</p>
                <a class="btn btn-primary" href="login.php">Sign In and Continue</a>
                <a class="btn btn-outline" href="../../forgot_password.php">Recover Account</a>
                <a href="register.php#application">Back to Registration</a>
            </div>
        <?php endif; ?>
        <?php if ($isLoggedInMember): ?>
            <div class="as-alert as-alert-info" role="status">
                <span class="as-alert-icon" aria-hidden="true">i</span>
                <div class="as-alert-body">
                    <strong><?= cards_label('Signed in as') ?> <?php echo e($loggedInName !== '' ? $loggedInName : 'Member'); ?>.</strong>
                    <?= cards_label('This card application will be linked directly to your existing member account.') ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$cashPendingSuccess && (!isset($_GET['continue']) || $isLoggedInMember)): ?>
        <div class="as-panel as-panel-accent">
            <form id="application" method="post" action="process_registration.php" enctype="multipart/form-data" novalidate>
                <?php echo csrf_input(); ?>
                <input type="hidden" name="card_type" id="selectedCardTypeInput" value="<?php echo e($cardParam); ?>">

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">1</span> <?= cards_label('Choose Your Membership Plan') ?> <span class="as-req">*</span></h2>
                    <div class="as-tier-selector as-tier-selector--5" role="radiogroup" aria-label="<?= cards_label('Membership Plan') ?>">
                        <?php foreach ($plans as $pKey => $plan): ?>
                            <?php
                            $isSelected = ($planParam === $pKey);
                            $isGoldPlan = ($plan['card_type'] ?? 'health') === 'gold';
                            $pPrice     = number_format((float) $plan['price'], 0);
                            $pCats      = implode(', ', array_map('cards_text', $plan['categories']));
                            $pSeriesSuffix = match ($pKey) {
                                'resort_gold' => ' (Resort Service)',
                                'beauty_gold' => ' (Beauty Parlour)',
                                default       => ($isGoldPlan ? ' (Healthcare + General)' : ' (Healthcare)'),
                            };
                            $pSeries    = cards_text((string) $plan['series']) . cards_text($pSeriesSuffix);
                            ?>
                            <label class="as-tier-option <?php echo $isGoldPlan ? 'is-gold' : ''; ?> <?php echo $isSelected ? 'is-selected' : ''; ?>"
                                   data-tier="<?php echo e($pKey); ?>"
                                   data-plan-key="<?php echo e($pKey); ?>"
                                   data-plan-name="<?php echo cards_label((string) $plan['full_name']); ?>"
                                   data-plan-price="<?php echo e($pPrice); ?>"
                                   data-plan-series="<?php echo e($pSeries); ?>"
                                   data-plan-categories="<?php echo e($pCats); ?>"
                                   data-card-type="<?php echo e((string) $plan['card_type']); ?>">
                                <div class="as-tier-option-top">
                                    <span class="as-tier-option-name">
                                        <input type="radio" name="plan_key" value="<?php echo e($pKey); ?>" <?php echo $isSelected ? 'checked' : ''; ?>>
                                        <?php echo cards_label((string) $plan['name']); ?>
                                    </span>
                                    <strong class="as-tier-option-price">&#8377;<?php echo e($pPrice); ?></strong>
                                </div>
                                <p class="as-tier-option-cats">
                                    <?php echo e($pCats); ?>
                                </p>
                            </label>
                        <?php endforeach; ?>

                        <div class="as-tier-group-heading">
                            <span class="as-badge as-badge-diagnostic"><?= cards_label('Category') ?></span>
                            <h3><?= cards_label('Basic Facility Health Card') ?></h3>
                        </div>

                        <label class="as-tier-option is-diagnostic <?php echo $isDiagnosticSelected ? 'is-selected' : ''; ?>"
                               data-tier="diagnostic"
                               data-plan-key="diagnostic"
                               data-plan-name="<?= cards_label('Aapla Suvidha 20% Discount Card In Home Diagnosis') ?>"
                               data-plan-price="0"
                               data-plan-series="<?= cards_label('Home Diagnosis (20% Discount)') ?>"
                               data-plan-categories="<?= cards_label('20% Discount on Home Diagnosis Only') ?>"
                               data-card-type="diagnostic">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="plan_key" value="diagnostic" <?php echo $isDiagnosticSelected ? 'checked' : ''; ?>>
                                    <?= cards_label('20% Discount Card In Home Diagnosis') ?>
                                </span>
                                <strong class="as-tier-option-price">&#8377;0</strong>
                            </div>
                            <p class="as-tier-option-cats">
                                <?= cards_label('20% Discount on Home Diagnosis Only • Card Fee: ₹0 (Free) • 30-day wait • 6 months (180 days) validity') ?>
                            </p>
                        </label>
                    </div>

                    <div id="feeSummaryBox" class="as-fee-summary <?php echo $cardParam === 'gold' ? 'is-gold' : ($isDiagnosticSelected ? 'is-diagnostic' : ''); ?>" aria-live="polite">
                        <div class="as-fee-summary-main">
                            <div style="font-weight:800;font-size:15.5px;color:#13213F;" id="feePlanName">
                                <?php echo cards_label((string) $activePlan['full_name']); ?>
                            </div>
                            <div id="diagnosticCategoryLine" class="as-fee-summary-cats <?php echo $isDiagnosticSelected ? '' : 'as-hidden'; ?>">
                                <strong><?= cards_label('Category:') ?></strong> <?= cards_label('Basic Facility Health Card') ?>
                            </div>
                            <div class="as-fee-summary-cats">
                                <strong id="feeBenefitLabel"><?php echo cards_label($isDiagnosticSelected ? 'Benefit:' : 'Eligible Categories:'); ?></strong>
                                <span id="feeCategories"><?php echo e($activeCats); ?></span>
                            </div>
                            <div class="as-fee-summary-meta">
                                <span><?= cards_label('Series:') ?> <strong id="feeSeries"><?php echo e($isDiagnosticSelected ? cards_text((string) $activePlan['series']) : cards_text((string) $activePlan['series']) . cards_text($cardParam === 'gold' ? ' (Healthcare + General)' : ' (Healthcare)')); ?></strong></span>
                                <span><?= cards_label('Waiting Period:') ?> <strong id="feeWaitRule"><?php echo cards_label($isDiagnosticSelected ? '30 Days' : '30 days after payment'); ?></strong></span>
                                <span><?= cards_label('Validity:') ?> <strong id="feeValidityRule"><?php echo cards_label($isDiagnosticSelected ? '6 Months (180 Days)' : '365 Days (Unlimited Usage)'); ?></strong></span>
                            </div>
                        </div>
                        <div class="as-fee-summary-right">
                            <div id="feeTotalLabel" style="font-size:11.5px;font-weight:700;text-transform:uppercase;color:#5A6478;"><?php echo cards_label($isDiagnosticSelected ? 'Card Registration Fee (Free)' : 'Final Payable Amount'); ?></div>
                            <div class="as-fee-summary-total" id="feeTotal"><?php echo $isDiagnosticSelected ? cards_label('₹0 (Free)') : ('&#8377;' . e($activePrice)); ?></div>
                        </div>
                        <p style="flex-basis:100%;font-size:12px;line-height:1.45;color:#5A6478;margin:4px 0 2px;">
                            <?= cards_label('discount_tieup_disclaimer') ?>
                        </p>
                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">2</span> <?= cards_label('Personal Details') ?></h2>
                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="full_name"><?= cards_label('Full Name') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="full_name" name="full_name" type="text" required maxlength="200"
                                   placeholder="<?= cards_label('Full name as on ID proof') ?>"
                                   value="<?php echo e((string) ($old['full_name'] ?? $loggedInName)); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="date_of_birth"><?= cards_label('Date of Birth') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="date_of_birth" name="date_of_birth" type="date" required
                                   value="<?php echo e((string) ($old['date_of_birth'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field">
                        <label class="as-label"><?= cards_label('Gender') ?> <span class="as-req">*</span></label>
                        <?php $genderOld = (string) ($old['gender'] ?? ''); ?>
                        <div class="as-pills">
                            <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'] as $gVal => $gLabel): ?>
                                <label class="as-pill">
                                    <input type="radio" name="gender" value="<?php echo e($gVal); ?>" <?php echo $genderOld === $gVal ? 'checked' : ''; ?>>
                                    <?php echo cards_label($gLabel); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="mobile"><?= cards_label('Mobile Number (10 digits)') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="mobile" name="mobile" type="tel" required maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="<?= cards_label('10-digit Indian mobile') ?>"
                                   value="<?php echo e((string) ($old['mobile'] ?? $loggedInMobile)); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="alternate_mobile"><?= cards_label('Alternate Mobile Number') ?></label>
                            <input class="as-input" id="alternate_mobile" name="alternate_mobile" type="tel" maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="<?= cards_label('Optional 10-digit number') ?>"
                                   value="<?php echo e((string) ($old['alternate_mobile'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="email"><?= cards_label('Email Address') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="email" name="email" type="email" required maxlength="190"
                                   placeholder="member@example.com"
                                   value="<?php echo e((string) ($old['email'] ?? $loggedInEmail)); ?>">
                        </div>
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label"><?= cards_label('Registration Mode') ?></label>
                            <div class="as-pills" role="radiogroup" aria-label="<?= cards_label('Registration Mode') ?>">
                                <label class="as-pill">
                                    <input type="radio" name="registration_mode" value="self" <?php echo !$isVendorRegMode ? 'checked' : ''; ?>>
                                    <?= cards_label('Self Registration (No Vendor Code)') ?>
                                </label>
                                <label class="as-pill">
                                    <input type="radio" name="registration_mode" value="vendor" <?php echo $isVendorRegMode ? 'checked' : ''; ?>>
                                    <?= cards_label('Registration through an Authorised Vendor Code') ?>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div id="vendorCodeWrap" class="as-subbox <?php echo $isVendorRegMode ? '' : 'as-hidden'; ?>" style="margin-top:14px;margin-bottom:0;">
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="vendor_code"><?= cards_label('Authorised Vendor Code') ?></label>
                            <input class="as-input" id="vendor_code" name="vendor_code" type="text" maxlength="30"
                                   placeholder="<?= cards_label('e.g. VEN0001') ?>" style="text-transform:uppercase;"
                                   value="<?php echo e($vendorCodeValue); ?>">
                            <p class="as-hint" style="margin:6px 0 0;"><?= cards_label('Enter the Authorised Vendor Code to link your registration to the referring vendor.') ?></p>
                        </div>

                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">3</span> <?= cards_label('Address & ID Photograph') ?></h2>
                    <div class="as-field">
                        <label class="as-label" for="address"><?= cards_label('Full Address') ?> <span class="as-req">*</span></label>
                        <textarea class="as-textarea" id="address" name="address" rows="2" required maxlength="1000" placeholder="<?= cards_label('House No, Street, Area, Taluka...') ?>"><?php echo e((string) ($old['address'] ?? '')); ?></textarea>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="landmark"><?= cards_label('Landmark') ?></label>
                            <input class="as-input" id="landmark" name="landmark" type="text" maxlength="150"
                                   placeholder="<?= cards_label('Nearby landmark (optional)') ?>"
                                   value="<?php echo e((string) ($old['landmark'] ?? '')); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="pincode"><?= cards_label('Pincode (6 digits)') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="pincode" name="pincode" type="tel" required maxlength="6" inputmode="numeric" data-digits-only
                                   placeholder="<?= cards_label('e.g. 411001') ?>"
                                   value="<?php echo e((string) ($old['pincode'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="district"><?= cards_label('District') ?> <span class="as-req">*</span></label>
                            <select class="as-select" id="district" name="district" required>
                                <option value=""><?= cards_label('-- Select District --') ?></option>
                                <?php $distOld = (string) ($old['district'] ?? ''); ?>
                                <?php foreach ($districts as $dist): ?>
                                    <option value="<?php echo e($dist); ?>" <?php echo $distOld === $dist ? 'selected' : ''; ?>>
                                        <?php echo cards_label($dist); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="district_code"><?= cards_label('District Code (Optional)') ?></label>
                            <input class="as-input" id="district_code" name="district_code" type="text" maxlength="20"
                                   placeholder="<?= cards_label('Auto-derived if blank (e.g. PUN)') ?>" style="text-transform:uppercase;"
                                   value="<?php echo e((string) ($old['district_code'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field" style="margin-bottom:0;">
                        <label class="as-label" for="photograph"><?= cards_label('ID Size Photograph (JPEG, PNG, or WebP • Max 2 MB)') ?> <span class="as-req">*</span></label>
                        <div class="as-upload-box">
                            <div id="photoPreviewBox" class="as-upload-preview" aria-label="<?= cards_label('Photograph preview') ?>">
                                <span><?= cards_label('No Photo') ?></span>
                            </div>
                            <div class="as-upload-controls">
                                <input class="as-input" id="photograph" name="photograph" type="file"
                                       accept="image/jpeg,image/png,image/webp" required>
                                <p id="photoFileInfo" class="as-hint"><?= cards_label('Accepted: JPEG, PNG, or WebP up to 2 MB (passport-size photo recommended).') ?></p>
                                <p id="photoSizeWarn" class="as-hint as-hidden" style="color:#B91C1C;font-weight:700;">
                                    <?= cards_label('Selected file exceeds 2 MB. Please choose a smaller image.') ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!$isLoggedInMember): ?>
                    <div class="as-form-section">
                        <h2 class="as-section-heading"><span class="as-step-num">4</span> <?= cards_label('Member Portal Password') ?></h2>
                        <div class="as-grid-2">
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="password"><?= cards_label('Create Password (min 8 chars)') ?> <span class="as-req">*</span></label>
                                <div class="as-password-wrap">
                                    <input class="as-input" id="password" name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="<?= cards_label('At least 8 characters') ?>">
                                    <button type="button" class="as-toggle-pw" data-toggle-password="password" aria-pressed="false"><?= cards_label('Show') ?></button>
                                </div>
                            </div>
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="password_confirm"><?= cards_label('Confirm Password') ?> <span class="as-req">*</span></label>
                                <div class="as-password-wrap">
                                    <input class="as-input" id="password_confirm" name="password_confirm" type="password" required minlength="8" autocomplete="new-password" placeholder="<?= cards_label('Re-enter password') ?>">
                                    <button type="button" class="as-toggle-pw" data-toggle-password="password_confirm" aria-pressed="false"><?= cards_label('Show') ?></button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php $paymentMethodOld = (string) ($old['payment_method'] ?? ''); ?>
                <div class="as-form-section <?php echo $isDiagnosticSelected ? 'as-hidden' : ''; ?>" id="paymentMethodSection">
                    <input type="hidden" name="payment_option" value="">
                    <?php if ($payOptFromQuery === 'cash'): ?>
                        <p class="as-hint">Confirm Cash Payment To Vendor below to pay in person.</p>
                    <?php endif; ?>
                    <h2 class="as-section-heading">
                        <span class="as-step-num"><?php echo $isLoggedInMember ? '4' : '5'; ?></span> <?= cards_label('Select Payment Method') ?> <span class="as-req">*</span>
                    </h2>
                    <div class="as-tier-selector" role="radiogroup" aria-label="<?= cards_label('Payment Method') ?>">
                        <label class="as-tier-option <?php echo $paymentMethodOld === 'online' ? 'is-selected' : ''; ?>">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="payment_method" value="online" <?php echo $paymentMethodOld === 'online' ? 'checked' : ''; ?>>
                                    <?= cards_label('Online Payment') ?>
                                </span>
                            </div>
                            <p class="as-tier-option-cats">
                                <?= cards_label('Pay securely via Razorpay (UPI, Card, NetBanking). Your card activates only after server-side payment verification.') ?>
                            </p>
                        </label>

                        <label class="as-tier-option <?php echo $paymentMethodOld === 'cash_vendor' ? 'is-selected' : ''; ?>">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="payment_method" value="cash_vendor" <?php echo $paymentMethodOld === 'cash_vendor' ? 'checked' : ''; ?>>
                                    <?= cards_label('Cash Payment To Vendor') ?>
                                </span>
                            </div>
                            <p class="as-tier-option-cats">
                                <?= cards_label('Select vendor registration and enter your authorised vendor code to pay cash. Registration stays in Pending Verification until cash receipt is verified.') ?>
                            </p>
                        </label>
                    </div>
                    <p id="paymentMethodError" class="as-hint as-hidden" style="color:#B91C1C;font-weight:700;margin-top:6px;">
                        <?= cards_label('Please select either Online Payment or Cash Payment To Vendor before continuing.') ?>
                    </p>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading">
                        <span class="as-step-num"><?php echo $isLoggedInMember ? '5' : '6'; ?></span> <?= cards_label('Terms & Conditions') ?>
                    </h2>
                    <div class="as-terms-box">
                        <p style="margin:0 0 8px;">
                            <strong><?= cards_label('Important Terms:') ?></strong> <?= cards_label('Aapla Suvidha is') ?> <strong><?= cards_label('NOT AN INSURANCE CARD') ?></strong><?= cards_label('. Discounts apply') ?>
                            <strong><?= cards_label('only at participating partner outlets displaying the Aapla Sarthi sticker') ?></strong>,
                            <strong><?= cards_label('only to the named cardholder') ?></strong> <?= cards_label('(non-transferable, valid ID proof may be required), and the card activates') ?>
                            <strong><?= cards_label('after a 30-day pending period') ?></strong> <?= cards_label('following verified payment.') ?>
                        </p>
                        <p id="termsValidityNote" style="margin:0;">
                            <?= cards_label($isDiagnosticSelected ? 'Card registration is free (₹0) and provides 20% discount on home diagnosis for 6 months (180 days) from activation with no wallet balance or recharge.' : 'Membership fees are non-refundable and provide unlimited discount opportunities for 365 days from activation with no wallet balance or recharge.') ?>
                        </p>
                    </div>

                    <label class="as-agree-box">
                        <input type="checkbox" name="terms_accepted" value="1" <?php echo !empty($old['terms_accepted']) ? 'checked' : ''; ?> required>
                        <span><?= cards_label('I accept the Terms & Conditions and confirm that all submitted details are accurate.') ?> <span class="as-req">*</span></span>
                    </label>

                    <div class="as-form-actions">
                        <button type="submit" id="registerSubmitBtn" class="btn btn-primary" style="flex:1;min-width:240px;">
                            <?php
                            if ($isDiagnosticSelected) {
                                echo cards_label('Register 20% Discount Card In Home Diagnosis (₹0)');
                            } elseif ($isCashPaymentSelected) {
                                echo cards_label('Register & Pay Cash to Vendor (₹') . e($activePrice) . ')';
                            } else {
                                echo cards_label('Review & Confirm Registration (₹') . e($activePrice) . ')';
                            }
                            ?>
                        </button>
                        <a href="index.php" class="btn btn-outline"><?= cards_label('Back to Plans') ?></a>
                    </div>
                </div>
            </form>
        </div>
        <?php endif; ?>
    </div>
</section>

<script src="assets/js/cards.js" data-labels="<?= cards_js_labels() ?>" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var feeBox = document.getElementById('feeSummaryBox');
    var diagCategoryLine = document.getElementById('diagnosticCategoryLine');
    var benefitLabel = document.getElementById('feeBenefitLabel');
    var feeCategories = document.getElementById('feeCategories');
    var waitRule = document.getElementById('feeWaitRule');
    var validityRule = document.getElementById('feeValidityRule');
    var feeTotalLabel = document.getElementById('feeTotalLabel');
    var feeTotal = document.getElementById('feeTotal');
    var termsValidityNote = document.getElementById('termsValidityNote');
    var submitBtn = document.getElementById('registerSubmitBtn');
    var radios = document.querySelectorAll('input[name="plan_key"]');

    var paymentSection = document.getElementById('paymentMethodSection');
    var paymentError = document.getElementById('paymentMethodError');
    var regForm = document.querySelector('form[action="process_registration.php"]');

    function syncDiagnosticSummary() {
        var checked = document.querySelector('input[name="plan_key"]:checked');
        var isDiag = Boolean(checked && checked.value === 'diagnostic');
        if (paymentSection) {
            paymentSection.classList.toggle('as-hidden', isDiag);
        }
        if (paymentError && isDiag) {
            paymentError.classList.add('as-hidden');
        }
        if (feeBox) {
            feeBox.classList.toggle('is-diagnostic', isDiag);
        }
        if (diagCategoryLine) {
            diagCategoryLine.classList.toggle('as-hidden', !isDiag);
        }
        if (benefitLabel) {
            benefitLabel.textContent = isDiag ? <?= json_encode(cards_text('Benefit:'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> : <?= json_encode(cards_text('Eligible Categories:'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (feeCategories && isDiag) {
            feeCategories.textContent = <?= json_encode(cards_text('20% Discount on Home Diagnosis Only'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (waitRule) {
            waitRule.textContent = isDiag ? <?= json_encode(cards_text('30 Days'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> : <?= json_encode(cards_text('30 days after payment'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (validityRule) {
            validityRule.textContent = isDiag ? <?= json_encode(cards_text('6 Months (180 Days)'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> : <?= json_encode(cards_text('365 Days (Unlimited Usage)'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (termsValidityNote) {
            termsValidityNote.textContent = isDiag ? <?= json_encode(cards_text('Card registration is free (₹0) and provides 20% discount on home diagnosis for 6 months (180 days) from activation with no wallet balance or recharge.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> : <?= json_encode(cards_text('Membership fees are non-refundable and provide unlimited discount opportunities for 365 days from activation with no wallet balance or recharge.'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (feeTotalLabel) {
            feeTotalLabel.textContent = isDiag ? <?= json_encode(cards_text('Card Registration Fee (Free)'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> : <?= json_encode(cards_text('Final Payable Amount'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (feeTotal && isDiag) {
            feeTotal.textContent = <?= json_encode(cards_text('₹0 (Free)'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
        if (submitBtn && isDiag) {
            submitBtn.textContent = <?= json_encode(cards_text('Register 20% Discount Card In Home Diagnosis (₹0)'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        }
    }

    radios.forEach(function (r) {
        r.addEventListener('change', syncDiagnosticSummary);
    });
    syncDiagnosticSummary();

    var modeRadios = document.querySelectorAll('input[name="registration_mode"]');
    var vendorWrap = document.getElementById('vendorCodeWrap');
    var vendorInput = document.getElementById('vendor_code');
    var payOptionRadios = document.querySelectorAll('input[name="payment_method"]');

    function syncPaymentOptionUi() {
        var checkedPlan = document.querySelector('input[name="plan_key"]:checked');
        var isDiag = Boolean(checkedPlan && checkedPlan.value === 'diagnostic');
        var selectedMode = document.querySelector('input[name="registration_mode"]:checked');
        var cash = document.querySelector('input[name="payment_method"][value="cash_vendor"]');
        if (!cash || !regForm) return;
        cash.disabled = isDiag || !selectedMode || selectedMode.value !== 'vendor';
        if (cash.disabled) {
            cash.checked = false;
            cash.closest('.as-tier-option').classList.remove('is-selected');
        }
        var selected = document.querySelector('input[name="payment_method"]:checked');
        var isCash = cash.checked;
        regForm.elements.payment_option.value = !selected || isDiag ? '' : (isCash ? 'cash' : 'online');
        if (submitBtn && !isDiag) {
            var activeLabel = checkedPlan && checkedPlan.closest('[data-plan-price]');
            var price = activeLabel ? (activeLabel.getAttribute('data-plan-price') || '50') : '50';
            submitBtn.textContent = isCash
                ? <?= json_encode(cards_text('Register & Pay Cash to Vendor (₹'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> + price + ')'
                : <?= json_encode(cards_text('Review & Confirm Registration (₹'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?> + price + ')';
        }
    }

    function syncVendorMode(clearIfSelf) {
        var selectedMode = document.querySelector('input[name="registration_mode"]:checked');
        var hasCode = Boolean(vendorInput && vendorInput.value.trim() !== '');
        if (clearIfSelf && selectedMode && selectedMode.value === 'self') {
            if (vendorInput) {
                vendorInput.value = '';
            }
            hasCode = false;
        } else if (hasCode && (!selectedMode || selectedMode.value !== 'vendor')) {
            var vendorRadio = document.querySelector('input[name="registration_mode"][value="vendor"]');
            if (vendorRadio) {
                vendorRadio.checked = true;
                selectedMode = vendorRadio;
            }
        }
        var isVendorMode = Boolean(selectedMode && selectedMode.value === 'vendor') || hasCode;
        if (vendorWrap) {
            vendorWrap.classList.toggle('as-hidden', !isVendorMode);
        }
        syncPaymentOptionUi();
    }

    radios.forEach(function (r) {
        r.addEventListener('change', function () {
            setTimeout(syncPaymentOptionUi, 0);
        });
    });
    payOptionRadios.forEach(function (r) {
        r.addEventListener('change', syncPaymentOptionUi);
    });
    modeRadios.forEach(function (r) {
        r.addEventListener('change', function () {
            syncVendorMode(true);
        });
    });
    if (vendorInput) vendorInput.addEventListener('input', function () { syncVendorMode(false); });
    syncVendorMode(false);

    if (regForm) {
        regForm.addEventListener('submit', function (ev) {
            var checkedPlan = document.querySelector('input[name="plan_key"]:checked');
            var isDiag = Boolean(checkedPlan && checkedPlan.value === 'diagnostic');
            if (!isDiag) {
                var selectedMethod = document.querySelector('input[name="payment_method"]:checked');
                if (!selectedMethod) {
                    ev.preventDefault();
                    if (paymentError) {
                        paymentError.classList.remove('as-hidden');
                    }
                    if (paymentSection) {
                        paymentSection.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }
            }
        });
    }

    document.querySelectorAll('input[name="payment_method"]').forEach(function (pm) {
        pm.addEventListener('change', function () {
            if (paymentError) {
                paymentError.classList.add('as-hidden');
            }
        });
    });
});
</script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
