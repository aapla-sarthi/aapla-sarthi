<?php
/**
 * Aapla Sarthi - Free Health Awareness Registration (Team B)
 *
 * Public registration form (no login required). Supports Self and Someone Else
 * registrations, minor/adult conditional fields, all 6 survey categories, and
 * all 7 required identification document availability flags.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$flashes       = cards_take_flashes();
$old           = cards_take_old_input();
$lastAwareness = $_SESSION['cards_last_awareness'] ?? null;
unset($_SESSION['cards_last_awareness']);

$regFor        = (string) ($old['registration_for'] ?? 'self');
$isMinorOld    = !empty($old['is_minor']);
$empStatusOld  = (string) ($old['employment_status'] ?? '');
$jobIntOld     = (string) ($old['job_interest'] ?? '');
$selectedCats  = is_array($old['categories'] ?? null) ? $old['categories'] : [];
$checkupTests  = is_array($old['checkup_tests'] ?? null) ? $old['checkup_tests'] : [];
$docsOld       = is_array($old['documents'] ?? null) ? $old['documents'] : [];

$requiredDocs = [
    'birth_certificate'    => 'Birth Certificate',
    'aadhaar_card'         => 'Aadhaar Card',
    'pan_card'             => 'PAN Card',
    'election_card'        => 'Election Card',
    'ration_card'          => 'Name in Ration Card',
    'domicile_certificate' => 'Domicile Certificate',
    'marriage_certificate' => 'Marriage Certificate',
];

$basePath  = '../../';
require_once __DIR__ . '/includes/card_language.php';
$pageTitle = cards_text('Free Health Awareness Registration');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-narrow">
        <div class="as-page-intro">
            <span class="as-badge as-badge-green"><?= cards_label('Free Public Health Awareness') ?></span>
            <h1><?= cards_label('Aapla Sarthi – Free Health Awareness Registration') ?></h1>
            <p><?= cards_label('Register Free • Stay Aware • Stay Healthy (Not a Discount or Insurance Card)') ?></p>
        </div>

        <div class="as-disclaimer" role="note">
            <strong><?= cards_label('Important Notice:') ?></strong> <?= cards_label('This registration is only for health awareness purposes. It is') ?>
            <strong><?= cards_label('not a discount card') ?></strong> <?= cards_label('and does not provide health insurance, free treatment, or any guarantee of medical services.') ?>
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

        <?php if (is_array($lastAwareness) && !empty($lastAwareness['survey_code'])): ?>
            <div class="as-receipt-card" role="status">
                <div class="as-receipt-top">
                    <div>
                        <span class="as-badge as-badge-green"><?= cards_label('Confirmation Receipt') ?></span>
                        <h2 style="margin:6px 0 0;color:#065F46;font-size:1.3rem;"><?= cards_label('Registration Submitted Successfully') ?></h2>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <span class="as-survey-code"><?php echo e($lastAwareness['survey_code']); ?></span>
                        <button type="button" id="copySurveyCodeBtn" class="btn btn-outline" style="min-height:36px;padding:6px 14px;font-size:13px;" data-copy-code="<?php echo e($lastAwareness['survey_code']); ?>">
                            <?= cards_label('Copy Code') ?>
                        </button>
                    </div>
                </div>
                <p style="margin:0 0 14px;font-size:14.5px;">
                    <?= cards_label('Applicant:') ?> <strong><?php echo e((string) ($lastAwareness['full_name'] ?? '')); ?></strong>
                    <?php if (!empty($lastAwareness['mobile'])): ?>
                        <?= cards_label('· Mobile:') ?> <strong><?php echo e((string) $lastAwareness['mobile']); ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($lastAwareness['registration_category'])): ?>
                        <?= cards_label('· Category:') ?> <strong><?php echo e((string) $lastAwareness['registration_category']); ?></strong>
                    <?php endif; ?>
                    <?= cards_label('· Card PDF email queued for:') ?> <strong><?php echo e((string) ($lastAwareness['email'] ?? '')); ?></strong>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
                    <?php if (!empty($lastAwareness['pdf_path'])): ?>
                        <a href="<?php echo e('download_awareness.php?code=' . urlencode((string) $lastAwareness['survey_code']) . '&token=' . urlencode((string) ($lastAwareness['download_token'] ?? ''))); ?>" class="btn btn-primary" download>
                            <?= cards_label('Download Health Awareness Card (PDF)') ?>
                        </a>
                    <?php else: ?>
                        <button type="button" class="btn btn-primary" disabled title="<?= cards_label('PDF generation will be completed by Team B Member 4') ?>">
                            <?= cards_label('Download Health Awareness Card (PDF Pending)') ?>
                        </button>
                        <span style="font-size:13.5px;color:#047857;font-weight:600;">
                            <?= cards_label('Your digital PDF card is queued for generation and SMTP email delivery.') ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="as-panel as-panel-accent">
            <form method="post" action="process_free_registration.php" id="freeAwarenessForm" novalidate>
                <?php echo csrf_input(); ?>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">1</span> <?= cards_label('Registration Type (Who are you registering for?)') ?></h2>
                    <div class="as-field">
                        <div class="as-pills" role="radiogroup" aria-label="<?= cards_label('Registration For') ?>">
                            <label class="as-pill">
                                <input type="radio" name="registration_for" value="self" <?php echo $regFor !== 'other' ? 'checked' : ''; ?>>
                                <?= cards_label('Self (My own registration)') ?>
                            </label>
                            <label class="as-pill">
                                <input type="radio" name="registration_for" value="other" <?php echo $regFor === 'other' ? 'checked' : ''; ?>>
                                <?= cards_label('Someone Else (Registering on behalf of another person)') ?>
                            </label>
                        </div>
                    </div>

                    <div id="submitterBox" class="as-subbox <?php echo $regFor === 'other' ? '' : 'as-hidden'; ?>">
                        <h3><?= cards_label('Submitter / Representative Details') ?></h3>
                        <div class="as-grid-2">
                            <div class="as-field">
                                <label class="as-label" for="submitter_name"><?= cards_label('Your Full Name') ?> <span class="as-req">*</span></label>
                                <input class="as-input" id="submitter_name" name="submitter_name" type="text" maxlength="150"
                                       placeholder="<?= cards_label('Enter your full name') ?>"
                                       value="<?php echo e((string) ($old['submitter_name'] ?? '')); ?>">
                            </div>
                            <div class="as-field">
                                <label class="as-label" for="submitter_mobile"><?= cards_label('Your 10-Digit Mobile') ?> <span class="as-req">*</span></label>
                                <input class="as-input" id="submitter_mobile" name="submitter_mobile" type="tel" maxlength="10" inputmode="numeric" data-digits-only
                                       placeholder="<?= cards_label('10-digit mobile number') ?>"
                                       value="<?php echo e((string) ($old['submitter_mobile'] ?? '')); ?>">
                            </div>
                        </div>
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="submitter_relation"><?= cards_label('Relationship with Applicant') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="submitter_relation" name="submitter_relation" type="text" maxlength="80"
                                   placeholder="<?= cards_label('e.g. Parent, Spouse, Son, Volunteer') ?>"
                                   value="<?php echo e((string) ($old['submitter_relation'] ?? '')); ?>">
                        </div>
                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">2</span> <?= cards_label('Applicant & Address Details') ?></h2>
                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="full_name"><?= cards_label('Full Name') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="full_name" name="full_name" type="text" required maxlength="200"
                                   placeholder="<?= cards_label('Applicant full name') ?>"
                                   value="<?php echo e((string) ($old['full_name'] ?? '')); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="email"><?= cards_label('Email Address (for PDF Card)') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="email" name="email" type="email" required maxlength="190"
                                   placeholder="applicant@example.com"
                                   value="<?php echo e((string) ($old['email'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field">
                        <label class="as-label" for="short_address"><?= cards_label('Short Address') ?> <span class="as-req">*</span></label>
                        <input class="as-input" id="short_address" name="short_address" type="text" required maxlength="500"
                               placeholder="<?= cards_label('Area / Village / Taluka / House No.') ?>"
                               value="<?php echo e((string) ($old['short_address'] ?? '')); ?>">
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="district"><?= cards_label('District') ?></label>
                            <input class="as-input" id="district" name="district" type="text" maxlength="100"
                                   list="maharashtraDistrictsList" autocomplete="address-level2"
                                   placeholder="<?= cards_label('e.g. Pune') ?>"
                                   value="<?php echo e((string) ($old['district'] ?? '')); ?>">
                            <datalist id="maharashtraDistrictsList">
                                <?php foreach (cards_maharashtra_districts() as $mhDist): ?>
                                    <option value="<?php echo e($mhDist); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="district_code"><?= cards_label('District Code') ?></label>
                            <input class="as-input" id="district_code" name="district_code" type="text" maxlength="20" placeholder="<?= cards_label('e.g. PUN') ?>" style="text-transform:uppercase;"
                                   value="<?php echo e((string) ($old['district_code'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="date_of_birth"><?= cards_label('Date of Birth') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="date_of_birth" name="date_of_birth" type="date" required
                                   value="<?php echo e((string) ($old['date_of_birth'] ?? '')); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="age_display"><?= cards_label('Age (Auto-calculated)') ?></label>
                            <div class="as-age-row">
                                <input class="as-input" id="age_display" type="text" readonly placeholder="<?= cards_label('Select DOB') ?>"
                                       value="<?php echo e((string) ($old['age_display'] ?? '')); ?>">
                                <span id="ageBadge" class="as-age-badge as-hidden" aria-live="polite"></span>
                            </div>
                        </div>
                    </div>

                    <div class="as-grid-2">
                        <div class="as-field">
                            <label class="as-label" for="mobile"><?= cards_label('10-Digit Mobile Number') ?> <span class="as-req">*</span></label>
                            <input class="as-input" id="mobile" name="mobile" type="tel" required maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="<?= cards_label('10-digit mobile number') ?>"
                                   value="<?php echo e((string) ($old['mobile'] ?? '')); ?>">
                        </div>
                        <div class="as-field">
                            <label class="as-label" for="alternate_mobile"><?= cards_label('Alternate Mobile Number') ?></label>
                            <input class="as-input" id="alternate_mobile" name="alternate_mobile" type="tel" maxlength="10" inputmode="numeric" data-digits-only
                                   placeholder="<?= cards_label('Optional 10-digit number') ?>"
                                   value="<?php echo e((string) ($old['alternate_mobile'] ?? '')); ?>">
                        </div>
                    </div>

                    <div class="as-field" style="margin-top:4px;">
                        <label class="as-pill as-pill-amber">
                            <input type="checkbox" id="is_minor" name="is_minor" value="1" <?php echo $isMinorOld ? 'checked' : ''; ?>>
                            <?= cards_label('Infant / Minor Child (Below 18 Years)') ?>
                        </label>
                    </div>

                    <div id="guardianBox" class="as-subbox as-subbox-minor <?php echo $isMinorOld ? '' : 'as-hidden'; ?>">
                        <h3><?= cards_label('Parent / Guardian Details (Required for Minors)') ?></h3>
                        <div class="as-grid-2">
                            <div class="as-field">
                                <label class="as-label" for="guardian_mother"><?= cards_label('Mother Name') ?></label>
                                <input class="as-input" id="guardian_mother" name="guardian_mother" type="text" maxlength="150"
                                       value="<?php echo e((string) ($old['guardian_mother'] ?? '')); ?>">
                            </div>
                            <div class="as-field">
                                <label class="as-label" for="guardian_father"><?= cards_label('Father Name') ?></label>
                                <input class="as-input" id="guardian_father" name="guardian_father" type="text" maxlength="150"
                                       value="<?php echo e((string) ($old['guardian_father'] ?? '')); ?>">
                            </div>
                        </div>
                        <div class="as-grid-2">
                            <div class="as-field">
                                <label class="as-label" for="guardian_name"><?= cards_label('Guardian Name') ?></label>
                                <input class="as-input" id="guardian_name" name="guardian_name" type="text" maxlength="150"
                                       value="<?php echo e((string) ($old['guardian_name'] ?? '')); ?>">
                            </div>
                            <div class="as-field">
                                <label class="as-label" for="guardian_contact"><?= cards_label('Guardian Contact Number') ?></label>
                                <input class="as-input" id="guardian_contact" name="guardian_contact" type="tel" maxlength="10" inputmode="numeric" data-digits-only
                                       value="<?php echo e((string) ($old['guardian_contact'] ?? '')); ?>">
                            </div>
                        </div>
                        <div class="as-field" style="margin-bottom:0;">
                            <label class="as-label" for="guardian_relation"><?= cards_label('Relation') ?></label>
                            <select class="as-select" id="guardian_relation" name="guardian_relation">
                                <option value=""><?= cards_label('Select Relation') ?></option>
                                <?php foreach (['MOTHER', 'FATHER', 'GUARDIAN', 'OTHER'] as $rel): ?>
                                    <option value="<?php echo e($rel); ?>" <?php echo ((string) ($old['guardian_relation'] ?? '') === $rel) ? 'selected' : ''; ?>>
                                        <?= cards_label($rel) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="adultFields" class="<?php echo $isMinorOld ? 'as-hidden' : ''; ?>">
                        <div class="as-grid-2">
                            <div class="as-field">
                                <label class="as-label" for="qualification"><?= cards_label('Qualification') ?></label>
                                <select class="as-select" id="qualification" name="qualification">
                                    <option value=""><?= cards_label('Select Qualification') ?></option>
                                    <?php foreach (['BELOW SSC', '10TH PASS', '12TH PASS', 'DIPLOMA', 'ITI', 'GRADUATE', 'POST GRADUATE', 'OTHER'] as $q): ?>
                                        <option value="<?php echo e($q); ?>" <?php echo ((string) ($old['qualification'] ?? '') === $q) ? 'selected' : ''; ?>>
                                            <?= cards_label($q) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="as-field">
                                <label class="as-label" for="vehicle"><?= cards_label('Vehicle') ?></label>
                                <select class="as-select" id="vehicle" name="vehicle">
                                    <option value=""><?= cards_label('Select Vehicle') ?></option>
                                    <?php foreach (['NO VEHICLE', 'TWO WHEELER', 'THREE WHEELER', 'FOUR WHEELER', 'TWO + FOUR WHEELER', 'TWO + THREE + FOUR WHEELER'] as $v): ?>
                                        <option value="<?php echo e($v); ?>" <?php echo ((string) ($old['vehicle'] ?? '') === $v) ? 'selected' : ''; ?>>
                                            <?= cards_label($v) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="as-field">
                            <label class="as-label"><?= cards_label('Employment Status') ?></label>
                            <div class="as-pills">
                                <label class="as-pill">
                                    <input type="radio" name="employment_status" value="EMPLOYEE" <?php echo $empStatusOld === 'EMPLOYEE' ? 'checked' : ''; ?>>
                                    <?= cards_label('Employee') ?>
                                </label>
                                <label class="as-pill">
                                    <input type="radio" name="employment_status" value="UNEMPLOYED" <?php echo $empStatusOld === 'UNEMPLOYED' ? 'checked' : ''; ?>>
                                    <?= cards_label('Unemployed') ?>
                                </label>
                            </div>
                        </div>

                        <div id="unemployedBox" class="as-subbox <?php echo $empStatusOld === 'UNEMPLOYED' ? '' : 'as-hidden'; ?>">
                            <label class="as-label"><?= cards_label('If Unemployed – Interested In') ?></label>
                            <div class="as-pills">
                                <label class="as-pill">
                                    <input type="radio" name="job_interest" value="OFFICE JOB" <?php echo $jobIntOld === 'OFFICE JOB' ? 'checked' : ''; ?>>
                                    <?= cards_label('Office Job') ?>
                                </label>
                                <label class="as-pill">
                                    <input type="radio" name="job_interest" value="FIELD JOB" <?php echo $jobIntOld === 'FIELD JOB' ? 'checked' : ''; ?>>
                                    <?= cards_label('Field Job') ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="as-form-section">
                    <h2 class="as-section-heading"><span class="as-step-num">3</span> <?= cards_label('Health Survey Categories') ?></h2>

                    <div class="as-cat <?php echo in_array('Register For Free Health Awareness', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="Register For Free Health Awareness" <?php echo in_array('Register For Free Health Awareness', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('Register For Free Health Awareness') ?></span>
                        </label>
                    </div>

                    <div class="as-cat <?php echo in_array('PATIENT', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="PATIENT" <?php echo in_array('PATIENT', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('1. Patient Registration') ?></span>
                        </label>
                        <div class="as-cat-body">
                            <div class="as-field">
                                <label class="as-label" for="patient_disease"><?= cards_label('Disease / Health Problem') ?></label>
                                <input class="as-input" id="patient_disease" name="patient_disease" type="text" maxlength="200"
                                       placeholder="<?= cards_label('Describe condition or problem') ?>"
                                       value="<?php echo e((string) ($old['patient_disease'] ?? '')); ?>">
                            </div>
                            <div class="as-grid-2">
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="patient_since"><?= cards_label('Since Date') ?></label>
                                    <input class="as-input" id="patient_since" name="patient_since" type="date"
                                           value="<?php echo e((string) ($old['patient_since'] ?? '')); ?>">
                                </div>
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="patient_months"><?= cards_label('Month Count') ?></label>
                                    <input class="as-input" id="patient_months" name="patient_months" type="text" readonly
                                           value="<?php echo e((string) ($old['patient_months'] ?? '')); ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="as-cat <?php echo in_array('MONTHLY_MEDICINE', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="MONTHLY_MEDICINE" <?php echo in_array('MONTHLY_MEDICINE', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('2. Monthly Medicine Registration') ?></span>
                        </label>
                        <div class="as-cat-body">
                            <div class="as-grid-2">
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="medicine_names"><?= cards_label('Medicine Names') ?></label>
                                    <input class="as-input" id="medicine_names" name="medicine_names" type="text" maxlength="250"
                                           placeholder="<?= cards_label('Regular monthly medicines') ?>"
                                           value="<?php echo e((string) ($old['medicine_names'] ?? '')); ?>">
                                </div>
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="medicine_monthly_expense"><?= cards_label('Monthly Expense (Rs.)') ?></label>
                                    <input class="as-input" id="medicine_monthly_expense" name="medicine_monthly_expense" type="number" min="0"
                                           placeholder="<?= cards_label('e.g. 1500') ?>"
                                           value="<?php echo e((string) ($old['medicine_monthly_expense'] ?? '')); ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="as-cat <?php echo in_array('HEALTH_CHECKUP', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="HEALTH_CHECKUP" <?php echo in_array('HEALTH_CHECKUP', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('3. Health Check-up Registration') ?></span>
                        </label>
                        <div class="as-cat-body">
                            <div class="as-field">
                                <label class="as-label" for="checkup_test_name"><?= cards_label('Test Name (Write Directly)') ?></label>
                                <input class="as-input" id="checkup_test_name" name="checkup_test_name" type="text" maxlength="200"
                                       placeholder="<?= cards_label('e.g. CBC, Lipid Profile, Thyroid') ?>"
                                       value="<?php echo e((string) ($old['checkup_test_name'] ?? '')); ?>">
                            </div>
                            <div class="as-field">
                                <label class="as-label"><?= cards_label('Select Tests') ?></label>
                                <div class="as-pills">
                                    <?php foreach (['BLOOD TEST', 'SONOGRAPHY', 'X-RAY', 'OTHER'] as $test): ?>
                                        <label class="as-pill as-pill-sm">
                                            <input type="checkbox" name="checkup_tests[]" value="<?php echo e($test); ?>"
                                                <?php echo in_array($test, $checkupTests, true) ? 'checked' : ''; ?>>
                                            <?= cards_label($test) ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="checkup_other_detail"><?= cards_label('Other Test Detail') ?></label>
                                <input class="as-input" id="checkup_other_detail" name="checkup_other_detail" type="text" maxlength="200"
                                       value="<?php echo e((string) ($old['checkup_other_detail'] ?? '')); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="as-cat <?php echo in_array('OPERATION', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="OPERATION" <?php echo in_array('OPERATION', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('4. Operation Registration') ?></span>
                        </label>
                        <div class="as-cat-body">
                            <div class="as-grid-2">
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="operation_name"><?= cards_label('Operation Name') ?></label>
                                    <input class="as-input" id="operation_name" name="operation_name" type="text" maxlength="200"
                                           value="<?php echo e((string) ($old['operation_name'] ?? '')); ?>">
                                </div>
                                <div class="as-field" style="margin-bottom:0;">
                                    <label class="as-label" for="operation_hospital_note"><?= cards_label('Hospital / Doctor Note') ?></label>
                                    <input class="as-input" id="operation_hospital_note" name="operation_hospital_note" type="text" maxlength="250"
                                           value="<?php echo e((string) ($old['operation_hospital_note'] ?? '')); ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="as-cat <?php echo in_array('GENERAL_PUBLIC', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="GENERAL_PUBLIC" <?php echo in_array('GENERAL_PUBLIC', $selectedCats, true) ? 'checked' : ''; ?>>
                            <span><?= cards_label('5. General Public Registration') ?></span>
                        </label>
                        <div class="as-cat-body">
                            <div class="as-field" style="margin-bottom:0;">
                                <label class="as-label" for="general_note"><?= cards_label('Interest / Note') ?></label>
                                <input class="as-input" id="general_note" name="general_note" type="text" maxlength="250"
                                       placeholder="<?= cards_label('Health awareness topics or community notes') ?>"
                                       value="<?php echo e((string) ($old['general_note'] ?? '')); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="as-cat is-open" data-cat>
                        <label class="as-cat-head">
                            <input type="checkbox" name="categories[]" value="DOCUMENT_AVAILABILITY" checked>
                            <span><?= cards_label('6. Document Availability Registration (All 7 Documents)') ?> <span class="as-req">*</span></span>
                        </label>
                        <div class="as-cat-body">
                            <?php foreach ($requiredDocs as $docKey => $docLabel): ?>
                                <?php $docVal = strtoupper((string) ($docsOld[$docKey] ?? 'NO')); ?>
                                <div class="as-doc-row">
                                    <span><strong><?php echo cards_label($docLabel); ?></strong></span>
                                    <div class="as-pills">
                                        <label class="as-pill as-pill-sm">
                                            <input type="radio" name="docs[<?php echo e($docKey); ?>]" value="YES" <?php echo $docVal === 'YES' ? 'checked' : ''; ?>>
                                            <?= cards_label('YES') ?>
                                        </label>
                                        <label class="as-pill as-pill-sm">
                                            <input type="radio" name="docs[<?php echo e($docKey); ?>]" value="NO" <?php echo $docVal !== 'YES' ? 'checked' : ''; ?>>
                                            <?= cards_label('NO') ?>
                                        </label>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="as-disclaimer" style="margin-top:20px;" role="note">
                    <strong><?= cards_label('Disclaimer:') ?></strong> <?= cards_label('This registration is only for health awareness purposes. It is') ?>
                    <strong><?= cards_label('not a discount card') ?></strong> <?= cards_label('and does not provide health insurance, free treatment, or any guarantee of medical services.') ?>
                </div>

                <div class="as-form-actions">
                    <button type="submit" class="btn btn-primary" style="flex:1;min-width:240px;">
                        <?= cards_label('Submit Free Health Awareness Registration') ?>
                    </button>
                    <a href="index.php" class="btn btn-outline"><?= cards_label('Back to Cards') ?></a>
                </div>
            </form>
        </div>
    </div>
</section>

<script src="assets/js/cards.js" data-labels="<?= cards_js_labels() ?>" defer></script>
<script>
(function () {
    const regRadios = document.querySelectorAll('input[name="registration_for"]');
    const submitterBox = document.getElementById('submitterBox');
    const dobInput = document.getElementById('date_of_birth');
    const ageDisplay = document.getElementById('age_display');
    const ageBadge = document.getElementById('ageBadge');
    const minorCheckbox = document.getElementById('is_minor');
    const guardianBox = document.getElementById('guardianBox');
    const adultFields = document.getElementById('adultFields');
    const empRadios = document.querySelectorAll('input[name="employment_status"]');
    const unemployedBox = document.getElementById('unemployedBox');
    const sinceInput = document.getElementById('patient_since');
    const monthsInput = document.getElementById('patient_months');

    function syncRegFor() {
        const selected = document.querySelector('input[name="registration_for"]:checked');
        submitterBox.classList.toggle('as-hidden', !(selected && selected.value === 'other'));
    }

    function syncMinor() {
        const isM = minorCheckbox.checked;
        guardianBox.classList.toggle('as-hidden', !isM);
        adultFields.classList.toggle('as-hidden', isM);
    }

    function updateAge() {
        if (!dobInput.value) {
            ageDisplay.value = '';
            if (ageBadge) ageBadge.classList.add('as-hidden');
            return;
        }
        const d = new Date(dobInput.value + 'T00:00:00');
        const now = new Date();
        let age = now.getFullYear() - d.getFullYear();
        const m = now.getMonth() - d.getMonth();
        if (m < 0 || (m === 0 && now.getDate() < d.getDate())) {
            age--;
        }
        if (age < 0 || Number.isNaN(age)) {
            ageDisplay.value = '';
            if (ageBadge) ageBadge.classList.add('as-hidden');
            return;
        }
        ageDisplay.value = age + ' YEARS';
        if (ageBadge) {
            ageBadge.textContent = age + ' yrs · ' + (age < 18 ? 'Minor (<18)' : 'Adult');
            ageBadge.classList.toggle('is-minor', age < 18);
            ageBadge.classList.remove('as-hidden');
        }
        if (age < 18) {
            minorCheckbox.checked = true;
            syncMinor();
        }
    }

    function syncEmployment() {
        const selected = document.querySelector('input[name="employment_status"]:checked');
        unemployedBox.classList.toggle('as-hidden', !(selected && selected.value === 'UNEMPLOYED'));
    }

    function updateMonths() {
        if (!sinceInput.value) {
            monthsInput.value = '';
            return;
        }
        const s = new Date(sinceInput.value + 'T00:00:00');
        const now = new Date();
        let months = (now.getFullYear() - s.getFullYear()) * 12 + (now.getMonth() - s.getMonth());
        if (now.getDate() < s.getDate()) {
            months--;
        }
        monthsInput.value = Math.max(0, months) + ' MONTHS';
    }

    regRadios.forEach((r) => r.addEventListener('change', syncRegFor));
    minorCheckbox.addEventListener('change', syncMinor);
    dobInput.addEventListener('change', updateAge);
    empRadios.forEach((r) => r.addEventListener('change', syncEmployment));
    sinceInput.addEventListener('change', updateMonths);

    document.querySelectorAll('[data-cat]').forEach((cat) => {
        const cb = cat.querySelector('.as-cat-head input[type="checkbox"]');
        if (!cb) return;
        cb.addEventListener('change', () => cat.classList.toggle('is-open', cb.checked));
    });

    syncRegFor();
    syncMinor();
    syncEmployment();
    if (dobInput.value) updateAge();
    if (sinceInput.value) updateMonths();
})();
</script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
