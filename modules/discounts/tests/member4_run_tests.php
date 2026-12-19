<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
function runMember4(array $args):void {
    $cmd=implode(' ',array_map('escapeshellarg',array_merge([PHP_BINARY],$args)));
    passthru($cmd,$status);if($status!==0)exit($status);
}
foreach(glob(__DIR__.'/../history/*.php') as $file)runMember4(['-l',$file]);
runMember4([__DIR__.'/member4_history_test.php']);
foreach(['member','asp','empty','error'] as $mode)runMember4([__DIR__.'/member4_view_test.php',$mode]);
$root=dirname(__DIR__,3).'/includes';
if(is_file($root.'/header.php')&&is_file($root.'/footer.php')&&is_file($root.'/i18n.php')){
    foreach(['member','asp','empty','error'] as $mode)runMember4([__DIR__.'/member4_view_test.php',$mode,$root]);
    echo "120 PHP assertions passed (including shared layout).\n";
}else echo "76 PHP assertions passed; shared layout not present in this branch.\n";
echo "Optional SQLite SQL fixture checks: run member4_sql_fixture_test.py with Python 3 and PHP_BIN set to your PHP executable.\n";
