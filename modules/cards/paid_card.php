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
if (function_exists('cards_table_has_column') && cards_table_has_column($db, 'member_registrations', 'registration_reference')) {
    $extraCols .= ', r.registration_reference';
}

$cards = cards_query($db, "SELECT c.id, c.verification_token, c.card_type, c.card_number, c.registration_date,
    c.payment_date, c.activation_date, c.expiry_date, r.amount{$extraCols},
    m.member_code, m.full_name, m.photograph_path
    FROM member_cards c
    JOIN members m ON m.id=c.member_id
    JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id AND r.card_type=c.card_type
    WHERE c.id=? AND m.user_id=? AND r.status='successful' AND r.registration_type<>'health_awareness'
    AND ((c.card_type IN ('health','gold') AND c.status='active' AND c.payment_date IS NOT NULL AND r.amount>0)
      OR (c.card_type='diagnostic' AND r.amount=0 AND c.status IN ('pending','inactive','active')
          AND c.activation_date<=NOW()))
    AND NOT EXISTS (
        SELECT 1 FROM payments pr
        WHERE pr.registration_id = r.id
          AND pr.gateway IN ('Razorpay', 'Razorpay-renewal')
          AND pr.verification_status = 'verified'
          AND pr.status = 'refunded'
    )
    AND m.status IN ('approved','active') AND DATE(c.activation_date)<=CURDATE() AND c.expiry_date>=CURDATE()",
    [(int) filter_input(INPUT_GET, 'card_id', FILTER_VALIDATE_INT), $user])->fetchAll(PDO::FETCH_ASSOC);

if (!$cards) {
    http_response_code(404);
    exit('Active membership card unavailable.');
}

paid_add_starts($db, $cards);
$c = $cards[0];

$diagnostic = $c['card_type'] === 'diagnostic';
$gold = $c['card_type'] === 'gold';
$plan = $diagnostic ? ['key' => 'diagnostic', 'name' => '20% Home Diagnosis'] : cards_resolve_card_plan_details($c, $db);

// Gold colours are presentation choices only. The plan and dates always come from the card.
$goldStyles = ['navy' => 'Navy', 'emerald' => 'Emerald', 'plum' => 'Plum'];
$style = (string) filter_input(INPUT_GET, 'style');
$style = isset($goldStyles[$style]) ? $style : 'navy';
$theme = $gold ? 'theme-gold-' . (array_search($style, array_keys($goldStyles), true) + 1)
    : match ($plan['key']) {
        'diagnostic' => 'theme-health-1',
        'standard_health' => 'theme-health-3',
        'silver_health' => 'theme-health-4',
        'premium_health' => 'theme-health-5',
        default => 'theme-health-2',
    };
$from = paid_date($c['valid_from'] ?? $c['activation_date']);
$until = paid_date($c['expiry_date']);
$period = $from . ' – ' . $until;
$fee = '₹' . rtrim(rtrim(number_format((float) $c['amount'], 2, '.', ''), '0'), '.');
$phone = cards_get_support_number($db);
if ($phone === '+91 1800-000-0000') {
    $phone = '+91 7400491393';
}
$mrDigits = static fn(string $text): string => strtr($text, ['०','१','२','३','४','५','६','७','८','९']);
$photo = ltrim(str_replace('\\', '/', trim((string) $c['photograph_path'])), '/');
$hasPhoto = preg_match('~^assets/uploads/members/[a-zA-Z0-9_.-]+\.(?:jpe?g|webp|png)$~iD', $photo)
    && is_file(PROJECT_ROOT . '/' . $photo);
$details = [
    'Card No.' => $c['card_number'],
    'Member ID' => $c['member_code'],
    'Name' => $c['full_name'],
    'Package' => $plan['name'] . ' · ' . $fee,
    'Registered' => paid_date($c['registration_date']),
    'Validity' => $period,
    'Support' => $phone,
];
if (!empty($c['registration_reference'])) {
    $details['Reg. Ref'] = (string) $c['registration_reference'];
}
$coverage = match ($plan['key']) {
    'diagnostic' => 'फक्त घरपोच निदान चाचण्यांवर २०% सवलत.',
    'basic_health' => 'सहभागी निदान केंद्रांमध्ये सवलत.',
    'standard_health' => 'निदान केंद्रे व औषध दुकानांमध्ये सवलत.',
    'silver_health' => 'निदान केंद्रे, औषध दुकाने व रुग्णालयांमध्ये सवलत.',
    'premium_health' => 'निदान केंद्रे, औषध दुकाने, रुग्णालये आणि दवाखान्यांमध्ये सवलत.',
    'gold' => 'आरोग्य सेवा, खरेदी व इतर सहभागी व्यवसायांमध्ये सवलत.',
    default => 'निवडलेल्या योजनेनुसार सहभागी केंद्रांवर सवलत.',
};
require_once __DIR__.'/includes/render.php';
$download = defined('CARDS_PDF_DOWNLOAD');
$logo = '../../assets/images/aapla_sarthi_logo.jpeg';
$portrait = '../../'.$photo;
$qr = '';
try {
    $url = cards_verification_url($c['verification_token']);
    $qr = 'data:image/svg+xml;base64,'.base64_encode(cards_render('qr', $url));
    if ($download) {
        $logo = cards_inline_image(__DIR__.'/'.$logo);
        $portrait = $hasPhoto ? cards_inline_image(PROJECT_ROOT.'/'.$photo) : '';
    }
} catch (Throwable $e) {
    if ($download) {
        http_response_code(503);
        exit('Card images unavailable. Check the local renderer and application URL.');
    }
}
if ($download) {
    ob_start();
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Membership Card | Aapla Sarthi</title>
    <style><?= file_get_contents(__DIR__."/assets/css/card_faces.css") ?></style>
    <style>
        * { box-sizing:border-box; margin:0; padding:0 }
        body { background:#eef2f7; color:#10244a; font:14px/1.4 Arial,sans-serif }
        main { padding:36px 10px }
        nav { display:flex; justify-content:center; align-items:center; flex-wrap:wrap; gap:12px; margin:24px auto }
        nav a, button { padding:9px 15px; border:1px solid #173a8a; border-radius:8px; color:#173a8a; text-decoration:none; font:inherit }
        button, [aria-current="true"] { background:#173a8a; color:white; cursor:pointer }
        .photo-box img { width:100%; height:100%; object-fit:cover }
        .photo-box { justify-content:center; font-weight:700 }
        .details-table { min-width:0 }
        .d-val { white-space:normal; overflow:visible }
        .card-footer-front { font-weight:700; font-size:9px }
        .back-list { font-size:10px }
        .id-card { height:auto; min-height:var(--card-h) }
        .d-val { overflow-wrap:anywhere }
        .card-body-front { grid-template-columns:72px minmax(0,1fr) 79px; gap:6px }
        .card-qr { width:79px; background:white }
        @media screen and (max-width:560px) {
            .card-body-front { grid-template-columns:60px minmax(0,1fr) }
            .details-table { grid-column:2; grid-row:1 / 3 }
            .card-qr { width:60px }
        }
        @media print {
            * { print-color-adjust:exact; -webkit-print-color-adjust:exact }
            @page { size:A4 landscape; margin:10mm }
            body { background:white }
            nav { display:none }
            main { padding:0 }
            .id-card { break-inside:avoid }
        }
        <?php if ($download): ?>
        @page { size:85.6mm 54mm; margin:0 }
        .cards-pair { display:block }
        .id-card { zoom:0.733; margin:0 }
        .id-card + .id-card { break-before:page }
        <?php endif; ?>
    </style>
</head>
<body>
<main>
    <div class="cards-pair">
    <?php foreach ([false, true] as $back): ?>
        <article class="id-card <?= e($theme) ?>" lang="<?= $back ? 'mr' : 'en' ?>">
            <header class="card-top">
                <div class="brand-left" lang="mr">
                    <img src="<?= e($logo) ?>" alt="" class="card-logo">
                    <div class="brand-titles">आपला सारथी<span>आपला सारथी</span></div>
                </div>
                <div class="header-banner">
                    <div class="banner-title-wrap">
                        <div class="banner-title"><?= $back
                            ? ($gold ? 'आपला सुविधा गोल्ड कार्ड' : 'आपला सुविधा आरोग्य कार्ड')
                            : ($gold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card') ?></div>
                        <div class="banner-sub"><?= $back ? 'सदस्यांचे लाभ व अटी' : e($gold ? 'All Partner Businesses' : $plan['name']) ?></div>
                    </div>
                    <div class="header-seal">
                        <span><?= $back ? 'शुल्क' : 'Fee' ?></span>
                        <strong><?= e($back ? $mrDigits($fee) : $fee) ?></strong>
                    </div>
                </div>
            </header>
            <?php if (!$back): ?>
                <div class="tagline-strip">One Card, Multiple Benefits — Har Kadam Aapke Saath</div>
                <div class="card-body-front">
                    <div class="photo-box">
                        <?php if ($hasPhoto): ?>
                            <img src="<?= e($portrait) ?>" alt="Member photo">
                        <?php else: ?>
                            <?= e(mb_strtoupper(mb_substr(trim($c['full_name']), 0, 2))) ?>
                        <?php endif; ?>
                    </div>
                    <div class="details-table">
                        <?php foreach ($details as $label => $value): ?>
                            <span class="d-label"><?= e($label) ?></span><span class="d-colon">:</span>
                            <span class="d-val <?= $label === 'Validity' ? 'highlight' : '' ?>"><?= e((string) $value) ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($qr): ?>
                        <img class="card-qr" src="<?= e($qr) ?>" alt="Scan to verify online">
                    <?php endif; ?>
                </div>
                <footer class="card-footer-front">
                    <span>www.aaplasarthi.in</span>
                    <span>NOT AN INSURANCE CARD</span>
                </footer>
            <?php else: ?>
                <div class="card-body-back">
                    <div class="back-grid">
                        <section>
                            <h2 class="back-section-title">सदस्यांचे लाभ</h2>
                            <ul class="back-list">
                                <li><?= e($coverage) ?></li>
                                <li>वैधता: <?= e($mrDigits($period)) ?></li>
                                <li>नोंदणी: <?= e($mrDigits(paid_date($c['registration_date']))) ?></li>
                            </ul>
                        </section>
                        <section>
                            <h2 class="back-section-title">अटी व शर्ती</h2>
                            <ul class="back-list">
                                <li>फक्त नोंदणीकृत सदस्यासाठी. फोटो ओळखपत्रासह कार्ड दाखवा.</li>
                                <li>सद्यस्थिती तपासण्यासाठी इंटरनेट आवश्यक आहे.</li>
                                <li>हे सवलत कार्ड आहे, विमा नाही.</li>
                            </ul>
                        </section>
                    </div>
                    <div class="back-contact-box">
                        <div><strong>कार्यालय:</strong> दुकान क्र. २, छत्रपती शिवाजी मंडई, वडाळा पुलाखाली, वडाळा पूर्व, मुंबई – ४०००३७.</div>
                        <div class="back-emails">
                            <span><strong>मदत:</strong> support.aaplasarthi@gmail.com</span>
                            <span><strong>इतर पत्रव्यवहार:</strong> aaplasarthi@gmail.com</span>
                        </div>
                    </div>
                </div>
                <footer class="card-footer-back">
                    <span>मदत क्रमांक: 86899 57655</span>
                    <span>www.aaplasarthi.in</span>
                    <span><?= e($c['card_number']) ?></span>
                </footer>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <?php if (!$download): ?>
    <?php if (!$qr): ?><p style="text-align:center">QR unavailable. Verify online by card number.</p><?php endif; ?>
    <?php if ($gold): ?>
        <nav aria-label="Gold card colour">
            Card colour
            <?php foreach ($goldStyles as $key => $label): ?>
                <a href="?card_id=<?= (int)$c['id'] ?>&amp;style=<?= e($key) ?>" aria-current="<?= $key === $style ? 'true' : 'false' ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <nav>
        <a href="dashboard.php">Back to Dashboard</a>
        <a href="download_card.php?card_id=<?= (int)$c['id'] ?>&amp;style=<?= e($style) ?>">Download PDF</a>
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </nav>
    <?php endif; ?>
</main>
<?php if (!$download && filter_input(INPUT_GET, 'print') === '1'): ?>
<script>window.addEventListener('load', () => window.print());</script>
<?php endif; ?>
</body>
</html>
<?php
if ($download) {
    cards_download_pdf(ob_get_clean(), $c['card_number'].'-'.($gold ? $style : $plan['key']));
}
