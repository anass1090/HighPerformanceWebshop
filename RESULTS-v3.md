# Results — version 3

**Setup:** my laptop (Windows with WSL2, 18 threads), like version 2. The "v2" numbers are from RESULTS-v2.md.

## In short

- **Laravel Octane makes the shop 5–10 times faster.** At 2,500 visitors: 1,876 requests per second instead of 342,
  with the same 5 workers.
- **With 18 workers: 2,695 requests per second,** and 99% of requests answer within 0.5 seconds.
- **Still no overselling.** 0 in every test.

## What changed

PHP-FPM starts Laravel from scratch for every request and throws it away afterwards. It also opens a new database
connection every time. Octane starts Laravel once and keeps it in memory, with its database connection open. Each
request only runs the controller.

Octane runs on RoadRunner. RoadRunner also accepts FastCGI on port 9000, like PHP-FPM, so OmniInfra's proxy didn't
need to change.

## Test results

### spike.js: 0 to many visitors in 10 seconds, all trying to buy

| Visitors | Version               | Median | p99    | Requests/s | Oversold |
|----------|-----------------------|--------|--------|------------|----------|
| 500      | v2 (PHP-FPM, 5)       | 517ms  | 2.92s  | 375        | 0        |
| 500      | v3 (Octane, 5)        | 3ms    | 1.43s  | 692        | 0        |
| 500      | v3 (Octane, 18)       | 3ms    | 13ms   | 736        | 0        |
| 2,500    | v2 (PHP-FPM, 5)       | 5.47s  | 6.32s  | 342        | 0        |
| 2,500    | v3 (Octane, 5)        | 509ms  | 2.73s  | 1,876      | 0        |
| 2,500    | v3 (Octane, 18)       | 212ms  | 494ms  | 2,695      | 0        |
| 5,000    | v2 (PHP-FPM, 5)       | 10.64s | 31.15s | 254        | 0        |
| 5,000    | v3 (Octane, 5)        | 1.48s  | 4.88s  | 1,948      | 0        |
| 5,000    | v3 (Octane, 18)       | 1.01s  | 1.66s  | 2,637      | 0        |

No failed requests in any v3 run.

At 500 visitors the shop is no longer the limit: visitors wait 1 second between tries, so there just aren't more
requests to handle.

### checkout.js: 50 buyers, 200 attempts for 100 pairs

| Version          | Median | p99   | Requests/s | Oversold |
|------------------|--------|-------|------------|----------|
| v2 (PHP-FPM, 5)  | 1.60s  | 3.24s | 30         | 0        |
| v3 (Octane, 5)   | 1.56s  | 3.14s | 32         | 0        |
| v3 (Octane, 18)  | 419ms  | 1.05s | 97         | 0        |

Buying hardly gets faster with Octane alone: the worker still waits 300ms for every payment, and that wait doesn't
change. More workers do help, because more payments can wait at the same time.

## Problems solved

| Problem                          | Version 3                                                     |
|----------------------------------|---------------------------------------------------------------|
| 2. Only 5 visitors at once       | **Much better:** 18 workers, each one a lot faster            |
| 5. Every visit opens a database connection | **Solved:** Octane keeps the connection open        |
| 3. Workers wait for the payment  | Not yet: still 300ms per order per worker (version 4)          |
| 4. A slow payment slows everyone | Not yet (version 4)                                            |

## How to switch

```bash
docker compose up -d app                    # Octane, 5 workers (default)
WORKERS=18 docker compose up -d app         # Octane, 18 workers
SERVER=fpm docker compose up -d app         # back to PHP-FPM
```
