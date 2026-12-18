<?php
/**
 * About Us page (Team A)
 *
 * Content from Salim sir (shared by Sanjana, 16 Dec), shortened for the web.
 * All text is in includes/i18n.php so it switches between English, Marathi and Hindi.
 */

$basePath  = '../../';
$pageTitle = 'About Us';
$activeNav = 'about';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ad_slider.php';

$aboutImg = $basePath . 'assets/images/about/';

/* What We Do – image, title key, text key, link (optional) */
$whatWeDo = [
    ['net-healthcare.webp',     'wwd_1_t', 'wwd_1', $asLinks['providers']],
    ['pharmacy.webp',           'wwd_2_t', 'wwd_2', $asLinks['health_card']],
    ['family-cards.webp',       'wwd_3_t', 'wwd_3', $asLinks['gold_card']],
    ['net-local-business.webp', 'wwd_4_t', 'wwd_4', $asLinks['providers']],
    ['net-welfare.webp',        'wwd_5_t', 'wwd_5', null],
];

/* Photos from registration camps */
$fieldPhotos = [
    ['camp-community.webp', 'Registration camp in a local community'],
    ['camp-railway.webp',   'Registration camp near a railway station'],
    ['camp-clinic.webp',    'Registration camp outside a doctor clinic'],
    ['camp-office.webp',    'Registration camp outside an office building'],
];

/* Short videos recorded at camps */
$fieldVideos = [
    ['field-camp-1.mp4', 'video-1-poster.webp'],
    ['field-camp-2.mp4', 'video-2-poster.webp'],
];
?>

<!-- Page banner -->
<section class="page-hero" aria-labelledby="aboutPageTitle">
    <img class="page-hero-bg" src="<?php echo as_e($aboutImg); ?>camp-society.webp" alt="" width="1200" height="675" fetchpriority="high">
    <div class="container page-hero-inner">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?php echo as_e($asLinks['home']); ?>"><?php echo as_e(t('nav_home')); ?></a>
            <span aria-hidden="true">›</span>
            <span aria-current="page"><?php echo as_e(t('nav_about')); ?></span>
        </nav>
        <h1 id="aboutPageTitle"><?php echo as_e(t('about_title')); ?></h1>
        <p class="page-hero-sub"><?php echo as_e(t('about_sub')); ?></p>
    </div>
</section>

<!-- Introduction -->
<section class="section" aria-label="<?php echo as_e(t('about_title')); ?>">
    <div class="container about-grid">
        <div class="about-body">
            <p class="about-lead"><?php echo as_e(t('about_intro_1')); ?></p>
            <p class="about-text"><?php echo as_e(t('about_intro_2')); ?></p>
            <p class="about-text"><?php echo as_e(t('about_intro_3')); ?></p>
            <p class="tagline-chip"><?php echo as_e(t('tagline_3')); ?></p>
        </div>
        <div class="about-media">
            <img src="<?php echo as_e($aboutImg); ?>cards-members.webp" alt="Aapla Sarthi members showing their cards" loading="lazy" width="900" height="624">
        </div>
    </div>
</section>

<!-- What We Do -->
<section class="section section-tint" aria-labelledby="wwdTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="wwdTitle"><?php echo as_e(t('wwd_title')); ?></h2>
        </div>
        <div class="wwd-grid">
            <?php foreach ($whatWeDo as [$image, $titleKey, $textKey, $link]): ?>
                <article class="wwd-card">
                    <img src="<?php echo as_e($aboutImg . $image); ?>" alt="" loading="lazy">
                    <div>
                        <h3><?php echo as_e(t($titleKey)); ?></h3>
                        <p><?php echo as_e(t($textKey)); ?></p>
                        <?php if ($link): ?>
                            <a href="<?php echo as_e($link); ?>" class="wwd-link"><?php echo as_e(t('read_more')); ?> →</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- On the ground: camp photos and videos -->
<section class="section" aria-labelledby="fieldTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="fieldTitle"><?php echo as_e(t('field_title')); ?></h2>
            <p class="section-subtitle"><?php echo as_e(t('field_sub')); ?></p>
        </div>
        <div class="field-gallery">
            <?php foreach ($fieldPhotos as [$image, $alt]): ?>
                <img src="<?php echo as_e($aboutImg . $image); ?>" alt="<?php echo as_e($alt); ?>" loading="lazy" width="1200" height="675">
            <?php endforeach; ?>
        </div>

        <h3 class="field-videos-title"><?php echo as_e(t('videos_title')); ?></h3>
        <div class="field-videos">
            <?php foreach ($fieldVideos as [$video, $poster]): ?>
                <video controls preload="none" playsinline width="480" height="854"
                       poster="<?php echo as_e($aboutImg . $poster); ?>">
                    <source src="<?php echo as_e($basePath . 'assets/videos/' . $video); ?>" type="video/mp4">
                </video>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Offers & announcements: central ad slider (About Us page).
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
<section class="section section-tint" aria-labelledby="adsTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="adsTitle"><?php echo as_e(t('ads_title')); ?></h2>
        </div>
        <?php echo $adsHtml; ?>
    </div>
</section>
<?php endif; ?>

<!-- Commitment + next steps -->
<section class="section section-blue" aria-labelledby="commitTitle">
    <div class="container commit-box">
        <h2 class="section-title" id="commitTitle"><?php echo as_e(t('commit_title')); ?></h2>
        <p class="commit-text"><?php echo as_e(t('commit_text')); ?></p>
        <p class="commit-closing"><?php echo as_e(t('closing_line')); ?></p>
        <p class="commit-humanity"><?php echo as_e(t('humanity_line')); ?></p>
        <div class="commit-actions">
            <a href="<?php echo as_e($asLinks['vision']); ?>" class="btn btn-accent btn-lg"><?php echo as_e(t('read_more_vision')); ?> →</a>
            <a href="<?php echo as_e($asLinks['cards']); ?>" class="btn btn-outline-light btn-lg"><?php echo as_e(t('get_card')); ?></a>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
