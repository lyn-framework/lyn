# Lyn

**Reclaiming Old Glory of PHP.** Interactive web apps in plain PHP: write components as PHP functions with
JSX. Lyn renders them on the server, compiles the parts that change into small JavaScript, and turns the PHP
functions your buttons call into server calls. You don't write a JavaScript framework, an API, or routes for
any of it.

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

That's the whole feature:

- **The page arrives as finished HTML.** `ProductCard` runs once on the server, so search engines and slow
  phones see everything right away.
- **`+` and `−` never touch the server.** The total, `number_format()` included, is PHP compiled to
  JavaScript, and it keeps PHP's behaviour.
- **"Add to cart" calls `add_to_cart()` on the server.** Lyn sees that a handler calls it, so the arguments
  go to PHP and the result comes back. The request is about 50 bytes, with type checks and CSRF protection
  built in.

## Why Lyn

- **One language, one file.** Markup, browser behaviour and server logic sit side by side in PHP. There are
  no API endpoints to keep in sync and no JSON shapes to agree on.
- **JavaScript only where it pays.** A component with no state ships no JavaScript at all. Interactive
  ones ship their own few lines on top of a 5.3 KB runtime (minified and gzipped, no dependencies, the same
  file on every page). Lists, shared context, server calls, SPA navigation and the PHP functions a page calls come only
  with the pages that use them, because the compiler knows which those are. Livewire with Alpine is 86 KB.
  See the [benchmarks](bench/README.md).
- **Clicks that don't wait.** State changes run in the browser instantly; only real server work makes a
  request.
- **Pages, routed by file.** `Pages/Blog/Post.lyn` is `/blog/post/{slug}`. The first visit is server-rendered,
  then links swap pages in place like a single-page app, and the layout's islands keep their state. When a
  mobile app or a partner needs your data, `#[Route('/api/orders/{id}')]` on a plain function makes it a JSON
  endpoint.
- **Mistakes caught before the browser.** `lyn check` reports every problem with `file:line:column` and a fix:
  "`<Card>` has no prop 'titel'. Did you mean 'title'?" It runs in CI and in VS Code as you type.
- **Built for teams.** Multi-file projects with PHP namespaces. Props are a contract checked across files,
  so renaming one lists every call site that breaks.
- **Hot reloading that keeps your place.** Save a file and the open page updates in about 90 ms. Open menus,
  half-filled forms and the scroll position stay as they were.
- **Full-stack batteries, zero dependencies.** Built-in `.env`/config, PDO query builder, schema migrations,
  Active Record ORM (`Model` with `$fillable`, `$hidden`, `$casts`, soft deletes, and N+1-free eager loading),
  declarative `validate()` (auto HTTP 422), sessions/CSRF, `#[Auth]`, `#[RateLimit]`, and HTTP middleware.
- **Lyn Studio (`/_lyn/studio`).** Built-in dev management UI with an RPC playground, one-click Account
  Impersonation, Route & Middleware audit matrix, Database & Migrations manager, live Request & SQL Profiler,
  `lyn check` diagnostics, and a `.lyn`-mapped dev error page.
- **Laravel, or no framework.** In Laravel, components drop into Blade and server functions get the session,
  `auth()`, validation and middleware. Without a framework, `lyn new my-app` scaffolds a complete app served by
  one `index.php`.

## Try it

```bash
git clone https://github.com/lyn-framework/lyn && cd lyn
php bin/lyn serve examples/site
```

Open http://127.0.0.1:8080 and edit anything under `examples/site/ui`. You need PHP 8.2 or later; Node.js
isn't needed.

In your own project:

```bash
composer config repositories.lyn vcs https://github.com/lyn-framework/lyn
composer require lyn/lyn:^0.3
```

## Documentation

Everything is in [docs](docs/README.md), and on the web at [lyn-framework.github.io/lyn](https://lyn-framework.github.io/lyn/):

- [Getting started](docs/getting-started.md)
- [Components, state and server functions](docs/components.md)
- [Pages and navigation](docs/pages.md)
- [JSON endpoints](docs/endpoints.md)
- [Database, Migrations & ORM](docs/database.md)
- [Config, Validation, Auth & Middleware](docs/auth-and-middleware.md)
- [Lyn Studio & Dev Error Page](docs/studio.md)
- [Lyn in Laravel](docs/laravel.md)
- [Hot reloading](docs/hot-reloading.md)
- [Limits](docs/limits.md): what Lyn doesn't do yet.

Lyn is MIT licensed.
