<?php
declare(strict_types=1);

use AaplaSarthi\Discounts as D;

ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
try {
    require_once __DIR__ . '/../../../config/auth.php';
    ini_set('display_errors', '0');
    header('Referrer-Policy: no-referrer');
    prevent_direct_file_access(__FILE__);
    require_role('admin', app_url('modules/admin/login.php'));
    require_once __DIR__ . '/admin_review.php';
    require_once __DIR__ . '/../storage/admin_actions.php';
    require_once __DIR__ . '/../history/history_service.php';
    $dashboard = $loadDashboard ?? false;
    $page = $dashboard ? 1 : filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range'=>1,'max_range'=>999999]]);
    $reference = $dashboard ? '' : ($_GET['reference'] ?? '');
    if (!$page || !is_string($reference) || ($reference !== '' && !D\discount_storage_reference($reference))) {
        throw new InvalidArgumentException();
    }
    $reviewWriter = !empty($loadReviewActions) ? D\approved_discount_admin_write_evidence() : null;
    $reviewStorage = D\approved_discount_dependencies()->evidence;
    $reminderRules = null;
    if (!empty($loadReminders)) {
        require_once __DIR__ . '/notification_worker.php';
        $reminderRules = D\approved_discount_notification_worker()?->reminderPreviewRules();
    }
    $pdo = get_db_connection();
    [$records, $hasMore, $notifications, $reminderHistory, $counts] = D\discount_admin_data(
        $pdo, $page, $reference, $loadReminders ?? false, $reviewStorage, $reminderRules,
        dashboard: $dashboard,
        writer: $reviewWriter
    );
} catch (D\SubmissionRejected) {
    http_response_code(403);
    exit('Administrator access required.');
} catch (InvalidArgumentException) {
    http_response_code(400);
    exit('Check the purchase reference and page number.');
} catch (Throwable) {
    http_response_code(503);
    exit('Discount records are temporarily unavailable. Please try again later.');
}

function h(string|int|float|null $value): string
{
    return D\History\h($value);
}

function money(string|int|null $value): string
{
    return D\History\displayMoney($value);
}

function discount_page_controls(int $page, bool $more, string $reference, int $count): void
{
    $url = static fn(int $number): string => '?' . http_build_query(['page'=>$number,'reference'=>$reference]);
    ?>
    <section style="margin:1rem 0;overflow-wrap:anywhere" aria-label="Purchase navigation">
        <form method="get" style="display:flex;gap:.65rem;flex-wrap:wrap;align-items:center">
            <label>Exact purchase reference
                <input name="reference" maxlength="100" value="<?= h($reference) ?>" style="max-width:100%;padding:.5rem">
            </label>
            <button type="submit" style="padding:.5rem 1rem">Find purchase</button>
            <a href="?page=1">Reset</a>
            <?php if ($page > 1): ?><a href="<?= h($url($page-1)) ?>">Previous</a><?php endif; ?>
            <?php if ($more): ?><a href="<?= h($url($page+1)) ?>">Next</a><?php endif; ?>
        </form>
        <p style="margin-top:.65rem">Page <?= $page ?> · <?= $count ?> purchases. Search above across all records.
            Filters below apply to this page.</p>
        <?php if (!$count): ?><p role="status">No purchases found on this page.</p><?php endif; ?>
    </section>
    <?php
}
