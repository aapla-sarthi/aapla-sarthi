<?php
declare(strict_types=1);
require_once __DIR__.'/../../../config/auth.php';
ini_set('display_errors', '0');
require_once __DIR__.'/../../../config/db.php';
require_once __DIR__.'/history_service.php';
require_once __DIR__.'/../workflow/activation.php';
use function AaplaSarthi\Discounts\History\{filters,loadHistory,h,displayMoney};
use AaplaSarthi\Discounts\History\HistoryDenied;
use const AaplaSarthi\Discounts\History\{STATUSES,REVIEWS};
require_role(['member','asp']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit;
}
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$role=current_user_role();$result=null;$error=null;$f=filters([]);
try {
    $f=filters($_GET);
    $withClearance=\AaplaSarthi\Discounts\discount_activation_ready('reporting');
    $result=loadHistory(get_db_connection(),(string)$role,current_user_id(),$f,$withClearance);
} catch(HistoryDenied $e){http_response_code(403);$error='Discount history is not available for this account.';}
catch(InvalidArgumentException $e){http_response_code(400);$error='Please check your filter values and try again.';}
catch(Throwable $e){http_response_code(503);error_log('[Discount history] '.get_class($e));$error='Discount history is temporarily unavailable. Please try again later.';}
$css=app_url('modules/discounts/history/history.css');
$self=app_url('modules/discounts/history/index.php');
$periods=['all'=>'All dates','today'=>'Today','week'=>'This week','month'=>'This month','custom'=>'Custom range'];
$summary=$result['summary']??null;
// Reuse the shared layout when present.
$layoutRoot=dirname(__DIR__,3).'/includes';
$useSharedLayout=is_file($layoutRoot.'/header.php') && is_file($layoutRoot.'/footer.php') && is_file($layoutRoot.'/i18n.php');
if (isset($_GET['lang']) && (!is_string($_GET['lang']) || !in_array($_GET['lang'],['en','mr','hi'],true))) unset($_GET['lang']);
require __DIR__.'/history_view.php';
