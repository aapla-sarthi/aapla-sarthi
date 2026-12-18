<?php
/**
 * Aapla Sarthi — Official Health Card & Gold Card Sample Designs (ID-1: 85.60mm x 53.98mm)
 *
 * Front Side: English
 * Back Side:  Marathi (Devanagari with Noto Sans Devanagari)
 * Supports Desktop preview, Mobile preview, and Print/PDF (@media print).
 */
declare(strict_types=1);

$samples = [
    [
        'type'        => 'health',
        'theme'       => 'card-health',
        'title'       => 'Aapla Suvidha Health Card',
        'plan'        => 'Premium Health (Sample)',
        'member_name' => 'AARAV SUNIL KULKARNI',
        'card_id'     => 'H20260001',
        'reg_date'    => '15-12-2026',
        'act_date'    => '14-01-2027',
        'exp_date'    => '13-01-2028',
        'categories'  => 'Diagnostic Centres · Medical Stores · Hospitals · Doctor Clinics',
        'qr_url'      => '../verify.php?code=H20260001',
    ],
    [
        'type'        => 'gold',
        'theme'       => 'card-gold',
        'title'       => 'Aapla Suvidha Gold Card',
        'plan'        => 'Gold Privilege Plan (Sample)',
        'member_name' => 'PRIYA RAJESH DESHMUKH',
        'card_id'     => 'G20260001',
        'reg_date'    => '15-12-2026',
        'act_date'    => '14-01-2027',
        'exp_date'    => '13-01-2028',
        'categories'  => 'All Health Benefits + Resorts · Salons · Kirana · Garages & More',
        'qr_url'      => '../verify.php?code=G20260001',
    ],
];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Aapla Sarthi — Health &amp; Gold Card Sample Designs</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&family=Noto+Sans+Devanagari:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  :root {
    --blue: #173A8A;
    --blue-dark: #0f2760;
    --yellow: #FFDF00;
    --gold-1: #d4af37;
    --gold-2: #f6e27a;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    padding: 1.5rem;
    font-family: 'Inter', 'Noto Sans Devanagari', sans-serif;
    background: #f1f5f9;
    color: #0f172a;
  }
  .toolbar {
    max-width: 960px;
    margin: 0 auto 1.5rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: .75rem;
  }
  .toolbar h1 { margin: 0; font-size: 1.35rem; color: var(--blue); }
  .btn {
    display: inline-block;
    padding: .55rem 1rem;
    border-radius: 8px;
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #0f172a;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
  }
  .btn-primary { background: var(--yellow); border-color: #e2c400; }
  .sheet {
    max-width: 960px;
    margin: 0 auto 2rem;
    background: #fff;
    border: 1px solid #dce4f2;
    border-radius: 14px;
    padding: 1.25rem;
  }
  .sheet h2 { margin: 0 0 1rem; font-size: 1.1rem; color: var(--blue-dark); }
  .pair {
    display: flex;
    flex-wrap: wrap;
    gap: 1.25rem;
    align-items: flex-start;
  }
  /* ID-1 Standard Dimensions: 85.60mm x 53.98mm (scaled cleanly for screen, exact in print) */
  .id1-card {
    width: 85.60mm;
    height: 53.98mm;
    border-radius: 3.2mm;
    overflow: hidden;
    position: relative;
    box-shadow: 0 10px 24px rgba(15, 23, 42, .16);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding: 3.2mm 3.6mm;
    flex-shrink: 0;
  }
  .card-health.front {
    background: linear-gradient(135deg, #ffffff 0%, #eef4ff 100%);
    border: 1.5px solid var(--blue);
    color: #0f172a;
  }
  .card-health.back {
    background: #ffffff;
    border: 1.5px solid var(--blue);
    color: #1e293b;
  }
  .card-gold.front {
    background: linear-gradient(135deg, #102454 0%, #173A8A 62%, #244ca8 100%);
    border: 1.5px solid var(--gold-1);
    color: #ffffff;
  }
  .card-gold.back {
    background: linear-gradient(160deg, #fffdf4 0%, #fef7d6 100%);
    border: 1.5px solid var(--gold-1);
    color: #1e293b;
  }
  .c-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1.5px solid var(--yellow);
    padding-bottom: 1.6mm;
  }
  .c-brand {
    display: flex;
    align-items: center;
    gap: 2mm;
  }
  .c-brand img {
    width: 7mm;
    height: 7mm;
    object-fit: contain;
    background: #fff;
    border-radius: 50%;
    padding: .5mm;
  }
  .c-brand strong { font-size: 9pt; letter-spacing: .2px; display: block; line-height: 1.1; }
  .c-brand small { font-size: 6pt; opacity: .88; display: block; }
  .c-badge {
    font-size: 6.5pt;
    font-weight: 800;
    padding: .8mm 2mm;
    border-radius: 99px;
    text-transform: uppercase;
  }
  .card-health .c-badge { background: var(--blue); color: #fff; }
  .card-gold .c-badge { background: linear-gradient(90deg, var(--gold-1), var(--gold-2)); color: #102454; }
  .c-body {
    display: grid;
    grid-template-columns: 15mm 1fr 13mm;
    gap: 2.2mm;
    align-items: center;
    margin: 1.5mm 0;
  }
  .c-photo {
    width: 15mm;
    height: 18mm;
    border-radius: 1.5mm;
    border: 1px solid rgba(23, 58, 138, .35);
    background: #dbeafe;
    color: var(--blue-dark);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 6pt;
    font-weight: 700;
    text-align: center;
  }
  .c-info { font-size: 6.6pt; line-height: 1.32; }
  .c-name { font-size: 8.2pt; font-weight: 800; margin-bottom: .6mm; }
  .c-id { font-family: monospace; font-size: 8pt; font-weight: 800; color: var(--blue); }
  .card-gold .c-id { color: var(--yellow); }
  .c-qr {
    width: 13mm;
    height: 13mm;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 1mm;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 5.5pt;
    color: #0f172a;
    text-align: center;
    font-weight: 700;
    text-decoration: none;
  }
  .c-foot {
    display: flex;
    justify-content: space-between;
    font-size: 5.8pt;
    border-top: 1px solid rgba(148, 163, 184, .35);
    padding-top: 1.2mm;
  }
  .back-mr {
    font-family: 'Noto Sans Devanagari', 'Inter', sans-serif;
    font-size: 6.3pt;
    line-height: 1.35;
  }
  .back-mr h3 {
    margin: 0 0 1mm;
    font-size: 7.5pt;
    color: var(--blue);
    border-bottom: 1px solid var(--yellow);
    padding-bottom: .8mm;
  }
  .back-mr ul { margin: 0 0 1.2mm; padding-left: 3.5mm; }
  .back-mr li { margin-bottom: .4mm; }
  .not-ins {
    background: #fee2e2;
    color: #991b1b;
    font-weight: 800;
    text-align: center;
    padding: .7mm;
    border-radius: 1mm;
    font-size: 6.2pt;
    margin-top: auto;
  }
  @media (max-width: 480px) {
    body { padding: .75rem; }
    .id1-card { transform: scale(.92); transform-origin: top left; }
  }
  @media print {
    body { background: #fff; padding: 0; }
    .toolbar { display: none; }
    .sheet { border: 0; box-shadow: none; page-break-inside: avoid; }
    .id1-card { box-shadow: none; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  }
</style>
</head>
<body>
<div class="toolbar">
  <h1>Aapla Sarthi — Official Membership Card Samples (ID-1: 85.60mm × 53.98mm)</h1>
  <div style="display:flex;gap:.5rem">
    <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save as PDF</button>
    <a class="btn" href="../index.php">← Back to Cards</a>
  </div>
</div>

<?php foreach ($samples as $s): ?>
<section class="sheet">
  <h2><?= htmlspecialchars($s['title'], ENT_QUOTES, 'UTF-8') ?> — English Front &amp; Marathi Back (Synthetic Sample)</h2>
  <div class="pair">
    <!-- FRONT (ENGLISH) -->
    <div class="id1-card <?= $s['theme'] ?> front" lang="en">
      <div class="c-head">
        <div class="c-brand">
          <img src="../../../assets/images/logo.png" alt="Aapla Sarthi Logo">
          <div>
            <strong>AAPLA SARTHI</strong>
            <small>One Card, Multiple Benefits</small>
          </div>
        </div>
        <span class="c-badge"><?= $s['type'] === 'gold' ? 'GOLD CARD' : 'HEALTH CARD' ?></span>
      </div>

      <div class="c-body">
        <div class="c-photo">SAMPLE<br>PHOTO</div>
        <div class="c-info">
          <div class="c-name"><?= htmlspecialchars($s['member_name'], ENT_QUOTES, 'UTF-8') ?></div>
          <div>ID: <span class="c-id"><?= htmlspecialchars($s['card_id'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <div>Plan: <strong><?= htmlspecialchars($s['plan'], ENT_QUOTES, 'UTF-8') ?></strong></div>
          <div>Reg: <?= htmlspecialchars($s['reg_date'], ENT_QUOTES, 'UTF-8') ?></div>
          <div>Valid: <strong><?= htmlspecialchars($s['act_date'], ENT_QUOTES, 'UTF-8') ?> to <?= htmlspecialchars($s['exp_date'], ENT_QUOTES, 'UTF-8') ?></strong></div>
        </div>
        <a class="c-qr" href="<?= htmlspecialchars($s['qr_url'], ENT_QUOTES, 'UTF-8') ?>" title="Verify Card">QR<br>VERIFY</a>
      </div>

      <div class="c-foot">
        <span><?= htmlspecialchars($s['categories'], ENT_QUOTES, 'UTF-8') ?></span>
        <span>Har Kadam Aapke Saath</span>
      </div>
    </div>

    <!-- BACK (MARATHI DEVANAGARI) -->
    <div class="id1-card <?= $s['theme'] ?> back back-mr" lang="mr">
      <h3>आपला सारथी — सवलत कार्ड नियम व माहिती (नमुना)</h3>
      <ul>
        <li>हे कार्ड नोंदणीकृत भागीदार केंद्रांवर वैध कालावधीत अनेक वेळा सवलतीसाठी वापरता येईल.</li>
        <li>भागीदार केंद्रावर कार्ड क्रमांक व फोटो तपासून सवलत दिली जाईल.</li>
        <li>इंटरनेट किंवा वीज नसल्यास ऑफलाइन रजिस्टरद्वारे पडताळणी करता येईल.</li>
        <li>मदतीसाठी: <strong>support.aaplasarthi@gmail.com</strong> | वेबसाइट: <strong>aaplasarthi</strong></li>
      </ul>
      <div class="not-ins">हे विमा कार्ड नाही (NOT AN INSURANCE CARD) · फक्त सवलत सुविधा</div>
    </div>
  </div>
</section>
<?php endforeach; ?>
</body>
</html>
