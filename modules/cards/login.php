<?php
/**
 * Aapla Sarthi - Member Login (Team B)
 *
 * Authenticates members by email, mobile number, or member_code against users
 * (`password_hash` via password_verify()), verifies the 'member' role using
 * config/auth.php, regenerates session ID, and redirects to dashboard.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in() && current_user_role() === 'member') {
    cards_redirect('dashboard.php');
}

$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Please enter your registered email or mobile number and password.';
    } else {
        $result = attempt_login($identifier, $password, 'member');
        if ($result['success']) {
            unset($_SESSION['cards_recovery'], $_SESSION['cards_orders']);
            cards_redirect('dashboard.php');
        }

        if (($result['code'] ?? '') === 'ACCOUNT_INELIGIBLE') {
            require_once __DIR__.'/includes/recovery.php';
            if (cards_try_recovery(cards_payment_db(),$identifier,$password)) {
                cards_redirect('recovery.php');
            }
        }
        $error = (string) ($result['message'] ?? 'Invalid login credentials.');
    }
}

$flashes = cards_take_flashes();
if ($error === '' && function_exists('take_auth_revoked_notice')) {
    $revokedNotice = take_auth_revoked_notice();
    if ($revokedNotice !== null) {
        $error = $revokedNotice;
    }
}

$basePath  = '../../';
require_once __DIR__ . '/includes/card_language.php';
$pageTitle = cards_text('Member Login');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-auth">
        <div class="as-auth-card">
            <div class="as-auth-header">
                <span class="as-badge as-badge-blue"><?= cards_label('Member Portal') ?></span>
                <h1><?= cards_label('Member Login') ?></h1>
                <p><?= cards_label('Sign in with your registered email, mobile number, or Member ID.') ?></p>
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
                <div class="as-alert <?php echo $alertClass; ?>" role="status">
                    <span class="as-alert-icon" aria-hidden="true"><?php echo $alertIcon; ?></span>
                    <div class="as-alert-body"><?php echo cards_label($flash['message']); ?></div>
                </div>
            <?php endforeach; ?>

            <?php if ($error !== ''): ?>
                <div class="as-alert as-alert-error" role="alert">
                    <span class="as-alert-icon" aria-hidden="true">!</span>
                    <div class="as-alert-body"><?php echo cards_label($error); ?></div>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php" novalidate>
                <?php echo csrf_input(); ?>

                <div class="as-field">
                    <label class="as-label" for="identifier"><?= cards_label('Email, Mobile Number, or Member ID') ?></label>
                    <input
                        class="as-input"
                        id="identifier"
                        name="identifier"
                        type="text"
                        required
                        autofocus
                        autocomplete="username"
                        value="<?php echo e($identifier); ?>"
                        placeholder="<?= cards_label('e.g. 9876543210 or member@example.com') ?>"
                    >
                </div>

                <div class="as-field" style="margin-bottom:20px;">
                    <label class="as-label" for="password"><?= cards_label('Password') ?></label>
                    <div class="as-password-wrap">
                        <input
                            class="as-input"
                            id="password"
                            name="password"
                            type="password"
                            required
                            autocomplete="current-password"
                            placeholder="<?= cards_label('Enter your password') ?>"
                        >
                        <button type="button" class="as-toggle-pw" data-toggle-password="password" aria-pressed="false"><?= cards_label('Show') ?></button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg">
                    <?= cards_label('Sign In and Continue') ?>
                </button>
            </form>

            <div class="as-auth-footer">
                <a href="../../forgot_password.php">Recover Account</a> · <a href="register.php">Back to Registration</a>
                <p style="margin:0 0 8px;"><?= cards_label('Don’t have a card yet?') ?></p>
                <div class="as-auth-links">
                    <a href="index.php?card=health"><?= cards_label('Health Cards') ?></a>
                    <span>&middot;</span>
                    <a href="index.php?card=gold"><?= cards_label('Gold Card') ?></a>
                    <span>&middot;</span>
                    <a href="index.php?card=free"><?= cards_label('Free Awareness') ?></a>
                </div>
                <div style="margin-top:10px;">
                    <a href="index.php" style="font-size:13px;font-weight:700;"><?= cards_label('← View All Card Options') ?></a>
                </div>
            </div>
        </div>
    </div>
</section>

<script src="assets/js/cards.js" data-labels="<?= cards_js_labels() ?>" defer></script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
