<?php

declare(strict_types=1);

/*
 * Minimal test runner, so the project needs no Composer or PHPUnit on the VPS.
 * Each tests/*Test.php returns an array of test name => closure. A test fails
 * when it throws. Usage: php tests/run.php [filter]
 */

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false; // silenced with @ on purpose
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require dirname(__DIR__) . '/src/autoload.php';
require __DIR__ . '/support.php';

// Expected failures (no dataset, broken limiter) are logged by the code under test; keep them out of the report.
ini_set('error_log', temp_dir() . '/error.log');

$filter = $argv[1] ?? '';
$passed = 0;
$failed = [];
$started = microtime(true);

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    $tests = require $file;
    foreach ($tests as $name => $test) {
        $fullName = basename($file, '.php') . ' › ' . $name;
        if ($filter !== '' && stripos($fullName, $filter) === false) {
            continue;
        }
        try {
            $test();
            $passed++;
        } catch (Throwable $e) {
            $failed[] = "$fullName\n    " . $e::class . ': ' . str_replace("\n", "\n    ", $e->getMessage())
                . "\n    at " . $e->getFile() . ':' . $e->getLine();
        }
    }
}

cleanup_temp_dirs();

foreach ($failed as $failure) {
    echo "FAIL $failure\n\n";
}
printf("%d passed, %d failed in %.1fs\n", $passed, count($failed), microtime(true) - $started);
exit($failed === [] ? 0 : 1);
