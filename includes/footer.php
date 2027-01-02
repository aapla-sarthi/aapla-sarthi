<?php
/**
 * Shared Site Footer (Team A)
 *
 * Design: Shubham's footer (royal blue, yellow headings, collapsible link groups).
 * Included at the bottom of every page, after includes/header.php.
 */

require_once __DIR__ . '/i18n.php';


$basePath = isset($basePath) ? (string) $basePath : as_base_path();
if ($basePath !== '' && substr($basePath, -1) !== '/') {
    $basePath .= '/';
}
$L = isset($asLinks) && is_array($asLinks) ? $asLinks : [];
// Footer "How to…" links open the matching tab / tutorial on the Help & Tutorials page (22 Dec)
$helpPage = $basePath . 'modules/home/help.php';
$L += [
    'help_member'   => $helpPage . '?cat=member',
    'help_discount' => $helpPage . '?cat=discount',
    'help_find'     => $helpPage . '?cat=other#tut-w-find-provider',
];
$link = static function (string $key) use ($L, $basePath): string {
    return $L[$key] ?? ($basePath . 'modules/home/index.php');
};

/*
 * Social links come from Admin → Social Media (table `social_links`, "Shown in: Footer").
 * Until Admin adds any, the default icons below are shown; ones without a URL go nowhere.
 */
require_once __DIR__ . '/site_content.php';
$socialLinks = as_get_social_links('footer');
if (!$socialLinks) {
    $socialLinks = [
        ['name' => 'YouTube',   'icon' => 'youtube',   'url' => 'https://www.youtube.com/@aaplasarthi'],
        ['name' => 'Instagram', 'icon' => 'instagram', 'url' => 'https://www.instagram.com/aaplasarthi'],
        ['name' => 'Facebook',  'icon' => 'facebook',  'url' => 'https://www.facebook.com/aaplasarthi'],
        ['name' => 'X',         'icon' => 'x',         'url' => 'https://x.com/AaplaSarthi'],
        ['name' => 'WhatsApp',  'icon' => 'whatsapp',  'url' => 'https://wa.me/918689957655'],
    ];
}

$socialIcons = [
    'other'     => '<path d="M10.6 13.4a1 1 0 0 1 0-1.4l3.4-3.4a1 1 0 1 1 1.4 1.4L12 13.4a1 1 0 0 1-1.4 0zM13.5 6.1l1.6-1.6a4.5 4.5 0 0 1 6.4 6.4l-2.5 2.5a4.5 4.5 0 0 1-6.4 0 1 1 0 1 1 1.4-1.4 2.5 2.5 0 0 0 3.6 0l2.5-2.5a2.5 2.5 0 0 0-3.6-3.6l-1.6 1.6a1 1 0 1 1-1.4-1.4zM10.5 17.9l-1.6 1.6a4.5 4.5 0 0 1-6.4-6.4L5 10.6a4.5 4.5 0 0 1 6.4 0 1 1 0 1 1-1.4 1.4 2.5 2.5 0 0 0-3.6 0l-2.5 2.5a2.5 2.5 0 0 0 3.6 3.6l1.6-1.6a1 1 0 1 1 1.4 1.4z"/>',
    'youtube'   => '<path d="M23 7.2a3 3 0 0 0-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 0 0 1 7.2 31 31 0 0 0 .5 12a31 31 0 0 0 .5 4.8 3 3 0 0 0 2.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1 31 31 0 0 0 .5-4.8 31 31 0 0 0-.5-4.8zM9.7 15.1V8.9l5.8 3.1-5.8 3.1z"/>',
    'instagram' => '<path d="M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10zm0 8.2a3.2 3.2 0 1 1 0-6.4 3.2 3.2 0 0 1 0 6.4zM17.3 5.5a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4zM12 2.2c2.7 0 3 0 4 .1 1 0 1.6.2 2 .4.5.2.9.4 1.3.8.4.4.6.8.8 1.3.1.4.3 1 .4 2 0 1 .1 1.3.1 4s0 3-.1 4c0 1-.2 1.6-.4 2-.2.5-.4.9-.8 1.3-.4.4-.8.6-1.3.8-.4.1-1 .3-2 .4-1 0-1.3.1-4 .1s-3 0-4-.1c-1 0-1.6-.2-2-.4a3.6 3.6 0 0 1-1.3-.8 3.6 3.6 0 0 1-.8-1.3c-.1-.4-.3-1-.4-2 0-1-.1-1.3-.1-4s0-3 .1-4c0-1 .2-1.6.4-2 .2-.5.4-.9.8-1.3.4-.4.8-.6 1.3-.8.4-.1 1-.3 2-.4 1 0 1.3-.1 4-.1z"/>',
    'facebook'  => '<path d="M14 8.5V6.6c0-.9.6-1.1 1-1.1h2.6V1.6L14 1.5c-4 0-4.9 3-4.9 4.9v2.1H6.8v4H9.1V22.5H14V12.5h3.3l.4-4H14z"/>',
    'x'         => '<path d="M17.8 2.5h3.3l-7.2 8.2 8.5 10.8h-6.6l-5.2-6.6-5.9 6.6H1.4l7.7-8.8L1 2.5h6.8l4.7 6.1 5.3-6.1zm-1.2 17h1.8L7.5 4.4H5.5l11.1 15.1z"/>',
    'whatsapp'  => '<path d="M17.5 14.4c-.3-.1-1.8-.9-2-1-.3-.1-.5-.1-.7.1-.2.3-.8 1-.9 1.2-.2.2-.3.2-.6.1-.3-.1-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.7-2.1-.2-.3 0-.5.1-.6l.4-.5c.1-.2.2-.3.3-.5.1-.2 0-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5h-.6c-.2 0-.5.1-.8.4-.3.3-1 1-1 2.5s1.1 2.9 1.2 3.1c.1.2 2.1 3.2 5.1 4.5.7.3 1.3.5 1.7.6.7.2 1.4.2 1.9.1.6-.1 1.8-.7 2-1.4.2-.7.2-1.3.2-1.4-.1-.2-.3-.3-.6-.4zM12 21.8c-1.8 0-3.5-.5-5-1.4l-.4-.2-3.7 1 1-3.6-.2-.4a9.8 9.8 0 1 1 8.3 4.6zm0-21.6A11.8 11.8 0 0 0 1.9 18L.2 23.8l6-1.6A11.8 11.8 0 1 0 12 .2z"/>',
];

$footerGroups = [
    'Quick Links' => [
        ['Home', 'home'], ['About Us', 'about'], ['Our Vision & Mission', 'vision'],
        ['Our Services', 'cards'], ['Contact Us', 'contact'],
    ],
    'Our Cards' => [
        ['Aapla Sarthi Health Card', 'health_card'], ['Aapla Sarthi Gold Card', 'gold_card'],
        ['Free Health Awareness Registration', 'free_reg'], ['Member Registration', 'cards'],
        ['Card Activation Information', 'help'], ['Card Renewal Information', 'help'],
    ],
    'Our Network' => [
        ['Find Authorised Service Providers', 'providers'], ['Search by Business Category', 'providers'],
        ['Search by Pincode', 'providers'], ['Become an Authorised Service Provider (ASP)', 'asp_apply'],
        ['Authorised Vendor Registration', 'vendor_reg'], ['Become a Distributor', 'dist_reg'],
        ['Request New Tie-up', 'tie_up'],
    ],
    'User Login & Dashboards' => [
        ['Member Login', 'login_member'], ['Authorised Vendor Login', 'login_vendor'],
        ['Distributor Login', 'login_distributor'], ['Authorised Service Provider Login', 'login_asp'],
    ],
    'Help & Customer Support' => [
        ['Frequently Asked Questions (FAQs)', 'help'], ['Help & Tutorials', 'help'],
        ['How to Register', 'help_member'], ['How to Download Digital Card', 'help_member'],
        ['How to Use Health Card', 'help_member'], ['How to Use Gold Card', 'help_member'],
        ['How to Find Service Providers', 'help_find'], ['How to Enter Discount Details', 'help_discount'],
        ['Raise a Support Request', 'support'], ['Contact Support', 'contact'],
    ],
    'Legal Information' => [
        ['Terms & Conditions', 'help'], ['Privacy Policy', 'help'],
        ['Refund & Cancellation Policy', 'help'], ['Disclaimer', 'help'],
        ['Data Protection & User Consent Policy', 'help'],
    ],
];
?>
</main>

<footer class="site-footer" id="contact">
    <div class="container">
        <div class="footer-brand">
            <img src="<?php echo as_e($basePath); ?>assets/images/logo.png" alt="Aapla Sarthi logo" class="footer-logo" width="88" height="88" loading="lazy">
            <div>
                <h2 class="footer-title">AAPLA SARTHI</h2>
                <p class="footer-tagline"><?php echo as_e(t('tagline_1')); ?></p>
                <p class="footer-tagline-2"><?php echo as_e(t('tagline_2')); ?></p>
            </div>
            <p class="footer-about">
                Aapla Sarthi is a platform designed to connect members with authorised vendors and service
                providers, helping people access healthcare and everyday business discounts through one
                convenient platform.
            </p>
        </div>

        <div class="footer-grid">
            <?php foreach ($footerGroups as $heading => $items): ?>
                <details class="footer-group" open>
                    <summary class="footer-heading"><?php echo as_e($heading); ?></summary>
                    <ul class="footer-links">
                        <?php foreach ($items as [$label, $key]): ?>
                            <li><a href="<?php echo as_e($link($key)); ?>"><?php echo as_e($label); ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endforeach; ?>
        </div>

        <div class="footer-contact-row">
            <?php
            $footerSettings = [];
            try {
                if (function_exists('is_database_configured') && is_database_configured() && function_exists('get_db_connection') && function_exists('website_settings_map')) {
                    $footerSettings = website_settings_map(get_db_connection());
                }
            } catch (Throwable $ignored) {
                $footerSettings = [];
            }
            $fSiteName = trim((string) ($footerSettings['site_name'] ?? 'AAPLA SARTHI')) ?: 'AAPLA SARTHI';
            $fPhone    = trim((string) ($footerSettings['contact_phone'] ?? '')) ?: '+91  86899 57655';
            $fEmail    = trim((string) ($footerSettings['contact_email'] ?? '')) ?: 'aaplasarthi@gmail.com';
            $fSupport  = trim((string) ($footerSettings['asp_support_email'] ?? '')) ?: 'support.aaplasarthi@gmail.com';
            // Office address (sir, 18 Dec). Admin → Settings → Office address can change it.
            $fAddress  = trim((string) ($footerSettings['contact_address'] ?? ''))
                ?: "Shop No. 2, Chhatrapati Shivaji Mandai,\nBelow Wadala Bridge,\nWadala East, Mumbai – 400037.";
            $fAbout    = trim((string) ($footerSettings['footer_text'] ?? ''));
            $fCopyright = trim((string) ($footerSettings['copyright_text'] ?? ''));
            ?>
            <div class="footer-contact">
                <h3 class="footer-heading-static">Contact Us</h3>
                <p><?php echo as_e(strtoupper($fSiteName)); ?></p>
                <!-- Office address, and the contact number right under it, no label (sir, 18 Dec).
                     Address: Admin → Settings → Office address. Number: Admin → Settings → Phone number. -->
                <p class="footer-address"><strong><?php echo as_e(t('office_address')); ?>:</strong><br><?php echo nl2br(as_e($fAddress)); ?></p>
                <p class="footer-office-phone"><a href="tel:<?php echo as_e(preg_replace('/[^\d+]/', '', $fPhone)); ?>"><?php echo as_e($fPhone); ?></a></p>
                <p>Email: <a href="mailto:<?php echo as_e($fEmail); ?>"><?php echo as_e($fEmail); ?></a></p>
                <p>Support: <a href="mailto:<?php echo as_e($fSupport); ?>"><?php echo as_e($fSupport); ?></a></p>
                <a href="<?php echo as_e($link('support')); ?>" class="btn btn-accent footer-support-btn"><?php echo as_e(t('support_footer_btn')); ?></a>
            </div>

            <div class="footer-social">
                <h3 class="footer-heading-static">Follow Us</h3>
                <ul class="social-list">
                    <?php foreach ($socialLinks as $s): ?>
                        <?php $hasUrl = $s['url'] !== ''; ?>
                        <li>
                            <a href="<?php echo as_e($hasUrl ? $s['url'] : '#'); ?>" class="social-btn"<?php echo $hasUrl ? ' target="_blank" rel="noopener noreferrer"' : ' data-pending="true"'; ?> aria-label="<?php echo as_e($s['name']); ?>">
                                <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><?php echo $socialIcons[$s['icon']] ?? $socialIcons['other']; ?></svg>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>

    <div class="footer-bottom">
        <div class="container">
            <p><?php echo $fCopyright !== '' ? as_e($fCopyright) : '&copy; ' . date('Y') . ' Aapla Sarthi. All Rights Reserved.'; ?></p>
            <!-- Ma'am / sir, 22 Dec: footer wording -->
            <p class="footer-credit">Developed by Vidyalankar Institute of Technology</p>
            <p class="footer-credit footer-humanity">We Work For Humanity ❤️</p>
            <?php if ($fAbout !== ''): ?><p><?php echo as_e($fAbout); ?></p><?php endif; ?>
            <p><?php echo as_e(t('tagline_1')); ?> | <?php echo as_e(t('tagline_2')); ?></p>
            <p class="footer-tagline-3"><?php echo as_e(t('tagline_3')); ?></p>
        </div>
    </div>
</footer>
<script src="<?php echo as_e(as_asset($basePath, 'assets/js/main.js')); ?>"></script>
</body>
</html>
