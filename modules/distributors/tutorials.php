<?php
/**
 * Help & Tutorials — Permanent Video Tutorial Section (Team E).
 *
 * Permanently available, mobile-friendly video guidance for Distributors,
 * linked from the Distributor navigation bar and Login Dashboard.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$pdo = dist_get_pdo();
$schema = new SchemaAdapter($pdo);
$loggedInDist = dist_current_distributor($pdo, $schema);

$selectedCategory = trim((string) ($_GET['category'] ?? 'all'));

$categories = [
    'all' => 'All Tutorials',
    'distributor' => 'Distributor Tutorials',
    'member' => 'Member Tutorials',
    'vendor' => 'Vendor Tutorials',
    'asp' => 'Authorised Service Provider Tutorials',
    'discounts' => 'Discount & Service Entry Tutorials',
    'other' => 'Other Important Website Tutorials',
];

if (!array_key_exists($selectedCategory, $categories)) {
    $selectedCategory = 'all';
}

$tutorials = [
    [
        'id' => 'dist-reg',
        'category' => 'distributor',
        'title' => 'Distributor Registration & Account Activation',
        'description' => 'Step-by-step guide to applying as a Distributor, Admin approval (DIS ID), and activating your login.',
        'duration' => '03:15',
        'video_url' => '',
    ],
    [
        'id' => 'dist-dash',
        'category' => 'distributor',
        'title' => 'Using the Distributor Dashboard, Ledger & CSV Export',
        'description' => 'How to track linked Vendors, Members, IST date filters, 16-column ledger records, and commission payouts.',
        'duration' => '04:20',
        'video_url' => '',
    ],
    [
        'id' => 'member-reg',
        'category' => 'member',
        'title' => 'Member Registration, Health Cards & Gold Cards',
        'description' => 'Overview of Free Health Awareness, Health Card (H-prefix), and Gold Card (G-prefix) registrations.',
        'duration' => '03:45',
        'video_url' => '',
    ],
    [
        'id' => 'vendor-reg',
        'category' => 'vendor',
        'title' => 'Authorised Vendor Registration & Referral Linking',
        'description' => 'How Authorised Vendors register and how Distributor-linked Vendor registrations earn commissions.',
        'duration' => '03:10',
        'video_url' => '',
    ],
    [
        'id' => 'asp-reg',
        'category' => 'asp',
        'title' => 'Authorised Service Provider (ASP) Search & Registration',
        'description' => 'How to search approved ASPs by category/location and complete ASP onboarding.',
        'duration' => '03:30',
        'video_url' => '',
    ],
    [
        'id' => 'discount-entry',
        'category' => 'discounts',
        'title' => 'Discount & Service Entry Process',
        'description' => 'How Health Card and Gold Card discounts and service entries are recorded and verified.',
        'duration' => '02:55',
        'video_url' => '',
    ],
    [
        'id' => 'other-portal',
        'category' => 'other',
        'title' => 'Password Reset, Profile Security & Mobile Usage',
        'description' => 'Using forgot-password recovery and navigating Aapla Sarthi smoothly on smartphones.',
        'duration' => '02:30',
        'video_url' => '',
    ],
];

$visibleTutorials = array_values(array_filter(
    $tutorials,
    static fn(array $item): bool => $selectedCategory === 'all' || $item['category'] === $selectedCategory
));

dist_render_public_top('Help & Tutorials', 'tutorials', $pdo, $schema, $loggedInDist);
?>
<section class="card">
  <div class="page-head">
    <div>
      <h1>Help &amp; Tutorials</h1>
      <p class="hint">Permanent, mobile-friendly video guides for Aapla Sarthi Distributors, Vendors, Members, and Service Providers.</p>
    </div>
    <?php if ($loggedInDist): ?>
      <a class="btn btn-light" href="index.php">← Back to Dashboard</a>
    <?php else: ?>
      <a class="btn btn-blue" href="login.php">Distributor Login</a>
    <?php endif; ?>
  </div>

  <div class="tutorial-cats" role="navigation" aria-label="Tutorial categories">
    <?php foreach ($categories as $slug => $label): ?>
      <a class="btn btn-sm <?= $selectedCategory === $slug ? 'btn-primary' : 'btn-light' ?>"
         href="tutorials.php?category=<?= e($slug) ?>">
        <?= e($label) ?>
      </a>
    <?php endforeach; ?>
  </div>

  <div class="tutorial-grid">
    <?php foreach ($visibleTutorials as $item): ?>
      <article class="tutorial-card">
        <div class="tutorial-player">
          <?php if ($item['video_url'] !== ''): ?>
            <video controls playsinline preload="metadata" src="<?= e($item['video_url']) ?>"></video>
          <?php else: ?>
            <div class="tutorial-placeholder">
              <span class="badge badge-pending">Video Ready Slot</span>
              <strong><?= e($categories[$item['category']] ?? 'Tutorial') ?></strong>
              <small>Duration: <?= e($item['duration']) ?> · Mobile-friendly 16:9 player</small>
            </div>
          <?php endif; ?>
        </div>
        <div class="tutorial-body">
          <div class="tutorial-meta">
            <span class="badge"><?= e($categories[$item['category']] ?? 'Tutorial') ?></span>
            <span class="hint" style="margin:0"><?= e($item['duration']) ?></span>
          </div>
          <h3><?= e($item['title']) ?></h3>
          <p><?= e($item['description']) ?></p>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php
dist_render_public_bottom();
