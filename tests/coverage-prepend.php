<?php

declare(strict_types=1);

// Runs a PHP script the tests start on their own (Assert::phpCommand()) when tests/coverage.php runs them under
// phpdbg: `phpdbg -qrr coverage-prepend.php script.php args...` records the lines of src/ the script runs, for
// the report. phpdbg skips this after an exit(), so only scripts that end normally count.
phpdbg_start_oplog();
register_shutdown_function(static function (): void {
    $src = dirname(__DIR__) . '/src/';
    $keep = static fn(array $byFile): array => array_filter($byFile, static fn(string $f): bool => str_starts_with($f, $src), ARRAY_FILTER_USE_KEY);
    $ran = $keep(phpdbg_end_oplog() ?? []);
    file_put_contents(
        getenv('LYN_PHP_COVERAGE') . '/sub-' . getmypid() . '-' . hrtime(true) . '.json',
        json_encode(['ran' => $ran, 'executable' => $keep(phpdbg_get_executable())]),
    );
    // Saved: tests/coverage-run.sh now takes a crash as phpdbg shuts down for the normal end it is
    touch((string) getenv('LYN_COVERAGE_DONE'));
});

$script = $argv[1];
array_shift($argv);
$_SERVER['argv'] = $argv;
$argc = count($argv);
require $script;
