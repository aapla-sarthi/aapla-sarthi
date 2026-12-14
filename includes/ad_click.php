<?php
/**
 * Advertisement click tracker (Team A)
 *
 * Every ad shown by includes/ad_slider.php links here:  includes/ad_click.php?id=12
 *  1. Looks up the ad (must be active and inside its start/end dates).
 *  2. Adds 1 to advertisements.click_count, counted at most once per visitor
 *     per ad every 30 minutes, so refreshing or double-clicking doesn't inflate it.
 *  3. Redirects to the ad's destination_url.
 *
 * Only http(s) links or links inside this website are followed (no javascript:,
 * data: or //other-host links), so this can't be abused as an open redirect to
 * anything Admin did not save.
 */

declare(strict_types=1);

require_once __DIR__ . '/ad_slider.php';   // as_db()

$home = '../modules/home/index.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    header('Location: ' . $home, true, 302);
    exit;
}

$pdo = as_db();
if (!$pdo) {
    header('Location: ' . $home, true, 302);
    exit;
}

$target = null;
try {
    $stmt = $pdo->prepare(
        'SELECT destination_url FROM advertisements
          WHERE id = ? AND is_active = 1
            AND (start_date IS NULL OR start_date <= NOW())
            AND (end_date   IS NULL OR end_date   >= NOW())
          LIMIT 1'
    );
    $stmt->execute([$id]);
    $url = trim((string) $stmt->fetchColumn());

    if ($url !== '') {
        if (preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
            $target = $url;                                   // external site
        } elseif (preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%?=&\#+]*$#', $url)) {
            $target = '..' . $url;                            // page inside this website (works on XAMPP subfolder and cPanel root)
        }
    }

    if ($target !== null) {
        $cookie = 'as_adc_' . $id;
        $isBot  = (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
        if (!$isBot && !isset($_COOKIE[$cookie])) {
            $pdo->prepare('UPDATE advertisements SET click_count = click_count + 1 WHERE id = ?')->execute([$id]);
            setcookie($cookie, '1', [
                'expires'  => time() + 30 * 60,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
} catch (Throwable $ex) {
    error_log('[Team A ads] Click tracking failed for ad ' . $id . ': ' . $ex->getMessage());
}

header('Cache-Control: no-store');
header('Location: ' . ($target ?? $home), true, 302);
exit;
