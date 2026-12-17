<?php
/**
 * Request New Tie-up Page
 *
 * Allows visitors and members to request a new business tie-up in their area.
 * Uses Team A's shared header/footer/styles and Team G's shared DB, CSRF, and audit helpers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../includes/tie_up_lib.php';

start_secure_session();

$redirectSelf = static function (string $query = ''): void {
    header('Location: tie_up.php' . $query, true, 303);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_valid_csrf();

    $rawInput = [
        'requester_name'    => (string) ($_POST['requester_name'] ?? ''),
        'mobile'            => (string) ($_POST['mobile'] ?? ''),
        'area_pincode'      => (string) ($_POST['area_pincode'] ?? ''),
        'business_category' => (string) ($_POST['business_category'] ?? ''),
        'business_name'     => (string) ($_POST['business_name'] ?? ''),
        'suggestions'       => (string) ($_POST['suggestions'] ?? ''),
    ];

    $submissionToken = (string) ($_POST['submission_token'] ?? '');
    if (!tie_up_consume_form_token($submissionToken)) {
        $_SESSION['tie_up_error_msg'] = 'This form was already submitted or your session expired. Please submit again.';
        $_SESSION['tie_up_old'] = $rawInput;
        $redirectSelf();
    }

    [$clean, $errors] = tie_up_validate_request($rawInput);
    if ($errors) {
        $_SESSION['tie_up_error_msg'] = 'Please check the highlighted fields and try again.';
        $_SESSION['tie_up_errors'] = $errors;
        $_SESSION['tie_up_old'] = $rawInput;
        $redirectSelf();
    }

    try {
        $pdo = get_db_connection();
        if (!tie_up_table_exists($pdo)) {
            throw new RuntimeException('Tie-up request service is being set up. Please try again later.');
        }

        $created = tie_up_create_request($pdo, $clean, $submissionToken);
        $_SESSION['tie_up_submitted'] = [
            'request_reference' => $created['request_reference'],
            'business_category' => (string) $clean['business_category'],
            'area_pincode'      => (string) $clean['area_pincode'],
        ];
        $redirectSelf('?submitted=1');
    } catch (RuntimeException $ex) {
        $_SESSION['tie_up_error_msg'] = $ex->getMessage();
        $_SESSION['tie_up_old'] = $rawInput;
        $redirectSelf();
    } catch (Throwable $ex) {
        error_log('[Aapla Sarthi Tie-up] Submission failed: ' . $ex->getMessage());
        $_SESSION['tie_up_error_msg'] = 'Unable to submit your request right now. Please try again later.';
        $_SESSION['tie_up_old'] = $rawInput;
        $redirectSelf();
    }
}

$submitted = null;
if (($_GET['submitted'] ?? '') === '1' && !empty($_SESSION['tie_up_submitted']) && is_array($_SESSION['tie_up_submitted'])) {
    $submitted = $_SESSION['tie_up_submitted'];
    unset($_SESSION['tie_up_submitted']);
}

$generalError = (string) ($_SESSION['tie_up_error_msg'] ?? '');
$fieldErrors  = is_array($_SESSION['tie_up_errors'] ?? null) ? $_SESSION['tie_up_errors'] : [];
$old          = is_array($_SESSION['tie_up_old'] ?? null) ? $_SESSION['tie_up_old'] : [];
unset($_SESSION['tie_up_error_msg'], $_SESSION['tie_up_errors'], $_SESSION['tie_up_old']);

$form = [
    'requester_name'    => (string) ($old['requester_name'] ?? ''),
    'mobile'            => (string) ($old['mobile'] ?? ''),
    'area_pincode'      => (string) ($old['area_pincode'] ?? ''),
    'business_category' => (string) ($old['business_category'] ?? ''),
    'business_name'     => (string) ($old['business_name'] ?? ''),
    'suggestions'       => (string) ($old['suggestions'] ?? ''),
];

$submissionToken = tie_up_issue_form_token();

$categorySuggestions = [];
try {
    if (is_database_configured()) {
        $categorySuggestions = tie_up_get_category_suggestions(get_db_connection());
    }
} catch (Throwable $ex) {
    $categorySuggestions = [];
}

$basePath  = '../../';
$pageTitle = 'Request New Tie-up';
$activeNav = 'providers';
require_once __DIR__ . '/../../includes/header.php';
?>
<style>
.tieup-page .tieup-shell { max-width: 760px; margin: 0 auto; }
.tieup-page .tieup-card { border-top: 5px solid var(--yellow); padding: 28px; }
.tieup-page .tieup-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
.tieup-page .tieup-full { grid-column: 1 / -1; }
.tieup-page .tieup-label { display: block; font-weight: 700; font-size: 14.5px; color: var(--ink); margin-bottom: 6px; }
.tieup-page .tieup-req { color: #B3261E; }
.tieup-page .tieup-hint { margin: 5px 0 0; font-size: 13px; color: var(--muted); }
.tieup-page .tieup-err { margin: 5px 0 0; font-size: 13px; font-weight: 600; color: #B3261E; }
.tieup-page .form-control.is-invalid { border-color: #B3261E; }
.tieup-page textarea.form-control { min-height: 110px; resize: vertical; }
.tieup-page .tieup-alert { padding: 14px 18px; border-radius: var(--radius-sm); border: 1px solid; margin-bottom: 20px; }
.tieup-page .tieup-alert-success { background: #E2F4E8; border-color: #B6E0C4; color: #0E5A2A; }
.tieup-page .tieup-alert-error { background: #FBE3E1; border-color: #EFB9B4; color: #7D1A14; }
.tieup-page .tieup-actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 22px; }
@media (max-width: 640px) {
    .tieup-page .tieup-card { padding: 20px; }
    .tieup-page .tieup-grid { grid-template-columns: 1fr; }
    .tieup-page .tieup-actions .btn { width: 100%; }
}
</style>

<section class="page-hero" aria-labelledby="tieupPageTitle">
    <img class="page-hero-bg" src="<?php echo as_e($basePath); ?>assets/images/about/net-local-business.webp" alt="" width="1200" height="675" fetchpriority="high">
    <div class="container page-hero-inner">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?php echo as_e($asLinks['home']); ?>"><?php echo as_e(t('nav_home')); ?></a>
            <span aria-hidden="true">›</span>
            <span aria-current="page"><?php echo as_e(t('tieup_link')); ?></span>
        </nav>
        <h1 id="tieupPageTitle"><?php echo as_e(t('tieup_link')); ?></h1>
        <p class="page-hero-sub"><?php echo as_e(t('tieup_ask')); ?></p>
    </div>
</section>

<section class="section section-tint tieup-page">
    <div class="container tieup-shell">
        <?php if ($submitted): ?>
            <div class="tieup-alert tieup-alert-success" role="status">
                <strong>Request submitted successfully!</strong><br>
                Your tie-up request for <strong><?php echo as_e($submitted['business_category']); ?></strong>
                in <strong><?php echo as_e($submitted['area_pincode']); ?></strong> has been saved with status
                <strong>Pending</strong>.<br>
                Reference Number: <strong><?php echo as_e($submitted['request_reference']); ?></strong>
            </div>
        <?php endif; ?>

        <?php if ($generalError !== ''): ?>
            <div class="tieup-alert tieup-alert-error" role="alert">
                <?php echo as_e($generalError); ?>
            </div>
        <?php endif; ?>

        <div class="info-card tieup-card">
            <h2 class="card-title">Request New Tie-up</h2>
            <p class="card-text">Share the business category or local establishment you would like to see in the Aapla Sarthi network. Our team will review your request.</p>

            <form method="post" action="tie_up.php" novalidate>
                <?php echo csrf_input(); ?>
                <input type="hidden" name="submission_token" value="<?php echo as_e($submissionToken); ?>">

                <div class="tieup-grid">
                    <div>
                        <label class="tieup-label" for="requester_name">Name <span class="tieup-req" aria-hidden="true">*</span></label>
                        <input class="form-control<?php echo !empty($fieldErrors['requester_name']) ? ' is-invalid' : ''; ?>"
                               id="requester_name" name="requester_name" type="text" maxlength="150" required
                               autocomplete="name" value="<?php echo as_e($form['requester_name']); ?>"
                               placeholder="Enter your full name">
                        <?php if (!empty($fieldErrors['requester_name'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['requester_name']); ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label class="tieup-label" for="mobile">Mobile number <span class="tieup-req" aria-hidden="true">*</span></label>
                        <input class="form-control<?php echo !empty($fieldErrors['mobile']) ? ' is-invalid' : ''; ?>"
                               id="mobile" name="mobile" type="tel" inputmode="numeric" maxlength="10" required
                               autocomplete="tel-national" value="<?php echo as_e($form['mobile']); ?>"
                               placeholder="10-digit mobile number">
                        <p class="tieup-hint">10-digit mobile number starting with 6–9.</p>
                        <?php if (!empty($fieldErrors['mobile'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['mobile']); ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label class="tieup-label" for="area_pincode">Area / PIN code <span class="tieup-req" aria-hidden="true">*</span></label>
                        <input class="form-control<?php echo !empty($fieldErrors['area_pincode']) ? ' is-invalid' : ''; ?>"
                               id="area_pincode" name="area_pincode" type="text" maxlength="150" required
                               autocomplete="postal-code" value="<?php echo as_e($form['area_pincode']); ?>"
                               placeholder="e.g. Kothrud, 411038">
                        <?php if (!empty($fieldErrors['area_pincode'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['area_pincode']); ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label class="tieup-label" for="business_category">Business category needed <span class="tieup-req" aria-hidden="true">*</span></label>
                        <input class="form-control<?php echo !empty($fieldErrors['business_category']) ? ' is-invalid' : ''; ?>"
                               id="business_category" name="business_category" type="text" maxlength="150" required
                               <?php echo $categorySuggestions ? 'list="tieupCategoryList"' : ''; ?>
                               value="<?php echo as_e($form['business_category']); ?>"
                               placeholder="e.g. Medical Stores, Clinics, Kirana">
                        <?php if ($categorySuggestions): ?>
                            <datalist id="tieupCategoryList">
                                <?php foreach ($categorySuggestions as $catName): ?>
                                    <option value="<?php echo as_e($catName); ?>">
                                <?php endforeach; ?>
                            </datalist>
                        <?php endif; ?>
                        <?php if (!empty($fieldErrors['business_category'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['business_category']); ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="tieup-full">
                        <label class="tieup-label" for="business_name">Business name (optional)</label>
                        <input class="form-control<?php echo !empty($fieldErrors['business_name']) ? ' is-invalid' : ''; ?>"
                               id="business_name" name="business_name" type="text" maxlength="200"
                               value="<?php echo as_e($form['business_name']); ?>"
                               placeholder="Specific clinic, store, or business name if any">
                        <?php if (!empty($fieldErrors['business_name'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['business_name']); ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="tieup-full">
                        <label class="tieup-label" for="suggestions">Suggestions</label>
                        <textarea class="form-control<?php echo !empty($fieldErrors['suggestions']) ? ' is-invalid' : ''; ?>"
                                  id="suggestions" name="suggestions" maxlength="1000"
                                  placeholder="Any additional details, landmark, or suggestions"><?php echo as_e($form['suggestions']); ?></textarea>
                        <?php if (!empty($fieldErrors['suggestions'])): ?>
                            <p class="tieup-err"><?php echo as_e($fieldErrors['suggestions']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="tieup-actions">
                    <button type="submit" class="btn btn-primary">Submit Request</button>
                    <a href="<?php echo as_e($asLinks['providers']); ?>" class="btn btn-outline">Search Providers</a>
                </div>
            </form>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
