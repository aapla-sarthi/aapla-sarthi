<?php
/**
 * Aapla Sarthi - Paid Discount Card Registration (Team B)
 *
 * Supports Aapla Suvidha Health Card (₹120, H-Series) and Aapla Suvidha Gold
 * Card (₹200, G-Series). Can be included by index.php?card=health|gold via
 * $selectedCardType, or opened directly.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$flashes = cards_take_flashes();
$old     = cards_take_old_input();

$cardParam = isset($selectedCardType)
    ? strtolower(trim((string) $selectedCardType))
    : strtolower(trim((string) ($old['card_type'] ?? ($_GET['card'] ?? 'health'))));

if (!in_array($cardParam, ['health', 'gold'], true)) {
    $cardParam = 'health';
}

$isLoggedInMember = is_logged_in() && current_user_role() === 'member';
$loggedInEmail    = '';
$loggedInMobile   = '';
$loggedInName     = '';

if ($isLoggedInMember) {
    try {
        $pdo  = get_db_connection();
        $stmt = $pdo->prepare(
            'SELECT u.email, u.mobile, m.full_name
             FROM users u
             LEFT JOIN members m ON m.user_id = u.id
             WHERE u.id = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => (int) current_user_id()]);
        $row = $stmt->fetch();
        if ($row) {
            $loggedInEmail  = (string) ($row['email'] ?? '');
            $loggedInMobile = (string) ($row['mobile'] ?? '');
            $loggedInName   = (string) ($row['full_name'] ?? '');
        }
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Cards] Logged-in prefill skipped: ' . $e->getMessage());
    }
}

$districts = [
    'Ahmednagar', 'Akola', 'Amravati', 'Aurangabad [Chh. Sambhajinagar]', 'Beed',
    'Bhandara', 'Buldhana', 'Chandrapur', 'Dhule', 'Gadchiroli', 'Gondia', 'Hingoli',
    'Jalgaon', 'Jalna', 'Kolhapur', 'Latur', 'Mumbai City', 'Mumbai Suburban',
    'Nagpur', 'Nanded', 'Nandurbar', 'Nashik', 'Osmanabad [Dharashiv]', 'Palghar',
    'Parbhani', 'Pune', 'Raigad', 'Ratnagiri', 'Sangli', 'Satara', 'Sindhudurg',
    'Solapur', 'Thane', 'Wardha', 'Washim', 'Yavatmal',
];

$basePath  = '../../';
$pageTitle = $cardParam === 'gold'
    ? 'Aapla Suvidha Gold Card Registration'
    : 'Aapla Suvidha Health Card Registration';
$activeNav = 'cards';
require_once __DIR__ . '/../../includes/header.php';
?>
<style>
.cr-wrap{max-width:860px;margin:0 auto}
.cr-tiers{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1.25rem}
@media(max-width:640px){.cr-tiers{grid-template-columns:1fr}}
.cr-tier{border:2px solid #cbd5e1;border-radius:14px;padding:1.15rem;background:#f8fafc;cursor:pointer;transition:.15s}
.cr-tier.is-selected{border-color:#173A8A;background:#eef4ff;box-shadow:0 6px 18px rgba(23,58,138,.1)}
.cr-tier.is-gold.is-selected{border-color:#d4a017;background:#fffbeb}
.cr-card{background:#fff;border:1px solid #dbe4f3;border-radius:16px;padding:1.75rem;box-shadow:0 8px 24px rgba(23,58,138,.08)}
.cr-grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
@media(max-width:640px){.cr-grid{grid-template-columns:1fr}}
.cr-field{margin-bottom:.95rem}
.cr-label{display:block;font-weight:700;font-size:.88rem;color:#1e293b;margin-bottom:.35rem}
.cr-input,.cr-select,.cr-textarea{width:100%;padding:.72rem .85rem;border:1.5px solid #cbd5e1;border-radius:10px;font-size:.96rem;background:#f8fafc;color:#0f172a}
.cr-input:focus,.cr-select:focus,.cr-textarea:focus{outline:none;border-color:#173A8A;background:#fff}
.cr-pills{display:flex;flex-wrap:wrap;gap:.65rem}
.cr-pill{display:inline-flex;align-items:center;gap:.4rem;background:#f1f5f9;border:1.5px solid #cbd5e1;padding:.5rem .9rem;border-radius:999px;font-size:.88rem;font-weight:700;cursor:pointer;color:#1e293b}
.cr-terms{background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:12px;padding:1rem;font-size:.9rem;line-height:1.55;color:#334155;margin-bottom:.85rem}
.cr-agree{display:flex;align-items:flex-start;gap:.65rem;background:#ecfdf5;border:1.5px solid #10b981;border-radius:12px;padding:.9rem 1rem;margin-bottom:1.25rem;font-weight:600;color:#065f46}
</style>

<section class="section">
    <div class="container cr-wrap">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <h1 style="margin:0 0 .35rem;color:#173A8A;">Aapla Suvidha Card Registration</h1>
            <p style="margin:0;color:#475569;">One Card, Multiple Benefits &bull; Valid for 1 Year after 30-Day Activation</p>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <?php
            $isErr  = $flash['type'] === 'error';
            $bg     = $isErr ? '#fef2f2' : '#ecfdf5';
            $border = $isErr ? '#fecaca' : '#a7f3d0';
            $color  = $isErr ? '#991b1b' : '#065f46';
            ?>
            <div role="alert" style="background:<?php echo $bg; ?>;border:1px solid <?php echo $border; ?>;color:<?php echo $color; ?>;padding:1rem 1.15rem;border-radius:12px;margin-bottom:1.25rem;">
                <strong><?php echo e($flash['message']); ?></strong>
                <?php if (!empty($flash['errors'])): ?>
                    <ul style="margin:.5rem 0 0 1.25rem;padding:0;">
                        <?php foreach ($flash['errors'] as $err): ?>
                            <li><?php echo e($err); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <div class="cr-card">
            <form method="post" action="process_registration.php" enctype="multipart/form-data" novalidate>
                <?php echo csrf_input(); ?>

                <h2 style="margin:0 0 .75rem;color:#173A8A;font-size:1.15rem;">1. Choose Your Card Tier *</h2>
                <div class="cr-tiers" role="radiogroup" aria-label="Card Tier">
                    <label class="cr-tier <?php echo $cardParam === 'health' ? 'is-selected' : ''; ?>" data-tier="health">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem;">
                            <span style="font-weight:800;color:#173A8A;font-size:1.05rem;">
                                <input type="radio" name="card_type" value="health" <?php echo $cardParam === 'health' ? 'checked' : ''; ?>>
                                Health Card (H-Series)
                            </span>
                            <strong style="color:#0a7d3e;font-size:1.15rem;">&#8377;120</strong>
                        </div>
                        <p style="margin:0;color:#475569;font-size:.88rem;line-height:1.5;">
                            Discounts on clinics, medical stores, diagnostics, and hospitals.
                        </p>
                    </label>

                    <label class="cr-tier is-gold <?php echo $cardParam === 'gold' ? 'is-selected' : ''; ?>" data-tier="gold">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem;">
                            <span style="font-weight:800;color:#8A6100;font-size:1.05rem;">
                                <input type="radio" name="card_type" value="gold" <?php echo $cardParam === 'gold' ? 'checked' : ''; ?>>
                                Gold Card (G-Series)
                            </span>
                            <strong style="color:#0a7d3e;font-size:1.15rem;">&#8377;200</strong>
                        </div>
                        <p style="margin:0;color:#475569;font-size:.88rem;line-height:1.5;">
                            All Health Card benefits plus discounts at general businesses.
                        </p>
                    </label>
                </div>

                <h2 style="margin:1.15rem 0 .75rem;color:#173A8A;font-size:1.15rem;">2. Personal Details</h2>
                <div class="cr-grid">
                    <div class="cr-field">
                        <label class="cr-label" for="full_name">Full Name *</label>
                        <input class="cr-input" id="full_name" name="full_name" type="text" required maxlength="200"
                               value="<?php echo e((string) ($old['full_name'] ?? $loggedInName)); ?>">
                    </div>
                    <div class="cr-field">
                        <label class="cr-label" for="date_of_birth">Date of Birth *</label>
                        <input class="cr-input" id="date_of_birth" name="date_of_birth" type="date" required
                               value="<?php echo e((string) ($old['date_of_birth'] ?? '')); ?>">
                    </div>
                </div>

                <div class="cr-field">
                    <label class="cr-label">Gender *</label>
                    <?php $genderOld = (string) ($old['gender'] ?? ''); ?>
                    <div class="cr-pills">
                        <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'] as $gVal => $gLabel): ?>
                            <label class="cr-pill">
                                <input type="radio" name="gender" value="<?php echo e($gVal); ?>" <?php echo $genderOld === $gVal ? 'checked' : ''; ?>>
                                <?php echo e($gLabel); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="cr-grid">
                    <div class="cr-field">
                        <label class="cr-label" for="mobile">Mobile Number (10 digits) *</label>
                        <input class="cr-input" id="mobile" name="mobile" type="tel" required maxlength="10" inputmode="numeric"
                               value="<?php echo e((string) ($old['mobile'] ?? $loggedInMobile)); ?>">
                    </div>
                    <div class="cr-field">
                        <label class="cr-label" for="alternate_mobile">Alternate Mobile Number</label>
                        <input class="cr-input" id="alternate_mobile" name="alternate_mobile" type="tel" maxlength="10" inputmode="numeric"
                               value="<?php echo e((string) ($old['alternate_mobile'] ?? '')); ?>">
                    </div>
                </div>

                <div class="cr-grid">
                    <div class="cr-field">
                        <label class="cr-label" for="email">Email Address *</label>
                        <input class="cr-input" id="email" name="email" type="email" required maxlength="190"
                               value="<?php echo e((string) ($old['email'] ?? $loggedInEmail)); ?>">
                    </div>
                    <div class="cr-field">
                        <label class="cr-label" for="vendor_code">Authorised Vendor Code (Optional)</label>
                        <input class="cr-input" id="vendor_code" name="vendor_code" type="text" maxlength="30"
                               placeholder="e.g. VEN0001" style="text-transform:uppercase;"
                               value="<?php echo e((string) ($old['vendor_code'] ?? '')); ?>">
                    </div>
                </div>

                <h2 style="margin:1.15rem 0 .75rem;color:#173A8A;font-size:1.15rem;">3. Address &amp; Photograph</h2>
                <div class="cr-field">
                    <label class="cr-label" for="address">Full Address *</label>
                    <textarea class="cr-textarea" id="address" name="address" rows="2" required maxlength="1000"><?php echo e((string) ($old['address'] ?? '')); ?></textarea>
                </div>

                <div class="cr-grid">
                    <div class="cr-field">
                        <label class="cr-label" for="landmark">Landmark</label>
                        <input class="cr-input" id="landmark" name="landmark" type="text" maxlength="150"
                               value="<?php echo e((string) ($old['landmark'] ?? '')); ?>">
                    </div>
                    <div class="cr-field">
                        <label class="cr-label" for="pincode">Pincode (6 digits) *</label>
                        <input class="cr-input" id="pincode" name="pincode" type="tel" required maxlength="6" inputmode="numeric"
                               value="<?php echo e((string) ($old['pincode'] ?? '')); ?>">
                    </div>
                </div>

                <div class="cr-grid">
                    <div class="cr-field">
                        <label class="cr-label" for="district">District *</label>
                        <select class="cr-select" id="district" name="district" required>
                            <option value="">-- Select District --</option>
                            <?php $distOld = (string) ($old['district'] ?? ''); ?>
                            <?php foreach ($districts as $dist): ?>
                                <option value="<?php echo e($dist); ?>" <?php echo $distOld === $dist ? 'selected' : ''; ?>>
                                    <?php echo e($dist); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cr-field">
                        <label class="cr-label" for="district_code">District Code (Optional)</label>
                        <input class="cr-input" id="district_code" name="district_code" type="text" maxlength="20"
                               placeholder="Auto-derived if blank (e.g. PUN)" style="text-transform:uppercase;"
                               value="<?php echo e((string) ($old['district_code'] ?? '')); ?>">
                    </div>
                </div>

                <div class="cr-field">
                    <label class="cr-label" for="photograph">ID Size Photograph (JPEG, PNG, or WebP &bull; Max 2 MB) *</label>
                    <input class="cr-input" id="photograph" name="photograph" type="file"
                           accept="image/jpeg,image/png,image/webp" required>
                </div>

                <?php if (!$isLoggedInMember): ?>
                    <h2 style="margin:1.15rem 0 .75rem;color:#173A8A;font-size:1.15rem;">4. Member Portal Password</h2>
                    <div class="cr-grid">
                        <div class="cr-field">
                            <label class="cr-label" for="password">Create Password (min 8 chars) *</label>
                            <input class="cr-input" id="password" name="password" type="password" required minlength="8" autocomplete="new-password">
                        </div>
                        <div class="cr-field">
                            <label class="cr-label" for="password_confirm">Confirm Password *</label>
                            <input class="cr-input" id="password_confirm" name="password_confirm" type="password" required minlength="8" autocomplete="new-password">
                        </div>
                    </div>
                <?php endif; ?>

                <h2 style="margin:1.15rem 0 .75rem;color:#173A8A;font-size:1.15rem;">5. Terms &amp; Conditions</h2>
                <div class="cr-terms">
                    <p style="margin:0 0 .5rem;">
                        <strong>Important Terms:</strong> Discounts apply <strong>only at participating partner outlets displaying the Aapla Sarthi sticker</strong>,
                        <strong>only to the named cardholder</strong> (non-transferable, valid ID proof may be required), and the card activates
                        <strong>after a 30-day pending period</strong> following verified payment.
                    </p>
                    <p style="margin:0;">
                        Registration fees (Health Card &#8377;120 / Gold Card &#8377;200) are non-refundable and services are valid for 1 year from activation.
                    </p>
                </div>

                <label class="cr-agree">
                    <input type="checkbox" name="terms_accepted" value="1" <?php echo !empty($old['terms_accepted']) ? 'checked' : ''; ?> required>
                    <span>I accept the Terms &amp; Conditions and confirm that all submitted details are accurate. *</span>
                </label>

                <div style="display:flex;flex-wrap:wrap;gap:.75rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;min-width:220px;padding:.9rem 1.25rem;font-size:1rem;">
                        Proceed to Payment
                    </button>
                    <a href="index.php" class="btn btn-outline">Back to Cards</a>
                </div>
            </form>
        </div>
    </div>
</section>

<script>
(function () {
    const tiers = document.querySelectorAll('[data-tier]');
    tiers.forEach((tier) => {
        const radio = tier.querySelector('input[type="radio"]');
        if (!radio) return;
        radio.addEventListener('change', () => {
            tiers.forEach((t) => t.classList.remove('is-selected'));
            if (radio.checked) tier.classList.add('is-selected');
        });
    });
})();
</script>
<?php
require_once __DIR__ . '/../../includes/footer.php';
