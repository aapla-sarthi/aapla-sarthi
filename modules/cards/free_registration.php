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
$pageTitle = 'Free Health Awareness Registration';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<style>
.aw-wrap{max-width:860px;margin:0 auto}
.aw-notice{background:#fff8e1;border:1.5px solid #f59e0b;border-left:5px solid #d97706;color:#78350f;padding:1rem 1.15rem;border-radius:12px;font-size:.94rem;line-height:1.55;margin-bottom:1.25rem}
.aw-card{background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:1.75rem;box-shadow:0 8px 24px rgba(23,58,138,.08)}
.aw-grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
@media(max-width:640px){.aw-grid{grid-template-columns:1fr}}
.aw-field{margin-bottom:.95rem}
.aw-label{display:block;font-weight:700;font-size:.88rem;color:#1e293b;margin-bottom:.35rem}
.aw-input,.aw-select{width:100%;padding:.72rem .85rem;border:1.5px solid #cbd5e1;border-radius:10px;font-size:.96rem;background:#f8fafc;color:#0f172a}
.aw-input:focus,.aw-select:focus{outline:none;border-color:#173A8A;background:#fff}
.aw-pills{display:flex;flex-wrap:wrap;gap:.65rem}
.aw-pill{display:inline-flex;align-items:center;gap:.4rem;background:#f1f5f9;border:1.5px solid #cbd5e1;padding:.5rem .9rem;border-radius:999px;font-size:.88rem;font-weight:700;cursor:pointer;color:#1e293b}
.aw-subbox{background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:12px;padding:1rem;margin:.75rem 0 1rem}
.aw-minor{background:#fffbeb;border-color:#f59e0b}
.aw-cat{border:1.5px solid #e2e8f0;border-radius:12px;padding:.9rem 1rem;margin-bottom:.75rem;background:#f8fafc}
.aw-cat.is-open{border-color:#173A8A;background:#fff}
.aw-cat-head{display:flex;align-items:center;gap:.6rem;font-weight:700;color:#173A8A;cursor:pointer}
.aw-cat-body{display:none;margin-top:.85rem;padding-top:.85rem;border-top:1px solid #e2e8f0}
.aw-cat.is-open .aw-cat-body{display:block}
.aw-doc-row{display:flex;justify-content:space-between;align-items:center;gap:.75rem;padding:.55rem 0;border-bottom:1px solid #e2e8f0;font-size:.92rem}
.aw-doc-row:last-child{border-bottom:none}
.aw-hidden{display:none!important}
.aw-confirm{background:#ecfdf5;border:1.5px solid #10b981;border-radius:16px;padding:1.5rem;margin-bottom:1.5rem;color:#065f46}
</style>

<section class="section">
    <div class="container aw-wrap">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <span style="display:inline-block;background:#e6f7ee;color:#0a7d3e;font-weight:700;font-size:.8rem;padding:.35rem .85rem;border-radius:999px;margin-bottom:.5rem;">
                Free Public Health Awareness
            </span>
            <h1 style="margin:0 0 .35rem;color:#173A8A;">Aapla Sarthi &ndash; Free Health Awareness Registration</h1>
            <p style="margin:0;color:#475569;">Register Free | Stay Aware | Stay Healthy</p>
        </div>

        <div class="aw-notice" role="note">
            <strong>Important Notice:</strong> This registration is only for health awareness purposes. It does not provide health insurance, free treatment, or any guarantee of medical services.
        </div>

        <?php foreach ($flashes as $flash): ?>
            <?php
            $isErr  = $flash['type'] === 'error';
            $bg     = $isErr ? '#fef2f2' : '#ecfdf5';
            $border = $isErr ? '#fecaca' : '#a7f3d0';
            $color  = $isErr ? '#991b1b' : '#065f46';
            ?>
            <div role="alert" style="background:<?php echo $bg; ?>;border:1px solid <?php echo $border; ?>;color:<?php echo $color; ?>;padding:1rem 1.15rem;border-radius:12px;margin-bottom:1.25rem;">
                <strong><?php echo e($flash['message']); ?></strong>
                <?php if (!empty($flash['errors'])): ?>
                    <ul style="margin:.5rem 0 0 1.25rem;padding:0;">
                        <?php foreach ($flash['errors'] as $err): ?>
                            <li><?php echo e($err); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (is_array($lastAwareness) && !empty($lastAwareness['survey_code'])): ?>
            <div class="aw-confirm" role="status">
                <h2 style="margin:0 0 .4rem;color:#065f46;font-size:1.25rem;">Registration Submitted Successfully</h2>
                <p style="margin:0 0 .75rem;">
                    Your Survey Code: <strong style="font-size:1.1rem;"><?php echo e($lastAwareness['survey_code']); ?></strong>
                </p>
                <p style="margin:0 0 1rem;font-size:.94rem;">
                    Applicant: <strong><?php echo e((string) ($lastAwareness['full_name'] ?? '')); ?></strong>
                    &middot; Card PDF email queued for: <strong><?php echo e((string) ($lastAwareness['email'] ?? '')); ?></strong>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;">
                    <?php if (!empty($lastAwareness['pdf_path'])): ?>
                        <a href="<?php echo e($basePath . ltrim((string) $lastAwareness['pdf_path'], '/')); ?>" class="btn btn-primary" download>
                            Download Health Awareness Card (PDF)
                        </a>
                    <?php else: ?>
                        <button type="button" class="btn btn-primary" disabled title="PDF generation will be completed by Team B Member 4">
                            Download Health Awareness Card (PDF Pending)
                        </button>
                        <span style="font-size:.86rem;color:#047857;">
                            Your digital PDF card is queued for generation and SMTP email delivery.
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="aw-card">
            <form method="post" action="process_free_registration.php" id="freeAwarenessForm" novalidate>
                <?php echo csrf_input(); ?>

                <h2 style="margin:0 0 .75rem;color:#173A8A;font-size:1.15rem;">1. Who are you registering for?</h2>
                <div class="aw-field">
                    <div class="aw-pills" role="radiogroup" aria-label="Registration For">
                        <label class="aw-pill">
                            <input type="radio" name="registration_for" value="self" <?php echo $regFor !== 'other' ? 'checked' : ''; ?>>
                            Self (My own registration)
                        </label>
                        <label class="aw-pill">
                            <input type="radio" name="registration_for" value="other" <?php echo $regFor === 'other' ? 'checked' : ''; ?>>
                            Someone Else (Registering on behalf of another person)
                        </label>
                    </div>
                </div>

                <div id="submitterBox" class="aw-subbox <?php echo $regFor === 'other' ? '' : 'aw-hidden'; ?>">
                    <h3 style="margin:0 0 .75rem;color:#173A8A;font-size:1rem;">Submitter / Representative Details</h3>
                    <div class="aw-grid">
                        <div class="aw-field">
                            <label class="aw-label" for="submitter_name">Your Full Name *</label>
                            <input class="aw-input" id="submitter_name" name="submitter_name" type="text" maxlength="150"
                                   value="<?php echo e((string) ($old['submitter_name'] ?? '')); ?>">
                        </div>
                        <div class="aw-field">
                            <label class="aw-label" for="submitter_mobile">Your 10-Digit Mobile *</label>
                            <input class="aw-input" id="submitter_mobile" name="submitter_mobile" type="tel" maxlength="10" inputmode="numeric"
                                   value="<?php echo e((string) ($old['submitter_mobile'] ?? '')); ?>">
                        </div>
                    </div>
                    <div class="aw-field" style="margin-bottom:0;">
                        <label class="aw-label" for="submitter_relation">Relationship with Applicant *</label>
                        <input class="aw-input" id="submitter_relation" name="submitter_relation" type="text" maxlength="80"
                               placeholder="e.g. Parent, Spouse, Son, Volunteer"
                               value="<?php echo e((string) ($old['submitter_relation'] ?? '')); ?>">
                    </div>
                </div>

                <h2 style="margin:1.25rem 0 .75rem;color:#173A8A;font-size:1.15rem;">2. Applicant Information</h2>
                <div class="aw-grid">
                    <div class="aw-field">
                        <label class="aw-label" for="full_name">Full Name *</label>
                        <input class="aw-input" id="full_name" name="full_name" type="text" required maxlength="200"
                               value="<?php echo e((string) ($old['full_name'] ?? '')); ?>">
                    </div>
                    <div class="aw-field">
                        <label class="aw-label" for="email">Email Address (for PDF Card) *</label>
                        <input class="aw-input" id="email" name="email" type="email" required maxlength="190"
                               value="<?php echo e((string) ($old['email'] ?? '')); ?>">
                    </div>
                </div>

                <div class="aw-field">
                    <label class="aw-label" for="short_address">Short Address *</label>
                    <input class="aw-input" id="short_address" name="short_address" type="text" required maxlength="500"
                           value="<?php echo e((string) ($old['short_address'] ?? '')); ?>">
                </div>

                <div class="aw-grid">
                    <div class="aw-field">
                        <label class="aw-label" for="district">District</label>
                        <input class="aw-input" id="district" name="district" type="text" maxlength="100" placeholder="e.g. Pune"
                               value="<?php echo e((string) ($old['district'] ?? '')); ?>">
                    </div>
                    <div class="aw-field">
                        <label class="aw-label" for="district_code">District Code</label>
                        <input class="aw-input" id="district_code" name="district_code" type="text" maxlength="20" placeholder="e.g. PUN"
                               value="<?php echo e((string) ($old['district_code'] ?? '')); ?>">
                    </div>
                </div>

                <div class="aw-grid">
                    <div class="aw-field">
                        <label class="aw-label" for="date_of_birth">Date of Birth *</label>
                        <input class="aw-input" id="date_of_birth" name="date_of_birth" type="date" required
                               value="<?php echo e((string) ($old['date_of_birth'] ?? '')); ?>">
                    </div>
                    <div class="aw-field">
                        <label class="aw-label" for="age_display">Age (Auto-calculated)</label>
                        <input class="aw-input" id="age_display" type="text" readonly
                               value="<?php echo e((string) ($old['age_display'] ?? '')); ?>">
                    </div>
                </div>

                <div class="aw-grid">
                    <div class="aw-field">
                        <label class="aw-label" for="mobile">10-Digit Mobile Number *</label>
                        <input class="aw-input" id="mobile" name="mobile" type="tel" required maxlength="10" inputmode="numeric"
                               value="<?php echo e((string) ($old['mobile'] ?? '')); ?>">
                    </div>
                    <div class="aw-field">
                        <label class="aw-label" for="alternate_mobile">Alternate Mobile Number</label>
                        <input class="aw-input" id="alternate_mobile" name="alternate_mobile" type="tel" maxlength="10" inputmode="numeric"
                               value="<?php echo e((string) ($old['alternate_mobile'] ?? '')); ?>">
                    </div>
                </div>

                <div class="aw-field" style="margin-top:.5rem;">
                    <label class="aw-pill" style="background:#fffbeb;border-color:#f59e0b;">
                        <input type="checkbox" id="is_minor" name="is_minor" value="1" <?php echo $isMinorOld ? 'checked' : ''; ?>>
                        Infant / Minor Child (Below 18 Years)
                    </label>
                </div>

                <div id="guardianBox" class="aw-subbox aw-minor <?php echo $isMinorOld ? '' : 'aw-hidden'; ?>">
                    <h3 style="margin:0 0 .75rem;color:#92400e;font-size:1rem;">Parent / Guardian Details (Required for Minors)</h3>
                    <div class="aw-grid">
                        <div class="aw-field">
                            <label class="aw-label" for="guardian_mother">Mother Name</label>
                            <input class="aw-input" id="guardian_mother" name="guardian_mother" type="text" maxlength="150"
                                   value="<?php echo e((string) ($old['guardian_mother'] ?? '')); ?>">
                        </div>
                        <div class="aw-field">
                            <label class="aw-label" for="guardian_father">Father Name</label>
                            <input class="aw-input" id="guardian_father" name="guardian_father" type="text" maxlength="150"
                                   value="<?php echo e((string) ($old['guardian_father'] ?? '')); ?>">
                        </div>
                    </div>
                    <div class="aw-grid">
                        <div class="aw-field">
                            <label class="aw-label" for="guardian_name">Guardian Name</label>
                            <input class="aw-input" id="guardian_name" name="guardian_name" type="text" maxlength="150"
                                   value="<?php echo e((string) ($old['guardian_name'] ?? '')); ?>">
                        </div>
                        <div class="aw-field">
                            <label class="aw-label" for="guardian_contact">Guardian Contact Number</label>
                            <input class="aw-input" id="guardian_contact" name="guardian_contact" type="tel" maxlength="10" inputmode="numeric"
                                   value="<?php echo e((string) ($old['guardian_contact'] ?? '')); ?>">
                        </div>
                    </div>
                    <div class="aw-field" style="margin-bottom:0;">
                        <label class="aw-label" for="guardian_relation">Relation</label>
                        <select class="aw-select" id="guardian_relation" name="guardian_relation">
                            <option value="">Select Relation</option>
                            <?php foreach (['MOTHER', 'FATHER', 'GUARDIAN', 'OTHER'] as $rel): ?>
                                <option value="<?php echo e($rel); ?>" <?php echo ((string) ($old['guardian_relation'] ?? '') === $rel) ? 'selected' : ''; ?>>
                                    <?php echo e($rel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div id="adultFields" class="<?php echo $isMinorOld ? 'aw-hidden' : ''; ?>">
                    <div class="aw-grid">
                        <div class="aw-field">
                            <label class="aw-label" for="qualification">Qualification</label>
                            <select class="aw-select" id="qualification" name="qualification">
                                <option value="">Select Qualification</option>
                                <?php foreach (['BELOW SSC', '10TH PASS', '12TH PASS', 'DIPLOMA', 'ITI', 'GRADUATE', 'POST GRADUATE', 'OTHER'] as $q): ?>
                                    <option value="<?php echo e($q); ?>" <?php echo ((string) ($old['qualification'] ?? '') === $q) ? 'selected' : ''; ?>>
                                        <?php echo e($q); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="aw-field">
                            <label class="aw-label" for="vehicle">Vehicle</label>
                            <select class="aw-select" id="vehicle" name="vehicle">
                                <option value="">Select Vehicle</option>
                                <?php foreach (['NO VEHICLE', 'TWO WHEELER', 'THREE WHEELER', 'FOUR WHEELER', 'TWO + FOUR WHEELER', 'TWO + THREE + FOUR WHEELER'] as $v): ?>
                                    <option value="<?php echo e($v); ?>" <?php echo ((string) ($old['vehicle'] ?? '') === $v) ? 'selected' : ''; ?>>
                                        <?php echo e($v); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="aw-field">
                        <label class="aw-label">Employment Status</label>
                        <div class="aw-pills">
                            <label class="aw-pill">
                                <input type="radio" name="employment_status" value="EMPLOYEE" <?php echo $empStatusOld === 'EMPLOYEE' ? 'checked' : ''; ?>>
                                Employee
                            </label>
                            <label class="aw-pill">
                                <input type="radio" name="employment_status" value="UNEMPLOYED" <?php echo $empStatusOld === 'UNEMPLOYED' ? 'checked' : ''; ?>>
                                Unemployed
                            </label>
                        </div>
                    </div>

                    <div id="unemployedBox" class="aw-subbox <?php echo $empStatusOld === 'UNEMPLOYED' ? '' : 'aw-hidden'; ?>">
                        <label class="aw-label">If Unemployed &ndash; Interested In</label>
                        <div class="aw-pills">
                            <label class="aw-pill">
                                <input type="radio" name="job_interest" value="OFFICE JOB" <?php echo $jobIntOld === 'OFFICE JOB' ? 'checked' : ''; ?>>
                                Office Job
                            </label>
                            <label class="aw-pill">
                                <input type="radio" name="job_interest" value="FIELD JOB" <?php echo $jobIntOld === 'FIELD JOB' ? 'checked' : ''; ?>>
                                Field Job
                            </label>
                        </div>
                    </div>
                </div>

                <h2 style="margin:1.25rem 0 .75rem;color:#173A8A;font-size:1.15rem;">3. Survey Categories &amp; Document Availability</h2>

                <div class="aw-cat <?php echo in_array('PATIENT', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="PATIENT" <?php echo in_array('PATIENT', $selectedCats, true) ? 'checked' : ''; ?>>
                        1. Patient Registration
                    </label>
                    <div class="aw-cat-body">
                        <div class="aw-field">
                            <label class="aw-label" for="patient_disease">Disease / Health Problem</label>
                            <input class="aw-input" id="patient_disease" name="patient_disease" type="text" maxlength="200"
                                   value="<?php echo e((string) ($old['patient_disease'] ?? '')); ?>">
                        </div>
                        <div class="aw-grid">
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="patient_since">Since Date</label>
                                <input class="aw-input" id="patient_since" name="patient_since" type="date"
                                       value="<?php echo e((string) ($old['patient_since'] ?? '')); ?>">
                            </div>
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="patient_months">Month Count</label>
                                <input class="aw-input" id="patient_months" name="patient_months" type="text" readonly
                                       value="<?php echo e((string) ($old['patient_months'] ?? '')); ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="aw-cat <?php echo in_array('MONTHLY_MEDICINE', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="MONTHLY_MEDICINE" <?php echo in_array('MONTHLY_MEDICINE', $selectedCats, true) ? 'checked' : ''; ?>>
                        2. Monthly Medicine Registration
                    </label>
                    <div class="aw-cat-body">
                        <div class="aw-grid">
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="medicine_names">Medicine Names</label>
                                <input class="aw-input" id="medicine_names" name="medicine_names" type="text" maxlength="250"
                                       value="<?php echo e((string) ($old['medicine_names'] ?? '')); ?>">
                            </div>
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="medicine_monthly_expense">Monthly Expense (Rs.)</label>
                                <input class="aw-input" id="medicine_monthly_expense" name="medicine_monthly_expense" type="number" min="0"
                                       value="<?php echo e((string) ($old['medicine_monthly_expense'] ?? '')); ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="aw-cat <?php echo in_array('HEALTH_CHECKUP', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="HEALTH_CHECKUP" <?php echo in_array('HEALTH_CHECKUP', $selectedCats, true) ? 'checked' : ''; ?>>
                        3. Health Check-up Registration
                    </label>
                    <div class="aw-cat-body">
                        <div class="aw-field">
                            <label class="aw-label" for="checkup_test_name">Test Name (Write Directly)</label>
                            <input class="aw-input" id="checkup_test_name" name="checkup_test_name" type="text" maxlength="200"
                                   value="<?php echo e((string) ($old['checkup_test_name'] ?? '')); ?>">
                        </div>
                        <div class="aw-field">
                            <label class="aw-label">Select Tests</label>
                            <div class="aw-pills">
                                <?php foreach (['BLOOD TEST', 'SONOGRAPHY', 'X-RAY', 'OTHER'] as $test): ?>
                                    <label class="aw-pill">
                                        <input type="checkbox" name="checkup_tests[]" value="<?php echo e($test); ?>"
                                            <?php echo in_array($test, $checkupTests, true) ? 'checked' : ''; ?>>
                                        <?php echo e($test); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="aw-field" style="margin-bottom:0;">
                            <label class="aw-label" for="checkup_other_detail">Other Test Detail</label>
                            <input class="aw-input" id="checkup_other_detail" name="checkup_other_detail" type="text" maxlength="200"
                                   value="<?php echo e((string) ($old['checkup_other_detail'] ?? '')); ?>">
                        </div>
                    </div>
                </div>

                <div class="aw-cat <?php echo in_array('OPERATION', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="OPERATION" <?php echo in_array('OPERATION', $selectedCats, true) ? 'checked' : ''; ?>>
                        4. Operation Registration
                    </label>
                    <div class="aw-cat-body">
                        <div class="aw-grid">
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="operation_name">Operation Name</label>
                                <input class="aw-input" id="operation_name" name="operation_name" type="text" maxlength="200"
                                       value="<?php echo e((string) ($old['operation_name'] ?? '')); ?>">
                            </div>
                            <div class="aw-field" style="margin-bottom:0;">
                                <label class="aw-label" for="operation_hospital_note">Hospital / Doctor Note</label>
                                <input class="aw-input" id="operation_hospital_note" name="operation_hospital_note" type="text" maxlength="250"
                                       value="<?php echo e((string) ($old['operation_hospital_note'] ?? '')); ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="aw-cat <?php echo in_array('GENERAL_PUBLIC', $selectedCats, true) ? 'is-open' : ''; ?>" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="GENERAL_PUBLIC" <?php echo in_array('GENERAL_PUBLIC', $selectedCats, true) ? 'checked' : ''; ?>>
                        5. General Public Registration
                    </label>
                    <div class="aw-cat-body">
                        <div class="aw-field" style="margin-bottom:0;">
                            <label class="aw-label" for="general_note">Interest / Note</label>
                            <input class="aw-input" id="general_note" name="general_note" type="text" maxlength="250"
                                   value="<?php echo e((string) ($old['general_note'] ?? '')); ?>">
                        </div>
                    </div>
                </div>

                <div class="aw-cat is-open" data-cat>
                    <label class="aw-cat-head">
                        <input type="checkbox" name="categories[]" value="DOCUMENT_AVAILABILITY" checked>
                        6. Document Availability Registration (All 7 Documents) *
                    </label>
                    <div class="aw-cat-body">
                        <?php foreach ($requiredDocs as $docKey => $docLabel): ?>
                            <?php $docVal = strtoupper((string) ($docsOld[$docKey] ?? 'NO')); ?>
                            <div class="aw-doc-row">
                                <span><strong><?php echo e($docLabel); ?></strong></span>
                                <div class="aw-pills">
                                    <label class="aw-pill" style="padding:.3rem .75rem;">
                                        <input type="radio" name="docs[<?php echo e($docKey); ?>]" value="YES" <?php echo $docVal === 'YES' ? 'checked' : ''; ?>>
                                        YES
                                    </label>
                                    <label class="aw-pill" style="padding:.3rem .75rem;">
                                        <input type="radio" name="docs[<?php echo e($docKey); ?>]" value="NO" <?php echo $docVal !== 'YES' ? 'checked' : ''; ?>>
                                        NO
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="aw-notice" style="margin-top:1.25rem;" role="note">
                    <strong>Disclaimer:</strong> This registration is only for health awareness purposes. It does not provide health insurance, free treatment, or any guarantee of medical services.
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:.75rem;margin-top:1rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;min-width:220px;padding:.9rem 1.25rem;font-size:1rem;">
                        Submit Free Health Awareness Registration
                    </button>
                    <a href="index.php" class="btn btn-outline">Back to Cards</a>
                </div>
            </form>
        </div>
    </div>
</section>

<script>
(function () {
    const regRadios = document.querySelectorAll('input[name="registration_for"]');
    const submitterBox = document.getElementById('submitterBox');
    const dobInput = document.getElementById('date_of_birth');
    const ageDisplay = document.getElementById('age_display');
    const minorCheckbox = document.getElementById('is_minor');
    const guardianBox = document.getElementById('guardianBox');
    const adultFields = document.getElementById('adultFields');
    const empRadios = document.querySelectorAll('input[name="employment_status"]');
    const unemployedBox = document.getElementById('unemployedBox');
    const sinceInput = document.getElementById('patient_since');
    const monthsInput = document.getElementById('patient_months');

    function syncRegFor() {
        const selected = document.querySelector('input[name="registration_for"]:checked');
        submitterBox.classList.toggle('aw-hidden', !(selected && selected.value === 'other'));
    }

    function syncMinor() {
        const isM = minorCheckbox.checked;
        guardianBox.classList.toggle('aw-hidden', !isM);
        adultFields.classList.toggle('aw-hidden', isM);
    }

    function updateAge() {
        if (!dobInput.value) {
            ageDisplay.value = '';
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
            return;
        }
        ageDisplay.value = age + ' YEARS';
        if (age < 18) {
            minorCheckbox.checked = true;
            syncMinor();
        }
    }

    function syncEmployment() {
        const selected = document.querySelector('input[name="employment_status"]:checked');
        unemployedBox.classList.toggle('aw-hidden', !(selected && selected.value === 'UNEMPLOYED'));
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
        const cb = cat.querySelector('.aw-cat-head input[type="checkbox"]');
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
