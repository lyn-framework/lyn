# Contributing

## Tests

```bash
php tests/run.php
```

Node.js is needed for the browser, parity and island tests; they are skipped without it. The Laravel adapter is
tested against stand-ins for the few Laravel classes it uses; Laravel itself is not a dependency.

## The browser runtime

The files in `runtime/` (`lyn.js`, `nav.js`, `hmr.js`, `blocks.js`, `context.js`, `server.js`, `php.js`) are
the sources. Pages get the minified build in `runtime/dist`, which is committed so that apps using Lyn don't
need Node. After changing a source, build it and commit both:

```bash
npm install          # once: installs terser, the minifier
npm run build        # or `npm run watch` while you work
```

The tests run the built files, and they fail when `runtime/dist` is older than its sources. `php.js` keeps a
fixed shape: helpers as `function name(...)` blocks, then one entry per PHP function. The build minifies
each entry on its own, so that a page still gets only the functions it calls.
