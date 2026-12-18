<?php
/**
 * Aapla Sarthi - Authorised Vendor Registration Processor (Team F, Member 3)
 *
 * Handles POST submissions from modules/vendors/register.php (Member 2).
 *
 * Security & Architecture:
 * - Accepts POST requests only (GET/other methods redirect to register.php).
 * - Uses shared session, CSRF, escaping, and PDO helpers from config/auth.php,
 *   config/security.php, and config/db.php.
 * - Uses PRG (Post-Redirect-Get) with relative redirects only.
 * - Uses PDO prepared statements inside a transaction for duplicate checks + insert.
 * - Does NOT generate final Vendor ID or login credentials (Member 4 does that on approval).
 *
 * NOTE on vendors.vendor_code (database/schema.sql):
 * schema.sql currently defines `vendor_code VARCHAR(30) NOT NULL UNIQUE`.
 * Because Member 4 generates the official Vendor ID upon approval, this script
 * inserts a temporary unique placeholder (`PEND-<16 hex chars>`) so the NOT NULL
 * UNIQUE constraint is satisfied until Member 4 overwrites it on approval (or
 * until Team G makes vendor_code nullable).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
if (is_file(dirname(__DIR__) . '/notifications/includes/notifications_lib.php')) {
    require_once dirname(__DIR__) . '/notifications/includes/notifications_lib.php';
}
require_once __DIR__ . '/vendor_mailer.php';

/**
 * Redirect back to the vendor registration page using a relative path (PRG).
 */
function vendor_redirect_to_register(): never
{
    header('Location: register.php', true, 303);
    exit;
}

/**
 * Store a flash message in the session for register.php to display.
 *
 * Writes to both $_SESSION['vendor_flash'] (structured with field-level errors)
 * and $_SESSION['flash'] (matching the admin module's flash array convention).
 *
 * @param string            $type    'success' | 'error' | 'warning' | 'info'
 * @param string            $message Top-level summary message.
 * @param array<int,string> $errors  Optional list of validation error messages.
 */
function vendor_set_flash(string $type, string $message, array $errors = []): void
{
    start_secure_session();

    $_SESSION['vendor_flash'] = [
        'type' => $type,
        'message' => $message,
        'errors' => $errors,
    ];

    $_SESSION['flash'][] = [
        'type' => $type,
        'msg' => $message,
    ];

    // Compatibility with register.php (Member 2)
    if ($type === 'success') {
        $_SESSION['flash_success'] = $message;
    } else {
        $_SESSION['flash_error'] = $message;
        if ($errors !== []) {
            $_SESSION['form_errors'] = $errors;
        }
    }
}

function vendor_store_old_input(array $input): void
{
    start_secure_session();

    $escaped = [];
    foreach ($input as $key => $val) {
        $escaped[$key] = e($val);
    }

    $_SESSION['vendor_old'] = $escaped;

    // Compatibility with register.php (Member 2)
    $_SESSION['old_input'] = [
        'business_name'            => $input['business_name'] ?? '',
        'business_category'        => $input['business_category'] ?? '',
        'contact_person_name'      => $input['contact_person'] ?? '',
        'contact_number'           => $input['contact_number'] ?? '',
        'alternate_contact_number' => $input['alternate_number'] ?? '',
        'business_address'         => $input['address'] ?? '',
        'pincode'                  => $input['pincode'] ?? '',
        'email'                    => $input['email'] ?? '',
        'terms_accepted'           => $input['consent'] ?? '',
    ];
}

/**
 * Clear stored old form input from session after a successful submission.
 */
function vendor_clear_old_input(): void
{
    start_secure_session();
    unset($_SESSION['vendor_old']);
    unset($_SESSION['old_input']);
}

/**
 * Trim, strip null bytes, and normalize whitespace in a single-line or multi-line string.
 */
function vendor_clean_string(mixed $value, bool $allowNewlines = false): string
{
    if (!is_string($value) && !is_numeric($value)) {
        return '';
    }

    $str = str_replace("\0", '', (string) $value);
    $str = trim($str);

    if ($allowNewlines) {
        $str = str_replace(["\r\n", "\r"], "\n", $str);
        $str = preg_replace("/\n{3,}/", "\n\n", $str) ?? $str;
        return trim($str);
    }

    return preg_replace('/\s+/u', ' ', $str) ?? $str;
}

/**
 * Enforce simple session-based submission throttling to deter automated spam.
 *
 * @return bool True if request is within allowed rate limits, false if throttled.
 */
function vendor_check_submission_throttle(): bool
{
    start_secure_session();

    $now = time();
    $lastSuccess = (int) ($_SESSION['vendor_reg_last_success'] ?? 0);
    if ($lastSuccess > 0 && ($now - $lastSuccess) < 30) {
        return false;
    }

    $attempts = $_SESSION['vendor_reg_attempts'] ?? [];
    if (!is_array($attempts)) {
        $attempts = [];
    }

    // Keep only attempts from the last 5 minutes (300 seconds).
    $attempts = array_values(array_filter(
        $attempts,
        static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) <= 300
    ));

    if (count($attempts) >= 8) {
        $_SESSION['vendor_reg_attempts'] = $attempts;
        return false;
    }

    $attempts[] = $now;
    $_SESSION['vendor_reg_attempts'] = $attempts;
    return true;
}

// 1. Accept POST only.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    vendor_redirect_to_register();
}

start_secure_session();

// 2. Validate CSRF token (flash error and redirect on failure).
$submittedCsrf = $_POST['csrf_token'] ?? null;
if (!verify_csrf_token(is_string($submittedCsrf) ? $submittedCsrf : null)) {
    vendor_set_flash(
        'error',
        'Your session security token expired or is invalid. Please try submitting the form again.'
    );
    vendor_redirect_to_register();
}

// 3. Basic abuse protection: honeypot field + session submission throttle.
// Member 2 can include a hidden/off-screen field named `website` (kept empty by real users).
$honeypot = trim((string) ($_POST['website'] ?? ''));
if ($honeypot !== '') {
    error_log('[Aapla Sarthi Vendor Reg] Honeypot triggered; rejecting submission.');
    vendor_set_flash('error', 'Unable to process your submission. Please try again.');
    vendor_redirect_to_register();
}

if (!vendor_check_submission_throttle()) {
    vendor_set_flash(
        'error',
        'Too many registration attempts in a short time. Please wait a moment and try again.'
    );
    vendor_redirect_to_register();
}

// 4. Trim and sanitize all incoming fields.
// Confirm exact POST field names with Member 2's register.php.
$businessName = vendor_clean_string($_POST['business_name'] ?? '');
$businessCategory = vendor_clean_string($_POST['business_category'] ?? '');
$contactPerson = vendor_clean_string($_POST['contact_person'] ?? $_POST['contact_person_name'] ?? '');
$contactNumber = preg_replace('/\D+/', '', vendor_clean_string($_POST['contact_number'] ?? '')) ?? '';
$rawAltNumber = vendor_clean_string($_POST['alternate_number'] ?? $_POST['alternate_contact_number'] ?? '');
$alternateNumber = $rawAltNumber !== '' ? (preg_replace('/\D+/', '', $rawAltNumber) ?? '') : '';
$address = vendor_clean_string($_POST['address'] ?? $_POST['business_address'] ?? '', true);
$pincode = preg_replace('/\s+/', '', vendor_clean_string($_POST['pincode'] ?? '')) ?? '';
$email = vendor_clean_string($_POST['email'] ?? '');
$consentRaw = $_POST['consent'] ?? $_POST['terms_accepted'] ?? '';
$consentAccepted = in_array(strtolower(trim((string) $consentRaw)), ['1', 'on', 'yes', 'true'], true);

$oldInput = [
    'business_name' => $businessName,
    'business_category' => $businessCategory,
    'contact_person' => $contactPerson,
    'contact_number' => $contactNumber,
    'alternate_number' => $alternateNumber,
    'address' => $address,
    'pincode' => $pincode,
    'email' => $email,
    'consent' => $consentAccepted ? '1' : '',
];

// 5. Server-side validation (mandatory fields, formats, and max lengths).
$errors = [];

if ($businessName === '') {
    $errors[] = 'Business Name is required.';
} elseif (mb_strlen($businessName) > 200) {
    $errors[] = 'Business Name must not exceed 200 characters.';
}

if ($businessCategory === '') {
    $errors[] = 'Business Category / Subject is required.';
} elseif (mb_strlen($businessCategory) > 150) {
    $errors[] = 'Business Category / Subject must not exceed 150 characters.';
}

if ($contactPerson === '') {
    $errors[] = 'Contact Person Name is required.';
} elseif (mb_strlen($contactPerson) > 150) {
    $errors[] = 'Contact Person Name must not exceed 150 characters.';
}

if ($contactNumber === '') {
    $errors[] = 'Contact Number is required.';
} elseif (!preg_match('/^[6-9]\d{9}$/', $contactNumber)) {
    $errors[] = 'Contact Number must be a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9.';
}

if ($alternateNumber !== '' && !preg_match('/^[6-9]\d{9}$/', $alternateNumber)) {
    $errors[] = 'Alternate Contact Number must be a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9.';
}

if ($address === '') {
    $errors[] = 'Complete Business Address is required.';
} elseif (mb_strlen($address) > 1000) {
    $errors[] = 'Complete Business Address must not exceed 1000 characters.';
}

if ($pincode === '') {
    $errors[] = 'Pincode is required.';
} elseif (!preg_match('/^[1-9]\d{5}$/', $pincode)) {
    $errors[] = 'Pincode must be a valid 6-digit number and must not start with 0.';
}

if ($email !== '') {
    if (mb_strlen($email) > 190) {
        $errors[] = 'Email Address must not exceed 190 characters.';
    } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Please enter a valid Email Address.';
    }
}

if (!$consentAccepted) {
    $errors[] = 'You must accept the Terms & Consent declaration to register.';
}

if ($errors !== []) {
    vendor_store_old_input($oldInput);
    vendor_set_flash('error', 'Please correct the highlighted errors and try again.', $errors);
    vendor_redirect_to_register();
}

// 6. Duplicate check and insertion inside a single PDO transaction.
try {
    $pdo = get_db_connection();
    $pdo->beginTransaction();

    // Check for existing pending or approved vendor with the same contact number or business name.
    $dupStmt = $pdo->prepare(
        "SELECT id, contact_number, business_name, approval_status
         FROM vendors
         WHERE approval_status IN ('pending', 'approved')
           AND (
             contact_number = :contact_number
             OR LOWER(TRIM(business_name)) = LOWER(:business_name)
           )
         LIMIT 1
         FOR UPDATE"
    );
    $dupStmt->execute([
        ':contact_number' => $contactNumber,
        ':business_name' => $businessName,
    ]);
    $existing = $dupStmt->fetch();

    if ($existing !== false) {
        $pdo->rollBack();

        $dupErrors = [];
        if ((string) $existing['contact_number'] === $contactNumber) {
            $dupErrors[] = 'A vendor application or active vendor with this Contact Number already exists.';
        }
        if (mb_strtolower(trim((string) $existing['business_name'])) === mb_strtolower($businessName)) {
            $dupErrors[] = 'A vendor application or active vendor with this Business Name already exists.';
        }
        if ($dupErrors === []) {
            $dupErrors[] = 'A duplicate vendor registration already exists.';
        }

        vendor_store_old_input($oldInput);
        vendor_set_flash('error', $dupErrors[0], $dupErrors);
        vendor_redirect_to_register();
    }

    // Temporary unique code to satisfy `vendors.vendor_code VARCHAR(30) NOT NULL UNIQUE`
    // in database/schema.sql. Member 4 overwrites this with the official Vendor ID on approval.
    $tempPendingCode = 'PEND-' . strtoupper(bin2hex(random_bytes(8)));

    $insertStmt = $pdo->prepare(
        "INSERT INTO vendors (
           vendor_code,
           business_name,
           business_category,
           contact_person,
           contact_number,
           alternate_number,
           address,
           pincode,
           email,
           approval_status,
           activation_status
         ) VALUES (
           :vendor_code,
           :business_name,
           :business_category,
           :contact_person,
           :contact_number,
           :alternate_number,
           :address,
           :pincode,
           :email,
           'pending',
           'inactive'
         )"
    );

    $insertStmt->execute([
        ':vendor_code' => $tempPendingCode,
        ':business_name' => $businessName,
        ':business_category' => $businessCategory,
        ':contact_person' => $contactPerson,
        ':contact_number' => $contactNumber,
        ':alternate_number' => $alternateNumber !== '' ? $alternateNumber : null,
        ':address' => $address,
        ':pincode' => $pincode,
        ':email' => $email !== '' ? $email : null,
    ]);

    $newVendorId = (int) $pdo->lastInsertId();
    $pdo->commit();
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Handle race-condition unique constraint violations (SQLSTATE 23000) cleanly.
    if ((string) $e->getCode() === '23000') {
        vendor_store_old_input($oldInput);
        vendor_set_flash(
            'error',
            'A vendor registration with these details already exists.',
            ['A vendor registration with this Contact Number or Business Name already exists.']
        );
        vendor_redirect_to_register();
    }

    error_log('[Aapla Sarthi Vendor Reg] Database error (SQLSTATE ' . (string) $e->getCode() . '): ' . $e->getMessage());
    vendor_store_old_input($oldInput);
    vendor_set_flash(
        'error',
        'We could not submit your registration right now due to a temporary system issue. Please try again later.'
    );
    vendor_redirect_to_register();
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Aapla Sarthi Vendor Reg] Unexpected error: ' . $e->getMessage());
    vendor_store_old_input($oldInput);
    vendor_set_flash(
        'error',
        'We could not submit your registration right now due to a temporary system issue. Please try again later.'
    );
    vendor_redirect_to_register();
}

// Record audit trace & notify admins (non-blocking).
if (function_exists('log_audit')) {
    log_audit($pdo, 'vendor_registration_submitted', 'vendors', $newVendorId, 'Pending vendor application created.');
}
if (function_exists('notifications_safe_notify_admins')) {
    notifications_safe_notify_admins(
        $pdo,
        'New Vendor Application',
        sprintf('%s (%s) submitted an Authorised Vendor application (#%d).', $businessName, $pincode, $newVendorId),
        'approval',
        'vendor_application:' . $newVendorId
    );
}

// 7. Send email notifications (mail failures must NOT fail the registration).
$vendorPayload = [
    'id' => $newVendorId,
    'business_name' => $businessName,
    'business_category' => $businessCategory,
    'contact_person' => $contactPerson,
    'contact_number' => $contactNumber,
    'alternate_number' => $alternateNumber !== '' ? $alternateNumber : null,
    'address' => $address,
    'pincode' => $pincode,
    'email' => $email !== '' ? $email : null,
];

try {
    vendor_notify_admin_new_application($pdo, $vendorPayload);
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Vendor Reg] Admin notification threw exception: ' . $e->getMessage());
}

if ($email !== '') {
    try {
        vendor_send_applicant_acknowledgement($pdo, $vendorPayload);
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Vendor Reg] Applicant acknowledgement threw exception: ' . $e->getMessage());
    }
}

// 8. Clear old input, update throttle timestamp, flash success, and redirect (PRG).
vendor_clear_old_input();
$_SESSION['vendor_reg_last_success'] = time();

vendor_set_flash(
    'success',
    'Thank you! Your Authorised Vendor application has been submitted and is pending admin review.'
);
vendor_redirect_to_register();
