<?php
/**
 * Aapla Sarthi - Member Logout (Team B)
 *
 * Clears the authenticated session securely and redirects to login.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $userId = current_user_id();
    if ($userId !== null && is_numeric((string) $userId)) {
        try {
            $pdo = get_db_connection();
            log_audit($pdo, 'member_logout', 'users', (int) $userId, 'Member logged out.');
        } catch (Throwable $e) {
            error_log('[Aapla Sarthi Cards] Logout audit skipped: ' . $e->getMessage());
        }
    }

    logout_user();
    start_secure_session();
    cards_set_flash('info', 'You have been logged out safely.');
    cards_redirect('login.php');
}

// Guest visiting logout.php via GET can go straight to login.php.
if (!is_logged_in()) {
    cards_redirect('login.php');
}

$basePath  = '../../';
require_once __DIR__ . '/includes/card_language.php';
$pageTitle = cards_text('Confirm Logout');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-cards-page-auth">
        <div class="as-auth-card" style="text-align:center;">
            <span class="as-badge as-badge-blue"><?= cards_label('Member Session') ?></span>
            <h1 style="margin:12px 0 6px;color:#173A8A;font-size:24px;"><?= cards_label('Log Out') ?></h1>
            <p style="margin:0 0 22px;color:#5A6478;font-size:15px;">
                <?= cards_label('Are you sure you want to end your current Aapla Sarthi member session?') ?>
            </p>
            <form method="post" action="logout.php" style="display:flex;flex-wrap:wrap;justify-content:center;gap:10px;">
                <?php echo csrf_input(); ?>
                <button type="submit" class="btn btn-primary" style="flex:1;min-width:150px;"><?= cards_label('Confirm Logout') ?></button>
                <a href="dashboard.php" class="btn btn-outline" style="flex:1;min-width:120px;"><?= cards_label('Cancel') ?></a>
            </form>
        </div>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
