<?php
/**
 * Aapla Sarthi — Team F (Authorised Vendor Module)
 * Member 2: Public Vendor Registration Form & Layout
 * File: modules/vendors/register.php
 */

declare(strict_types=1);

// Load Team G's shared auth/CSRF helpers if already merged into main
$authFile = __DIR__ . '/../../config/auth.php';
if (file_exists($authFile)) {
    require_once $authFile;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Fallback CSRF token generation if Team G's csrf_input() is not present
$csrfToken = '';
if (!function_exists('csrf_input')) {
    if (function_exists('generate_csrf_token')) {
        $csrfToken = generate_csrf_token();
    } else {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        $csrfToken = (string) $_SESSION['csrf_token'];
    }
}

// Retrieve and clear PRG flash messages & old form inputs set by Member 3 (process_registration.php)
$flashSuccess = $_SESSION['flash_success'] ?? '';
$flashError   = $_SESSION['flash_error'] ?? '';
$fieldErrors  = $_SESSION['form_errors'] ?? [];
$oldInput     = $_SESSION['old_input'] ?? [];

unset(
    $_SESSION['flash_success'],
    $_SESSION['flash_error'],
    $_SESSION['form_errors'],
    $_SESSION['old_input']
);

// Helper for safe XSS-escaped output (guarded to avoid redeclaration with config/security.php)
if (!function_exists('e')) {
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

$pageTitle = 'Authorised Vendor Registration | Aapla Sarthi';

// Include shared site header (built by Team A)
$headerFile = __DIR__ . '/../../includes/header.php';
if (file_exists($headerFile)) {
    require_once $headerFile;
} else {
    // Fallback minimal header only for standalone local preview before Team A merges header.php
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>' . e($pageTitle) . '</title>'
       . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
       . '</head><body class="bg-light">';
}
?>

<style>
    :root {
        --as-royal-blue: #173A8A;
        --as-bright-yellow: #FFDF00;
        --as-white: #FFFFFF;
    }

    .vendor-reg-header {
        background-color: var(--as-royal-blue);
        color: var(--as-white);
        border-bottom: 4px solid var(--as-bright-yellow);
    }

    .btn-as-primary {
        background-color: var(--as-royal-blue);
        border-color: var(--as-royal-blue);
        color: var(--as-white);
        font-weight: 600;
    }

    .btn-as-primary:hover,
    .btn-as-primary:focus {
        background-color: #102a66;
        border-color: #102a66;
        color: var(--as-bright-yellow);
    }

    .ad-slider-slot {
        background-color: #f8f9fa;
        border: 2px dashed #c7d2e5;
        border-radius: 0.5rem;
        min-height: 110px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .required-star {
        color: #dc3545;
    }
</style>

<main class="container py-4 py-md-5">

    <!-- Dedicated, Non-Intrusive Central Advertisement Slider Container (Top Placement) -->
    <section
        id="central-ad-slider-container"
        class="mb-4"
        aria-label="Featured Advertisements"
    >
        <div class="ad-slider-slot p-3 text-center text-muted">
            <?php
            // Team A's Central Advertisement Slider can be included here once merged
            $adSliderFile = __DIR__ . '/../../includes/ad_slider.php';
            if (file_exists($adSliderFile)) {
                include $adSliderFile;
            } else {
                echo '<div><small class="text-uppercase fw-semibold d-block">Advertisement</small>'
                   . '<span>Central Advertisement Slider Slot (Non-Intrusive)</span></div>';
            }
            ?>
        </div>
    </section>

    <div class="row justify-content-center">
        <div class="col-12 col-lg-9 col-xl-8">
            <div class="card shadow-sm border-0 rounded-3 overflow-hidden">

                <!-- Card Header -->
                <div class="card-header vendor-reg-header p-4">
                    <h1 class="h3 mb-1">Authorised Vendor Registration</h1>
                    <p class="mb-0 small opacity-75">
                        Register as an Aapla Sarthi Authorised Vendor. Applications are reviewed by the Admin team before credentials are issued.
                    </p>
                </div>

                <div class="card-body p-4 p-md-5 bg-white">

                    <!-- Dedicated Session Flash Alert Containers -->
                    <div id="flash-alert-container" aria-live="polite">
                        <?php if (!empty($flashSuccess)): ?>
                            <div class="alert alert-success alert-dismissible fade show" role="alert">
                                <strong>Success:</strong> <?= e((string) $flashSuccess) ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($flashError)): ?>
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                <strong>Error:</strong> <?= e((string) $flashError) ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($fieldErrors) && is_array($fieldErrors)): ?>
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                <strong>Please fix the following errors:</strong>
                                <ul class="mb-0 mt-2">
                                    <?php foreach ($fieldErrors as $err): ?>
                                        <li><?= e((string) $err) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Vendor Registration Form (Submits to Member 3's process_registration.php) -->
                    <form
                        id="vendorRegistrationForm"
                        action="process_registration.php"
                        method="POST"
                        novalidate
                    >
                        <!-- Hidden CSRF Token -->
                        <?= function_exists('csrf_input') ? csrf_input() : '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">' ?>

                        <div class="row g-3">

                            <!-- Field 1: Business Name -->
                            <div class="col-12 col-md-6">
                                <label for="business_name" class="form-label fw-semibold">
                                    Business Name <span class="required-star">*</span>
                                </label>
                                <input
                                    type="text"
                                    class="form-control <?= isset($fieldErrors['business_name']) ? 'is-invalid' : '' ?>"
                                    id="business_name"
                                    name="business_name"
                                    value="<?= e((string) ($oldInput['business_name'] ?? '')) ?>"
                                    placeholder="e.g., Shree Ganesh Enterprises"
                                    maxlength="150"
                                    required
                                >
                                <div class="invalid-feedback">Please enter your business name.</div>
                            </div>

                            <!-- Field 2: Business Category/Subject -->
                            <div class="col-12 col-md-6">
                                <label for="business_category" class="form-label fw-semibold">
                                    Business Category / Subject <span class="required-star">*</span>
                                </label>
                                <input
                                    type="text"
                                    class="form-control <?= isset($fieldErrors['business_category']) ? 'is-invalid' : '' ?>"
                                    id="business_category"
                                    name="business_category"
                                    value="<?= e((string) ($oldInput['business_category'] ?? '')) ?>"
                                    placeholder="e.g., Retail, Pharmacy, Cyber Cafe, Insurance"
                                    maxlength="120"
                                    required
                                >
                                <div class="invalid-feedback">Please enter your business category or subject.</div>
                            </div>

                            <!-- Field 3: Contact Person Name -->
                            <div class="col-12 col-md-6">
                                <label for="contact_person_name" class="form-label fw-semibold">
                                    Contact Person Name <span class="required-star">*</span>
                                </label>
                                <input
                                    type="text"
                                    class="form-control <?= isset($fieldErrors['contact_person_name']) ? 'is-invalid' : '' ?>"
                                    id="contact_person_name"
                                    name="contact_person_name"
                                    value="<?= e((string) ($oldInput['contact_person_name'] ?? '')) ?>"
                                    placeholder="Full name of owner / contact person"
                                    maxlength="120"
                                    required
                                >
                                <div class="invalid-feedback">Please enter the contact person's name.</div>
                            </div>

                            <!-- Field 4: Contact Number -->
                            <div class="col-12 col-md-6">
                                <label for="contact_number" class="form-label fw-semibold">
                                    Contact Number <span class="required-star">*</span>
                                </label>
                                <input
                                    type="tel"
                                    class="form-control <?= isset($fieldErrors['contact_number']) ? 'is-invalid' : '' ?>"
                                    id="contact_number"
                                    name="contact_number"
                                    value="<?= e((string) ($oldInput['contact_number'] ?? '')) ?>"
                                    placeholder="10-digit mobile number"
                                    inputmode="numeric"
                                    pattern="[0-9]{10}"
                                    maxlength="10"
                                    required
                                >
                                <div class="invalid-feedback">Please enter a valid 10-digit contact number.</div>
                            </div>

                            <!-- Field 5: Alternate Contact Number (Optional) -->
                            <div class="col-12 col-md-6">
                                <label for="alternate_contact_number" class="form-label fw-semibold">
                                    Alternate Contact Number <span class="text-muted fw-normal">(Optional)</span>
                                </label>
                                <input
                                    type="tel"
                                    class="form-control <?= isset($fieldErrors['alternate_contact_number']) ? 'is-invalid' : '' ?>"
                                    id="alternate_contact_number"
                                    name="alternate_contact_number"
                                    value="<?= e((string) ($oldInput['alternate_contact_number'] ?? '')) ?>"
                                    placeholder="10-digit alternate number"
                                    inputmode="numeric"
                                    pattern="[0-9]{10}"
                                    maxlength="10"
                                >
                                <div class="invalid-feedback">If provided, alternate number must be 10 digits.</div>
                            </div>

                            <!-- Field 6: Email Address (Optional) -->
                            <div class="col-12 col-md-6">
                                <label for="email" class="form-label fw-semibold">
                                    Email Address <span class="text-muted fw-normal">(Optional)</span>
                                </label>
                                <input
                                    type="email"
                                    class="form-control <?= isset($fieldErrors['email']) ? 'is-invalid' : '' ?>"
                                    id="email"
                                    name="email"
                                    value="<?= e((string) ($oldInput['email'] ?? '')) ?>"
                                    placeholder="vendor@example.com"
                                    maxlength="150"
                                >
                                <div class="invalid-feedback">Please enter a valid email address.</div>
                            </div>

                            <!-- Field 7: Complete Business Address -->
                            <div class="col-12">
                                <label for="business_address" class="form-label fw-semibold">
                                    Complete Business Address <span class="required-star">*</span>
                                </label>
                                <textarea
                                    class="form-control <?= isset($fieldErrors['business_address']) ? 'is-invalid' : '' ?>"
                                    id="business_address"
                                    name="business_address"
                                    rows="3"
                                    placeholder="Shop/Office No., Building, Street, Landmark, City, District, State"
                                    maxlength="500"
                                    required
                                ><?= e((string) ($oldInput['business_address'] ?? '')) ?></textarea>
                                <div class="invalid-feedback">Please enter your complete business address.</div>
                            </div>

                            <!-- Field 8: Pincode -->
                            <div class="col-12 col-md-6">
                                <label for="pincode" class="form-label fw-semibold">
                                    Pincode <span class="required-star">*</span>
                                </label>
                                <input
                                    type="text"
                                    class="form-control <?= isset($fieldErrors['pincode']) ? 'is-invalid' : '' ?>"
                                    id="pincode"
                                    name="pincode"
                                    value="<?= e((string) ($oldInput['pincode'] ?? '')) ?>"
                                    placeholder="6-digit Indian PIN code"
                                    inputmode="numeric"
                                    pattern="[0-9]{6}"
                                    maxlength="6"
                                    required
                                >
                                <div class="invalid-feedback">Please enter a valid 6-digit Indian PIN code.</div>
                            </div>

                            <!-- Mandatory Terms & Consent Checkbox -->
                            <div class="col-12 mt-3">
                                <div class="form-check">
                                    <input
                                        class="form-check-input <?= isset($fieldErrors['terms_accepted']) ? 'is-invalid' : '' ?>"
                                        type="checkbox"
                                        value="1"
                                        id="terms_accepted"
                                        name="terms_accepted"
                                        <?= !empty($oldInput['terms_accepted']) ? 'checked' : '' ?>
                                        required
                                    >
                                    <label class="form-check-label small" for="terms_accepted">
                                        I confirm that the business details provided above are accurate and I agree to the
                                        <strong>Aapla Sarthi Authorised Vendor Terms &amp; Conditions</strong> and consent to verification by the Admin team.
                                        <span class="required-star">*</span>
                                    </label>
                                    <div class="invalid-feedback">
                                        You must agree to the Terms &amp; Consent before submitting your registration.
                                    </div>
                                </div>
                            </div>

                            <!-- Submit Button -->
                            <div class="col-12 mt-4 d-grid d-md-flex justify-content-md-between align-items-center gap-2">
                                <a href="login.php" class="text-decoration-none small">
                                    Already an approved vendor? Login here
                                </a>
                                <button type="submit" class="btn btn-as-primary btn-lg px-5">
                                    Submit Vendor Application
                                </button>
                            </div>

                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>
</main>

<script>
// Bootstrap client-side validation + numeric-only guard for phone & pincode
(function () {
    'use strict';

    const form = document.getElementById('vendorRegistrationForm');
    const numericIds = ['contact_number', 'alternate_contact_number', 'pincode'];

    numericIds.forEach(function (id) {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', function () {
                this.value = this.value.replace(/\D/g, '');
            });
        }
    });

    if (form) {
        form.addEventListener('submit', function (event) {
            if (!form.checkValidity()) {
                event.preventDefault();
                event.stopPropagation();
            }
            form.classList.add('was-validated');
        }, false);
    }
})();
</script>

<?php
// Include shared site footer (built by Team A)
$footerFile = __DIR__ . '/../../includes/footer.php';
if (file_exists($footerFile)) {
    require_once $footerFile;
} else {
    echo '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script></body></html>';
}