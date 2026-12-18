<?php
/**
 * Card plans the Admin can edit: price, renewal price, name, text, benefits, open / closed.
 *
 * Stored in website_settings: the prices in health_card_amount, gold_card_amount,
 * health_card_renewal_amount and gold_card_renewal_amount, everything else as JSON in
 * "card_plan.<type>". Until the Admin saves a plan, the values below are used.
 *
 * Any module can use this file on its own (it needs only a PDO connection):
 *
 *     require_once __DIR__ . '/../admin/includes/card_plans_lib.php';
 *     $plans = card_plans($pdo, 'mr');          // language: en, mr or hi
 *     $plans['health']['price'];                // '120.00'
 *     $plans['gold']['benefits'];               // list of plain-text lines, escape with e()
 *     $plans['gold']['active'];                 // false = closed for new registrations
 */

const CARD_PLANS = [
    'health' => [
        'label' => 'Health Card',
        'price' => '120.00',
        'text'  => [
            'name'        => 'Aapla Suvidha Health Card',
            'savings'     => '₹2,000 – ₹20,000',
            'description' => 'Focused healthcare savings across authorised medical partners displaying the Aapla Sarthi sticker.',
            'benefits'    => ['Authorised Doctor Clinics & OPD Centres', 'Partner Medical Stores & Pharmacies',
                              'Diagnostic Labs, Pathology & Imaging', 'Participating Hospitals & QR-verified Digital PDF'],
        ],
    ],
    'gold' => [
        'label' => 'Gold Card',
        'price' => '200.00',
        'text'  => [
            'name'        => 'Aapla Suvidha Gold Card',
            'savings'     => '₹4,000 – ₹40,000',
            'description' => 'Complete healthcare discounts plus everyday savings across authorised general partner businesses.',
            'benefits'    => ['Includes all Health Card clinic, pharmacy & hospital benefits', 'Kirana, Grocery & Vegetable partner outlets',
                              'Beauty Parlours, Salons, Garages & Car Wash', 'Resorts, lifestyle & general businesses + QR Digital PDF'],
        ],
    ],
];

/** One plan as the Admin saved it: price, renewal_price ('' = same as price), active, text per language. */
function card_plan_load(PDO $pdo, string $type): array
{
    $s = $pdo->prepare('SELECT setting_key, setting_value FROM website_settings WHERE setting_key IN (?, ?, ?)');
    $s->execute(["{$type}_card_amount", "{$type}_card_renewal_amount", "card_plan.{$type}"]);
    $stored = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    $saved = json_decode((string) ($stored["card_plan.{$type}"] ?? ''), true);
    $price = (string) ($stored["{$type}_card_amount"] ?? '');
    return [
        'price'         => $price !== '' ? $price : CARD_PLANS[$type]['price'],
        'renewal_price' => (string) ($stored["{$type}_card_renewal_amount"] ?? ''),
        'active'        => !is_array($saved) || !empty($saved['active']),
        'text'          => (is_array($saved) ? ($saved['text'] ?? []) : []) + ['en' => CARD_PLANS[$type]['text']],
    ];
}

/** All plans for a page in one language. A text not filled in for that language is returned in English. */
function card_plans(PDO $pdo, string $lang = 'en'): array
{
    $out = [];
    foreach (CARD_PLANS as $type => $_) {
        $p = card_plan_load($pdo, $type);
        $out[$type] = [
            'price'         => $p['price'],
            'renewal_price' => $p['renewal_price'] !== '' ? $p['renewal_price'] : $p['price'],
            'active'        => $p['active'],
        ] + array_filter($p['text'][$lang] ?? []) + $p['text']['en'];
    }
    return $out;
}
