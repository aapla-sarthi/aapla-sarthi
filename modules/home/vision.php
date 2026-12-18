<?php
/**
 * Our Vision & Mission page (Team A)
 *
 * Content from Salim sir (shared by Sanjana, 16 Dec).
 * All text is in includes/i18n.php so it switches between English, Marathi and Hindi.
 */

$basePath  = '../../';
$pageTitle = 'Our Vision & Mission';
$activeNav = 'vision';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ad_slider.php';

$aboutImg = $basePath . 'assets/images/about/';

$missionPoints = [
    ['🏥', 'mission_1'], ['💰', 'mission_2'], ['🏪', 'mission_3'],
    ['🤝', 'mission_4'], ['❤️', 'mission_5'], ['✅', 'mission_6'],
];
?>

<!-- Page banner -->
<section class="page-hero" aria-labelledby="visionPageTitle">
    <img class="page-hero-bg" src="<?php echo as_e($aboutImg); ?>camp-railway.webp" alt="" width="1200" height="675" fetchpriority="high">
    <div class="container page-hero-inner">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?php echo as_e($asLinks['home']); ?>"><?php echo as_e(t('nav_home')); ?></a>
            <span aria-hidden="true">›</span>
            <span aria-current="page"><?php echo as_e(t('vm_page_title')); ?></span>
        </nav>
        <h1 id="visionPageTitle"><?php echo as_e(t('vm_page_title')); ?></h1>
        <p class="page-hero-sub"><?php echo as_e(t('tagline_3')); ?></p>
    </div>
</section>

<!-- Vision -->
<section class="section" aria-labelledby="visionTitle">
    <div class="container about-grid">
        <div class="about-body">
            <h2 class="section-title" id="visionTitle"><?php echo as_e(t('vision_title')); ?></h2>
            <p class="about-lead"><?php echo as_e(t('vision_lead')); ?></p>
            <p class="about-text"><?php echo as_e(t('vision_p2')); ?></p>
            <p class="about-text"><?php echo as_e(t('vision_p3')); ?></p>
        </div>
        <div class="about-media">
            <img src="<?php echo as_e($aboutImg); ?>family-cards.webp" alt="A family showing their Aapla Sarthi cards" loading="lazy" width="1200" height="666">
        </div>
    </div>
</section>

<!-- Mission -->
<section class="section section-tint" aria-labelledby="missionTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="missionTitle"><?php echo as_e(t('mission_title')); ?></h2>
        </div>
        <ul class="mission-grid">
            <?php foreach ($missionPoints as [$icon, $key]): ?>
                <li class="mission-card">
                    <span class="mission-icon" aria-hidden="true"><?php echo $icon; ?></span>
                    <span><?php echo as_e(t($key)); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</section>

<!-- Offers & announcements: central ad slider (Our Vision page – uses the About Us location).
     Admin → Advertisements → location "About Us Page". Until Admin adds ads there,
     the same default offers as the homepage are shown. -->
<?php
$slideImg = $basePath . 'assets/images/slides/';
ob_start();
as_render_ad_slider('about', [
    ['image' => $slideImg . 'medical-store.jpg',  'title' => t('cat_medical'),    'text' => t('slide_3'), 'url' => $asLinks['providers']],
    ['image' => $slideImg . 'diagnostic-lab.jpg', 'title' => t('cat_diagnostic'), 'text' => t('slide_4'), 'url' => $asLinks['providers']],
    ['image' => $slideImg . 'health-camp.jpg',    'title' => t('free_reg'),       'text' => t('slide_5'), 'url' => $asLinks['free_reg']],
]);
$adsHtml = ob_get_clean();
?>
<?php if ($adsHtml !== ''): ?>
<section class="section" aria-labelledby="adsTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="adsTitle"><?php echo as_e(t('ads_title')); ?></h2>
        </div>
        <?php echo $adsHtml; ?>
    </div>
</section>
<?php endif; ?>

<!-- Our Dream -->
<section class="section section-blue" aria-labelledby="dreamTitle">
    <div class="container commit-box">
        <h2 class="section-title" id="dreamTitle"><?php echo as_e(t('dream_label')); ?></h2>
        <p class="dream-text"><?php echo as_e(t('dream_text')); ?></p>
        <p class="commit-humanity"><?php echo as_e(t('humanity_line')); ?></p>
        <div class="commit-actions">
            <a href="<?php echo as_e($asLinks['about']); ?>" class="btn btn-accent btn-lg">← <?php echo as_e(t('back_about')); ?></a>
            <a href="<?php echo as_e($asLinks['cards']); ?>" class="btn btn-outline-light btn-lg"><?php echo as_e(t('get_card')); ?></a>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
