<?php
/**
 * Help & Tutorials — Permanent Video Tutorial Section (Team E).
 *
 * Permanently available, mobile-friendly video guidance with English, Hindi,
 * and Marathi language selection before watching.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$loggedInDist = null;
$actorId = dist_current_actor_user_id();
if ($actorId !== null) {
    $loggedInDist = dist_find_active_distributor_by_user_id($pdo, $actorId, $distSchema);
} elseif (!empty($_SESSION['dist_user']['id'])) {
    $loggedInDist = dist_find_active_distributor_by_user_id($pdo, (int) $_SESSION['dist_user']['id'], $distSchema);
}

$selectedCategory = trim((string) ($_GET['category'] ?? 'all'));
$selectedLang = trim((string) ($_GET['lang'] ?? 'en'));
$langLabels = ['en' => 'English', 'hi' => 'हिन्दी (Hindi)', 'mr' => 'मराठी (Marathi)'];
if (!array_key_exists($selectedLang, $langLabels)) {
    $selectedLang = 'en';
}

$categories = [
    'all' => 'All Tutorials',
    'distributor' => 'Distributor Tutorials',
    'vendor' => 'Vendor Tutorials',
    'member' => 'Member Tutorials',
    'asp' => 'Authorised Service Provider Tutorials',
    'discounts' => 'Discount & Service Entry Tutorials',
    'other' => 'Other Important Website Tutorials',
];

if (!array_key_exists($selectedCategory, $categories)) {
    $selectedCategory = 'all';
}

$catalog = dist_tutorial_catalog();
try {
    $dbVids = $pdo->query("SELECT id, title, description, video_url, category FROM videos WHERE is_active = 1 ORDER BY display_order ASC, id DESC LIMIT 30")->fetchAll();
    foreach ($dbVids as $vRow) {
        $catRaw = strtolower((string) ($vRow['category'] ?? 'other'));
        $catSlug = str_contains($catRaw, 'distributor') ? 'distributor'
            : (str_contains($catRaw, 'vendor') ? 'vendor'
            : (str_contains($catRaw, 'member') ? 'member'
            : (str_contains($catRaw, 'service provider') || str_contains($catRaw, 'asp') ? 'asp'
            : (str_contains($catRaw, 'discount') ? 'discounts' : 'other'))));
        $vUrl = (string) ($vRow['video_url'] ?? '');
        $vData = ['title' => (string) $vRow['title'], 'desc' => (string) ($vRow['description'] ?? ''), 'video_url' => $vUrl];
        $catalog['db_video_' . (int) $vRow['id']] = [
            'category'       => $catSlug,
            'category_label' => (string) ($vRow['category'] ?: 'Tutorial'),
            'duration'       => 'Video',
            'langs'          => ['en' => $vData, 'hi' => $vData, 'mr' => $vData],
        ];
    }
} catch (Throwable $ignored) {
    // Fallback cleanly to built-in catalog.
}
$visibleTutorials = array_filter(
    $catalog,
    static fn(array $item): bool => $selectedCategory === 'all' || $item['category'] === $selectedCategory
);

dist_render_public_top('Help & Tutorials', 'tutorials', $pdo, $distSchema, $loggedInDist);
?>
<section class="card">
  <div class="page-head">
    <div>
      <h1>Help &amp; Tutorials</h1>
      <p class="hint">Select your preferred language (English, Hindi, or Marathi) and watch mobile-friendly video guides anytime.</p>
    </div>
    <?php if ($loggedInDist): ?>
      <a class="btn btn-light" href="index.php">← Back to Dashboard</a>
    <?php else: ?>
      <a class="btn btn-blue" href="login.php">Distributor Login</a>
    <?php endif; ?>
  </div>

  <div class="tutorial-lang-bar" role="navigation" aria-label="Default video language">
    <strong style="font-size:.88rem">Preferred Language:</strong>
    <?php foreach ($langLabels as $code => $label): ?>
      <a class="btn btn-sm <?= $selectedLang === $code ? 'btn-blue' : 'btn-light' ?>"
         href="tutorials.php?category=<?= e($selectedCategory) ?>&amp;lang=<?= e($code) ?>">
        <?= e($label) ?>
      </a>
    <?php endforeach; ?>
  </div>

  <div class="tutorial-cats" role="navigation" aria-label="Tutorial categories">
    <?php foreach ($categories as $slug => $label): ?>
      <a class="btn btn-sm <?= $selectedCategory === $slug ? 'btn-primary' : 'btn-light' ?>"
         href="tutorials.php?category=<?= e($slug) ?>&amp;lang=<?= e($selectedLang) ?>">
        <?= e($label) ?>
      </a>
    <?php endforeach; ?>
  </div>

  <div class="tutorial-grid">
    <?php foreach ($visibleTutorials as $key => $item): ?>
      <?php
        $langs = $item['langs'];
        $active = $langs[$selectedLang] ?? $langs['en'];
      ?>
      <article class="tutorial-card" data-tutorial-widget>
        <div class="tutorial-player" data-tut-player>
          <?php $vUrl = (string) ($active['video_url'] ?? ''); ?>
          <?php if ($vUrl !== '' && preg_match('/\.(mp4|webm|ogg)(\?.*)?$/i', $vUrl)): ?>
            <video controls playsinline preload="metadata" src="<?= e($vUrl) ?>"></video>
          <?php elseif ($vUrl !== ''): ?>
            <div class="tutorial-placeholder">
              <span class="badge badge-approved">Video Guide</span>
              <strong data-tut-player-title><?= e((string) $active['title']) ?></strong>
              <small data-tut-player-desc><?= e((string) $active['desc']) ?></small>
              <a class="btn btn-primary btn-sm" href="<?= e($vUrl) ?>" target="_blank" rel="noopener noreferrer">Open Video</a>
            </div>
          <?php else: ?>
            <div class="tutorial-placeholder">
              <span class="badge badge-pending" data-tut-lang-badge><?= e($langLabels[$selectedLang]) ?> Video</span>
              <strong data-tut-player-title><?= e((string) $active['title']) ?></strong>
              <small data-tut-player-desc><?= e((string) $active['desc']) ?></small>
              <small>Duration: <?= e((string) $item['duration']) ?> · Mobile-friendly 16:9 player</small>
            </div>
          <?php endif; ?>
        </div>
        <div class="tutorial-body">
          <div class="tutorial-meta">
            <span class="badge"><?= e((string) $item['category_label']) ?></span>
            <span class="hint" style="margin:0"><?= e((string) $item['duration']) ?></span>
          </div>
          <div class="tutorial-lang-bar" style="margin-bottom:.25rem">
            <?php foreach (['en' => 'EN', 'hi' => 'हिन्दी', 'mr' => 'मराठी'] as $code => $shortLabel): ?>
              <?php $lData = $langs[$code]; ?>
              <button type="button"
                      class="btn btn-sm <?= $code === $selectedLang ? 'btn-primary' : 'btn-light' ?>"
                      data-tut-lang="<?= e($code) ?>"
                      data-tut-title="<?= e((string) $lData['title']) ?>"
                      data-tut-desc="<?= e((string) $lData['desc']) ?>"
                      data-tut-video="<?= e((string) $lData['video_url']) ?>"
                      data-tut-duration="<?= e((string) $item['duration']) ?>"
                      aria-pressed="<?= $code === $selectedLang ? 'true' : 'false' ?>">
                <?= e($shortLabel) ?>
              </button>
            <?php endforeach; ?>
          </div>
          <h3 data-tut-card-title><?= e((string) $active['title']) ?></h3>
          <p data-tut-card-desc><?= e((string) $active['desc']) ?></p>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php
dist_render_public_bottom();
