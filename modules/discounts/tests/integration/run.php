<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts\Tests;

use Throwable;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('DISCOUNT_CLI_TESTS', true);
$root = dirname(__DIR__, 2) . '/workflow';
require_once $root . '/submission.php';
require_once $root . '/reminders.php';
require_once __DIR__ . '/doubles.php';

$failed = 0;
$checks = 0;
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

// Safe diagnostics for CLI and CI. Never serialise arbitrary values, keys or exceptions.
function diagnostic(mixed $value): string
{
    if (is_array($value)) {
        return 'array(' . count($value) . ')';
    }
    if (is_bool($value) || $value === null) {
        return var_export($value, true);
    }
    return gettype($value) . ' [redacted]';
}

function expect(string $label, mixed $expected, mixed $actual): void
{
    global $failed, $checks;
    $checks++;
    if ($expected === $actual) {
        echo "PASS $label\n";
        return;
    }
    $failed++;
    $source = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
    echo "FAIL $label expected=", diagnostic($expected), " actual=", diagnostic($actual),
        ' at ', basename($source['file']), ':', $source['line'], "\n";
}

function expectThrow(string $label, string $type, callable $operation): void
{
    try {
        $operation();
        $actual = 'no exception';
    } catch (Throwable $error) {
        $actual = $error::class;
    }
    expect($label, $type, $actual);
}

foreach ([
    'unit' => 'unit.php',
    'isolated integration' => 'workflow.php',
    'Member 2 adapter' => 'member2_bridge.php',
] as $group => $script) {
    echo "\n$group\n";
    $startCount = $checks;
    $startErrors = $failed;
    try {
        (static function (string $file): void {
            require $file;
        })(__DIR__ . '/' . $script);
    } catch (Throwable $error) {
        expect('suite completed at ' . basename($error->getFile()) . ':' . $error->getLine(), true, false);
    }
    if ($checks === $startCount) {
        expect('suite contains assertions', true, false);
    }
    printf("%s: %d checks, %d failed\n", $group, $checks - $startCount, $failed - $startErrors);
}
restore_error_handler();
printf("\nTotal: %d passed, %d failed\n", $checks - $failed, $failed);
exit($failed === 0 ? 0 : 1);
