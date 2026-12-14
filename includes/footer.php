
<?php

// Initial footer content.
// Database integration pending Team G's approved schema.

$footerSections = [
    'Quick Links' => [
        'Home',
        'About Us',
        'Our Vision & Mission',
        'Our Services',
        'Contact Us'
    ],

    'Our Cards' => [
        'Aapla Sarthi Health Card',
        'Aapla Sarthi Gold Card',
        'Health Card Benefits',
        'Gold Card Benefits',
        'Member Registration',
        'Card Activation Information',
        'Card Renewal Information'
    ],

    'Our Network' => [
        'Find Authorised Service Providers',
        'Search by Business Category',
        'Search by Pincode',
        'Become an Authorised Service Provider (ASP)',
        'Authorised Vendor Registration',
        'Become a Distributor'
    ],

    'User Login & Dashboards' => [
        'Member Login',
        'Authorised Vendor Login',
        'Distributor Login',
        'Authorised Service Provider Login'
    ],

    'Help & Customer Support' => [
        'Frequently Asked Questions (FAQs)',
        'Help & Tutorials',
        'How to Register',
        'How to Download Digital Card',
        'How to Use Health Card',
        'How to Use Gold Card',
        'How to Find Service Providers',
        'How to Enter Discount Details',
        'Contact Support'
    ],

    'Legal Information' => [
        'Terms & Conditions',
        'Privacy Policy',
        'Refund & Cancellation Policy',
        'Disclaimer',
        'Data Protection & User Consent Policy'
    ]
];

// Social media icons
$socialMedia = [
    'YouTube'   => 'youtube.svg',
    'Instagram' => 'instagram.svg',
    'Facebook'  => 'facebook.svg',
    'LinkedIn'  => 'linkedin.svg',
    'X'         => 'x.svg',
    'WhatsApp'  => 'whatsapp.svg',
    'Telegram'  => 'telegram.svg'
];

?>

<footer class="site-footer">

    <!-- Brand Information -->

    <div class="footer-brand">

        <img
    src="/assets/images/aapla-sarthi-logo.webp"
    alt="Aapla Sarthi Logo"
    class="footer-logo"
    width="85"
    height="85"
    
    >
        <h2>AAPLA SARTHI</h2>

        <p class="footer-tagline">
            One Card, Multiple Benefits
        </p>

        <p>Har Kadam Aapke Saath</p>

        <p class="footer-intro">
            Aapla Sarthi is a platform designed to connect
            members with authorised vendors and service
            providers, helping people access healthcare
            and everyday business discounts through one
            convenient platform.
        </p>

    </div>


    <!-- Footer Navigation Sections -->

    <div class="footer-container">

        <?php foreach ($footerSections as $heading => $links): ?>

            <details class="footer-section" open>

                <summary>
                    <?= htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') ?>
                </summary>

                <ul>

                    <?php foreach ($links as $label): ?>

                        <li>
                            <span>
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </li>

                    <?php endforeach; ?>

                </ul>

            </details>

        <?php endforeach; ?>

    </div>


    <!-- Contact and Social Media Information -->

    <div class="footer-information">

        <!-- Contact Information -->

        <div class="footer-contact">

            <h3>Contact Us</h3>

            <p>AAPLA SARTHI</p>

            <p>
                Phone:
                <a href="tel:+917400491393">
                    +91 7400491393
                </a>
            </p>

            <p>
                Email:
                <a href="mailto:aaplasarthi@gmail.com">
                    aaplasarthi@gmail.com
                </a>
            </p>

            <p>
                Support:
                <a href="mailto:support.aaplasarthi@gmail.com">
                    support.aaplasarthi@gmail.com
                </a>
            </p>

            <!-- Official address pending confirmation -->

        </div>


        <!-- Social Media Icons -->

        <div class="footer-social">

            <h3>Follow Us</h3>

            <div class="footer-social-links">

                <?php foreach ($socialMedia as $name => $icon): ?>

                    <span class="footer-social-icon"
                          title="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">

                        <img
                            src="/assets/icons/<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                            width="22"
                            height="22"
                        >

                    </span>

                <?php endforeach; ?>

            </div>

        </div>

    </div>


    <!-- Copyright Section -->

    <div class="footer-bottom">

        <p>
            &copy; <?= date('Y') ?> Aapla Sarthi.
            All Rights Reserved.
        </p>

        <p>
            One Card, Multiple Benefits |
            Har Kadam Aapke Saath
        </p>

    </div>

</footer>
