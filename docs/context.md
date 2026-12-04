# Context: values every component can reach

Some values belong to the whole page rather than to one component: the signed-in user, the locale, a cart.
Passing them down as props through every layer is tedious, so the app sets them once and any component reads
them:

```php
// app/boot.php, named by "bootstrap" in lyn.json, or a Laravel service provider: before pages render
use Lyn\Context;

Context::set('locale', 'en');
Context::define('user', fn () => current_user_summary());   // computed on first use, once per request

// any component or server function
$user = Context::get('user');
```

`Context::get()` is plain server-side PHP: nothing goes to the browser.

Put this setup in a bootstrap file and name it in `lyn.json`, so every entry point runs it: `lyn serve`,
`public/index.php` (through `\Lyn\Http\App`) and Laravel. `lyn serve` doesn't run `public/index.php`, so
setup written there is skipped in development.

```json
{
    "sources": { "ui": "App\\Ui" },
    "bootstrap": "app/boot.php"
}
```

The file runs once per request (once per process for long-running servers), before any page or server function,
so it is also the place for `ServerRegistry::configure()`, session settings and error handlers.

**Shared state.** In a component, `$cart = context('cart', [])` is like `state()`, except that every island on the
page naming `'cart'` shares one value. When the product page's "Add to cart" handler changes `$cart`, the cart
count in the layout updates too:

```php
// Pages/Layout.lyn
$cart = context('cart', []);
<span class="cart">Cart: {array_sum($cart)}</span>

// Pages/Products/Product.lyn
$cart = context('cart', []);
<button onClick={() => $cart[$sku] = ($cart[$sku] ?? 0) + $qty}>Add to cart</button>
```

- The first render takes the value from `Context::set()`/`define()` if the app set one, else from the default.
- In the browser the value lives as long as the page: it survives navigating in place (`spa`), and islands on the
  next page start from it rather than from the server's default. A full page load starts over from the server.
  To keep it longer, save it with a server function (into the session or the database) and set it again with
  `Context::define()`.
- The rules of `state()` apply: declare it at the top of the component and change it only in event handlers.
  The name is a plain string (`'cart'`, `'ui.theme'`). The value must be JSON (scalars and arrays).
