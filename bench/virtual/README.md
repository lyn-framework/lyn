# A 100,000-row virtual list

`Virtual.lyn` is a list of 100,000 rows of which only those in view, and a few around them, are in the page.
Rows differ in shape: a badge that comes and goes, 0 to 4 tags, a meter, a button. "Update" changes every
row's content and some rows' shape. `run.mjs` measures it in headless Chrome and checks it for memory leaks:

```bash
node bench/virtual/run.mjs             # a few minutes
node bench/virtual/run.mjs --quick     # under a minute
```

It builds the page with `build.php`, serves it with `php -S`, and drives Chrome over the DevTools protocol, with
no extra dependency. After every operation it checks every row in the page against what it should show (its
text, badge, tags, meter, class and order), so a wrong patch fails the run.

For scrolling by 3 rows, jumping to a random row, updating every row and picking a row it reports, as median
and 95th percentile:

- **Lyn:** from the event to the patched DOM: the handler, the re-render and the DOM changes.
- **Main thread:** the CPU time Chrome spent on the page for the operation, through the frame that shows it
  (script, style, layout, paint).
- **Script:** the part of that spent running JavaScript.

For memory it repeats jumps, updates, scroll steps and picks in cycles, each ending in the same state, and
compares the JS heap, DOM nodes and event listeners after a garbage collection: growth from cycle to cycle is
a leak, and the run fails.

- `--cycles 12` runs more memory cycles.
- `--json results.json` also saves the numbers.
- `CHROME=/path/to/chrome` sets the browser if it isn't in a usual place.

## Results

Apple M5, 16 GB, macOS; Chrome 158 (headless), Node 24. `node bench/virtual/run.mjs` on 2026-12-05: every row in
view was right after every operation (1,213 checks).

| Operation (runs) | Lyn | Main thread | Script |
| --- | --- | --- | --- |
| Scroll by 3 rows (300) | 0.20 ms (p95 0.30) | 1.05 ms (p95 1.44) | 0.19 ms (p95 0.25) |
| Jump to a random row (150) | 0.30 ms (p95 0.40) | 1.47 ms (p95 2.09) | 0.29 ms (p95 0.36) |
| Update every row (60) | 0.20 ms (p95 0.30) | 1.41 ms (p95 2.24) | 0.20 ms (p95 0.28) |
| Pick a row (80) | 0.10 ms (p95 0.20) | 0.64 ms (p95 0.96) | 0.10 ms (p95 0.16) |

Every operation, at its 95th percentile, fits in a 60 fps frame (16.7 ms) many times over.

Memory after garbage collection, before the cycles (0) and after each:

| Cycle | JS heap | DOM nodes | Listeners |
| --- | --- | --- | --- |
| 0 | 1,162.5 KB | 477 | 5 |
| 1 | 1,168.6 KB | 477 | 5 |
| 2 | 1,189.3 KB | 477 | 5 |
| 3 | 1,192.1 KB | 477 | 5 |
| 4 | 1,192.1 KB | 477 | 5 |
| 5 | 1,192.2 KB | 477 | 5 |
| 6 | 1,192.3 KB | 477 | 5 |
| 7 | 1,201.7 KB | 477 | 5 |
| 8 | 1,201.7 KB | 477 | 5 |

No leak. DOM nodes and listeners don't change. The heap grows in a few steps and stays flat between them,
which is the browser warming its caches of compiled code; a leak would grow by about the same amount every
cycle, since each cycle does the same jumps, updates, scroll steps and picks.
