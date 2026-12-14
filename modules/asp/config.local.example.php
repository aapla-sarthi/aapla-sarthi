<?php
/**
 * Optional local ASP recipient override.
 * SMTP settings come from Team G's shared root .env configuration.
 * Never commit config.local.php.
 */
return [
    'mail' => [
        // Optional recipient override; otherwise shared settings are used.
        'support_email' => '',
    ],
];
