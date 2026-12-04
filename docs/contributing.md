# Contributing

## Tests

```bash
php tests/run.php
```

Node.js is needed for the browser, parity and island tests; they are skipped without it. The Laravel adapter is
tested against stand-ins for the few Laravel classes it uses; Laravel itself is not a dependency.
