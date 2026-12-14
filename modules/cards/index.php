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
<section class="section">
    <div class="container">
        <div style="text-align:center;max-width:720px;margin:0 auto 2rem;">
            <h1 style="margin:0 0 .5rem;color:#173A8A;">Choose Your Aapla Sarthi Card</h1>
            <p style="margin:0;color:#475569;line-height:1.6;">
                Select Free Health Awareness Registration or apply for an Aapla Suvidha Health or Gold Discount Card.
            </p>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.25rem;">
            <article style="background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:1.5rem;display:flex;flex-direction:column;justify-content:space-between;box-shadow:0 6px 18px rgba(23,58,138,.06);">
                <div>
                    <span style="display:inline-block;background:#e6f7ee;color:#0a7d3e;font-weight:700;font-size:.8rem;padding:.3rem .7rem;border-radius:999px;margin-bottom:.75rem;">Free &amp; Public</span>
                    <h2 style="margin:0 0 .5rem;color:#173A8A;font-size:1.25rem;">Free Health Awareness</h2>
                    <p style="color:#475569;font-size:.95rem;line-height:1.55;">
                        Register yourself or someone else outside the paid flow and get an instant Health Awareness Card PDF.
                    </p>
                </div>
                <a href="index.php?card=free" class="btn btn-outline" style="margin-top:1rem;text-align:center;">Register Free</a>
            </article>

            <article style="background:#fff;border:1.5px solid #173A8A;border-radius:16px;padding:1.5rem;display:flex;flex-direction:column;justify-content:space-between;box-shadow:0 8px 22px rgba(23,58,138,.1);">
                <div>
                    <span style="display:inline-block;background:#E8F0FE;color:#173A8A;font-weight:700;font-size:.8rem;padding:.3rem .7rem;border-radius:999px;margin-bottom:.75rem;">Prefix: H-Series</span>
                    <h2 style="margin:0 0 .5rem;color:#173A8A;font-size:1.25rem;">Aapla Suvidha Health Card</h2>
                    <p style="color:#475569;font-size:.95rem;line-height:1.55;">
                        Member discounts across Authorised Clinics, Medical Stores, Diagnostic Centres, and Hospitals.
                    </p>
                </div>
                <a href="index.php?card=health" class="btn btn-primary" style="margin-top:1rem;text-align:center;">Apply for Health Card</a>
            </article>

            <article style="background:#fff;border:1.5px solid #d4a017;border-radius:16px;padding:1.5rem;display:flex;flex-direction:column;justify-content:space-between;box-shadow:0 8px 22px rgba(212,160,23,.12);">
                <div>
                    <span style="display:inline-block;background:#FFF7CC;color:#8A6100;font-weight:700;font-size:.8rem;padding:.3rem .7rem;border-radius:999px;margin-bottom:.75rem;">Prefix: G-Series</span>
                    <h2 style="margin:0 0 .5rem;color:#173A8A;font-size:1.25rem;">Aapla Suvidha Gold Card</h2>
                    <p style="color:#475569;font-size:.95rem;line-height:1.55;">
                        All Healthcare benefits plus discounts at Authorised General Business partners (kirana, salon, garage, and more).
                    </p>
                </div>
                <a href="index.php?card=gold" class="btn btn-accent" style="margin-top:1rem;text-align:center;">Apply for Gold Card</a>
            </article>
        </div>

        <div style="text-align:center;margin-top:2rem;">
            <p style="color:#475569;">
                Already a member?
                <a href="login.php" style="color:#173A8A;font-weight:700;">Log in to your Member Dashboard</a>
            </p>
        </div>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
