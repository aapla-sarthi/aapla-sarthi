<?php
/**
 * Aapla Sarthi - Email / SMTP Configuration
 *
 * Holds reusable SMTP configuration read from environment variables.
 * Do NOT hardcode SMTP passwords or send emails from this file.
 */

declare(strict_types=1);

require_once __DIR__ . '/app.php';
prevent_direct_file_access(__FILE__);

if (!defined('AAPLA_GENERAL_EMAIL')) {
    $envGeneral = trim((string) (env_value('GENERAL_EMAIL') ?: env_value('MAIL_ADMIN_ADDRESS', 'aaplasarthi@gmail.com')));
    define(
        'AAPLA_GENERAL_EMAIL',
        filter_var($envGeneral, FILTER_VALIDATE_EMAIL) !== false ? $envGeneral : 'aaplasarthi@gmail.com'
    );
}

if (!defined('AAPLA_SUPPORT_EMAIL')) {
    $envSupport = trim((string) env_value('SUPPORT_EMAIL', 'support.aaplasarthi@gmail.com'));
    define(
        'AAPLA_SUPPORT_EMAIL',
        filter_var($envSupport, FILTER_VALIDATE_EMAIL) !== false ? $envSupport : 'support.aaplasarthi@gmail.com'
    );
}

if (!function_exists('mail_config')) {
    /**
     * Return SMTP mail settings and central destination addresses.
     * Supports both SMTP_* and legacy MAIL_* environment variable names.
     */
    function mail_config(?string $key = null, mixed $default = null): mixed
    {
        static $config = null;

        if ($config === null) {
            $portRaw = (string) (env_value('SMTP_PORT') ?: env_value('MAIL_PORT', ''));
            $port = ($portRaw !== '' && is_numeric($portRaw)) ? (int) $portRaw : null;

            $encryption = strtolower((string) (env_value('SMTP_ENCRYPTION') ?: env_value('MAIL_ENCRYPTION', 'tls')));
            if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
                $encryption = 'tls';
            }

            $fromAddress = trim((string) (env_value('SMTP_FROM_EMAIL') ?: env_value('MAIL_FROM_ADDRESS', '')));
            $fromName = trim((string) (env_value('SMTP_FROM_NAME') ?: env_value('MAIL_FROM_NAME', (string) app_config('name', 'Aapla Sarthi'))));

            $config = [
                'mailer'        => (string) env_value('MAIL_MAILER', 'smtp'),
                'host'          => trim((string) (env_value('SMTP_HOST') ?: env_value('MAIL_HOST', ''))),
                'port'          => $port,
                'username'      => trim((string) (env_value('SMTP_USERNAME') ?: env_value('MAIL_USERNAME', ''))),
                'password'      => (string) (env_value('SMTP_PASSWORD') ?? env_value('MAIL_PASSWORD', '') ?? ''),
                'encryption'    => $encryption,
                'general_email' => AAPLA_GENERAL_EMAIL,
                'support_email' => AAPLA_SUPPORT_EMAIL,
                'from' => [
                    'address' => $fromAddress,
                    'name'    => $fromName !== '' ? $fromName : 'Aapla Sarthi',
                ],
            ];
        }

        if ($key === null) {
            return $config;
        }

        $segments = explode('.', $key);
        $current = $config;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }
}

if (!function_exists('mail_recipient_for_purpose')) {
    /**
     * Central email router (Requirements 8 & 9):
     * - 'support' routes strictly to support.aaplasarthi@gmail.com (SUPPORT_EMAIL)
     * - all other purposes route to aaplasarthi@gmail.com (GENERAL_EMAIL)
     */
    function mail_recipient_for_purpose(string $purpose = 'general'): string
    {
        return strtolower(trim($purpose)) === 'support'
            ? (string) mail_config('support_email', 'support.aaplasarthi@gmail.com')
            : (string) mail_config('general_email', 'aaplasarthi@gmail.com');
    }
}

if (!function_exists('is_mail_configured')) {
    /**
     * Check whether the minimum SMTP configuration values are available.
     */
    function is_mail_configured(): bool
    {
        $cfg = mail_config();
        return $cfg['host'] !== ''
            && $cfg['port'] !== null
            && $cfg['from']['address'] !== '';
    }
}

return mail_config();