<?php
/**
 * Public Support Request Form (Team A/G/Support).
 *
 * Strictly requires ONLY TWO user-entered fields:
 *   1. ID Card Number
 *   2. Type of Support Required
 * Accessible to both anonymous public visitors and logged-in members.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/auth.php';

start_secure_session();

$categories = [];
$memberCards = [];
$prefillCard = '';
$dbError = null;

try {
    $pdo = get_db_connection();
    $categories = $pdo->query(
        'SELECT id, category_code, name_en, name_mr, name_hi
           FROM support_categories
          WHERE is_active = 1
          ORDER BY display_order ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('is_logged_in') && is_logged_in()) {
        $uid = (int) current_user_id();
        if ($uid > 0) {
            $cStmt = $pdo->prepare(
                "SELECT mc.card_number, mc.card_type, mc.status
                   FROM member_cards mc
                   INNER JOIN members m ON m.id = mc.member_id
                  WHERE m.user_id = ?
                  ORDER BY mc.id DESC"
            );
            $cStmt->execute([$uid]);
            $memberCards = $cStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($memberCards) === 1) {
                $prefillCard = (string) $memberCards[0]['card_number'];
            }
        }
    }
} catch (Throwable $e) {
    error_log('[Support Form] ' . $e->getMessage());
    $dbError = 'Support categories are temporarily unavailable. Please try again shortly.';
}

$flashErr = $_SESSION['support_error'] ?? null;
unset($_SESSION['support_error']);

$basePath = '../../';
$pageTitle = 'Public Support';
$activeNav = 'support';
require_once __DIR__ . '/../../includes/header.php';
$lang = function_exists('as_lang') ? as_lang() : 'en';
?>
<section class="section" style="padding:2.5rem 0">
  <div class="container" style="max-width:680px">
    <div style="background:#fff;border:1px solid #d9e1f0;border-top:5px solid #FFDF00;border-radius:12px;padding:1.75rem;box-shadow:0 8px 24px rgba(23,58,138,.08)">
      <h1 style="margin:0 0 .35rem;color:#173A8A;font-size:1.65rem">Aapla Sarthi Support</h1>
      <p style="margin:0 0 1.25rem;color:#475569">Enter your ID Card Number and select the type of support required. No login or extra personal details are needed.</p>

      <?php if ($flashErr): ?>
        <div role="alert" style="background:#fbe3e1;border:1px solid #efb8b3;color:#7d1a14;padding:.75rem 1rem;border-radius:8px;margin-bottom:1rem">
          <?php echo as_e((string) $flashErr); ?>
        </div>
      <?php endif; ?>

      <?php if ($dbError): ?>
        <div role="alert" style="background:#fff7db;border:1px solid #f0d377;color:#7c4700;padding:.75rem 1rem;border-radius:8px;margin-bottom:1rem">
          <?php echo as_e($dbError); ?>
        </div>
      <?php endif; ?>

      <form method="post" action="submit.php" novalidate>
        <?php echo csrf_input(); ?>

        <div style="margin-bottom:1.1rem">
          <label for="card_number" style="display:block;font-weight:700;color:#1e293b;margin-bottom:.35rem">
            1. ID Card Number <span style="color:#b91c1c">*</span>
          </label>
          <input id="card_number" name="card_number" type="text" required maxlength="40"
                 list="member_card_list"
                 value="<?php echo as_e($prefillCard); ?>"
                 placeholder="e.g., H20260001 or G20260001"
                 style="width:100%;padding:.65rem .8rem;border:1px solid #cbd5e1;border-radius:8px;font-size:1rem">
          <?php if (count($memberCards) > 1): ?>
            <datalist id="member_card_list">
              <?php foreach ($memberCards as $mc): ?>
                <option value="<?php echo as_e((string) $mc['card_number']); ?>">
                  <?php echo as_e(ucfirst((string) $mc['card_type']) . ' (' . $mc['status'] . ')'); ?>
                </option>
              <?php endforeach; ?>
            </datalist>
          <?php endif; ?>
        </div>

        <div style="margin-bottom:1.35rem">
          <label for="category_id" style="display:block;font-weight:700;color:#1e293b;margin-bottom:.35rem">
            2. Type of Support Required <span style="color:#b91c1c">*</span>
          </label>
          <select id="category_id" name="category_id" required
                  style="width:100%;padding:.65rem .8rem;border:1px solid #cbd5e1;border-radius:8px;font-size:1rem;background:#fff">
            <option value="">-- Select Support Type --</option>
            <?php foreach ($categories as $cat): ?>
              <?php
                $label = $lang === 'mr' ? $cat['name_mr'] : ($lang === 'hi' ? $cat['name_hi'] : $cat['name_en']);
              ?>
              <option value="<?php echo (int) $cat['id']; ?>">
                <?php echo as_e((string) $label); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <button type="submit" class="btn btn-primary" style="background:#FFDF00;color:#0f172a;font-weight:700;padding:.75rem 1.5rem;border-radius:8px;border:1px solid #e2c400;cursor:pointer;font-size:1rem">
          Submit Request
        </button>
      </form>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
