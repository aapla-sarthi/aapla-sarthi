<?php
/**
 * Protected Authorised Service Provider (ASP) Dashboard (Team C).
 * Connects approved ASPs to Team D's discount submission & history workflows.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';

require_role(['asp'], 'login.php');

$uid = (int) current_user_id();
$pdo = get_db_connection();

$stmt = $pdo->prepare(
    "SELECT sp.*, bc.name AS category_name, bsc.name AS subcategory_name
       FROM service_providers sp
       LEFT JOIN business_categories bc ON bc.id = sp.category_id
       LEFT JOIN business_subcategories bsc ON bsc.id = sp.subcategory_id
      WHERE sp.user_id = ? LIMIT 1"
);
$stmt->execute([$uid]);
$asp = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$asp || $asp['approval_status'] !== 'approved' || $asp['activation_status'] !== 'active') {
    logout_user();
    header('Location: login.php', true, 302);
    exit;
}

$basePath = '../../';
$pageTitle = 'ASP Dashboard';
$activeNav = 'providers';
require_once __DIR__ . '/../../includes/header.php';
?>
<section class="section" style="padding:2rem 0">
  <div class="container" style="max-width:1040px">
    <div style="background:#173A8A;color:#fff;border-radius:12px;padding:1.5rem;margin-bottom:1.25rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem">
      <div>
        <h1 style="margin:0 0 .25rem;font-size:1.5rem"><?php echo as_e((string) $asp['business_name']); ?></h1>
        <p style="margin:0;opacity:.9">ASP Code: <strong><?php echo as_e((string) ($asp['asp_code'] ?? 'Pending')); ?></strong> · Category: <?php echo as_e((string) ($asp['category_name'] ?? 'General')); ?></p>
      </div>
      <form method="post" action="logout.php" style="margin:0">
        <?php echo csrf_input(); ?>
        <button type="submit" style="background:#FFDF00;color:#0f172a;border:0;padding:.55rem 1rem;border-radius:8px;font-weight:700;cursor:pointer">Logout</button>
      </form>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem;margin-bottom:1.25rem">
      <div style="background:#fff;border:1px solid #d9e1f0;border-radius:10px;padding:1.25rem">
        <h2 style="margin:0 0 .5rem;color:#173A8A;font-size:1.1rem">Record Discount Transaction</h2>
        <p style="margin:0 0 .85rem;color:#475569;font-size:.92rem">Submit partner discount entries using Team D's verified matching workflow.</p>
        <a href="../discounts/entry.php" style="display:inline-block;background:#FFDF00;color:#0f172a;padding:.55rem 1rem;border-radius:8px;font-weight:700;text-decoration:none">Open Discount Entry →</a>
      </div>
      <div style="background:#fff;border:1px solid #d9e1f0;border-radius:10px;padding:1.25rem">
        <h2 style="margin:0 0 .5rem;color:#173A8A;font-size:1.1rem">Discount History &amp; Matching</h2>
        <p style="margin:0 0 .85rem;color:#475569;font-size:.92rem">View confirmed, pending-match, and disputed discount transactions.</p>
        <a href="../discounts/history/index.php" style="display:inline-block;background:#173A8A;color:#fff;padding:.55rem 1rem;border-radius:8px;font-weight:700;text-decoration:none">View Discount History →</a>
      </div>
    </div>

    <div style="background:#fff;border:1px solid #d9e1f0;border-radius:10px;padding:1.25rem">
      <h2 style="margin:0 0 .75rem;color:#173A8A;font-size:1.1rem">Business Profile &amp; Tie-Up Status</h2>
      <p style="margin:.25rem 0"><strong>Contact Person:</strong> <?php echo as_e((string) $asp['contact_person']); ?> (<?php echo as_e((string) $asp['contact_number']); ?>)</p>
      <p style="margin:.25rem 0"><strong>Address:</strong> <?php echo as_e((string) $asp['address']); ?>, Pincode <?php echo as_e((string) $asp['pincode']); ?></p>
      <p style="margin:.25rem 0"><strong>Approved Discount:</strong> <?php echo as_e((string) ($asp['discount_text'] ?: ($asp['discount_percent'] . '%'))); ?></p>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
