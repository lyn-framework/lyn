<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Autoloader.php';
\Lyn\Autoloader::register();

require_once __DIR__ . '/Assert.php';
require_once __DIR__ . '/CompilerTest.php';
require_once __DIR__ . '/RuntimeTest.php';
require_once __DIR__ . '/BuildCliTest.php';
require_once __DIR__ . '/JsRuntimeTest.php';
require_once __DIR__ . '/ServerFunctionTest.php';
require_once __DIR__ . '/ParityTest.php';
require_once __DIR__ . '/DiagnosticsTest.php';
require_once __DIR__ . '/JsIslandTest.php';
require_once __DIR__ . '/ProjectTest.php';
require_once __DIR__ . '/IntegrationTest.php';
require_once __DIR__ . '/RoutingTest.php';
require_once __DIR__ . '/EndpointTest.php';
require_once __DIR__ . '/HmrTest.php';
require_once __DIR__ . '/HmrPushTest.php';
require_once __DIR__ . '/BrowserFunctionsTest.php';

use Lyn\Tests\Assert;
use Lyn\Tests\BuildCliTest;
use Lyn\Tests\CompilerTest;
use Lyn\Tests\DiagnosticsTest;
use Lyn\Tests\IntegrationTest;
use Lyn\Tests\RoutingTest;
use Lyn\Tests\EndpointTest;
use Lyn\Tests\HmrTest;
use Lyn\Tests\HmrPushTest;
use Lyn\Tests\BrowserFunctionsTest;
use Lyn\Tests\JsIslandTest;
use Lyn\Tests\JsRuntimeTest;
use Lyn\Tests\ParityTest;
use Lyn\Tests\ProjectTest;
use Lyn\Tests\RuntimeTest;
use Lyn\Tests\ServerFunctionTest;

$suites = [
    new CompilerTest(),
    new RuntimeTest(),
    new BuildCliTest(),
    new JsRuntimeTest(),
    new ServerFunctionTest(),
    new ParityTest(),
    new DiagnosticsTest(),
    new JsIslandTest(),
    new ProjectTest(),
    new IntegrationTest(),
    new RoutingTest(),
    new EndpointTest(),
    new HmrTest(),
    new HmrPushTest(),
    new BrowserFunctionsTest(),
];

$failed = 0;
foreach ($suites as $suite) {
    $name = $suite::class;
    try {
        $suite->run();
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
    }
}

echo "\nAssertions: " . Assert::$assertions . "\n";
exit($failed > 0 ? 1 : 0);
