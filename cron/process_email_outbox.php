<?php
/**
 * cPanel Cron Entrypoint: Process Pending Email Outbox Jobs.
 *
 * Example cPanel cron (every 2 minutes):
 *   (every 2 min) /usr/local/bin/php /home/<user>/public_html/cron/process_email_outbox.php >/dev/null 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/app.php';
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/email/EmailService.php';

$pdo = get_db_connection();
$result = \AaplaSarthi\Email\EmailService::processPendingOutbox($pdo, 50);
echo json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL;
