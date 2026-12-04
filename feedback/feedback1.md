# Feedback #1: challenges building the Agora forum in Lyn

Written while building [`examples/forum`](../examples/forum), a large forum app (SQLite + FTS5 search, voting, reactions, polls,
mentions, notifications, private messages, moderation, live updates). Each entry says what I tried, what
happened, the workaround I used, and what Lyn could do about it.

Severity: **High** means I had to bend the app's design around it; **Medium** means a workaround with a cost;
**Low** means friction or a doc gap.

| # | Challenge | Severity | Kind |
|---|---|---|---|
| 1 | No documented way to output trusted HTML | High | Missing API |
| 2 | Reactive markup can't show server-made HTML | High | Missing API |
| 3 | No "on mount" hook | High | Missing API |
| 4 | JS interop: `.` vs `->`, no method calls on locals | Low | Docs, errors |
| 5 | No `urlencode()` in reactive markup | Medium | Browser functions |
| 6 | Components shadow PHP functions case-insensitively | Medium | `lyn check` |
| 7 | An apostrophe in JSX text inside `{...}` breaks parsing | High | Parser bug |
| 8 | Lists re-render whole; form rows unrolled by hand | Medium | Runtime |
| 9 | Handler local vs arrow-function parameter name clash | Medium | Compiler bug |
| 10 | Keyword-named component passes check, page 404s | High | `lyn check`, dev errors |
| 11 | `lyn serve` doesn't run `public/index.php` | High | Dev/prod parity |
| 12 | Sign in/out leaves layout islands stale under SPA navigation | Medium | Navigation |
| 13 | `Response` constructor order, no non-JSON helpers | Low | API, docs |
| 14 | Browser `strlen` counts bytes, `substr`/`strpos` count UTF-16 units | Low | Browser functions |

---

## 1. No documented way to output trusted HTML (High)

**Tried:** render a post's Markdown, which is converted to HTML on the server, inside a component.
**Happened:** `{$html}` escapes it, which is right by default, but the docs name no way to say "this string is
already safe HTML". The compiler internally uses `Lyn\Runtime\RawHtml`, and returning one from an expression
prints it unescaped, but that class is in the `Runtime` namespace and undocumented.
**Workaround:** a one-line helper `trusted(string $html): RawHtml` in `ui/Lib/html.lyn`, used only for HTML
the Markdown renderer produced.
**Suggestion:** a documented public API, such as `Lyn\Html::raw($html)` or a `<div html={$html} />`
attribute that greps easily in review, like React's `dangerouslySetInnerHTML`. Reactive markup needs it too
(see 2).

## 2. Reactive markup can't show server-made HTML (High)

**Tried:** a live Markdown preview tab in the composer, and an inline post editor that updates the post body
after saving.
**Happened:** HTML built in the browser is always escaped, and there is no raw-HTML equivalent in reactive
blocks, so a preview string from the server can't be shown through state.
**Workaround:** the handler writes the DOM itself:
`$pv = document.getElementById('preview-1'); $pv->innerHTML = previewMarkdown($body);`. That works, but
the element lives outside Lyn's knowledge: if a re-render replaces it, the preview is lost, and ids must be
unique by hand.
It hit again in private messages: the conversation is a state list (new messages are appended live), so
each message's Markdown HTML can't be shown. Messages there are plain text with `white-space: pre-wrap`,
while forum posts, rendered on the server, get full Markdown.
**Suggestion:** the same raw-HTML attribute as in 1, allowed in reactive markup.

## 3. No "on mount" hook (High)

**Tried:** start polling for new replies when a thread page opens, restore an autosaved draft from
`localStorage`, and focus the composer.
**Happened:** handlers only run on DOM events, so nothing runs when an island appears.
**Workaround:** live updates are an explicit "Live" toggle that starts `setInterval`; draft restore runs in
the textarea's `onFocus`. Both are worse UX than doing it on load.
**Suggestion:** `onMount={() => ...}` on an element (and a matching cleanup for SPA swaps, so intervals don't
leak when the user navigates away).

## 4. JS interop: `.` on globals, `->` on locals, and no method calls on locals (Low)

**Tried:** `$el = document.getElementById('ta'); $s = $el.selectionStart;`
**Happened:** compile error "Unknown name 'selectionStart' (did you mean $selectionStart?)", because `.` after
a `$variable` is PHP concatenation. `$el->selectionStart` works. Meanwhile globals use JavaScript dots
(`document.getElementById(...)`, `e.target.value`), and assigning to a chain
(`document.getElementById('x').innerHTML = ...`) is "Cannot assign to this expression".
Method calls on a local are refused too: `$el->classList->add('open')` doesn't compile, so
calls have to go through the global chain again (`document.getElementById('x').classList.add('open')`).
**Workaround:** put the element in a local, then `$el->innerHTML = ...`; for method calls, repeat the
`document.getElementById(...)` chain.
**Suggestion:** document the rule ("JS globals and the event use dots; your variables use `->`; methods only
on globals"), allow method calls on locals that hold JS values, and make the error for `$el.prop` suggest
`$el->prop`.

## 5. No `urlencode()` in reactive markup (Medium)

**Tried:** a typeahead's "All results for …" link, `href={'/search?q=' . urlencode($q)}`, where `$q` is state.
**Happened:** `urlencode()` and `rawurlencode()` are not among the PHP functions Lyn runs in the browser, and
`encodeURIComponent()` is refused outside event handlers ("is a browser API and can only be used in event
handlers").
**Workaround:** a hand-written `qs()` in `ui/Lib/format.lyn` that `str_replace`s the characters that break a
query value. It's incomplete by design, which is the kind of code a framework should spare people.
**Suggestion:** add `urlencode`, `rawurlencode` and `http_build_query` to the browser function list
(`encodeURIComponent` is a one-line mapping for the first two).

## 6. A component named like a PHP function shadows it (Medium)

**Tried:** a `Time(int $ts)` component for timestamps, in the same namespace as code that calls `time()`.
**Happened:** PHP function names are case-insensitive, so inside `Forum\Ui\Components`, `time()` resolves to
the component. `lyn check` reported it ("Time is a component; render it with <Time /> in markup instead of
calling it"), which is a good error, but the component's own body also called `time()` and would have
recursed. `Date`, `Count`, `Max`, `Header`, `Link`, `Range`, `Key` are all natural component names with the
same trap.
**Workaround:** renamed it `When`.
**Happened again** with two of my own functions: a data function `activityGrid()` and a component
`ActivityGrid` can't both be imported into one file (`use function` is case-insensitive too). That error was
clear ("refers to the function …activityGrid(), which is not a component"); I renamed the data function.
And a third and fourth time: `conversationView()` vs `ConversationView`, `reportQueue()` vs `ReportQueue`. The natural naming scheme
("`fooView()` returns the data, `<FooView>` shows it") collides every time.
A fifth one got through: `Pages/Leaderboard.lyn` imported the data function `leaderboard()` and declared the
`Leaderboard` page. `lyn check` passed, and `/leaderboard` was a 500 ("Cannot redeclare function"). Fixed
with `use function ...\leaderboard as leaderboardData`. (`lyn check` now reports this clash, in work that
isn't committed yet.)
**Suggestion:** have `lyn check` warn when a component's name equals a PHP built-in function
(case-insensitively), with the reason, before anyone calls it.

## 7. An apostrophe in JSX text inside `{...}` breaks parsing (High, parser bug)

**Tried:**

```php
{$panel === 'edit' ? (
    <form>... <div class="hint">Edits in the first 5 minutes don't create a revision.</div></form>
) : null}
```

**Happened:** `Unclosed '{' in JSX`, pointing at the opening `{` many lines above, not at the apostrophe.
The same text directly in a component's top-level JSX compiles fine; inside an embedded expression the
scanner seems to treat `'` in JSX text as the start of a PHP string and runs to the end of the file. A forum
is full of English text (don't, can't, you're), so this hit several times, and the error location made it
slow to find (I bisected with a probe file).
**Workaround:** typographic apostrophes (’) in JSX text, or the text as a PHP string: `{"don't"}`.
**Suggestion:** when scanning an embedded expression, track JSX element context so text children aren't
scanned as PHP; at least, report the line of the unterminated quote.

## 8. Lists re-render whole, so dynamic form rows must be unrolled by hand (Medium)

**Tried:** a poll builder with "+ Option": `array_map` over `$options` state rendering an `<input>` per option.
**Happened:** as documented in Limits, the list is rebuilt on every change, so the input being typed in loses
focus after each keystroke. Any "add another row" form (poll options, invite several emails, table editors)
hits this.
**Workaround:** six inputs written out one by one, each bound to `$opts[0]` … `$opts[5]`, with
`hidden={$optCount < 3}` on the optional ones (see `NewThreadForm`).
**Suggestion:** keyed list reconciliation (`key={$i}`) that patches existing elements instead of replacing
them; or at least keep focus and selection on the element at the same position when the markup is identical.

## 9. A handler local can't share a name with an arrow-function parameter elsewhere (Medium, compiler bug)

**Tried:**

```php
$matches = array_filter($items, fn($t) => str_starts_with($t, $q));
...
<input onInput={(e) => { $t = e.target.value; $q = $t; }} />
```

**Happened:** "$t was computed on the server when the page rendered and can't change in the browser". `$t`
inside the handler is a fresh local, unrelated to the arrow function's parameter, but the analyzer treats any
name bound in the component body as a server value. Reproduced in a 10-line file.
**Workaround:** rename the handler local (`$typed`).
**Suggestion:** scope arrow-function parameters to their arrow function when collecting the component's
server variables.

## 10. A component named with a PHP keyword passes `lyn check`, then the page silently 404s (High)

**Tried:** `Pages/New.lyn` with `function New(int $category = 0)` for the `/new` page.
**Happened:** `lyn check` reported no problems. At runtime the compiled file can't be parsed (`new` is a
reserved word; PHP only allows keywords as *method* names), and `/new` answered **404** with nothing in the
dev server's log, so it looked like a routing problem rather than a compile error.
**Workaround:** `NewThread` with `#[Route('/new')]`.
**Suggestion:** `lyn check` should reject components and functions named after reserved words (`New`, `List`,
`Function`, `Match`, `Print`, `Echo`, `Include`, `Default`, `Switch`, `Static`…: several are natural page
names), and a page whose compiled file fails to load should be a 500 with the parse error in dev, not a 404.

## 11. `lyn serve` doesn't run `public/index.php`, so app bootstrap silently doesn't happen in dev (High)

**Tried:** what [Context](../docs/context.md) says: `Context::define('viewer', ...)` and
`Context::define('unread', ...)` in `public/index.php`, before `->run()`.
**Happened:** under `lyn serve` the header always showed "Sign in", even for a signed-in member, while the
page body (which calls `currentUser()` itself) knew who they were. The dev server writes its own router
(`src/Cli/Application.php`, `pagesRouter()`) and never includes `public/index.php`, so `Context::get('viewer')`
was null. Nothing warned. Anything else an app puts there (session settings, error handlers, a DI container,
`ServerRegistry::configure()`) would be skipped the same way, and the app behaves differently in dev and prod.
**Workaround:** `bootContext()` is idempotent and also runs from `currentUser()`, which every page and the
layout call before rendering.
**Suggestion:** a bootstrap file both entry points run, e.g. `"bootstrap": "app/boot.php"` in `lyn.json`, or
have `lyn serve` include `public/index.php` when it exists. Until then, say in docs/context.md that
`lyn serve` skips it.

## 12. Signing in or out leaves the layout's islands stale under SPA navigation (Medium)

**Tried:** `navigate(signIn($login, $password))` from the sign-in form.
**Happened:** the next page arrives in place and swaps only what is inside the shared layout, so the header
(in the root layout) still showed "Sign in / Join" with the user signed in, until a full reload. Same for
sign-out and anything else that changes who the viewer is.
**Workaround:** `location.assign(signIn(...))` for a full page load.
**Suggestion:** `navigate($url, reload: true)`, or a response header a server function can set (e.g.
`Lyn\Page::invalidateLayout()`) that makes the next navigation re-render from the root.

## 13. Non-JSON endpoint responses: constructor order and no helpers (Low)

**Tried:** an RSS feed from `#[Route('/feed.xml')]`, returning `new Response($xml, 200, [...headers])`.
**Happened:** a 500 at runtime, `Argument #1 ($status) must be of type int`. The constructor is
`(int $status, array $headers, string $body)`, the reverse of Laravel's and Symfony's `(body, status,
headers)`, and docs/endpoints.md shows only `Response::json()` ("or any body and headers" without the
signature). `lyn check` couldn't catch it, as the call is plain PHP.
**Suggestion:** document the constructor, and add `Response::text($body, $status, $headers)` /
`Response::make($body, $contentType)` so the common case can't be written backwards.

## 14. Browser `strlen` counts UTF-8 bytes, but `substr` and `strpos` count UTF-16 units (Low)

**Tried:** the composer's toolbar helpers (`wrapSel`, `prefixLines`, mention completion) cut the textarea's
value at `selectionStart`/`selectionEnd` with `substr`.
**Happened:** it works in the browser, because `runtime/php.js` implements `substr` and `strpos` with
JavaScript string indices, which match the textarea's UTF-16 offsets. But the same function run in PHP counts
bytes, and the browser's own `strlen` counts UTF-8 bytes (`utf8Length`), so
`substr($s, 0, strlen($s) - 1)` drops a different amount of text on each side as soon as the text has an
accent or an emoji. No error, only a silent mismatch between the server and the browser.
**Workaround:** none needed for the forum: the helpers only ever run in the browser, on offsets that came
from the browser. Code shared by both sides should use the `mb_` functions, which agree.
**Suggestion:** make the byte functions consistent in the browser (all bytes, or all code units, with a
note in docs/limits.md), or have `lyn check` suggest `mb_substr` when a browser-run function mixes `strlen`
with `substr`.

---

## What worked well

- **Server functions as the whole API.** Calling a PHP function from a handler and getting its value back
  made a large interactive surface (votes, reactions, polls, mod tools, chat) quick to write. Keeping every
  browser-callable function in `ui/Actions`, each starting with `requireUser()`, made the security review
  one folder.
- **Errors from `lyn check`** were usually precise and said what to do instead (state declared too late,
  component called as a function, browser API outside a handler). Items 7, 9 and 10 are the exceptions.
- **`context()`** for state shared between islands (the bell and inbox counts, quoting a post into the
  composer) needed no wiring at all.
- **Plain PHP for everything else.** PDO, sessions, FTS5 queries and Markdown rendering are ordinary PHP
  files with no framework layer in the way, and `#[Route]` on a plain function gave a JSON API and an RSS
  feed in a few lines.
- **SPA navigation** kept pages fast with no extra code, apart from item 12.
