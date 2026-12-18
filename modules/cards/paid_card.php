<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_payments.php';
require_once __DIR__ . '/includes/card_pdf_helper.php';

require_role(['member'], 'login.php');
header('Cache-Control: private, no-store');

$db = cards_payment_db();
$user = (int) current_user_id();
cards_refresh_status($db, $user);

$extraCols = '';
if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_registrations', 'plan_key')) {
    $extraCols .= ', r.plan_key AS reg_plan_key';
}
if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_cards', 'plan_key')) {
    $extraCols .= ', c.plan_key AS card_plan_key';
}

$cards = cards_query($db, "SELECT c.id, c.card_type, c.card_number, c.verification_token, c.qr_code_path,
    c.registration_date, c.payment_date, c.activation_date, c.expiry_date, c.status AS card_status,
    r.amount{$extraCols}, m.member_code, m.full_name, m.photograph_path
    FROM member_cards c
    JOIN members m ON m.id=c.member_id
    JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id AND r.card_type=c.card_type
    WHERE c.id=? AND m.user_id=? AND c.status IN ('active','inactive') AND c.payment_date IS NOT NULL
    AND r.amount>0 AND r.status='successful' AND r.registration_type<>'health_awareness'
    AND m.status IN ('approved','active') AND c.expiry_date>=CURDATE()",
    [(int) filter_input(INPUT_GET, 'card_id', FILTER_VALIDATE_INT), $user])->fetchAll(PDO::FETCH_ASSOC);

if (!$cards) {
    http_response_code(404);
    exit('Active membership card unavailable.');
}

paid_add_starts($db, $cards);
$c = $cards[0];

$plan          = cards_resolve_card_plan_details($c, $db);
$isGold        = ($c['card_type'] === 'gold');
$cardTitle     = $isGold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card';
$packageName   = (string) ($plan['name'] ?? $cardTitle);
$categories    = (array) ($plan['categories'] ?? []);
$catSummary    = count($categories) > 4
    ? implode(', ', array_slice($categories, 0, 4)) . ' +' . (count($categories) - 4) . ' more'
    : implode(', ', $categories);
$catFull       = implode(', ', $categories);
$supportNumber = cards_get_support_number($db);

$photoRaw = ltrim(str_replace('\\', '/', trim((string) ($c['photograph_path'] ?? ''))), '/');
$hasPhoto = $photoRaw !== ''
    && preg_match('~^assets/uploads/members/[a-zA-Z0-9_.-]+\.(?:jpe?g|webp|png)$~iD', $photoRaw)
    && is_file(PROJECT_ROOT . '/' . $photoRaw);
$initials = strtoupper(substr(trim((string) $c['full_name']), 0, 2) ?: 'AS');
$issueDate = paid_date($c['registration_date'] ?: ($c['payment_date'] ?: $c['activation_date']));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="../../assets/images/favicon.png">
<title><?= e($c['card_number']) ?> &middot; Aapla Sarthi</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Devanagari:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#edf2f9;color:#13213F;font:15px/1.45 Arial,sans-serif}
main{max-width:600px;margin:28px auto;padding:16px}
.card-stack{display:grid;gap:20px}
.id-card{background:#fff;border:1.5px solid #b7caee;border-radius:14px;overflow:hidden;box-shadow:0 8px 24px rgba(15,42,107,.1)}
.id-card.is-gold{border-color:#e7c654;background:linear-gradient(175deg,#fffdf2 0%,#fff 55%)}
.id-head{background:#173A8A;color:#fff;padding:12px 18px;border-bottom:4px solid #FFDF00;display:flex;justify-content:space-between;align-items:center;gap:10px}
.id-card.is-gold .id-head{background:#8A6100}
.id-brand{font-weight:800;font-size:16px;letter-spacing:.03em}
.id-sub{font-size:12px;opacity:.92}
.id-side{font-size:11px;font-weight:800;background:#FFDF00;color:#0B1F52;padding:3px 9px;border-radius:999px;white-space:nowrap}
.id-front-body{padding:16px 18px;display:flex;gap:16px;align-items:flex-start}
.id-photo{width:84px;height:102px;border-radius:10px;object-fit:cover;border:1.5px solid #cbd5e1;flex-shrink:0}
.id-initials{width:84px;height:102px;border-radius:10px;background:#e8eefa;color:#173A8A;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:24px;border:1.5px solid #b7caee;flex-shrink:0}
.id-info{min-width:0;flex:1;display:grid;gap:4px}
.id-name{font-size:17px;font-weight:800;color:#13213F;overflow-wrap:anywhere}
.id-row{font-size:13px;color:#334155}
.id-row strong{color:#173A8A}
.id-card.is-gold .id-row strong{color:#7A5200}
.id-foot{padding:10px 18px;background:#f4f7fc;border-top:1px solid #dce3f0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;font-size:12.5px}
.id-back-body{padding:14px 18px;display:grid;gap:10px;font-size:12.5px;color:#334155}
.id-back-block strong{display:block;color:#173A8A;margin-bottom:2px;font-size:12.5px}
.not-ins{background:#B91C1C;color:#fff;text-align:center;font-weight:800;font-size:12.5px;letter-spacing:.05em;padding:8px 12px}
nav{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin:20px 0 8px}
.btn{display:inline-block;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:700;font-size:14px;cursor:pointer;border:1.5px solid #173A8A}
.btn-primary{background:#173A8A;color:#fff}
.btn-outline{background:#fff;color:#173A8A}
@media print{
  body{background:#fff;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  main{margin:0;padding:8mm;max-width:none}
  nav,.print-hint{display:none}
  .id-card{box-shadow:none;break-inside:avoid}
}
</style>
</head>
<body>
<main>
  <div class="card-stack">
    <!-- CARD FRONT -->
    <article class="id-card <?= $isGold ? 'is-gold' : '' ?>">
      <header class="id-head">
        <div>
          <div class="id-brand">AAPLA SARTHI</div>
          <div class="id-sub"><?= e($cardTitle) ?></div>
        </div>
        <span class="id-side">FRONT &bull; 365 DAYS</span>
      </header>
      <div class="id-front-body">
        <?php if ($hasPhoto): ?>
          <img class="id-photo" src="../../<?= e($photoRaw) ?>" alt="<?= e($c['full_name']) ?>">
        <?php else: ?>
          <div class="id-initials" aria-hidden="true"><?= e($initials) ?></div>
        <?php endif; ?>
        <div class="id-info">
          <div class="id-name"><?= e($c['full_name']) ?></div>
          <div class="id-row"><strong>Membership ID:</strong> <?= e($c['card_number']) ?> (<?= e($c['member_code']) ?>)</div>
          <div class="id-row"><strong>Selected Package:</strong> <?= e($packageName) ?></div>
          <div class="id-row"><strong>Eligible Categories:</strong> <?= e($catSummary) ?></div>
        </div>
      </div>
      <footer class="id-foot">
        <span><strong>Reg. Date:</strong> <?= e($issueDate) ?></span>
        <span><strong>Validity:</strong> <?= e(paid_period($c)) ?></span>
      </footer>
    </article>

    <!-- CARD BACK (MARATHI) -->
    <article class="id-card <?= $isGold ? 'is-gold' : '' ?>" lang="mr" style="font-family:'Noto Sans Devanagari',system-ui,sans-serif">
      <header class="id-head">
        <div>
          <div class="id-brand">आपला सारथी &bull; आपली सुविधा</div>
          <div class="id-sub">पॅकेज: <?= e($packageName) ?> &middot; कार्ड क्र.: <?= e($c['card_number']) ?></div>
        </div>
        <span class="id-side">मागील बाजू</span>
      </header>
      <div class="id-back-body">
        <div class="id-back-block">
          <strong>पात्र सवलत श्रेणी (Eligible Categories)</strong>
          <span><?= e($catFull) ?></span>
        </div>
        <div class="id-back-block">
          <strong>कार्ड वापरण्याच्या सूचना</strong>
          <span>सहभागी भागीदार केंद्रावर हे कार्ड, सदस्यत्व क्रमांक व फोटो दाखवून सवलत मिळवा. वैधता कालावधीत अमर्यादित वापर; कोणतेही वॉलेट रिचार्ज आवश्यक नाही.</span>
        </div>
        <div class="id-back-block">
          <strong>ऑफलाइन पडताळणी (Offline Verification)</strong>
          <span>इंटरनेट किंवा वीज नसताना भागीदार सदस्यत्व क्रमांक, फोटो आणि अद्ययावत छापील ऑफलाइन सदस्य नोंदवहीद्वारे पडताळणी करू शकतात.</span>
        </div>
        <div class="id-back-block">
          <strong>अटी व ग्राहक सेवा</strong>
          <span>अहस्तांतरणीय; केवळ अधिकृत आपला सारथी केंद्रांवर वैध. मदत क्रमांक: <strong><?= e($supportNumber) ?></strong><?php if (!empty($c['verification_token'])): ?> &middot; <a href="verify.php?token=<?= e((string) $c['verification_token']) ?>" style="color:#173A8A;font-weight:700">Verify QR</a><?php endif; ?></span>
        </div>
      </div>
      <div class="not-ins">हे विमा कार्ड नाही &bull; NOT AN INSURANCE CARD</div>
    </article>
  </div>

  <nav>
    <a href="dashboard.php" class="btn btn-outline">Back to Dashboard</a>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a href="download_card.php?card_id=<?= (int) $c['id'] ?>" class="btn btn-outline">Download PDF</a>
      <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save Bilingual PDF</button>
    </div>
  </nav>
  <p class="print-hint" style="color:#475569;font-size:13px;">Tip: Enable background graphics in your print dialog for best results.</p>
</main>
</body>
</html>
