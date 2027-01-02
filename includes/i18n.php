<?php
/**
 * Language support (Team A) – English / Marathi / Hindi
 *
 * Usage in any page (header.php already loads this file):
 *     echo e(t('nav_home'));
 *
 * Language is chosen with ?lang=en|mr|hi and remembered in a cookie.
 * Missing keys fall back to English, then to the key itself.
 * Later this can be moved to Team G's `translations` table.
 */

if (!function_exists('as_e')) {
    /** HTML-escape helper used by Team A files (named as_e so it never clashes with other teams' e()). */
    function as_e($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('as_base_path')) {
    /**
     * Relative path from the page being viewed to the project root, e.g. '../../'
     * for modules/vendors/register.php or '../../../' for modules/distributors/admin/x.php.
     * Works from any folder depth, on XAMPP and on cPanel.
     */
    function as_base_path(): string
    {
        $root   = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
        $script = str_replace('\\', '/', realpath(dirname($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '');
        if ($script === '' || stripos($script, $root) !== 0) {
            return '../../';
        }
        $rest = trim(substr($script, strlen($root)), '/');
        return $rest === '' ? '' : str_repeat('../', substr_count($rest, '/') + 1);
    }
}

if (!function_exists('as_lang')) {

    function as_supported_langs(): array
    {
        return ['en' => 'EN', 'mr' => 'मरा', 'hi' => 'हिं'];
    }

    function as_lang(): string
    {
        static $lang = null;
        if ($lang !== null) {
            return $lang;
        }
        $supported = as_supported_langs();
        $requested = isset($_GET['lang']) ? strtolower((string) $_GET['lang']) : '';

        if ($requested !== '' && isset($supported[$requested])) {
            $lang = $requested;
            if (!headers_sent()) {
                setcookie('as_lang', $lang, [
                    'expires'  => time() + 60 * 60 * 24 * 365,
                    'path'     => '/',
                    'samesite' => 'Lax',
                ]);
            }
        } elseif (isset($_COOKIE['as_lang']) && isset($supported[$_COOKIE['as_lang']])) {
            $lang = $_COOKIE['as_lang'];
        } else {
            $lang = 'en';
        }
        return $lang;
    }

    /** URL of the current page with ?lang= swapped (keeps other query params). */
    function as_lang_url(string $lang): string
    {
        $params = $_GET;
        $params['lang'] = $lang;
        $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
        return $path . '?' . http_build_query($params);
    }

    function as_translations(): array
    {
        return [
            'en' => [
                'brand'            => 'Aapla Sarthi',
                'brand_marathi'    => 'आपला सारथी',
                'tagline_1'        => 'One Card, Multiple Benefits',
                'tagline_2'        => 'Har Kadam Aapke Saath',
                'tagline_3'        => 'One Membership – Unlimited Discount Opportunities!',
                'tieup_ask'        => 'Can’t find a business near you?',
                'tieup_link'       => 'Request New Tie-up',
                'skip'             => 'Skip to main content',
                'nav_home'         => 'Home',
                'nav_about'        => 'About Us',
                'nav_cards'        => 'Our Cards',
                'nav_providers'    => 'Find Authorised Service Providers',
                'nav_partner'      => 'Join Aapla Sarthi Network',
                'nav_help'         => 'Help & Tutorials',
                'nav_contact'      => 'Contact',
                'login'            => 'Login',
                'logout'           => 'Logout',
                'register'         => 'Register',
                'menu'             => 'Menu',
                'language'         => 'Language',

                'hero_badge'       => 'Healthcare + Everyday Savings',
                'hero_title'       => 'One Card, Multiple Benefits',
                'hero_text'        => 'Get discounts at doctor clinics, medical stores, diagnostic centres, hospitals and local businesses near you with the Aapla Suvidha Health Card and Gold Card.',
                'hero_cta_1'       => 'Get Your Card',
                'hero_cta_2'       => 'Find Authorised Service Providers Near You',
                'free_reg'         => 'Free Health Awareness Registration',

                'slide_1'          => 'Care for every member of your family',
                'slide_2'          => 'Discounts at Authorised Service Provider hospitals',
                'slide_3'          => 'Savings at medical stores',
                'slide_4'          => 'Diagnostic & lab tests at lower cost',
                'slide_5'          => 'Health camps in your community',
                'slide_6'          => 'Healthcare that is close to you',

                'cards_title'      => 'Choose Your Card',
                'cards_sub'        => 'Valid for 365 days. Use eligible discounts multiple times.',
                'health_card'      => 'Aapla Suvidha Health Card',
                'health_save'      => '₹2,000 – ₹20,000',
                'health_save_label' => 'Sambhavit Bachat = Potential Savings',
                'gold_card'        => 'Aapla Suvidha Gold Card',
                'gold_save'        => '₹4,000 – ₹40,000',
                'gold_save_label' => 'Sambhavit Bachat = Potential Savings',
                'discount_terms' => 'Discounts will be provided as and when tie-ups are established, in accordance with the Terms & Conditions mutually agreed upon by the Service Provider and Aapla Sarthi.',
                'register_now'     => 'Register Now',
                'cat_clinic'       => 'Doctor Clinics',
                'cat_medical'      => 'Medical Stores',
                'cat_diagnostic'   => 'Diagnostic Centres',
                'cat_hospital'     => 'Hospitals',
                'cat_vegetable'    => 'Vegetable Shops',
                'cat_kirana'       => 'Kirana Stores',
                'cat_beauty'       => 'Beauty Parlours',
                'cat_salon'        => 'Salons',
                'cat_mechanic'     => '2/3/4 Wheeler Mechanic',
                'cat_washing'      => 'Vehicle Washing',
                'cat_resort'       => 'Resorts',
                'cat_more'         => 'And many more',
                'gold_includes'    => 'Includes all Health Card benefits, plus:',
                'card_note'        => 'Discounts are given only where the Aapla Sarthi Authorised Service Provider sticker is displayed, as per the Authorised Service Provider\'s terms. Only the card holder can use the card. This is not an insurance card.',

                'about_title'      => 'About Aapla Sarthi',
                'about_text'       => 'Aapla Sarthi is a social welfare and community support initiative that makes healthcare and essential services more affordable – connecting members with hospitals, doctors, medical stores, diagnostic centres and local businesses for exclusive discounts.',
                'vision_title'     => 'Our Vision',
                'vision_text'      => 'To build Maharashtra\'s most trusted community support network for affordable healthcare, essential services and everyday savings.',
                'mission_title'    => 'Our Mission',
                'mission_text'     => 'Make healthcare affordable, help families save on daily needs and support local businesses through a transparent, trusted network.',

                'search_title'     => 'Find Authorised Service Providers',
                'search_sub'       => 'Check which Authorised Service Providers are available in your area before you choose a card.',
                'search_pin'       => 'Enter your Pincode',
                'search_cat'       => 'All categories',
                'search_btn'       => 'Search',

                'ads_title'        => 'Offers & Announcements',

                'partner_title'    => 'Grow With Aapla Sarthi',
                'partner_asp'      => 'Become an Authorised Service Provider',
                'partner_asp_t'    => 'Offer discounts to members and get more customers.',
                'partner_vendor'   => 'Become an Authorised Vendor',
                'partner_vendor_t' => 'Register members and earn commission.',
                'partner_dist'     => 'Become a Distributor',
                'partner_dist_t'   => 'Build a vendor network in your region.',
                'apply_now'        => 'Apply Now',

                'help_title'       => 'Help & Tutorials',
                'help_sub'         => 'Step-by-step videos for members, vendors and service providers.',
                'help_btn'         => 'Watch Tutorials',
                'help_page_sub'    => 'Simple videos and step-by-step guides for members, service providers, vendors and everyone.',
                'help_all'         => 'All',
                'help_search_ph'   => 'Search tutorials, e.g. Gold Card, vendor, discount',
                'help_steps'       => 'Step-by-step guide',
                'help_watch'       => 'Watch Video',
                'help_open_yt'     => 'Open on YouTube',
                'help_play'        => 'Play video',
                'help_empty'       => 'Tutorials for this section are being prepared. Please check again soon.',
                'help_no_match'    => 'No tutorial matches your search. Try another word.',
                'help_still'       => 'Still need help? Our support team will guide you.',
                'help_dash_title'  => 'Help & Tutorials',
                'help_see_all'     => 'See all tutorials',
                'help_btn_all'     => 'See All Tutorials',
                'help_tile_member'   => 'Free registration, Health Card, Gold Card',
                'help_tile_asp'      => 'ASP registration and service entry',
                'help_tile_vendor'   => 'Vendor registration and member sign-up',
                'help_tile_discount' => 'Entering bill and discount details',
                'help_tile_other'    => 'Language, finding providers, support',
                'help_count_word'    => 'tutorials',
                'help_count_one'     => 'tutorial',
                'help_soon'          => 'Coming soon',
                'tutcat_member'      => 'Members',
                'tutcat_asp'         => 'Service Providers',
                'tutcat_vendor'      => 'Vendors',
                'tutcat_distributor' => 'Distributors',
                'tutcat_discount'    => 'Discount & Service Entry',
                'tutcat_other'       => 'Using the Website',
                'tutcat_admin'       => 'Admin',

                // About Us / Our Vision pages
                'nav_vision'       => 'Our Vision',
                'login_member'     => 'Member',
                'login_vendor'     => 'Authorised Vendor',
                'login_distributor' => 'Distributor',
                'login_asp'        => 'Service Provider',
                'login_admin'      => 'Admin',
                'login_soon'       => 'coming soon',
                'login_apply'      => 'Apply',
                'my_dashboard'     => 'My Dashboard',
                'dashboard_short'  => 'Dashboard',
                'admin_dashboard'  => 'Admin Dashboard',
                'notifications'    => 'Notifications',
                // YouTube section + office address (Team A, 18 Dec)
                'yt_title' => 'Watch Our Video',
                'yt_sub' => 'See how Aapla Sarthi helps families save on healthcare and everyday needs.',
                'yt_watch' => 'Watch on YouTube',
                'yt_soon' => 'Video coming soon',
                'office_address' => 'Office Address',
                // Support (Team A, 18 Dec)
                'support' => 'Support',
                'support_pick' => 'Choose type of support',
                'support_footer_btn' => 'Raise a Support Request',
                'support_title' => 'Need Help? Contact Support',
                'support_lead' => 'Enter your ID Card Number and choose the type of support you need. Our team will get back to you.',
                'support_done' => 'Your support request has been sent.',
                'support_ref' => 'Request number',
                'support_done_note' => 'Please keep this number. Our support team will contact you soon.',
                'support_card_label' => 'ID Card Number',
                'support_card_placeholder' => 'Enter your ID Card Number',
                'support_card_hint' => 'Printed on your Aapla Sarthi card.',
                'support_cat_label' => 'Type of Support',
                'support_submit' => 'Send Support Request',
                'support_offline' => 'The support form is not available right now. Please email us and we will help you.',
                'support_how_title' => 'How it works',
                'support_how_1' => 'Enter the ID Card Number from your card.',
                'support_how_2' => 'Choose the type of support you need.',
                'support_how_3' => 'Press Send. Our support team will contact you.',
                'support_email_line' => 'You can also email us at',
                'supcat_home_diagnosis' => 'Home Diagnosis',
                'supcat_medical_store' => 'Medical Store',
                'supcat_hospital' => 'Hospital',
                'supcat_doctor_clinic' => 'Doctor / Clinic',
                'supcat_diagnostic_centre' => 'Diagnostic Centre',
                'supcat_resort' => 'Resort',
                'supcat_beauty_parlour' => 'Beauty Parlour',
                'supcat_other_support_categories' => 'Other Support',
                'read_more'        => 'Learn more',
                'read_more_about'  => 'Read more about us',
                'read_more_vision' => 'Our vision & mission',
                'about_sub'        => 'Your Trusted Partner for Better Living',
                'about_intro_1'    => 'Aapla Sarthi is a social welfare and community support initiative committed to making essential services more affordable and accessible to everyone.',
                'about_intro_2'    => 'We connect people with healthcare providers, local businesses and service providers, so that members can access quality services and exclusive discounts at affordable prices.',
                'about_intro_3'    => 'We believe healthcare and essential services should not become a financial burden on families. Through our growing network of hospitals, doctors, clinics, diagnostic centres, medical stores and local businesses, we bring real savings and convenience to our members.',
                'wwd_title'        => 'What We Do',
                'wwd_1_t'          => 'Healthcare Network',
                'wwd_1'            => 'Hospitals, doctors, clinics, diagnostic centres, pathology labs and medical stores offering special discounts to our members.',
                'wwd_2_t'          => 'Aapla Suvidha Health Card',
                'wwd_2'            => 'Special discounts at participating hospitals, doctor clinics, medical stores, diagnostic centres and other healthcare facilities.',
                'wwd_3_t'          => 'Aapla Suvidha Gold Card',
                'wwd_3'            => 'Savings beyond healthcare – at grocery and vegetable shops, beauty parlours, salons, vehicle service and washing centres and many more local businesses.',
                'wwd_4_t'          => 'Local Business Network',
                'wwd_4'            => 'Connecting customers with local shops and service providers – supporting local businesses while helping families save on everyday purchases.',
                'wwd_5_t'          => 'Social Welfare',
                'wwd_5'            => 'Health awareness programmes, medical camps, registration drives and other community initiatives.',
                'field_title'      => 'On the Ground',
                'field_sub'        => 'Our team at registration camps in different communities.',
                'videos_title'     => 'Videos from our camps',
                'commit_title'     => 'Our Commitment',
                'commit_text'      => 'At Aapla Sarthi, we believe social welfare and community development go hand in hand. We keep building meaningful partnerships between service providers and the people who need their services.',
                'closing_line'     => 'Aapla Sarthi – Aapke Saath, Aapki Suvidha Ke Liye.',
                'humanity_line'    => 'We Work For Humanity ❤️',
                'get_card'         => 'Get Your Card',
                'vm_page_title'    => 'Our Vision & Mission',
                'vision_lead'      => 'To build Maharashtra\'s most trusted community support network, connecting people with affordable healthcare, essential services and everyday savings.',
                'vision_p2'        => 'We envision a society where every family can access quality healthcare at affordable prices, save money on daily needs and benefit from a strong network of hospitals, doctors, diagnostic centres and local businesses.',
                'vision_p3'        => 'Our long-term vision is to expand across every district of Maharashtra and eventually across India, creating a reliable bridge between service providers and the communities they serve.',
                'mission_1'        => 'Make healthcare services more affordable.',
                'mission_2'        => 'Help families save money on everyday essentials.',
                'mission_3'        => 'Support local shops and small businesses.',
                'mission_4'        => 'Connect customers with trusted service providers.',
                'mission_5'        => 'Promote social welfare and community development.',
                'mission_6'        => 'Create a transparent and reliable service network.',
                'dream_label'      => 'Our Dream',
                'dream_text'       => 'Better Healthcare, More Savings, Stronger Communities.',
                'back_about'       => 'About Aapla Sarthi',
            ],

            'mr' => [
                'brand'            => 'आपला सारथी',
                'brand_marathi'    => 'आपला सारथी',
                'tagline_1'        => 'एक कार्ड, अनेक फायदे',
                'tagline_2'        => 'हर कदम आपके साथ',
                'tagline_3'        => 'एक सदस्यत्व – अमर्याद सवलतीच्या संधी!',
                'tieup_ask'        => 'तुमच्या जवळचा व्यवसाय सापडत नाही?',
                'tieup_link'       => 'नवीन टाय-अपसाठी विनंती करा',
                'skip'             => 'मुख्य मजकुराकडे जा',
                'nav_home'         => 'मुख्यपृष्ठ',
                'nav_about'        => 'आमच्याबद्दल',
                'nav_cards'        => 'आमची कार्डे',
                'nav_providers'    => 'अधिकृत सेवा प्रदाते शोधा',
                'nav_partner'      => 'आपला सारथी नेटवर्कमध्ये सामील व्हा',
                'nav_help'         => 'मदत आणि ट्यूटोरियल',
                'nav_contact'      => 'संपर्क',
                'login'            => 'लॉगिन',
                'logout'           => 'लॉगआउट',
                'register'         => 'नोंदणी',
                'menu'             => 'मेनू',
                'language'         => 'भाषा',

                'hero_badge'       => 'आरोग्य सेवा + दैनंदिन बचत',
                'hero_title'       => 'एक कार्ड, अनेक फायदे',
                'hero_text'        => 'आपला सुविधा हेल्थ कार्ड आणि गोल्ड कार्डसह तुमच्या जवळील डॉक्टर क्लिनिक, मेडिकल स्टोअर, डायग्नोस्टिक सेंटर, हॉस्पिटल आणि स्थानिक व्यवसायांमध्ये सवलत मिळवा.',
                'hero_cta_1'       => 'तुमचे कार्ड मिळवा',
                'hero_cta_2'       => 'जवळचे अधिकृत सेवा प्रदाते शोधा',
                'free_reg'         => 'मोफत आरोग्य जागरूकता नोंदणी',

                'slide_1'          => 'कुटुंबातील प्रत्येक सदस्याची काळजी',
                'slide_2'          => 'अधिकृत सेवा प्रदाता हॉस्पिटलमध्ये सवलत',
                'slide_3'          => 'मेडिकल स्टोअरमध्ये बचत',
                'slide_4'          => 'कमी खर्चात डायग्नोस्टिक व लॅब चाचण्या',
                'slide_5'          => 'तुमच्या परिसरात आरोग्य शिबिरे',
                'slide_6'          => 'तुमच्या जवळची आरोग्य सेवा',

                'cards_title'      => 'तुमचे कार्ड निवडा',
                'cards_sub'        => '३६५ दिवस वैध. पात्र सवलती अनेक वेळा वापरा.',
                'health_card'      => 'आपला सुविधा हेल्थ कार्ड',
                'health_save'      => '₹२,००० – ₹२०,०००',
                'health_save_label' => 'Sambhavit Bachat = Potential Savings',
                'gold_card'        => 'आपला सुविधा गोल्ड कार्ड',
                'gold_save'        => '₹४,००० – ₹४०,०००',
                'gold_save_label' => 'Sambhavit Bachat = Potential Savings',
                'discount_terms' => 'सेवा प्रदाता आणि आपला सारथी यांनी परस्पर मान्य केलेल्या नियम व अटींनुसार, टाय-अप होईल त्याप्रमाणे सवलती दिल्या जातील.',
                'register_now'     => 'आता नोंदणी करा',
                'cat_clinic'       => 'डॉक्टर क्लिनिक',
                'cat_medical'      => 'मेडिकल स्टोअर',
                'cat_diagnostic'   => 'डायग्नोस्टिक सेंटर',
                'cat_hospital'     => 'हॉस्पिटल',
                'cat_vegetable'    => 'भाजीपाला दुकान',
                'cat_kirana'       => 'किराणा दुकान',
                'cat_beauty'       => 'ब्युटी पार्लर',
                'cat_salon'        => 'सलून',
                'cat_mechanic'     => '२/३/४ चाकी मेकॅनिक',
                'cat_washing'      => 'वाहन धुलाई',
                'cat_resort'       => 'रिसॉर्ट',
                'cat_more'         => 'आणि बरेच काही',
                'gold_includes'    => 'हेल्थ कार्डचे सर्व फायदे, आणि:',
                'card_note'        => 'जिथे आपला सारथी अधिकृत सेवा प्रदाता स्टिकर लावलेला असेल तिथेच अधिकृत सेवा प्रदात्याच्या अटींनुसार सवलत मिळेल. कार्ड फक्त कार्डधारकच वापरू शकतो. हे विमा कार्ड नाही.',

                'about_title'      => 'आपला सारथीबद्दल',
                'about_text'       => 'आपला सारथी हा समाजकल्याण आणि सामुदायिक सहाय्य उपक्रम आहे, जो आरोग्य सेवा आणि अत्यावश्यक सेवा अधिक परवडणाऱ्या करतो – सदस्यांना हॉस्पिटल, डॉक्टर, मेडिकल स्टोअर, डायग्नोस्टिक सेंटर आणि स्थानिक व्यवसायांशी जोडून विशेष सवलती देतो.',
                'vision_title'     => 'आमची दृष्टी',
                'vision_text'      => 'परवडणारी आरोग्य सेवा, अत्यावश्यक सेवा आणि दैनंदिन बचतीसाठी महाराष्ट्रातील सर्वात विश्वासार्ह सामुदायिक सहाय्य नेटवर्क उभारणे.',
                'mission_title'    => 'आमचे ध्येय',
                'mission_text'     => 'आरोग्य सेवा परवडणारी करणे, कुटुंबांना दैनंदिन गरजांवर बचत करण्यास मदत करणे आणि पारदर्शक, विश्वासू नेटवर्कद्वारे स्थानिक व्यवसायांना आधार देणे.',

                'search_title'     => 'अधिकृत सेवा प्रदाता शोधा',
                'search_sub'       => 'कार्ड निवडण्यापूर्वी तुमच्या भागातील अधिकृत सेवा प्रदाते तपासा.',
                'search_pin'       => 'तुमचा पिनकोड टाका',
                'search_cat'       => 'सर्व श्रेणी',
                'search_btn'       => 'शोधा',

                'ads_title'        => 'ऑफर आणि घोषणा',

                'partner_title'    => 'आपला सारथीसोबत वाढा',
                'partner_asp'      => 'अधिकृत सेवा प्रदाता व्हा',
                'partner_asp_t'    => 'सदस्यांना सवलत द्या आणि अधिक ग्राहक मिळवा.',
                'partner_vendor'   => 'अधिकृत व्हेंडर व्हा',
                'partner_vendor_t' => 'सदस्यांची नोंदणी करा आणि कमिशन मिळवा.',
                'partner_dist'     => 'डिस्ट्रिब्युटर व्हा',
                'partner_dist_t'   => 'तुमच्या भागात व्हेंडर नेटवर्क तयार करा.',
                'apply_now'        => 'आता अर्ज करा',

                'help_title'       => 'मदत आणि ट्यूटोरियल',
                'help_sub'         => 'सदस्य, व्हेंडर आणि सेवा प्रदात्यांसाठी टप्प्याटप्प्याने व्हिडिओ.',
                'help_btn'         => 'ट्यूटोरियल पहा',
                'help_page_sub'    => 'सदस्य, सेवा प्रदाते, विक्रेते आणि सर्वांसाठी सोपे व्हिडिओ आणि टप्प्याटप्प्याने मार्गदर्शन.',
                'help_all'         => 'सर्व',
                'help_search_ph'   => 'ट्यूटोरियल शोधा, उदा. गोल्ड कार्ड, विक्रेता, सवलत',
                'help_steps'       => 'टप्प्याटप्प्याने मार्गदर्शन',
                'help_watch'       => 'व्हिडिओ पहा',
                'help_open_yt'     => 'YouTube वर उघडा',
                'help_play'        => 'व्हिडिओ चालू करा',
                'help_empty'       => 'या विभागाचे ट्यूटोरियल तयार होत आहेत. कृपया लवकरच पुन्हा पहा.',
                'help_no_match'    => 'तुमच्या शोधाशी जुळणारे ट्यूटोरियल नाही. दुसरा शब्द वापरून पहा.',
                'help_still'       => 'अजूनही मदत हवी आहे? आमची सपोर्ट टीम तुम्हाला मार्गदर्शन करेल.',
                'help_dash_title'  => 'मदत आणि ट्यूटोरियल',
                'help_see_all'     => 'सर्व ट्यूटोरियल पहा',
                'help_btn_all'     => 'सर्व ट्यूटोरियल पहा',
                'help_tile_member'   => 'मोफत नोंदणी, हेल्थ कार्ड, गोल्ड कार्ड',
                'help_tile_asp'      => 'ASP नोंदणी आणि सेवा नोंद',
                'help_tile_vendor'   => 'विक्रेता नोंदणी आणि सदस्य नोंदणी',
                'help_tile_discount' => 'बिल आणि सवलतीची माहिती भरणे',
                'help_tile_other'    => 'भाषा, सेवा प्रदाते शोधणे, सपोर्ट',
                'help_count_word'    => 'ट्यूटोरियल',
                'help_count_one'     => 'ट्यूटोरियल',
                'help_soon'          => 'लवकरच येत आहे',
                'tutcat_member'      => 'सदस्य',
                'tutcat_asp'         => 'सेवा प्रदाते',
                'tutcat_vendor'      => 'विक्रेते',
                'tutcat_distributor' => 'वितरक',
                'tutcat_discount'    => 'सवलत आणि सेवा नोंद',
                'tutcat_other'       => 'वेबसाइट वापर',
                'tutcat_admin'       => 'ॲडमिन',

                // About Us / Our Vision pages
                'nav_vision'       => 'आमची दृष्टी',
                'login_member'     => 'सदस्य',
                'login_vendor'     => 'अधिकृत व्हेंडर',
                'login_distributor' => 'डिस्ट्रिब्युटर',
                'login_asp'        => 'सेवा प्रदाता',
                'login_admin'      => 'ॲडमिन',
                'login_soon'       => 'लवकरच',
                'login_apply'      => 'अर्ज करा',
                'my_dashboard'     => 'माझा डॅशबोर्ड',
                'dashboard_short'  => 'डॅशबोर्ड',
                'admin_dashboard'  => 'ॲडमिन डॅशबोर्ड',
                'notifications'    => 'सूचना',
                // YouTube section + office address (Team A, 18 Dec)
                'yt_title' => 'आमचा व्हिडिओ पहा',
                'yt_sub' => 'आपला सारथी कुटुंबांना आरोग्य आणि रोजच्या गरजांवर बचत करण्यास कशी मदत करते ते पहा.',
                'yt_watch' => 'YouTube वर पहा',
                'yt_soon' => 'व्हिडिओ लवकरच येत आहे',
                'office_address' => 'कार्यालयाचा पत्ता',
                // Support (Team A, 18 Dec)
                'support' => 'मदत',
                'support_pick' => 'मदतीचा प्रकार निवडा',
                'support_footer_btn' => 'मदतीसाठी विनंती करा',
                'support_title' => 'मदत हवी आहे? सपोर्टशी संपर्क करा',
                'support_lead' => 'तुमचा ओळखपत्र क्रमांक टाका आणि कोणती मदत हवी आहे ते निवडा. आमची टीम तुमच्याशी संपर्क करेल.',
                'support_done' => 'तुमची मदत विनंती पाठवली आहे.',
                'support_ref' => 'विनंती क्रमांक',
                'support_done_note' => 'हा क्रमांक जपून ठेवा. आमची सपोर्ट टीम लवकरच तुमच्याशी संपर्क करेल.',
                'support_card_label' => 'ओळखपत्र क्रमांक (ID Card Number)',
                'support_card_placeholder' => 'तुमचा ओळखपत्र क्रमांक टाका',
                'support_card_hint' => 'तुमच्या आपला सारथी कार्डवर छापलेला आहे.',
                'support_cat_label' => 'मदतीचा प्रकार',
                'support_submit' => 'विनंती पाठवा',
                'support_offline' => 'सपोर्ट फॉर्म सध्या उपलब्ध नाही. कृपया आम्हाला ईमेल करा, आम्ही मदत करू.',
                'support_how_title' => 'हे कसे काम करते',
                'support_how_1' => 'तुमच्या कार्डवरील ओळखपत्र क्रमांक टाका.',
                'support_how_2' => 'कोणती मदत हवी आहे ते निवडा.',
                'support_how_3' => 'पाठवा दाबा. आमची सपोर्ट टीम तुमच्याशी संपर्क करेल.',
                'support_email_line' => 'तुम्ही आम्हाला ईमेलही करू शकता:',
                'supcat_home_diagnosis' => 'घरी तपासणी (Home Diagnosis)',
                'supcat_medical_store' => 'मेडिकल स्टोअर',
                'supcat_hospital' => 'हॉस्पिटल',
                'supcat_doctor_clinic' => 'डॉक्टर / क्लिनिक',
                'supcat_diagnostic_centre' => 'डायग्नोस्टिक सेंटर',
                'supcat_resort' => 'रिसॉर्ट',
                'supcat_beauty_parlour' => 'ब्युटी पार्लर',
                'supcat_other_support_categories' => 'इतर मदत',
                'read_more'        => 'अधिक जाणून घ्या',
                'read_more_about'  => 'आमच्याबद्दल अधिक वाचा',
                'read_more_vision' => 'आमची दृष्टी आणि ध्येय',
                'about_sub'        => 'उत्तम जीवनासाठी तुमचा विश्वासू साथीदार',
                'about_intro_1'    => 'आपला सारथी हा एक समाजकल्याण आणि सामुदायिक सहाय्य उपक्रम आहे, जो अत्यावश्यक सेवा सर्वांसाठी अधिक परवडणाऱ्या आणि सहज उपलब्ध करण्यासाठी कटिबद्ध आहे.',
                'about_intro_2'    => 'आम्ही लोकांना आरोग्य सेवा प्रदाते, स्थानिक व्यवसाय आणि सेवा प्रदात्यांशी जोडतो, जेणेकरून सदस्यांना दर्जेदार सेवा आणि विशेष सवलती परवडणाऱ्या दरात मिळतील.',
                'about_intro_3'    => 'आरोग्य सेवा आणि अत्यावश्यक सेवा कुटुंबांवर आर्थिक ओझे बनू नयेत, असे आम्हाला वाटते. हॉस्पिटल, डॉक्टर, क्लिनिक, डायग्नोस्टिक सेंटर, मेडिकल स्टोअर आणि स्थानिक व्यवसायांच्या वाढत्या नेटवर्कद्वारे आम्ही सदस्यांना खरी बचत आणि सोय देतो.',
                'wwd_title'        => 'आम्ही काय करतो',
                'wwd_1_t'          => 'आरोग्य सेवा नेटवर्क',
                'wwd_1'            => 'हॉस्पिटल, डॉक्टर, क्लिनिक, डायग्नोस्टिक सेंटर, पॅथॉलॉजी लॅब आणि मेडिकल स्टोअर आमच्या सदस्यांना विशेष सवलती देतात.',
                'wwd_2_t'          => 'आपला सुविधा हेल्थ कार्ड',
                'wwd_2'            => 'सहभागी हॉस्पिटल, डॉक्टर क्लिनिक, मेडिकल स्टोअर, डायग्नोस्टिक सेंटर आणि इतर आरोग्य सुविधांवर विशेष सवलती.',
                'wwd_3_t'          => 'आपला सुविधा गोल्ड कार्ड',
                'wwd_3'            => 'आरोग्याच्या पलीकडेही बचत – किराणा आणि भाजी दुकाने, ब्युटी पार्लर, सलून, वाहन सर्व्हिस व वॉशिंग सेंटर आणि इतर अनेक स्थानिक व्यवसायांवर.',
                'wwd_4_t'          => 'स्थानिक व्यवसाय नेटवर्क',
                'wwd_4'            => 'ग्राहकांना स्थानिक दुकाने आणि सेवा प्रदात्यांशी जोडणे – स्थानिक व्यवसायांना आधार देत कुटुंबांना दैनंदिन खरेदीत बचत करण्यास मदत.',
                'wwd_5_t'          => 'समाजकल्याण',
                'wwd_5'            => 'आरोग्य जनजागृती कार्यक्रम, वैद्यकीय शिबिरे, नोंदणी मोहिमा आणि इतर सामुदायिक उपक्रम.',
                'field_title'      => 'प्रत्यक्ष कामात',
                'field_sub'        => 'विविध भागांतील नोंदणी शिबिरांमध्ये आमची टीम.',
                'videos_title'     => 'आमच्या शिबिरांचे व्हिडिओ',
                'commit_title'     => 'आमची बांधिलकी',
                'commit_text'      => 'समाजकल्याण आणि सामुदायिक विकास हातात हात घालून चालतात, असा आपला सारथीचा विश्वास आहे. सेवा प्रदाते आणि ज्यांना त्यांच्या सेवांची गरज आहे अशा लोकांमध्ये अर्थपूर्ण भागीदारी निर्माण करण्याचा आमचा सतत प्रयत्न असतो.',
                'closing_line'     => 'आपला सारथी – तुमच्या सोबत, तुमच्या सुविधेसाठी.',
                'get_card'         => 'तुमचे कार्ड मिळवा',
                'vm_page_title'    => 'आमची दृष्टी आणि ध्येय',
                'vision_lead'      => 'परवडणारी आरोग्य सेवा, अत्यावश्यक सेवा आणि दैनंदिन बचत यांच्याशी लोकांना जोडणारे महाराष्ट्रातील सर्वात विश्वासार्ह सामुदायिक सहाय्य नेटवर्क उभारणे.',
                'vision_p2'        => 'प्रत्येक कुटुंबाला परवडणाऱ्या दरात दर्जेदार आरोग्य सेवा मिळावी, दैनंदिन गरजांवर पैसे वाचावेत आणि हॉस्पिटल, डॉक्टर, डायग्नोस्टिक सेंटर व स्थानिक व्यवसायांच्या मजबूत नेटवर्कचा लाभ मिळावा, असा समाज आम्हाला घडवायचा आहे.',
                'vision_p3'        => 'महाराष्ट्राच्या प्रत्येक जिल्ह्यात आणि पुढे संपूर्ण भारतात विस्तार करून सेवा प्रदाते आणि समाज यांच्यात विश्वासार्ह दुवा निर्माण करणे, ही आमची दीर्घकालीन दृष्टी आहे.',
                'mission_1'        => 'आरोग्य सेवा अधिक परवडणाऱ्या करणे.',
                'mission_2'        => 'कुटुंबांना दैनंदिन गरजांवर पैसे वाचवण्यास मदत करणे.',
                'mission_3'        => 'स्थानिक दुकाने आणि लघु व्यवसायांना आधार देणे.',
                'mission_4'        => 'ग्राहकांना विश्वासू सेवा प्रदात्यांशी जोडणे.',
                'mission_5'        => 'समाजकल्याण आणि सामुदायिक विकासाला चालना देणे.',
                'mission_6'        => 'पारदर्शक आणि विश्वासार्ह सेवा नेटवर्क निर्माण करणे.',
                'dream_label'      => 'आमचे स्वप्न',
                'dream_text'       => 'उत्तम आरोग्य सेवा, अधिक बचत, सक्षम समाज.',
                'back_about'       => 'आपला सारथीबद्दल',
            ],

            'hi' => [
                'brand'            => 'आपला सारथी',
                'brand_marathi'    => 'आपला सारथी',
                'tagline_1'        => 'एक कार्ड, अनेक लाभ',
                'tagline_2'        => 'हर कदम आपके साथ',
                'tagline_3'        => 'एक सदस्यता – असीमित छूट के अवसर!',
                'tieup_ask'        => 'अपने पास का व्यवसाय नहीं मिल रहा?',
                'tieup_link'       => 'नए टाई-अप का अनुरोध करें',
                'skip'             => 'मुख्य सामग्री पर जाएँ',
                'nav_home'         => 'होम',
                'nav_about'        => 'हमारे बारे में',
                'nav_cards'        => 'हमारे कार्ड',
                'nav_providers'    => 'अधिकृत सेवा प्रदाता खोजें',
                'nav_partner'      => 'आपला सारथी नेटवर्क से जुड़ें',
                'nav_help'         => 'सहायता और ट्यूटोरियल',
                'nav_contact'      => 'संपर्क',
                'login'            => 'लॉगिन',
                'logout'           => 'लॉगआउट',
                'register'         => 'पंजीकरण',
                'menu'             => 'मेनू',
                'language'         => 'भाषा',

                'hero_badge'       => 'स्वास्थ्य सेवा + रोज़मर्रा की बचत',
                'hero_title'       => 'एक कार्ड, अनेक लाभ',
                'hero_text'        => 'आपला सुविधा हेल्थ कार्ड और गोल्ड कार्ड के साथ अपने पास के डॉक्टर क्लिनिक, मेडिकल स्टोर, डायग्नोस्टिक सेंटर, अस्पताल और स्थानीय दुकानों पर छूट पाएँ।',
                'hero_cta_1'       => 'अपना कार्ड पाएँ',
                'hero_cta_2'       => 'पास के अधिकृत सेवा प्रदाता खोजें',
                'free_reg'         => 'निःशुल्क स्वास्थ्य जागरूकता पंजीकरण',

                'slide_1'          => 'परिवार के हर सदस्य की देखभाल',
                'slide_2'          => 'अधिकृत सेवा प्रदाता अस्पतालों में छूट',
                'slide_3'          => 'मेडिकल स्टोर पर बचत',
                'slide_4'          => 'कम खर्च में डायग्नोस्टिक और लैब टेस्ट',
                'slide_5'          => 'आपके क्षेत्र में स्वास्थ्य शिविर',
                'slide_6'          => 'आपके पास की स्वास्थ्य सेवा',

                'cards_title'      => 'अपना कार्ड चुनें',
                'cards_sub'        => '365 दिन वैध। पात्र छूट कई बार इस्तेमाल करें।',
                'health_card'      => 'आपला सुविधा हेल्थ कार्ड',
                'health_save'      => '₹2,000 – ₹20,000',
                'health_save_label' => 'Sambhavit Bachat = Potential Savings',
                'gold_card'        => 'आपला सुविधा गोल्ड कार्ड',
                'gold_save'        => '₹4,000 – ₹40,000',
                'gold_save_label' => 'Sambhavit Bachat = Potential Savings',
                'discount_terms' => 'सेवा प्रदाता और आपला सारथी द्वारा आपसी सहमति से तय नियम व शर्तों के अनुसार, टाई-अप होने पर ही छूट दी जाएगी।',
                'register_now'     => 'अभी पंजीकरण करें',
                'cat_clinic'       => 'डॉक्टर क्लिनिक',
                'cat_medical'      => 'मेडिकल स्टोर',
                'cat_diagnostic'   => 'डायग्नोस्टिक सेंटर',
                'cat_hospital'     => 'अस्पताल',
                'cat_vegetable'    => 'सब्ज़ी की दुकान',
                'cat_kirana'       => 'किराना स्टोर',
                'cat_beauty'       => 'ब्यूटी पार्लर',
                'cat_salon'        => 'सैलून',
                'cat_mechanic'     => '2/3/4 व्हीलर मैकेनिक',
                'cat_washing'      => 'वाहन धुलाई',
                'cat_resort'       => 'रिसॉर्ट',
                'cat_more'         => 'और भी बहुत कुछ',
                'gold_includes'    => 'हेल्थ कार्ड के सभी लाभ, साथ में:',
                'card_note'        => 'छूट केवल वहीं मिलेगी जहाँ आपला सारथी अधिकृत सेवा प्रदाता का स्टिकर लगा हो, अधिकृत सेवा प्रदाता की शर्तों के अनुसार। कार्ड केवल कार्डधारक ही इस्तेमाल कर सकता है। यह बीमा कार्ड नहीं है।',

                'about_title'      => 'आपला सारथी के बारे में',
                'about_text'       => 'आपला सारथी एक समाज कल्याण और सामुदायिक सहायता पहल है, जो स्वास्थ्य सेवा और ज़रूरी सेवाओं को किफ़ायती बनाती है – सदस्यों को अस्पतालों, डॉक्टरों, मेडिकल स्टोर, डायग्नोस्टिक सेंटरों और स्थानीय व्यवसायों से जोड़कर विशेष छूट देती है।',
                'vision_title'     => 'हमारा विज़न',
                'vision_text'      => 'किफ़ायती स्वास्थ्य सेवा, ज़रूरी सेवाओं और रोज़मर्रा की बचत के लिए महाराष्ट्र का सबसे भरोसेमंद सामुदायिक सहायता नेटवर्क बनाना।',
                'mission_title'    => 'हमारा मिशन',
                'mission_text'     => 'स्वास्थ्य सेवा को किफ़ायती बनाना, परिवारों को रोज़ की ज़रूरतों पर बचत में मदद करना और पारदर्शी, भरोसेमंद नेटवर्क से स्थानीय व्यवसायों को सहारा देना।',

                'search_title'     => 'अधिकृत सेवा प्रदाता खोजें',
                'search_sub'       => 'कार्ड चुनने से पहले अपने क्षेत्र के अधिकृत सेवा प्रदाताओं को देखें।',
                'search_pin'       => 'अपना पिनकोड डालें',
                'search_cat'       => 'सभी श्रेणियाँ',
                'search_btn'       => 'खोजें',

                'ads_title'        => 'ऑफ़र और घोषणाएँ',

                'partner_title'    => 'आपला सारथी के साथ बढ़ें',
                'partner_asp'      => 'अधिकृत सेवा प्रदाता बनें',
                'partner_asp_t'    => 'सदस्यों को छूट दें और ज़्यादा ग्राहक पाएँ।',
                'partner_vendor'   => 'अधिकृत वेंडर बनें',
                'partner_vendor_t' => 'सदस्यों का पंजीकरण करें और कमीशन कमाएँ।',
                'partner_dist'     => 'डिस्ट्रीब्यूटर बनें',
                'partner_dist_t'   => 'अपने क्षेत्र में वेंडर नेटवर्क बनाएँ।',
                'apply_now'        => 'अभी आवेदन करें',

                'help_title'       => 'सहायता और ट्यूटोरियल',
                'help_sub'         => 'सदस्यों, वेंडर और सेवा प्रदाताओं के लिए स्टेप-बाय-स्टेप वीडियो।',
                'help_btn'         => 'ट्यूटोरियल देखें',
                'help_page_sub'    => 'सदस्यों, सेवा प्रदाताओं, वेंडरों और सभी के लिए आसान वीडियो और चरण-दर-चरण गाइड।',
                'help_all'         => 'सभी',
                'help_search_ph'   => 'ट्यूटोरियल खोजें, जैसे गोल्ड कार्ड, वेंडर, छूट',
                'help_steps'       => 'चरण-दर-चरण गाइड',
                'help_watch'       => 'वीडियो देखें',
                'help_open_yt'     => 'YouTube पर खोलें',
                'help_play'        => 'वीडियो चलाएँ',
                'help_empty'       => 'इस भाग के ट्यूटोरियल तैयार हो रहे हैं। कृपया जल्द ही फिर देखें।',
                'help_no_match'    => 'आपकी खोज से कोई ट्यूटोरियल नहीं मिला। कोई दूसरा शब्द आज़माएँ।',
                'help_still'       => 'अभी भी मदद चाहिए? हमारी सपोर्ट टीम आपका मार्गदर्शन करेगी।',
                'help_dash_title'  => 'मदद और ट्यूटोरियल',
                'help_see_all'     => 'सभी ट्यूटोरियल देखें',
                'help_btn_all'     => 'सभी ट्यूटोरियल देखें',
                'help_tile_member'   => 'मुफ्त पंजीकरण, हेल्थ कार्ड, गोल्ड कार्ड',
                'help_tile_asp'      => 'ASP पंजीकरण और सेवा एंट्री',
                'help_tile_vendor'   => 'वेंडर पंजीकरण और सदस्य साइन-अप',
                'help_tile_discount' => 'बिल और छूट की जानकारी भरना',
                'help_tile_other'    => 'भाषा, सेवा प्रदाता खोजना, सपोर्ट',
                'help_count_word'    => 'ट्यूटोरियल',
                'help_count_one'     => 'ट्यूटोरियल',
                'help_soon'          => 'जल्द आ रहा है',
                'tutcat_member'      => 'सदस्य',
                'tutcat_asp'         => 'सेवा प्रदाता',
                'tutcat_vendor'      => 'वेंडर',
                'tutcat_distributor' => 'डिस्ट्रीब्यूटर',
                'tutcat_discount'    => 'छूट और सेवा एंट्री',
                'tutcat_other'       => 'वेबसाइट का उपयोग',
                'tutcat_admin'       => 'एडमिन',

                // About Us / Our Vision pages
                'nav_vision'       => 'हमारा विज़न',
                'login_member'     => 'सदस्य',
                'login_vendor'     => 'अधिकृत वेंडर',
                'login_distributor' => 'डिस्ट्रीब्यूटर',
                'login_asp'        => 'सेवा प्रदाता',
                'login_admin'      => 'एडमिन',
                'login_soon'       => 'जल्द आ रहा है',
                'login_apply'      => 'आवेदन करें',
                'my_dashboard'     => 'मेरा डैशबोर्ड',
                'dashboard_short'  => 'डैशबोर्ड',
                'admin_dashboard'  => 'एडमिन डैशबोर्ड',
                'notifications'    => 'सूचनाएँ',
                // YouTube section + office address (Team A, 18 Dec)
                'yt_title' => 'हमारा वीडियो देखें',
                'yt_sub' => 'देखें कि आपला सारथी परिवारों को स्वास्थ्य और रोज़मर्रा की ज़रूरतों पर बचत करने में कैसे मदद करता है।',
                'yt_watch' => 'YouTube पर देखें',
                'yt_soon' => 'वीडियो जल्द आ रहा है',
                'office_address' => 'कार्यालय का पता',
                // Support (Team A, 18 Dec)
                'support' => 'सहायता',
                'support_pick' => 'सहायता का प्रकार चुनें',
                'support_footer_btn' => 'सहायता अनुरोध भेजें',
                'support_title' => 'मदद चाहिए? सपोर्ट से संपर्क करें',
                'support_lead' => 'अपना आईडी कार्ड नंबर डालें और बताएं कि कौन सी सहायता चाहिए। हमारी टीम आपसे संपर्क करेगी।',
                'support_done' => 'आपका सहायता अनुरोध भेज दिया गया है।',
                'support_ref' => 'अनुरोध नंबर',
                'support_done_note' => 'यह नंबर संभाल कर रखें। हमारी सपोर्ट टीम जल्द ही आपसे संपर्क करेगी।',
                'support_card_label' => 'आईडी कार्ड नंबर',
                'support_card_placeholder' => 'अपना आईडी कार्ड नंबर डालें',
                'support_card_hint' => 'आपके आपला सारथी कार्ड पर छपा है।',
                'support_cat_label' => 'सहायता का प्रकार',
                'support_submit' => 'अनुरोध भेजें',
                'support_offline' => 'सपोर्ट फॉर्म अभी उपलब्ध नहीं है। कृपया हमें ईमेल करें, हम मदद करेंगे।',
                'support_how_title' => 'यह कैसे काम करता है',
                'support_how_1' => 'अपने कार्ड पर लिखा आईडी कार्ड नंबर डालें।',
                'support_how_2' => 'कौन सी सहायता चाहिए, वह चुनें।',
                'support_how_3' => 'भेजें दबाएं। हमारी सपोर्ट टीम आपसे संपर्क करेगी।',
                'support_email_line' => 'आप हमें ईमेल भी कर सकते हैं:',
                'supcat_home_diagnosis' => 'घर पर जांच (Home Diagnosis)',
                'supcat_medical_store' => 'मेडिकल स्टोर',
                'supcat_hospital' => 'अस्पताल',
                'supcat_doctor_clinic' => 'डॉक्टर / क्लिनिक',
                'supcat_diagnostic_centre' => 'डायग्नोस्टिक सेंटर',
                'supcat_resort' => 'रिसॉर्ट',
                'supcat_beauty_parlour' => 'ब्यूटी पार्लर',
                'supcat_other_support_categories' => 'अन्य सहायता',
                'read_more'        => 'और जानें',
                'read_more_about'  => 'हमारे बारे में और पढ़ें',
                'read_more_vision' => 'हमारा विज़न और मिशन',
                'about_sub'        => 'बेहतर जीवन के लिए आपका भरोसेमंद साथी',
                'about_intro_1'    => 'आपला सारथी एक समाज कल्याण और सामुदायिक सहायता पहल है, जो ज़रूरी सेवाओं को सभी के लिए अधिक किफ़ायती और सुलभ बनाने के लिए प्रतिबद्ध है।',
                'about_intro_2'    => 'हम लोगों को स्वास्थ्य सेवा प्रदाताओं, स्थानीय व्यवसायों और सेवा प्रदाताओं से जोड़ते हैं, ताकि सदस्यों को अच्छी सेवाएँ और विशेष छूट किफ़ायती दामों पर मिल सकें।',
                'about_intro_3'    => 'हमारा मानना है कि स्वास्थ्य सेवा और ज़रूरी सेवाएँ परिवारों पर आर्थिक बोझ नहीं बननी चाहिए। अस्पतालों, डॉक्टरों, क्लीनिकों, डायग्नोस्टिक सेंटरों, मेडिकल स्टोर और स्थानीय व्यवसायों के बढ़ते नेटवर्क के ज़रिए हम अपने सदस्यों को असली बचत और सुविधा देते हैं।',
                'wwd_title'        => 'हम क्या करते हैं',
                'wwd_1_t'          => 'हेल्थकेयर नेटवर्क',
                'wwd_1'            => 'अस्पताल, डॉक्टर, क्लीनिक, डायग्नोस्टिक सेंटर, पैथोलॉजी लैब और मेडिकल स्टोर हमारे सदस्यों को विशेष छूट देते हैं।',
                'wwd_2_t'          => 'आपला सुविधा हेल्थ कार्ड',
                'wwd_2'            => 'सहभागी अस्पतालों, डॉक्टर क्लीनिकों, मेडिकल स्टोर, डायग्नोस्टिक सेंटरों और अन्य स्वास्थ्य सुविधाओं पर विशेष छूट।',
                'wwd_3_t'          => 'आपला सुविधा गोल्ड कार्ड',
                'wwd_3'            => 'स्वास्थ्य से आगे भी बचत – किराना और सब्ज़ी की दुकानों, ब्यूटी पार्लर, सैलून, वाहन सर्विस व वॉशिंग सेंटर और कई अन्य स्थानीय व्यवसायों पर।',
                'wwd_4_t'          => 'स्थानीय व्यवसाय नेटवर्क',
                'wwd_4'            => 'ग्राहकों को स्थानीय दुकानों और सेवा प्रदाताओं से जोड़ना – स्थानीय व्यवसायों को सहारा देते हुए परिवारों को रोज़ की ख़रीदारी में बचत करने में मदद।',
                'wwd_5_t'          => 'समाज कल्याण',
                'wwd_5'            => 'स्वास्थ्य जागरूकता कार्यक्रम, मेडिकल कैंप, रजिस्ट्रेशन अभियान और अन्य सामुदायिक पहल।',
                'field_title'      => 'ज़मीनी स्तर पर',
                'field_sub'        => 'अलग-अलग इलाकों के रजिस्ट्रेशन कैंप में हमारी टीम।',
                'videos_title'     => 'हमारे कैंप के वीडियो',
                'commit_title'     => 'हमारी प्रतिबद्धता',
                'commit_text'      => 'आपला सारथी का विश्वास है कि समाज कल्याण और सामुदायिक विकास साथ-साथ चलते हैं। हम सेवा प्रदाताओं और उनकी सेवाओं की ज़रूरत वाले लोगों के बीच सार्थक साझेदारी बनाने का लगातार प्रयास करते हैं।',
                'closing_line'     => 'आपला सारथी – आपके साथ, आपकी सुविधा के लिए।',
                'get_card'         => 'अपना कार्ड पाएँ',
                'vm_page_title'    => 'हमारा विज़न और मिशन',
                'vision_lead'      => 'लोगों को किफ़ायती स्वास्थ्य सेवा, ज़रूरी सेवाओं और रोज़मर्रा की बचत से जोड़ने वाला महाराष्ट्र का सबसे भरोसेमंद सामुदायिक सहायता नेटवर्क बनाना।',
                'vision_p2'        => 'हम ऐसे समाज की कल्पना करते हैं जहाँ हर परिवार को किफ़ायती दामों पर अच्छी स्वास्थ्य सेवा मिले, रोज़ की ज़रूरतों पर पैसे बचें और अस्पतालों, डॉक्टरों, डायग्नोस्टिक सेंटरों व स्थानीय व्यवसायों के मज़बूत नेटवर्क का लाभ मिले।',
                'vision_p3'        => 'हमारा दीर्घकालिक लक्ष्य महाराष्ट्र के हर ज़िले में और आगे पूरे भारत में विस्तार करके सेवा प्रदाताओं और समुदायों के बीच एक भरोसेमंद सेतु बनाना है।',
                'mission_1'        => 'स्वास्थ्य सेवाओं को अधिक किफ़ायती बनाना।',
                'mission_2'        => 'परिवारों को रोज़मर्रा की ज़रूरतों पर पैसे बचाने में मदद करना।',
                'mission_3'        => 'स्थानीय दुकानों और छोटे व्यवसायों को सहारा देना।',
                'mission_4'        => 'ग्राहकों को भरोसेमंद सेवा प्रदाताओं से जोड़ना।',
                'mission_5'        => 'समाज कल्याण और सामुदायिक विकास को बढ़ावा देना।',
                'mission_6'        => 'एक पारदर्शी और भरोसेमंद सेवा नेटवर्क बनाना।',
                'dream_label'      => 'हमारा सपना',
                'dream_text'       => 'बेहतर स्वास्थ्य सेवा, ज़्यादा बचत, मज़बूत समुदाय।',
                'back_about'       => 'आपला सारथी के बारे में',
            ],
        ];
    }

}

if (!function_exists('as_t_overrides')) {
    /**
     * Load database translation overrides keyed by language code (`languages` + `translations`).
     *
     * @return array{langs: array<string, string>, strings: array<string, array<string, string>>}
     */
    function as_t_overrides(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = ['langs' => [], 'strings' => []];
        $dbFile = dirname(__DIR__) . '/config/db.php';
        if (!is_file($dbFile)) {
            return $cache;
        }
        try {
            require_once $dbFile;
            if (!function_exists('is_database_configured') || !is_database_configured() || !function_exists('get_db_connection')) {
                return $cache;
            }
            $pdo = get_db_connection();
            $langStmt = $pdo->query('SELECT id, code, name FROM languages WHERE is_active = 1 ORDER BY is_default DESC, id ASC');
            $langRows = $langStmt ? $langStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $shortLabels = ['en' => 'EN', 'mr' => 'मरा', 'hi' => 'हिं'];
            foreach ($langRows as $lr) {
                $code = strtolower(trim((string) ($lr['code'] ?? '')));
                if ($code !== '') {
                    $cache['langs'][$code] = $shortLabels[$code] ?? strtoupper($code);
                }
            }
            $trStmt = $pdo->query(
                'SELECT l.code, t.translation_key, t.translation_value
                 FROM translations t
                 INNER JOIN languages l ON l.id = t.language_id
                 WHERE l.is_active = 1'
            );
            foreach (($trStmt ? $trStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $tr) {
                $c = strtolower(trim((string) $tr['code']));
                $k = trim((string) $tr['translation_key']);
                if ($c !== '' && $k !== '' && (string) $tr['translation_value'] !== '') {
                    $cache['strings'][$c][$k] = (string) $tr['translation_value'];
                }
            }
        } catch (Throwable $e) {
            error_log('[Team A i18n] DB translation load skipped: ' . $e->getMessage());
        }
        return $cache;
    }
}

if (!function_exists('t')) {
    function t(string $key): string
    {
        static $all = null;
        if ($all === null) {
            $all = as_translations();
            $overrides = as_t_overrides();
            foreach ($overrides['strings'] as $code => $pairs) {
                $all[$code] = array_merge($all[$code] ?? [], $pairs);
            }
        }
        $lang = as_lang();
        return $all[$lang][$key] ?? $all['en'][$key] ?? $key;
    }
}
