<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

require_once __DIR__ . '/notification_contracts.php';

/** Reuses the shared SMTP config and bundled PHPMailer with delivery state separated from preparation. */
final class SharedDiscountMailTransport implements DiscountMailTransport
{
    public function deliver(DiscountMailMessage $message): DiscountMailOutcome
    {
        try {
            $root = dirname(__DIR__, 3);
            require_once $root . '/config/mail.php';
            $config = \mail_config();
            if (!\is_mail_configured() || ($config['mailer'] ?? null) !== 'smtp'
                || !in_array($config['encryption'], ['tls', 'ssl'], true)
                || preg_match('/\A[A-Za-z0-9.-]+\z/', $config['host']) !== 1
                || $config['port'] < 1 || $config['port'] > 65535
                || ($config['username'] === '') !== ($config['password'] === '')) {
                return DiscountMailOutcome::NotSent;
            }
            foreach (['Exception', 'SMTP', 'PHPMailer'] as $file) {
                require_once $root . '/includes/PHPMailer/src/' . $file . '.php';
            }
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->SMTPDebug = 0;
            $mail->Host = $config['host'];
            $mail->Port = $config['port'];
            $mail->SMTPSecure = $config['encryption'];
            $mail->SMTPAuth = $config['username'] !== '';
            $mail->Username = $config['username'];
            $mail->Password = $config['password'];
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            if (!$mail->setFrom($config['from']['address'], $config['from']['name'])
                || !$mail->addAddress($message->recipient)) {
                return DiscountMailOutcome::NotSent;
            }
            $mail->Subject = $message->subject;
            $mail->Body = $message->body;
            if (!$mail->preSend()) {
                return DiscountMailOutcome::NotSent;
            }
        } catch (Throwable) {
            return DiscountMailOutcome::NotSent;
        }
        try {
            return $mail->postSend() ? DiscountMailOutcome::Sent : DiscountMailOutcome::Unknown;
        } catch (Throwable) {
            return DiscountMailOutcome::Unknown;
        }
    }
}
