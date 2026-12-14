# Pages, Layouts & Navigation

A `Pages` folder inside your first source directory (`ui/Pages`, or `resources/lyn/Pages` in Laravel) automatically maps `.lyn` files to URLs.

## File-Based Routing

| File | Component | URL |
| --- | --- | --- |
| `Pages/Index.lyn` | `Index()` | `/` |
| `Pages/AboutUs.lyn` | `AboutUs()` | `/about-us` |
| `Pages/Products/Index.lyn` | `Index(string $sort = 'name')` | `/products`, `/products?sort=price` |
| `Pages/Products/Show.lyn` | `Show(string $sku)` | `/products/show/{sku}` |
| Any `.lyn` file | `#[Route('/p/{sku}')] Product(string $sku)` | `/p/{sku}` |

### Typed Route & Query Parameters
- **Required parameters** become path segments; **optional parameters** (with defaults) are read from the query string.
- Values are coerced to their declared PHP type (`int`, `float`, `bool`, `string`, and `array` for query params). `/orders/abc` will not match `Order(int $id)`.
- Literal segments always take priority over dynamic `{param}` segments (`/blog/new` beats `/blog/{slug}`).
- Duplicate routes or mismatched component names are caught immediately by `lyn check`.

```php
<?php

namespace App\Ui\Pages\Products;

use Lyn\Db\Db;
use Lyn\Page;
use Lyn\Route;

#[Route('/products/{slug}')]
function Show(string $slug, string $tab = 'overview'): mixed
{
    $product = Db::table('products')->where('slug', $slug)->first() ?? Page::notFound();
    Page::title($product['name'] . ' — Store');

    return (
        <article>
            <h1>{$product['name']}</h1>
            <p>Active tab: {$tab}</p>
        </article>
    );
}
```

---

## Nested Layouts & `NotFound.lyn`

- **`Layout.lyn`** (`function Layout(mixed $children = null): mixed`) wraps every page in its directory and subdirectories.
- Layouts nest automatically: `Pages/Layout.lyn` wraps `Pages/Admin/Layout.lyn`, which wraps `Pages/Admin/Users.lyn`.
- **`NotFound.lyn`** in `Pages/` renders with HTTP `404` whenever no route matches (or when a page calls `Page::notFound()`).

> **Important:** Do **not** return `<html>`, `<head>`, or `<body>` tags from `Layout.lyn`. Lyn renders the outer HTML document shell itself — use `Page::title()` and `Page::head()` to inject `<head>` tags.

```php
<?php

namespace App\Ui\Pages;

use Lyn\Page;

function Layout(mixed $children = null): mixed
{
    Page::title('My Lyn App');
    Page::head('<meta name="description" content="Built with Lyn PHP">');
    Page::head('<link rel="icon" href="/favicon.svg" type="image/svg+xml">');

    return (
        <div class="shell">
            <nav>
                <a href="/">Home</a>
                <a href="/products">Products</a>
            </nav>
            <main>{$children}</main>
        </div>
    );
}
```

---

## Document Control (`Lyn\Page`)

| Call | Effect |
| --- | --- |
| `Page::title('Orders')` | Sets `<title>` (child page overrides parent layouts) |
| `Page::head('<meta ...>')` | Injects raw HTML into `<head>` (automatically deduplicated) |
| `Page::status(410)` | Sets the HTTP response status code |
| `Page::redirect('/login', 302)` | Stops rendering and sends a redirect |
| `Page::notFound()` | Stops rendering and renders `NotFound.lyn` with HTTP `404` |
| `Page::url('Show', ['slug' => 'hat'])` | Generates a typed URL from a component name |
| `Page::path()` | Returns the current request path (e.g. `'/products/hat'`) |

---

## SSR + Seamless SPA Navigation

Configure `"navigation"` in `lyn.json`:

- **`"spa"` (default)**:
  - The initial request is full server-rendered HTML (works without JS, full SEO).
  - Subsequent same-origin link clicks fetch the next page and swap only the deepest changed layout slot.
  - Shared layout islands keep their client state (open menus, search inputs, audio players stay intact).
  - Handles browser Back/Forward, scroll restoration, `aria-current="page"`, focus management, and link prefetching on hover.
- **`"ssr"`**:
  - Every link is a standard full-page navigation. Static pages ship **0 bytes of JavaScript**.

### Programmatic Navigation (`navigate()`)

Inside any event handler:

```php
// SPA navigation
<button onClick={() => navigate('/products?q=' . urlencode($query))}>Search</button>

// Replace history entry (no Back button clutter)
<button onClick={() => navigate('/step/2', replace: true)}>Next</button>

// Full page reload (use after sign-in / sign-out so layouts re-render)
<button onClick={async () => { await sign_out(); navigate('/login', reload: true); }}>
    Sign Out
</button>
```

### Opting Links Out & Loading Indicator
- Add `data-reload`, `target="_blank"`, `download`, or `rel="external"` to any `<a>` tag to force a full page load.
- While an SPA navigation is in flight, Lyn sets `html[data-lyn-loading]` so you can style a top progress bar in CSS.
- Browser JS can listen for `lyn:navigate` (cancelable) and `lyn:navigated` events on `document`.
