<?php
/**
 * Aapla Sarthi - Member Card Verification (Team B)
 *
 * Supports:
 * 1. QR Verification via ?token=<verification_token>
 * 2. Manual Verification without QR via Unique Membership ID (card_number / member_code)
 *    or Registered Mobile Number (CSRF-protected POST lookup).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/plans.php';
require_once __DIR__ . '/includes/paid_dates.php';
require_once __DIR__ . '/includes/card_pdf_helper.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

function verify_fmt_date(?string $dateStr): string
{
    if ($dateStr === null || trim($dateStr) === '' || $dateStr === '0000-00-00') {
        return 'N/A';
    }
    try {
        return (new DateTimeImmutable($dateStr))->format('d M Y');
    } catch (Throwable $e) {
        return $dateStr;
    }
}

function verify_normalize_mobile(string $input): ?string
{
    $digits = preg_replace('/\D+/', '', $input) ?? '';
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }

    if (preg_match('/^[6-9]\d{9}$/', $digits)) {
        return $digits;
    }

    return null;
}

$token      = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
$lookupRaw  = '';
$card       = null;
$errorState = null;
$searched   = false;
$db         = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_valid_csrf();
    $searched  = true;
    $lookupRaw = trim((string) ($_POST['lookup'] ?? ''));
} elseif (isset($_GET['token'])) {
    $searched = true;
}

if ($searched) {
    try {
        $db = get_db_connection();

        $extraPlanCols = '';
        if (cards_table_has_column($db, 'member_registrations', 'plan_key')) {
            $extraPlanCols .= ', mr.plan_key AS reg_plan_key';
        }
        if (cards_table_has_column($db, 'member_cards', 'plan_key')) {
            $extraPlanCols .= ', mc.plan_key AS card_plan_key';
        }

        $baseSelect = "SELECT mc.*, m.member_code, m.full_name, m.status AS member_status, m.photograph_path,
                              mr.amount, mr.status AS registration_status{$extraPlanCols},
                              EXISTS(
                                  SELECT 1 FROM payments pr
                                  WHERE pr.registration_id = mc.registration_id
                                    AND pr.gateway IN ('Razorpay', 'Razorpay-renewal')
                                    AND pr.verification_status = 'verified'
                                    AND pr.status = 'refunded'
                              ) AS has_full_refund
                       FROM member_cards mc
                       INNER JOIN members m ON m.id = mc.member_id
                       LEFT JOIN member_registrations mr ON mr.id = mc.registration_id AND mr.member_id=mc.member_id AND mr.card_type=mc.card_type";

        if (isset($_GET['token']) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            if (strlen($token) < 6 || strlen($token) > 128) {
                http_response_code(400);
                $errorState = [
                    'title'   => 'Invalid Verification Link',
                    'message' => 'The QR code or verification token is malformed. Please scan a valid Aapla Sarthi digital card or search by Membership ID.',
                ];
            } else {
                $stmt = $db->prepare($baseSelect . ' WHERE BINARY mc.verification_token = :token LIMIT 1');
                $stmt->execute([':token' => $token]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$row) {
                    http_response_code(404);
                    $errorState = [
                        'title'   => 'Card Not Found',
                        'message' => 'No membership record matches this QR verification token.',
                    ];
                } else {
                    $card = $row;
                }
            }
        } else {
            if ($lookupRaw === '') {
                $errorState = [
                    'title'   => 'Enter Membership ID or Mobile Number',
                    'message' => 'Please enter a Unique Membership ID (e.g. H-2026-... or AS-...) or a 10-digit Registered Mobile Number.',
                ];
            } else {
                $verifyIp = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
                $nowTs = time();
                $verifyWindow = array_values(array_filter(
                    is_array($_SESSION['cards_verify_rl'] ?? null) ? $_SESSION['cards_verify_rl'] : [],
                    static fn (mixed $ts): bool => is_int($ts) && ($nowTs - $ts) <= 300
                ));
                $dbVerifyLimited = false;
                if ($verifyIp !== '') {
                    $rlCheck = $db->prepare(
                        "SELECT COUNT(*) FROM audit_logs
                         WHERE module = 'verify_rate_limit'
                           AND action = 'verify_lookup'
                           AND ip_address = ?
                           AND created_at > (NOW() - INTERVAL 5 MINUTE)"
                    );
                    $rlCheck->execute([$verifyIp]);
                    $dbVerifyLimited = ((int) $rlCheck->fetchColumn()) >= 15;
                }
                if (count($verifyWindow) >= 15 || $dbVerifyLimited) {
                    http_response_code(429);
                    $errorState = [
                        'title'   => 'Too Many Verification Attempts',
                        'message' => 'You have reached the verification lookup limit. Please wait a few minutes and try again.',
                    ];
                } else {
                    $verifyWindow[] = $nowTs;
                    $_SESSION['cards_verify_rl'] = $verifyWindow;
                    if (function_exists('log_audit')) {
                        log_audit($db, 'verify_lookup', 'verify_rate_limit', 'post', 'Card verify lookup');
                    }
                    $normalizedMobile = verify_normalize_mobile($lookupRaw);
                    if ($normalizedMobile !== null) {
                        $stmt = $db->prepare(
                            $baseSelect . " WHERE REPLACE(REPLACE(REPLACE(m.mobile, '+91', ''), ' ', ''), '-', '') = :mobile
                                            ORDER BY (mc.status = 'active') DESC, mc.id DESC
                                            LIMIT 1"
                        );
                        $stmt->execute([':mobile' => $normalizedMobile]);
                        $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    } else {
                        $cleanId = strtoupper(preg_replace('/\s+/', '', $lookupRaw) ?? $lookupRaw);
                        $stmt = $db->prepare(
                            $baseSelect . ' WHERE UPPER(mc.card_number) = :cid OR UPPER(m.member_code) = :mid
                                            ORDER BY mc.id DESC
                                            LIMIT 1'
                        );
                        $stmt->execute([':cid' => $cleanId, ':mid' => $cleanId]);
                        $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    }

                    if (!$row) {
                        $errorState = [
                            'title'   => 'No Membership Found',
                            'message' => 'No Aapla Suvidha membership matched "' . $lookupRaw . '". Check the Membership ID or Mobile Number and try again.',
                        ];
                    } else {
                        $card = $row;
                        $card['_mobile_only_lookup'] = ($normalizedMobile !== null);
                    }
                }
            }
        }

        if ($card !== null && function_exists('paid_add_starts')) {
            try {
                $cardsList = [$card];
                paid_add_starts($db, $cardsList);
                $card = $cardsList[0];
            } catch (Throwable $e) {
                error_log('verify.php paid_add_starts error: ' . $e->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('verify.php DB error: ' . $e->getMessage());
        $errorState = [
            'title'   => 'Verification Unavailable',
            'message' => 'We could not verify this membership right now. Please try again.',
        ];
    }
}

$statusKey       = 'pending';
$statusLabel     = 'Pending';
$statusDesc      = '';
$cardTypeLabel   = 'Aapla Suvidha Health Card';
$packageName     = 'Basic Health';
$categories      = [];
$expiryDisplay   = 'N/A';
$issueDisplay    = 'N/A';
$hasPhoto        = false;
$photoRelClean   = '';
$memberInitials  = 'AS';

if ($card !== null) {
    $today      = (new DateTimeImmutable('today'))->format('Y-m-d');
    $rawStatus  = strtolower(trim((string) ($card['status'] ?? '')));
    $validFrom  = trim((string) ($card['valid_from'] ?? ($card['activation_date'] ?? '')));
    $expiryDate = trim((string) ($card['expiry_date'] ?? ''));

    $issueDisplay  = verify_fmt_date($validFrom !== '' ? $validFrom : ($card['payment_date'] ?? ($card['registration_date'] ?? null)));
    $expiryDisplay = verify_fmt_date($expiryDate);

    $plan        = cards_resolve_card_plan_details($card, $db);
    $isGold      = strtolower((string) ($card['card_type'] ?? 'health')) === 'gold';
    $cardTypeLabel = $isGold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card';
    $packageName   = (string) ($plan['name'] ?? $cardTypeLabel);
    $categories    = (array) ($plan['categories'] ?? []);

    $diagnostic = $card['card_type'] === 'diagnostic';
    if ($diagnostic) {
        $cardTypeLabel = $packageName = '10% Home Diagnosis';
        $categories = ['Home Diagnosis Only'];
    }
    $eligible = $card['registration_status'] === 'successful'
        && empty($card['has_full_refund'])
        && in_array($card['member_status'], ['approved','active'], true)
        && ($diagnostic ? (float)$card['amount'] === 0.0 : (!empty($card['payment_date']) && $card['amount'] > 0))
        && !empty($card['activation_date']) && !empty($expiryDate);

    $photoRaw = ltrim(str_replace('\\', '/', trim((string) ($card['photograph_path'] ?? ''))), '/');
    $hasPhoto = $eligible && $token !== '' && preg_match('~^assets/uploads/members/[a-zA-Z0-9_.-]+\.(?:jpe?g|webp|png)$~iD', $photoRaw) && is_file(PROJECT_ROOT . '/' . $photoRaw);
    $photoRelClean = $photoRaw;
    $memberInitials = mb_strtoupper(mb_substr(trim((string) ($card['full_name'] ?? 'AS')), 0, 2) ?: 'AS');

    if (!empty($card['has_full_refund']) || in_array($rawStatus, ['blocked', 'suspended', 'cancelled', 'canceled', 'revoked'], true)) {
        $statusKey   = 'suspended';
        $statusLabel = !empty($card['has_full_refund']) ? 'Cancelled (Refunded)' : ucfirst($rawStatus);
        $statusDesc  = 'This membership card is suspended/cancelled and must NOT be accepted for discounts.';
    } elseif ($rawStatus === 'expired' || ($expiryDate !== '' && $expiryDate !== '0000-00-00' && $expiryDate < $today)) {
        $statusKey   = 'expired';
        $statusLabel = 'Expired';
        $statusDesc  = 'This membership expired on ' . $expiryDisplay . ' and requires renewal.';
    } elseif (!$eligible) {
        $statusDesc = 'Membership approval, payment or validity is pending.';
    } elseif ($card['activation_date'] > date('Y-m-d H:i:s') || substr($validFrom, 0, 10) > $today) {
        $statusLabel = 'Upcoming Activation';
        $statusDesc = 'Benefits are unavailable until activation.';
    } elseif ($rawStatus === 'active' || ($diagnostic && in_array($rawStatus, ['pending','inactive'], true))) {
        $statusKey = 'active';
        $statusLabel = 'Active';
        $statusDesc = 'Membership is active for the eligible services below.';
    } else {
        $statusDesc = 'Membership is awaiting activation.';
    }
    if ($statusKey !== 'active' || $token === '') {
        $hasPhoto = false;
        $card['full_name'] = $memberInitials . '…';
        if (!empty($card['_mobile_only_lookup'])) {
            $rawCardNo = (string) ($card['card_number'] ?? '');
            $card['card_number'] = strlen($rawCardNo) > 6
                ? substr($rawCardNo, 0, 3) . str_repeat('*', strlen($rawCardNo) - 5) . substr($rawCardNo, -2)
                : ($rawCardNo !== '' ? '****' : 'N/A');
        }
    }
    if ($statusKey !== 'active') {
        $categories = [];
    }
}

$basePath  = '../../';
require_once __DIR__ . '/includes/card_language.php';
$pageTitle = cards_text('Verify Member Card') . ' | ' . cards_text('Aapla Suvidha');
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cards.css">

<section class="as-cards-page">
    <div class="container as-verify-wrap">
        <div class="as-page-intro">
            <span class="as-badge as-badge-blue"><?= cards_label('Partner & Public Verification') ?></span>
            <h1><?= cards_label('Verify Aapla Suvidha Membership') ?></h1>
            <p><?= cards_label('Scan a member QR code or verify manually using Unique Membership ID or Registered Mobile Number.') ?></p>
        </div>

        <!-- Lookup Form (Without QR Code) -->
        <div class="as-verify-search-card">
            <form method="post" action="verify.php" class="as-verify-search-form" novalidate>
                <?php echo csrf_input(); ?>
                <div class="as-field" style="flex:1;margin:0;">
                    <label class="as-label" for="verifyLookupInput"><?= cards_label('Unique Membership ID or Registered Mobile Number') ?></label>
                    <input
                        id="verifyLookupInput"
                        name="lookup"
                        type="text"
                        class="as-input"
                        maxlength="80"
                        required
                        placeholder="<?= cards_label('e.g. H-2026-ABCD1234, AS-PUN-2026-00001, or 9876543210') ?>"
                        value="<?php echo e($lookupRaw); ?>"
                    >
                </div>
                <button type="submit" class="btn btn-primary as-verify-submit"><?= cards_label('Verify Member') ?></button>
            </form>

            <div class="as-verify-security-banner" role="alert">
                <strong><?= cards_label('Security Notice:') ?></strong> <?= cards_label('Registered mobile number alone is NOT sufficient proof of identity. Always verify the') ?> <strong><?= cards_label('Unique Membership ID') ?></strong> <?= cards_label('and') ?> <strong><?= cards_label('Member Photograph') ?></strong> <?= cards_label('before approving any discount.') ?>
            </div>
        </div>

        <?php if ($errorState !== null): ?>
            <div class="as-alert as-alert-error" role="alert">
                <span class="as-alert-icon" aria-hidden="true">!</span>
                <div class="as-alert-body">
                    <strong><?php echo cards_label($errorState['title']); ?></strong>
                    <div><?php echo cards_label($errorState['message']); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($card !== null): ?>
            <?php
            $statusBadgeClass = match ($statusKey) {
                'active'    => 'as-badge-green',
                'expired'   => 'as-badge-amber',
                'suspended' => 'as-badge-red',
                default     => 'as-badge-blue',
            };
            ?>
            <div class="as-verify-result-card">
                <div class="as-verify-result-head">
                    <div>
                        <span class="as-verify-brand"><?= cards_label('AAPLA SARTHI • MEMBERSHIP VERIFICATION') ?></span>
                        <h2><?php echo cards_label($cardTypeLabel); ?></h2>
                    </div>
                    <span class="as-badge <?php echo $statusBadgeClass; ?> as-verify-status-pill">
                        <?php echo cards_label($statusLabel); ?>
                    </span>
                </div>

                <div class="as-verify-status-note as-verify-status-note--<?php echo e($statusKey); ?>">
                    <?php echo cards_label($statusDesc); ?>
                </div>

                <div class="as-verify-profile">
                    <div class="as-verify-photo-col">
                        <?php if ($hasPhoto): ?>
                            <img class="as-verify-photo" src="<?php echo e($basePath . $photoRelClean); ?>" alt="<?php echo e((string) ($card['full_name'] ?? 'Member')); ?>">
                        <?php else: ?>
                            <div class="as-verify-photo as-verify-photo-fallback" aria-hidden="true">
                                <?php echo e($memberInitials); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="as-verify-meta">
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Member Name') ?></span>
                            <strong><?php echo e((string) ($card['full_name'] ?? 'N/A')); ?></strong>
                        </div>
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Unique Membership ID') ?></span>
                            <strong><?php echo e((string) ($card['card_number'] ?? 'N/A')); ?></strong>

                        </div>
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Card Type') ?></span>
                            <strong><?php echo cards_label($cardTypeLabel); ?></strong>
                        </div>
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Selected Package') ?></span>
                            <strong><?php echo cards_label($packageName); ?></strong>
                        </div>
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Issue / Activation Date') ?></span>
                            <strong><?php echo e($issueDisplay); ?></strong>
                        </div>
                        <div class="as-verify-meta-item">
                            <span><?= cards_label('Validity / Expiry Date') ?></span>
                            <strong><?php echo e($expiryDisplay); ?></strong>
                        </div>
                    </div>
                </div>

                <div class="as-verify-cats">
                    <h3><?= cards_label('Eligible Discount Categories (') ?><?php echo cards_label($packageName); ?>)</h3>
                    <div class="as-verify-cat-pills">
                        <?php foreach ($categories as $cat): ?>
                            <span class="as-badge as-badge-blue"><?php echo cards_label((string) $cat); ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="as-verify-checklist">
                    <h3><?= cards_label('Partner Discount Approval Checklist') ?></h3>
                    <ol>
                        <li><?= cards_label('Membership status is') ?> <strong><?= cards_label('Active') ?></strong> <?= cards_label('(not Expired, Suspended, or Pending).') ?></li>
                        <li><?= cards_label('Selected package (') ?><strong><?php echo cards_label($packageName); ?></strong><?= cards_label(') includes your business category.') ?></li>
                        <li><?= cards_label('Your business is an authorised and active Aapla Sarthi partner.') ?></li>
                        <li><?= cards_label('The discount offer is approved and applicable to the billed service/item.') ?></li>
                    </ol>
                </div>

                <div class="as-verify-not-ins"><?= cards_label('NOT AN INSURANCE CARD • VALID AT STICKER PARTNER OUTLETS ONLY') ?></div>
            </div>
        <?php endif; ?>

        <div class="as-verify-offline-note" role="note">
            <strong><?= cards_label('Offline Fallback Note:') ?></strong> <?= cards_label('A scan can read a link offline. Reconnect to verify current eligibility. Printed records cannot confirm revocation.') ?>
        </div>
    </div>
</section>
<?php
require_once __DIR__ . '/../../includes/footer.php';
