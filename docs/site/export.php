<?php

declare(strict_types=1);

// The documentation site as static files, for GitHub Pages (.github/workflows/docs.yml):
//
//     php docs/site/export.php <out-dir> [--base=/lyn]
//
// Renders the home page, every docs/*.md and the not-found page (404.html, which GitHub Pages serves for any
// missing URL), and copies public/ and the browser runtime. --base is the path the site is served under: every
// link starts with it. Pages are written as name.html: GitHub Pages serves them at /name, the URLs the site links to.

require __DIR__ . '/../../src/Autoloader.php';
\Lyn\Autoloader::register();

use Lyn\Http\App;
use Lyn\Integration\Islands;
use Lyn\Project;

$out = $argv[1] ?? '';
$base = '';
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--base=')) {
        $base = rtrim(substr($arg, 7), '/');
    }
}
if ($out === '' || str_starts_with($out, '--') || ($base !== '' && $base[0] !== '/')) {
    fwrite(STDERR, "Usage: php docs/site/export.php <out-dir> [--base=/path]\n");
    exit(2);
}

$repo = dirname(__DIR__, 2);
$_SERVER['DOCUMENT_ROOT'] = __DIR__ . '/public'; // where the site finds the repository (see repoRoot())
putenv("LYN_DOCS_BASE={$base}");
$app = new App(Project::fromConfigFile(__DIR__ . '/lyn.json'), "{$base}/_lyn/rpc", "{$base}/_lyn/lyn.js");

$pages = ['/' => 'index.html', '/missing-page' => '404.html'];
foreach (glob("{$repo}/docs/*.md") ?: [] as $md) {
    $slug = basename($md, '.md');
    if ($slug !== 'README') {
        $pages["/{$slug}"] = "{$slug}.html";
    }
}

$write = static function (string $path, string $content) use ($out): void {
    $file = "{$out}/{$path}";
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $content);
};

$parts = [];
foreach ($pages as $uri => $file) {
    $response = $app->handle('GET', $uri);
    if ($response->status !== ($file === '404.html' ? 404 : 200)) {
        fwrite(STDERR, "{$uri}: status {$response->status}\n");
        exit(1);
    }
    // The runtime's parts are files of their own here: a static host doesn't look at ?part=
    $html = (string) preg_replace_callback('~(/_lyn/lyn)\.js\?part=([a-z]+)&amp;~', static function (array $m) use (&$parts): string {
        $parts[$m[2]] = true;
        return "{$m[1]}.{$m[2]}.js?";
    }, $response->body);
    if (str_contains($html, $repo)) {
        fwrite(STDERR, "{$uri}: the page shows a path of this machine\n");
        exit(1);
    }
    $write($file, $html);
}

$write('_lyn/lyn.js', Islands::runtimeSource());
foreach (array_keys($parts) as $part) {
    $write("_lyn/lyn.{$part}.js", Islands::runtimeSource($part));
}
foreach (glob(__DIR__ . '/public/*') ?: [] as $asset) {
    if (is_file($asset) && !str_ends_with($asset, '.php')) {
        $write(basename($asset), (string) file_get_contents($asset));
    }
}
$write('.nojekyll', ''); // serve _lyn/ as it is

echo count($pages) . " pages and the runtime written to {$out}/" . ($base !== '' ? " (served under {$base}/)" : '') . "\n";
