<?php
/**
 * Help & Tutorials page (Team A, 22 Dec)
 *
 * Sir's requirement "Permanent Video Tutorial Section": one permanent, easy-to-find page
 * (main menu → Help & Tutorials) with tutorials grouped by user type, mobile friendly.
 *   - Videos: Admin → Website content → Videos (Category = tab). Appear here automatically.
 *   - Written steps: includes/tutorials_content.php
 * Works without JavaScript (tabs are normal links); JS only adds instant search and in-page video play.
 */

$basePath  = '../../';
$pageTitle = 'Help & Tutorials';
$activeNav = 'help';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/tutorials.php';

$cats    = as_tutorial_categories();
unset($cats['admin']); // Admin-only tutorials live inside modules/admin/tutorials.php
$all     = array_values(array_filter(as_get_tutorials(), static fn($x) => $x['cat'] !== 'admin'));
$current = (string) ($_GET['cat'] ?? '');
if (!isset($cats[$current])) {
    $current = '';
}

$counts = array_fill_keys(array_keys($cats), 0);
foreach ($all as $tItem) {
    $counts[$tItem['cat']]++;
}
$shown = $current === '' ? $all : array_values(array_filter($all, static fn($x) => $x['cat'] === $current));

// "All" view: keep the tab order (members first, admin last)
if ($current === '') {
    $order = array_flip(array_keys($cats));
    usort($shown, static fn($a, $b) => $order[$a['cat']] <=> $order[$b['cat']]);
}
?>

<section class="page-hero help-hero" aria-labelledby="helpPageTitle">
    <div class="container page-hero-inner">
        <h1 id="helpPageTitle"><?php echo as_e(t('help_title')); ?></h1>
        <p class="page-hero-sub"><?php echo as_e(t('help_page_sub')); ?></p>
        <div class="help-search">
            <label class="sr-only" for="helpSearch"><?php echo as_e(t('help_search_ph')); ?></label>
            <input type="search" id="helpSearch" class="form-control" data-help-search
                   placeholder="🔍 <?php echo as_e(t('help_search_ph')); ?>" autocomplete="off">
        </div>
    </div>
</section>

<section class="section help-section">
    <div class="container">
        <nav class="help-tabs" aria-label="<?php echo as_e(t('help_title')); ?>">
            <a href="help.php" class="help-tab <?php echo $current === '' ? 'is-active' : ''; ?>"
               <?php echo $current === '' ? 'aria-current="page"' : ''; ?>>
                📚 <?php echo as_e(t('help_all')); ?> <span class="help-count"><?php echo count($all); ?></span>
            </a>
            <?php foreach ($cats as $key => $cat): ?>
                <a href="help.php?cat=<?php echo as_e($key); ?>" class="help-tab <?php echo $current === $key ? 'is-active' : ''; ?>"
                   <?php echo $current === $key ? 'aria-current="page"' : ''; ?>>
                    <?php echo $cat['icon']; ?> <?php echo as_e(t($cat['label'])); ?>
                    <span class="help-count"><?php echo (int) $counts[$key]; ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php if ($shown): ?>
            <div class="tut-grid" data-help-list>
                <?php foreach ($shown as $tItem) { as_render_tutorial_card($tItem, $basePath, $current === ''); } ?>
            </div>
            <p class="tut-empty" data-help-nomatch hidden><?php echo as_e(t('help_no_match')); ?></p>
        <?php else: ?>
            <p class="tut-empty"><?php echo as_e(t('help_empty')); ?></p>
        <?php endif; ?>

        <div class="help-more">
            <p><?php echo as_e(t('help_still')); ?></p>
            <a class="btn btn-primary" href="<?php echo as_e($asLinks['support']); ?>"><?php echo as_e(t('support_footer_btn')); ?></a>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
