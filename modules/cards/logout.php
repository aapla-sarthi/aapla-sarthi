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
$pageTitle = 'Confirm Logout';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section">
    <div class="container">
        <div style="max-width:440px;margin:0 auto;background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:2rem;text-align:center;box-shadow:0 8px 24px rgba(23,58,138,.08);">
            <h1 style="margin:0 0 .5rem;color:#173A8A;">Log Out</h1>
            <p style="margin:0 0 1.5rem;color:#475569;">Are you sure you want to end your current session?</p>
            <form method="post" action="logout.php" style="display:flex;justify-content:center;gap:.75rem;">
                <?php echo csrf_input(); ?>
                <button type="submit" class="btn btn-primary">Confirm Logout</button>
                <a href="dashboard.php" class="btn btn-outline">Cancel</a>
            </form>
        </div>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
