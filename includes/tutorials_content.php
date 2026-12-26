<?php
/**
 * Written step-by-step tutorials for the Help & Tutorials page (modules/home/help.php).
 *
 * HOW TO ADD ONE (any team):
 *   Copy one block below and change it. Fields:
 *     'id'    => short unique name, lowercase with dashes (e.g. 'vendor-register')
 *     'cat'   => member | asp | vendor | distributor | discount | other | admin
 *     'title' => tutorial heading
 *     'intro' => one line: what this tutorial helps with (optional)
 *     'steps' => list of steps, in order, one short sentence each
 *     'tip'   => one helpful note (optional)
 *     'video' => YouTube link for the same tutorial (optional) – shows the video above the steps
 *   Keep the wording exactly as the buttons and labels appear on the website.
 *
 * Videos added in Admin → Website content → Videos show on the page by themselves; they do not go here.
 */

return [

    /* ───────────── Other website tutorials (Team A) ───────────── */

    [
        'id'    => 'change-language',
        'cat'   => 'other',
        'title' => 'Change the website language (English / मराठी / हिंदी)',
        'intro' => 'The whole website can be read in English, Marathi or Hindi.',
        'steps' => [
            'Look at the top right of any page, next to the Support button.',
            'Tap EN for English, मरा for Marathi or हिं for Hindi.',
            'The page reloads in the language you chose. The website remembers it while you browse.',
            'On a phone, first tap the ☰ menu button at the top right, then choose the language.',
        ],
    ],
    [
        'id'    => 'find-provider',
        'cat'   => 'other',
        'title' => 'Find an Authorised Service Provider near you',
        'intro' => 'See hospitals, clinics, medical stores and shops where your Aapla Sarthi card gives a discount.',
        'steps' => [
            'Open the menu and tap "Find Authorised Service Providers".',
            'Choose a Business Type: Healthcare or General Business.',
            'Choose a Category (for example Hospital or Medical Store) and a Subcategory if you want.',
            'Type your city or area in "Location / Area", or your Pincode.',
            'Tap Search. The list shows every matching service provider.',
            'Tap Clear to remove all filters and search again.',
        ],
        'tip'   => 'Look for the Aapla Sarthi Authorised Service Provider sticker at the shop or hospital before you ask for the discount.',
    ],
    [
        'id'    => 'support-request',
        'cat'   => 'other',
        'title' => 'Ask for help (raise a support request)',
        'intro' => 'Use this if you have a problem with your card, a discount or the website.',
        'steps' => [
            'Tap the Support button at the top of the page (or "Raise a Support Request" at the bottom of any page).',
            'Enter your ID Card Number. It is printed on your Aapla Sarthi card.',
            'Choose the Type of Support from the list.',
            'Write your problem in a few lines.',
            'Tap "Send Support Request".',
            'Note down the Request number shown on the screen. Our support team will contact you.',
        ],
    ],

    /* ───────────── Admin tutorials (Team A – homepage and footer content) ───────────── */

    [
        'id'    => 'admin-slider-photos',
        'cat'   => 'admin',
        'title' => 'Add or remove slider photos (Offers slider)',
        'intro' => 'The Offers slider on the Home, About Us and Our Vision pages shows photos added from Admin → Advertisements.',
        'steps' => [
            'Log in to the Admin panel.',
            'In the left menu, under "Website content", open Advertisements.',
            'To add a photo: choose the Advertisement image, and type a Title (a Description is optional).',
            'In "Link (opens when the ad is clicked)", paste the page people should open when they tap the photo (optional).',
            'Tick where it should be shown: "Home Page" for the homepage, "About Us Page" for the About Us and Our Vision pages. You can tick more than one.',
            'Set the Start date and End date if the offer is only for some days. Leave them empty to show it always.',
            'Display order decides the position: 1 shows first. Slide interval is how many seconds each photo stays.',
            'Tap "Save and preview", check the preview, then tap "Activate (publish)". The photo now appears in the slider.',
            'To remove a photo: find it in the list and tap Deactivate (hides it, can be shown again later) or Delete (removes it for good).',
        ],
        'tip'   => 'Use a wide photo (landscape, about 1600 × 600 pixels) so it is not cut off on phones and laptops.',
    ],
    [
        'id'    => 'admin-home-banners',
        'cat'   => 'admin',
        'title' => 'Change the big photos at the top of the homepage',
        'intro' => 'The large sliding photos at the very top of the homepage come from Admin → Home Banners.',
        'steps' => [
            'Log in to the Admin panel.',
            'In the left menu, under "Website content", open Home Banners.',
            'Choose the Banner image and type a Title. Description is optional.',
            'If the banner should have a button, fill in Button text (for example "Get Your Card") and Button link.',
            'Set Start date, End date and Display order if needed.',
            'Tap "Add banner". To change one later, open it, edit and tap "Save changes".',
            'To hide a banner, tap Deactivate in the list. Delete removes it for good.',
        ],
        'tip'   => 'If no banner is active, the homepage shows its built-in photos, so the page is never empty.',
    ],
    [
        'id'    => 'admin-homepage-video',
        'cat'   => 'admin',
        'title' => 'Change the "Watch Our Video" on the homepage',
        'intro' => 'The homepage shows one YouTube video. You choose it from Admin → Videos.',
        'steps' => [
            'Upload the video on the Aapla Sarthi YouTube channel and copy its link.',
            'Log in to the Admin panel. Under "Website content", open Videos.',
            'Type a Title and paste the YouTube link in "Video link".',
            'In Category, type exactly: Homepage',
            'Tap "Add video". The homepage now shows this video.',
            'To change it later, Deactivate the old Homepage video, or give the new one a smaller order number.',
        ],
        'tip'   => 'If no Homepage video is active, the homepage uses the YouTube link from Admin → Social Media.',
    ],
    [
        'id'    => 'admin-tutorial-video',
        'cat'   => 'admin',
        'title' => 'Add a tutorial video to this Help & Tutorials page',
        'intro' => 'Every tutorial video added in Admin → Videos appears on this page in the right tab by itself.',
        'steps' => [
            'Upload the tutorial video on YouTube and copy its link.',
            'Log in to the Admin panel. Under "Website content", open Videos.',
            'Type a Title, a short Description and paste the link in "Video link".',
            'Choose the Category: Member, Authorised Service Provider, Vendor, Distributor, Discount & Service Entry or Other Website Tutorials. For admin videos type: Admin Tutorials',
            'Tap "Add video". It shows on this page straight away, and in the matching login dashboard.',
            'When a process changes, open the old video, paste the new link and tap "Save changes", or Deactivate the old one.',
        ],
    ],
    [
        'id'    => 'admin-footer-contact',
        'cat'   => 'admin',
        'title' => 'Change the phone number, address and social media links',
        'intro' => 'The contact details and social media icons at the bottom of every page are managed from Admin.',
        'steps' => [
            'Log in to the Admin panel.',
            'Phone and address: under "Website content", open Website Settings.',
            'Change "Phone number" and "Office address", then tap "Save settings".',
            'Social media: under "Website content", open Social Media.',
            'Choose the Platform (YouTube, Instagram, Facebook, WhatsApp…), paste the Link, and choose Footer in "Shown in".',
            'Tap "Add link". To change one, open it, edit the link and tap "Save changes".',
        ],
        'tip'   => 'Changes show on the website right away. Refresh the page (Ctrl + Shift + R on a laptop) if you still see the old details.',
    ],
];
