<?php
/**
 * Aapla Sarthi - Member Dashboard (Team B)
 *
 * Protected member portal displaying profile details, digital Health/Gold
 * card lifecycle status (unpaid, 30-day pending activation, active, expired),
 * and live payment & renewal history from MySQL.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/card_hooks.php';
require_once __DIR__ . '/includes/card_pdf_helper.php';
require_once __DIR__ . '/includes/discount_transactions.php';

require_role(['member'], 'login.php');

$userId   = (int) current_user_id();
require_once __DIR__ . '/includes/card_payments.php';
$pdo = cards_payment_db();
cards_refresh_status($pdo, $userId);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['discount_action'])) {
    require_valid_csrf();
    $res = cards_handle_member_discount_action($pdo, $userId, $_POST);
    cards_set_flash($res['type'], $res['message']);
    cards_redirect('dashboard.php#discount-transactions');
}

$flashes  = cards_take_flashes();

$memberStmt = $pdo->prepare(
    'SELECT id, user_id, member_code, vendor_id, distributor_id, full_name,
            date_of_birth, gender, mobile, alternate_mobile, email, address,
            landmark, district, pincode, photograph_path, registration_type,
            status, registered_at
     FROM members
     WHERE user_id = :user_id
     LIMIT 1'
);
$memberStmt->execute([':user_id' => $userId]);
$member = $memberStmt->fetch() ?: null;

$cards                = [];
$payments             = [];
$renewals             = [];
$discountTransactions = [];
$discountTableReady   = cards_discount_table_available($pdo);

if ($member !== null) {
    $memberId = (int) $member['id'];

    $extraPlanCols = '';
    if (function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_registrations', 'plan_key')) {
        $extraPlanCols .= ', mr.plan_key AS reg_plan_key';
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_cards', 'plan_key')) {
        $extraPlanCols .= ', mc.plan_key AS card_plan_key';
    }
    if (function_exists('cards_table_has_column') && cards_table_has_column($pdo, 'member_registrations', 'registration_reference')) {
        $extraPlanCols .= ', mr.registration_reference';
    }

    $cardsStmt = $pdo->prepare(
        "SELECT mc.id, mc.registration_id, mc.card_type, mc.card_number,
                mc.verification_token, mc.qr_code_path, mc.pdf_path,
                mc.generation_status, mc.status AS card_status,
                mc.registration_date, mc.payment_date, mc.activation_date,
                mc.expiry_date, mc.generated_at,
                mr.status AS registration_status, mr.amount{$extraPlanCols}
         FROM member_cards mc
         INNER JOIN member_registrations mr ON mr.id = mc.registration_id
         WHERE mc.member_id = :member_id
         ORDER BY mc.id DESC"
    );
    $cardsStmt->execute([':member_id' => $memberId]);
    $cards = $cardsStmt->fetchAll() ?: [];
    paid_add_starts($pdo, $cards);

    $payStmt = $pdo->prepare(
        'SELECT p.id, p.registration_id, p.gateway, p.gateway_order_id,
                p.gateway_transaction_id, p.amount, p.payment_method,
                p.status, p.verification_status, p.payment_date,
                mr.card_type
         FROM payments p
         INNER JOIN member_registrations mr ON mr.id = p.registration_id
         WHERE p.member_id = :member_id
         ORDER BY p.id DESC'
    );
    $payStmt->execute([':member_id' => $memberId]);
    $payments = $payStmt->fetchAll() ?: [];

    $renStmt = $pdo->prepare(
        'SELECT cr.id, cr.card_id, cr.old_expiry_date, cr.new_expiry_date,
                cr.renewal_status, cr.renewed_at, cr.created_at,
                mc.card_number, mc.card_type
         FROM card_renewals cr
         INNER JOIN member_cards mc ON mc.id = cr.card_id
         WHERE mc.member_id = :member_id
         ORDER BY cr.id DESC'
    );
    $renStmt->execute([':member_id' => $memberId]);
    $renewals = $renStmt->fetchAll() ?: [];

    $cardIds = array_map(static fn (array $c): int => (int) ($c['id'] ?? 0), $cards);
    $memberCodes = !empty($member['member_code']) ? [(string) $member['member_code']] : [];
    $discountTransactions = cards_get_member_discount_transactions($pdo, $userId, $cardIds, $memberCodes);
}

$basePath  = '../../';
require_once __DIR__ . '/includes/card_language.php';
$pageTitle = cards_text('Member Dashboard');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';

$esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fmtDate = static function (?string $dt): string {
    if ($dt === null || trim($dt) === '') {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts !== false ? paid_date($dt) : $dt;
};
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-dash-wrap">
        <div class="as-dash-top">
            <div>
                <span class="as-badge as-badge-blue"><?= cards_label('Member Portal') ?></span>
                <h1><?= cards_label('Member Dashboard') ?></h1>
                <p><?= cards_label('Manage your Aapla Suvidha membership, Front & Back digital card, PDF download, and payments.') ?></p>
            </div>
            <div class="as-dash-actions">
                <a href="index.php" class="btn btn-primary"><?= cards_label('Apply for New Card') ?></a>
                <a href="../discounts/index.php" class="btn btn-accent"><?= cards_label('Submit / View Discounts') ?></a>
                <form method="post" action="logout.php" style="margin:0;">
                    <?php echo csrf_input(); ?>
                    <button type="submit" class="btn btn-outline"><?= cards_label('Logout') ?></button>
                </form>
            </div>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <?php
            $fType = (string) ($flash['type'] ?? 'info');
            $alertClass = match ($fType) {
                'error'   => 'as-alert-error',
                'success' => 'as-alert-success',
                'warning' => 'as-alert-warning',
                default   => 'as-alert-info',
            };
            $alertIcon = $fType === 'error' ? '!' : ($fType === 'success' ? '&#10003;' : 'i');
            ?>
            <div class="as-alert <?php echo $alertClass; ?>" role="status">
                <span class="as-alert-icon" aria-hidden="true"><?php echo $alertIcon; ?></span>
                <div class="as-alert-body"><?php echo cards_label($flash['message']); ?></div>
            </div>
        <?php endforeach; ?>

        <?php if ($member === null): ?>
            <div class="as-dash-panel">
                <h2><?= cards_label('Member Profile Not Found') ?></h2>
                <p style="margin:0 0 16px;color:#5A6478;"><?= cards_label('No member profile is linked to your account yet.') ?></p>
                <a href="index.php" class="btn btn-primary"><?= cards_label('Apply for a Card') ?></a>
            </div>
        <?php else: ?>
            <?php
            $photoPathRaw = trim((string) ($member['photograph_path'] ?? ''));
            $photoClean   = ltrim(str_replace('\\', '/', $photoPathRaw), '/');
            $hasPhotoFile = $photoClean !== ''
                && !str_contains($photoClean, '..')
                && preg_match('~^(?:storage/private_docs/members|assets/uploads/members|storage/vendor_member_photos)/[a-zA-Z0-9_.-]+\.(?:jpe?g|webp|png)$~iD', $photoClean) === 1
                && is_file(PROJECT_ROOT . '/' . $photoClean);
            $initials     = strtoupper(substr(trim((string) $member['full_name']), 0, 1) ?: 'M');
            $fullAddr     = trim((string) $member['address']);
            if (!empty($member['landmark'])) {
                $fullAddr .= ', Near ' . trim((string) $member['landmark']);
            }
            if (!empty($member['district'])) {
                $fullAddr .= ', ' . trim((string) $member['district']);
            }
            if (!empty($member['pincode'])) {
                $fullAddr .= ' - ' . trim((string) $member['pincode']);
            }
            ?>
            <div class="as-dash-grid">
                <aside class="as-dash-panel">
                    <div class="as-profile-head">
                        <?php if ($hasPhotoFile): ?>
                            <img class="as-avatar" src="photo.php?member_id=<?php echo (int) $member['id']; ?>" alt="<?php echo $esc($member['full_name']); ?>">
                        <?php else: ?>
                            <div class="as-avatar" aria-hidden="true"><?php echo $esc($initials); ?></div>
                        <?php endif; ?>
                        <div>
                            <h2 style="margin:0;font-size:18px;"><?php echo $esc($member['full_name']); ?></h2>
                            <div class="as-member-code"><?php echo $esc($member['member_code']); ?></div>
                            <div>
                                <span class="as-badge <?php echo $member['status'] === 'active' ? 'as-badge-green' : 'as-badge-amber'; ?>">
                                    <?php echo cards_label(ucfirst((string) $member['status'])); ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="as-profile-list">
                        <div class="as-profile-row">
                            <span><?= cards_label('Mobile Number') ?></span>
                            <strong><?php echo $esc($member['mobile']); ?></strong>
                        </div>
                        <div class="as-profile-row">
                            <span><?= cards_label('Email Address') ?></span>
                            <strong><?php echo $esc($member['email'] ?: '—'); ?></strong>
                        </div>
                        <div class="as-profile-row">
                            <span><?= cards_label('Full Address') ?></span>
                            <strong><?php echo $esc($fullAddr ?: '—'); ?></strong>
                        </div>
                    </div>
                </aside>

                <div style="min-width:0;">
                    <section class="as-dash-panel">
                        <h2><?= cards_label('Digital Card Preview & Lifecycle') ?></h2>

                        <?php if ($cards === []): ?>
                            <p style="color:#5A6478;margin:0 0 16px;"><?= cards_label('You have not applied for an Aapla Suvidha membership card yet.') ?></p>
                            <div style="display:flex;flex-wrap:wrap;gap:10px;">
                                <a href="index.php#plans-grid" class="btn btn-primary"><?= cards_label('Explore 5 Plans (From ₹50)') ?></a>
                                <a href="register.php?plan=gold" class="btn btn-accent"><?= cards_label('Apply for Gold Card (₹299)') ?></a>
                            </div>
                        <?php else: ?>
                            <?php
                            $now           = new DateTimeImmutable('now');
                            $today         = new DateTimeImmutable('today');
                            $supportNumber = cards_get_support_number($pdo);
                            ?>
                            <?php foreach ($cards as $card): ?>
                                <?php
                                $isGold       = $card['card_type'] === 'gold';
                                $isDiagnostic = (($card['card_type'] ?? '') === 'diagnostic')
                                    || (($card['card_plan_key'] ?? '') === 'diagnostic')
                                    || (($card['reg_plan_key'] ?? '') === 'diagnostic');
                                $planDetails  = cards_resolve_card_plan_details($card, $pdo);
                                $packageName  = $isDiagnostic
                                    ? '20% Discount Card In Home Diagnosis'
                                    : (string) ($planDetails['name'] ?? ($isGold ? 'Aapla Suvidha Gold Card' : 'Basic Health'));
                                $tierTitle    = $isDiagnostic
                                    ? '20% Discount Card In Home Diagnosis'
                                    : ($isGold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card');
                                $planCats     = $isDiagnostic
                                    ? ['20% Discount on Home Diagnosis Only']
                                    : (array) ($planDetails['categories'] ?? []);
                                $planCats = array_map('cards_text', $planCats);
                                $catSummary   = count($planCats) > 4
                                    ? implode(', ', array_slice($planCats, 0, 4)) . ' +' . (count($planCats) - 4) . cards_text(' more')
                                    : implode(', ', $planCats);
                                $catFull      = implode(', ', $planCats);
                                $regStatus    = (string) $card['registration_status'];
                                $cardStatus   = (string) $card['card_status'];
                                $paymentDate  = $card['payment_date'];
                                $actDateStr   = $card['activation_date'];
                                $expDateStr   = $card['expiry_date'];

                                // The shared trigger fills activation_date even before payment.
                                $available = !in_array($cardStatus, ['blocked', 'cancelled'], true);
                                $paid = $available && $regStatus === 'successful' && ($paymentDate !== null || $isDiagnostic);
                                if (!$paymentDate && !$isDiagnostic) {
                                    $actDateStr = null;
                                }
                                $isUnpaid     = !$isDiagnostic && $cardStatus === 'pending' && ($regStatus === 'pending' && $paymentDate === null);
                                $actDateObj   = $actDateStr ? new DateTimeImmutable($actDateStr) : null;
                                $expDateObj   = $expDateStr ? new DateTimeImmutable($expDateStr) : null;
                                $isWaiting30  = $paid && (
                                    ($actDateObj !== null && $actDateObj > $now)
                                    || (!$isDiagnostic && in_array($cardStatus, ['pending', 'inactive'], true))
                                    || ($isDiagnostic && $actDateObj === null && in_array($cardStatus, ['pending', 'inactive'], true))
                                );
                                $daysToAct    = ($actDateObj !== null && $actDateObj > $now)
                                    ? (int) ceil(($actDateObj->getTimestamp() - $now->getTimestamp()) / 86400)
                                    : 0;
                                $isExpired    = $paid && !$isWaiting30 && (($cardStatus === 'expired') || ($expDateObj !== null && $expDateObj < $today));
                                $isNearExpiry = !$isExpired && $expDateObj !== null && $expDateObj <= $today->modify('+30 days');
                                $isActive     = $paid && !$isWaiting30 && !$isExpired && ($cardStatus === 'active' || ($isDiagnostic && $actDateObj !== null && $actDateObj <= $now));
                                $waitPct      = max(5, min(100, (int) round(((30 - min(30, $daysToAct)) / 30) * 100)));
                                ?>
                                <div class="as-card-item <?php echo $isDiagnostic ? 'as-card-item--diagnostic' : ($isGold ? 'as-card-item--gold' : ''); ?>">
                                    <div class="as-vc-pair as-print-card-area">
                                        <!-- CARD FRONT -->
                                        <div class="as-virtual-card <?php echo $isDiagnostic ? 'as-virtual-card--diagnostic' : ($isGold ? 'as-virtual-card--gold' : 'as-virtual-card--health'); ?>">
                                            <div class="as-vc-top" style="flex-wrap:wrap;">
                                                <div>
                                                    <div class="as-vc-brand"><?= cards_label('AAPLA SARTHI • FRONT') ?></div>
                                                    <div class="as-vc-tier"><?php echo cards_label($tierTitle); ?></div>
                                                </div>
                                                <?php if ($isDiagnostic): ?>
                                                    <span class="as-badge as-badge-diagnostic"><?= cards_label('20% Discount Card In Home Diagnosis') ?></span>
                                                <?php endif; ?>
                                                <?php if ($isUnpaid): ?>
                                                    <span class="as-badge as-badge-blue"><?= cards_label('Pending Payment') ?></span>
                                                <?php elseif ($isWaiting30): ?>
                                                    <span class="as-badge as-badge-amber"><?= cards_label('Upcoming Activation') ?></span>
                                                <?php elseif ($isExpired): ?>
                                                    <span class="as-badge as-badge-red"><?= cards_label('Expired') ?></span>
                                                <?php elseif ($isActive): ?>
                                                    <span class="as-badge as-badge-green"><?= cards_label('Active') ?></span>
                                                <?php elseif (in_array($cardStatus, ['blocked', 'cancelled'], true)): ?>
                                                    <span class="as-badge as-badge-red"><?= cards_label('Suspended') ?></span>
                                                <?php else: ?>
                                                    <span class="as-badge as-badge-red"><?php echo cards_label(ucfirst($available && !$paid ? $regStatus : $cardStatus)); ?></span>
                                                <?php endif; ?>
                                            </div>

                                            <div class="as-vc-front-identity">
                                                <?php if ($hasPhotoFile): ?>
                                                    <img class="as-vc-photo" src="<?php echo $esc($basePath . $photoClean); ?>" alt="<?php echo $esc($member['full_name']); ?>">
                                                <?php else: ?>
                                                    <div class="as-vc-photo as-vc-photo-fallback" aria-hidden="true"><?php echo $esc($initials); ?></div>
                                                <?php endif; ?>
                                                <div style="min-width:0;flex:1;">
                                                    <div class="as-vc-number"><?php echo $esc($card['card_number']); ?></div>
                                                    <div class="as-vc-package"><?= cards_label('Package:') ?> <strong><?php echo cards_label($packageName); ?></strong></div>
                                                    <?php if (!empty($card['registration_reference'])): ?>
                                                        <div class="as-vc-package"><?= cards_label('Registration Ref:') ?> <strong><?php echo $esc((string) $card['registration_reference']); ?></strong></div>
                                                    <?php endif; ?>
                                                    <?php if ($isDiagnostic): ?>
                                                        <div class="as-vc-package"><?= cards_label('Category:') ?> <strong><?= cards_label('Basic Facility Health Card') ?></strong></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <div class="as-vc-bottom">
                                                <div>
                                                    <span><?= cards_label('Cardholder') ?></span>
                                                    <strong><?php echo $esc($member['full_name']); ?></strong>
                                                </div>
                                                <div>
                                                    <span><?= cards_label('Member ID') ?></span>
                                                    <strong><?php echo $esc($member['member_code']); ?></strong>
                                                </div>
                                                <div>
                                                    <span><?= cards_label('Valid From') ?></span>
                                                    <strong><?php echo $esc($fmtDate($card['valid_from'] ?? ($actDateStr ?: $paymentDate))); ?></strong>
                                                </div>
                                                <div>
                                                    <span><?php echo cards_label('Expiry Date'); ?></span>
                                                    <strong><?php echo $esc($fmtDate($expDateStr)); ?></strong>
                                                </div>
                                            </div>
                                            <div class="as-vc-cats-summary">
                                                <strong><?= cards_label('Eligible:') ?></strong> <?php echo $esc($catSummary); ?>
                                            </div>
                                            <div class="as-vc-not-insurance"><?= cards_label('NOT AN INSURANCE CARD') ?></div>
                                        </div>

                                        <!-- CARD BACK -->
                                        <div class="as-virtual-card as-virtual-card--back <?php echo $isDiagnostic ? 'as-virtual-card--diagnostic' : ($isGold ? 'as-virtual-card--gold' : 'as-virtual-card--health'); ?>">
                                            <div class="as-vc-top" style="flex-wrap:wrap;">
                                                <div>
                                                    <div class="as-vc-brand"><?= cards_label('AAPLA SUVIDHA • BACK') ?></div>
                                                    <div class="as-vc-tier"><?php echo cards_label($packageName); ?></div>
                                                </div>
                                                <span class="as-badge <?php echo $isDiagnostic ? 'as-badge-diagnostic' : 'as-badge-gold'; ?>"><?php echo $isDiagnostic ? '6 Months (180 Days) &bull; 20% Off' : '365-Day Unlimited'; ?></span>
                                            </div>

                                            <div class="as-vc-back-list">
                                                <?php if ($isDiagnostic): ?>
                                                    <div>
                                                        <strong><?= cards_label('Category') ?></strong>
                                                        <p><?= cards_label('Basic Facility Health Card') ?></p>
                                                    </div>
                                                <?php endif; ?>
                                                <div>
                                                    <strong><?= cards_label('Eligible Discount Categories') ?></strong>
                                                    <p><?php echo $esc($catFull); ?></p>
                                                </div>
                                                <div>
                                                    <strong><?= cards_label('Discount Usage Instructions') ?></strong>
                                                    <p><?= cards_label('Show this card with Membership ID and photo at participating partner businesses. Unlimited usage during validity; no wallet balance or recharge required.') ?></p>
                                                </div>
                                                <div>
                                                    <strong><?= cards_label('Offline Verification Instructions') ?></strong>
                                                    <p><?= cards_label('During internet/power outage, partner may verify using Membership ID, photo, and the latest printed Offline Member Register.') ?></p>
                                                </div>
                                                <div>
                                                    <strong><?= cards_label('Terms & Support (') ?><?php echo $esc($supportNumber); ?>)</strong>
                                                    <p><?= cards_label('Non-transferable; valid only at participating Aapla Sarthi sticker outlets.') ?></p>
                                                </div>
                                            </div>
                                            <div class="as-vc-not-insurance"><?= cards_label('NOT AN INSURANCE CARD') ?></div>
                                        </div>
                                    </div>

                                    <div class="as-meta-grid">
                                        <div class="as-meta-cell">
                                            <span><?= cards_label('Registration Date') ?></span>
                                            <strong><?= $esc(paid_date(($paymentDate || $isDiagnostic) ? $card['registration_date'] : null)) ?></strong>
                                        </div>
                                        <div class="as-meta-cell">
                                            <span><?= cards_label('Payment Date') ?></span>
                                            <strong><?php echo $isDiagnostic && !$paymentDate ? 'Free (&#8377;0)' : $esc($fmtDate($paymentDate)); ?></strong>
                                        </div>
                                        <div class="as-meta-cell">
                                            <span><?= cards_label('Activation Date') ?></span>
                                            <strong><?php echo $esc($fmtDate($actDateStr)); ?></strong>
                                        </div>
                                        <div class="as-meta-cell">
                                            <span><?= cards_label('Expiry Date') ?></span>
                                            <strong><?php echo $esc($fmtDate($expDateStr)); ?></strong>
                                        </div>
                                    </div>

                                    <?php if ($isDiagnostic): ?>
                                        <div class="as-diagnostic-note" style="margin-top:12px;margin-bottom:0;">
                                            <strong><?= cards_label('Category:') ?></strong> <?= cards_label('Basic Facility Health Card •') ?>
                                            <strong><?= cards_label('Benefit:') ?></strong> <?= cards_label('20% Discount on Home Diagnosis Only (Card Fee: ₹0) •') ?>
                                            <strong><?= cards_label('Waiting Period:') ?></strong> <?= cards_label('30 days •') ?>
                                            <strong><?= cards_label('Validity:') ?></strong> <?= cards_label('6 months (180 days) •') ?>
                                            <strong><?= cards_label('Card Registration:') ?></strong> <?= $esc(paid_date($card['registration_date'])) . ' |' ?>
                                            <strong><?= cards_label('Card Validity From:') ?></strong> <?= $esc(paid_date($actDateStr) . ' – ' . paid_date($expDateStr)) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($isUnpaid): ?>
                                        <div class="as-alert as-alert-info" style="margin-top:14px;margin-bottom:0;">
                                            <span class="as-alert-icon" aria-hidden="true">i</span>
                                            <div class="as-alert-body">
                                                <strong><?= cards_label('Payment Required:') ?></strong> <?= cards_label('Complete your online payment to start the 30-day card activation countdown.') ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($isWaiting30): ?>
                                        <div class="as-wait-box">
                                            <?php if ($actDateObj !== null && $daysToAct > 0): ?>
                                                <?= cards_label('Your card is in the 30-day pending activation period:') ?> <strong><?php echo $daysToAct; ?> <?= cards_label('day(s) remaining') ?></strong> <?= cards_label('until scheduled activation on') ?> <strong><?php echo $esc($fmtDate($actDateStr)); ?></strong>.
                                            <?php else: ?>
                                                <?= cards_label('Your card is awaiting activation') ?><?php echo $actDateStr ? ' (scheduled for ' . $esc($fmtDate($actDateStr)) . ')' : ''; ?>.
                                            <?php endif; ?>
                                            <div class="as-progress-track" role="progressbar" aria-valuenow="<?php echo $waitPct; ?>" aria-valuemin="0" aria-valuemax="100">
                                                <div class="as-progress-fill" style="width:<?php echo $waitPct; ?>%;"></div>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($isActive): ?>
                                        <div class="as-qr-box">
                                            <div>
                                                <strong><?= cards_label('QR Verification Token:') ?></strong>
                                                <code><?php echo $esc(substr((string) $card['verification_token'], 0, 16) . '...'); ?></code>
                                            </div>
                                            <div>
                                                <strong><?= cards_label('Card Generation:') ?></strong> <?php echo cards_label(ucfirst((string) $card['generation_status'])); ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($isExpired): ?>
                                        <div class="as-alert as-alert-error" style="margin-top:14px;margin-bottom:0;">
                                            <span class="as-alert-icon" aria-hidden="true">!</span>
                                            <div class="as-alert-body">
                                                <strong><?= cards_label('Card Expired:') ?></strong> <?= cards_label($isDiagnostic ? 'Your 6-month (180-day) validity period has ended.' : 'Renew your card below to extend validity by 1 year.') ?>
                                            </div>
                                        </div>
                                    <?php elseif ($isActive && $isNearExpiry): ?>
                                        <div class="as-alert as-alert-warning" style="margin-top:14px;margin-bottom:0;">
                                            <span class="as-alert-icon" aria-hidden="true">!</span>
                                            <div class="as-alert-body">
                                                <strong><?= cards_label('Expiring Soon:') ?></strong> <?= cards_label('Your card expires on') ?> <?php echo $esc($fmtDate($expDateStr)); ?><?= cards_label('. You can renew early now.') ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:14px;">
                                        <?php if ($isUnpaid): ?>
                                            <a href="<?php echo $esc(getPaymentRedirectUrl((int) $card['registration_id'], (int) $card['id'])); ?>" class="btn btn-primary">
                                                <?= cards_label('Complete Payment') ?>
                                            </a>
                                        <?php endif; ?>

                                        <?php if ($isActive): ?>
                                            <a href="paid_card.php?card_id=<?= (int)$card['id'] ?>&amp;print=1" class="btn btn-outline"><?= cards_label('Print Card') ?></a>
                                            <a href="paid_card.php?card_id=<?= (int)$card['id'] ?>" class="btn btn-outline"><?= cards_label('Full Card View') ?></a>
                                            <a href="<?= $esc(getCardPdfDownloadUrl((int)$card['id'])) ?>" class="btn btn-primary">
                                                <?= cards_label('Download Digital Card PDF') ?>
                                            </a>
                                        <?php endif; ?>

                                        <?php if ($isExpired || ($isActive && $isNearExpiry)): ?>
                                            <a href="<?php echo $esc(getRenewalRedirectUrl((int) $card['id'])); ?>" class="btn btn-accent">
                                                <?= cards_label('Renew Card') ?>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="as-dash-panel">
                        <h2><?= cards_label('Payment & Renewal History') ?></h2>

                        <h3 style="margin:0 0 10px;font-size:15.5px;color:#334155;"><?= cards_label('Payments') ?></h3>
                        <?php if ($payments === []): ?>
                            <p style="color:#5A6478;margin:0 0 18px;"><?= cards_label('No payment transactions recorded yet.') ?></p>
                        <?php else: ?>
                            <div class="as-table-wrap" style="margin-bottom:20px;">
                                <table class="as-table">
                                    <thead>
                                        <tr>
                                            <th><?= cards_label('Card') ?></th>
                                            <th><?= cards_label('Amount') ?></th>
                                            <th><?= cards_label('Method / Gateway') ?></th>
                                            <th><?= cards_label('Txn ID') ?></th>
                                            <th><?= cards_label('Status') ?></th>
                                            <th><?= cards_label('Date') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($payments as $pay): ?>
                                            <tr>
                                                <td><strong><?php echo cards_label(ucfirst((string) $pay['card_type'])); ?></strong></td>
                                                <td>&#8377;<?php echo $esc(number_format((float) $pay['amount'], 2)); ?></td>
                                                <td><?php echo $esc($pay['payment_method'] ?: ($pay['gateway'] ?: '—')); ?></td>
                                                <td><code><?php echo $esc($pay['gateway_transaction_id'] ?: ($pay['gateway_order_id'] ?: '—')); ?></code></td>
                                                <td>
                                                    <span class="as-badge <?php echo $pay['status'] === 'successful' ? 'as-badge-green' : 'as-badge-amber'; ?>">
                                                        <?php echo cards_label(ucfirst((string) $pay['status'])) . ' (' . cards_label((string) $pay['verification_status']) . ')'; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?= $esc($fmtDate($pay['payment_date'])) ?>
                                                    <?php if (cards_receiptable($pay)): ?>
                                                        <a href="receipt.php?payment_id=<?= (int)$pay['id'] ?>"><?= cards_label('Receipt') ?></a>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <h3 style="margin:0 0 10px;font-size:15.5px;color:#334155;"><?= cards_label('Card Renewals') ?></h3>
                        <?php if ($renewals === []): ?>
                            <p style="color:#5A6478;margin:0;"><?= cards_label('No card renewals recorded yet.') ?></p>
                        <?php else: ?>
                            <div class="as-table-wrap">
                                <table class="as-table">
                                    <thead>
                                        <tr>
                                            <th><?= cards_label('Card Number') ?></th>
                                            <th><?= cards_label('Old Expiry') ?></th>
                                            <th><?= cards_label('New Expiry') ?></th>
                                            <th><?= cards_label('Status') ?></th>
                                            <th><?= cards_label('Renewed On') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($renewals as $ren): ?>
                                            <tr>
                                                <td><code><?php echo $esc($ren['card_number']); ?></code></td>
                                                <td><?php echo $esc($fmtDate($ren['old_expiry_date'])); ?></td>
                                                <td><?php echo $esc($fmtDate($ren['new_expiry_date'])); ?></td>
                                                <td>
                                                    <span class="as-badge <?php echo $ren['renewal_status'] === 'successful' ? 'as-badge-green' : 'as-badge-amber'; ?>">
                                                        <?php echo cards_label(ucfirst((string) $ren['renewal_status'])); ?>
                                                    </span>
                                                </td>
                                                <td><?php echo $esc($fmtDate($ren['renewed_at'] ?: $ren['created_at'])); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                    <section id="discount-transactions" class="as-dash-panel">
                        <div class="as-disc-head">
                            <div>
                                <h2><?= cards_label('My Discount Transactions') ?></h2>
                                <p class="as-disc-sub">
                                    <?= cards_label('Confirm partner-logged discounts, dispute mismatches, or record a discount visit (invoice upload is not compulsory).') ?>
                                </p>
                            </div>
                        </div>

                        <?php if (!$discountTableReady): ?>
                            <div class="as-alert as-alert-info" role="status">
                                <span class="as-alert-icon" aria-hidden="true">i</span>
                                <div class="as-alert-body">
                                    <strong><?= cards_label('Waiting for Admin/DB discount table sync.') ?></strong>
                                    <?= cards_label('Partner discount entries and confirmations will appear here automatically once the shared discount table is synced.') ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <details class="as-disc-log-details">
                            <summary class="btn btn-outline as-disc-toggle-btn"><?= cards_label('+ Record a Discount Visit') ?></summary>
                            <form method="post" action="dashboard.php#discount-transactions" class="as-disc-form" id="recordDiscountForm">
                                <?php echo csrf_input(); ?>
                                <input type="hidden" name="discount_action" value="log_visit">

                                <div class="as-grid-2">
                                    <div class="as-field">
                                        <label class="as-label" for="discPartnerName"><?= cards_label('Partner / Business Name or Code') ?> <span class="as-req">*</span></label>
                                        <input class="as-input" id="discPartnerName" name="partner_name" type="text" required maxlength="150" placeholder="<?= cards_label('e.g. City Diagnostics or ASP001') ?>">
                                    </div>
                                    <div class="as-field">
                                        <label class="as-label" for="discVisitDate"><?= cards_label('Visit Date') ?> <span class="as-req">*</span></label>
                                        <input class="as-input" id="discVisitDate" name="visit_date" type="date" required max="<?php echo $esc(date('Y-m-d')); ?>" value="<?php echo $esc(date('Y-m-d')); ?>">
                                    </div>
                                </div>

                                <div class="as-grid-2">
                                    <div class="as-field">
                                        <label class="as-label" for="discBillAmount"><?= cards_label('Bill Amount (₹)') ?> <span class="as-req">*</span></label>
                                        <input class="as-input" id="discBillAmount" name="bill_amount" type="number" step="0.01" min="1" required placeholder="<?= cards_label('e.g. 1000') ?>">
                                    </div>
                                    <div class="as-field">
                                        <label class="as-label" for="discPercent"><?= cards_label('Discount (%)') ?> <span class="as-req">*</span></label>
                                        <input class="as-input" id="discPercent" name="discount_percent" type="number" step="0.01" min="0" max="100" required placeholder="<?= cards_label('e.g. 15') ?>">
                                    </div>
                                </div>

                                <div class="as-disc-calc-preview" aria-live="polite">
                                    <div>
                                        <span><?= cards_label('Discount Amount') ?></span>
                                        <strong id="discPreviewAmount">&#8377;0.00</strong>
                                    </div>
                                    <div>
                                        <span><?= cards_label('Final Payable Amount') ?></span>
                                        <strong id="discPreviewPayable">&#8377;0.00</strong>
                                    </div>
                                </div>

                                <div class="as-field">
                                    <label class="as-label" for="discInvoiceRef"><?= cards_label('Invoice / Reference No. (Optional — upload not compulsory)') ?></label>
                                    <input class="as-input" id="discInvoiceRef" name="invoice_number" type="text" maxlength="100" placeholder="<?= cards_label('Optional bill/receipt number') ?>">
                                </div>

                                <button type="submit" class="btn btn-primary"><?= cards_label('Submit Discount Entry') ?></button>
                            </form>
                        </details>

                        <?php if ($discountTransactions === []): ?>
                            <p style="color:#5A6478;margin:14px 0 0;"><?= cards_label('No discount transactions recorded yet.') ?></p>
                        <?php else: ?>
                            <div class="as-table-wrap" style="margin-top:16px;">
                                <table class="as-table">
                                    <thead>
                                        <tr>
                                            <th><?= cards_label('Txn ID') ?></th>
                                            <th><?= cards_label('Partner') ?></th>
                                            <th><?= cards_label('Date') ?></th>
                                            <th><?= cards_label('Bill') ?></th>
                                            <th><?= cards_label('Discount') ?></th>
                                            <th><?= cards_label('Payable') ?></th>
                                            <th><?= cards_label('Status') ?></th>
                                            <th><?= cards_label('Action') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($discountTransactions as $txn): ?>
                                            <?php
                                            $tStatus = (string) $txn['status'];
                                            $tBadgeClass = match ($tStatus) {
                                                'Confirmed'                   => 'as-badge-green',
                                                'Member Confirmation Pending' => 'as-badge-amber',
                                                'Partner Confirmation Pending'=> 'as-badge-blue',
                                                'Disputed', 'Duplicate Flagged' => 'as-badge-red',
                                                default                       => 'as-badge-blue',
                                            };
                                            ?>
                                            <tr>
                                                <td><code><?php echo $esc($txn['transaction_id']); ?></code></td>
                                                <td><strong><?php echo $esc($txn['partner_name']); ?></strong></td>
                                                <td><?php echo $esc($fmtDate($txn['date_time'])); ?></td>
                                                <td>&#8377;<?php echo $esc(number_format((float) $txn['bill_amount'], 2)); ?></td>
                                                <td>
                                                    <?php echo $esc(number_format((float) $txn['discount_percent'], 1)); ?>%
                                                    <small style="display:block;color:#5A6478;">(-&#8377;<?php echo $esc(number_format((float) $txn['discount_amount'], 2)); ?>)</small>
                                                </td>
                                                <td><strong>&#8377;<?php echo $esc(number_format((float) $txn['payable_amount'], 2)); ?></strong></td>
                                                <td><span class="as-badge <?php echo $tBadgeClass; ?>"><?php echo cards_label($tStatus); ?></span></td>
                                                <td>
                                                    <?php if (!empty($txn['can_confirm']) || !empty($txn['can_dispute'])): ?>
                                                        <div class="as-disc-actions">
                                                            <?php if (!empty($txn['can_confirm'])): ?>
                                                                <form method="post" action="dashboard.php#discount-transactions" style="margin:0;">
                                                                    <?php echo csrf_input(); ?>
                                                                    <input type="hidden" name="discount_action" value="confirm">
                                                                    <input type="hidden" name="transaction_id" value="<?php echo (int) $txn['id']; ?>">
                                                                    <button type="submit" class="btn btn-primary btn-xs"><?= cards_label('Confirm') ?></button>
                                                                </form>
                                                            <?php endif; ?>
                                                            <?php if (!empty($txn['can_dispute'])): ?>
                                                                <form method="post" action="dashboard.php#discount-transactions" class="as-disc-dispute-form" style="margin:0;">
                                                                    <?php echo csrf_input(); ?>
                                                                    <input type="hidden" name="discount_action" value="dispute">
                                                                    <input type="hidden" name="transaction_id" value="<?php echo (int) $txn['id']; ?>">
                                                                    <input type="hidden" name="dispute_reason" value="Amount or visit mismatch reported by member">
                                                                    <button type="submit" class="btn btn-outline btn-xs"><?= cards_label('Dispute') ?></button>
                                                                </form>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <span style="color:#5A6478;font-size:12.5px;">&mdash;</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<script src="assets/js/cards.js" data-labels="<?= cards_js_labels() ?>" defer></script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
