<?php
/**
 * Privacy-Preserving Public Support Confirmation Page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/security.php';

$ref = strtoupper(trim((string) ($_GET['ref'] ?? '')));
if (!preg_match('/^SUP-\d{4}-[A-Z0-9]{6,10}$/', $ref)) {
    $ref = '';
}

$basePath = '../../';
$pageTitle = 'Support Confirmation';
$activeNav = 'support';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:2.5rem 0">
  <div class="container" style="max-width:620px">
    <div style="background:#fff;border:1px solid #d9e1f0;border-top:5px solid #15803d;border-radius:12px;padding:1.75rem;box-shadow:0 8px 24px rgba(23,58,138,.08)">
      <h1 style="margin:0 0 .5rem;color:#15803d;font-size:1.55rem">Support Request Received</h1>
      <p style="margin:0 0 1rem;color:#334155">
        Thank you. Your support request has been recorded and routed to our support team.
      </p>
      <?php if ($ref !== ''): ?>
        <div style="background:#f1f5f9;border:1px solid #cbd5e1;border-radius:8px;padding:.9rem 1rem;margin-bottom:1.25rem">
          <div style="font-size:.85rem;color:#64748b">Support Request Reference</div>
          <strong style="font-size:1.2rem;color:#173A8A"><?php echo as_e($ref); ?></strong>
        </div>
      <?php endif; ?>
      <a href="index.php" class="btn btn-primary" style="display:inline-block;background:#173A8A;color:#fff;padding:.65rem 1.25rem;border-radius:8px;text-decoration:none;font-weight:700">
        Submit Another Request
      </a>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
