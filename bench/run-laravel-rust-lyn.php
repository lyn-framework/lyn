<?php

declare(strict_types=1);

/**
 * Self-contained Laravel vs Lyn vs Rust benchmark runner.
 *
 * Spawns:
 *   - php-fpm (8 static workers, OPcache on, validate_timestamps=0) + nginx
 *       http://127.0.0.1:8811  -> Lyn standalone (bench/lyn-app)
 *       http://127.0.0.1:8812  -> Laravel 13 (Blade / Lyn / Livewire, bench/laravel-app)
 *   - Rust release binary (bench/rust-app/target/release/rust-bench)
 *       http://127.0.0.1:8813  -> Rust native HTTP/1.1 keep-alive (identical 50-product SSR + JSON RPC)
 *
 * Usage:
 *   php bench/run-laravel-rust-lyn.php [seconds=5] [runs=3] [connections=32]
 */

$seconds = max(1, (int) ($argv[1] ?? 5));
$runs = max(1, (int) ($argv[2] ?? 3));
$connections = max(1, (int) ($argv[3] ?? 32));

$benchDir = __DIR__;
$rootDir = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/lyn_bench_' . getmypid();
mkdir($tmpDir, 0775, true);

$fpmSock = $tmpDir . '/php-fpm.sock';
$fpmConf = $tmpDir . '/php-fpm.conf';
$fpmPid = $tmpDir . '/php-fpm.pid';
$nginxConf = $tmpDir . '/nginx.conf';
$nginxPid = $tmpDir . '/nginx.pid';
$clicksFile = $tmpDir . '/clicks.json';

// 1. Build Rust + Laravel for Rust release binaries if needed
$rustBin = $benchDir . '/rust-app/target/release/rust-bench';
if (!is_file($rustBin)) {
    fwrite(STDERR, "Building Rust release binary...\n");
    passthru('cargo build --release --manifest-path ' . escapeshellarg($benchDir . '/rust-app/Cargo.toml'), $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "Failed to build Rust benchmark binary.\n");
        exit(1);
    }
}

$laravelRustBin = $benchDir . '/laravel-rust-app/target/release/laravel-rust-bench';
if (!is_file($laravelRustBin) && is_file($benchDir . '/laravel-rust-app/Cargo.toml')) {
    fwrite(STDERR, "Building Laravel for Rust release binary...\n");
    passthru('cargo build --release --manifest-path ' . escapeshellarg($benchDir . '/laravel-rust-app/Cargo.toml'), $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "Failed to build Laravel for Rust binary.\n");
        exit(1);
    }
}
$hasLaravelRust = is_file($laravelRustBin);

// 2. Precompile Lyn cache for production speed
fwrite(STDERR, "Freezing Lyn production cache...\n");
passthru('php ' . escapeshellarg($rootDir . '/bin/lyn') . ' cache ' . escapeshellarg($benchDir . '/lyn-app') . ' >/dev/null 2>&1');

// 3. Write temporary php-fpm.conf (8 static workers, OPcache enabled, no timestamp checks)
file_put_contents($fpmConf, <<<CONF
[global]
pid = {$fpmPid}
error_log = {$tmpDir}/php-fpm.log
daemonize = no

[www]
listen = {$fpmSock}
listen.mode = 0666
pm = static
pm.max_children = 8
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.validate_timestamps] = 0
php_admin_value[opcache.memory_consumption] = 128
php_admin_value[opcache.interned_strings_buffer] = 16
php_admin_value[opcache.max_accelerated_files] = 10000
CONF);

// 4. Write temporary nginx.conf (direct Unix socket fastcgi_pass, zero fastcgi_keep_conn starvation)
$lynPublic = $benchDir . '/lyn-app/public';
$laravelPublic = $benchDir . '/laravel-app/public';
$mimeTypes = is_file('/opt/homebrew/etc/nginx/mime.types') ? '/opt/homebrew/etc/nginx/mime.types' : '/etc/nginx/mime.types';

file_put_contents($nginxConf, <<<CONF
worker_processes auto;
pid {$nginxPid};
error_log {$tmpDir}/nginx-err.log warn;
daemon off;

events {
    worker_connections 1024;
}

http {
    include {$mimeTypes};
    access_log off;
    sendfile on;
    keepalive_timeout 65;
    client_body_temp_path {$tmpDir}/body;
    proxy_temp_path {$tmpDir}/proxy;
    fastcgi_temp_path {$tmpDir}/fastcgi;
    uwsgi_temp_path {$tmpDir}/uwsgi;
    scgi_temp_path {$tmpDir}/scgi;

    server {
        listen 127.0.0.1:8811;
        root {$lynPublic};
        location / {
            include /opt/homebrew/etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME {$lynPublic}/index.php;
            fastcgi_pass unix:{$fpmSock};
        }
    }

    server {
        listen 127.0.0.1:8812;
        root {$laravelPublic};
        location / {
            include /opt/homebrew/etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME {$laravelPublic}/index.php;
            fastcgi_pass unix:{$fpmSock};
        }
    }
}
CONF);

$procs = [];
$cleanup = static function () use (&$procs, $tmpDir): void {
    foreach ($procs as $p) {
        if (is_resource($p)) {
            @proc_terminate($p);
            @proc_close($p);
        }
    }
    $procs = [];
    if (is_dir($tmpDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($tmpDir);
    }
};
register_shutdown_function($cleanup);

$spawn = static function (array $cmd, ?string $cwd = null) use (&$procs, $tmpDir): void {
    $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $tmpDir . '/proc.out', 'a'], 2 => ['file', $tmpDir . '/proc.err', 'a']];
    $p = proc_open($cmd, $spec, $pipes, $cwd);
    if (!is_resource($p)) {
        throw new RuntimeException('Failed to start: ' . implode(' ', $cmd));
    }
    $procs[] = $p;
};

$spawn(['php-fpm', '-y', $fpmConf, '-F']);
$spawn(['nginx', '-c', $nginxConf]);
$spawn([$rustBin, '127.0.0.1:8813', (string) max(32, $connections)]);
if ($hasLaravelRust) {
    $spawn([$laravelRustBin, 'serve', '--host', '127.0.0.1', '--port', '8814'], $benchDir . '/laravel-rust-app');
}

// Wait for all servers to respond
$waitPorts = [8811 => '/', 8812 => '/bench/blade', 8813 => '/'];
if ($hasLaravelRust) {
    $waitPorts[8814] = '/';
}
foreach ($waitPorts as $port => $path) {
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp !== false) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        fwrite(STDERR, "Server on port {$port} failed to start.\n");
        if (is_file($tmpDir . '/proc.err')) {
            fwrite(STDERR, (string) file_get_contents($tmpDir . '/proc.err'));
        }
        exit(1);
    }
}

// Prepare Laravel session/CSRF click payloads
passthru('php ' . escapeshellarg($benchDir . '/prepare-clicks.php') . ' http://127.0.0.1:8812 > ' . escapeshellarg($clicksFile), $rc);
$clicks = $rc === 0 && is_file($clicksFile) ? json_decode((string) file_get_contents($clicksFile), true) : null;
$hasLaravel = is_array($clicks) && isset($clicks['lyn_add']['headers']['Cookie']);
$laravelCookie = $hasLaravel ? ['Cookie' => $clicks['lyn_add']['headers']['Cookie']] : [];

$headerString = static fn (array $h): string => implode('|', array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($h), $h));

$cases = [
    'Page Render (50-product SSR)' => [
        'Rust (raw native HTTP/1.1)' => ['http://127.0.0.1:8813/', null, []],
    ],
    'Server Action / RPC ("Add to cart")' => [
        'Rust (raw JSON RPC)' => ['http://127.0.0.1:8813/_lyn/rpc', '{"fn":"Bench\\\\Ui\\\\Shop\\\\add_to_cart","args":[7,3]}',
            ['Content-Type' => 'application/json', 'X-Lyn-Rpc' => '1']],
    ],
];

if ($hasLaravelRust) {
    $cases['Page Render (50-product SSR)']['Laravel for Rust (0.3.0)'] = ['http://127.0.0.1:8814/', null, []];
    $cases['Server Action / RPC ("Add to cart")']['Laravel for Rust (0.3.0)'] = ['http://127.0.0.1:8814/api/rpc', '{"fn":"Bench\\\\Ui\\\\Shop\\\\add_to_cart","args":[7,3]}',
        ['Content-Type' => 'application/json', 'Accept' => 'application/json']];
}

$cases['Page Render (50-product SSR)']['Lyn (standalone PHP 8.6 FPM)'] = ['http://127.0.0.1:8811/', null, []];
$cases['Server Action / RPC ("Add to cart")']['Lyn (standalone RPC)'] = ['http://127.0.0.1:8811/_lyn/rpc', '{"fn":"Bench\\\\Ui\\\\Shop\\\\add_to_cart","args":[7,3]}',
    ['Content-Type' => 'application/json', 'X-Lyn-Rpc' => '1', 'Origin' => 'http://127.0.0.1:8811']];

if ($hasLaravel) {
    $cases['Page Render (50-product SSR)']['Laravel + Blade'] = ['http://127.0.0.1:8812/bench/blade', null, $laravelCookie];
    $cases['Page Render (50-product SSR)']['Laravel + Lyn'] = ['http://127.0.0.1:8812/bench/lyn', null, $laravelCookie];
    $cases['Page Render (50-product SSR)']['Laravel + Livewire'] = ['http://127.0.0.1:8812/bench/livewire', null, $laravelCookie];

    $cases['Server Action / RPC ("Add to cart")']['Laravel + Lyn RPC'] = [$clicks['lyn_add']['url'], $clicks['lyn_add']['body'], $clicks['lyn_add']['headers']];
    $cases['Server Action / RPC ("Add to cart")']['Laravel + Livewire'] = [$clicks['livewire_add']['url'], $clicks['livewire_add']['body'], $clicks['livewire_add']['headers']];
} else {
    fwrite(STDERR, "Note: Laravel app not ready; benchmarking Rust vs Lyn only.\n");
}

function runWrk(string $url, ?string $body, array $headers, int $seconds, int $connections, callable $headerString): array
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
    return ['rps' => (float) ($rps[1] ?? 0), 'p50' => $ms('50%') ?? 0.0, 'p99' => $ms('99%') ?? 0.0, 'bad' => (int) ($bad[1] ?? 0)];
}

// Warm-up every endpoint
$flat = [];
foreach ($cases as $group => $list) {
    foreach ($list as $name => $case) {
        $flat[] = [$group, $name, $case];
        runWrk($case[0], $case[1], $case[2], 2, $connections, $headerString);
    }
}

$results = [];
for ($round = 1; $round <= $runs; $round++) {
    foreach ($flat as [$group, $name, [$url, $body, $headers]]) {
        $r = runWrk($url, $body, $headers, $seconds, $connections, $headerString);
        $results[$group][$name][] = $r;
        fwrite(STDERR, sprintf("round %d  %-32s %9.0f req/s  p50 %6.2f ms  p99 %6.2f ms  non-2xx %d\n", $round, $name, $r['rps'], $r['p50'], $r['p99'], $r['bad']));
    }
}

echo "\n# Laravel vs Lyn vs Rust Benchmark\n\n";
printf("`wrk -t4 -c%d`, median of %d interleaved rounds of %ds each (PHP %s FPM 8 workers + OPcache, Rust release native).\n\n", $connections, $runs, $seconds, PHP_VERSION);

foreach ($cases as $group => $list) {
    echo "## {$group}\n\n";
    echo "| Stack | Requests/sec (range) | Median | 99th pct | Non-2xx |\n";
    echo "| --- | ---: | ---: | ---: | ---: |\n";
    foreach ($list as $name => $_) {
        $all = $results[$group][$name];
        usort($all, static fn ($a, $b) => $a['rps'] <=> $b['rps']);
        $med = $all[intdiv(count($all), 2)];
        $min = $all[0]['rps'];
        $max = end($all)['rps'];
        $bad = array_sum(array_column($all, 'bad'));
        printf(
            "| %s | **%s** (%s–%s) | %.2f ms | %.2f ms | %d |\n",
            $name,
            number_format($med['rps']),
            number_format($min),
            number_format($max),
            $med['p50'],
            $med['p99'],
            $bad,
        );
    }
    echo "\n";
}
