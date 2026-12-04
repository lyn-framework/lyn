# Lyn vs Laravel: benchmark

Two more benchmarks measure the browser side:
[js-framework-benchmark](js-framework-benchmark) (Lyn's entry for the standard table-of-rows benchmark) and
[virtual](virtual) (a 100,000-row virtual list, its timings and a memory leak check).

The same page built four ways, measured with `wrk` behind the same nginx + php-fpm.

The page is a shop: 50 products in a table, rendered on the server, and a cart with a "+1" counter and an
"Add to cart" button that computes a total on the server.

| Version | How it's built |
| --- | --- |
| Lyn, no framework | [lyn-app](lyn-app): one `index.php`, `Shop` and `Cart` components, `add_to_cart()` server function |
| Laravel + Blade | The same markup in Blade, **not interactive**: what Laravel costs per page by itself |
| Laravel + Lyn | The same `.lyn` file in `resources/lyn`, rendered with `@lyn(...)` in a Blade layout |
| Laravel + Livewire | The table in Blade, the cart as a Livewire component (`wire:click="inc"`, `wire:click="add"`) |

## Results

Apple M5 (10 cores), 16 GB, macOS. PHP 8.6.0 FPM, 8 static workers, opcache on with timestamp checks off.
nginx 1.31.8. Laravel 13.45 in production mode (`APP_DEBUG=false`, `php artisan optimize`, authoritative
classmap, file sessions). Livewire 4.4.11. `wrk -t4 -c32`, 5 rounds of 10 s per case, interleaved (each round
runs every case once). Every response was a 2xx. Each run is in
[results-2026-12-04.log](results-2026-12-04.log).

### Rendering the page

| | Requests/sec, median (range) | Latency, median | 99th percentile |
| --- | --- | --- | --- |
| Lyn, no framework | 24,146 (19,296–26,819) | 1.26 ms | 3.15 ms |
| Laravel + Blade (not interactive) | 2,643 (2,333–3,553) | 11.05 ms | 51.35 ms |
| Laravel + Lyn | 2,743 (2,233–3,606) | 10.71 ms | 29.79 ms |
| Laravel + Livewire | 2,547 (1,835–2,961) | 11.87 ms | 28.91 ms |

### Clicking

| | Requests/sec, median (range) | Latency, median | 99th percentile |
| --- | --- | --- | --- |
| Lyn "+1" | no request: runs in the browser | 0 | 0 |
| Livewire "+1" | 2,696 (1,800–2,725) | 11.24 ms | 27.15 ms |
| Lyn "Add to cart", no framework | 33,921 (27,081–38,099) | 0.90 ms | 1.56 ms |
| Lyn "Add to cart", in Laravel | 3,210 (2,457–3,502) | 9.42 ms | 25.97 ms |
| Livewire "Add to cart" | 2,605 (1,747–2,869) | 11.84 ms | 23.36 ms |

### Bytes

| | Raw | Gzipped |
| --- | --- | --- |
| Page, Laravel + Blade | 7,775 | 844 |
| Page, Laravel + Lyn (includes the cart's compiled JavaScript) | 4,275 | 1,175 |
| Page, Laravel + Livewire | 10,269 | 1,632 |
| `lyn.js` runtime (not minified) | 48,306 | 12,303 |
| `livewire.min.js` (includes Alpine.js) | 262,250 | 86,287 |
| "Add to cart" click, Lyn: request / response | 48 / 25 | |
| "Add to cart" click, Livewire: request / response | 594 / 789 | |

## What the numbers say

- **Inside Laravel, page rendering costs about the same for all three.** Laravel's own work per request
  (booting, middleware, session) dominates, and the three medians are within the run-to-run noise of each
  other. Lyn does not make a Laravel page slower than plain Blade.
- **Without a framework, Lyn serves about 9× the pages per second**: 24,146 vs 2,643. That's what Laravel
  itself costs, and what a team gives up or gains by choosing standalone Lyn.
- **Clicks are the real difference.** Lyn's "+1" runs in the browser: no request, no server time, no
  network wait. Every Livewire click is a request carrying the component's state (594 bytes up, 789 down here),
  around 11 ms of server time before any network latency.
- **Server calls:** Lyn's server function in Laravel handled 3,210 requests/sec against Livewire's 2,605
  (about 23% more), with a median latency of 9.4 ms vs 11.8 ms; the ranges overlap. The payload is 25× smaller.
- **JavaScript:** 5.1 KB minified and gzipped for Lyn's core runtime, plus the few KB of lists, server calls or
  navigation on pages that use them, vs 86 KB for Livewire with Alpine.

## Caveats

- **One laptop, with other apps running** (browser, editor). Ranges are wide, which is why the runs are
  interleaved and the medians reported. Rerun on a quiet Linux server before quoting numbers publicly.
- **`wrk` and the servers share the machine**, so the absolute numbers are lower than a real deployment's.
  Compare the rows with each other.
- **Throughput at the server, not what users feel.** Real users add network round trips: that's where "no
  request" for "+1" matters most.
- **The Blade version is not interactive.** It's the floor: Laravel's cost for the same HTML.
- **Livewire was written the idiomatic way** (`wire:click` on server methods). Livewire can also run "+1" in the
  browser with Alpine (`x-data`), and that would remove its request too, at the cost of writing that part in
  JavaScript.

## Rerunning

Needs `wrk`, nginx, php-fpm, and the Laravel app in `laravel-app` (see the main README's Laravel section):

```bash
composer create-project laravel/laravel laravel-app && cd laravel-app
composer require livewire/livewire
composer config repositories.lyn path ../..
composer require "lyn/lyn:*@dev"
```

Then add the files this benchmark uses: `resources/lyn/Shop/Shop.lyn` (from `lyn-app`, with
`namespace App\Ui\Shop;`), `app/Support/Catalog.php`, `app/Livewire/Cart.php`, `resources/views/livewire/cart.blade.php`,
`resources/views/bench/*.blade.php`, and three routes (`/bench/blade`, `/bench/lyn`, `/bench/livewire`).
Set `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_DRIVER=file`, `CACHE_STORE=file`, then:

```bash
composer dump-autoload --optimize --classmap-authoritative
php artisan optimize                     # also runs lyn:cache
../../bin/lyn cache ../lyn-app

# Serve lyn-app/public on 127.0.0.1:8811 and laravel-app/public on 127.0.0.1:8812 with php-fpm, then:
php prepare-clicks.php http://127.0.0.1:8812 > clicks.json   # builds the click requests (cookies, CSRF, snapshot)
php run.php clicks.json 10 5                                 # seconds per run, rounds
```

## Found and fixed while benchmarking

- **Runtime version hashing on every request.** The `?v=` version on the runtime's script tag was a SHA-1 of the
  48 KB file, recomputed on every request under php-fpm (59 µs each). It is now computed once and stored in the
  cache directory.
- **Expired sessions in Laravel.** When the CSRF token has expired, Laravel answers a server function call with
  419. The browser now says "Your session has expired. Reload the page and try again." instead of
  "add_to_cart() failed (HTTP 419)".
