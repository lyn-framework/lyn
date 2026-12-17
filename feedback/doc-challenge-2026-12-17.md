# Docs-only challenge: Lyn PHP (2026-12-17)

## 1. Summary

I built one app from the docs only, using `lyn new`, a Composer path repository and `lyn serve` on :9200. It has 30+ pages and 14 JSON endpoints:

- **Server rendering:** a 9-level component chain and a recursive tree (depth 50, 2,001 nodes; also tested at depth 5,000 and 20,051 nodes). A 15-branch if/elseif classifier over null, 0, -0.0, 2^53+1, `PHP_INT_MAX` and 0.1+0.2. Triple-nested loops with `continue`/`break`, and a 10,000-row table with filter, sort and pagination on the server.
- **Parsing:** a CSV parser, an expression parser and a markdown-like renderer, written once in browser-safe PHP and run on both sides (server functions, `#[Route]` endpoints and reactive markup).
- **Parity:** a page that evaluates 209 PHP expressions on the server and in the browser and compares them exactly.
- **Client logic:** a nested-state project/task editor with client-side validation, a quick-add syntax parser, reorder, keyed rows and search, and a 10k-row client-side list.
- **Multi-step flows:** a 4-step session wizard, a handler → server function → state → second server function chain, `live()` across two browsers, `call()` uploads with `$progress`, auth gates, rate limits, `Page::redirect` and the error and 404 pages.
- **Hostile input:** HTML/JS injection, URL-scheme tricks, `\0` and other control characters, lone surrogates, 1 MB strings, 200 KB URLs and 64+ level JSON.

I drove the browser with headless Chrome over CDP (`tools/drive.mjs`).

| Category | High | Medium | Low | Total |
|---|---|---|---|---|
| Bug | 1 | 3 | 5 | 9 |
| Crash | 1 | 0 | 0 | 1 |
| Parity | 0 | 2 | 1 | 3 |
| Security | 0 | 0 | 0 | 0 |
| Perf | 0 | 0 | 2 | 2 |
| Doc gap | 0 | 2 | 5 | 7 |
| Doc wrong | 0 | 2 | 4 | 6 |
| **Total** | **2** | **9** | **17** | **28** |

**Top 5 findings**

1. **DC-01 (Bug, High).** In a scaffolded app under `lyn serve`, writes to `$_SESSION` from `.lyn` code are silently lost because nothing starts the PHP session. The README's own headline `add_to_cart()` example never gets past one add.
2. **DC-02 (Crash, High).** Spreading a PHP array that isn't a list into an array literal with only positional items throws `TypeError: $x is not iterable` in the browser. `[...array_filter(...), $x]` and `[...$tasks, $new]` after a removal both hit this. The handler silently does nothing.
3. **DC-03 (Parity, Medium).** Integers above 2^53 lose precision in the browser and go back to the server corrupted. `state(9007199254740993)` renders correctly in the SSR HTML, changes to `...992` on load, and an RPC sends `9007199254740992`.
4. **DC-06 (Bug, Medium).** A lone UTF-16 surrogate, which the browser's documented UTF-16 `substr()` creates when it cuts an emoji, makes any server-function call fail with "Invalid JSON in request body".
5. **DC-07 (Bug, Medium).** A keyed row that holds the focus loses it when the list reorders it (reverse, rotate, move up). The docs promise keyed rows keep their focus and caret.

## 2. Findings

### DC-01: `$_SESSION` writes in `.lyn` code are silently lost (README hero example broken)
- **Category / severity:** Bug, High
- **Docs:**
  - `README.md:16-20`, the headline example: `function add_to_cart(...) { $_SESSION['cart'][$sku] = ($_SESSION['cart'][$sku] ?? 0) + $qty; return array_sum($_SESSION['cart']); }`
  - `llms.txt:48`: "read server-only values (`$_SESSION`, the database) in the parent"
  - `limits.md:8-11` names `$_SESSION` as the server value to read.
- **Repro:** I pasted the README example verbatim into `ui/Pages/Readme.lyn` of a `lyn new` app (scaffolded `public/index.php` = `App::fromConfig(...)->run()`, served with `lyn serve`). In the browser I clicked "+", then "Add to cart" twice.
  ```
  a: "2 × 19.99 = 39.98 ... 2 in your cart"
  b: "2 × 19.99 = 39.98 ... 2 in your cart"      <- expected 4
  log: {"fn":"App\\Ui\\Pages\\add_to_cart","args":["HAT",2]} -> 200 {"ok":true,"result":2}   (twice)
  ```
  The minimal version is `function pure_bump(): int { $_SESSION['p'] = ($_SESSION['p'] ?? 0) + 1; return $_SESSION['p']; }`, called three times with the same cookie:
  ```
  {"ok":true,"result":1}
  {"ok":true,"result":1}
  {"ok":true,"result":1}
  -rw-------  0 bytes  .../T/sess_00f88f9ac3016e129a47e7b68094b069
  ```
  A probe that reads before writing shows the session isn't started:
  ```
  Warning: Undefined global variable $_SESSION in .../.lyn-cache/compiled/ui_Pages_Sess.e419eade74.php on line 73
  {"ok":false,"error":"TypeError: array_keys(): Argument #1 ($array) must be of type array, null given (ui/Pages/Sess.lyn:73)"}
  ```
  Writes to `$_SESSION` made before a `Lyn\Auth\Session::get/put` call in the same request are also wiped, because that call starts the session and replaces `$_SESSION`. In a page, `$_SESSION['pageHits'] = ... + 1;` followed by `{$_SESSION['pageHits']}` rendered empty.
- **Expected vs actual:** `$_SESSION` should behave like PHP's session, as the README and llms.txt imply. Instead, writes vanish without an error. Adding `\Lyn\Auth\Session::start();` to `app/boot.php` (from `auth-and-middleware.md:104-107`) makes it work (`1, 2, 3`), and so does using the `Session::get/put` API. No doc says this is required.
- **Reproduced:** 5 times (README page in the browser; `pure_bump` by curl twice; `sess_bump`; `sess_probe`). The workaround was confirmed once.

### DC-02: Spread of a non-list array crashes in the browser
- **Category / severity:** Crash (browser), High
- **Docs:** `php-in-the-browser.md:3-8`: "a small runtime that keeps PHP's behaviour ... Arrays keep their keys in the order they were added". The doc examples use spread throughout (`[...$tasks, [...]]`, `components.md:529`).
- **Repro:** These are pure functions used in reactive markup (`ui/Pages/Bisect.lyn`):
  ```php
  function d3(int $t): array { $x = [1 => 'a']; return [...$x]; }
  function d4(int $t): array { $x = array_filter([1, 0, 2]); return [...$x, $t]; }
  function d5(int $t): array { $x = [0 => 'a', 'k' => 'b']; return [...$x, $t]; }
  function d1(int $t): array { $x = [5 => 'a']; return [...$x, 'b' => $t]; }   // works
  ```
  After a state change:
  ```
  [Lyn] <App\Ui\Pages\Bisect> updating text binding 3 failed: TypeError: $x is not iterable
      at __pe.fn.App\Ui\Pages\d3 (lyn:///ui/Pages/Bisect.lyn.Bisect.js:41:14)
  (same for bindings 4 and 5)
  ```
  PHP gives `[0=>'a']`, `[0=>1,1=>2,2=>t]`, and so on. The same crash happens in a real handler (`ui/Pages/Client.lyn`). I deleted a task with `array_filter` (no `array_values`, which is valid PHP), then quick-added a task to the same project with `[...$p['tasks'], $task]`:
  ```
  error: [Lyn] <App\Ui\Pages\Client> submit handler failed: TypeError: $p.tasks is not iterable
  ```
  The UI doesn't change and the new task is silently dropped.
- **Expected vs actual:** Expected PHP semantics, with integer keys renumbered. Actual: a TypeError whenever the literal has no string-keyed item and the spread operand isn't a 0-based list.
- **Reproduced:** 5 times (`d3`, `d4`, `d5`, `cases_arr`, Client page).

### DC-03: Integers above 2^53 are corrupted in the browser and sent back to the server corrupted
- **Category / severity:** Parity, Medium
- **Docs:** Not documented. `limits.md:25-29` covers only whole-number floats.
- **Repro:** `$in = state([... 'big' => 9007199254740993 ...])` in `ui/Pages/Parity.lyn`. The SSR HTML state is `"big":9007199254740993`. On load the browser re-renders, and the text changes from the PHP value to the browser value:
  ```
  num.big       PHP: int(9007199254740993)       BRW: int(9007199254740992)
  json.je_big   PHP: "9007199254740993"          BRW: "9007199254740992"
  json.jd_bigint  json_decode('9007199254740993')  PHP: int(9007199254740993)  BRW: int(9007199254740992)
  ```
  The value the handler sends to a server function, as captured from `fetch`:
  ```
  {"fn":"App\\Ui\\Pages\\parity_server","args":[{"tick":0,... "big":9007199254740992, ...}]}
  ```
  On the server side, a JSON body with `{"i":99999999999999999999}` for `int $i` gets `400 "argument #1 ($i) must be of type int, string given"`. The client sent a number.
- **Expected vs actual:** Expected either PHP-exact integers or a documented limit and an error. Actual: silent precision loss that reaches the database through RPC (for example, 64-bit IDs).
- **Reproduced:** 3 times.

### DC-04: "One past `PHP_INT_MAX` is a float on both sides" is not true in the browser
- **Category / severity:** Doc wrong, Medium
- **Docs:** `limits.md:27-28`: "A float with a fraction, `-0.0` and one past `PHP_INT_MAX` are floats on both sides."
- **Repro:** `'int_max_plus' => PHP_INT_MAX + 1` in a pure function rendered through `dump()` (`ui/Lib/cases.lyn`):
  ```
  num.int_max_plus   PHP: float(9.2233720368548E+18)   BRW: int(9007199254740992)
  ```
- **Expected vs actual:** Expected a float 9.22e18 on both sides. In the browser it's an `is_int` value of 2^53.
- **Reproduced:** 3 runs of the parity page.

### DC-05: `%` with a float operand, and string increment, differ from PHP in the browser
- **Category / severity:** Parity, Medium
- **Docs:** `php-in-the-browser.md:3-5`: "keeps PHP's behaviour ... PHP's operators" (also `README` "PHP's operators" in the size table).
- **Repro:** These are in `cases_depr()` in `ui/Lib/cases.lyn`:
  ```
  depr.mod_float  7.5 % 2              PHP: int(1)          BRW: float(1.5)
  depr.inc_str    $s='a9'; $s++        PHP: string(2)"b0"   BRW: float(NAN)
  depr.inc_z      $s='Zz'; $s++        PHP: string(3)"AAa"  BRW: float(NAN)
  ```
  PHP 8.6 marks these as deprecated, but the results still differ. `%` is ordinary code, for example `$total % $pageSize` with a float total.
- **Reproduced:** 3 runs.

### DC-06: A lone surrogate (from browser `substr`) makes server-function calls fail with "Invalid JSON"
- **Category / severity:** Bug, Medium
- **Docs:** `limits.md:30-33` documents that browser `substr` counts UTF-16 units. It doesn't say the result can't be sent to the server.
- **Repro:** `ui/Pages/Cut.lyn`: `$text = state('😀 hi'); $n = state(0); $cut = substr($text, 0, $n);` with a button calling `save_cut($cut)`. Click "n++", then "save":
  ```
  browserCut: "d83d 7c 33"
  out: "ERR Invalid JSON in request body"
  curl '{"fn":"App\\Ui\\Pages\\save_cut","args":["\ud83d"]}'        -> {"ok":false,"error":"Invalid JSON in request body"}
  curl '{"fn":"App\\Ui\\Pages\\save_cut","args":["😀"]}'  -> {"ok":true,"result":"saved f09f9880"}
  ```
  Typing a lone surrogate into an input bound to state and sending it gives the same error. `\0`, other control characters and U+2028/2029 go through fine.
- **Expected vs actual:** Expected the call to succeed (U+FFFD substitution) or a clear error. Actual: a misleading "Invalid JSON" 400 that the user can't fix.
- **Reproduced:** 4 times (2 browser runs, 2 curl).

### DC-07: A focused keyed row loses focus when the list moves it
- **Category / severity:** Bug, Medium
- **Docs:** `components.md:200-203`: "when rows are added, removed or reordered, each keeps its elements (and their focus, caret and anything typed into them) and only the rows out of place are moved."
- **Repro:** `ui/Pages/Keyed.lyn` has a keyed `<li>` with an `<input>`. I focused an input in a row, set the caret, then clicked a button that reorders the list:
  ```
  #rev   (array_reverse, focused row 3)      focus: "none::undefined"
  #rot   (move first row to end, focused 4)  focus: "none::undefined"
  #drop2 (remove another row, focused 3)     focus: "3:free:2"   (kept)
  #ins   (insert first, focused 1)           focus: "1:bound:2"  (kept)
  ```
  On the Client page, moving the focused project up gave `focusBefore: "pn=Beta-edited"` and `focusAfter: "=undefined"`. Typed text and values do move with their rows correctly.
- **Expected vs actual:** Expected focus and caret kept. Focus is lost whenever the focused row itself is the one moved.
- **Reproduced:** 3 times.

### DC-08: Under `lyn serve`, PHP notices and deprecations are printed into RPC JSON and before `<!DOCTYPE>`
- **Category / severity:** Bug (dev only), Medium
- **Docs:** `studio.md:80-84` describes a dev error page that maps compiled paths to `.lyn` and returns JSON for `X-Lyn-Rpc: 1`. `standalone.md:49-50` says real errors go to `error_log`.
- **Repro:** A server function that triggers a PHP 8.6 deprecation or warning (`parity_server()` via `7.5 % 2`; `sess_bump()` via an undefined key):
  ```
  <br />
  <b>Deprecated</b>:  Implicit conversion from float 7.5 to int loses precision in <b>/.../phpeir-app/.lyn-cache/compiled/ui_Lib_cases.c5dc69e7a8.php</b> on line <b>91</b><br />
  ...
  {"ok":true,"result":{...}}
  ```
  The browser reports `LynServerError: App\Ui\Pages\parity_server() failed (HTTP 200)`, even though the function succeeded. The SSR page has the same HTML before `<!DOCTYPE html>`, and Chrome then renders `/parity` in quirks mode (`document.compatMode` is `"BackCompat"`; `/client` is `"CSS1Compat"`). The paths point into `.lyn-cache/compiled/...php`, not `.lyn`.
- **Expected vs actual:** Expected notices to be logged, or mapped like exceptions, without corrupting the response. Actual: a successful call becomes a failure in development only, so dev and prod behave differently.
- **Reproduced:** 4 times.

### DC-09: Pure helper functions silently become server functions (public RPC) because of list destructuring or `array_keys($a, $search)`
- **Category / severity:** Doc gap, Medium
- **Docs:** `php-in-the-browser.md:12-24` lists the supported functions, and `:3-5` lists the constructs (`foreach, match, switch, ??, ?:, isset, empty, closures`). Destructuring isn't mentioned. `:31-35` says a helper that uses anything else runs on the server.
- **Repro:** Helpers in `ui/Lib/`, used from reactive markup:
  ```php
  function c1(array $in): array { [$x, $y] = [1, 2]; return [$x, $y]; }
  function c3(array $in): array { ['k' => $z] = ['k' => 'v']; return [$z]; }
  function c7(array $in): array { return array_keys([1, 2], 1); }
  ```
  ```
  $ lyn check  -> No problems in 11 files (18 components, 8 server functions)
  $ lyn list   -> App\Ui\Lib\c1()  App\Ui\Lib\c2()  App\Ui\Lib\c3()  App\Ui\Lib\c7()   (listed as server functions)
  ```
  A whole 50-line `cases_arr()` became a server function because of one destructuring line.
- **Expected vs actual:** Expected destructuring to compile, or `lyn check` to say why the function isn't browser-safe. Actual: a silent switch to a public, network-bound endpoint. Only `lyn list` shows it, with no reason given.
- **Reproduced:** 2 times.

### DC-10: Uploads over PHP's `upload_max_filesize` fail with a vague error; docs say 50 MB
- **Category / severity:** Doc gap, Medium
- **Docs:** `endpoints.md:66-67`: "uploads (`multipart/form-data`, up to 50 MB)". `uploads-and-storage.md` doesn't mention php.ini limits.
- **Repro:** `api_upload(UploadedFile $file)` with `$file->validate(maxBytes: 2_000_000, ...)`, under `lyn serve` (php.ini `upload_max_filesize => 2M`):
  ```
  3,001,298-byte PNG via call()  -> status "error", err "The uploaded file is invalid or incomplete."
  2,500,000-byte text via curl   -> {"error":"The uploaded file is invalid or incomplete.","data":{"errors":{"file":["The uploaded file is invalid or incomplete."]}}} [422]
  1,470,878-byte PNG             -> 200 {"path":"uploads/54d0...png","mime":"image/png",...}
  ```
- **Expected vs actual:** Expected the documented 50 MB, or a "too large" message from `maxBytes`. Actual: a generic message, and no doc mentions php.ini.
- **Reproduced:** 2 times.

### DC-11: Getting-started install instructions are wrong
- **Category / severity:** Doc wrong, Medium
- **Docs:** `getting-started.md:20-25`: "Lyn isn't on Packagist yet ... `composer config repositories.lyn vcs ...` / `composer require lyn/lyn:^0.3`". This contradicts `README.md:9` and `llms.txt:9` (`composer require lynjsx/lyn-php`).
- **Repro:** A path repository pointing at this checkout, with Packagist disabled:
  ```
  composer require 'lyn/lyn:^0.3' --dry-run
   - It's a private package and you forgot to add a custom repository to find it
  Installation failed
  composer require lynjsx/lyn-php:'*'   -> Installing lynjsx/lyn-php (dev-doc-challenge ...): Symlinking
  ```
- **Reproduced:** 1 time each.

### DC-12: More string and number functions differ between server and browser
- **Category / severity:** Parity, Low
- **Docs:** `php-in-the-browser.md:3-10` ("keeps PHP's behaviour"). `limits.md` documents only `substr`/`strpos`/`stripos` and whole-number floats.
- **Repro:** I compared the raw SSR HTML with the browser after re-render (`tools/t_hydrate.mjs`). Out of 209 cases, these differ and aren't documented:
  ```
  str_pad('日本', 8, '*')        PHP: "日本**" (8 bytes)        BRW: "日本******"
  strrev('abc✓')               PHP: "\x93\x9c\xe2cba" (bytes) BRW: "✓cba"
  trim('abcHELLOcba', 'a..c')  PHP: "HELLO"                  BRW: "bcHELLOcb"   (ranges unsupported)
  'v=' . 1e15                  PHP: "v=1.0E+15"              BRW: "v=1000000000000000"
  json_decode('-0')            PHP: int(0)                   BRW: float(-0)
  ```
  The documented differences (`strpos`/`substr` on multibyte text, whole-number floats from `round`/`floor`/`range`/`json_decode('1e2')`) also showed up as expected.
- **Reproduced:** 3 runs.

### DC-13: Keyed lists are rebuilt in the browser on page load (SSR output replaced)
- **Category / severity:** Perf, Low
- **Docs:** `components.md:254-255`: "The server sends plain HTML for the first render ... and the browser takes it over without rendering it again". `components.md:141` says the page carries the first render's values.
- **Repro:** A MutationObserver injected before load (`tools/t_flip.mjs`):
  ```
  /big-list (10,000 keyed <tr> over a derived filtered list): total 20002 mutations on load
  /parity  (5 keyed lists over derived values): 211 mutations; 27 values visibly change from the PHP result to the JS result with no interaction
  /keyed, /client: 0-4 mutations
  ```
  The extra cost on `/big-list` is small (`dcl: 47ms` vs `1ms` for the static 10k `/table`, long tasks 154 ms). It also makes every parity difference in DC-03/DC-05/DC-12 show as a visible flicker on load.
- **Reproduced:** 2 times.

### DC-14: `mb_substr` character loops are quadratic; much slower in the browser
- **Category / severity:** Perf, Low
- **Docs:** `limits.md:30-33` recommends `mb_strlen`/`mb_substr` for code that runs on both sides. There is no linear way to iterate characters in the browser list (`mb_str_split` is missing).
- **Repro:** `count_chars_mb()` loops `mb_substr($s, $i, 1)` (`ui/Pages/Perf.lyn`):
  ```
  chars   browser   server
  2500     33 ms     3.9 ms
  5000     67 ms    17.6 ms
  10000   324 ms   109.2 ms
  20000   894 ms   633.4 ms
  (ASCII substr loop: 1-2 ms browser, 0.4 ms server at 20000)
  ```
  A 96,682-byte CSV through the same CSV parser took 26,501 ms in the browser and 5.83 s on the server (`POST /api/csv`).
- **Reproduced:** 2 times.

### DC-15: Docs disagree on whether a pure helper called from a handler runs in the browser
- **Category / severity:** Doc wrong, Low
- **Docs:** `php-in-the-browser.md:31-34`: "Your own functions ... run in the browser too when their bodies only use these. One that uses anything else ... runs on the server: ... an event handler calls it there". By contrast, `limits.md:16` and `llms.txt:24` say any function a handler calls runs on the server.
- **Repro:** `move_item()` (pure: `count`, index swap) called from `onClick` appears in `lyn list` as a server function. Clicking sends `{"fn":"App\\Ui\\Lib\\move_item","args":[[...the whole projects array...],1,-1]}`.
- **Reproduced:** 2 times.

### DC-16: GET on a POST-only endpoint is 404 text/plain, not 405
- **Category / severity:** Bug, Low
- **Docs:** `endpoints.md:98-99`: "A method the URL doesn't answer is a `405` with an `Allow` header".
- **Repro:**
  ```
  GET    /api/csv (POST only)  -> HTTP/1.1 404 Not Found, Content-Type: text/plain, "Not Found"
  OPTIONS /api/csv            -> 204, Allow: POST
  PATCH  /api/csv             -> 405, Allow: POST
  DELETE /api/expr (GET only) -> 405, Allow: GET, HEAD
  ```
- **Reproduced:** 3 times (`/api/csv` and `/api/upload`).

### DC-17: Server-function 429s don't carry `Retry-After` / `X-RateLimit-*`
- **Category / severity:** Bug, Low
- **Docs:** `auth-and-middleware.md:242-243`: "Lyn returns HTTP `429 Too Many Requests` with `Retry-After` and `X-RateLimit-*` headers".
- **Repro:** `#[RateLimit(max: 5, decaySeconds: 60)] function limited(int $i)` called 6 times via `/_lyn/rpc`:
  ```
  HTTP/1.1 429 Too Many Requests
  Content-Type: application/json; charset=utf-8
  Cache-Control: no-store
  (no Retry-After, no X-RateLimit-*)
  {"ok":false,"error":"Too many requests. Try again in 55s.","data":{"retryAfter":55}}
  ```
  The same attribute on a `#[Route]` endpoint does send `Retry-After: 60`, `X-RateLimit-Limit: 3` and `X-RateLimit-Remaining: 0`.
- **Reproduced:** 2 times.

### DC-18: JSON bodies nested 64+ levels are refused as "Invalid JSON"
- **Category / severity:** Doc gap, Low
- **Docs:** Not documented (`endpoints.md` mentions only the 1 MB limit).
- **Repro:** `POST /api/json {"data": [[[...1...]]]}`:
  ```
  depth 63   -> 200 {"depth":62,...}
  depth 64   -> 400 {"error":"Invalid JSON in request body"}
  depth 1000 -> 400 {"error":"Invalid JSON in request body"}
  ```
  The same happens on a `Request $req` endpoint with `Content-Type: application/json`. Only `text/plain` to a `Request` endpoint lets the app parse depth 1,000 itself. This is a reasonable DoS limit, but the message says the JSON is invalid.
- **Reproduced:** 3 times.

### DC-19: `data:image/` URLs are dropped from `href`
- **Category / severity:** Doc wrong, Low
- **Docs:** `components.md:281-283`: "`href`, `src`, ... keep a URL only when it is relative ... or uses ... `blob:` or `data:image/`".
- **Repro:** `/mirror?s=data:image/png;base64,AAAA`:
  ```
  <a id="link" href="about:blank"   <img id="img" src="data:image/png;base64,AAAA"
  ```
  The browser re-render does the same (`href: "about:blank"`). This is safe, just not what the docs say.
- **Reproduced:** 2 times.

### DC-20: Invalid page query parameters silently become the default
- **Category / severity:** Doc gap, Low
- **Docs:** `pages.md:16-17`: "Values are coerced to their declared PHP type". Endpoints answer 400 for the same values (`endpoints.md:58-59`).
- **Repro:** `Mirror(string $s = '', int $n = 7, float $f = 1.5, bool $b = false, array $tags = [])`:
  ```
  ?n=abc / ?n=12abc / ?n=1e3 / ?n=99999999999999999999  -> n = 7 (default), HTTP 200
  ?f=1e400 / ?f=NaN -> f = 1.5     ?b=maybe -> false    ?tags=scalar -> []
  GET /api/types?i=abc -> 400 {"error":"Query parameter 'i' must be an integer"}
  ```
- **Reproduced:** 2 times.

### DC-21: How booleans and arrays render as text is undocumented
- **Category / severity:** Doc gap, Low
- **Docs:** Not documented. `{$text}` is described only as "always escaped".
- **Repro:** `ui/Pages/Deep.lyn` values table:
  ```
  {true}   -> ""      (PHP echo: "1")
  {[1,2]}  -> "12"    (PHP echo: "Array" + warning)
  {-0.0}   -> "-0",  {0.1+0.2} -> "0.3"
  ```
- **Reproduced:** 2 times.

### DC-22: The `TaskBoard` example creates duplicate ids
- **Category / severity:** Doc wrong, Low
- **Docs:** `components.md:529`: `'id' => count($tasks) + 1`.
- **Repro:** The example pasted verbatim (`ui/Pages/Docs/Examples.lyn`). Add "Third", remove "Write tests", add "Fourth", then toggle "Fourth":
  ```
  before:          ["Deploy v0.6:false","Third:false","Fourth:false"]
  afterToggle:     ["Deploy v0.6:false","Third:true","Fourth:true"]
  afterDelete 4th: ["Deploy v0.6"]
  ```
  The other examples I pasted verbatim all worked: `Todos`/`TodoItem`, `CartSummary`, `TabsAndModal`, `MiniBoard` (drag and drop), `Counter`, and snippets #1.
- **Reproduced:** 1 time, with a deterministic script.

### DC-23: `live.md` uses an undocumented `#[Server]` attribute
- **Category / severity:** Doc gap, Low
- **Docs:** `live.md:34,40` use `#[Server] function list_orders()`. No other doc defines `#[Server]`.
- **Repro:** A file with `#[Server] function list_x()` and no `use` gives `lyn check` → "No problems". `auth-and-middleware.md:342-343` says unknown guards are compile errors. It's unclear whether `#[Server]` does anything.
- **Reproduced:** 1 time.

### DC-24: In dev, every page logs an EventSource error when `lyn-hmr` isn't installed
- **Category / severity:** Bug (dev only), Low
- **Docs:** `getting-started.md:78-83` describes polling as the normal mode without the binary.
- **Repro:** Any page under `lyn serve` (no `lyn-hmr`):
  ```
  log.error: EventSource's response has a MIME type ("application/json") that is not "text/event-stream". Aborting the connection. http://127.0.0.1:9200/mirror
  ```
  This would break "zero console errors" checks in the default dev setup.
- **Reproduced:** On every page load.

### DC-25: `date` validation accepts impossible dates
- **Category / severity:** Bug, Low
- **Docs:** `auth-and-middleware.md:77`: "`date` (up to 100 characters)".
- **Repro:** `validate(['d' => '2026-02-30'], ['d' => 'date'])` gives `{"clean":{"d":"2026-02-30"}} [200]`.
- **Reproduced:** 1 time.

### DC-26: Invalid UTF-8 in a `string` endpoint parameter gives a 500
- **Category / severity:** Bug, Low
- **Docs:** Not documented. Pages substitute U+FFFD for the same input.
- **Repro:** `GET /api/qs?single=%C0%AF`, where the endpoint returns the parameter:
  ```
  {"error":"The return value of App\\Ui\\Api\\api_qs() can't be encoded as JSON: Malformed UTF-8 characters, possibly incorrectly encoded"} [500]
  /mirror?s=%C0%AFabc%FF -> 200, <p id="text">��abc�</p>
  ```
  The input isn't rejected with a 400, and the response encoder doesn't substitute characters the way pages do.
- **Reproduced:** 1 time.

### DC-27: "The calls of one update go out in one request" is capped at 100
- **Category / severity:** Doc wrong, Low
- **Docs:** `components.md:143-144`.
- **Repro:** I set `$rows = range(1, 200)` with `{price_of($r)}` per row, where `price_of` is server-only. Batches captured from `fetch`: `[100, 97]` (3 values were already in the page). This works fine; it's just not one request.
- **Reproduced:** 2 times.

### DC-28: CLI rough edges
- **Category / severity:** Doc gap, Low
- **Repro:**
  ```
  lyn --version -> "Unknown command: --version"; lyn version -> "Unknown command: version"
  lyn list      -> GET /api/qs  App\Ui\Api\api_qs()  ?req&tag&single    (Request $req shown as a query param)
                   POST /api/rawjson ... {req}
  ```
  `lyn --help` lists `lyn new <directory>` without the `--minimal|--api|--saas` presets that `cli.md:9` shows.
- **Reproduced:** 1 time.

## 3. What held up

- **Server rendering.** A 9-level component chain and a recursive tree at depth 50 (2,001 nodes) render in 20 ms. Depth 5,000 renders in 82 ms and 20,051 nodes (1.1 MB) in 74 ms. The 15-branch classifier, short-circuit markup, empty lists and triple-nested loops with `continue`/`break` match plain PHP exactly (54 grid entries, identical list).
- **The 10,000-row server table.** Filter, sort and paginate take 4-17 ms of compute; the full 10k render is 1 MB in 35-50 ms. Bad, negative and overflowing `page` values are clamped.
- **Parity.** I compared 209 values from the raw SSR HTML with the browser. 27 differ (DC-03/04/05/12, plus the documented whole-number-float and UTF-16 cases) and the other 182 match exactly. The CSV parser the CSV parser (quotes, `""`, embedded newlines, CRLF, emoji), the precedence-climbing expression parser and the markdown renderer. The matches include:
  - `sort()` of mixed types, stable `usort`, array key order (`['b'=>1,10=>2,2=>3]`) and `$a[]` after `unset`
  - key casting (`'1'`, `'01'`, `true`), `array_merge`/`+`/`array_slice`/`array_reverse` key semantics
  - `switch` loose matching, `match`, and loose comparisons (`'10'=='1e1'`, `0=='a'`, `null==false`, `<=>`)
  - `sprintf` (`%05.1f|%x|%b|%e|%'*10s|%u|%2$s`), `number_format(1.005,2)`, `round(1.955,2)`, `intdiv`/`fmod`/`-7%3`
  - `json_encode` unicode escaping (`é\ud83d...`) and `JSON_PRETTY_PRINT`, `http_build_query`, `urlencode`/`rawurlencode`, `htmlspecialchars`, `mb_strtoupper('straße')`
- **Escaping.** Every injection string in text, `title`, `data-*`, `class`, `style` arrays, `textarea` and `<title>`/`<meta>` was escaped on the server and in the browser. Script never ran. `javascript:` (any case, with leading space or tab), `vbscript:` and `data:text/html` become `about:blank`. Style values can't add declarations (`red\;background`). `html=` with my own escaper held. `Page::redirect` refused `//evil.test`, `https://evil.test`, `/\evil.test`, ` //evil.test`, `/<TAB>/evil.test` and `javascript:`. `navigate('javascript:...')` is refused.
- **RPC hardening.** These all behave as documented:
  - Missing `X-Lyn-Rpc` gives 403, wrong content type 415, cross-`Origin`/`Sec-Fetch-Site` 403, GET 405, bodies over 1 MiB 413.
  - Arity and type checks give clear 400s.
  - Functions not called from a handler (including server-only markup helpers like `classify`) return "Unknown server function" (404).
  - `#[Auth]` gives 401, the gate 403, `#[RateLimit]` 429 after 5 calls, and `validate()` 422 with per-field `data.errors` (readable in a handler as `$e->data['errors']`).
- **Endpoints.** Query coercion (`i=abc`/`1e3`/`0x1A`/`+5` → 400 with clear messages; `b=yes` → true; `ids[]=`; nested `arr[a][b]`), JSON body type checks, unknown body keys refused, 415 for non-JSON bodies, `HEAD`/`OPTIONS`/405 for other methods.
- **Multi-step flows.**
  - The wizard (once on the `Session` API) works: server validation errors per line, `Page::redirect` guards for skipped steps, Back/Forward, reload.
  - The handler → `step_a` → state → `step_b` chain showed the intermediate states (`calling a` → `calling b with 42` → `done`).
  - Two browser contexts at once kept separate sessions, and 2×10 rapid clicks gave counter 40.
  - `live()` table auto-tracking pushed a note to the second browser in about 1.3 s, and `Live::publish` in about 1.5 s. An unauthorized channel gave 403, and SSE `?stream=1` works.
  - `context()` survived SPA navigation and Back. `NotFound.lyn` returns 404. The dev error page maps to `Boom.lyn:27` and returns JSON for `Accept: application/json`.
- **Uploads.** MIME type is read from bytes (`shell.php` posted as PNG gives `text/x-php`, refused). SVG is refused under `image/*`, `filename=../../evil.php` is refused, cross-origin posts get 403, and `$progress` goes 0 → 100.
- **Client performance.**
  - A 10,000-row client-side keyed list: filter in 34 ms, clear in 129 ms, sort in 165 ms, selecting one row in 7 ms.
  - 200 sequential server calls in one handler took 2.0 s (average 9 ms).
  - A 1 MB string typed into a bound input rendered fine, and a 900 KB RPC argument went through.
- **Compiler diagnostics** are excellent: the reserved word `Echo`, `.=` on a derived value, lowercase `onclick={...}`, and render-time errors for INF/NAN/objects/closures in state all come with `file:line:col` and fix suggestions.

## 4. Not tested

- **True request concurrency.** The `lyn serve` dev server processes one request at a time (4 × 400 ms calls in parallel took 1.66 s), so I couldn't test session or DB races under parallel load. No PHP-FPM setup was described for local use.
- **Laravel integration, `--split` microservices, queues, the scheduler, mail, S3, Redis or Mercure live transports, OAuth, the Admin Console and Studio UI, `BrowserSession`/`AppTester`, and the LSP.** These were out of scope for the "server/client stress" brief, or need external services.
- **External `call()` to third-party URLs.** Outbound requests to non-local hosts aren't allowed in this environment.
- **Production mode (`lyn cache`, `APP_DEBUG=false`).** I didn't verify that DC-08 disappears in production or how exceptions are hidden there.
- **URLs of 200 KB and 1 MB.** PHP's built-in server rejected them before Lyn ran ("Malformed HTTP request"). 65 KB worked.

## 5. Environment

- macOS 26.7.1 (25G241), Apple Silicon
- PHP 8.6.0 (cli, NTS, Homebrew) with OPcache; `upload_max_filesize=2M`, `post_max_size=8M`
- Composer 2.11.3; Node v24.11.0 (driver only); Google Chrome 159.0.8154.60, headless over CDP
- Framework: `lynjsx/lyn-php` from this checkout via a Composer path repository (`dev-doc-challenge`). The CLI has no version command (DC-28); `llms.txt` says v0.9.1.
- Commit: `3dff5fd438233eb39debd740a482b74e55237120` (branch `doc-challenge`)
- Dev server: `vendor/bin/lyn serve --port 9200` (polling hot reload; no `lyn-hmr` binary). CDP port 9209.

To reproduce, the app is in `feedback/doc-challenge-2026-12-17/app/`. Point `composer.json`'s path repository at a Lyn checkout, run `composer install`, copy `.env.example` to `.env` with an `APP_KEY`, then run `vendor/bin/lyn serve --port 9200`. The browser scripts are in `app/tools/` (`node tools/drive.mjs tools/t_parity.mjs`).

## 6. Reading log

Framework files opened, in order (all with `cat`/`sed`):

1. README.md
2. llms.txt
3. SECURITY.md
4. docs/README.md
5. docs/getting-started.md
6. docs/cli.md
7. docs/projects.md
8. docs/limits.md
9. docs/standalone.md
10. docs/components.md
11. docs/php-in-the-browser.md
12. docs/pages.md
13. docs/endpoints.md
14. docs/context.md
15. docs/uploads-and-storage.md
16. docs/testing.md
17. docs/auth-and-middleware.md
18. docs/snippets.md
19. docs/live.md
20. docs/studio.md (grep for "error|debug|map", then lines 76-100)

I also re-read parts of `docs/components.md` and `docs/snippets.md` with `sed -n`, to paste their examples verbatim into the app.

Other contact with the checkout:
- I listed the top-level folder names and the `docs/` tree.
- Composer symlinked the checkout as a path repository; I didn't read the installed copy.
- Error messages and stack traces from the CLI, the dev server log and HTTP responses showed some framework paths (for example `src/Http/Response.php:34` in a server log line, and `.lyn-cache/compiled/*.php` in PHP notices). I didn't open any of them.
- I didn't read `src/`, `runtime/`, `tests/`, `examples/`, `feedback/` (other than writing this file), the compiled cache, or the `lyn compile` output.
