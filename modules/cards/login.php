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
<section class="section">
    <div class="container">
        <div style="max-width:460px;margin:0 auto;background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:2rem;box-shadow:0 10px 28px rgba(23,58,138,.09);">
            <div style="text-align:center;margin-bottom:1.5rem;">
                <h1 style="margin:0 0 .35rem;color:#173A8A;font-size:1.6rem;">Member Login</h1>
                <p style="margin:0;color:#64748b;font-size:.95rem;">
                    Sign in with your registered email, mobile number, or Member ID.
                </p>
            </div>

            <?php foreach ($flashes as $flash): ?>
                <?php
                $isErr  = $flash['type'] === 'error';
                $isWarn = $flash['type'] === 'warning';
                $bg     = $isErr ? '#fef2f2' : ($isWarn ? '#fffbeb' : '#eff6ff');
                $border = $isErr ? '#fecaca' : ($isWarn ? '#fde68a' : '#bfdbfe');
                $color  = $isErr ? '#991b1b' : ($isWarn ? '#92400e' : '#1e40af');
                ?>
                <div role="status" style="background:<?php echo $bg; ?>;border:1px solid <?php echo $border; ?>;color:<?php echo $color; ?>;padding:.8rem 1rem;border-radius:10px;margin-bottom:1rem;font-size:.92rem;">
                    <?php echo e($flash['message']); ?>
                </div>
            <?php endforeach; ?>

            <?php if ($error !== ''): ?>
                <div role="alert" style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:.8rem 1rem;border-radius:10px;margin-bottom:1rem;font-size:.92rem;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php" novalidate>
                <?php echo csrf_input(); ?>

                <div style="margin-bottom:1rem;">
                    <label for="identifier" style="display:block;font-weight:700;color:#1e293b;margin-bottom:.4rem;font-size:.92rem;">
                        Email, Mobile Number, or Member ID
                    </label>
                    <input
                        id="identifier"
                        name="identifier"
                        type="text"
                        required
                        autofocus
                        autocomplete="username"
                        value="<?php echo e($identifier); ?>"
                        placeholder="e.g. 9876543210 or member@example.com"
                        style="width:100%;padding:.75rem .9rem;border:1.5px solid #cbd5e1;border-radius:10px;font-size:1rem;"
                    >
                </div>

                <div style="margin-bottom:1.25rem;">
                    <label for="password" style="display:block;font-weight:700;color:#1e293b;margin-bottom:.4rem;font-size:.92rem;">
                        Password
                    </label>
                    <input
                        id="password"
                        name="password"
                        type="password"
                        required
                        autocomplete="current-password"
                        placeholder="Enter your password"
                        style="width:100%;padding:.75rem .9rem;border:1.5px solid #cbd5e1;border-radius:10px;font-size:1rem;"
                    >
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%;padding:.85rem;font-size:1rem;">
                    Log In
                </button>
            </form>

            <div style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid #e2e8f0;text-align:center;font-size:.92rem;color:#475569;">
                <p style="margin:0 0 .5rem;">Don&rsquo;t have a card yet?</p>
                <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:.5rem;">
                    <a href="index.php?card=health" style="color:#173A8A;font-weight:700;">Health Card</a>
                    <span>&middot;</span>
                    <a href="index.php?card=gold" style="color:#173A8A;font-weight:700;">Gold Card</a>
                    <span>&middot;</span>
                    <a href="index.php?card=free" style="color:#173A8A;font-weight:700;">Free Awareness</a>
                </div>
            </div>
        </div>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
