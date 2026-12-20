<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use Throwable;

require_once __DIR__ . '/notification_contracts.php';

/** Central SMTP delivery and log recording for an already reserved discount event. */
final readonly class SharedDiscountMailTransport implements DiscountMailTransport
{
    public function __construct(private PDO $pdo) {}

    public static function configured(): bool
    {
        try {
            require_once dirname(__DIR__, 3) . '/config/mail.php';
            $config = \mail_config();
            return \is_mail_configured() && $config['mailer'] === 'smtp'
                && in_array($config['encryption'], ['tls', 'ssl'], true)
                && preg_match('/\A[A-Za-z0-9.-]+\z/', $config['host']) === 1
                && $config['port'] >= 1 && $config['port'] <= 65535
                && ($config['username'] === '') === ($config['password'] === '')
                && filter_var($config['from']['address'], FILTER_VALIDATE_EMAIL) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    public function deliver(DiscountMailMessage $message): DiscountMailOutcome
    {
        $GLOBALS['aapla_last_email_log_id'] = null;
        try {
            if ($this->pdo->inTransaction() || !self::configured()) {
                return DiscountMailOutcome::NotSent;
            }
            $root = dirname(__DIR__, 3);
            require_once $root . '/modules/notifications/includes/notifications_lib.php';
        } catch (Throwable) {
            return DiscountMailOutcome::NotSent;
        }
        try {
            // The central sender's false result does not distinguish pre-send failure from an uncertain handoff.
            return \send_logged_email($this->pdo, $message->recipient, '', $message->subject, $message->body, $message->emailType)
                ? DiscountMailOutcome::Sent : DiscountMailOutcome::Unknown;
        } catch (Throwable) {
            return DiscountMailOutcome::Unknown;
        }
    }
}
