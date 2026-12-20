<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/workflow/notification_worker.php';

try {
    $worker = D\approved_discount_notification_worker();
    if ($worker === null) {
        fwrite(STDERR, "Discount notifications are disabled pending approved infrastructure and policy.\n");
        exit(69);
    }
    $limit = $argc === 2 ? filter_var($argv[1], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
    if ($limit === false) {
        fwrite(STDERR, "Pass an approved positive batch size.\n");
        exit(64);
    }
    $counts = $worker->run($limit);
    echo json_encode($counts, JSON_THROW_ON_ERROR), "\n";
    exit(empty($counts['unavailable']) && empty($counts['unknown']) ? 0 : 75);
} catch (Throwable) {
    fwrite(STDERR, "Discount notification worker unavailable. Confirm attempt history before retrying.\n");
    exit(75);
}
