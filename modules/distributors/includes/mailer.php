<?php
/**
 * Safe notification & logged email helper for Team E (§14, §18).
 *
 * Supports:
 *   - Central PHPMailer SMTP configuration (config/mail.php + includes/PHPMailer/src/)
 *   - Central Admin-managed email templates (modules/admin/includes/email_templates_lib.php)
 *   - Email delivery auditing to email_logs when available
 *   - Local development log fallback without leaking tokens in non-dev environments
 */
declare(strict_types=1);

/**
 * Resolve the Admin recipient email from central env, website_settings, or local config.
 */
function dist_resolve_admin_email(?PDO $pdo = null, ?SchemaAdapter $schema = null): string
{
    $envAdmin = function_exists('env_value')
        ? trim((string) env_value('MAIL_ADMIN_ADDRESS', ''))
        : trim((string) (getenv('MAIL_ADMIN_ADDRESS') ?: getenv('AAPLA_ADMIN_EMAIL') ?: ''));
    if ($envAdmin !== '' && filter_var($envAdmin, FILTER_VALIDATE_EMAIL) !== false) {
        return $envAdmin;
    }

    if ($pdo !== null && $schema !== null && $schema->hasTable('website_settings')) {
        try {
            $stmt = $pdo->query(
                "SELECT setting_value FROM website_settings
                 WHERE setting_key IN ('admin_email', 'support_email')
                 ORDER BY FIELD(setting_key, 'admin_email', 'support_email')
                 LIMIT 2"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $val) {
                $candidate = trim((string) $val);
                if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                    return $candidate;
                }
            }
        } catch (Throwable $e) {
            error_log('[aapla-distributors mail] website_settings lookup failed: ' . $e->getMessage());