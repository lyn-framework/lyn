# PHP in the browser

Handlers and markup that depend on state are compiled to JavaScript, with a small runtime that keeps PHP's
behaviour: `"5" + 1` is `6`, `"a" . 1` is `"a1"`, `0 == "a"` is `false`, `"0"` is falsy, arrays are values, and
`foreach`, `match`, `switch`, `??`, `?:`, `isset`, `empty`, closures and string interpolation work as in
PHP. `tests/ParityTest.php` runs about 170 expressions through both PHP and Node and requires identical results.

These PHP functions are available in the browser:

> abs, array_chunk, array_column, array_combine, array_diff, array_fill, array_filter, array_flip,
> array_intersect, array_is_list, array_key_exists, array_key_first, array_key_last, array_keys, array_map,
> array_merge, array_pop, array_product, array_push, array_reduce, array_reverse, array_search, array_shift,
> array_slice, array_sum, array_unique, array_unshift, array_values, boolval, ceil, count, explode, floatval,
> floor, fmod, htmlspecialchars, http_build_query, implode, in_array, intdiv, intval, is_array, is_bool,
> is_float, is_int, is_integer, is_null, is_numeric, is_scalar, is_string, join, json_decode, json_encode,
> key_exists, lcfirst, ltrim, max, mb_strlen, mb_strpos, mb_strtolower, mb_strtoupper, mb_substr, min, mt_rand,
> nl2br, number_format, pi, pow, rand, random_int, range, rawurlencode, round, rsort, rtrim, sizeof, sort,
> sprintf, sqrt, str_contains, str_ends_with, str_pad, str_repeat, str_replace, str_split, str_starts_with,
> strcasecmp, strcmp, stripos, strlen, strpos, strrev, strtolower, strtoupper, strval, substr, substr_count,
> time, trim, ucfirst, ucwords, urlencode, usort

A page only downloads the ones its components call, and the ones those call in turn: the compiler knows them,
so they're sent with the page's component code rather than in `lyn.js`. A page that formats a price with
`number_format()` gets that function (about 0.4 KB) and nothing else from this list. The rest of the runtime
works the same way (see [What a page downloads](#what-a-page-downloads)).

Your own functions (from any file of the project) run in the browser too when their bodies only use these. One
that uses anything else (a database call, `date()`, a class) runs on the server: markup that updates in the
browser asks the server for its value, and an event handler calls it there (see
[Functions the browser can't run](components.md#functions-the-browser-cant-run)). Only a PHP function from
outside this list, called straight from markup, is a compile error: call it from a function of your own.

Handlers can also use browser APIs directly: `e.target.value`, `e.preventDefault()`, `alert()`, `setTimeout()`,
`fetch()`, `localStorage` and similar. The rule for dots and arrows:

- **Browser names use JavaScript's dots**: the event (`e.target.value`), and globals such as `document`,
  `window` and `localStorage` (`document.getElementById('x').classList.add('open')`). You can assign to them:
  `document.body.className = 'dark'`.
- **Your variables use PHP's `->`**: in PHP, `$el.value` joins two strings, so write `$el->value`. A handler
  variable that holds a browser value has its properties and methods that way:

```php
<button onClick={() => {
    $ta = document.getElementById('body');
    $ta->focus();
    $ta->setSelectionRange(0, 0);
    $start = $ta->selectionStart;
}}>Edit</button>
```

## What a page downloads

A page without islands downloads no JavaScript, unless it navigates in place (`"navigation": "spa"`). A page
with islands loads the core runtime, `lyn.js`, plus whatever its components use. Sizes are minified and
gzipped:

| What | Size | When the page gets it |
| --- | --- | --- |
| Core: islands, state, text and attribute updates, PHP's operators | 5.3 KB | Islands on the page; the same file everywhere, cached once |
| Blocks: markup built in the browser (`{$open ? <p>...</p> : null}`, keyed lists, row templates) | 7.8 KB | A component has such markup |
| Context: `context('cart', ...)` shared across islands | 0.5 KB | A component uses `context()` |
| Server calls: handlers and markup calling server functions | 1.3 KB | A handler or markup calls one |
| PHP functions (`number_format()`, `array_map()`, ...) | about 0.2 to 0.8 KB each | A component calls them in the browser |
| Navigation in place | 3.0 KB | `"navigation": "spa"` |
| Hot reloading | 2.4 KB | Development only |

So a counter is about 5.4 KB of JavaScript in all. A server-rendered shop page with a cart shared across
islands and SPA navigation is about 9.3 KB: the example site's pages load 5.3 KB of core, 3.0 KB of
navigation and about 1 KB of components with what they use. Navigation and hot reloading are files of their
own (`lyn.js?part=nav`, `lyn.js?part=hmr`), cached like the core. The rest comes inline, in front of the
page's component code, which the compiler also stores minified. A page that arrives by navigation brings what its components need, and code the browser
already has is kept rather than run again.
