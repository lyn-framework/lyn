<?php

declare(strict_types=1);

// Builds the js-framework-benchmark entry: php build.php [outDir] (default: dist/ next to this file).
// The page is rendered once, here; everything after that happens in the browser.

require __DIR__ . '/../../src/Autoloader.php';
\Lyn\Autoloader::register();

$out = $argv[1] ?? __DIR__ . '/dist';
$artifacts = \Lyn\Lyn::build(__DIR__ . '/Main.lyn', $out, 'Main', [], 'Lyn-"keyed"');

// The benchmark's stylesheet, and the table the benchmark drives inside <div id="main">
$html = (string) file_get_contents($artifacts['html']);
$html = str_replace('</head>', "<link href=\"/css/currentStyle.css\" rel=\"stylesheet\"/>\n</head>", $html);
file_put_contents($artifacts['html'], $html);

echo "Built into {$out}\n";
