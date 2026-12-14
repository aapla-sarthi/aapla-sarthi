<?php
/**
 * Local configuration template for the ASP module (Team C).
 * Copy to config.local.php for ASP-specific mail settings.
 * Never commit config.local.php.
 */
return [
    'mail' => [
        // Configured support email that receives new ASP application alerts.
        'support_email' => 'support.aaplasarthi@gmail.com',
        'from_email'    => 'no-reply@aaplasarthi.in',
        'from_name'     => 'Aapla Sarthi ASP Portal',
        // Transport: 'mail' (PHP mail()), 'smtp' (built-in SMTP client), or 'log' (local dev log only)
        'transport'     => 'log',
        'smtp' => [
            'host'       => '',
            'port'       => 587,
            'encryption' => 'tls', // 'tls', 'ssl', or ''
            'username'   => '',
            'password'   => '',
            'timeout'    => 10,
        ],
    ],
];
