<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lsp\Analyzer;
use Lyn\Lsp\Server;

final class LspTest
{
    public function run(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_lsp_test_' . bin2hex(random_bytes(4));
        mkdir($tmp . '/ui/Pages', 0777, true);
        mkdir($tmp . '/ui/Components', 0777, true);
        file_put_contents($tmp . '/lyn.json', json_encode([
            'sources' => ['ui' => 'Demo\\Ui'],
            'pages' => 'ui/Pages',
            'cache' => '.lyn-cache',
        ]));

        $badgePath = $tmp . '/ui/Components/Badge.lyn';
        file_put_contents($badgePath, <<<'PHP'
<?php
namespace Demo\Ui\Components;

function Badge(string $label, int $count = 0): mixed
{
    return <span class="badge">{$label}: {$count}</span>;
}
PHP);

        $indexPath = $tmp . '/ui/Pages/Index.lyn';
        $indexSrc = <<<'PHP'
<?php
namespace Demo\Ui\Pages;

use Lyn\Page;
use function Demo\Ui\Components\Badge;

function save_note(string $text): string
{
    return $text;
}

function Index(): mixed
{
    $n = state(1);
    Page::title('Demo');
    return <div><Badge label="Items" count={$n} /><button onClick={() => save_note('hi')}>Go</button></div>;
}
PHP;
        file_put_contents($indexPath, $indexSrc);

        try {
            // 1. URI / Offset helpers
            $indexUri = Analyzer::pathToUri($indexPath);
            Assert::same($indexPath, Analyzer::uriToPath($indexUri), 'pathToUri / uriToPath round-trip');
            Assert::same(null, Analyzer::uriToPath('untitled:1'), 'non-file URI returns null');

            $pos = Analyzer::offsetToPosition("abc\néf", 6);
            Assert::same(1, $pos['line']);
            Assert::same(1, $pos['character'], 'UTF-16 character count after multi-byte char');
            Assert::same(6, Analyzer::positionToOffset("abc\néf", 1, 1), 'positionToOffset round-trip');

            // 2. Full LSP stdio JSON-RPC session over in-memory streams
            $in = fopen('php://memory', 'r+');
            $out = fopen('php://memory', 'r+');
            Assert::true(is_resource($in) && is_resource($out));

            $send = static function (array $msg) use ($in): void {
                Server::writeMessage($in, $msg);
            };

            $send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
            $send(['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => []]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => ['textDocument' => ['uri' => $indexUri, 'languageId' => 'lyn', 'version' => 1, 'text' => $indexSrc]],
            ]);
            // Hover on `state`
            $send([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'textDocument/hover',
                'params' => ['textDocument' => ['uri' => $indexUri], 'position' => ['line' => 13, 'character' => 11]],
            ]);
            // Hover on `Page::title`
            $send([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'textDocument/hover',
                'params' => ['textDocument' => ['uri' => $indexUri], 'position' => ['line' => 14, 'character' => 11]],
            ]);
            // Hover on `<Badge` component across files
            $send([
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'textDocument/hover',
                'params' => ['textDocument' => ['uri' => $indexUri], 'position' => ['line' => 15, 'character' => 19]],
            ]);
            // Go-to-definition on `<Badge`
            $send([
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'textDocument/definition',
                'params' => ['textDocument' => ['uri' => $indexUri], 'position' => ['line' => 15, 'character' => 19]],
            ]);
            // Document symbols
            $send([
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'textDocument/documentSymbol',
                'params' => ['textDocument' => ['uri' => $indexUri]],
            ]);
            // Trigger compile error via didChange (using forbidden async)
            $broken = str_replace('onClick={() =>', 'onClick={async () =>', $indexSrc);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => ['textDocument' => ['uri' => $indexUri, 'version' => 2], 'contentChanges' => [['text' => $broken]]],
            ]);
            // Unknown request returns -32601
            $send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'lyn/unknownMethod', 'params' => []]);
            // Close clears diagnostics
            $send(['jsonrpc' => '2.0', 'method' => 'textDocument/didClose', 'params' => ['textDocument' => ['uri' => $indexUri]]]);
            $send(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'shutdown', 'params' => []]);
            $send(['jsonrpc' => '2.0', 'method' => 'exit']);

            rewind($in);
            $server = new Server(new Analyzer(enablePhpLint: false));
            $exitCode = $server->serve($in, $out);
            Assert::same(0, $exitCode, 'LSP server exits cleanly after shutdown + exit');

            rewind($out);
            $messages = [];
            while (($m = Server::readMessage($out)) !== null) {
                $messages[] = $m;
            }
            fclose($in);
            fclose($out);

            $byId = [];
            $diagUpdates = [];
            foreach ($messages as $m) {
                if (isset($m['id'])) {
                    $byId[$m['id']] = $m;
                } elseif (($m['method'] ?? '') === 'textDocument/publishDiagnostics') {
                    $diagUpdates[] = $m['params']['diagnostics'];
                }
            }

            Assert::same('lyn-lsp', $byId[1]['result']['serverInfo']['name'] ?? null, 'initialize returns serverInfo');
            Assert::same([], $diagUpdates[0] ?? null, 'valid file produces 0 diagnostics');
            Assert::contains('state(mixed $initial)', $byId[2]['result']['contents']['value'] ?? '', 'hover on state()');
            Assert::contains('Page::title', $byId[3]['result']['contents']['value'] ?? '', 'hover on Page::title()');
            Assert::contains('function Badge(string $label', $byId[4]['result']['contents']['value'] ?? '', 'cross-file hover on <Badge>');
            Assert::same(Analyzer::pathToUri((string) realpath($badgePath)), $byId[5]['result']['uri'] ?? null, 'cross-file go-to-definition resolves Badge.lyn');
            Assert::same(3, $byId[5]['result']['range']['start']['line'] ?? -1, 'go-to-definition lands on function Badge line');
            Assert::same(2, count($byId[6]['result'] ?? []), 'documentSymbol finds save_note and Index');
            Assert::true(count($diagUpdates[1] ?? []) === 1, 'didChange publishes CompileError diagnostic');
            Assert::contains('async', $diagUpdates[1][0]['message'] ?? '', 'diagnostic explains async error');
            Assert::same(-32601, $byId[7]['error']['code'] ?? 0, 'unknown method returns -32601');
            Assert::same([], $diagUpdates[2] ?? null, 'didClose clears diagnostics');

            // 3. Context-aware completions
            $analyzer = new Analyzer(enablePhpLint: true);
            $tagItems = $analyzer->completions($indexUri, "<?php\nfunction A(): mixed { return <B", 1, 31);
            $tagLabels = array_column($tagItems, 'label');
            Assert::true(in_array('Badge', $tagLabels, true) && in_array('div', $tagLabels, true), 'JSX tag completions include project components & HTML');

            $propItems = $analyzer->completions($indexUri, "<?php\nnamespace Demo\\Ui\\Pages;\nuse function Demo\\Ui\\Components\\Badge;\nfunction A(): mixed { return <Badge  />; }", 3, 36);
            $propLabels = array_column($propItems, 'label');
            Assert::true(in_array('label', $propLabels, true) && in_array('onClick', $propLabels, true), 'Component prop & event completions work');

            $pageItems = $analyzer->completions($indexUri, "<?php\nPage::", 1, 6);
            Assert::same(['title', 'head', 'path', 'redirect'], array_column($pageItems, 'label'), 'Page:: completions list all 4 reactive methods');

            $genItems = $analyzer->completions($indexUri, "<?php\nfunction A(): mixed { \$x = 1; ", 1, 30);
            $genLabels = array_column($genItems, 'label');
            Assert::true(in_array('call', $genLabels, true) && in_array('live', $genLabels, true) && in_array('array_map', $genLabels, true) && in_array('$x', $genLabels, true), 'General completions include builtins, PHP functions, and local vars');

            // PHP lint error caught when enablePhpLint is true
            $phpErr = $analyzer->diagnostics('file:///tmp/bad.lyn', "<?php\nfunction Bad(): mixed { \$a = ; return <p>x</p>; }\n");
            Assert::true(count($phpErr) === 1, 'PHP syntax error reported as diagnostic');
        } finally {
            self::rmdir($tmp);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $p = $dir . '/' . $entry;
            is_dir($p) ? self::rmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
