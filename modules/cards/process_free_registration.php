<?php
/**
 * Aapla Sarthi - Free Health Awareness Registration Processor (Team B)
 *
 * Validates CSRF, sanitizes and validates inputs, generates a unique
 * server-side survey_code, inserts into health_awareness_registrations via
 * PDO prepared statements, and triggers Member 4's PDF/email hook.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_hooks.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cards_redirect('free_registration.php');
}

require_valid_csrf();

$cleanText = static function (mixed $val): string {
    if (!is_string($val) && !is_numeric($val)) {
        return '';
    }
    $str = str_replace("\0", '', trim((string) $val));
    return preg_replace('/\s+/u', ' ', $str) ?? $str;
};

$registrationFor   = strtolower($cleanText($_POST['registration_for'] ?? 'self'));
$submitterName     = $cleanText($_POST['submitter_name'] ?? '');
$submitterMobile   = preg_replace('/\D+/', '', $cleanText($_POST['submitter_mobile'] ?? '')) ?? '';
$submitterRelation = $cleanText($_POST['submitter_relation'] ?? '');

$fullName        = $cleanText($_POST['full_name'] ?? '');
$email           = $cleanText($_POST['email'] ?? '');
$shortAddress    = $cleanText($_POST['short_address'] ?? '');
$district        = $cleanText($_POST['district'] ?? '');
$districtCode    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cleanText($_POST['district_code'] ?? '')) ?? '');
$dob             = $cleanText($_POST['date_of_birth'] ?? '');
$mobile          = preg_replace('/\D+/', '', $cleanText($_POST['mobile'] ?? '')) ?? '';
$alternateMobile = preg_replace('/\D+/', '', $cleanText($_POST['alternate_mobile'] ?? '')) ?? '';

$isMinor          = !empty($_POST['is_minor']);
$guardianMother   = $cleanText($_POST['guardian_mother'] ?? '');
$guardianFather   = $cleanText($_POST['guardian_father'] ?? '');
$guardianName     = $cleanText($_POST['guardian_name'] ?? '');
$guardianContact  = preg_replace('/\D+/', '', $cleanText($_POST['guardian_contact'] ?? '')) ?? '';
$guardianRelation = strtoupper($cleanText($_POST['guardian_relation'] ?? ''));

$qualification    = strtoupper($cleanText($_POST['qualification'] ?? ''));
$employmentStatus = strtoupper($cleanText($_POST['employment_status'] ?? ''));
$jobInterest      = strtoupper($cleanText($_POST['job_interest'] ?? ''));
$vehicle          = strtoupper($cleanText($_POST['vehicle'] ?? ''));

$allowedCategories = [
    'Register For Free Health Awareness',
    'PATIENT',
    'MONTHLY_MEDICINE',
    'HEALTH_CHECKUP',
    'OPERATION',
    'GENERAL_PUBLIC',
    'DOCUMENT_AVAILABILITY',
];
$allowedCatLookup = [];
foreach ($allowedCategories as $allowedCat) {
    $allowedCatLookup[strtoupper($allowedCat)] = $allowedCat;
}
$rawCats = is_array($_POST['categories'] ?? null) ? $_POST['categories'] : [];
$categories = [];
foreach ($rawCats as $rawCat) {
    $upperCat = strtoupper($cleanText($rawCat));
    if (isset($allowedCatLookup[$upperCat]) && !in_array($allowedCatLookup[$upperCat], $categories, true)) {
        $categories[] = $allowedCatLookup[$upperCat];
    }
}

$patientDisease = $cleanText($_POST['patient_disease'] ?? '');
$patientSince   = $cleanText($_POST['patient_since'] ?? '');
$patientMonths  = $cleanText($_POST['patient_months'] ?? '');
$medicineNames  = $cleanText($_POST['medicine_names'] ?? '');
$medicineExp    = $cleanText($_POST['medicine_monthly_expense'] ?? '');
$checkupTest    = $cleanText($_POST['checkup_test_name'] ?? '');
$rawTests       = is_array($_POST['checkup_tests'] ?? null) ? $_POST['checkup_tests'] : [];
$checkupTests   = array_values(array_map(static fn (mixed $v): string => $cleanText($v), $rawTests));
$checkupOther   = $cleanText($_POST['checkup_other_detail'] ?? '');
$operationName  = $cleanText($_POST['operation_name'] ?? '');
$operationHosp  = $cleanText($_POST['operation_hospital_note'] ?? '');
$generalNote    = $cleanText($_POST['general_note'] ?? '');

$docKeys = [
    'birth_certificate',
    'aadhaar_card',
    'pan_card',
    'election_card',
    'ration_card',
    'domicile_certificate',
    'marriage_certificate',
];
$rawDocs   = is_array($_POST['docs'] ?? null) ? $_POST['docs'] : [];
$documents = [];
$errors    = [];

foreach ($docKeys as $docKey) {
    $val = strtoupper($cleanText($rawDocs[$docKey] ?? ''));
    if (!in_array($val, ['YES', 'NO'], true)) {
        $errors[] = 'Please select YES or NO for ' . str_replace('_', ' ', $docKey) . '.';
        $val = 'NO';
    }
    $documents[$docKey] = $val;
}

if (!in_array($registrationFor, ['self', 'other'], true)) {
    $errors[] = 'Please select whether you are registering for Self or Someone Else.';
}

if ($registrationFor === 'other') {
    if ($submitterName === '') {
        $errors[] = 'Your Full Name is required when registering for someone else.';
    }
    if (!preg_match('/^[6-9]\d{9}$/', $submitterMobile)) {
        $errors[] = 'Please enter a valid 10-digit Submitter Mobile Number.';
    }
    if ($submitterRelation === '') {
        $errors[] = 'Relationship with the applicant is required when registering for someone else.';
    }
}

if ($fullName === '' || mb_strlen($fullName) > 200) {
    $errors[] = 'Applicant Full Name is required (max 200 characters).';
}

if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $errors[] = 'A valid Email Address is required to receive your Health Awareness Card PDF.';
}

if ($shortAddress === '' || mb_strlen($shortAddress) > 500) {
    $errors[] = 'Short Address is required (max 500 characters).';
}

$ageYears = null;
if ($dob === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
    $errors[] = 'A valid Date of Birth is required.';
} else {
    $dobObj = DateTimeImmutable::createFromFormat('Y-m-d', $dob);
    $today  = new DateTimeImmutable('today');
    if ($dobObj === false || $dobObj->format('Y-m-d') !== $dob || $dobObj > $today) {
        $errors[] = 'Date of Birth cannot be in the future.';
    } else {
        $ageYears = $dobObj->diff($today)->y;
        if ($ageYears < 18) {
            $isMinor = true;
        }
    }
}

if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
    $errors[] = 'Applicant Mobile Number must be a valid 10-digit Indian mobile number.';
}

if ($alternateMobile !== '' && !preg_match('/^[6-9]\d{9}$/', $alternateMobile)) {
    $errors[] = 'Alternate Mobile Number must be a valid 10-digit Indian mobile number.';
}

if ($isMinor && $guardianContact !== '' && !preg_match('/^[6-9]\d{9}$/', $guardianContact)) {
    $errors[] = 'Guardian Contact Number must be a valid 10-digit Indian mobile number.';
}

$oldInput = [
    'registration_for'         => $registrationFor,
    'submitter_name'           => $submitterName,
    'submitter_mobile'         => $submitterMobile,
    'submitter_relation'       => $submitterRelation,
    'full_name'                => $fullName,
    'email'                    => $email,
    'short_address'            => $shortAddress,
    'district'                 => $district,
    'district_code'            => $districtCode,
    'date_of_birth'            => $dob,
    'mobile'                   => $mobile,
    'alternate_mobile'         => $alternateMobile,
    'is_minor'                 => $isMinor ? '1' : '',
    'guardian_mother'          => $guardianMother,
    'guardian_father'          => $guardianFather,
    'guardian_name'            => $guardianName,
    'guardian_contact'         => $guardianContact,
    'guardian_relation'        => $guardianRelation,
    'qualification'            => $qualification,
    'employment_status'        => $employmentStatus,
    'job_interest'             => $jobInterest,
    'vehicle'                  => $vehicle,
    'categories'               => $categories,
    'patient_disease'          => $patientDisease,
    'patient_since'            => $patientSince,
    'patient_months'           => $patientMonths,
    'medicine_names'           => $medicineNames,
    'medicine_monthly_expense' => $medicineExp,
    'checkup_test_name'        => $checkupTest,
    'checkup_tests'            => $checkupTests,
    'checkup_other_detail'     => $checkupOther,
    'operation_name'           => $operationName,
    'operation_hospital_note'  => $operationHosp,
    'general_note'             => $generalNote,
    'documents'                => $documents,
];

if ($errors !== []) {
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Please fix the highlighted errors and resubmit.', $errors);
    cards_redirect('free_registration.php');
}

if ($district !== '') {
    $district = cards_resolve_maharashtra_district($district) ?? $district;
    $oldInput['district'] = $district;
}

if ($districtCode === '' && $district !== '') {
    $districtCode = cards_normalize_district_code($district);
}

$guardianDetails = $isMinor ? [
    'mother_name'      => $guardianMother,
    'father_name'      => $guardianFather,
    'guardian_name'    => $guardianName,
    'guardian_contact' => $guardianContact,
    'relation'         => $guardianRelation,
] : null;

$submittedDetails = [
    'registration_for' => $registrationFor,
    'submitter'        => $registrationFor === 'other' ? [
        'name'     => $submitterName,
        'mobile'   => $submitterMobile,
        'relation' => $submitterRelation,
    ] : null,
    'email'            => $email,
    'district'         => $district !== '' ? $district : null,
    'district_code'    => $districtCode !== '' ? $districtCode : null,
    'age_years'        => $ageYears,
    'job_interest'     => (!$isMinor && $employmentStatus === 'UNEMPLOYED') ? $jobInterest : null,
    'categories'       => $categories,
    'survey_answers'   => [
        'patient'          => ['disease' => $patientDisease, 'since' => $patientSince, 'months' => $patientMonths],
        'monthly_medicine' => ['medicines' => $medicineNames, 'monthly_expense' => $medicineExp],
        'health_checkup'   => ['test_name' => $checkupTest, 'tests' => $checkupTests, 'other_detail' => $checkupOther],
        'operation'        => ['operation_name' => $operationName, 'hospital_note' => $operationHosp],
        'general_public'   => ['note' => $generalNote],
    ],
    'documents'        => $documents,
];

try {
    $pdo = get_db_connection();

    // Generate unique server-side survey_code: AW-YYYYMMDD-XXXX
    $datePart   = date('Ymd');
    $surveyCode = '';
    $checkStmt  = $pdo->prepare('SELECT 1 FROM health_awareness_registrations WHERE survey_code = :code LIMIT 1');

    for ($attempt = 0; $attempt < 15; $attempt++) {
        $candidate = 'AW-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(2)));
        $checkStmt->execute([':code' => $candidate]);
        if ($checkStmt->fetchColumn() === false) {
            $surveyCode = $candidate;
            break;
        }
    }

    if ($surveyCode === '') {
        $surveyCode = 'AW-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    $columns = [
        'survey_code',
        'registration_category',
        'full_name',
        'date_of_birth',
        'is_minor',
        'guardian_details',
        'mobile',
        'alternate_mobile',
        'short_address',
        'qualification',
        'employment_status',
        'vehicle',
        'submitted_details',
        'status',
    ];

    $params = [
        ':survey_code'           => $surveyCode,
        ':registration_category' => mb_substr(implode(', ', $categories), 0, 100),
        ':full_name'             => $fullName,
        ':date_of_birth'         => $dob,
        ':is_minor'              => $isMinor ? 1 : 0,
        ':guardian_details'      => $guardianDetails !== null ? json_encode($guardianDetails, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
        ':mobile'                => $mobile,
        ':alternate_mobile'      => $alternateMobile !== '' ? $alternateMobile : null,
        ':short_address'         => $shortAddress,
        ':qualification'         => !$isMinor && $qualification !== '' ? $qualification : null,
        ':employment_status'     => !$isMinor && $employmentStatus !== '' ? $employmentStatus : null,
        ':vehicle'               => !$isMinor && $vehicle !== '' ? $vehicle : null,
        ':submitted_details'     => json_encode($submittedDetails, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':status'                => 'submitted',
    ];

    if (cards_table_has_column($pdo, 'health_awareness_registrations', 'registration_for')) {
        $columns[] = 'registration_for';
        $params[':registration_for'] = $registrationFor;
    }

    if (cards_table_has_column($pdo, 'health_awareness_registrations', 'district_code')) {
        $columns[] = 'district_code';
        $params[':district_code'] = $districtCode !== '' ? $districtCode : null;
    }

    $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);
    $sql = sprintf(
        'INSERT INTO health_awareness_registrations (%s) VALUES (%s)',
        implode(', ', $columns),
        implode(', ', $placeholders)
    );

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $awarenessId = (int) $pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Free Awareness] Insert error: ' . $e->getMessage());
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Unable to save your registration right now. Please try again.');
    cards_redirect('free_registration.php');
}

$hookResult = ['queued' => false, 'pdf_path' => null];
try {
    $hookResult = triggerFreeAwarenessCardPdfAndEmail($awarenessId);
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Free Awareness] PDF/Email hook error: ' . $e->getMessage());
}

if (function_exists('log_audit')) {
    log_audit(
        $pdo,
        'free_awareness_registered',
        'health_awareness_registrations',
        $awarenessId,
        'Survey code: ' . $surveyCode . ' (' . $registrationFor . ')'
    );
}

$dlToken = bin2hex(random_bytes(16));
if (!isset($_SESSION['cards_awareness_downloads']) || !is_array($_SESSION['cards_awareness_downloads'])) {
    $_SESSION['cards_awareness_downloads'] = [];
}
$_SESSION['cards_awareness_downloads'][$surveyCode] = $dlToken;

$_SESSION['cards_last_awareness'] = [
    'id'                    => $awarenessId,
    'survey_code'           => $surveyCode,
    'full_name'             => $fullName,
    'mobile'                => $mobile,
    'email'                 => $email,
    'registration_category' => mb_substr(implode(', ', $categories), 0, 100),
    'pdf_path'              => $hookResult['pdf_path'] ?? null,
    'download_token'        => $dlToken,
];

cards_set_flash(
    'success',
    'Free Health Awareness Registration completed! Your Survey Code is ' . $surveyCode . '.'
);
cards_redirect('free_registration.php');
