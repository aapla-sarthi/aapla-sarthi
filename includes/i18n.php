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
                'nav_providers'    => 'Find Service Providers',
                'nav_partner'      => 'Partner With Us',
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
                'hero_cta_2'       => 'Find Providers Near You',
                'free_reg'         => 'Free Health Awareness Registration',

                'slide_1'          => 'Care for every member of your family',
                'slide_2'          => 'Discounts at partner hospitals',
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
                'card_note'        => 'Discounts are given only where the Aapla Sarthi sticker is displayed, as per partner terms. Only the card holder can use the card. This is not an insurance card.',

                'about_title'      => 'About Aapla Sarthi',
                'about_text'       => 'Aapla Sarthi connects members with hospitals, doctors, medical stores, diagnostic centres, grocery shops, salons, mechanics and many other local businesses, so that people can access healthcare and everyday discounts through one simple platform.',
                'vision_title'     => 'Our Vision',
                'vision_text'      => 'Healthcare benefits and everyday savings for everyone — a trusted platform across Maharashtra.',
                'mission_title'    => 'Our Mission',
                'mission_text'     => 'To make discounts easy to find and easy to use, with a growing network of authorised partners in every area.',

                'search_title'     => 'Find Authorised Service Providers',
                'search_sub'       => 'Check which partners are available in your area before you choose a card.',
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
                'nav_providers'    => 'सेवा प्रदाता शोधा',
                'nav_partner'      => 'आमच्यासोबत जोडा',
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
                'hero_cta_2'       => 'जवळचे प्रदाता शोधा',
                'free_reg'         => 'मोफत आरोग्य जागरूकता नोंदणी',

                'slide_1'          => 'कुटुंबातील प्रत्येक सदस्याची काळजी',
                'slide_2'          => 'भागीदार हॉस्पिटलमध्ये सवलत',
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
                'card_note'        => 'जिथे आपला सारथीचा स्टिकर लावलेला असेल तिथेच भागीदाराच्या अटींनुसार सवलत मिळेल. कार्ड फक्त कार्डधारकच वापरू शकतो. हे विमा कार्ड नाही.',

                'about_title'      => 'आपला सारथीबद्दल',
                'about_text'       => 'आपला सारथी सदस्यांना हॉस्पिटल, डॉक्टर, मेडिकल स्टोअर, डायग्नोस्टिक सेंटर, किराणा दुकाने, सलून, मेकॅनिक आणि इतर अनेक स्थानिक व्यवसायांशी जोडते, जेणेकरून लोकांना एकाच सोप्या प्लॅटफॉर्मवर आरोग्य सेवा आणि दैनंदिन सवलती मिळतील.',
                'vision_title'     => 'आमची दृष्टी',
                'vision_text'      => 'सर्वांसाठी आरोग्य लाभ आणि दैनंदिन बचत — संपूर्ण महाराष्ट्रात विश्वासार्ह प्लॅटफॉर्म.',
                'mission_title'    => 'आमचे ध्येय',
                'mission_text'     => 'प्रत्येक भागात वाढत्या अधिकृत भागीदार नेटवर्कसह सवलती शोधणे आणि वापरणे सोपे करणे.',

                'search_title'     => 'अधिकृत सेवा प्रदाता शोधा',
                'search_sub'       => 'कार्ड निवडण्यापूर्वी तुमच्या भागात कोणते भागीदार उपलब्ध आहेत ते पहा.',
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
                'nav_providers'    => 'सेवा प्रदाता खोजें',
                'nav_partner'      => 'हमसे जुड़ें',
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
                'hero_cta_2'       => 'पास के प्रदाता खोजें',
                'free_reg'         => 'निःशुल्क स्वास्थ्य जागरूकता पंजीकरण',

                'slide_1'          => 'परिवार के हर सदस्य की देखभाल',
                'slide_2'          => 'पार्टनर अस्पतालों में छूट',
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
                'card_note'        => 'छूट केवल वहीं मिलेगी जहाँ आपला सारथी का स्टिकर लगा हो, पार्टनर की शर्तों के अनुसार। कार्ड केवल कार्डधारक ही इस्तेमाल कर सकता है। यह बीमा कार्ड नहीं है।',

                'about_title'      => 'आपला सारथी के बारे में',
                'about_text'       => 'आपला सारथी सदस्यों को अस्पताल, डॉक्टर, मेडिकल स्टोर, डायग्नोस्टिक सेंटर, किराना दुकान, सैलून, मैकेनिक और कई अन्य स्थानीय व्यवसायों से जोड़ता है, ताकि लोग एक ही आसान प्लेटफ़ॉर्म पर स्वास्थ्य सेवा और रोज़मर्रा की छूट पा सकें।',
                'vision_title'     => 'हमारा विज़न',
                'vision_text'      => 'सभी के लिए स्वास्थ्य लाभ और रोज़मर्रा की बचत — पूरे महाराष्ट्र में एक भरोसेमंद प्लेटफ़ॉर्म।',
                'mission_title'    => 'हमारा मिशन',
                'mission_text'     => 'हर क्षेत्र में बढ़ते अधिकृत पार्टनर नेटवर्क के साथ छूट को खोजना और इस्तेमाल करना आसान बनाना।',

                'search_title'     => 'अधिकृत सेवा प्रदाता खोजें',
                'search_sub'       => 'कार्ड चुनने से पहले देखें कि आपके क्षेत्र में कौन से पार्टनर उपलब्ध हैं।',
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
            ],
        ];
    }

}

if (!function_exists('t')) {
    function t(string $key): string
    {
        static $all = null;
        if ($all === null) {
            $all = as_translations();
        }
        $lang = as_lang();
        return $all[$lang][$key] ?? $all['en'][$key] ?? $key;
    }
}
