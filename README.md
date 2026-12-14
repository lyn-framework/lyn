# Lyn

**Reclaiming Old Glory of PHP.** A zero-dependency full-stack PHP 8.2+ framework for interactive web apps — no JavaScript framework, no bundler, and **no Node.js required**.

Write reactive UI components as typed PHP functions with JSX-style markup (`.lyn`), realtime `live()` database subscriptions, durable background job queues with live progress tracking, `--split` microservices, ActiveRecord ORM models, Auth, Middleware, and a built-in **Lyn Studio** dev UI.

- **Website & Live Demo**: https://lynphp.com (powered by Lyn itself)
- **Documentation & Cookbook**: https://lynphp.com/docs · https://lynphp.com/docs/snippets
- **Packagist**: `composer require lyn-framework/lyn`
- **VS Code Extension**: [lyn-framework.lyn-vscode](https://marketplace.visualstudio.com/items?itemName=lyn-framework.lyn-vscode)
- **Community Components**: https://github.com/lyn-framework/components

```php
<?php

function add_to_cart(string $sku, int $qty): int
{
    $_SESSION['cart'][$sku] = ($_SESSION['cart'][$sku] ?? 0) + $qty;
    return array_sum($_SESSION['cart']);
}

function ProductCard(string $sku, string $name, float $price): mixed
{
    $qty = state(1);
    $inCart = state(0);

    return (
        <article>
            <h2>{$name}</h2>
            <p>{$qty} × {number_format($price, 2)} = <b>{number_format($qty * $price, 2)}</b></p>
            <button onClick={() => $qty = max(1, $qty - 1)}>−</button>
            <button onClick={() => $qty++}>+</button>
            <button onClick={() => $inCart = add_to_cart($sku, $qty)}>Add to cart</button>
            {$inCart > 0 ? <p>{$inCart} in your cart</p> : null}
        </article>
    );
}
```

That's the whole model:

- **Finished HTML on first paint.** `ProductCard` renders on the server, so search engines and slow networks see everything immediately.
- **Zero JS on static pages.** Static components ship 0 bytes of JavaScript. Interactive components compile only the ~80 PHP functions they actually call into a tiny tree-shaken runtime.
- **Direct Server Functions (RPC).** Calling a PHP function from an event handler automatically runs it on the server with typed argument validation, CSRF protection, and `#[Auth]` / `#[RateLimit]` guards.

---

## Quickstart

Requires **PHP 8.2+** (`ext-json`, zero Composer dependencies). Node.js is not needed.

```bash
# Install via Composer
composer require lyn-framework/lyn

# Scaffold a new project (presets: default full-stack, --minimal, --api, --saas)
vendor/bin/lyn new my-app
cd my-app

# Start the dev server with hot reload & Lyn Studio (http://127.0.0.1:8080/_lyn/studio)
vendor/bin/lyn serve
```

---

## Key Features

### Frontend & Reactivity
- **Reactive `.lyn` Components**: `state()`, shared `context()` across islands (with `serverOnly`/`allow`/`guard`/`strict` policies), local handler functions (`function inc(): void`), and ~80 PHP built-ins compiled to JS.
- **File-Based Pages & SPA Navigation**: `Pages/Products/Show.lyn` → `/products/show/{slug}`, nested `Layout.lyn`, `NotFound.lyn`, `#[Route]`, `Lyn\Page`, and seamless SPA swaps that preserve layout state.
- **Z-Index Layer Manager**: semantic stacking layers (`z_index()`, `z_index_next()`, `z_index_release()`) with SSR + browser parity.
- **Hot Reloading**: saved files update open pages in place (~90 ms) while preserving state.

### Realtime, Queues & Microservices
- **Realtime `live()` Subscriptions**: write `$orders = live(list_orders());` or `$order = live(get_order($id));` with zero manual channel strings — Lyn auto-tracks queried DB tables & row IDs during SSR, enforces deny-by-default `Live::channel()` auth, and scales via APCu zero-DB fast path, ETag `304`, adaptive backoff + jitter, cross-tab `BroadcastChannel`, and optional external SSE Push Hub (`Live::useHub()`).
- **Durable Job Queue & Progress Tracking**: database-backed `dispatch()` / `Lyn\Queue\Queue` with atomic claiming, priority queues, delayed jobs, `uniqueKey` deduplication, crash-safe worker leases, exponential backoff, dead-letter recovery, `$job->progress()` / `job_progress()`, and CLI workers (`lyn queue:work|status|failed|retry`).
- **Microservices `--split` Mode**: annotate heavy server functions with `#[Service('billing')]` and run `lyn serve --split --replicas 2` (or `lyn split:plan` for production) to offload load from your primary instance with HMAC-signed JWT propagation, round-robin load balancing, automatic failover, and isolated worker authentication.

### Full-Stack Backend (Zero Dependencies)
- **Database, Migrations & ORM**: lazy `Db::register()`, SQLite/MySQL/PostgreSQL, race-safe `Db::transaction(..., immediate: true)` + `lockForUpdate()`, Schema Builder, `Migrator`, and ActiveRecord `Model` (`$fillable`, `$hidden`, `$casts`, soft deletes, and N+1-free `with()` eager loading).
- **Auth, Validation & Middleware**: `validate()` (structured HTTP 422), encrypted `Session` + CSRF, `Auth::attempt()` / `Auth::issueToken()` / `Auth::define()`, `#[Auth]`, `#[RateLimit]`, `#[Middleware]`, `SecurityHeaders`, and `Cors`.
- **Lyn Studio (`/_lyn/studio`)**: built-in dev dashboard with Overview & `.env` redaction, Routes & RPC Playground, Account Impersonation, Middleware Audit Matrix, Database Browser & SQL Runner, Migrations, Queue & Jobs Monitor, Online Component Explorer, CRUD Generator, live Request & SQL Profiler, and `lyn check` Diagnostics.
- **Standalone or Laravel**: run standalone via a 3-line `public/index.php` or drop components into Laravel Blade with `@lyn(...)`.

---

## Documentation

Read the full guides at **https://lynphp.com/docs** or directly in `docs/`:

- [Common Snippets & Cookbook](docs/snippets.md)
- [CLI & Scaffolding](docs/cli.md)
- [Components, State & Server Functions](docs/components.md)
- [Pages, Layouts & Navigation](docs/pages.md)
- [Shared Context & Global State](docs/context.md)
- [PHP in the Browser](docs/php-in-the-browser.md)
- [JSON Endpoints](docs/endpoints.md)
- [Database, Migrations & ORM](docs/database.md)
- [Durable Job Queue & Progress](docs/queue.md)
- [Realtime `live()` Subscriptions](docs/live.md)
- [Microservices & `--split` Mode](docs/microservices.md)
- [Auth, Validation & Middleware](docs/auth-and-middleware.md)
- [Lyn Studio & Dev Error Page](docs/studio.md)
- [Contributing to Lyn Components](docs/contributing-components.md)
- [Lyn in Laravel](docs/laravel.md)

Lyn is MIT licensed.
