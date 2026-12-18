<?php
/**
 * Aapla Sarthi - Cards Module Router & Landing Page (Team B)
 *
 * Matches includes/header.php links:
 * - ?card=free   -> Free Health Awareness Registration view
 * - ?card=health -> Paid Discount Card Registration view (Health Card preselected)
 * - ?card=gold   -> Paid Discount Card Registration view (Gold Card preselected)
 * - (default)    -> Card selection landing page
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_hooks.php';

$cardFees = ['health' => 120.00, 'gold' => 200.00];
try {
    $cardFees = cards_resolve_configured_fees(get_db_connection());
} catch (Throwable $ignored) {
    $cardFees = ['health' => 120.00, 'gold' => 200.00];
}
$healthPriceLabel = number_format((float) $cardFees['health'], (fmod((float) $cardFees['health'], 1.0) === 0.0) ? 0 : 2);
$goldPriceLabel   = number_format((float) $cardFees['gold'], (fmod((float) $cardFees['gold'], 1.0) === 0.0) ? 0 : 2);

$requestedCard = strtolower(trim((string) ($_GET['card'] ?? '')));

// Route ?card=free to the Free Health Awareness Registration view.
if ($requestedCard === 'free') {
    $freeViewFile = __DIR__ . '/free_registration.php';
    if (is_file($freeViewFile)) {
        require $freeViewFile;
        exit;
    }

    $basePath  = '../../';
    $pageTitle = 'Free Health Awareness Registration';
    $activeNav = 'cards';
    require_once __DIR__ . '/../../includes/header.php';
    ?>
    <section class="section">
        <div class="container">
            <div style="max-width:760px;margin:0 auto;background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:2rem;box-shadow:0 8px 24px rgba(23,58,138,.08);">
                <span style="display:inline-block;background:#e6f7ee;color:#0a7d3e;font-weight:700;font-size:.82rem;padding:.35rem .8rem;border-radius:999px;margin-bottom:.75rem;">
                    Free Public Awareness Flow
                </span>
                <h1 style="margin:0 0 .5rem;color:#173A8A;">Free Health Awareness Registration</h1>
                <p style="margin:0 0 1.25rem;color:#475569;line-height:1.6;">
                    Register yourself or someone else for free health awareness updates and receive your
                    digital Aapla Sarthi Health Awareness Card (PDF). Registration is open to the public and
                    does not require paid membership.
                </p>

                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:1.25rem;margin-bottom:1.5rem;">
                    <h2 style="font-size:1.05rem;margin:0 0 .5rem;color:#173A8A;">Accepted Identification Documents</h2>
                    <p style="margin:0;color:#475569;font-size:.95rem;line-height:1.6;">
                        Birth Certificate, Aadhaar Card, PAN Card, Election Card, Name in Ration Card,
                        Domicile Certificate, or Marriage Certificate.
                    </p>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:.75rem;">
                    <a href="index.php?card=health" class="btn btn-primary">Apply for Paid Health Card (H-Series)</a>
                    <a href="index.php?card=gold" class="btn btn-accent">Apply for Paid Gold Card (G-Series)</a>
                    <a href="index.php" class="btn btn-outline">All Card Options</a>
                </div>
            </div>
        </div>
    </section>
    <?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

// Route ?card=health or ?card=gold to the Paid Discount Card Registration view.
if ($requestedCard === 'health' || $requestedCard === 'gold') {
    $selectedCardType = $requestedCard;
    $paidViewFile = __DIR__ . '/register.php';
    if (is_file($paidViewFile)) {
        require $paidViewFile;
        exit;
    }

    $isGold     = ($selectedCardType === 'gold');
    $cardLabel  = $isGold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card';
    $cardPrefix = $isGold ? 'G' : 'H';

    $basePath  = '../../';
    $pageTitle = $cardLabel . ' Registration';
    $activeNav = 'cards';
    require_once __DIR__ . '/../../includes/header.php';
    ?>
    <section class="section">
        <div class="container">
            <div style="max-width:780px;margin:0 auto;background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:2rem;box-shadow:0 8px 24px rgba(23,58,138,.08);">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.75rem;margin-bottom:1rem;">
                    <span style="display:inline-block;background:<?php echo $isGold ? '#FFF7CC' : '#E8F0FE'; ?>;color:<?php echo $isGold ? '#8A6100' : '#173A8A'; ?>;font-weight:700;font-size:.82rem;padding:.35rem .8rem;border-radius:999px;">
                        Preselected Plan: <?php echo e($cardLabel); ?> (<?php echo e($cardPrefix); ?>-Prefix)
                    </span>
                    <div style="display:flex;gap:.5rem;">
                        <a href="index.php?card=health" class="btn <?php echo !$isGold ? 'btn-primary' : 'btn-outline'; ?>">Health Card</a>
                        <a href="index.php?card=gold" class="btn <?php echo $isGold ? 'btn-accent' : 'btn-outline'; ?>">Gold Card</a>
                    </div>
                </div>

                <h1 style="margin:0 0 .5rem;color:#173A8A;"><?php echo e($cardLabel); ?> Registration</h1>
                <p style="margin:0 0 1.25rem;color:#475569;line-height:1.6;">
                    <?php if ($isGold): ?>
                        Access discounts across Authorised Healthcare Providers as well as General Business partners
                        (grocery, salon, garage, restaurants, and more). Card IDs start with <strong>G</strong>.
                    <?php else: ?>
                        Access member discounts at Authorised Clinics, Doctors, Medical Stores, Diagnostic Centres,
                        and Hospitals. Card IDs start with <strong>H</strong>.
                    <?php endif; ?>
                </p>

                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:1.25rem;margin-bottom:1.5rem;">
                    <p style="margin:0;color:#334155;font-size:.95rem;line-height:1.6;">
                        <strong>30-Day Activation Rule:</strong> Paid cards activate 30 days after successful server-side
                        payment verification. Already registered? <a href="login.php" style="color:#173A8A;font-weight:700;">Log in to your Member Dashboard</a>.
                    </p>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:.75rem;">
                    <a href="login.php" class="btn btn-primary">Member Login</a>
                    <a href="index.php?card=free" class="btn btn-outline">Free Health Awareness Registration</a>
                    <a href="index.php" class="btn btn-outline">Back to Card Options</a>
                </div>
            </div>
        </div>
    </section>
    <?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

// Default: Card Selection Landing Page.
$basePath  = '../../';
$pageTitle = 'Aapla Sarthi Cards';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-hero">
    <div class="container as-cards-hero-grid">
        <div>
            <span class="as-hero-pill">Aapla Sarthi Cards &bull; Healthcare &amp; Everyday Savings</span>
            <h1>Choose Your Aapla Sarthi Card</h1>
            <p>
                Apply for an Aapla Suvidha Health or Gold Discount Card for year-round member discounts,
                or submit a Free Health Awareness Registration for yourself or someone else.
            </p>
            <div class="as-hero-actions">
                <a href="index.php?card=health" class="btn btn-accent">Apply for Health Card (&#8377;120)</a>
                <a href="index.php?card=gold" class="btn btn-outline-light">Apply for Gold Card (&#8377;200)</a>
                <a href="index.php?card=free" class="btn btn-outline-light">Free Awareness Form</a>
            </div>
        </div>

        <aside class="as-member-callout" aria-label="Member Portal Access">
            <h2>Already a Member?</h2>
            <p>
                Log in to view your virtual Health or Gold Card, track your 30-day activation countdown,
                complete pending payments, download your PDF card, or renew.
            </p>
            <a href="login.php" class="btn btn-accent btn-block">Already a Member? Login to Dashboard</a>
        </aside>
    </div>
</section>

<section class="as-cards-page">
    <div class="container">
        <div class="as-tier-grid">
            <article class="as-tier-card as-tier-card--free">
                <div>
                    <div class="as-tier-head">
                        <span class="as-badge as-badge-green">Free &amp; Public</span>
                        <span class="as-badge as-badge-amber">Survey / Awareness</span>
                    </div>
                    <h2 class="as-tier-title">Free Health Awareness Registration</h2>
                    <div class="as-tier-price">&#8377;0 <small>/ Free</small></div>
                    <p class="as-tier-desc">
                        Public health survey &amp; awareness registration for yourself or on behalf of someone else.
                    </p>
                    <div class="as-tier-note-pill">
                        Not a discount card &bull; Does not provide insurance or treatment discounts
                    </div>
                    <ul class="as-feature-list">
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Instant Survey Code (<code>AW-YYYYMMDD-XXXX</code>)</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Self or Someone Else registration support</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Digital Health Awareness Card PDF via email</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>No login or payment required</span></li>
                    </ul>
                </div>
                <a href="index.php?card=free" class="btn btn-outline">Register Free Awareness</a>
            </article>

            <article class="as-tier-card as-tier-card--health">
                <div>
                    <div class="as-tier-head">
                        <span class="as-badge as-badge-blue">H-Series Card</span>
                        <span class="as-badge as-badge-blue">1 Year Validity</span>
                    </div>
                    <h2 class="as-tier-title">Aapla Suvidha Health Card</h2>
                    <div class="as-tier-price">&#8377;<?php echo e($healthPriceLabel); ?> <small>/ year</small></div>
                    <p class="as-tier-desc">
                        Focused healthcare savings across authorised medical partners displaying the Aapla Sarthi sticker.
                    </p>
                    <ul class="as-feature-list">
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Authorised Doctor Clinics &amp; OPD Centres</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Partner Medical Stores &amp; Pharmacies</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Diagnostic Labs, Pathology &amp; Imaging</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Participating Hospitals &amp; QR-verified Digital PDF</span></li>
                    </ul>
                </div>
                <a href="index.php?card=health" class="btn btn-primary">Apply for Health Card (&#8377;<?php echo e($healthPriceLabel); ?>)</a>
            </article>

            <article class="as-tier-card as-tier-card--gold">
                <span class="as-tier-ribbon">All-In-One Plan</span>
                <div>
                    <div class="as-tier-head">
                        <span class="as-badge as-badge-gold">G-Series Card</span>
                        <span class="as-badge as-badge-gold">1 Year Validity</span>
                    </div>
                    <h2 class="as-tier-title">Aapla Suvidha Gold Card</h2>
                    <div class="as-tier-price">&#8377;<?php echo e($goldPriceLabel); ?> <small>/ year</small></div>
                    <p class="as-tier-desc">
                        Complete healthcare discounts plus everyday savings across authorised general partner businesses.
                    </p>
                    <ul class="as-feature-list">
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Includes <strong>all Health Card</strong> clinic, pharmacy &amp; hospital benefits</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Kirana, Grocery &amp; Vegetable partner outlets</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Beauty Parlours, Salons, Garages &amp; Car Wash</span></li>
                        <li><span class="as-check" aria-hidden="true">&#10003;</span><span>Resorts, lifestyle &amp; general businesses + QR Digital PDF</span></li>
                    </ul>
                </div>
                <a href="index.php?card=gold" class="btn btn-accent">Apply for Gold Card (&#8377;<?php echo e($goldPriceLabel); ?>)</a>
            </article>
        </div>

        <section class="as-rules-section" aria-labelledby="cardRulesHeading">
            <div class="as-rules-box">
                <div class="as-rules-head">
                    <h2 id="cardRulesHeading">Important Card Usage &amp; Activation Rules</h2>
                    <a href="login.php" class="btn btn-outline">Member Dashboard Login</a>
                </div>
                <div class="as-rules-grid">
                    <div class="as-rule-item">
                        <h3>Partner Sticker Outlets Only</h3>
                        <p>
                            Discounts apply exclusively at authorised partner clinics, pharmacies, hospitals, and
                            general businesses displaying the official Aapla Sarthi sticker.
                        </p>
                    </div>
                    <div class="as-rule-item">
                        <h3>Named Cardholder Only</h3>
                        <p>
                            Every Health and Gold Card is issued to the named member only, is strictly non-transferable,
                            and may require valid government photo ID at partner counters.
                        </p>
                    </div>
                    <div class="as-rule-item">
                        <h3>30-Day Pending Activation</h3>
                        <p>
                            Paid cards enter a 30-day pending activation window after verified payment, then remain
                            active for 1 full year from the activation date.
                        </p>
                    </div>
                </div>
            </div>
        </section>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
