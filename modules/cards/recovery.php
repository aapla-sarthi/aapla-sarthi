<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/recovery.php';
require_once __DIR__.'/includes/card_hooks.php';

header('Cache-Control: private, no-store');
if (current_user_role()==='member') {
    cards_redirect('dashboard.php');
}
$db = cards_payment_db();
$owner = cards_recovery_owner($db);
$applications = cards_pending_applications($db,$owner);
if (!$applications) {
    unset($_SESSION['cards_recovery']);
    cards_redirect('login.php');
}
if (count($applications)===1) {
    $app = $applications[0];
    cards_redirect(getPaymentRedirectUrl((int)$app['registration_id'],(int)$app['id']));
}
$basePath = '../../';
$pageTitle = 'Continue registration';
$activeNav = 'cards';
require __DIR__.'/../../includes/header.php';
?>
<main class="container" style="padding:2rem 1rem">
    <h1>Continue an existing registration</h1>
    <?php foreach ($applications as $app): ?>
        <p><a class="btn btn-primary" href="<?= e(getPaymentRedirectUrl((int)$app['registration_id'],(int)$app['id'])) ?>">
            <?= e(ucfirst($app['card_type'])) ?> · ₹<?= e($app['amount']) ?> · Review payment
        </a></p>
    <?php endforeach; ?>
    <form method="post" action="logout.php"><?= csrf_input() ?><button class="btn">Logout</button></form>
</main>
<?php require __DIR__.'/../../includes/footer.php'; ?>
