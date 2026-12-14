<?php
/**
 * Central Advertisement Slider (Team A – works with Team G's Admin → Advertisements)
 *
 * Any page can show the ads that Admin assigned to its location:
 *
 *     require_once __DIR__ . '/../../includes/ad_slider.php';
 *     as_render_ad_slider('vendor_registration');
 *
 * Location codes (database/seed.sql → advertisement_locations):
 *   home, about, health_card_registration, gold_card_registration,
 *   vendor_registration, distributor_registration, asp_application,
 *   asp_search, member_dashboard, vendor_dashboard, distributor_dashboard,
 *   asp_dashboard
 *
 * Data source:
 *   1. Live ads from the `advertisements` tables (active, inside start/end dates,
 *      mapped to this location, in Admin's display order).
 *   2. If the database is not reachable or has no ads for this location,
 *      the $fallback list passed in is shown (or nothing at all).
 *
 * Clicks: every database ad links through includes/ad_click.php?id=…, which adds 1
 * to advertisements.click_count and then opens the ad's destination. This is
 * what fills the "Clicks" column in Admin → Reports → Advertising.
 */

require_once __DIR__ . '/i18n.php';

if (!function_exists('as_db')) {
    /** Shared PDO from Team G's config/db.php, or null if the database is not available. */
    function as_db(): ?PDO
    {
        static $pdo = false;
        if ($pdo !== false) {
            return $pdo;
        }
        $pdo = null;
        $dbFile = dirname(__DIR__) . '/config/db.php';
        if (!is_file($dbFile)) {
            return null;
        }
        try {
            require_once $dbFile;
            if (function_exists('get_db_connection')) {
                $pdo = get_db_connection();
            }
        } catch (Throwable $ex) {
            error_log('[Team A ads] Database not available: ' . $ex->getMessage());
            $pdo = null;
        }
        return $pdo;
    }
}

if (!function_exists('as_get_ads')) {
    /**
     * Live ads for one location, newest Admin settings applied.
     * Returns a list of ['id','image','title','text','url','interval'].
     */
    function as_get_ads(string $location, ?string $basePath = null): array
    {
        $pdo = as_db();
        if (!$pdo) {
            return [];
        }
        $basePath = $basePath ?? as_base_path();

        $stmt = $pdo->prepare(
            'SELECT a.id, a.title, a.description, a.image_path, a.destination_url, a.sliding_interval_seconds
               FROM advertisements a
               JOIN advertisement_location_map m ON m.advertisement_id = a.id
               JOIN advertisement_locations l    ON l.id = m.location_id
              WHERE l.code = :code
                AND l.is_active = 1 AND m.is_active = 1 AND a.is_active = 1
                AND (a.start_date IS NULL OR a.start_date <= NOW())
                AND (a.end_date   IS NULL OR a.end_date   >= NOW())
              ORDER BY m.display_order ASC, a.display_order ASC, a.id DESC
              LIMIT 15'
        );
        $stmt->execute([':code' => $location]);

        $ads = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Only show images Admin uploaded (assets/uploads/...), never outside paths.
            $img = ltrim(str_replace('\\', '/', (string) $row['image_path']), '/');
            if ($img === '' || str_contains($img, '..') || !str_starts_with($img, 'assets/uploads/')) {
                continue;
            }
            $hasLink = trim((string) $row['destination_url']) !== '';
            $ads[] = [
                'id'       => (int) $row['id'],
                'image'    => $basePath . $img,
                'title'    => (string) $row['title'],
                'text'     => (string) ($row['description'] ?? ''),
                'url'      => $hasLink ? $basePath . 'includes/ad_click.php?id=' . (int) $row['id'] : '',
                'interval' => max(1, (int) $row['sliding_interval_seconds']) * 1000,
            ];
        }
        return $ads;
    }
}

if (!function_exists('as_render_ad_slider')) {
    /**
     * Prints the slider. Each ad: ['image' => '', 'title' => '', 'text' => '', 'url' => ''].
     * Prints nothing when there are no ads.
     */
    function as_render_ad_slider(string $location, array $fallback = [], int $intervalMs = 5000): void
    {
        $ads = [];
        try {
            $ads = as_get_ads($location);
        } catch (Throwable $ex) {
            error_log('[Team A ads] Could not load ads for ' . $location . ': ' . $ex->getMessage());
            $ads = [];
        }
        if ($ads) {
            $intervalMs = (int) ($ads[0]['interval'] ?? $intervalMs);
        } else {
            $ads = $fallback;
        }
        if (!$ads) {
            return;
        }
        $isExternal = static fn(string $u): bool => (bool) preg_match('#^https?://#i', $u);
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
                    $attrs = '';
                    if ($url !== '') {
                        $attrs = 'href="' . as_e($url) . '"';
                        if ($isExternal($url)) {
                            $attrs .= ' target="_blank" rel="noopener noreferrer"';
                        }
                    }
                    ?>
                    <<?php echo $tag; ?> class="ad-slide<?php echo $i === 0 ? ' is-active' : ''; ?>"
                        <?php echo $attrs; ?>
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
