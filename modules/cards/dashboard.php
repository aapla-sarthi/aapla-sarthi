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

require_role(['member'], 'login.php');

$userId   = (int) current_user_id();
require_once __DIR__ . '/includes/card_payments.php';
$pdo = cards_payment_db();
cards_refresh_status($pdo, $userId);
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

$cards    = [];
$payments = [];
$renewals = [];

if ($member !== null) {
    $memberId = (int) $member['id'];

    $cardsStmt = $pdo->prepare(
        'SELECT mc.id, mc.registration_id, mc.card_type, mc.card_number,
                mc.verification_token, mc.qr_code_path, mc.pdf_path,
                mc.generation_status, mc.status AS card_status,
                mc.registration_date, mc.payment_date, mc.activation_date,
                mc.expiry_date, mc.generated_at,
                mr.status AS registration_status, mr.amount
         FROM member_cards mc
         INNER JOIN member_registrations mr ON mr.id = mc.registration_id
         WHERE mc.member_id = :member_id
         ORDER BY mc.id DESC'
    );
    $cardsStmt->execute([':member_id' => $memberId]);
    $cards = $cardsStmt->fetchAll() ?: [];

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
}

$basePath  = '../../';
$pageTitle = 'Member Dashboard';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';

$esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fmtDate = static function (?string $dt): string {
    if ($dt === null || trim($dt) === '') {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts !== false ? date('d M Y', $ts) : $dt;
};
?>
<style>
.db-wrap{max-width:1040px;margin:0 auto}
.db-top{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:1rem;margin-bottom:1.5rem}
.db-grid{display:grid;grid-template-columns:320px 1fr;gap:1.5rem;align-items:start}
@media(max-width:860px){.db-grid{grid-template-columns:1fr}}
.db-panel{background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:1.5rem;box-shadow:0 8px 24px rgba(23,58,138,.07);margin-bottom:1.5rem}
.db-avatar{width:96px;height:96px;border-radius:14px;object-fit:cover;border:2px solid #173A8A;background:#eef4ff;display:flex;align-items:center;justify-content:center;font-size:2rem;font-weight:800;color:#173A8A}
.db-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem;margin-top:1rem}
.db-meta-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:.7rem .85rem}
.db-meta-item span{display:block;font-size:.76rem;color:#64748b;font-weight:700;text-transform:uppercase}
.db-meta-item strong{display:block;font-size:.94rem;color:#0f172a;margin-top:.15rem;word-break:break-word}
.db-badge{display:inline-block;padding:.28rem .75rem;border-radius:999px;font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em}
.db-badge-active{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
.db-badge-pending{background:#fffbeb;color:#92400e;border:1px solid #fde68a}
.db-badge-unpaid{background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe}
.db-badge-expired{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.db-table{width:100%;border-collapse:collapse;font-size:.9rem}
.db-table th,.db-table td{padding:.65rem .75rem;border-bottom:1px solid #e2e8f0;text-align:left}
.db-table th{background:#f8fafc;color:#1e293b;font-weight:700;font-size:.82rem;text-transform:uppercase}
</style>

<section class="section">
    <div class="container db-wrap">
        <div class="db-top">
            <div>
                <h1 style="margin:0 0 .25rem;color:#173A8A;">Member Dashboard</h1>
                <p style="margin:0;color:#475569;">Manage your Aapla Suvidha Card, activation status, and payments.</p>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:.65rem;align-items:center;">
                <a href="index.php" class="btn btn-primary">Apply for New Card</a>
                <form method="post" action="logout.php" style="margin:0;">
                    <?php echo csrf_input(); ?>
                    <button type="submit" class="btn btn-outline">Logout</button>
                </form>
            </div>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <div role="status" style="background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;padding:.9rem 1.1rem;border-radius:12px;margin-bottom:1.25rem;">
                <?php echo $esc($flash['message']); ?>
            </div>
        <?php endforeach; ?>

        <?php if ($member === null): ?>
            <div class="db-panel">
                <h2 style="margin:0 0 .5rem;color:#173A8A;">Member Profile Not Found</h2>
                <p style="margin:0 0 1rem;color:#475569;">No member profile is linked to your account yet.</p>
                <a href="index.php" class="btn btn-primary">Apply for a Card</a>
            </div>
        <?php else: ?>
            <?php
            $photoPathRaw = trim((string) ($member['photograph_path'] ?? ''));
            $photoClean   = ltrim(str_replace('\\', '/', $photoPathRaw), '/');
            $hasPhotoFile = $photoClean !== '' && is_file(PROJECT_ROOT . '/' . $photoClean);
            $initials     = strtoupper(substr(trim((string) $member['full_name']), 0, 1) ?: 'M');
            ?>
            <div class="db-grid">
                <aside class="db-panel">
                    <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1rem;">
                        <?php if ($hasPhotoFile): ?>
                            <img class="db-avatar" src="<?php echo $esc($basePath . $photoClean); ?>" alt="<?php echo $esc($member['full_name']); ?>">
                        <?php else: ?>
                            <div class="db-avatar" aria-hidden="true"><?php echo $esc($initials); ?></div>
                        <?php endif; ?>
                        <div>
                            <h2 style="margin:0 0 .25rem;color:#173A8A;font-size:1.2rem;"><?php echo $esc($member['full_name']); ?></h2>
                            <div style="font-weight:700;color:#0a7d3e;font-size:.9rem;"><?php echo $esc($member['member_code']); ?></div>
                            <span class="db-badge <?php echo $member['status'] === 'active' ? 'db-badge-active' : 'db-badge-pending'; ?>" style="margin-top:.35rem;">
                                <?php echo $esc($member['status']); ?>
                            </span>
                        </div>
                    </div>

                    <div style="font-size:.92rem;color:#334155;line-height:1.65;">
                        <div><strong>Mobile:</strong> <?php echo $esc($member['mobile']); ?></div>
                        <div><strong>Email:</strong> <?php echo $esc($member['email'] ?: '—'); ?></div>
                        <div><strong>District:</strong> <?php echo $esc($member['district'] ?: '—'); ?></div>
                        <div><strong>Pincode:</strong> <?php echo $esc($member['pincode']); ?></div>
                        <div><strong>Address:</strong> <?php echo $esc($member['address']); ?></div>
                    </div>
                </aside>

                <div>
                    <section class="db-panel">
                        <h2 style="margin:0 0 1rem;color:#173A8A;">Digital Card Status &amp; Lifecycle</h2>

                        <?php if ($cards === []): ?>
                            <p style="color:#475569;margin:0 0 1rem;">You have not applied for a Health or Gold card yet.</p>
                            <a href="index.php?card=health" class="btn btn-primary">Apply for Health Card (&#8377;120)</a>
                            <a href="index.php?card=gold" class="btn btn-accent">Apply for Gold Card (&#8377;200)</a>
                        <?php else: ?>
                            <?php
                            $now   = new DateTimeImmutable('now');
                            $today = new DateTimeImmutable('today');
                            ?>
                            <?php foreach ($cards as $card): ?>
                                <?php
                                $isGold       = $card['card_type'] === 'gold';
                                $tierTitle    = $isGold ? 'Gold Card (₹200)' : 'Health Card (₹120)';
                                $regStatus    = (string) $card['registration_status'];
                                $cardStatus   = (string) $card['card_status'];
                                $paymentDate  = $card['payment_date'];
                                $actDateStr   = $card['activation_date'];
                                $expDateStr   = $card['expiry_date'];

                                // The shared trigger fills activation_date even before payment.
                                $available = !in_array($cardStatus, ['blocked', 'cancelled'], true);
                                $paid = $available && $regStatus === 'successful' && $paymentDate !== null;
                                if (!$paymentDate) {
                                    $actDateStr = null;
                                }
                                $isUnpaid     = $cardStatus === 'pending' && ($regStatus === 'pending' && $paymentDate === null);
                                $actDateObj   = $actDateStr ? new DateTimeImmutable($actDateStr) : null;
                                $expDateObj   = $expDateStr ? new DateTimeImmutable($expDateStr) : null;
                                $isWaiting30  = $paid && (
                                    in_array($cardStatus, ['pending', 'inactive'], true)
                                    || ($actDateObj !== null && $actDateObj > $now)
                                );
                                $daysToAct    = ($actDateObj !== null && $actDateObj > $now)
                                    ? (int) ceil(($actDateObj->getTimestamp() - $now->getTimestamp()) / 86400)
                                    : 0;
                                $isExpired    = $paid && !$isWaiting30 && (($cardStatus === 'expired') || ($expDateObj !== null && $expDateObj < $today));
                                $isNearExpiry = !$isExpired && $expDateObj !== null && $expDateObj <= $today->modify('+30 days');
                                $isActive     = $paid && !$isWaiting30 && !$isExpired && $cardStatus === 'active';
                                ?>
                                <div style="border:1.5px solid <?php echo $isGold ? '#d4a017' : '#cbd5e1'; ?>;border-radius:14px;padding:1.25rem;margin-bottom:1rem;background:#fff;">
                                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.5rem;">
                                        <div>
                                            <strong style="font-size:1.1rem;color:#173A8A;"><?php echo $esc($tierTitle); ?></strong>
                                            <div style="font-weight:700;color:#0f172a;margin-top:.15rem;">Card No: <?php echo $esc($card['card_number']); ?></div>
                                        </div>
                                        <?php if ($isUnpaid): ?>
                                            <span class="db-badge db-badge-unpaid">Pending Payment</span>
                                        <?php elseif ($isWaiting30): ?>
                                            <span class="db-badge db-badge-pending">30-Day Waiting Period</span>
                                        <?php elseif ($isExpired): ?>
                                            <span class="db-badge db-badge-expired">Expired</span>
                                        <?php elseif ($isActive): ?>
                                            <span class="db-badge db-badge-active">Active</span>
                                        <?php else: ?>
                                            <span class="db-badge db-badge-expired"><?php echo $esc(ucfirst($available && !$paid ? $regStatus : $cardStatus)); ?></span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="db-meta">
                                        <div class="db-meta-item">
                                            <span>Registration Date</span>
                                            <strong><?php echo $esc($fmtDate($card['registration_date'])); ?></strong>
                                        </div>
                                        <div class="db-meta-item">
                                            <span>Payment Date</span>
                                            <strong><?php echo $esc($fmtDate($paymentDate)); ?></strong>
                                        </div>
                                        <div class="db-meta-item">
                                            <span>Activation Date</span>
                                            <strong><?php echo $esc($fmtDate($actDateStr)); ?></strong>
                                        </div>
                                        <div class="db-meta-item">
                                            <span>Expiry Date</span>
                                            <strong><?php echo $esc($fmtDate($expDateStr)); ?></strong>
                                        </div>
                                    </div>

                                    <?php if ($isWaiting30): ?>
                                        <div style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:10px;padding:.75rem 1rem;margin-top:.9rem;font-size:.92rem;">
                                            <?php if ($actDateObj !== null && $daysToAct > 0): ?>
                                                Your card is in the 30-day activation waiting period: <strong><?php echo $daysToAct; ?> day(s) remaining</strong> until scheduled activation on <strong><?php echo $esc($fmtDate($actDateStr)); ?></strong>.
                                            <?php else: ?>
                                                Your card is awaiting activation<?php echo $actDateStr ? ' (scheduled for ' . $esc($fmtDate($actDateStr)) . ')' : ''; ?>.
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($isActive): ?>
                                        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:.75rem 1rem;margin-top:.9rem;font-size:.88rem;color:#334155;">
                                            <strong>QR Verification Token:</strong> <code><?php echo $esc(substr((string) $card['verification_token'], 0, 16) . '...'); ?></code>
                                            &middot; <strong>Card Generation:</strong> <?php echo $esc(ucfirst((string) $card['generation_status'])); ?>
                                        </div>
                                    <?php endif; ?>

                                    <div style="display:flex;flex-wrap:wrap;gap:.65rem;margin-top:1rem;">
                                        <?php if ($isUnpaid): ?>
                                            <a href="<?php echo $esc(getPaymentRedirectUrl((int) $card['registration_id'], (int) $card['id'])); ?>" class="btn btn-primary">
                                                Complete Payment
                                            </a>
                                        <?php endif; ?>

                                        <?php if ($isActive): ?>
                                            <?php
                                            $pdfUrl = !empty($card['pdf_path'])
                                                ? $basePath . ltrim((string) $card['pdf_path'], '/')
                                                : getCardPdfDownloadUrl((int) $card['id']);
                                            ?>
                                            <?php if (!empty($card['pdf_path']) || is_file(__DIR__ . '/download_card.php')): ?>
                                            <a href="<?php echo $esc($pdfUrl); ?>" class="btn btn-primary">
                                                Download Digital Card PDF
                                            </a>
                                            <?php else: ?>
                                                <span>Digital card PDF pending</span>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <?php if ($isExpired || ($isActive && $isNearExpiry)): ?>
                                            <a href="<?php echo $esc(getRenewalRedirectUrl((int) $card['id'])); ?>" class="btn btn-accent">
                                                Renew Card
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="db-panel">
                        <h2 style="margin:0 0 1rem;color:#173A8A;">Payment &amp; Renewal History</h2>

                        <h3 style="margin:0 0 .5rem;font-size:1rem;color:#334155;">Payments</h3>
                        <?php if ($payments === []): ?>
                            <p style="color:#64748b;margin:0 0 1.25rem;">No payment transactions recorded yet.</p>
                        <?php else: ?>
                            <div style="overflow-x:auto;margin-bottom:1.25rem;">
                                <table class="db-table">
                                    <thead>
                                        <tr>
                                            <th>Card</th>
                                            <th>Amount</th>
                                            <th>Method / Gateway</th>
                                            <th>Txn ID</th>
                                            <th>Status</th>
                                            <th>Date</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($payments as $pay): ?>
                                            <tr>
                                                <td><?php echo $esc(ucfirst((string) $pay['card_type'])); ?></td>
                                                <td>&#8377;<?php echo $esc(number_format((float) $pay['amount'], 2)); ?></td>
                                                <td><?php echo $esc($pay['payment_method'] ?: ($pay['gateway'] ?: '—')); ?></td>
                                                <td><?php echo $esc($pay['gateway_transaction_id'] ?: ($pay['gateway_order_id'] ?: '—')); ?></td>
                                                <td><?php echo $esc(ucfirst((string) $pay['status']) . ' (' . $pay['verification_status'] . ')'); ?></td>
                                                <td><?php echo $esc($fmtDate($pay['payment_date'])); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <h3 style="margin:0 0 .5rem;font-size:1rem;color:#334155;">Card Renewals</h3>
                        <?php if ($renewals === []): ?>
                            <p style="color:#64748b;margin:0;">No card renewals recorded yet.</p>
                        <?php else: ?>
                            <div style="overflow-x:auto;">
                                <table class="db-table">
                                    <thead>
                                        <tr>
                                            <th>Card Number</th>
                                            <th>Old Expiry</th>
                                            <th>New Expiry</th>
                                            <th>Status</th>
                                            <th>Renewed On</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($renewals as $ren): ?>
                                            <tr>
                                                <td><?php echo $esc($ren['card_number']); ?></td>
                                                <td><?php echo $esc($fmtDate($ren['old_expiry_date'])); ?></td>
                                                <td><?php echo $esc($fmtDate($ren['new_expiry_date'])); ?></td>
                                                <td><?php echo $esc(ucfirst((string) $ren['renewal_status'])); ?></td>
                                                <td><?php echo $esc($fmtDate($ren['renewed_at'] ?: $ren['created_at'])); ?></td>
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
<?php
require_once __DIR__ . '/../../includes/footer.php';
