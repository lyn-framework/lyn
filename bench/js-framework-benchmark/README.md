# Lyn in js-framework-benchmark

Lyn's entry for [js-framework-benchmark](https://github.com/krausest/js-framework-benchmark) (keyed): a
table of rows built, updated, swapped and removed in the browser. `Main.lyn` is the whole app; the rows are
made in event handlers, so everything after the first page is browser work.

To run it in a checkout of the benchmark:

```bash
php bench/js-framework-benchmark/build.php /path/to/js-framework-benchmark/frameworks/keyed/lyn
cp bench/js-framework-benchmark/package*.json /path/to/js-framework-benchmark/frameworks/keyed/lyn/
```

Then, in the benchmark's checkout, start its server (`npm start`) and run
`cd webdriver-ts && node dist/benchmarkRunner.js --headless --framework keyed/lyn keyed/vanillajs`.
