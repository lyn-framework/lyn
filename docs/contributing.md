# Contributing

## Tests

```bash
php tests/run.php
```

`php tests/run.php Compiler Parity` runs only the suites whose names contain one of those words.

Node.js is needed for the browser, parity and island tests; they are skipped without it. The Laravel adapter is
tested against stand-ins for the few Laravel classes it uses (`tests/laravel`); Laravel itself is not a
dependency.

### Coverage

```bash
php tests/coverage.php             # every file's coverage, then the lines no test runs
php tests/coverage.php --min=100   # fails below 100%
```

It covers both halves: `src/` (PHP, recorded by phpdbg, which comes with PHP: no Xdebug or PCOV needed) and
the browser runtime in `runtime/` (recorded by V8 in the Node processes the tests start, which run an
unminified build of it). A runtime line counts as run only when all of it ran: a `||` fallback or a ternary
branch that no test takes leaves its line uncovered. `--only=src/Compiler` limits the report to files under
that path, and suite names work as they do for `tests/run.php`.

### The DevTools extension

```bash
node devtools/test/run.mjs
```

It has checks of its own, which need Chrome: they serve `examples/board` and click through the panel beside
it (see [devtools/README.md](../devtools/README.md#working-on-it)). `php tests/run.php` doesn't run them.

## The browser runtime

The files in `runtime/` (`lyn.js`, `nav.js`, `hmr.js`, `blocks.js`, `components.js`, `context.js`, `server.js`, `php.js`) are
the sources. Pages get the minified build in `runtime/dist`, which is committed so that apps using Lyn don't
need Node. After changing a source, build it and commit both:

```bash
npm install          # once: installs terser, the minifier
npm run build        # or `npm run watch` while you work
```

The tests run the built files, and they fail when `runtime/dist` is older than its sources. `php.js` keeps a
fixed shape: helpers as `function name(...)` blocks, then one entry per PHP function. The build minifies
each entry on its own, so that a page still gets only the functions it calls.
