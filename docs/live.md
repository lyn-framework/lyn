# Realtime `live()` Subscriptions

Lyn's `live()` API lets `.lyn` components subscribe to database table mutations, custom channels, and background job progress — with automatic SSR, server-side authorization, zero Node.js, and zero extra JS on pages that don't use `live()`.

## Quickstart

### 1. Authorize channels (`bootstrap.php`)

Channels are **deny-by-default** (`403 Forbidden`) unless explicitly registered with `Live::channel()`. Table-shaped patterns like `'orders'` or `'orders:{id}'` automatically opt the `'orders'` table into live change notifications (unwatched tables pay zero overhead).

```php
use Lyn\Live\Live;

// Authorize who can subscribe (auto-watches the 'orders' table)
Live::channel('orders', fn (?array $user): bool => $user !== null);
Live::channel('orders:{id}', fn (?array $user, string $id): bool => $user !== null);
Live::channel('job:{id}', fn (?array $user, string $id): bool => $user !== null);
```

### 2. Subscribe in a `.lyn` component (no channel string needed!)

```php
<?php

namespace App\Ui\Pages;

use Lyn\Db\Db;

#[Server]
function list_orders(): array
{
    return Db::table('orders')->orderBy('id', 'desc')->limit(20)->get();
}

#[Server]
function get_order(int $id): ?array
{
    return Db::table('orders')->where('id', $id)->first();
}

function Orders(int $orderId = 1): mixed
{
    // Auto-tracks the 'orders' table queried by list_orders()
    $orders = live(list_orders());

    // Parameterized: auto-tracks 'orders:{$orderId}' from ->where('id', $orderId)
    $current = live(get_order($orderId));

    return (
        <main>
            <h1>Live Orders ({count($orders)})</h1>
            <p>Selected: {$current['status'] ?? '—'}</p>
            <ul>
                {array_map(fn($o) => <li>#{$o['id']} — {$o['status']}</li>, $orders)}
            </ul>
        </main>
    );
}
```

You can also pass an explicit channel name as the first argument (`live("job:{$jobId}", job_progress($jobId))` or `live('metrics', ['online' => 0])`) for custom non-DB channels and job progress streams.

## Custom Publishing & Row-Scoped Channels

You can map table writes to row-specific channels or publish arbitrary payloads manually:

```php
Live::watch('orders', fn (string $table, string $action, array $ctx): array =>
    isset($ctx['id']) ? [$table, 'order:' . $ctx['id']] : [$table]
);

Live::publish('metrics', ['online' => 142, 'rpm' => 380]);
```

## Built for Production Scale

Holding open SSE connections inside PHP-FPM ties up one worker per browser tab. Lyn avoids PHP-FPM starvation with layered scalability built in:

1. **Zero-DB-query idle checks (APCu)**: When APCu is enabled, `Live::publish()` caches the latest cursor in shared memory so idle `/_lyn/live` checks return in `< 0.1 ms` with **0 SQL queries**.
2. **ETag / `304 Not Modified`**: Unchanged polls return an empty `304` response with no JSON serialization.
3. **Adaptive backoff + jitter**: The browser runtime (`3.5 KB` minified) polls at `1.5s`, smoothly backs off to `3s → 5s → 10s` when idle with `±15%` jitter, pauses in background tabs, and snaps back to `1.5s` on activity or focus.
4. **Cross-tab `BroadcastChannel`**: Sibling tabs share incoming events and avoid redundant requests.
5. **Automatic retention pruning**: `_lyn_live_events` auto-prunes expired rows (`Live::setRetention(3600)` default).
6. **Zero-polling External Push Hub**: Point Lyn at a standalone Go/Limer SSE hub with `Live::useHub('https://hub.example.com', $secret)`. `/_lyn/live` issues short-lived HMAC-SHA256 channel tokens (`Live::signToken()` / `Live::verifyToken()`), and browsers automatically upgrade to `EventSource` directly against the hub — falling back to cursor polling if the hub is unreachable.
