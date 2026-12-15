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

## Common Snippets

### Live Chat Room (Parameterized by `$roomId`)

```php
// bootstrap.php
Live::channel('room:{id}', fn (?array $user, string $id): bool =>
    $user !== null && is_room_member($user['id'], (int) $id)
);
```

```php
// ui/Pages/Room.lyn
#[Route('/rooms/{roomId}')]
function list_messages(int $roomId): array
{
    return Db::table('messages')->where('room_id', $roomId)->orderBy('id', 'asc')->limit(50)->get();
}

function post_message(int $roomId, string $body): void
{
    $user = \Lyn\Auth::user();
    Db::table('messages')->insert([
        'room_id' => $roomId,
        'author' => $user['name'],
        'body' => trim($body),
        'created_at' => time(),
    ]);
    \Lyn\Live\Live::publish("room:{$roomId}");
}

function Room(int $roomId): mixed
{
    $messages = live("room:{$roomId}", list_messages($roomId));
    $draft = state('');

    $send = (e) => {
        e.preventDefault();
        if (trim($draft) === '') return;
        post_message($roomId, $draft);
        $draft = '';
    };

    return (
        <section>
            <ul>
                {array_map(fn ($m) => <li key={$m['id']}><strong>{$m['author']}:</strong> {$m['body']}</li>, $messages)}
            </ul>
            <form onSubmit={$send}>
                <input value={$draft} onInput={(e) => $draft = e.target.value} placeholder="Write a message..." />
                <button type="submit">Send</button>
            </form>
        </section>
    );
}
```

### Multi-Table Dashboard (Auto-Tracked)

When a server function queries multiple tables, 1-arg `live()` automatically subscribes to **all** of them:

```php
// bootstrap.php
Live::channel('orders', fn (?array $u): bool => $u !== null);
Live::channel('invoices', fn (?array $u): bool => $u !== null);

// ui/Pages/Stats.lyn
function dashboard_stats(): array
{
    return [
        'orders' => Db::table('orders')->count(),
        'unpaid' => Db::table('invoices')->where('status', 'unpaid')->count(),
    ];
}

function Stats(): mixed
{
    // Subscribes to both 'orders' and 'invoices' automatically!
    $stats = live(dashboard_stats());
    return <p>Orders: {$stats['orders']} · Unpaid Invoices: {$stats['unpaid']}</p>;
}
```

### Live Pushed Metrics (No RPC Re-Fetch)

Pass an initial value without a server function — whenever `Live::publish('metrics', $data)` runs, the pushed payload replaces state directly:

```php
// bootstrap.php
Live::channel('metrics', fn (): bool => true);

// ui/Components/OnlineCounter.lyn
function OnlineCounter(): mixed
{
    $m = live('metrics', ['online' => 0, 'rpm' => 0]);
    return <span>{$m['online']} online · {$m['rpm']} req/min</span>;
}
```

### API Reference

| Method | Purpose |
| --- | --- |
| `live($queryExpr)` | 1-arg form: auto-tracks queried DB tables & `where('id', ...)` row channels |
| `live($channel, $initial)` | 2-arg form: explicit channel name (static or dynamic string) |
| `Live::channel($pattern, $guard, $watch = true)` | Authorize a channel (`'orders'`, `'orders:{id}'`, `'job:{id}'`) |
| `Live::watch($tables, $mapper = null)` | Opt tables into DB mutation notifications with optional custom mapper |
| `Live::publish($channel, $payload = null, $event = 'change')` | Emit an event and return its monotonic cursor ID |
| `Live::useConnection($name)` | Isolate `_lyn_live_events` on its own DB connection |
| `Live::setRetention($seconds)` | Set auto-prune retention window (default `3600`s) |
| `Live::useHub($url, $secret)` | Enable zero-polling external SSE Push Hub with HMAC-signed tokens |
| `Live::useRedis($dsn, $prefix)` | Scale `live()` on Redis (zero-dependency pure-PHP RESP client + Pub/Sub) |
| `Live::useMercure($hubUrl, $pubKey, $subKey)` | Publish to any Mercure Hub (Caddy/FrankenPHP/Mercure) with scoped HS256 subscriber JWTs |
| `Live::useTransport($transport)` | Plug in any custom `Lyn\Live\TransportInterface` backend |

## Scale-Out Transports (Redis, Mercure & Native SSE)

### Redis Transport (Zero Dependencies)

Offload cursor reads and realtime Pub/Sub fan-out from SQL onto Redis using Lyn's built-in pure-PHP RESP2 client (`no ext-redis required`):

```php
use Lyn\Live\Live;

Live::useRedis(
    dsn: env('REDIS_URL', 'redis://127.0.0.1:6379/0'),
    prefix: 'app:live',
    maxEventsPerChannel: 500,
    ttlSeconds: 3600,
)->withHub('https://push.example.com', env('LIVE_HUB_SECRET'));
```

Every `Live::publish()` writes to a capped sorted-set buffer (`ZADD` + `ZREMRANGEBYRANK`) AND broadcasts on Redis `PUBLISH <prefix>:pubsub:<channel>` so external WebSocket/SSE gateways fan out immediately.

### Mercure Hub Transport (Caddy / FrankenPHP / Mercure)

Push directly to any Mercure Hub with zero-dependency HS256 publisher & subscriber JWTs:

```php
use Lyn\Live\Live;

Live::useMercure(
    hubUrl: 'https://hub.example.com/.well-known/mercure',
    publisherJwtKey: env('MERCURE_PUBLISHER_KEY'),
    subscriberJwtKey: env('MERCURE_SUBSCRIBER_KEY'),
    topicPrefix: 'https://myapp.com/live/',
);
```

`/_lyn/live` automatically returns a signed Mercure `hubUrl` for the user's authorized channels, and `runtime/live.js` upgrades to native `EventSource` seamlessly.

### Native SSE Mode

Clients (or FrankenPHP / long-running runtimes) can request `GET /_lyn/live?channels=orders&since=0&stream=1` (or send `Accept: text/event-stream` and `Last-Event-ID`) to receive standard Server-Sent Events (`text/event-stream`).

## Built for Production Scale

Holding open SSE connections inside PHP-FPM ties up one worker per browser tab. Lyn avoids PHP-FPM starvation with layered scalability built in:

1. **Zero-DB-query idle checks (APCu)**: When APCu is enabled, `Live::publish()` caches the latest cursor in shared memory so idle `/_lyn/live` checks return in `< 0.1 ms` with **0 SQL queries**.
2. **ETag / `304 Not Modified`**: Unchanged polls return an empty `304` response with no JSON serialization.
3. **Adaptive backoff + jitter**: The browser runtime (`3.5 KB` minified) polls at `1.5s`, smoothly backs off to `3s → 5s → 10s` when idle with `±15%` jitter, pauses in background tabs, and snaps back to `1.5s` on activity or focus.
4. **Cross-tab `BroadcastChannel`**: Sibling tabs share incoming events and avoid redundant requests.
5. **Automatic retention pruning**: `_lyn_live_events` auto-prunes expired rows (`Live::setRetention(3600)` default).
6. **Zero-polling External Push Hub**: Point Lyn at a standalone Go/Limer SSE hub with `Live::useHub('https://hub.example.com', $secret)`. `/_lyn/live` issues short-lived HMAC-SHA256 channel tokens (`Live::signToken()` / `Live::verifyToken()`), and browsers automatically upgrade to `EventSource` directly against the hub — falling back to cursor polling if the hub is unreachable.
