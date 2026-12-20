<?php
/**
 * Homepage (Team A)
 *
 * Sections: hero banner slider · provider search · Health / Gold cards ·
 * about & vision · offers (central ad slider) · partner with us · help & tutorials.
 */

$basePath  = '../../';
$pageTitle = 'Home';
$activeNav = 'home';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ad_slider.php';
require_once __DIR__ . '/../../includes/site_content.php';

$img = $basePath . 'assets/images/slides/';

/* Main banner slides: from Admin → Banners. These built-in photos show until Admin adds banners. */
$heroSlides = as_get_banners($basePath) ?: [
    ['image' => $img . 'community-care.jpg', 'title' => t('slide_1')],
    ['image' => $img . 'hospital.jpg',       'title' => t('slide_2')],
    ['image' => $img . 'medical-store.jpg',  'title' => t('slide_3')],
    ['image' => $img . 'diagnostic-lab.jpg', 'title' => t('slide_4')],
    ['image' => $img . 'health-camp.jpg',    'title' => t('slide_5')],
    ['image' => $img . 'health-centre.jpg',  'title' => t('slide_6')],
];

$healthCats = [
    ['🩺', 'cat_clinic'], ['💊', 'cat_medical'], ['🔬', 'cat_diagnostic'], ['🏥', 'cat_hospital'],
];
$goldExtra = [
    ['🥬', 'cat_vegetable'], ['🛒', 'cat_kirana'], ['💄', 'cat_beauty'], ['✂️', 'cat_salon'],
    ['🏍️', 'cat_mechanic'], ['🚗', 'cat_washing'], ['🌴', 'cat_resort'], ['➕', 'cat_more'],
];

$tutorialGroups = [
    ['👤', 'Member Tutorials',                    'Free registration, Health Card, Gold Card'],
    ['🏥', 'Authorised Service Provider Tutorials', 'ASP registration and service entry'],
    ['🏪', 'Vendor Tutorials',                     'Vendor registration and member sign-up'],
    ['🧾', 'Discount & Service Entry Tutorials',   'Entering bill and discount details'],
    ['❓', 'Other Website Tutorials',              'Searching providers, downloading your card'],
];
?>

<!-- 1. Hero with photo slider -->
<section class="hero" aria-label="<?php echo as_e(t('brand')); ?>">
    <div class="hero-slider" data-ad-slider data-interval="5000" data-hero>
        <div class="ad-slides">
            <?php foreach ($heroSlides as $i => $s): ?>
                <div class="ad-slide<?php echo $i === 0 ? ' is-active' : ''; ?>">
                    <img src="<?php echo as_e($s['image']); ?>" alt="<?php echo as_e($s['title']); ?>"
                         loading="<?php echo $i === 0 ? 'eager' : 'lazy'; ?>"<?php echo $i === 0 ? ' fetchpriority="high"' : ''; ?>>
                    <?php
                    /* Banner title, description and button (all set in Admin → Banners). */
                    $slideText  = trim((string) ($s['text'] ?? ''));
                    $labelClass = 'hero-slide-label' . ($slideText !== '' ? ' has-text' : '');
                    $labelInner = '<span class="hsl-title">' . as_e($s['title']) . '</span>'
                        . ($slideText !== '' ? '<span class="hsl-text">' . as_e($slideText) . '</span>' : '')
                        . (!empty($s['url']) && !empty($s['button']) ? '<strong class="hsl-btn">' . as_e($s['button']) . ' →</strong>' : '');
                    ?>
                    <?php if (!empty($s['url'])): ?>
                        <a class="<?php echo $labelClass; ?>" href="<?php echo as_e($s['url']); ?>"<?php echo preg_match('#^https?://#i', $s['url']) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo $labelInner; ?></a>
                    <?php elseif ($s['title'] !== '' || $slideText !== ''): ?>
                        <span class="<?php echo $labelClass; ?>"><?php echo $labelInner; ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="ad-controls hero-controls">
            <button type="button" class="slider-btn" data-slider-prev aria-label="Previous">&lsaquo;</button>
            <div class="slider-dots" data-slider-dots></div>
            <button type="button" class="slider-btn" data-slider-next aria-label="Next">&rsaquo;</button>
        </div>
    </div>

    <div class="hero-overlay">
        <div class="container">
            <div class="hero-content">
                <span class="hero-badge"><?php echo as_e(t('hero_badge')); ?></span>
                <h1 class="hero-title"><?php echo as_e(t('hero_title')); ?></h1>
                <p class="hero-tagline"><?php echo as_e(t('tagline_2')); ?></p>
                <p class="hero-tagline-3"><?php echo as_e(t('tagline_3')); ?></p>
                <p class="hero-text"><?php echo as_e(t('hero_text')); ?></p>
                <div class="hero-actions">
                    <a href="#cards" class="btn btn-accent btn-lg"><?php echo as_e(t('hero_cta_1')); ?></a>
                    <a href="<?php echo as_e($asLinks['providers']); ?>" class="btn btn-outline-light btn-lg"><?php echo as_e(t('hero_cta_2')); ?></a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- 2. Quick provider search (submits to Team C's search page) -->
<section class="search-strip" aria-labelledby="searchTitle">
    <div class="container">
        <form class="search-card" action="<?php echo as_e($asLinks['providers']); ?>" method="get">
            <div class="search-head">
                <h2 id="searchTitle"><?php echo as_e(t('search_title')); ?></h2>
                <p><?php echo as_e(t('search_sub')); ?></p>
            </div>
            <div class="search-fields">
                <label class="sr-only" for="qPincode"><?php echo as_e(t('search_pin')); ?></label>
                <input id="qPincode" name="pincode" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"
                       placeholder="<?php echo as_e(t('search_pin')); ?>" autocomplete="postal-code">
                <label class="sr-only" for="qCategory"><?php echo as_e(t('search_cat')); ?></label>
                <select id="qCategory" name="category">
                    <option value=""><?php echo as_e(t('search_cat')); ?></option>
                    <?php foreach (array_merge($healthCats, $goldExtra) as [$icon, $key]): ?>
                        <?php if ($key === 'cat_more') { continue; } ?>
                        <option value="<?php echo as_e(substr($key, 4)); ?>"><?php echo as_e(t($key)); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary"><?php echo as_e(t('search_btn')); ?></button>
            </div>
        </form>
        <p class="tieup-line">
            <?php echo as_e(t('tieup_ask')); ?>
            <a href="<?php echo as_e($asLinks['tie_up']); ?>"><?php echo as_e(t('tieup_link')); ?> →</a>
        </p>
    </div>
</section>

<!-- 3. Health Card & Gold Card -->
<section class="section" id="cards" aria-labelledby="cardsTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="cardsTitle"><?php echo as_e(t('cards_title')); ?></h2>
            <p class="section-subtitle"><?php echo as_e(t('cards_sub')); ?></p>
        </div>

        <div class="plan-grid">
            <article class="plan-card plan-health">
                <div class="plan-top">
                    <img src="<?php echo as_e($basePath); ?>assets/images/logo.png" alt="" width="56" height="56" loading="lazy">
                    <div>
                        <h3><?php echo as_e(t('health_card')); ?></h3>
                        <p class="plan-save"><?php echo as_e(t('health_save')); ?></p>
                        <p class="plan-save-label"><?php echo as_e(t('health_save_label')); ?></p>
                        <!-- Sir, 18 Dec: this line goes under every amount shown -->
                        <p class="plan-disclaimer"><?php echo as_e(t('discount_terms')); ?></p>
                    </div>
                </div>
                <ul class="cat-list">
                    <?php foreach ($healthCats as [$icon, $key]): ?>
                        <li><span aria-hidden="true"><?php echo $icon; ?></span><?php echo as_e(t($key)); ?></li>
                    <?php endforeach; ?>
                </ul>
                <a href="<?php echo as_e($asLinks['health_card']); ?>" class="btn btn-primary btn-block"><?php echo as_e(t('register_now')); ?></a>
            </article>

            <article class="plan-card plan-gold">
                <div class="plan-top">
                    <img src="<?php echo as_e($basePath); ?>assets/images/logo.png" alt="" width="56" height="56" loading="lazy">
                    <div>
                        <h3><?php echo as_e(t('gold_card')); ?></h3>
                        <p class="plan-save"><?php echo as_e(t('gold_save')); ?></p>
                        <p class="plan-save-label"><?php echo as_e(t('gold_save_label')); ?></p>
                        <!-- Sir, 18 Dec: this line goes under every amount shown -->
                        <p class="plan-disclaimer"><?php echo as_e(t('discount_terms')); ?></p>
                    </div>
                </div>
                <p class="plan-includes"><?php echo as_e(t('gold_includes')); ?></p>
                <ul class="cat-list cat-list-2">
                    <?php foreach ($goldExtra as [$icon, $key]): ?>
                        <li><span aria-hidden="true"><?php echo $icon; ?></span><?php echo as_e(t($key)); ?></li>
                    <?php endforeach; ?>
                </ul>
                <a href="<?php echo as_e($asLinks['gold_card']); ?>" class="btn btn-accent btn-block"><?php echo as_e(t('register_now')); ?></a>
            </article>
        </div>

        <p class="card-note">ⓘ <?php echo as_e(t('card_note')); ?></p>

        <a href="<?php echo as_e($asLinks['free_reg']); ?>" class="free-reg-banner">
            <span class="free-pill">FREE</span>
            <span><?php echo as_e(t('free_reg')); ?></span>
            <span aria-hidden="true">→</span>
        </a>
    </div>
</section>

<!-- 4. About / Vision / Mission -->
<section class="section section-tint" id="about" aria-labelledby="aboutTitle">
    <div class="container about-grid">
        <div class="about-media">
            <img src="<?php echo as_e($basePath); ?>assets/images/about/camp-society.webp" alt="Aapla Sarthi registration camp in a housing society" loading="lazy" width="1200" height="675">
        </div>
        <div class="about-body">
            <h2 class="section-title" id="aboutTitle"><?php echo as_e(t('about_title')); ?></h2>
            <p class="about-text"><?php echo as_e(t('about_text')); ?></p>
            <div class="vm-grid">
                <div class="vm-card">
                    <h3><?php echo as_e(t('vision_title')); ?></h3>
                    <p><?php echo as_e(t('vision_text')); ?></p>
                </div>
                <div class="vm-card">
                    <h3><?php echo as_e(t('mission_title')); ?></h3>
                    <p><?php echo as_e(t('mission_text')); ?></p>
                </div>
            </div>
            <div class="about-actions">
                <a href="<?php echo as_e($asLinks['about']); ?>" class="btn btn-primary"><?php echo as_e(t('read_more_about')); ?> →</a>
                <a href="<?php echo as_e($asLinks['vision']); ?>" class="btn btn-outline"><?php echo as_e(t('read_more_vision')); ?> →</a>
            </div>
        </div>
    </div>
</section>

<!-- 5. Offers – central advertising slider (managed from Admin by Team G) -->
<?php
ob_start();
as_render_ad_slider('home', [
    ['image' => $img . 'medical-store.jpg',  'title' => t('cat_medical'),    'text' => t('slide_3'), 'url' => $asLinks['providers'] . '?category=medical'],
    ['image' => $img . 'diagnostic-lab.jpg', 'title' => t('cat_diagnostic'), 'text' => t('slide_4'), 'url' => $asLinks['providers'] . '?category=diagnostic'],
    ['image' => $img . 'health-camp.jpg',    'title' => t('free_reg'),       'text' => t('slide_5'), 'url' => $asLinks['free_reg']],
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

<!-- 5b. Watch our video (sir, 18 Dec meet): a place for the YouTube link.
     Link comes from Admin, no code change needed:
       1) Admin → Videos, an active video with category "Homepage" (newest by order), or
       2) Admin → Social Links, the YouTube link.
     Until one of these is added, the section says the video is coming soon. -->
<?php
$ytUrl = '';
$ytTitle = '';
$ytValid = static function (string $u): bool {
    return (bool) preg_match('~^https://[^\s"<>]+$~i', $u) && filter_var($u, FILTER_VALIDATE_URL);
};
try {
    $ytPdo = as_db();
    if ($ytPdo) {
        $ytStmt = $ytPdo->prepare(
            "SELECT title, video_url FROM videos
              WHERE is_active = 1 AND LOWER(TRIM(category)) = 'homepage'
              ORDER BY display_order ASC, id DESC LIMIT 10"
        );
        $ytStmt->execute();
        foreach ($ytStmt->fetchAll(PDO::FETCH_ASSOC) as $ytRow) {
            $u = trim((string) $ytRow['video_url']);
            if ($ytValid($u)) {            // skip a wrongly typed link, use the next one
                $ytUrl = $u;
                $ytTitle = trim((string) $ytRow['title']);
                break;
            }
        }
    }
} catch (Throwable $ignored) {
    $ytUrl = '';
}
if ($ytUrl === '') {
    foreach (as_get_social_links('footer') as $ytSocial) {
        $u = (string) ($ytSocial['url'] ?? '');
        $isYt = ($ytSocial['icon'] ?? '') === 'youtube'
            || stripos((string) ($ytSocial['name'] ?? ''), 'youtube') !== false
            || preg_match('~^https://(www\.|m\.)?(youtube\.com|youtu\.be)/~i', $u);
        if ($isYt && $ytValid($u)) {
            $ytUrl = $u;
            break;
        }
    }
}
?>
<section class="section section-tint yt-section" aria-labelledby="ytTitle">
    <div class="container">
        <div class="yt-strip">
            <span class="yt-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="56" height="56" fill="currentColor"><path d="M23 7.2a3 3 0 0 0-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 0 0 1 7.2 31 31 0 0 0 .5 12a31 31 0 0 0 .5 4.8 3 3 0 0 0 2.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1 31 31 0 0 0 .5-4.8 31 31 0 0 0-.5-4.8zM9.7 15.1V8.9l5.8 3.1-5.8 3.1z"/></svg>
            </span>
            <div class="yt-text">
                <h2 id="ytTitle"><?php echo as_e(t('yt_title')); ?></h2>
                <p><?php echo as_e($ytTitle !== '' ? $ytTitle : t('yt_sub')); ?></p>
                <?php if ($ytUrl !== ''): ?>
                    <a class="yt-url" href="<?php echo as_e($ytUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo as_e($ytUrl); ?></a>
                <?php endif; ?>
            </div>
            <?php if ($ytUrl !== ''): ?>
                <a class="btn btn-primary yt-btn" href="<?php echo as_e($ytUrl); ?>" target="_blank" rel="noopener noreferrer">▶ <?php echo as_e(t('yt_watch')); ?></a>
            <?php else: ?>
                <span class="yt-soon"><?php echo as_e(t('yt_soon')); ?></span>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- 6. Partner with us -->
<section class="section section-blue" id="partner" aria-labelledby="partnerTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="partnerTitle"><?php echo as_e(t('partner_title')); ?></h2>
        </div>
        <div class="partner-grid">
            <a class="partner-card" href="<?php echo as_e($asLinks['asp_apply']); ?>">
                <span class="partner-icon" aria-hidden="true">🏥</span>
                <h3><?php echo as_e(t('partner_asp')); ?></h3>
                <p><?php echo as_e(t('partner_asp_t')); ?></p>
                <span class="partner-cta"><?php echo as_e(t('apply_now')); ?> →</span>
            </a>
            <a class="partner-card" href="<?php echo as_e($asLinks['vendor_reg']); ?>">
                <span class="partner-icon" aria-hidden="true">🏪</span>
                <h3><?php echo as_e(t('partner_vendor')); ?></h3>
                <p><?php echo as_e(t('partner_vendor_t')); ?></p>
                <span class="partner-cta"><?php echo as_e(t('apply_now')); ?> →</span>
            </a>
            <a class="partner-card" href="<?php echo as_e($asLinks['dist_reg']); ?>">
                <span class="partner-icon" aria-hidden="true">🤝</span>
                <h3><?php echo as_e(t('partner_dist')); ?></h3>
                <p><?php echo as_e(t('partner_dist_t')); ?></p>
                <span class="partner-cta"><?php echo as_e(t('apply_now')); ?> →</span>
            </a>
        </div>
    </div>
</section>

<!-- 7. Help & Tutorials (permanent section, required by client) -->
<?php
$homeVideos = [];
try {
    $homePdo = as_db();
    if ($homePdo) {
        $vStmt = $homePdo->query(
            'SELECT title, description, video_url, category FROM videos
             WHERE is_active = 1 ORDER BY display_order ASC, id DESC LIMIT 6'
        );
        $homeVideos = $vStmt ? $vStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }
} catch (Throwable $ignored) {
    $homeVideos = [];
}
?>
<section class="section" id="help" aria-labelledby="helpTitle">
    <div class="container">
        <div class="section-header">
            <h2 class="section-title" id="helpTitle"><?php echo as_e(t('help_title')); ?></h2>
            <p class="section-subtitle"><?php echo as_e(t('help_sub')); ?></p>
        </div>
        <div class="tutorial-grid">
            <?php if ($homeVideos): ?>
                <?php foreach ($homeVideos as $hv): ?>
                    <?php $vUrl = as_content_link($hv['video_url'] ?? '', $basePath); ?>
                    <div class="tutorial-card">
                        <span class="tutorial-icon" aria-hidden="true">🎥</span>
                        <h3><?php echo as_e((string) $hv['title']); ?></h3>
                        <?php if (!empty($hv['description'])): ?>
                            <p><?php echo as_e((string) $hv['description']); ?></p>
                        <?php elseif (!empty($hv['category'])): ?>
                            <p><?php echo as_e((string) $hv['category']); ?></p>
                        <?php endif; ?>
                        <?php if ($vUrl !== ''): ?>
                            <a class="tutorial-status" href="<?php echo as_e($vUrl); ?>" target="_blank" rel="noopener noreferrer">▶ Watch Tutorial →</a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($tutorialGroups as [$icon, $title, $desc]): ?>
                    <div class="tutorial-card">
                        <span class="tutorial-icon" aria-hidden="true"><?php echo $icon; ?></span>
                        <h3><?php echo as_e($title); ?></h3>
                        <p><?php echo as_e($desc); ?></p>
                        <span class="tutorial-status">▶ Videos coming soon</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
