<?php
/**
 * Help & Tutorials (Team A, 22 Dec – sir's "Permanent Video Tutorial Section" requirement)
 *
 * One place for every tutorial on the website:
 *   - VIDEOS come from Admin → Website content → Videos (each video's Category decides its tab).
 *   - WRITTEN step-by-step tutorials live in includes/tutorials_content.php.
 *     Other teams: send your steps to Team A, or add an entry there in the same format.
 *
 * Used by:
 *   - modules/home/help.php           (the full Help & Tutorials page, linked from the main menu)
 *   - as_render_tutorials_block()     (small box for login dashboards – one line, see below)
 *
 * Dashboard teams – to show your users their tutorials, after header.php is included add:
 *     require_once __DIR__ . '/../../includes/tutorials.php';
 *     as_render_tutorials_block('member', $basePath);   // or 'asp', 'vendor', 'distributor'
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ad_slider.php';     // as_db()
require_once __DIR__ . '/site_content.php';  // as_content_link()

if (!function_exists('as_tutorial_categories')) {
    /**
     * Tabs on the Help page. 'db' = the Category name chosen in Admin → Videos
     * (same names Admin already offers, plus "Admin Tutorials" which can be typed in).
     */
    function as_tutorial_categories(): array
    {
        return [
            'member'      => ['icon' => '👤', 'label' => 'tutcat_member',      'db' => 'Member Tutorials'],
            'asp'         => ['icon' => '🏥', 'label' => 'tutcat_asp',         'db' => 'Authorised Service Provider Tutorials'],
            'vendor'      => ['icon' => '🏪', 'label' => 'tutcat_vendor',      'db' => 'Vendor Tutorials'],
            'distributor' => ['icon' => '🤝', 'label' => 'tutcat_distributor', 'db' => 'Distributor Tutorials'],
            'discount'    => ['icon' => '🧾', 'label' => 'tutcat_discount',    'db' => 'Discount & Service Entry Tutorials'],
            'other'       => ['icon' => '❓', 'label' => 'tutcat_other',       'db' => 'Other Website Tutorials'],
            'admin'       => ['icon' => '⚙️', 'label' => 'tutcat_admin',       'db' => 'Admin Tutorials'],
        ];
    }
}

if (!function_exists('as_tutorial_category_key')) {
    /** Admin category text → tab key. Unknown or empty categories go to "other". */
    function as_tutorial_category_key(?string $dbCategory, string $title = ''): string
    {
        $c = strtolower(trim((string) $dbCategory));
        // Vague category ("Tutorial", "Video", empty…) → guess the tab from the video title instead
        if (in_array($c, ['', 'tutorial', 'tutorials', 'video', 'videos', 'help', 'guide', 'general'], true)) {
            $c = strtolower($title);
        }
        foreach (as_tutorial_categories() as $key => $cat) {
            if ($c === strtolower($cat['db'])) {
                return $key;
            }
        }
        // Loose matches for categories typed by hand in Admin
        // Most specific roles first, so "How vendors add members" goes to Vendors
        $map = ['admin' => 'admin', 'distributor' => 'distributor', 'vendor' => 'vendor', 'asp' => 'asp',
                'service provider' => 'asp', 'discount' => 'discount', 'service entry' => 'discount', 'member' => 'member'];
        foreach ($map as $needle => $key) {
            if ($c !== '' && strpos($c, $needle) !== false) {
                return $key;
            }
        }
        return 'other';
    }
}

if (!function_exists('as_youtube_id')) {
    /** YouTube video ID from watch / youtu.be / shorts / embed links, or '' if not YouTube. */
    function as_youtube_id(?string $url): string
    {
        $url = trim((string) $url);
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
            return $m[1];
        }
        return '';
    }
}

if (!function_exists('as_get_tutorials')) {
    /**
     * All tutorials (videos from Admin + written ones), optionally for one tab.
     * Each item: key, cat, title, desc, steps[], video_url, yt, source.
     */
    function as_get_tutorials(?string $onlyCat = null): array
    {
        $items = [];

        // 1) Videos from Admin → Videos ("Homepage" videos belong to the homepage video strip, not here)
        try {
            $pdo = as_db();
            if ($pdo) {
                $stmt = $pdo->query(
                    "SELECT id, title, description, video_url, category FROM videos
                     WHERE is_active = 1 AND LOWER(TRIM(COALESCE(category, ''))) <> 'homepage'
                     ORDER BY display_order ASC, id DESC"
                );
                foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $v) {
                    $items[] = [
                        'key'       => 'v' . (int) $v['id'],
                        'cat'       => as_tutorial_category_key($v['category'] ?? '', (string) $v['title']),
                        'title'     => (string) $v['title'],
                        'desc'      => (string) ($v['description'] ?? ''),
                        'steps'     => [],
                        'video_url' => (string) $v['video_url'],
                        'yt'        => as_youtube_id($v['video_url']),
                        'source'    => 'video',
                    ];
                }
            }
        } catch (Throwable $ignored) {
            // No database – written tutorials still show.
        }

        // 2) Written step-by-step tutorials
        $written = require __DIR__ . '/tutorials_content.php';
        foreach ($written as $w) {
            $video = (string) ($w['video'] ?? '');
            $items[] = [
                'key'       => 'w-' . $w['id'],
                'cat'       => isset(as_tutorial_categories()[$w['cat']]) ? $w['cat'] : 'other',
                'title'     => (string) $w['title'],
                'desc'      => (string) ($w['intro'] ?? ''),
                'steps'     => (array) ($w['steps'] ?? []),
                'images'    => (array) ($w['images'] ?? []),
                'tip'       => (string) ($w['tip'] ?? ''),
                'video_url' => $video,
                'yt'        => as_youtube_id($video),
                'source'    => 'written',
            ];
        }

        if ($onlyCat !== null) {
            $items = array_values(array_filter($items, static fn($t) => $t['cat'] === $onlyCat));
        }
        return $items;
    }
}

if (!function_exists('as_render_tutorial_card')) {
    /** One tutorial: video (plays on the page, loads only when tapped) + written steps. */
    function as_render_tutorial_card(array $t, string $basePath, bool $showCat = true): void
    {
        $cats = as_tutorial_categories();
        $cat  = $cats[$t['cat']] ?? $cats['other'];
        $link = as_content_link($t['video_url'], $basePath);
        ?>
        <article class="tut-card" id="tut-<?php echo as_e($t['key']); ?>" data-tut-cat="<?php echo as_e($t['cat']); ?>">
            <?php if ($t['yt'] !== ''): ?>
                <button type="button" class="tut-video" data-yt="<?php echo as_e($t['yt']); ?>"
                        aria-label="<?php echo as_e(t('help_play') . ': ' . $t['title']); ?>">
                    <img src="https://i.ytimg.com/vi/<?php echo as_e($t['yt']); ?>/hqdefault.jpg" alt="" loading="lazy">
                    <span class="tut-play" aria-hidden="true">▶</span>
                </button>
            <?php endif; ?>
            <div class="tut-body">
                <?php if ($showCat): ?>
                    <span class="tut-chip"><?php echo $cat['icon']; ?> <?php echo as_e(t($cat['label'])); ?></span>
                <?php endif; ?>
                <h3 class="tut-title"><?php echo as_e($t['title']); ?></h3>
                <?php if ($t['desc'] !== ''): ?>
                    <p class="tut-desc"><?php echo nl2br(as_e($t['desc'])); ?></p>
                <?php endif; ?>
                <?php if ($t['steps']): ?>
                    <details class="tut-steps" <?php echo $t['yt'] === '' ? 'open' : ''; ?>>
                        <summary><?php echo as_e(t('help_steps')); ?> (<?php echo count($t['steps']); ?>)</summary>
                        <ol>
                            <?php foreach ($t['steps'] as $step): ?>
                                <li><?php echo as_e((string) $step); ?></li>
                            <?php endforeach; ?>
                        </ol>
                        <?php if (!empty($t['images'])): ?>
                            <div class="tut-screens" style="display:grid;gap:0.75rem;margin-top:0.75rem;">
                                <?php foreach ($t['images'] as $img): ?>
                                    <figure style="margin:0;">
                                        <img src="<?php echo as_e($basePath . ltrim((string) ($img['src'] ?? ''), '/')); ?>"
                                             alt="<?php echo as_e((string) ($img['alt'] ?? $t['title'])); ?>"
                                             loading="lazy"
                                             style="width:100%;height:auto;border:1px solid #e2e8f0;border-radius:8px;display:block;">
                                        <?php if (!empty($img['caption'])): ?>
                                            <figcaption style="font-size:0.85rem;color:#475569;margin-top:0.25rem;"><?php echo as_e((string) $img['caption']); ?></figcaption>
                                        <?php endif; ?>
                                    </figure>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($t['tip'])): ?>
                            <p class="tut-tip">💡 <?php echo as_e($t['tip']); ?></p>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
                <?php if ($link !== '' && $t['yt'] === ''): ?>
                    <a class="btn btn-outline tut-open" href="<?php echo as_e($link); ?>" target="_blank" rel="noopener noreferrer">▶ <?php echo as_e(t('help_watch')); ?></a>
                <?php elseif ($link !== ''): ?>
                    <a class="tut-yt-link" href="<?php echo as_e($link); ?>" target="_blank" rel="noopener noreferrer"><?php echo as_e(t('help_open_yt')); ?> ↗</a>
                <?php endif; ?>
            </div>
        </article>
        <?php
    }
}

if (!function_exists('as_render_tutorials_block')) {
    /**
     * Small "Help & Tutorials" box for a login dashboard.
     * $cat: 'member', 'asp', 'vendor', 'distributor' (members also get Discount tutorials).
     */
    function as_render_tutorials_block(string $cat, string $basePath, int $limit = 3): void
    {
        // Admin-only tutorials must never render inside member/ASP/vendor/distributor dashboard blocks.
        if ($cat === 'admin') {
            return;
        }
        $cats = as_tutorial_categories();
        if (!isset($cats[$cat])) {
            $cat = 'other';
        }
        $items = array_values(array_filter(as_get_tutorials($cat), static fn($t) => $t['cat'] !== 'admin'));
        if ($cat === 'member') {
            $items = array_merge($items, as_get_tutorials('discount'));
        }
        $total = count($items);
        $items = array_slice($items, 0, max(1, $limit));
        $all   = $basePath . 'modules/home/help.php?cat=' . rawurlencode($cat);
        ?>
        <section class="tut-block" aria-labelledby="tutBlockTitle-<?php echo as_e($cat); ?>">
            <div class="tut-block-head">
                <h2 id="tutBlockTitle-<?php echo as_e($cat); ?>">🎓 <?php echo as_e(t('help_dash_title')); ?></h2>
                <a href="<?php echo as_e($all); ?>"><?php echo as_e(t('help_see_all')); ?><?php echo $total > count($items) ? ' (' . $total . ')' : ''; ?> →</a>
            </div>
            <?php if ($items): ?>
                <div class="tut-grid tut-grid-sm">
                    <?php foreach ($items as $t) { as_render_tutorial_card($t, $basePath, false); } ?>
                </div>
            <?php else: ?>
                <p class="tut-empty"><?php echo as_e(t('help_empty')); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }
}
