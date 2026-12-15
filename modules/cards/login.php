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
            cards_redirect('dashboard.php');
        }

        $error = (string) ($result['message'] ?? 'Invalid login credentials.');
    }
}

$flashes = cards_take_flashes();

$basePath  = '../../';
$pageTitle = 'Member Login';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-auth">
        <div class="as-auth-card">
            <div class="as-auth-header">
                <span class="as-badge as-badge-blue">Member Portal</span>
                <h1>Member Login</h1>
                <p>Sign in with your registered email, mobile number, or Member ID.</p>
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
                    <div class="as-alert-body"><?php echo e($flash['message']); ?></div>
                </div>
            <?php endforeach; ?>

            <?php if ($error !== ''): ?>
                <div class="as-alert as-alert-error" role="alert">
                    <span class="as-alert-icon" aria-hidden="true">!</span>
                    <div class="as-alert-body"><?php echo e($error); ?></div>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php" novalidate>
                <?php echo csrf_input(); ?>

                <div class="as-field">
                    <label class="as-label" for="identifier">Email, Mobile Number, or Member ID</label>
                    <input
                        class="as-input"
                        id="identifier"
                        name="identifier"
                        type="text"
                        required
                        autofocus
                        autocomplete="username"
                        value="<?php echo e($identifier); ?>"
                        placeholder="e.g. 9876543210 or member@example.com"
                    >
                </div>

                <div class="as-field" style="margin-bottom:20px;">
                    <label class="as-label" for="password">Password</label>
                    <div class="as-password-wrap">
                        <input
                            class="as-input"
                            id="password"
                            name="password"
                            type="password"
                            required
                            autocomplete="current-password"
                            placeholder="Enter your password"
                        >
                        <button type="button" class="as-toggle-pw" data-toggle-password="password" aria-pressed="false">Show</button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg">
                    Log In to Dashboard
                </button>
            </form>

            <div class="as-auth-footer">
                <p style="margin:0 0 8px;">Don&rsquo;t have a card yet?</p>
                <div class="as-auth-links">
                    <a href="index.php?card=health">Health Card (&#8377;120)</a>
                    <span>&middot;</span>
                    <a href="index.php?card=gold">Gold Card (&#8377;200)</a>
                    <span>&middot;</span>
                    <a href="index.php?card=free">Free Awareness</a>
                </div>
                <div style="margin-top:10px;">
                    <a href="index.php" style="font-size:13px;font-weight:700;">&larr; View All Card Options</a>
                </div>
            </div>
        </div>
    </div>
</section>

<script src="assets/js/cards.js" defer></script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
