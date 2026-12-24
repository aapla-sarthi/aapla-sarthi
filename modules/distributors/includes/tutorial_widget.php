<?php
/**
 * Multilingual Tutorial Video Widget & Catalog (English, Hindi, Marathi).
 *
 * Client Requirement:
 * - Display a tutorial/help video option below each relevant subject or section.
 * - Allow users to select their preferred language (English, Hindi, Marathi) before watching.
 * - Play the selected language's video accordingly.
 */
declare(strict_types=1);

/**
 * Validate video URL against safe protocols (https/http or clean relative path).
 */
function dist_safe_video_url(string $rawUrl): string
{
    $url = trim($rawUrl);
    if ($url === '' || str_starts_with($url, '//') || str_contains($url, '..')) {
        return '';
    }
    if (preg_match('#^https?://#i', $url) === 1) {
        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
    }
    if (preg_match('#^[A-Za-z0-9/_\-.~]+$#', $url) === 1) {
        return $url;
    }
    return '';
}

function dist_is_direct_video_file(string $url): bool
{
    return preg_match('~\.(?:mp4|webm|ogg|m4v)(?:[?#].*)?$~i', $url) === 1;
}

function dist_map_video_category(string $rawCategory): array
{
    $norm = strtolower(trim($rawCategory));
    $map = [
        'distributor tutorials'                => ['distributor', 'Distributor Tutorials'],
        'vendor tutorials'                     => ['vendor', 'Vendor Tutorials'],
        'member tutorials'                     => ['member', 'Member Tutorials'],
        'authorised service provider tutorials'=> ['asp', 'Authorised Service Provider Tutorials'],
        'discount & service entry tutorials'   => ['discounts', 'Discount & Service Entry Tutorials'],
    ];
    if (isset($map[$norm])) {
        return $map[$norm];
    }
    if (str_contains($norm, 'distributor')) {
        return ['distributor', 'Distributor Tutorials'];
    }
    if (str_contains($norm, 'vendor')) {
        return ['vendor', 'Vendor Tutorials'];
    }
    if (str_contains($norm, 'member') || str_contains($norm, 'card')) {
        return ['member', 'Member Tutorials'];
    }
    if (str_contains($norm, 'service provider') || str_contains($norm, 'asp')) {
        return ['asp', 'Authorised Service Provider Tutorials'];
    }
    if (str_contains($norm, 'discount')) {
        return ['discounts', 'Discount & Service Entry Tutorials'];
    }
    return ['other', 'Other Important Website Tutorials'];
}

/**
 * @return array<string, array<string, mixed>>
 */
function dist_tutorial_catalog(?PDO $pdo = null, ?SchemaAdapter $schema = null): array
{
    $catalog = [
        'distributor_registration' => [
            'category' => 'distributor',
            'category_label' => 'Distributor Tutorials',
            'duration' => '03:15',
            'langs' => [
                'en' => [
                    'title' => 'Distributor Registration, Aadhaar KYC & Bank/UPI Setup',
                    'desc'  => 'How to submit your Distributor application with Aadhaar KYC and Bank/UPI payout details.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'डिस्ट्रीब्यूटर रजिस्ट्रेशन, आधार KYC और बैंक/UPI सेटअप',
                    'desc'  => 'आधार KYC और बैंक/UPI विवरण के साथ डिस्ट्रीब्यूटर आवेदन जमा करने की पूरी प्रक्रिया।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'डिस्ट्रिब्युटर नोंदणी, आधार KYC आणि बँक/UPI माहिती',
                    'desc'  => 'आधार KYC आणि बँक/UPI तपशीलासह डिस्ट्रिब्युटर अर्ज कसा भरावा ते पहा.',
                    'video_url' => '',
                ],
            ],
        ],
        'vendor_registration' => [
            'category' => 'vendor',
            'category_label' => 'Vendor Tutorials',
            'duration' => '03:25',
            'langs' => [
                'en' => [
                    'title' => 'Direct Authorised Vendor Registration via Distributor Dashboard',
                    'desc'  => 'How approved Distributors register Authorised Vendors directly and track approval status.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'डिस्ट्रीब्यूटर डैशबोर्ड से सीधे वेंडर रजिस्ट्रेशन कैसे करें',
                    'desc'  => 'डिस्ट्रीब्यूटर अपने डैशबोर्ड से नए वेंडर का रजिस्ट्रेशन और स्टेटस ट्रैक कैसे करें।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'डिस्ट्रिब्युटर डॅशबोर्डवरून थेट व्हेंडर नोंदणी कशी करावी',
                    'desc'  => 'डिस्ट्रिब्युटर डॅशबोर्डवरून नवीन व्हेंडर नोंदणी आणि मंजुरी स्थिती कशी तपासावी.',
                    'video_url' => '',
                ],
            ],
        ],
        'referral_tracking' => [
            'category' => 'distributor',
            'category_label' => 'Distributor Tutorials',
            'duration' => '02:50',
            'langs' => [
                'en' => [
                    'title' => 'Referral Code Sharing & First-Time Commission Rules',
                    'desc'  => 'How direct referrals work (first-time registration only; Vendor-registered members pay the Vendor).',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'रेफरल कोड शेयरिंग और कमीशन के नियम',
                    'desc'  => 'डायरेक्ट रेफरल कैसे ट्रैक होते हैं (कमीशन केवल पहली बार रजिस्ट्रेशन पर मिलता है, रिन्यूअल पर नहीं)।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'रेफरल कोड शेअरिंग आणि कमिशनचे नियम',
                    'desc'  => 'थेट रेफरल ट्रॅकिंग आणि पहिल्या नोंदणीवरील कमिशन नियम समजून घ्या.',
                    'video_url' => '',
                ],
            ],
        ],
        'commission_ledger' => [
            'category' => 'distributor',
            'category_label' => 'Distributor Tutorials',
            'duration' => '04:10',
            'langs' => [
                'en' => [
                    'title' => 'Reading the 16-Column Commission Ledger & CSV Export',
                    'desc'  => 'How to filter Daily/Weekly/Monthly/Yearly records and export your commission ledger.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => '16-कॉलम कमीशन लेजर और CSV एक्सपोर्ट कैसे देखें',
                    'desc'  => 'दैनिक/साप्ताहिक/मासिक फ़िल्टर का उपयोग और कमीशन लेजर डाउनलोड करने का तरीका।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => '16-कॉलम कमिशन लेजर आणि CSV एक्सपोर्ट कसे वापरावे',
                    'desc'  => 'दिनांकानुसार फिल्टर लावून तुमचे कमिशन लेजर आणि CSV रिपोर्ट डाउनलोड करा.',
                    'video_url' => '',
                ],
            ],
        ],
        'vendor_network' => [
            'category' => 'vendor',
            'category_label' => 'Vendor Tutorials',
            'duration' => '03:05',
            'langs' => [
                'en' => [
                    'title' => 'Tracking Linked Authorised Vendors & Approvals',
                    'desc'  => 'How to monitor your onboarded Authorised Vendors and their verification status.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'लिंक्ड वेंडर और उनकी अप्रूवल स्थिति कैसे देखें',
                    'desc'  => 'अपने जोड़े गए वेंडरों की सूची और एडमिन अप्रूवल स्टेटस ट्रैक करें।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'जोडलेले व्हेंडर आणि मंजुरी स्थिती कशी पहावी',
                    'desc'  => 'तुम्ही नोंदवलेल्या व्हेंडर्सची यादी आणि अ‍ॅडमिन मंजुरी स्थिती तपासा.',
                    'video_url' => '',
                ],
            ],
        ],
        'member_referrals' => [
            'category' => 'member',
            'category_label' => 'Member Tutorials',
            'duration' => '03:40',
            'langs' => [
                'en' => [
                    'title' => 'Member Referrals, Health Cards & Gold Cards',
                    'desc'  => 'How Members self-register with your Distributor referral code (Health Card H / Gold Card G).',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'मेंबर रेफरल, हेल्थ कार्ड और गोल्ड कार्ड प्रक्रिया',
                    'desc'  => 'मेंबर आपके रेफरल कोड से हेल्थ कार्ड (H) या गोल्ड कार्ड (G) कैसे बनवा सकते हैं।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'मेंबर रेफरल, हेल्थ कार्ड आणि गोल्ड कार्ड माहिती',
                    'desc'  => 'मेंबर तुमच्या रेफरल कोडने हेल्थ कार्ड (H) किंवा गोल्ड कार्ड (G) नोंदणी कशी करतात.',
                    'video_url' => '',
                ],
            ],
        ],
        'payout_settlements' => [
            'category' => 'distributor',
            'category_label' => 'Distributor Tutorials',
            'duration' => '02:45',
            'langs' => [
                'en' => [
                    'title' => 'Commission Payouts & Settlement References',
                    'desc'  => 'How Admin settles approved commissions to your Bank Account / UPI and logs payout references.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'कमीशन पेआउट और सेटलमेंट रेफरेंस कैसे जांचें',
                    'desc'  => 'आपके बैंक खाते या UPI में हुए कमीशन पेआउट और रेफरेंस नंबर की जानकारी।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'कमिशन पेआउट आणि सेटलमेंट तपशील कसे पहावेत',
                    'desc'  => 'बँक खाते किंवा UPI वर झालेल्या कमिशन पेआउटची स्थिती आणि रेफरन्स क्रमांक पहा.',
                    'video_url' => '',
                ],
            ],
        ],
        'asp_search' => [
            'category' => 'asp',
            'category_label' => 'Authorised Service Provider Tutorials',
            'duration' => '03:30',
            'langs' => [
                'en' => [
                    'title' => 'Authorised Service Provider (ASP) Search & Registration',
                    'desc'  => 'How to search approved ASPs by area/category and complete partner onboarding.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'अधिकृत सेवा प्रदाता (ASP) खोज और रजिस्ट्रेशन',
                    'desc'  => 'पिनकोड या श्रेणी के अनुसार पार्टनर खोजने और ASP आवेदन करने की प्रक्रिया।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'अधिकृत सेवा पुरवठादार (ASP) शोध आणि नोंदणी',
                    'desc'  => 'पिनकोड किंवा श्रेणीनुसार पार्टनर शोधणे आणि ASP नोंदणी कशी करावी.',
                    'video_url' => '',
                ],
            ],
        ],
        'discount_entry' => [
            'category' => 'discounts',
            'category_label' => 'Discount & Service Entry Tutorials',
            'duration' => '02:55',
            'langs' => [
                'en' => [
                    'title' => 'Discount & Service Entry Process',
                    'desc'  => 'How Health Card and Gold Card discounts are verified and recorded.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'डिस्काउंट और सर्विस एंट्री प्रक्रिया',
                    'desc'  => 'हेल्थ कार्ड और गोल्ड कार्ड डिस्काउंट ट्रांज़ैक्शन की पुष्टि और एंट्री कैसे होती है।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'डिस्काउंट आणि सर्व्हिस एंट्री प्रक्रिया',
                    'desc'  => 'हेल्थ कार्ड आणि गोल्ड कार्ड सवलत व्यवहार कसे तपासले व नोंदवले जातात.',
                    'video_url' => '',
                ],
            ],
        ],
        'other_portal' => [
            'category' => 'other',
            'category_label' => 'Other Important Website Tutorials',
            'duration' => '02:30',
            'langs' => [
                'en' => [
                    'title' => 'Password Reset, Security & Mobile Usage',
                    'desc'  => 'Using forgot-password recovery, changing passwords, and navigating on smartphones.',
                    'video_url' => '',
                ],
                'hi' => [
                    'title' => 'पासवर्ड रीसेट, सुरक्षा और मोबाइल उपयोग',
                    'desc'  => 'पासवर्ड बदलना, फॉरगॉट पासवर्ड और मोबाइल पर वेबसाइट का आसान उपयोग।',
                    'video_url' => '',
                ],
                'mr' => [
                    'title' => 'पासवर्ड रीसेट, सुरक्षा आणि मोबाईल वापर',
                    'desc'  => 'पासवर्ड बदलणे आणि स्मार्टफोनवर वेबसाइट सहज वापरण्याची माहिती.',
                    'video_url' => '',
                ],
            ],
        ],
    ];

    if ($pdo !== null && $schema !== null && $schema->hasTable('videos')) {
        try {
            $stmt = $pdo->query(
                'SELECT id, title, description, video_url, category
                 FROM videos
                 WHERE is_active = 1
                 ORDER BY display_order ASC, id DESC
                 LIMIT 50'
            );
            foreach ($stmt->fetchAll() as $row) {
                $safeUrl = dist_safe_video_url((string) ($row['video_url'] ?? ''));
                if ($safeUrl === '' || str_contains($safeUrl, 'watch?v=example')) {
                    continue;
                }
                $rawCat = strtolower(trim((string) ($row['category'] ?? '')));
                // Keep internal Admin Tutorials and Homepage promo videos out of partner widgets.
                if ($rawCat === 'homepage' || str_contains($rawCat, 'admin')) {
                    continue;
                }
                [$catSlug, $catLabel] = dist_map_video_category((string) ($row['category'] ?? ''));
                $title = trim((string) ($row['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $desc = trim((string) ($row['description'] ?? ''));
                $entry = ['title' => $title, 'desc' => $desc !== '' ? $desc : 'Admin-published tutorial video.', 'video_url' => $safeUrl];
                $catalog['db_video_' . (int) $row['id']] = [
                    'category'       => $catSlug,
                    'category_label' => $catLabel,
                    'duration'       => 'Admin Video',
                    'langs'          => [
                        'en' => $entry,
                        'hi' => $entry,
                        'mr' => $entry,
                    ],
                ];
            }
        } catch (Throwable $e) {
            error_log('[aapla-distributors videos] ' . $e->getMessage());
        }
    }

    return $catalog;
}

/**
 * Render the 16:9 player area cleanly for MP4/WebM videos, external YouTube/watch links, or localized placeholders.
 */
function dist_render_tutorial_player_box(array $activeLangData, string $langLabel, string $duration): void
{
    $videoUrl = trim((string) ($activeLangData['video_url'] ?? ''));
    $title    = (string) ($activeLangData['title'] ?? '');
    $desc     = (string) ($activeLangData['desc'] ?? '');
    ?>
    <div class="tutorial-player" data-tut-player>
      <?php if ($videoUrl !== '' && dist_is_direct_video_file($videoUrl)): ?>
        <video controls playsinline preload="metadata" src="<?= e($videoUrl) ?>"></video>
      <?php else: ?>
        <div class="tutorial-placeholder">
          <span class="badge <?= $videoUrl !== '' ? 'badge-approved' : 'badge-pending' ?>" data-tut-lang-badge><?= e($langLabel) ?> Video</span>
          <strong data-tut-player-title><?= e($title) ?></strong>
          <small data-tut-player-desc><?= e($desc) ?></small>
          <?php if ($videoUrl !== ''): ?>
            <a class="btn btn-primary btn-sm" href="<?= e($videoUrl) ?>" target="_blank" rel="noopener noreferrer">Watch Video ↗</a>
          <?php else: ?>
            <small>Duration: <?= e($duration) ?> · Mobile-friendly 16:9 player</small>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
}

/**
 * Render an inline, collapsible Help & Tutorial Video bar below a dashboard/form section.
 * Supports English (en), Hindi (hi), and Marathi (mr) selection before watching.
 */
function dist_render_section_tutorial(string $subjectKey, string $defaultLang = 'en'): void
{
    $catalog = dist_tutorial_catalog();
    if (!isset($catalog[$subjectKey])) {
        return;
    }
    $item = $catalog[$subjectKey];
    $langs = $item['langs'];
    if (!isset($langs[$defaultLang])) {
        $defaultLang = 'en';
    }
    $active = $langs[$defaultLang];
    $langLabels = ['en' => 'English', 'hi' => 'हिन्दी', 'mr' => 'मराठी'];
    ?>
    <details class="section-tutorial" data-tutorial-widget>
      <summary>
        <span>🎥 Tutorial Video: <strong><?= e((string) $active['title']) ?></strong></span>
        <span class="badge">EN / हिं / म · <?= e((string) $item['duration']) ?></span>
      </summary>
      <div class="section-tutorial-body">
        <div class="tutorial-lang-bar" role="group" aria-label="Select tutorial video language">
          <span class="hint" style="margin:0">Select Language:</span>
          <?php foreach ($langLabels as $code => $label): ?>
            <?php $lData = $langs[$code]; ?>
            <button type="button"
                    class="btn btn-sm <?= $code === $defaultLang ? 'btn-primary' : 'btn-light' ?>"
                    data-tut-lang="<?= e($code) ?>"
                    data-tut-title="<?= e((string) $lData['title']) ?>"
                    data-tut-desc="<?= e((string) $lData['desc']) ?>"
                    data-tut-video="<?= e((string) $lData['video_url']) ?>"
                    data-tut-duration="<?= e((string) $item['duration']) ?>"
                    aria-pressed="<?= $code === $defaultLang ? 'true' : 'false' ?>">
              <?= e($label) ?>
            </button>
          <?php endforeach; ?>
        </div>

        <?php dist_render_tutorial_player_box($active, $langLabels[$defaultLang], (string) $item['duration']); ?>
      </div>
    </details>
    <?php
}
