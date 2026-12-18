<?php
/**
 * Support page (Team A)
 *
 * Sir's 18 Dec requirement: anyone (member or public) can ask for help by giving
 * only two things – their ID Card Number and the type of support they need.
 *
 * This page is only the form. Team G's backend does the rest:
 *   - categories come from the support_categories table (Admin can add more)
 *   - the form posts to modules/support/submit.php, which saves the request
 *     and emails it to support.aaplasarthi@gmail.com
 *   - submit.php sends the user back here with a success / error message
 *
 * The header "Support" dropdown links here as support.php?category=<id>
 * so the chosen category is already selected.
 */

$basePath  = '../../';
$pageTitle = 'Support';
$activeNav = '';

require_once __DIR__ . '/../../includes/header.php';

// Message left by modules/support/submit.php after the form is sent (shown once).
$supportFlash = $_SESSION['support_flash'] ?? null;
unset($_SESSION['support_flash']);

$selectedCategory = (int) ($_GET['category'] ?? 0);
$supportCats = $headerSupportCategories ?? [];
?>

<!-- Page banner -->
<section class="page-hero" aria-labelledby="supportPageTitle">
    <img class="page-hero-bg" src="<?php echo as_e($basePath); ?>assets/images/about/camp-clinic.webp" alt="" width="1200" height="675" fetchpriority="high">
    <div class="container page-hero-inner">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?php echo as_e($asLinks['home']); ?>"><?php echo as_e(t('nav_home')); ?></a>
            <span aria-hidden="true">›</span>
            <span aria-current="page"><?php echo as_e(t('support')); ?></span>
        </nav>
        <h1 id="supportPageTitle"><?php echo as_e(t('support_title')); ?></h1>
        <p class="page-hero-sub"><?php echo as_e(t('support_lead')); ?></p>
    </div>
</section>

<section class="section section-tint">
    <div class="container support-wrap">
        <div class="support-card">
            <?php if (is_array($supportFlash) && ($supportFlash['type'] ?? '') === 'success'): ?>
                <div class="support-alert support-alert-ok" role="status">
                    <strong><?php echo as_e(t('support_done')); ?></strong>
                    <?php if (!empty($supportFlash['request_reference'])): ?>
                        <span><?php echo as_e(t('support_ref')); ?>: <b><?php echo as_e((string) $supportFlash['request_reference']); ?></b></span>
                    <?php endif; ?>
                    <span><?php echo as_e(t('support_done_note')); ?></span>
                </div>
            <?php elseif (is_array($supportFlash) && !empty($supportFlash['message'])): ?>
                <div class="support-alert support-alert-error" role="alert">
                    <?php echo as_e((string) $supportFlash['message']); ?>
                </div>
            <?php endif; ?>

            <?php if ($supportCats): ?>
                <form method="post" action="<?php echo as_e($basePath); ?>modules/support/submit.php" class="support-form">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="redirect_to" value="../home/support.php">

                    <div class="support-field">
                        <label for="supportCard"><?php echo as_e(t('support_card_label')); ?> <span aria-hidden="true">*</span></label>
                        <input type="text" id="supportCard" name="id_card_number" class="form-control"
                               required minlength="4" maxlength="40" autocomplete="off"
                               pattern="[A-Za-z0-9\- ]{4,40}" aria-describedby="supportCardHint"
                               placeholder="<?php echo as_e(t('support_card_placeholder')); ?>">
                        <small id="supportCardHint"><?php echo as_e(t('support_card_hint')); ?></small>
                    </div>

                    <div class="support-field">
                        <label for="supportCategory"><?php echo as_e(t('support_cat_label')); ?> <span aria-hidden="true">*</span></label>
                        <select id="supportCategory" name="category_id" class="form-control" required>
                            <option value=""><?php echo as_e(t('support_pick')); ?></option>
                            <?php foreach ($supportCats as $cat): ?>
                                <option value="<?php echo (int) $cat['id']; ?>"<?php echo (int) $cat['id'] === $selectedCategory ? ' selected' : ''; ?>>
                                    <?php echo as_e(as_support_category_label((string) $cat['name'])); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary support-submit"><?php echo as_e(t('support_submit')); ?></button>
                </form>
            <?php else: ?>
                <!-- Database not reachable: still give people a way to ask for help -->
                <p class="support-offline"><?php echo as_e(t('support_offline')); ?></p>
                <a class="btn btn-primary" href="mailto:support.aaplasarthi@gmail.com">support.aaplasarthi@gmail.com</a>
            <?php endif; ?>
        </div>

        <aside class="support-side">
            <h2><?php echo as_e(t('support_how_title')); ?></h2>
            <ol>
                <li><?php echo as_e(t('support_how_1')); ?></li>
                <li><?php echo as_e(t('support_how_2')); ?></li>
                <li><?php echo as_e(t('support_how_3')); ?></li>
            </ol>
            <p><?php echo as_e(t('support_email_line')); ?>
                <a href="mailto:support.aaplasarthi@gmail.com">support.aaplasarthi@gmail.com</a></p>
        </aside>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
