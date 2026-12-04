# Lyn

Write components as PHP functions with JSX. Lyn renders them to HTML on the server and compiles the parts
that change into small, dependency-free JavaScript.

## The rules

- **A capitalized function is a component.** `function Counter(...)` returns JSX; `<Counter initial={3} />` renders it.
- **A lowercase function is plain PHP.** `function pluralize(...)` stays a normal function.
- **`state()` makes a value reactive.** `$count = state(0)` renders `0` on the server; event handlers change it in
  the browser and everything that reads it updates.
- **A function an event handler calls runs on the server.** If `onClick` calls `saveNote($text)` and `saveNote`
  is a `.lyn` function (in this file or another file of the project), the browser sends the arguments to PHP
  and waits for the result. There is no attribute or keyword to add.
- **Components with no state and no event handlers ship no JavaScript.**
- **`context()` is state every island shares.** `$cart = context('cart', [])` in two components gives both the
  same value: when one changes it, the other updates. See [Context](#context-values-every-component-can-reach).
- **A component in the `Pages` folder is a page.** `Pages/Blog/Post.lyn` with `Post(string $slug)` answers
  `/blog/post/{slug}`. The server renders the first visit; after that, links swap pages in place. See
  [Pages and navigation](#pages-and-navigation).

## Example

```php
<?php

function saveNote(string $text): string
{
    file_put_contents(__DIR__ . '/note.txt', $text);
    return 'Saved at ' . date('H:i:s');
}

function pluralize(int $n, string $word): string
{
    return $n === 1 ? "1 {$word}" : "{$n} {$word}s";
}

function Notes(int $initial = 0): mixed
{
    $count = state($initial);
    $text = state('');
    $status = state('');

    return (
        <div class="notes">
            <p>{pluralize($count, 'click')}</p>
            <button onClick={() => $count++}>+</button>
            <button onClick={() => $count = $initial}>Reset</button>

            <input value={$text} onInput={(e) => $text = e.target.value} />
            <button onClick={() => $status = saveNote($text)} disabled={trim($text) === ''}>Save</button>
            <p>{$status}</p>
        </div>
    );
}
```

What happens to each piece:

| Code | Where it runs |
| --- | --- |
| The body of `Notes` | Once, on the server, to produce the HTML |
| `{pluralize($count, 'click')}` | On the server for the first render, then compiled to JavaScript and re-run in the browser when `$count` changes |
| `onClick={() => $count++}` | In the browser |
| `saveNote($text)` inside a handler | On the server; the handler waits for the result |
| `$initial` inside a handler | Its server value is sent with the page, because the handler reads it |

Functions used only in server-rendered markup are never sent to the browser and can't be called over HTTP.

## Projects: many files, many people

A real app is a folder of `.lyn` files, usually one folder per feature or team. A `lyn.json` at the root
says where they are:

```json
{
    "sources": { "ui": "App\\Ui" },
    "cache": ".lyn-cache"
}
```

Files use PHP's own namespaces and `use function`, and the namespace follows the folder, the way PSR-4 works
for classes (`ui/Cart/Cart.lyn` declares `namespace App\Ui\Cart;`):

```php
<?php
// ui/Cart/Cart.lyn
namespace App\Ui\Cart;

use function App\Ui\Design\{Card, Badge};   // components from the design-system team's folder
use function App\Ui\format_money;          // compiled to JavaScript too, because reactive markup uses it

function Cart(array $products): mixed
{
    $message = state('');
    return (
        <Card title="Your cart">
            ...
            <button onClick={() => $message = place_order($quantities)}>Place order</button>
        </Card>
    );
}
```

`place_order()` lives in `ui/Cart/actions.lyn` and runs on the server because a handler calls it.
[examples/team-app](examples/team-app) is the full example.

What the compiler checks across files, with `file:line:column` and a suggested fix:

- **Props**: `<Card titel="x">` is "`<Card>` has no prop 'titel'. Did you mean 'title'?"; a missing prop without
  a default, and children passed to a component that takes none, are errors too. When the design-system team
  renames a prop, `lyn check` lists every call site that breaks.
- **Names**: an unknown component or function suggests the `use function` line, or a near spelling.
- **Duplicates**: two files declaring the same name, and a file whose namespace doesn't match its folder.
- **Server functions**: a parameter the browser can't send (an object type) is reported where it's declared,
  with the handler that calls it.

Handlers can be passed down: `<Button onClick={() => $count++} />` works whether `Button` is static or
interactive; `Button` puts `onClick={$onClick}` on its `<button>`.

Only changed files and the files that use what changed are recompiled. Compiled files load each other on
demand, so a page pays only for the components it renders. `lyn cache` freezes everything for production:
the source files aren't even checked for changes.

[docs/teams.md](docs/teams.md) covers folder conventions, reviewing server functions, and CI.

## Pages and navigation

A `Pages` folder in the first source folder (`ui/Pages`, `resources/lyn/Pages` in Laravel) turns its
components into pages. The file is the URL, and the component is named like its file:

| File | Component | URL |
| --- | --- | --- |
| `Pages/Index.lyn` | `Index()` | `/` |
| `Pages/AboutUs.lyn` | `AboutUs()` | `/about-us` |
| `Pages/Products/Index.lyn` | `Index(string $sort = 'name')` | `/products`, `/products?sort=price` |
| `Pages/Products/Show.lyn` | `Show(string $sku)` | `/products/show/{sku}` |
| any file | `#[Route('/products/{sku}')] Product(string $sku)` | `/products/{sku}` |

- **Props come from the URL.** Required parameters become path segments; optional ones are read from the query
  string. Values are converted to the declared type (`int`, `float`, `bool`, `string`; `array` from the query
  only): `/u/seven` doesn't match `User(int $id)`, and a malformed query value falls back to the default.
- **`#[Route('/path/{param}')]`** (`use Lyn\Route;`) gives any component a URL of your choosing, inside the
  pages folder or not. Every `{param}` must be a parameter, and every required parameter must be in the path.
- **`Layout.lyn`** (`Layout(mixed $children = null)`) wraps every page in its folder and the folders below.
  Layouts nest: `Pages/Layout.lyn` around `Pages/Blog/Layout.lyn` around the post.
- **`NotFound.lyn`** in the pages folder renders, with status 404, for URLs no page matches.
- **Literal segments win over parameters**: `/blog/draft` beats `/blog/{slug}`. Two pages wanting the same URL,
  a page file declaring a different component, and similar mistakes are reported by `lyn check`.

Inside a page or layout, `Lyn\Page` sets what belongs to the whole document:

```php
Page::title("Post: {$slug}");                  // the page's title wins over its layouts'
Page::head('<meta name="description" content="...">');  // raw HTML for <head>, deduplicated
Page::status(410);
Page::redirect('/login');                       // stops rendering; 302 (or pass a status)
$post = find_post($slug) ?? Page::notFound();   // stops rendering; shows NotFound with 404
Page::url('Post', ['slug' => 'hello']);         // '/blog/hello'; names resolve like PHP names
Page::path();                                   // '/blog/hello'
```

### SSR, then SPA

`"navigation"` in `lyn.json` picks how links behave:

- **`"spa"` (default):** the first request is a normal server-rendered page, so it works without JavaScript and
  search engines see everything. After that, a click on a same-site link fetches the next page, and the browser
  swaps in only what changed: whatever is inside the deepest layout both pages share. That layout's islands keep
  their state (an open menu stays open, a playing audio player keeps playing). Back and forward, scroll position,
  focus (to the new page's `<h1>`), screen reader announcements, `aria-current="page"` on links to the current
  page, and prefetching on hover are handled.
- **`"ssr"`:** every link is a full page load. Pages without islands ship no JavaScript at all.

It falls back to a full page load by itself whenever a swap isn't safe: a response that isn't a Lyn page, a
new deploy (the runtime version changed), a link with `target`, `download`, `rel="external"` or `data-reload`,
or a modifier-key click. In event handlers, `navigate('/products?q=' . urlencode($q))` goes to another page the
same way. JavaScript can listen for `lyn:navigate` (cancelable) and `lyn:navigated` on `document`, and
`html[data-lyn-loading]` is set while a page loads, for a progress style.

Standalone, `public/index.php` is the whole app (see [examples/site](examples/site)):

```php
\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')->run();
```

In Laravel each page becomes a route behind the `web` middleware: see [docs/laravel.md](docs/laravel.md#pages).

## Context: values every component can reach

Some values belong to the whole page rather than to one component: the signed-in user, the locale, a cart.
Passing them down as props through every layer is tedious, so the app sets them once and any component reads
them:

```php
// public/index.php, or a Laravel service provider: before pages render
use Lyn\Context;

Context::set('locale', 'en');
Context::define('user', fn () => current_user_summary());   // computed on first use, once per request

// any component or server function
$user = Context::get('user');
```

`Context::get()` is plain server-side PHP: nothing goes to the browser.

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

## Hot reloading

`lyn serve` reloads as you work. Saving a `.lyn` file updates open pages in place: islands keep their state
(an open menu, a half-filled form, a counter), as do context values and the scroll position. Saving a
stylesheet in `public/` reloads only the stylesheets. A file that doesn't compile shows its error, with file,
line and column, over the page, which stays as it was until you save the fix. `--no-hot` turns it off.

- **How state is kept:** the browser fetches the page again and matches islands by component and position. A
  state variable keeps its value unless its type changed (from a string to an array, say); new state starts
  from its initial value.
- **How changes are detected:** pushed, with the `lyn-hmr` binary; polled without it (below).
- **In Laravel** it is on when `APP_ENV=local` and `APP_DEBUG=true` (`LYN_HMR=false` to turn it off). Blade
  view changes count too: Lyn pages update in place, and Blade pages with islands reload.
- **Standalone**, `\Lyn\Http\App::fromConfig(...)->hot(__DIR__)` turns it on for development; never in
  production.

### Pushed updates: the `lyn-hmr` binary

Without it, each open tab asks `/_lyn/hmr` for a fingerprint of the sources twice a second, and PHP scans the
folders to answer. With it, changes are pushed the moment you save:

```bash
vendor/bin/lyn hmr install   # downloads this machine's build from GitHub releases, checked against its SHA-256
vendor/bin/lyn hmr           # shows the binary in use and its version
```

`lyn serve` then runs it on the port you browse to, with PHP's server on a private port behind it. The binary
watches the files and streams each change to open pages over Server-Sent Events, and passes every other
request through to PHP. Because it's one port and plain HTTP, it works over SSH port forwarding, a remote dev
box or a container. When it's missing, or with `--poll`, pages poll as before.

- **Platforms:** macOS (Apple silicon and Intel), Linux and Windows (x64 and ARM64). It is one self-contained
  Go program with no dependencies, in [`hmr/`](hmr/).
- **Build it yourself:** `hmr/build.sh v1.0.0` builds every platform into `bin/hmr/`. It needs Go 1.24 or
  later: older Go makes macOS builds that recent macOS refuses to run. A version tag on GitHub does the same
  and attaches the builds to the release.
- **Point at a binary:** set `LYN_HMR_BIN=/path/to/lyn-hmr`. Lyn also looks for `lyn-hmr` on the `PATH`.
- **In Laravel:** `php artisan lyn:serve` (see [docs/laravel.md](docs/laravel.md)).
- **By hand,** in front of any server:

  ```bash
  lyn-hmr -listen 127.0.0.1:8080 -upstream 127.0.0.1:8081 -code ui -views resources/views -css public
  ```

  `-code` takes source folders (their `.lyn` files) or single files, `-views` template folders (`.php`), and
  `-css` stylesheet folders. A command after `--` is started as the upstream server and stopped with the
  binary. Without `-upstream` it serves only `/_lyn/hmr`, with CORS, so a page served elsewhere can point its
  `lyn-hmr` meta tag at it.
- **Check what a page uses:** `window.__lyn.hmrMode()` in the browser console returns `'push'` or `'poll'`.

## Laravel

```bash
composer require lyn/lyn
```

Put components in `resources/lyn` (namespace `App\Ui`), then use them from Blade:

```blade
@lyn('Cart', ['products' => $products])
```

The package registers the server-function route behind the `web` middleware (session, `auth()`, CSRF), adds the
scripts to pages that need them, turns validation, authorization and not-found exceptions into the right
HTTP status for the browser, and adds `php artisan lyn:check`, `lyn:list`, `lyn:cache`, `lyn:clear`
and `make:lyn Cart/LineItem --island`. See [docs/laravel.md](docs/laravel.md).

## CLI

Commands take a project (a directory, or a `lyn.json`; the current directory's by default) or a single file.

```bash
# Every problem in every file, with file:line:column; exit code 1 if any.
# --format=github turns them into annotations on the pull request; --format=json for other tools.
./bin/lyn check examples/team-app

# Pages and their URLs, components with their props, and every server function with the handlers that call it
./bin/lyn list examples/site

# Development server: hot reloading (saved files update open pages, which keep their state), server function
# errors in the browser console. A project with pages is served whole, with public/ for static files;
# otherwise --root=App is rendered at /.
./bin/lyn serve examples/site --port=8080

# New component file in the right folder with the right namespace
./bin/lyn make Cart/LineItem examples/team-app --island

# Production: compile everything and freeze the cache; clear to undo
./bin/lyn cache examples/team-app
./bin/lyn clear examples/team-app

# Show the PHP and JavaScript one file compiles to
./bin/lyn compile examples/app.lyn

# Static build into dist/
./bin/lyn build examples/app.lyn --out=dist --root=App --title="Lyn Showcase"
```

A static build has no PHP behind it, so server function calls in it fail. `build` warns when there are any.

## Running it in your own PHP app

```php
<?php
// public/index.php
require __DIR__ . '/../lyn/src/Autoloader.php';
\Lyn\Autoloader::register();

use Lyn\Lyn;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;

session_start();
$app = __DIR__ . '/../app.lyn';

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === Lyn::DEFAULT_RPC_PATH) {
    ServerRegistry::configure(guard: function (string $function, array $args): bool {
        if (!isset($_SESSION['user_id'])) {
            throw new RpcError('Please sign in', 401);
        }
        return true;
    });
    Lyn::serveRpc($app);
    exit;
}

echo Lyn::renderPage($app, 'App', title: 'My app', inlineRuntime: true);
```

`renderPage` compiles the file on first use and caches the result until the file (or Lyn) changes. Pass
`runtimePath: '/lyn.js'` instead of `inlineRuntime: true` to serve `runtime/lyn.js` as a cached file.

For a project, pass a `Project` instead of a path: `$app = \Lyn\Project::fromConfigFile(__DIR__ . '/../lyn.json');`.
To put components inside pages another template engine renders (Twig, plain PHP), use `Lyn\Integration\Islands`:
`$islands->render('Cart', [...])` where a component goes, and `$islands->inject($html)` (or `scripts()`) at the end.

### Server functions are public endpoints

Every function an event handler calls can be called by anyone who can reach the page, with any arguments.
Treat it like a controller action:

- **Check permissions** in the function, or for all of them with `ServerRegistry::configure(guard: ...)`. The guard
  receives the function name and raw arguments; return `false` (403) or throw `RpcError` to refuse.
- **Declare parameter types.** Arguments are checked against them before the call (`int`, `float`, `string`,
  `bool`, `array`, nullable and union types of these, or `mixed`). A function with a parameter the browser can't
  send, such as an object, is refused when the file loads.
- **Throw `RpcError` for messages meant for the user**: `throw new RpcError('Name is taken', 409)`. A handler can
  catch it with `try { ... } catch (\Throwable $e) { $error = $e->getMessage(); }`.
- **Other exceptions are hidden**: the browser gets "Server function save() failed" and the real error goes to
  `error_log` (or `ServerRegistry::configure(logger: ...)`). The dev server turns on `debug: true` to show it.

Requests must be `POST` with `Content-Type: application/json` and an `X-Lyn-Rpc: 1` header, and cross-origin
requests are refused. Together these block cross-site form posts (CSRF). Bodies over 1 MiB are refused
(`configure(maxBodyBytes: ...)`).

## PHP in the browser

Handlers and markup that depend on state are compiled to JavaScript, with a small runtime that keeps PHP's
behaviour: `"5" + 1` is `6`, `"a" . 1` is `"a1"`, `0 == "a"` is `false`, `"0"` is falsy, arrays are values, and
`foreach`, `match`, `switch`, `??`, `?:`, `isset`, `empty`, closures and string interpolation work as in
PHP. `tests/ParityTest.php` runs about 170 expressions through both PHP and Node and requires identical results.

These PHP functions are available in the browser:

> abs, array_chunk, array_column, array_combine, array_diff, array_fill, array_filter, array_flip, array_intersect,
> array_is_list, array_key_exists, array_key_first, array_key_last, array_keys, array_map, array_merge, array_pop,
> array_product, array_push, array_reduce, array_reverse, array_search, array_shift, array_slice, array_sum,
> array_unique, array_unshift, array_values, boolval, ceil, count, explode, floatval, floor, fmod, htmlspecialchars,
> implode, in_array, intdiv, intval, is_array, is_bool, is_float, is_int, is_null, is_numeric, is_scalar,
> is_string, json_decode, json_encode, lcfirst, ltrim, max, mb_strlen, mb_strtolower, mb_strtoupper, mb_substr,
> min, mt_rand, nl2br, number_format, pi, pow, rand, random_int, range, round, rsort, rtrim, sort, sprintf, sqrt,
> str_contains, str_ends_with, str_pad, str_repeat, str_replace, str_split, str_starts_with, strcasecmp, strcmp,
> stripos, strlen, strpos, strrev, strtolower, strtoupper, strval, substr, substr_count, time, trim, ucfirst,
> ucwords, usort

Your own functions (from any file of the project) can be used too, as long as their bodies only use these. Anything else (a
database call, `date()`, a class) is a compile error that points at the line, unless it is called from an event
handler, where it simply runs on the server.

Handlers can also use browser APIs directly: `e.target.value`, `e.preventDefault()`, `alert()`, `setTimeout()`,
`fetch()`, `localStorage` and similar.

## Limits

- **State is set at the top of a component** (`$x = state(...)`, not inside `if` or loops) and only changes in
  event handlers.
- **A value computed from state must be one assignment** (`$total = $price * $qty;`) so the browser can recompute
  it. Building it across several statements or inside `if` is a compile error that suggests `?:` or `match`.
- **Markup that re-renders in the browser can't contain components** (for example `<Item />` inside
  `array_map` over state). Use HTML elements there.
- **A handler received as a prop can only be attached to an element** (`onClick={$onClick}`), outside markup
  that re-renders in the browser. The child can't call it from its own handler, though the same element can
  have both (`onChange={$onChange} onClick={() => $on = !$on}`).
- **Lists re-render as a whole**: a list driven by state is rebuilt when it changes, so an `<input>` inside it
  loses focus while typing.
- **Mixed array keys**: a PHP array with string keys followed by integer keys keeps its order in PHP, but in the
  browser integer keys come first (JavaScript objects order them that way). Lists and string-keyed maps behave
  the same in both.
- **State and captured values must be JSON**: scalars and arrays. Objects, closures and `INF` are reported as
  errors when the page renders.

## Editor support

`editors/vscode` has syntax highlighting, snippets, live diagnostics on unsaved text that underline the exact
spot of a compile error, go to definition for components and functions across files, and hovers with
signatures and where things are declared. Files in a project (a `lyn.json` above them, or a Laravel app's
`resources/lyn`) are checked against the whole project.

## Tests

```bash
php tests/run.php
```

Node.js is needed for the browser, parity and island tests; they are skipped without it. The Laravel adapter is
tested against stand-ins for the few Laravel classes it uses; Laravel itself is not a dependency.
