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

if (!function_exists('mail_config')) {
    /**
     * Return SMTP mail settings or a specific key using dot notation.
     */
    function mail_config(?string $key = null, mixed $default = null): mixed
    {
        static $config = null;

        if ($config === null) {
            $portRaw = env_value('MAIL_PORT', '');
            $port = ($portRaw !== '' && is_numeric($portRaw)) ? (int) $portRaw : null;

            $encryption = strtolower((string) env_value('MAIL_ENCRYPTION', 'tls'));
            if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
                $encryption = 'tls';
            }

            $config = [
                'mailer' => (string) env_value('MAIL_MAILER', 'smtp'),
                'host' => (string) env_value('MAIL_HOST', ''),
                'port' => $port,
                'username' => (string) env_value('MAIL_USERNAME', ''),
                'password' => (string) (env_value('MAIL_PASSWORD', '') ?? ''),
                'encryption' => $encryption,
                'from' => [
                    'address' => (string) env_value('MAIL_FROM_ADDRESS', ''),
                    'name' => (string) env_value('MAIL_FROM_NAME', (string) app_config('name', 'Aapla Sarthi')),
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