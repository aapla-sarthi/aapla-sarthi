<?php
/**
 * Aapla Sarthi - Cards Module Router & Landing Page (Team B)
 *
 * Matches includes/header.php links and supports all 5 Aapla Suvidha plans:
 * - ?card=free         -> Free Health Awareness Registration view
 * - ?card=health|gold  -> Paid Discount Card Registration view (backwards-compatible)
 * - ?plan=<plan_key>   -> Paid Discount Card Registration view (specific tier)
 * - (default)          -> Aapla Suvidha Digital Membership landing page
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/plans.php';

$requestedCard = strtolower(trim((string) ($_GET['card'] ?? '')));
$requestedPlan = strtolower(trim((string) ($_GET['plan'] ?? '')));

// Route ?card=free to the Free Health Awareness Registration view.
if ($requestedCard === 'free') {
    $freeViewFile = __DIR__ . '/free_registration.php';
    if (is_file($freeViewFile)) {
        require $freeViewFile;
        exit;
    }
}

// Route ?plan=<plan_key> or ?card=health|gold|diagnostic to the Card Registration view.
if ($requestedPlan !== '' || $requestedCard === 'health' || $requestedCard === 'gold' || $requestedCard === 'diagnostic') {
    $selectedPlanKey  = $requestedCard === 'diagnostic'
        ? 'diagnostic'
        : cards_resolve_plan_key($requestedPlan !== '' ? $requestedPlan : $requestedCard);
    $selectedCardType = $requestedCard === 'diagnostic'
        ? 'diagnostic'
        : ($selectedPlanKey === 'gold' ? 'gold' : 'health');
    $paidViewFile     = __DIR__ . '/register.php';
    if (is_file($paidViewFile)) {
        require $paidViewFile;
        exit;
    }
}

// Load plans and handle optional Area / PIN Code Partner Search.
$pdo = null;
try {
    $pdo = get_db_connection();
} catch (Throwable $e) {
    $pdo = null;
}

$plans = cards_get_plans($pdo);
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$partnerResult = [
    'query'      => $searchQuery,
    'total'      => 0,
    'categories' => [],
    'partners'   => [],
];

if ($pdo instanceof PDO) {
    $partnerResult = cards_get_area_partners($pdo, $searchQuery);
}

$basePath  = '../../';
$pageTitle = 'Aapla Suvidha Digital Membership';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-hero">
    <div class="container as-cards-hero-grid">
        <div>
            <span class="as-hero-pill">Aapla Suvidha Digital Membership</span>
            <h1>One Membership, Unlimited Discount Opportunities!</h1>
            <p>
                Unlock year-round member discounts across verified healthcare providers and local partner
                businesses for <strong>365 days</strong> — with <strong>no wallet balance, no recharge, and unlimited usage</strong>.
            </p>
            <div class="as-hero-notice" role="note">
                <strong>NOT AN INSURANCE CARD:</strong> Aapla Suvidha is a digital discount membership card
                valid for 365 days at participating partner sticker outlets only.
            </div>
            <div class="as-hero-actions">
                <a href="#plans-grid" class="btn btn-accent">Explore 5 Membership Plans</a>
                <a href="#partner-search" class="btn btn-outline-light">Search Area / PIN Partners</a>
                <a href="free_registration.php" class="btn btn-outline-light">Free Health Awareness</a>
            </div>
        </div>

        <aside class="as-member-callout" aria-label="Member Portal Access">
            <h2>Already a Member?</h2>
            <p>
                Log in to view your virtual Health or Gold Card, check your 365-day validity &amp; activation
                status, complete pending payments, download your PDF card, or renew.
            </p>
            <a href="login.php" class="btn btn-accent btn-block">Already a Member? Login to Dashboard</a>
        </aside>
    </div>
</section>

<section class="as-cards-page">
    <div class="container">

        <!-- Area / PIN Code Partner Search -->
        <section id="partner-search" class="as-partner-search-box" aria-labelledby="partnerSearchHeading">
            <div class="as-partner-search-head">
                <div>
                    <span class="as-badge as-badge-blue">Live Partner Availability</span>
                    <h2 id="partnerSearchHeading">Check Active Partners in Your Area or PIN Code</h2>
                    <p>
                        Enter your city, area, or 6-digit PIN code to see active partner counts per category
                        and which Aapla Suvidha plan unlocks them.
                    </p>
                </div>
                <button type="button" class="btn btn-outline" id="openTieupModalBtn" data-open-modal="tieupRequestModal">
                    Request New Tie-up
                </button>
            </div>

            <form method="get" action="index.php#partner-search" class="as-partner-search-form" role="search">
                <label class="sr-only" for="partnerAreaQuery">Area, City, or PIN Code</label>
                <input
                    id="partnerAreaQuery"
                    name="q"
                    type="search"
                    class="as-input"
                    maxlength="80"
                    placeholder="Enter Area, City, District, or 6-digit PIN code (e.g. 411001 or Pune)"
                    value="<?php echo e($searchQuery); ?>"
                >
                <button type="submit" class="btn btn-primary">Search Partners</button>
                <?php if ($searchQuery !== ''): ?>
                    <a href="index.php#partner-search" class="btn btn-outline">Reset</a>
                <?php endif; ?>
            </form>

            <div class="as-partner-results">
                <?php if ($searchQuery !== ''): ?>
                    <div class="as-partner-summary-bar">
                        <span>
                            Showing <strong><?php echo (int) $partnerResult['total']; ?></strong> active partner(s)
                            for &ldquo;<strong><?php echo e($searchQuery); ?></strong>&rdquo;
                        </span>
                    </div>
                <?php else: ?>
                    <div class="as-partner-summary-bar">
                        <span>
                            Currently active across all areas: <strong><?php echo (int) $partnerResult['total']; ?></strong> verified partner(s)
                        </span>
                    </div>
                <?php endif; ?>

                <?php if (!empty($partnerResult['categories'])): ?>
                    <div class="as-cat-count-grid">
                        <?php foreach ($partnerResult['categories'] as $cat): ?>
                            <div class="as-cat-count-card">
                                <div class="as-cat-count-top">
                                    <span class="as-cat-name"><?php echo e((string) $cat['name']); ?></span>
                                    <span class="as-cat-badge"><?php echo (int) $cat['count']; ?> Active</span>
                                </div>
                                <div class="as-cat-unlock">
                                    Unlocked by:
                                    <a href="register.php?plan=<?php echo urlencode((string) $cat['plan_key']); ?>">
                                        <?php echo e((string) $cat['plan_name']); ?> (&#8377;<?php echo number_format((float) $cat['price'], 0); ?>)
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="as-partner-empty">
                        <p>
                            <?php if ($searchQuery !== ''): ?>
                                No active partners found matching &ldquo;<?php echo e($searchQuery); ?>&rdquo; yet.
                                Want your local clinic, pharmacy, or store to join?
                            <?php else: ?>
                                Partner directory is growing! Search by your PIN code or request a new partner tie-up in your area.
                            <?php endif; ?>
                        </p>
                        <button type="button" class="btn btn-accent btn-sm" data-open-modal="tieupRequestModal">
                            Request New Tie-up
                        </button>
                    </div>
                <?php endif; ?>

                <?php if ($searchQuery !== '' && !empty($partnerResult['partners'])): ?>
                    <div class="as-partner-mini-grid">
                        <?php foreach ($partnerResult['partners'] as $partner): ?>
                            <article class="as-partner-mini-card">
                                <div class="as-partner-mini-cat"><?php echo e((string) $partner['category_name']); ?></div>
                                <h3><?php echo e((string) $partner['business_name']); ?></h3>
                                <p class="as-partner-mini-loc">
                                    <?php
                                    $locParts = array_filter([
                                        trim((string) ($partner['city'] ?? '')),
                                        trim((string) ($partner['district'] ?? '')),
                                        trim((string) ($partner['pincode'] ?? '')),
                                    ], static fn (string $v): bool => $v !== '');
                                    echo e($locParts !== [] ? implode(', ', $locParts) : (string) ($partner['address'] ?? 'Partner Outlet'));
                                    ?>
                                </p>
                                <?php if (!empty($partner['discount_text']) || $partner['discount_percent'] !== null): ?>
                                    <div class="as-partner-mini-offer">
                                        <?php
                                        if (!empty($partner['discount_text'])) {
                                            echo e((string) $partner['discount_text']);
                                        } else {
                                            echo e(number_format((float) $partner['discount_percent'], 0) . '% Member Discount');
                                        }
                                        ?>
                                    </div>
                                <?php endif; ?>
                                <div class="as-partner-mini-plan">
                                    Plan: <a href="register.php?plan=<?php echo urlencode((string) $partner['plan_key']); ?>"><?php echo e((string) $partner['plan_name']); ?></a>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- 5 Paid Membership Plans -->
        <section id="plans-grid" class="as-plans-section" aria-labelledby="plansHeading">
            <div class="as-plans-header">
                <span class="as-badge as-badge-gold">365-Day Validity &bull; Unlimited Usage</span>
                <h2 id="plansHeading">Choose Your Aapla Suvidha Membership Plan</h2>
                <p>
                    Select any of our 4 Health Card tiers or upgrade to the all-inclusive Gold Card.
                    No wallet balance or recharge required — show your digital card and save every time.
                </p>
            </div>

            <div class="as-plans-grid">
                <?php foreach ($plans as $planKey => $plan): ?>
                    <?php
                    $isGold = ($plan['card_type'] ?? 'health') === 'gold';
                    $priceFormatted = number_format((float) $plan['price'], 0);
                    ?>
                    <article class="as-tier-card <?php echo $isGold ? 'as-tier-card--gold' : 'as-tier-card--health'; ?>">
                        <?php if (!empty($plan['is_featured'])): ?>
                            <span class="as-tier-ribbon">Best Value &bull; All Categories</span>
                        <?php endif; ?>
                        <div>
                            <div class="as-tier-head">
                                <span class="as-badge <?php echo $isGold ? 'as-badge-gold' : 'as-badge-blue'; ?>">
                                    <?php echo e((string) $plan['series']); ?>
                                </span>
                                <span class="as-badge <?php echo $isGold ? 'as-badge-gold' : 'as-badge-blue'; ?>">
                                    <?php echo (int) $plan['validity_days']; ?> Days
                                </span>
                            </div>
                            <h3 class="as-tier-title"><?php echo e((string) $plan['name']); ?></h3>
                            <div class="as-tier-price">&#8377;<?php echo e($priceFormatted); ?> <small>/ 365 days</small></div>
                            <p class="as-tier-desc"><?php echo e((string) $plan['description']); ?></p>
                            <div class="as-tier-cats-label">Eligible Categories:</div>
                            <ul class="as-feature-list">
                                <?php foreach ($plan['categories'] as $catLabel): ?>
                                    <li>
                                        <span class="as-check" aria-hidden="true">&#10003;</span>
                                        <span><?php echo e((string) $catLabel); ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <a href="register.php?plan=<?php echo urlencode((string) $planKey); ?>"
                           class="btn <?php echo $isGold ? 'btn-accent' : 'btn-primary'; ?>">
                            Select Plan (&#8377;<?php echo e($priceFormatted); ?>)
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>

            <!-- Category: Basic Facility Health Card (10% Discount Card In Home Diagnosis) -->
            <div class="as-basic-facility-section">
                <div class="as-basic-facility-header">
                    <span class="as-badge as-badge-diagnostic">Category</span>
                    <h3>Basic Facility Health Card</h3>
                </div>

                <article class="as-tier-card as-tier-card--diagnostic">
                    <span class="as-tier-ribbon" style="background:#059669;color:#FFFFFF;">&#8377;0 CARD FEE</span>
                    <div>
                        <div class="as-tier-head">
                            <span class="as-badge as-badge-diagnostic">Zero Card Fee (&#8377;0)</span>
                            <span class="as-badge as-badge-diagnostic">6 Months</span>
                        </div>
                        <h3 class="as-tier-title">10% Discount Card In Home Diagnosis</h3>
                        <div class="as-tier-price">&#8377;0 <small>Card Fee &bull; 6 Months</small></div>
                        <p class="as-tier-desc">
                            Card registration fee is <strong>&#8377;0 (Free)</strong> &mdash; get a <strong>10% discount on home diagnosis</strong> at authorised partner diagnostic labs &amp; centres. (Diagnostic test charges apply after the 10% discount.)
                        </p>
                        <div class="as-diagnostic-note">
                            Waiting Period: 30 Days &bull; Card Registration: 1 Dec 2026 &bull; Card Validity From: 1 Jan 2027 To 30 Jun 2027
                        </div>
                        <div class="as-tier-cats-label">Eligible Services:</div>
                        <ul class="as-feature-list">
                            <li>
                                <span class="as-check" aria-hidden="true">&#10003;</span>
                                <span>10% Discount on Home Diagnosis Only</span>
                            </li>
                            <li>
                                <span class="as-check" aria-hidden="true">&#10003;</span>
                                <span>30-Day Waiting Period &bull; 6 Months Validity</span>
                            </li>
                            <li>
                                <span class="as-check" aria-hidden="true">&#10003;</span>
                                <span>&#8377;0 Card Registration Fee (No Payment Required)</span>
                            </li>
                        </ul>
                    </div>
                    <a href="register.php?card=diagnostic" class="btn btn-diagnostic">
                        Apply: 10% Discount Card In Home Diagnosis (&#8377;0)
                    </a>
                </article>
            </div>
        </section>

        <!-- Secondary Free Health Awareness Option -->
        <section class="as-free-secondary" aria-labelledby="freeAwarenessHeading">
            <div class="as-free-secondary-inner">
                <div>
                    <span class="as-badge as-badge-green">Free Public Awareness Flow</span>
                    <h2 id="freeAwarenessHeading">Free Health Awareness Registration (&#8377;0)</h2>
                    <p>
                        Register yourself or someone else for public health awareness updates and receive a
                        Digital Health Awareness Card PDF. <em>Note: This is not a discount card or insurance card.</em>
                    </p>
                </div>
                <div class="as-free-secondary-actions">
                    <a href="free_registration.php" class="btn btn-outline">Register Free Awareness</a>
                    <a href="login.php" class="btn btn-primary">Member Dashboard Login</a>
                </div>
            </div>
        </section>

        <section class="as-rules-section" aria-labelledby="cardRulesHeading">
            <div class="as-rules-box">
                <div class="as-rules-head">
                    <h2 id="cardRulesHeading">Important Membership &amp; Usage Rules</h2>
                    <a href="login.php" class="btn btn-outline">Member Dashboard Login</a>
                </div>
                <div class="as-rules-grid">
                    <div class="as-rule-item">
                        <h3>Not an Insurance Card</h3>
                        <p>
                            Aapla Suvidha is a discount membership card, not an insurance policy or credit wallet.
                            Enjoy unlimited discount opportunities for 365 days with zero recharge required.
                        </p>
                    </div>
                    <div class="as-rule-item">
                        <h3>Partner Sticker Outlets Only</h3>
                        <p>
                            Discounts apply exclusively to the named cardholder at participating partner outlets
                            displaying the official Aapla Sarthi sticker. Valid photo ID may be required.
                        </p>
                    </div>
                    <div class="as-rule-item">
                        <h3>30-Day Activation Window</h3>
                        <p>
                            Paid cards enter a 30-day pending activation window after verified payment, then remain
                            active for 365 days from the activation date.
                        </p>
                    </div>
                </div>
            </div>
        </section>
    </div>
</section>

<!-- Request New Tie-up Modal -->
<div id="tieupRequestModal" class="as-modal as-hidden" role="dialog" aria-modal="true" aria-labelledby="tieupModalTitle">
    <div class="as-modal-backdrop" data-close-modal="tieupRequestModal"></div>
    <div class="as-modal-dialog">
        <div class="as-modal-head">
            <h2 id="tieupModalTitle">Request a New Partner Tie-up</h2>
            <button type="button" class="as-modal-close" data-close-modal="tieupRequestModal" aria-label="Close modal">&times;</button>
        </div>
        <p class="as-modal-desc">
            Want your nearby clinic, diagnostic centre, medical store, or local shop to offer Aapla Suvidha discounts?
            Share their details below and our local team will reach out to onboard them.
        </p>
        <form id="tieupRequestForm" class="as-modal-form">
            <div class="as-field">
                <label class="as-label" for="tieupBusinessName">Business / Clinic Name <span class="as-req">*</span></label>
                <input class="as-input" id="tieupBusinessName" type="text" required maxlength="150" placeholder="e.g. Shree Diagnostics &amp; Lab">
            </div>
            <div class="as-grid-2">
                <div class="as-field">
                    <label class="as-label" for="tieupCategory">Category <span class="as-req">*</span></label>
                    <select class="as-select" id="tieupCategory" required>
                        <option value="Diagnostic Centres">Diagnostic Centres</option>
                        <option value="Medical Stores">Medical Stores</option>
                        <option value="Hospitals">Hospitals</option>
                        <option value="Doctor Clinics">Doctor Clinics</option>
                        <option value="Kirana / Grocery">Kirana / Grocery</option>
                        <option value="Salon / Beauty Parlour">Salon / Beauty Parlour</option>
                        <option value="Mechanic / Car Wash">Mechanic / Car Wash</option>
                        <option value="Other Partner Business">Other Partner Business</option>
                    </select>
                </div>
                <div class="as-field">
                    <label class="as-label" for="tieupPincode">Area / PIN Code <span class="as-req">*</span></label>
                    <input class="as-input" id="tieupPincode" type="text" required maxlength="60" placeholder="e.g. 411001, Kothrud" value="<?php echo e($searchQuery); ?>">
                </div>
            </div>
            <div class="as-field">
                <label class="as-label" for="tieupContact">Your Mobile Number (Optional)</label>
                <input class="as-input" id="tieupContact" type="tel" maxlength="10" inputmode="numeric" data-digits-only placeholder="10-digit mobile for updates">
            </div>
            <div id="tieupSuccessMsg" class="as-alert as-alert-success as-hidden" role="status">
                <span class="as-alert-icon" aria-hidden="true">&#10003;</span>
                <div class="as-alert-body">
                    <strong>Thank you!</strong> Your tie-up suggestion has been noted for our partner onboarding team.
                </div>
            </div>
            <div class="as-modal-actions">
                <button type="submit" class="btn btn-primary">Submit Tie-up Suggestion</button>
                <button type="button" class="btn btn-outline" data-close-modal="tieupRequestModal">Close</button>
            </div>
        </form>
    </div>
</div>

<script src="assets/js/cards.js" defer></script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
