# Pages and navigation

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
  On a lowercase function it makes a [JSON endpoint](endpoints.md) instead.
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

## SSR, then SPA

`"navigation"` in `lyn.json` picks how links behave:

- **`"spa"` (default):** the first request is a normal server-rendered page, so it works without JavaScript and
  search engines see everything. After that, a click on a same-site link fetches the next page, and the browser
  swaps in only what changed: whatever is inside the deepest layout both pages share. That layout's islands keep
  their state (an open menu stays open, a playing audio player keeps playing). Back and forward, scroll position,
  focus (to the new page's `<h1>`), screen reader announcements, `aria-current="page"` on links to the current
  page, and prefetching on hover are handled.
- **`"ssr"`:** every link is a full page load. Pages without islands ship no JavaScript at all, and pages with
  them skip the 3.0 KB that navigation takes (see [What a page downloads](php-in-the-browser.md#what-a-page-downloads)).

It falls back to a full page load by itself whenever a swap isn't safe: a response that isn't a Lyn page, a
new deploy (the runtime version changed), a link with `target`, `download`, `rel="external"` or `data-reload`,
or a modifier-key click. In event handlers, `navigate('/products?q=' . urlencode($q))` goes to another page the
same way; `navigate($url, replace: true)` replaces the history entry, and `navigate($url, reload: true)` loads the
whole page, so the layouts render again. Use it after signing in or out, when the header should change too:
`navigate(signIn($email, $password), reload: true)`. JavaScript can listen for `lyn:navigate` (cancelable) and `lyn:navigated` on `document`, and
`html[data-lyn-loading]` is set while a page loads, for a progress style.

Standalone, `public/index.php` is the whole app (see [examples/site](../examples/site)):

```php
\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')->run();
```

In Laravel each page becomes a route behind the `web` middleware: see [Lyn in Laravel](laravel.md#pages).
