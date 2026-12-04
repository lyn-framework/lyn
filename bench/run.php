<?php

/**
 * Runs wrk against each benchmark case and prints a Markdown table.
 *
 *   php run.php <clicks.json from prepare-clicks.php> [seconds=10] [runs=3] [connections=32]
 */

[$_, $clicksFile] = $argv + [null, null];
$seconds = (int) ($argv[2] ?? 10);
$runs = (int) ($argv[3] ?? 3);
$connections = (int) ($argv[4] ?? 32);
$clicks = json_decode((string) file_get_contents($clicksFile), true);

$headerString = static fn (array $h): string => implode('|', array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($h), $h));
// Page requests carry a session cookie, like a returning visitor (and so no new session file per request).
$laravelCookie = ['Cookie' => $clicks['lyn_add']['headers']['Cookie']];

$cases = [
    'Page' => [
        'Lyn, no framework' => ['http://127.0.0.1:8811/', null, []],
        'Laravel + Blade (not interactive)' => ['http://127.0.0.1:8812/bench/blade', null, $laravelCookie],
        'Laravel + Lyn' => ['http://127.0.0.1:8812/bench/lyn', null, $laravelCookie],
        'Laravel + Livewire' => ['http://127.0.0.1:8812/bench/livewire', null, $laravelCookie],
    ],
    'Click' => [
        'Lyn "+1"' => null,
        'Lyn "Add to cart", no framework' => ['http://127.0.0.1:8811/_lyn/rpc', '{"fn":"Bench\\\\Ui\\\\Shop\\\\add_to_cart","args":[7,3]}',
            ['Content-Type' => 'application/json', 'X-Lyn-Rpc' => '1', 'Origin' => 'http://127.0.0.1:8811']],
        'Lyn "Add to cart", in Laravel' => [$clicks['lyn_add']['url'], $clicks['lyn_add']['body'], $clicks['lyn_add']['headers']],
        'Livewire "+1"' => [$clicks['livewire_inc']['url'], $clicks['livewire_inc']['body'], $clicks['livewire_inc']['headers']],
        'Livewire "Add to cart"' => [$clicks['livewire_add']['url'], $clicks['livewire_add']['body'], $clicks['livewire_add']['headers']],
    ],
];

function wrk(string $url, ?string $body, array $headers, int $seconds, int $connections, callable $headerString): array
{
    $env = 'HEADERS=' . escapeshellarg($headerString($headers)) . ' ';
    if ($body !== null) {
        $env .= 'BODY=' . escapeshellarg($body) . ' ';
    }
    $script = escapeshellarg(__DIR__ . ($body !== null ? '/rpc.lua' : '/get.lua'));
    $out = (string) shell_exec("{$env} wrk -t4 -c{$connections} -d{$seconds}s --latency -s {$script} " . escapeshellarg($url) . ' 2>&1');
    $ms = static function (string $label) use ($out): ?float {
        if (!preg_match('/^\s*' . preg_quote($label, '/') . '\s+([\d.]+)(us|ms|s)/m', $out, $m)) {
            return null;
        }
        return (float) $m[1] * ['us' => 0.001, 'ms' => 1, 's' => 1000][$m[2]];
    };
    preg_match('/Requests\/sec:\s+([\d.]+)/', $out, $rps);
    preg_match('/Non-2xx or 3xx responses:\s+(\d+)/', $out, $bad);
    preg_match('/Socket errors:.*/', $out, $sock);
    return ['rps' => (float) ($rps[1] ?? 0), 'p50' => $ms('50%'), 'p99' => $ms('99%'), 'bad' => (int) ($bad[1] ?? 0), 'socket' => $sock[0] ?? ''];
}

// Interleaved: each round runs every case once, so a machine that speeds up or slows down over the run
// (heat, background work) affects every case alike.
$flat = [];
foreach ($cases as $group => $list) {
    foreach ($list as $name => $case) {
        if ($case !== null) {
            $flat[] = [$group, $name, $case];
            wrk($case[0], $case[1], $case[2], 3, $connections, $headerString); // warm-up
        }
    }
}
$results = [];
for ($round = 1; $round <= $runs; $round++) {
    foreach ($flat as [$group, $name, [$url, $body, $headers]]) {
        $r = wrk($url, $body, $headers, $seconds, $connections, $headerString);
        $results[$group][$name][] = $r;
        fwrite(STDERR, sprintf("round %d  %-38s %8.0f req/s  p50 %6.2f ms  p99 %6.2f ms  non-2xx %d %s\n", $round, $name, $r['rps'], $r['p50'], $r['p99'], $r['bad'], $r['socket']));
    }
}
$rows = [];
foreach ($cases as $group => $list) {
    foreach ($list as $name => $case) {
        if ($case === null) {
            $rows[$group][$name] = null;
            continue;
        }
        $all = $results[$group][$name];
        usort($all, static fn ($a, $b) => $a['rps'] <=> $b['rps']);
        $median = $all[intdiv(count($all), 2)];
        $median['min'] = $all[0]['rps'];
        $median['max'] = end($all)['rps'];
        $median['badTotal'] = array_sum(array_column($all, 'bad'));
        $rows[$group][$name] = $median;
    }
}

printf("wrk, %d connections, median of %d interleaved rounds of %d s each\n\n", $connections, $runs, $seconds);
foreach ($rows as $group => $list) {
    echo "| {$group} | Requests/sec (range) | Median | 99th pct |\n| --- | --- | --- | --- |\n";
    foreach ($list as $name => $r) {
        if ($r === null) {
            echo "| {$name} | no request: runs in the browser | | |\n";
            continue;
        }
        printf("| %s | %s (%s–%s) | %.2f ms | %.2f ms |\n", $name, number_format($r['rps']), number_format($r['min']), number_format($r['max']), $r['p50'], $r['p99']);
    }
    echo "\n";
}
