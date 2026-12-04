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
