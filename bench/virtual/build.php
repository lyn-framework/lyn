<?php

declare(strict_types=1);

// Builds the virtual list page: php build.php [outDir] (default: dist/ next to this file).

require __DIR__ . '/../../src/Autoloader.php';
\Lyn\Autoloader::register();

$out = $argv[1] ?? __DIR__ . '/dist';
$artifacts = \Lyn\Lyn::build(__DIR__ . '/Virtual.lyn', $out, 'Virtual', [], 'Lyn virtual list');

$css = <<<'CSS'
body { margin: 0; font: 14px system-ui, sans-serif; color: #1c1e24; }
.bar { display: flex; gap: 8px; align-items: center; padding: 8px 12px; border-bottom: 1px solid #e3e5ea; }
.viewport { height: 612px; overflow-y: auto; position: relative; }
.spacer { position: relative; }
.rows { position: absolute; left: 0; right: 0; top: 0; }
.row { height: 36px; box-sizing: border-box; display: flex; gap: 10px; align-items: center; padding: 0 12px; border-bottom: 1px solid #f0f1f4; }
.row.high { background: #fff8e6; }
.row.picked { background: #eef0ff; }
.id { width: 70px; color: #5d6270; font-variant-numeric: tabular-nums; }
.title { width: 180px; }
.badge { font-size: 11px; padding: 1px 6px; border-radius: 8px; background: #e6f4ea; }
.badge.hot { background: #fde8e8; }
.tags { display: flex; gap: 4px; flex: 1; }
.tag { font-size: 11px; padding: 1px 6px; border-radius: 4px; background: #f3f4f7; }
.meter { width: 100px; height: 6px; background: #f0f1f4; border-radius: 3px; overflow: hidden; }
.fill { display: block; height: 100%; background: #4f46e5; }
CSS;

$html = (string) file_get_contents($artifacts['html']);
$html = str_replace('</head>', "<style>\n{$css}\n</style>\n</head>", $html);
file_put_contents($artifacts['html'], $html);

echo "Built into {$out}\n";
