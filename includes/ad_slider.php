<?php
/**
 * Central Advertisement Slider (Team A – coordinate with Team G)
 *
 * Any page can show the shared ad slider with:
 *
 *     require_once __DIR__ . '/../../includes/ad_slider.php';
 *     as_render_ad_slider('home');          // location key, e.g. home, health_card, vendor_dashboard
 *
 * Data source:
 *   1. If Team G's loader function `as_get_ads(string $location): array` exists
 *      (reading the `advertisements` + `advertisement_locations` tables), it is used.
 *   2. Otherwise the $fallback list passed in is shown.
 *   3. If there is nothing to show, the slider is not printed at all.
 *
 * Each ad is an array: ['image' => 'relative/path.jpg', 'title' => '', 'text' => '', 'url' => '']
 */


require_once __DIR__ . '/i18n.php';

if (!function_exists('as_render_ad_slider')) {
    function as_render_ad_slider(string $location, array $fallback = [], int $intervalMs = 5000): void
    {
        $ads = [];
        if (function_exists('as_get_ads')) {
            try {
                $ads = (array) as_get_ads($location);
            } catch (Throwable $ex) {
                $ads = [];
            }
        }
        if (!$ads) {
            $ads = $fallback;
        }
        if (!$ads) {
            return;
        }
        ?>
        <div class="ad-slider" data-ad-slider data-interval="<?php echo (int) $intervalMs; ?>" data-location="<?php echo as_e($location); ?>" aria-roledescription="carousel">
            <div class="ad-slides">
                <?php foreach (array_values($ads) as $i => $ad): ?>
                    <?php
                    $img   = (string) ($ad['image'] ?? '');
                    $title = (string) ($ad['title'] ?? '');
                    $text  = (string) ($ad['text'] ?? '');
                    $url   = (string) ($ad['url'] ?? '');
                    $tag   = $url !== '' ? 'a' : 'div';
                    ?>
                    <<?php echo $tag; ?> class="ad-slide<?php echo $i === 0 ? ' is-active' : ''; ?>"
                        <?php echo $url !== '' ? 'href="' . as_e($url) . '"' : ''; ?>
                        aria-roledescription="slide" aria-label="<?php echo ($i + 1) . ' / ' . count($ads); ?>">
                        <?php if ($img !== ''): ?>
                            <img src="<?php echo as_e($img); ?>" alt="<?php echo as_e($title); ?>" loading="<?php echo $i === 0 ? 'eager' : 'lazy'; ?>">
                        <?php endif; ?>
                        <?php if ($title !== '' || $text !== ''): ?>
                            <span class="ad-caption">
                                <?php if ($title !== ''): ?><strong><?php echo as_e($title); ?></strong><?php endif; ?>
                                <?php if ($text !== ''): ?><span><?php echo as_e($text); ?></span><?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </<?php echo $tag; ?>>
                <?php endforeach; ?>
            </div>
            <?php if (count($ads) > 1): ?>
                <div class="ad-controls">
                    <button type="button" class="slider-btn" data-slider-prev aria-label="Previous">&lsaquo;</button>
                    <div class="slider-dots" data-slider-dots></div>
                    <button type="button" class="slider-btn" data-slider-next aria-label="Next">&rsaquo;</button>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
