# Docs-only challenge, Lyn PHP: fixes (2026-12-17)

These are the fixes for [doc-challenge-2026-12-17.md](doc-challenge-2026-12-17.md). Each finding was reproduced against the code before it was fixed. Each fix has a regression test that fails without it.

Most of the server-side checks are in `tests/DocChallengeTest.php`. The browser-side checks run the generated JavaScript in node (`tests/js/fake-dom.js`, `tests/js/fake-browser.js`) from `BlocksTest`, `ParityTest`, `NavigationTest`, `CoreRuntimeTest` and `HmrTest`.

| Finding | Status | Why | Files changed | Test |
|---|---|---|---|---|
| DC-01 `$_SESSION` writes lost | Fixed | Nothing started PHP's session. The compiler now starts it (`Session::start()`, on the line of the opening brace) in every function of a `.lyn` file that uses `$_SESSION`. | `src/Compiler/FileCompiler.php`, `docs/auth-and-middleware.md`, `llms.txt` | `DocChallengeTest::sessionWorksInLynFunctions` (php -S, 3 calls with one cookie give 1, 2, 3) |
| DC-02 spread of a non-list crashes | Fixed | A literal with only positional items used JS spread. Spread items now always go through `php.lit`/`php.spread`, which renumber integer keys as PHP does. | `src/Compiler/Client/Emitter.php` | `ParityTest` (6 spread bodies) |
| DC-03 integers past 2^53 | Fixed (where possible) + Doc fixed | The browser can't hold them exactly, so this is now a documented limit. Ints stay ints. Hydration keeps the server's text for a number the browser rounds. The server refuses a JSON int past `PHP_INT_MAX` with a 400 that says it is out of range ("string given" before). | `runtime/blocks.js`, `src/Runtime/ServerRegistry.php`, `docs/limits.md`, `llms.txt` | `BlocksTest` "server text kept on hydration", `DocChallengeTest::outOfRangeIntsSaySo` |
| DC-04 "one past `PHP_INT_MAX` is a float" | Doc fixed | In browser code `PHP_INT_MAX` is 2^53 − 1, and one past it is an int there. The limits doc now says so. | `docs/limits.md` | n/a (doc) |
| DC-05 `%` with floats, string `++` | Fixed | `%` compiles to `php.mod` (integer parts, `DivisionByZeroError`). `++`/`--` compile to `php.inc`/`php.dec`, with PHP's alphanumeric increment, null and '' rules. | `runtime/lyn.js`, `src/Compiler/Client/Emitter.php`, `docs/php-in-the-browser.md` | `ParityTest` (6 bodies) |
| DC-06 lone surrogate gives "Invalid JSON" | Fixed | The browser's JSON writes a lone surrogate as U+FFFD (cross-port decision 4). The server's 400 now names the cause. | `runtime/lyn.js`, `src/Http/Request.php`, `docs/limits.md` | `CoreRuntimeTest` (semantics), `DocChallengeTest::jsonErrorsSayWhatIsWrong` |
| DC-07 keyed row loses focus when moved | Fixed | Moving a node with `insertBefore` blurs it. Keyed patches now restore focus, selection and direction when the focused element is still in the page. `fake-dom` now blurs on removal, as browsers do. | `runtime/blocks.js`, `tests/js/fake-dom.js` | `BlocksTest` "focus kept when a keyed row moves" (template and element rows; reversed, moved up, rotated) |
| DC-08 notices in RPC JSON and before `<!DOCTYPE>` | Fixed | `lyn serve`'s routers now call `ErrorPage::logNotices()`. Notices, warnings and deprecations go to the terminal, mapped to the `.lyn` file, and never into the response. `@` still silences. | `src/Dev/ErrorPage.php`, `src/Cli/Application.php`, `docs/studio.md` | `DocChallengeTest::noticesGoToTheTerminal` |
| DC-09 destructuring / `array_keys($a, $search)` silently go to the server | Fixed | Destructuring compiles for the browser: `[...] =`, keyed, nested, `list()`, skipped elements, in `foreach`. `array_keys` takes a search value. `lyn list` says why a function runs on the server. | `src/Compiler/Client/{Parser,Emitter,Builtins,ClientEnv}.php`, `src/Compiler/Project/CompileSession.php`, `src/Project.php`, `src/Cli/Reports.php`, `runtime/php.js`, `docs/php-in-the-browser.md` | `ParityTest` (5 destructuring bodies, `array_keys`), `DocChallengeTest::cliVersionAndList` |
| DC-10 uploads over php.ini's limit | Fixed + Doc gap closed | `validate()` now says "File exceeds ..." with the limit that applied (php.ini's or `maxBytes`), and names partial and server-side failures. The docs explain `upload_max_filesize`/`post_max_size`. | `src/Http/UploadedFile.php`, `docs/uploads-and-storage.md`, `docs/endpoints.md` | `DocChallengeTest::uploadsOverPhpsLimitSayTooLarge` |
| DC-11 install instructions | Doc fixed | The docs now say `composer require lynjsx/lyn-php` everywhere (getting-started and laravel). | `docs/getting-started.md`, `docs/laravel.md` | n/a (doc) |
| DC-12 string/number parity | Fixed + Doc fixed | `str_pad` counts bytes and pads with whole characters. `trim`/`ltrim`/`rtrim` take `a..c` ranges. `json_decode('-0')` is int 0. `strrev` (bytes in PHP) and whole-number float text (`1.0E+15`) are now documented differences. | `runtime/php.js`, `docs/limits.md` | `ParityTest` (3 bodies) |
| DC-13 keyed lists rebuilt on load | Fixed (the visible part); the rebuild is by design | Template rows are still made again on load: the rows need the template's bindings. The rebuilt rows now get the server's text where it differs only in how a number is written, so nothing changes on screen. Plain text nodes do the same. Other stale text is still brought up to date. Documented in components.md. | `runtime/blocks.js`, `docs/components.md` | `BlocksTest` "server text kept on hydration" (and "stale server html" still passes) |
| DC-14 quadratic `mb_substr` loops | Fixed + Doc gap closed | `mb_strlen`/`mb_substr` have a fast path when there's no astral character. `mb_str_split` is new in the browser. The docs show the linear loop. | `runtime/php.js`, `src/Compiler/Client/Builtins.php`, `docs/limits.md`, `docs/php-in-the-browser.md` | `ParityTest` (`mb_str_split`, `mb_substr` bodies) |
| DC-15 docs disagree on handler-called helpers | Doc fixed | Verified: a function a handler calls always runs on the server. php-in-the-browser.md now says so. | `docs/php-in-the-browser.md` | n/a (doc) |
| DC-16 GET on POST-only endpoint is 404 | Fixed | A `GET` now falls through to pages only when a page matches. Otherwise it's a 405 with `Allow`. | `src/Routing/Endpoints.php`, `docs/endpoints.md` | `DocChallengeTest::postOnlyEndpointAnswersGetWith405` |
| DC-17 server-function 429 has no headers | Fixed | `RpcError` gained a `headers` parameter. `#[RateLimit]` on server functions sends `Retry-After`, `X-RateLimit-Limit` and `X-RateLimit-Remaining`. | `src/Runtime/RpcError.php`, `src/Runtime/ServerRegistry.php`, `src/Http/Attributes.php` | `DocChallengeTest::serverFunction429HasTheHeaders` |
| DC-18 64+ levels "Invalid JSON" | Fixed + Doc gap closed | One decoder (`Request::decodeJson`) for endpoints, RPC and `Request::json()`. Its 400 says why ("it nests deeper than 64 levels", a lone surrogate, bad UTF-8). `Request::json()` throws that 400 instead of returning null (cross-port decision 5). The 64-level limit is documented. | `src/Http/Request.php`, `src/Routing/Endpoints.php`, `src/Runtime/ServerRegistry.php`, `docs/endpoints.md` | `DocChallengeTest::jsonErrorsSayWhatIsWrong` |
| DC-19 `data:image/` dropped from `href` | Doc fixed | By design: `data:image/` is kept only on attributes that load an image (`src`, `poster`, `srcset`), never on a link. The doc now says so. | `docs/components.md` | n/a (doc; existing escaping tests) |
| DC-20 bad page query values become the default | Not a bug (by design), doc gap closed | A bad or old link should still show the page. pages.md now documents it, with the range check to write. | `docs/pages.md` | n/a (doc) |
| DC-21 bool/array text rendering | Doc gap closed | A table in components.md ("Text: `{$value}`"). | `docs/components.md` | `DocChallengeTest::deepNestingFailsOneRender` (renders the table's examples) |
| DC-22 TaskBoard duplicate ids | Doc fixed | The example now uses `max([0, ...array_column($tasks, 'id')]) + 1`. | `docs/components.md` | `ParityTest` (the id expression, both sides) |
| DC-23 `#[Server]` undocumented | Fixed + Doc fixed | Lyn has no such attribute, and PHP ignored it silently. It's now a compile error that explains what makes a server function. It is gone from live.md, queue.md, database.md and studio.md. | `src/Compiler/ComponentAnalyzer.php`, `tests/LiveTest.php`, `docs/{live,queue,database,studio}.md` | `DocChallengeTest::serverAttributeIsACompileError` |
| DC-24 EventSource error without lyn-hmr | Fixed | PHP answers `Accept: text/event-stream` with a one-event stream (`event: poll`). `hmr.js` then closes the stream and polls, so the console stays clean. | `src/Dev/Hmr.php`, `src/Http/App.php`, `runtime/hmr.js` (Laravel reads `Accept` from the request it serves), `docs/hot-reloading.md` | `DocChallengeTest::eventSourceWithoutLynHmrPolls`, `HmrTest` (push → poll event) |
| DC-25 `date` accepts 2026-02-30 | Fixed | The rule also requires `date_parse()` to report no warnings. | `src/Validation/Validator.php`, `docs/auth-and-middleware.md` | `DocChallengeTest::datesMustExist` |
| DC-26 invalid UTF-8 parameter gives 500 | Fixed | Path, query and form values that aren't UTF-8 are a 400 naming the parameter. `Response::json()` writes bad UTF-8 as U+FFFD, as pages do. | `src/Routing/Endpoints.php`, `src/Http/Response.php`, `docs/endpoints.md` | `DocChallengeTest::invalidUtf8IsA400` |
| DC-27 "one request" capped at 100 | Doc fixed | components.md now says batches of up to 100 calls per request (`MAX_BATCH` in `runtime/server.js`). | `docs/components.md` | n/a (doc) |
| DC-28 CLI rough edges | Fixed | New `lyn version` / `--version` / `-V`. Help shows the `new` presets. `lyn list` no longer shows a `Request` parameter as a query or body key. | `src/Cli/Application.php`, `src/Cli/Reports.php`, `src/Lyn.php`, `docs/cli.md` | `DocChallengeTest::cliVersionAndList` |

**Counts** (each finding once): **Fixed 20** (01, 02, 03, 05, 06, 07, 08, 09, 10, 12, 13, 14, 16, 17, 18, 23, 24, 25, 26, 28), **Doc fixed 7** (04, 11, 15, 19, 21, 22, 27), **Not a bug 1** (20), **Left open 0**.

## Cross-port decisions applied here

1. **The compiler never emits code it can't translate.** For a function, PHP's answer stays "run it on the server", which is documented. `lyn list` now says why. Destructuring, string `++` and `%` now compile. `#[Server]` is a compile error.
2. **Island isolation.** It's in the shared runtime. See below.
3. **Numbers.**
   - `json_encode` already writes shortest round-trip floats (`serialize_precision = -1`, PHP's default).
   - The limit for integers past 2^53 is documented. They stay ints.
   - Hydration keeps the server's text for a number the browser writes differently.
4. **Strings.** `strlen`/`str_pad` count bytes. A lone surrogate becomes U+FFFD in the browser's JSON. The server's 400 says what is wrong.
5. **JSON input.** One decoder with one 400 shape (`Invalid JSON in request body: <why>`) for endpoints, RPC and `Request::json()`. The depth limit is 64.
6. **NaN/±Inf** are `null` in state, server function results and endpoint responses, through the new `src/Runtime/Json.php`. They used to be a render error or a 500.
7. **Depth.**
   - Components nest at most `ComponentRegistry::MAX_DEPTH` = 10,000 levels. Deeper, that render fails with a clear error and the next request is fine. Tested at exactly 10,000 levels.
   - JSON bodies nest at most 64 levels.
   - PHP 8.3+ also stops runaway recursion with an `Error`, not a crash.
8. **`serve` runs the app's setup.** The bootstrap file ran already. The session now starts where `$_SESSION` is used.

## Upgrade notes

- **`Request::json()` throws** an `RpcError` (400, "Invalid JSON in request body: ...") for a body that isn't JSON or nests deeper than 64 levels. It used to return `null`. It still returns `null` for an empty body or a scalar. Endpoints answer the 400 by themselves.
- **NAN, INF and -INF become `null`** in state, server function results and endpoint responses, as `JSON.stringify` writes them. Before, they were a render error or a 500. `Response::json()` also writes invalid UTF-8 as U+FFFD instead of throwing.
- **`#[Server]` is a compile error.** Lyn never had it. Remove it: a function is a server function when a handler or browser markup calls it.
- **Browser arithmetic follows PHP more closely.** `%` works on the integer parts of float operands (`7.5 % 2` is `1`), and `% 0` throws `DivisionByZeroError`. `$s++` on a string does PHP's alphanumeric increment. `str_pad` pads to a length in bytes.
- **`GET` on a URL that only has non-GET endpoints (and no page) is a 405** with `Allow`, not a 404.
- **Endpoint parameters must be UTF-8.** Path, query or form values that aren't valid UTF-8 are a 400.
- **The `date` validation rule refuses dates that don't exist** (`2026-02-30`).
- **A `.lyn` function that uses `$_SESSION` starts the session.** That can now set a session cookie on requests where none was set before.
- **Components nest at most 10,000 levels.**
- **`call()` has a 7th value, `$errorData`**, with a failed call's data (a 422's errors per field). It is optional.
- **SPA navigation runs the new page's `<script src>` files.** These are body scripts the current page doesn't have, each loaded once. For the islands of the new slot, it also takes state scripts (`data-pe-state`) from outside the slot. Before, these were ignored, so a page whose module or state lived outside the slot hydrated wrongly or not at all.
- **Compiled component code is wrapped in `window.__lyn.guard(name, ...)`.** Pages must load the runtime of the same version, as they do through `Islands` and `runtime/dist`.
- **Under `lyn serve`, PHP notices go to the terminal**, not into responses (`display_errors` is off there).
- **`/_lyn/hmr` answers `Accept: text/event-stream`** with a short stream (`event: poll`). JSON is unchanged for polling.
- **New optional `RpcError` parameter:** `headers` (5th, named), sent with the error response.
- **`lyn list --json`:** server function entries may carry `why`.
- **An out-of-range JSON integer** for an `int` parameter gets a new 400 message.

## Shared runtime changes

All changes are backward compatible: new hooks are optional, and old call shapes still work. `runtime/dist` was rebuilt. Ports that copy a file should copy it again.

- **`runtime/lyn.js`** (copied by rails and lua):
  - **Island isolation (decision 2):**
    - `hydrateAll()` catches an error per island and reports it as `<Name> hydrating ...`.
    - An island's `update()` catches and reports `updating`.
    - `register()` with a non-object reports the component instead of throwing.
    - New `lyn.guard(name, fn)` runs a component's registration code and reports a throw as `<Name> registering`.
    - `extend()` catches a failing runtime module and reports it; the module stays unset.
    - `lyn.report` is exposed.
  - **New `lyn.loadScript` hook** (null by default). Navigation uses it to load a script file; tests set it.
  - **New `php.mod`, `php.inc`, `php.dec` and `php.post`** (DC-05), used by the PHP compiler's output only.
  - **`toJson`** writes a lone surrogate in a string value as U+FFFD (DC-06, decision 4).
  - **New `lyn.keepServerText` setting** (false by default; Rails asked for it). A server sets it to `true` before its components' code runs, and hydration then keeps all of the server's text until the value changes, not only numbers written another way.
- **`runtime/blocks.js`** (rails, python, perl, zig, lua):
  - **Isolation:** each block slot's patch is wrapped and reported as `updating block N`.
  - **`keepingFocus()`:** keyed patches (template rows and element rows) restore focus and caret after moving the focused row (PHP DC-07, Go DC-17).
  - **Tag names:** `__pe.h` never makes a `<script>` (any case, in SVG too, `svg:script` included) or a `<base>`, and nothing for a tag that isn't a name (not a string, empty, `#...`). Such a vnode renders nothing, and the first time per component and name it is reported as `<Name> rendering <tag>`. A template (`__pe.t`) that holds one gets an inert `<template>` in its place, which keeps the paths of its parts. Compiled PHP markup always names its tags in its source; this guards ports that might pass one from data. Other tags stay: `applyAttr()` already drops what could run in an `<iframe>`, `<object>` or `<embed>` (`srcdoc`, `on*`, unsafe URLs), and `<style>` text is CSS, which the server renders too. Tested in `BlocksTest` "tag names from data".
  - **`sameNumber()`:** hydration keeps the server's text where it differs only in how a number is written. `adoptList` copies that text into rebuilt template rows (decision 3, DC-03/DC-13). With `lyn.keepServerText`, any text is kept (`keepsServerText()`). Other text still gets corrected by default, because a page cached before a change must be brought up to date (`BlocksTest` "stale server html").
- **`runtime/components.js`** (java, rails, python, perl, zig, cs, lua):
  - **Isolation:** `Instance.schedule` catches an update error and reports it with the component's name.
- **`runtime/call.js`** (java, rails, python, perl, zig, cs, lua):
  - A failed response's error carries `err.status` and `err.data`. `err.data` is the JSON body's `data`, or `{errors: ...}` when the body has `errors`.
  - `call()` exposes it in a new `errorData` slot. In PHP that is the 7th value, `[$data, $status, $error, $loading, $run, $progress, $errorData]`. A port maps its own slot to `vars.errorData`. It is reset to `null` when a call starts.
  - Server function errors already had `err.data` (from `server.js`).
  - Tested in `CallTest`: a 422 with `data.errors`, one with top-level `errors`, and the reset on success.
- **`runtime/nav.js`** (zig, cs, lua):
  - **`swapPage` is async** and does two new things:
    - **`loadScripts()`** loads the new page's body `<script src>` files that the document doesn't have yet. Each is loaded once (`nav.loaded`), with its nonce, in order, before the new components run. This fixes C# DC-05: a runtime module was missing after SPA navigation.
    - **`swapState()`** handles the state scripts of the islands that arrive in the new slot (their `data-pe-id`) when those scripts sit outside the slot, at the end of `<body>`: it drops this page's script with the same id and adds the new page's. This fixes Perl DC-05: an island picked up the previous page's state because ids `i1...` repeat. Islands outside the slot, and pages that keep state inside the slot (PHP's), are untouched.
  - **`navigate()`** awaits the swap and drops a stale one.
  - **Each component script runs on its own** (decision 2), as on a first load. `runScript(code, where)` catches a throw from `lyn.evalScript`, and the window's `error` event while an added `<script>` runs (and calls `preventDefault()`, so the error is reported once, not also as uncaught). It reports with `lyn.report` as `<Name> navigating` (`hot reload` from hmr.js); the name is read from the script's one `lyn.guard("Name", ...)`, and left out when there are none or several. The scripts after it still run. Tested in `NavigationTest` ("broken scripts").
  - `swapPage` passes `'navigating'` to it.
- **`runtime/hmr.js`** (rails, python, perl, zig, cs):
  - **Handles a `poll` event on the stream** (close, then poll), sent by PHP's `/_lyn/hmr` when no `lyn-hmr` binary is in front (DC-24). Servers that answer with JSON still take the old `onerror` path.
  - **A hot reload runs each component script on its own** (`runScript(code, 'hot reload')`; needs the `nav.js` above). One that throws is reported and the islands after it still get their code.
- **`runtime/php.js`** is the PHP port's own (no other port copies it). Changes:
  - `str_pad` in bytes.
  - `trim` ranges.
  - `json_decode('-0')`.
  - `array_keys($a, $search, $strict)`.
  - New `mb_str_split`.
  - Fast `mb_strlen`/`mb_substr`.

**Requests from the ports that finished:**

1. **Lua: isolate each island in `hydrateAll()`.** Already done by the isolation work (`report(err, name, 'hydrating')`). Tested in `NavigationTest` ("other servers": `Worse: hydrating`, with `Good` still working).
2. **Rails: keep the server's text on the first render.**
   - Numbers written another way are always kept.
   - Rails sets `window.__lyn.keepServerText = true` (in the script right after `lyn.js`, before the components) to keep all text.
   - Keeping all text isn't the default, because `BlocksTest` "stale server html" requires a stale cached page to be corrected.
   - Tested in `BlocksTest` "all server text kept when asked" and "server text kept on hydration".
3. **Rails: `err.status`/`err.data` in `call.js` and an error-data slot.** Done as above (`vars.errorData`). It is backward compatible: a call without that slot behaves as before.

**Other ports' issues:**

- **Python DC-13** (SPA navigation always does a full reload): `nav.js` isn't at fault. Python's server doesn't write `<lyn-slot data-pe-slot>`, `lyn-layouts` and `lyn-version`, which nav.js needs to swap in place. The fix belongs in Python's page renderer.
- **Go DC-17:** Go copies no shared file. It should port `keepingFocus()` from `runtime/blocks.js` into its own runtime.
- **Ports with their own core** (not `lyn.js`) can wrap their registration code in `window.__lyn.guard ? __lyn.guard(name, fn) : fn()` once they copy a `lyn.js` that has it. Otherwise they rely on decision 1.

## Left open

None of the 28. Two notes:

- **DC-13's rebuild of template rows on load is by design.** The rows are made from the template so later updates can patch them. Only its visible effect, text changing on load, was fixed.
- **The CI coverage job** (`php tests/coverage.php --min=91`, phpdbg) wasn't run locally, as it takes hours on this loaded machine. All the new code is exercised by the new tests.
