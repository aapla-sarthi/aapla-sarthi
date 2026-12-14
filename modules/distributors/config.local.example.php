<?php
/**
 * Local Team E configuration template.
 *
 * Copy to modules/distributors/config.local.php (git-ignored) if your local
 * MySQL, mail, or app settings differ from the defaults.
 * Once Team G merges config/db.php and config/mail.php into main, central
 * config files take precedence for DB and SMTP settings.
 */
declare(strict_types=1);

return [
    // 'development' enables explicit local testing helpers (such as logging
    // activation links locally when SMTP is not configured). Use 'production'
    // on staging/cPanel.
    'app_env' => 'development',

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'aapla_sarthi',
        'user' => 'root',
        'pass' => '',
    ],

    // Provisional commission defaults aligned with confirmed Team E / Team F update:
    // Distributor = 10%, Authorised Vendor = 20%.
    // When commission_rules rows exist in MySQL, database values override these fallbacks.
    'commission' => [
        'distributor_vendor_registration_percent' => '10.00',
        'distributor_member_registration_percent' => '10.00',
        'vendor_member_registration_percent'      => '20.00',
        'allow_payout_mutation_by_admin_only'     => true,
    ],

    'mail' => [
        'admin_email' => 'aaplasarthi@gmail.com',
        'from_email'  => 'no-reply@aaplasarthi.in',
        'from_name'   => 'Aapla Sarthi Distributor Portal',
        // 'log' writes safe non-secret notification summaries to PHP error_log / dev log.
        // Use 'mail' or central config/mail.php SMTP in staging/cPanel.
        'transport'   => 'log',
    ],
];
