<?php
/**
 * Public Authorised Service Provider (ASP) Details Page
 * Owners: Ketaki Tagad (Provider Details), Chirag Bangal (Privacy Enforcement)
 *
 * Strictly displays only approved, currently active providers and shows their
 * primary contact number without exposing applicant email or admin-only data.
 */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/asp_lib.php';
require __DIR__ . '/includes/layout.php';

$id = (int) get_str('id', '0');
$provider = asp_get_public_provider($pdo, $id);

if (!$provider) {
    http_response_code(404);
    asp_render_public_top('Provider Not Found', 'search');
    ?>
    <section class="asp-card asp-card-narrow">
      <h1 style="margin-top:0">Service Provider Unavailable</h1>
      <p>The requested service provider was not found or is not currently active on the public directory.</p>
      <a class="asp-btn asp-btn-blue" href="index.php">← Back to Provider Search</a>
    </section>
    <?php
    asp_render_public_bottom();
    exit;
}

$pageTitle = $provider['business_name'];
$addressParts = array_filter([
    trim((string) ($provider['address'] ?? '')),
    trim((string) ($provider['city'] ?? '')),
    trim((string) ($provider['district'] ?? '')),
    trim((string) ($provider['pincode'] ?? '')),
], static fn($part) => $part !== '');
$completeAddress = implode(', ', $addressParts);
$mapUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($completeAddress);
asp_render_public_top($pageTitle, 'search');
?>
<p style="margin:0 0 1rem"><a href="index.php">← Back to Provider Search</a></p>

<article class="asp-card asp-card-narrow">
  <div class="asp-actions" style="justify-content:space-between;margin-bottom:.75rem">
    <span class="asp-pill">
      <?= e($provider['category_name'] ?? 'Service Provider') ?>
      <?php if (!empty($provider['subcategory_name'])): ?> · <?= e($provider['subcategory_name']) ?><?php endif; ?>
    </span>
    <?= asp_status_badge('approved') ?>
  </div>

  <h1 style="margin:0 0 1rem"><?= e($provider['business_name']) ?></h1>

  <dl class="asp-kv">
    <?php if (!empty($provider['asp_code'])): ?>
      <dt>ASP Code</dt>
      <dd><strong><?= e($provider['asp_code']) ?></strong></dd>
    <?php endif; ?>

    <dt>Category</dt>
    <dd>
      <?= e($provider['category_name'] ?? '—') ?>
      <?php if (!empty($provider['subcategory_name'])): ?>
        (<?= e($provider['subcategory_name']) ?>)
      <?php endif; ?>
    </dd>

    <dt>Complete Address</dt>
    <dd><?= e($completeAddress ?: 'Address unavailable') ?></dd>

    <?php if (!empty($provider['city'])): ?><dt>City / Town</dt><dd><?= e($provider['city']) ?></dd><?php endif; ?>
    <?php if (!empty($provider['district'])): ?><dt>District</dt><dd><?= e($provider['district']) ?></dd><?php endif; ?>

    <dt>Pincode</dt>
    <dd><?= e($provider['pincode']) ?></dd>

    <?php if (!empty($provider['contact_number'])): ?>
      <?php $publicPhone = preg_replace('/\D+/', '', (string) $provider['contact_number']); ?>
      <dt>Contact Number</dt>
      <dd><a href="tel:<?= e($publicPhone) ?>"><?= e($provider['contact_number']) ?></a></dd>
    <?php endif; ?>

    <?php if (!empty($provider['approved_at'])): ?>
      <dt>Approved On</dt>
      <dd><?= e(date('d M Y', strtotime((string) $provider['approved_at']))) ?></dd>
    <?php endif; ?>
  </dl>
  <div class="asp-actions"><a class="asp-btn asp-btn-blue" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">Google Maps directions</a></div>
</article>
<?php
asp_render_public_bottom();
