<?php

/**
 * Loads each benchmark page like a browser (cookies, CSRF token, Livewire snapshot) and prints, as JSON, the
 * requests a click sends: Lyn's server function call and Livewire's update requests.
 *
 *   php prepare-clicks.php http://127.0.0.1:8812
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8812', '/');

function fetch(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $raw = (string) curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;]*)/mi', substr($raw, 0, $headerSize), $m, PREG_SET_ORDER);
    $cookies = implode('; ', array_map(static fn ($c) => "{$c[1]}={$c[2]}", $m));
    return [substr($raw, $headerSize), $cookies];
}

function post(string $url, string $body, array $headers): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($headers), $headers)]);
    $res = (string) curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $res];
}

$out = [];

// Lyn: the "Add to cart" click calls a server function. ("+1" runs in the browser: no request.)
[$html, $cookies] = fetch("{$base}/bench/lyn");
preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $csrf);
$headers = ['Content-Type' => 'application/json', 'X-Lyn-Rpc' => '1', 'X-CSRF-TOKEN' => $csrf[1], 'Origin' => $base, 'Cookie' => $cookies];
$out['lyn_add'] = ['url' => "{$base}/_lyn/rpc", 'body' => json_encode(['fn' => 'App\Ui\Shop\add_to_cart', 'args' => [7, 3]]), 'headers' => $headers];

// Livewire: each click is an update request carrying the component's snapshot.
[$html, $cookies] = fetch("{$base}/bench/livewire");
preg_match('/wire:snapshot="([^"]+)"/', $html, $snap);
preg_match('/data-csrf="([^"]+)"/', $html, $csrf);
preg_match('/data-update-uri="([^"]+)"/', $html, $uri);
$snapshot = html_entity_decode($snap[1], ENT_QUOTES | ENT_HTML5);
$headers = ['Content-Type' => 'application/json', 'X-Livewire' => '1', 'Origin' => $base, 'Cookie' => $cookies];
$updateUrl = str_starts_with($uri[1], 'http') ? $uri[1] : $base . $uri[1];
foreach (['inc', 'add'] as $method) {
    $body = json_encode(['_token' => html_entity_decode($csrf[1]), 'components' => [[
        'snapshot' => $snapshot, 'updates' => new stdClass(), 'calls' => [['method' => $method, 'params' => [], 'metadata' => new stdClass()]],
    ]]]);
    $out["livewire_{$method}"] = ['url' => $updateUrl, 'body' => $body, 'headers' => $headers];
}

// Check each request works before benchmarking it.
foreach ($out as $name => $req) {
    [$status, $res] = post($req['url'], $req['body'], $req['headers']);
    $out[$name]['check'] = ['status' => $status, 'bytes' => strlen($res), 'sample' => substr($res, 0, 160)];
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
