
# Laravel vs Lyn vs Rust Benchmark

`wrk -t4 -c32`, median of 3 interleaved rounds of 3s each (PHP 8.6.0 FPM 8 workers + OPcache, Rust release native).

## Page Render (50-product SSR)

| Stack | Requests/sec (range) | Median | 99th pct | Non-2xx |
| --- | ---: | ---: | ---: | ---: |
| Rust (raw native HTTP/1.1) | **145,584** (143,500–145,681) | 0.18 ms | 0.56 ms | 0 |
| Laravel for Rust (0.3.0) | **136,052** (129,068–139,393) | 0.22 ms | 2.04 ms | 0 |
| Lyn (standalone PHP 8.6 FPM) | **32,453** (32,205–33,156) | 0.94 ms | 2.06 ms | 0 |
| Laravel + Blade | **2,617** (2,605–2,755) | 11.93 ms | 23.29 ms | 0 |
| Laravel + Lyn | **2,329** (2,262–2,370) | 13.40 ms | 20.62 ms | 0 |
| Laravel + Livewire | **2,235** (1,930–2,236) | 14.18 ms | 17.83 ms | 0 |

## Server Action / RPC ("Add to cart")

| Stack | Requests/sec (range) | Median | 99th pct | Non-2xx |
| --- | ---: | ---: | ---: | ---: |
| Rust (raw JSON RPC) | **145,280** (145,053–146,849) | 0.19 ms | 0.42 ms | 0 |
| Laravel for Rust (0.3.0) | **171,381** (166,989–175,115) | 0.15 ms | 0.55 ms | 0 |
| Lyn (standalone RPC) | **44,717** (42,512–45,984) | 0.68 ms | 1.56 ms | 0 |
| Laravel + Lyn RPC | **2,450** (2,394–2,540) | 12.80 ms | 18.81 ms | 0 |
| Laravel + Livewire | **2,161** (2,130–2,214) | 14.67 ms | 18.11 ms | 0 |

