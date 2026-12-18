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
$hasCentralHeader = file_exists($headerFile);

if ($hasCentralHeader) {
    require_once $headerFile;
} else {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>' . e($pageTitle) . '</title>'
       . '</head><body>';
}

$adSliderFile = __DIR__ . '/../../includes/ad_slider.php';
$hasAdSlider  = file_exists($adSliderFile);
?>

<style>
    :root {
        --as-royal-blue: #173A8A;
        --as-bright-yellow: #FFDF00;
        --as-white: #FFFFFF;
        --as-border: #cbd5e1;
        --as-muted: #475569;
        --as-danger: #dc3545;
    }

    /* Fix spacing inside Team A's header if Bootstrap or parent styles squeeze items */
    header nav a,
    header a {
        white-space: nowrap;
    }

    .vr-page {
        box-sizing: border-box;
        max-width: 900px;
        margin: 0 auto;
        padding: <?= $hasCentralHeader ? '88px' : '28px' ?> 16px 48px;
        font-family: inherit;
    }

    .vr-page *,
    .vr-page *::before,
    .vr-page *::after {
        box-sizing: border-box;
    }

    .vr-ad-box {
        margin-bottom: 24px;
    }

    .vr-card {
        background: #ffffff;
        border-radius: 12px;
        box-shadow: 0 4px 20px rgba(15, 23, 42, 0.08);
        overflow: hidden;
        border: 1px solid #e2e8f0;
    }

    .vr-card-header {
        background-color: var(--as-royal-blue);
        color: var(--as-white);
        padding: 24px 28px;
        border-bottom: 4px solid var(--as-bright-yellow);
    }

    .vr-card-header h1 {
        margin: 0 0 6px;
        font-size: 1.65rem;
        font-weight: 700;
        color: var(--as-white);
    }

    .vr-card-header p {
        margin: 0;
        font-size: 0.92rem;
        opacity: 0.9;
    }

    .vr-card-body {
        padding: 28px;
    }

    .vr-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px 20px;
    }

    .vr-field {
        display: flex;
        flex-direction: column;
    }

    .vr-field-full {
        grid-column: 1 / -1;
    }

    .vr-label {
        font-size: 0.92rem;
        font-weight: 600;
        color: #1e293b;
        margin-bottom: 6px;
    }

    .vr-muted {
        color: var(--as-muted);
        font-weight: 400;
        font-size: 0.85rem;
    }

    .vr-req {
        color: var(--as-danger);
    }

    .vr-control {
        width: 100%;
        padding: 10px 12px;
        font-size: 0.95rem;
        line-height: 1.45;
        color: #0f172a;
        background-color: #ffffff;
        border: 1px solid var(--as-border);
        border-radius: 8px;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .vr-control:focus {
        outline: none;
        border-color: var(--as-royal-blue);
        box-shadow: 0 0 0 3px rgba(23, 58, 138, 0.14);
    }

    .vr-control.is-invalid,
    .vr-was-validated .vr-control:invalid {
        border-color: var(--as-danger);
    }

    .vr-error {
        display: none;
        margin-top: 5px;
        font-size: 0.83rem;
        color: var(--as-danger);
    }

    .vr-control.is-invalid ~ .vr-error,
    .vr-was-validated .vr-control:invalid ~ .vr-error {
        display: block;
    }

    .vr-check {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        font-size: 0.88rem;
        color: #334155;
        line-height: 1.45;
    }

    .vr-check input[type="checkbox"] {
        width: 18px;
        height: 18px;
        margin-top: 2px;
        flex-shrink: 0;
        accent-color: var(--as-royal-blue);
    }

    .vr-check .vr-error {
        margin-top: 6px;
    }

    .vr-check-wrap.is-invalid .vr-error,
    .vr-was-validated .vr-check-wrap:has(input:invalid) .vr-error {
        display: block;
    }

    .vr-actions {
        margin-top: 24px;
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
    }

    .vr-login-link {
        font-size: 0.9rem;
        color: var(--as-royal-blue);
        font-weight: 500;
        text-decoration: none;
    }

    .vr-login-link:hover {
        text-decoration: underline;
    }

    .vr-btn {
        background-color: var(--as-royal-blue);
        color: var(--as-white);
        border: none;
        border-radius: 8px;
        padding: 12px 26px;
        font-size: 0.98rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.15s ease, color 0.15s ease;
    }

    .vr-btn:hover {
        background-color: #102a66;
        color: var(--as-bright-yellow);
    }

    .vr-alert {
        padding: 14px 16px;
        border-radius: 8px;
        margin-bottom: 20px;
        font-size: 0.92rem;
    }

    .vr-alert-success {
        background-color: #dcfce7;
        color: #166534;
        border: 1px solid #86efac;
    }

    .vr-alert-danger {
        background-color: #fee2e2;
        color: #991b1b;
        border: 1px solid #fca5a5;
    }

    .vr-alert ul {
        margin: 8px 0 0;
        padding-left: 20px;
    }

    @media (max-width: 720px) {
        .vr-grid {
            grid-template-columns: 1fr;
        }

        .vr-card-body,
        .vr-card-header {
            padding: 20px;
        }

        .vr-actions {
            flex-direction: column;
            align-items: stretch;
        }

        .vr-btn {
            width: 100%;
            text-align: center;
        }
    }
</style>

<main class="vr-page">

    <?php
    if ($hasAdSlider) {
        require_once $adSliderFile;
        $adSliderHtml = '';
        if (function_exists('as_render_ad_slider')) {
            ob_start();
            as_render_ad_slider('vendor_registration');
            $adSliderHtml = trim((string) ob_get_clean());
        }
        if ($adSliderHtml !== '') {
            echo '<section id="central-ad-slider-container" class="vr-ad-box" aria-label="Featured Advertisements">'
                . $adSliderHtml
                . '</section>';
        }
    }
    ?>

    <div class="vr-card">
        <div class="vr-card-header">
            <h1>Authorised Vendor Registration</h1>
            <p>Register as an Aapla Sarthi Authorised Vendor. Applications are reviewed by the Admin team before credentials are issued.</p>
        </div>

        <div class="vr-card-body">
            <div id="flash-alert-container" aria-live="polite">
                <?php if (!empty($flashSuccess)): ?>
                    <div class="vr-alert vr-alert-success" role="alert">
                        <strong>Success:</strong> <?= e((string) $flashSuccess) ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($flashError)): ?>
                    <div class="vr-alert vr-alert-danger" role="alert">
                        <strong>Error:</strong> <?= e((string) $flashError) ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($fieldErrors) && is_array($fieldErrors)): ?>
                    <div class="vr-alert vr-alert-danger" role="alert">
                        <strong>Please fix the following errors:</strong>
                        <ul>
                            <?php foreach ($fieldErrors as $err): ?>
                                <li><?= e((string) $err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>

            <form
                id="vendorRegistrationForm"
                action="process_registration.php"
                method="POST"
                novalidate
            >
                <?= function_exists('csrf_input') ? csrf_input() : '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">' ?>

                <div class="vr-grid">
                    <div class="vr-field">
                        <label for="business_name" class="vr-label">
                            Business Name <span class="vr-req">*</span>
                        </label>
                        <input
                            type="text"
                            class="vr-control <?= isset($fieldErrors['business_name']) ? 'is-invalid' : '' ?>"
                            id="business_name"
                            name="business_name"
                            value="<?= e((string) ($oldInput['business_name'] ?? '')) ?>"
                            placeholder="e.g., Shree Ganesh Enterprises"
                            maxlength="150"
                            required
                        >
                        <div class="vr-error">Please enter your business name.</div>
                    </div>

                    <div class="vr-field">
                        <label for="business_category" class="vr-label">
                            Business Category / Subject <span class="vr-req">*</span>
                        </label>
                        <input
                            type="text"
                            class="vr-control <?= isset($fieldErrors['business_category']) ? 'is-invalid' : '' ?>"
                            id="business_category"
                            name="business_category"
                            value="<?= e((string) ($oldInput['business_category'] ?? '')) ?>"
                            placeholder="e.g., Retail, Pharmacy, Cyber Cafe, Insurance"
                            maxlength="120"
                            required
                        >
                        <div class="vr-error">Please enter your business category or subject.</div>
                    </div>

                    <div class="vr-field">
                        <label for="contact_person_name" class="vr-label">
                            Contact Person Name <span class="vr-req">*</span>
                        </label>
                        <input
                            type="text"
                            class="vr-control <?= isset($fieldErrors['contact_person_name']) ? 'is-invalid' : '' ?>"
                            id="contact_person_name"
                            name="contact_person_name"
                            value="<?= e((string) ($oldInput['contact_person_name'] ?? '')) ?>"
                            placeholder="Full name of owner / contact person"
                            maxlength="120"
                            required
                        >
                        <div class="vr-error">Please enter the contact person's name.</div>
                    </div>

                    <div class="vr-field">
                        <label for="contact_number" class="vr-label">
                            Contact Number <span class="vr-req">*</span>
                        </label>
                        <input
                            type="tel"
                            class="vr-control <?= isset($fieldErrors['contact_number']) ? 'is-invalid' : '' ?>"
                            id="contact_number"
                            name="contact_number"
                            value="<?= e((string) ($oldInput['contact_number'] ?? '')) ?>"
                            placeholder="10-digit mobile number"
                            inputmode="numeric"
                            pattern="[0-9]{10}"
                            maxlength="10"
                            required
                        >
                        <div class="vr-error">Please enter a valid 10-digit contact number.</div>
                    </div>

                    <div class="vr-field">
                        <label for="alternate_contact_number" class="vr-label">
                            Alternate Contact Number <span class="vr-muted">(Optional)</span>
                        </label>
                        <input
                            type="tel"
                            class="vr-control <?= isset($fieldErrors['alternate_contact_number']) ? 'is-invalid' : '' ?>"
                            id="alternate_contact_number"
                            name="alternate_contact_number"
                            value="<?= e((string) ($oldInput['alternate_contact_number'] ?? '')) ?>"
                            placeholder="10-digit alternate number"
                            inputmode="numeric"
                            pattern="[0-9]{10}"
                            maxlength="10"
                        >
                        <div class="vr-error">If provided, alternate number must be 10 digits.</div>
                    </div>

                    <div class="vr-field">
                        <label for="email" class="vr-label">
                            Email Address <span class="vr-req">*</span>
                        </label>
                        <input
                            type="email"
                            class="vr-control <?= isset($fieldErrors['email']) ? 'is-invalid' : '' ?>"
                            id="email"
                            name="email"
                            value="<?= e((string) ($oldInput['email'] ?? '')) ?>"
                            placeholder="vendor@example.com"
                            maxlength="150"
                            required
                        >
                        <div class="vr-error">Please enter a valid email address.</div>
                    </div>

                    <div class="vr-field vr-field-full">
                        <label for="business_address" class="vr-label">
                            Complete Business Address <span class="vr-req">*</span>
                        </label>
                        <textarea
                            class="vr-control <?= isset($fieldErrors['business_address']) ? 'is-invalid' : '' ?>"
                            id="business_address"
                            name="business_address"
                            rows="3"
                            placeholder="Shop/Office No., Building, Street, Landmark, City, District, State"
                            maxlength="500"
                            required
                        ><?= e((string) ($oldInput['business_address'] ?? '')) ?></textarea>
                        <div class="vr-error">Please enter your complete business address.</div>
                    </div>

                    <div class="vr-field">
                        <label for="pincode" class="vr-label">
                            Pincode <span class="vr-req">*</span>
                        </label>
                        <input
                            type="text"
                            class="vr-control <?= isset($fieldErrors['pincode']) ? 'is-invalid' : '' ?>"
                            id="pincode"
                            name="pincode"
                            value="<?= e((string) ($oldInput['pincode'] ?? '')) ?>"
                            placeholder="6-digit Indian PIN code"
                            inputmode="numeric"
                            pattern="[0-9]{6}"
                            maxlength="6"
                            required
                        >
                        <div class="vr-error">Please enter a valid 6-digit Indian PIN code.</div>
                    </div>

                    <div class="vr-field vr-field-full vr-check-wrap <?= isset($fieldErrors['terms_accepted']) ? 'is-invalid' : '' ?>">
                        <label class="vr-check" for="terms_accepted">
                            <input
                                type="checkbox"
                                value="1"
                                id="terms_accepted"
                                name="terms_accepted"
                                <?= !empty($oldInput['terms_accepted']) ? 'checked' : '' ?>
                                required
                            >
                            <span>
                                I confirm that the business details provided above are accurate and I agree to the
                                <strong>Aapla Sarthi Authorised Vendor Terms &amp; Conditions</strong> and consent to verification by the Admin team.
                                <span class="vr-req">*</span>
                            </span>
                        </label>
                        <div class="vr-error">
                            You must agree to the Terms &amp; Consent before submitting your registration.
                        </div>
                    </div>
                </div>

                <div class="vr-actions">
                    <a href="login.php" class="vr-login-link">
                        Already an approved vendor? Login here
                    </a>
                    <button type="submit" class="vr-btn">
                        Submit Vendor Application
                    </button>
                </div>
            </form>
        </div>
    </div>
</main>

<script>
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
            form.classList.add('vr-was-validated');
        }, false);
    }
})();
</script>

<?php
$footerFile = __DIR__ . '/../../includes/footer.php';
if (file_exists($footerFile)) {
    require_once $footerFile;
} else {
    echo '</body></html>';
}