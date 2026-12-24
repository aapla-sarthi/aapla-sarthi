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

    /* ───────────── Member tutorials (v01, v02, v03, v13) ───────────── */

    [
        'id'    => 'free-health-awareness',
        'cat'   => 'member',
        'title' => 'Free Health Awareness Registration',
        'intro' => 'Register for free public health awareness and receive your digital Survey Code & PDF card (not a discount or insurance card).',
        'steps' => [
            'Open the homepage and tap "Free Health Awareness Registration".',
            'Choose "Self" if registering for yourself, or "Someone Else" if helping another person.',
            'Enter Full Name, Email Address (for PDF card), Short Address, District, Date of Birth (age calculates automatically), and 10-digit Mobile Number.',
            'Choose Employment Status and tick any applicable Health Survey Categories.',
            'Under Document Availability (all 7 documents), select YES or NO for each item — no file upload is required.',
            'Review the disclaimer and tap "Submit Free Health Awareness Registration".',
            'Note down your Survey Code (AW-YYYYMMDD-XXXX) and download or open your generated Awareness Card PDF.',
        ],
        'images' => [
            ['src' => 'assets/images/tutorials/free-health-awareness/step-01-open.webp', 'alt' => 'Free Health Awareness registration page', 'caption' => 'Step 1: Free Health Awareness Registration form'],
            ['src' => 'assets/images/tutorials/free-health-awareness/step-02-form.webp', 'alt' => 'Applicant and address details fields', 'caption' => 'Step 2: Fill in applicant and address details'],
        ],
    ],
    [
        'id'    => 'paid-card-registration',
        'cat'   => 'member',
        'title' => 'Register for Aapla Suvidha Health Card or Gold Card',
        'intro' => 'Choose a Health Card tier (₹50–₹200) or Gold Card (₹299) and complete registration with 365-day validity.',
        'steps' => [
            'Open "Our Cards" in the top menu and compare available plans.',
            'Tap "Register Now" on your chosen Health Card or Gold Card plan.',
            'Enter Full Name, Date of Birth, Gender, 10-digit Mobile Number, Email, Address, Pincode, and District.',
            'Upload a clear passport-size photograph and create your Member Portal password.',
            'Select your payment method (Online Payment via Razorpay or Cash Payment To Vendor when using a vendor referral link).',
            'Tick "Terms & Conditions" and tap the Register button.',
            'After verified payment, your card enters the 30-day pending activation window and then remains valid for 365 days.',
        ],
        'tip'   => 'Resorts & Beauty Parlours are currently covered under Aapla Suvidha Gold Card (₹299) until standalone plans are launched.',
        'images' => [
            ['src' => 'assets/images/tutorials/paid-card-registration/step-01-plans.webp', 'alt' => 'Membership plan selection screen', 'caption' => 'Step 1: Choose Health Card or Gold Card plan'],
            ['src' => 'assets/images/tutorials/paid-card-registration/step-02-register.webp', 'alt' => 'Member registration details form', 'caption' => 'Step 2: Complete registration and payment details'],
            ['src' => 'assets/images/tutorials/gold-card-registration/step-01-gold-plan.webp', 'alt' => 'Gold Card plan benefits', 'caption' => 'Gold Card (₹299) includes Resorts & Beauty Parlours'],
        ],
    ],
    [
        'id'    => 'member-login-dashboard',
        'cat'   => 'member',
        'title' => 'Member Login, Card Status & Download',
        'intro' => 'Check your card status, activation window, payment receipt, and digital PDF card anytime.',
        'steps' => [
            'Tap Login → Member Login in the top menu.',
            'Enter your registered Mobile Number or Email and your password.',
            'Tap Login to open your Member Dashboard.',
            'View your active or pending activation status, expiry date, and download your digital card PDF.',
        ],
    ],
    [
        'id'    => 'home-diagnosis-discount-card',
        'cat'   => 'member',
        'title' => '10% Discount Card In Home Diagnosis (₹0 Fee)',
        'intro' => 'Apply for the free ₹0 Home Diagnosis discount card (30-day waiting period, 6 months validity — no online payment required).',
        'steps' => [
            'Open "Our Cards" in the top menu and find "10% Discount Card In Home Diagnosis".',
            'Tap "Apply: 10% Discount Card In Home Diagnosis (₹0)".',
            'Enter Full Name, Date of Birth, Gender, 10-digit Mobile Number, and Email Address.',
            'Enter Full Address, Pincode, District, and upload a clear ID-size photograph.',
            'Create your Member Portal password (no payment section is shown since the card fee is ₹0).',
            'Accept Terms & Conditions and tap "Register 10% Discount Card In Home Diagnosis (₹0)".',
        ],
        'tip'   => 'Diagnostic test charges apply after the 10% discount at authorised partner labs & centres displaying the Aapla Sarthi sticker.',
        'images' => [
            ['src' => 'assets/images/tutorials/home-diagnosis-discount-card/step-01-card.webp', 'alt' => 'Our Cards page showing Home Diagnosis card', 'caption' => 'Step 1: Open Our Cards to view available plans'],
            ['src' => 'assets/images/tutorials/home-diagnosis-discount-card/step-02-form.webp', 'alt' => '10% Discount Card In Home Diagnosis registration form', 'caption' => 'Step 2: Complete the ₹0 registration form'],
        ],
    ],

    /* ───────────── Authorised Service Provider tutorials (v05, v08) ───────────── */

    [
        'id'    => 'asp-registration',
        'cat'   => 'asp',
        'title' => 'Authorised Service Provider (ASP) Registration',
        'intro' => 'Apply as a clinic, hospital, diagnostic lab, pharmacy, or local business to appear in the verified directory.',
        'steps' => [
            'Open "Join Aapla Sarthi Network" → "Become an Authorised Service Provider (ASP)".',
            'Enter your Clinic/Business Name, Category, Contact Person, Mobile, Email, Address, and Pincode.',
            'Specify the discount offered to Aapla Sarthi cardholders and upload required verification documents.',
            'Submit the application. Once approved by Admin, your profile appears live under "Find Authorised Service Providers".',
        ],
        'images' => [
            ['src' => 'assets/images/tutorials/asp-registration/step-01-portal.webp', 'alt' => 'ASP registration form', 'caption' => 'Step 1: Open the ASP Business Application Form'],
            ['src' => 'assets/images/tutorials/asp-registration/step-02-apply.webp', 'alt' => 'ASP contact and business details', 'caption' => 'Step 2: Enter business details and submit'],
        ],
    ],

    /* ───────────── Vendor tutorials (v04, v07) ───────────── */

    [
        'id'    => 'vendor-registration',
        'cat'   => 'vendor',
        'title' => 'Authorised Vendor Registration',
        'intro' => 'Apply to become an Aapla Sarthi Authorised Vendor and earn referral commissions.',
        'steps' => [
            'Open "Join Aapla Sarthi Network" → "Become an Authorised Vendor".',
            'Enter Business Name, Owner Name, Mobile Number, Email, Address, Pincode, and Business Category.',
            'Enter KYC & Bank/UPI payout details and upload required documents.',
            'Submit your application. After Admin approval, use your activation link to set your password and log in.',
        ],
    ],
    [
        'id'    => 'vendor-referral-commission',
        'cat'   => 'vendor',
        'title' => 'Use Your Vendor Referral Link & Confirm Cash Collected',
        'intro' => 'Share your built-in customer referral link and earn 20% commission on new paid registrations.',
        'steps' => [
            'Log in to your Vendor Dashboard.',
            'Find "Customer Referral Link" and tap "Copy Link" — your vendor code is already embedded.',
            'Share the link via WhatsApp or SMS. When a customer opens it and registers, your vendor code fills in automatically.',
            'If the customer chooses "Cash Payment To Vendor", collect the fee in person first.',
            'Open "Register Customer", locate the pending customer row, and tap "Confirm Cash Collected".',
            'Your 20% commission (e.g. ₹10.00 on a ₹50 Basic Health Card) appears on your Vendor Dashboard. Renewals do not earn commission.',
        ],
    ],

    /* ───────────── Distributor tutorials (v11) ───────────── */

    [
        'id'    => 'distributor-registration',
        'cat'   => 'distributor',
        'title' => 'Distributor Registration & Approval',
        'intro' => 'Join Aapla Sarthi as a Distributor to onboard vendors and track commissions.',
        'steps' => [
            'Open "Join Aapla Sarthi Network" → "Become a Distributor".',
            'Fill in your Full Name, Contact Number, Email, Pincode, and Address.',
            'Enter Aadhaar KYC details, upload your Aadhaar copy, and add Bank/UPI payout details.',
            'Accept the terms and tap "Submit Distributor".',
            'Once Admin approves your application in "Distributor Approvals" and issues your ID, activate your account from the email link and log in.',
        ],
    ],

    /* ───────────── Additional Admin tutorials (v06, v08, v10, v12) ───────────── */

    [
        'id'    => 'admin-new-card-plan',
        'cat'   => 'admin',
        'title' => 'Create a New Card Plan (e.g., Resort & Beauty Card)',
        'intro' => 'Add new membership plans in Admin → Card Plans and publish them live to the Cards & Registration pages.',
        'steps' => [
            'Log in to the Admin panel.',
            'Open "Categories" first if the needed partner category does not exist, enter its name, select its group, and tap "Add".',
            'Open "Card Plans" → "Add a Card Plan".',
            'Enter Price, Renewal Price, Activation Days, Validity Months, and choose the Card Series (e.g., H or G).',
            'Tick all partner categories covered by this plan, enter the Plan Name and Benefits (English, plus optional Marathi/Hindi), and Save.',
            'The new plan now appears live on "Our Cards" and the Member Registration page. You can edit or close it anytime.',
        ],
        'tip'   => 'Closed plans are hidden from new registrations immediately while existing cardholders keep full access.',
    ],
    [
        'id'    => 'admin-approvals-overview',
        'cat'   => 'admin',
        'title' => 'Approve Vendors, ASPs & Distributors',
        'intro' => 'Review pending partner applications and issue official partner IDs safely from Admin.',
        'steps' => [
            'Log in to the Admin panel.',
            'Open "Vendor Approvals", "Partners (Tie-ups)", or "Distributor Approvals" from the left menu.',
            'Inspect KYC documents, contact details, and (for ASPs) required discount % and tie-up end date.',
            'Approve the application to issue the partner ID and send the secure password-setup link.',
        ],
    ],
];
