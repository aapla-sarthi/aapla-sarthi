<?php
/**
 * Aapla Sarthi - Paid Discount Card Registration (Team B)
 *
 * Supports Aapla Suvidha Health Card (₹120, H-Series) and Aapla Suvidha Gold
 * Card (₹200, G-Series). Can be included by index.php?card=health|gold via
 * $selectedCardType, or opened directly.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_hooks.php';

$cardFees = ['health' => 120.00, 'gold' => 200.00];
try {
    $cardFees = cards_resolve_configured_fees(get_db_connection());
} catch (Throwable $ignored) {
    $cardFees = ['health' => 120.00, 'gold' => 200.00];
}
$flashes = cards_take_flashes();
$old     = cards_take_old_input();

$cardParam = isset($selectedCardType)
    ? strtolower(trim((string) $selectedCardType))
    : strtolower(trim((string) ($old['card_type'] ?? ($_GET['card'] ?? 'health'))));

if (!in_array($cardParam, ['health', 'gold'], true)) {
    $cardParam = 'health';
}

$healthPriceLabel = number_format((float) $cardFees['health'], (fmod((float) $cardFees['health'], 1.0) === 0.0) ? 0 : 2);
$goldPriceLabel   = number_format((float) $cardFees['gold'], (fmod((float) $cardFees['gold'], 1.0) === 0.0) ? 0 : 2);
$selectedPriceLabel = $cardParam === 'gold' ? $goldPriceLabel : $healthPriceLabel;

$isLoggedInMember = is_logged_in() && current_user_role() === 'member';
$loggedInEmail    = '';
$loggedInMobile   = '';
$loggedInName     = '';

if ($isLoggedInMember) {
    try {
        $pdo  = get_db_connection();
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
$pageTitle = $cardParam === 'gold'
    ? 'Aapla Suvidha Gold Card Registration'
    : 'Aapla Suvidha Health Card Registration';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-narrow">
        <div class="as-page-intro">
            <span class="as-badge as-badge-blue">Aapla Suvidha Membership</span>
            <h1>Aapla Suvidha Card Registration</h1>
            <p>One Card, Multiple Benefits &bull; Valid for 1 Year after 30-Day Activation</p>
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

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">1</span> Choose Your Card Tier <span class="as-req">*</span></h2>
                    <div class="as-tier-selector" role="radiogroup" aria-label="Card Tier" data-fee-health="<?php echo e($healthPriceLabel); ?>" data-fee-gold="<?php echo e($goldPriceLabel); ?>">
                        <label class="as-tier-option <?php echo $cardParam === 'health' ? 'is-selected' : ''; ?>" data-tier="health">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="card_type" value="health" <?php echo $cardParam === 'health' ? 'checked' : ''; ?>>
                                    Health Card (H-Series)
                                </span>
                                <strong class="as-tier-option-price">&#8377;<?php echo e($healthPriceLabel); ?></strong>
                            </div>
                            <p style="margin:0;color:#475569;font-size:13.5px;line-height:1.5;">
                                Discounts on clinics, medical stores, diagnostics, and hospitals.
                            </p>
                        </label>

                        <label class="as-tier-option is-gold <?php echo $cardParam === 'gold' ? 'is-selected' : ''; ?>" data-tier="gold">
                            <div class="as-tier-option-top">
                                <span class="as-tier-option-name">
                                    <input type="radio" name="card_type" value="gold" <?php echo $cardParam === 'gold' ? 'checked' : ''; ?>>
                                    Gold Card (G-Series)
                                </span>
                                <strong class="as-tier-option-price">&#8377;<?php echo e($goldPriceLabel); ?></strong>
                            </div>
                            <p style="margin:0;color:#475569;font-size:13.5px;line-height:1.5;">
                                All Health Card benefits plus discounts at general businesses.
                            </p>
                        </label>
                    </div>

                    <div id="feeSummaryBox" class="as-fee-summary <?php echo $cardParam === 'gold' ? 'is-gold' : ''; ?>" aria-live="polite">
                        <div>
                            <div style="font-weight:800;font-size:15px;color:#13213F;" id="feePlanName">
                                <?php echo $cardParam === 'gold' ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card'; ?>
                            </div>
                            <div class="as-fee-summary-meta">
                                <span>Series: <strong id="feeSeries"><?php echo $cardParam === 'gold' ? 'G-Series (Healthcare + General)' : 'H-Series (Healthcare Only)'; ?></strong></span>
                                <span>Activation: <strong>30 days after payment</strong></span>
                                <span>Validity: <strong>1 Year</strong></span>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:11.5px;font-weight:700;text-transform:uppercase;color:#5A6478;">Total Fee</div>
                            <div class="as-fee-summary-total" id="feeTotal">&#8377;<?php echo e($selectedPriceLabel); ?></div>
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
                            <strong>Important Terms:</strong> Discounts apply <strong>only at participating partner outlets displaying the Aapla Sarthi sticker</strong>,
                            <strong>only to the named cardholder</strong> (non-transferable, valid ID proof may be required), and the card activates
                            <strong>after a 30-day pending period</strong> following verified payment.
                        </p>
                        <p style="margin:0;">
                            Registration fees (Health Card &#8377;<?php echo e($healthPriceLabel); ?> / Gold Card &#8377;<?php echo e($goldPriceLabel); ?>) are non-refundable and services are valid for 1 year from activation.
                        </p>
                    </div>

                    <label class="as-agree-box">
                        <input type="checkbox" name="terms_accepted" value="1" <?php echo !empty($old['terms_accepted']) ? 'checked' : ''; ?> required>
                        <span>I accept the Terms &amp; Conditions and confirm that all submitted details are accurate. <span class="as-req">*</span></span>
                    </label>

                    <div class="as-form-actions">
                        <button type="submit" id="registerSubmitBtn" class="btn btn-primary" style="flex:1;min-width:240px;">
                            Proceed to Payment (&#8377;<?php echo e($selectedPriceLabel); ?>)
                        </button>
                        <a href="index.php" class="btn btn-outline">Back to Cards</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>

<script src="assets/js/cards.js" defer></script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
