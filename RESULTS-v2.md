# Results — version 2

Version 1 and its problems are in [RESULTS.md](RESULTS.md), the plan is in [PLAN.md](PLAN.md).

**Setup:** a different machine than version 1. RESULTS.md ran on my PC (i9-13900K, 32 threads, Linux). These tests
ran on my laptop: Windows with WSL2, 18 threads and about 15 GB of memory for WSL2. The rest is the same: k6 on the
same machine through the proxy, 5 PHP-FPM workers, payments take 300ms, persistent connections off.

## In short

- **The shop doesn't oversell anymore.** 0 oversold in every test, also at 5,000 visitors. In version 1 it was 2–4
  every time.
- **Declined payments give the pair back.** With 20% of payments declined, still exactly 100 paid orders.
- **A payment without an answer can't sell a pair twice.** The order stays "pending" and keeps its pair.
- **Speed is about the same.** The differences I measured are smaller than the difference between two runs of the
  same test.

## What changed

`POST /api/order` in `src/app/Http/Controllers/ShopController.php`:

| Step | Version 1                                 | Version 2                                                              |
|------|-------------------------------------------|------------------------------------------------------------------------|
| 1    | Read the stock. 0? "Sold out"             | Same, but only as a shortcut (see below)                               |
| 2    | Charge the payment                        | Reserve a pair and save a **pending** order, in one transaction        |
| 3    | Take one off the stock, save the order    | Charge the payment, outside the transaction                            |
| 4    |                                           | Paid → order **paid**. Declined → order **failed**, pair back. No answer → stays **pending** |

**Reserving is one atomic step:**

```sql
UPDATE products SET stock = stock - 1 WHERE id = 1 AND stock > 0;
```

Checking the stock and taking one off happen in the same statement. If two buyers send it at the same time, Postgres
makes the second one wait until the first is done, and then checks `stock > 0` again. If 0 rows changed, the buyer
gets "Sold out" and nobody is charged. In version 1 those two steps were separate, with 300ms of payment in between:
that gap was the overselling.

**The read in step 1 is only a shortcut.** It can be out of date, so it's only trusted when it says "sold out". When it
says there's stock, the UPDATE decides. Without it, every sold-out visitor started a transaction for nothing.

**Also new:**

- `orders.status` (`pending`, `paid`, `failed`). Orders from version 1 got `paid`.
- `CHECK (stock >= 0)` on the stock. If any code ever tries to go below 0, the database refuses. Tested by hand:
  `UPDATE products SET stock = -1` gives an error.
- `GET /api/product` also returns `pending` and `failed`. `orders` is still the number of paid orders, so the page
  didn't need to change. It still uses 2 queries, like version 1.
- The fake payment can decline payments: `FAIL_RATE=0.2` declines 20% with a 402.
- The k6 tests accept 402 ("declined") as a normal answer, count paid and pending orders as taken pairs, and check
  that stock + paid + pending is exactly 100.

## Comparing fairly

Two things changed since version 1: the machine (laptop instead of PC, see Setup) and the Docker image (Debian instead
of Alpine, Xdebug installed but off). So I didn't compare with the numbers in RESULTS.md. I first ran the version 1
code again on the laptop with the new image, and compared version 2 with that. All "v1" numbers below are from that
rerun.

The rerun gave almost the same results as RESULTS.md on the PC: about 375 requests per second, oversold 2–4. A machine
with fewer threads, under WSL2, hits the same limit. That supports what version 1 found: the limit is the 5 workers,
not the hardware.

## Test results

### checkout.js: 50 buyers, 200 attempts for 100 pairs (5 runs each)

| Run | v1 oversold | v1 median | v1 p99 | v2 oversold | v2 median | v2 p99 |
|-----|-------------|-----------|--------|-------------|-----------|--------|
| 1   | 3           | 1.98s     | 3.94s  | **0**       | 1.72s     | 3.65s  |
| 2   | 3           | 1.71s     | 3.51s  | **0**       | 1.60s     | 3.25s  |
| 3   | 2           | 1.65s     | 3.51s  | **0**       | 1.60s     | 3.21s  |
| 4   | 4           | 1.91s     | 4.72s  | **0**       | 1.57s     | 3.22s  |
| 5   | 4           | 1.67s     | 3.23s  | **0**       | 1.59s     | 3.24s  |

Requests per second: v1 23–29, v2 28–30. In every v2 run: 100 paid, 0 pending, stock 0, pairs add up.

### spike.js: 0 to 500 or 2,500 visitors in 10 seconds, all trying to buy

| Visitors | Version            | Oversold | Median | p95   | p99   | Requests/s |
|----------|--------------------|----------|--------|-------|-------|------------|
| 500      | v1                 | 3        | 499ms  | 715ms | 3.09s | 376        |
| 500      | v2, run 1          | **0**    | 517ms  | 614ms | 2.92s | 375        |
| 500      | v2, run 2          | **0**    | 735ms  | 1.02s | 2.75s | 307        |
| 2,500    | v1                 | 3        | 5.18s  | 5.80s | 6.24s | 373        |
| 2,500    | v2, run 1          | **0**    | 5.47s  | 6.12s | 6.32s | 342        |
| 2,500    | v2, run 2          | **0**    | 5.12s  | 5.84s | 5.95s | 362        |

No failed requests in any of these runs.

I also ran spike.js at 5,000 visitors, before adding the sold-out shortcut: **0 oversold**, median 10.6s, p99 31s,
254 requests per second, 0.05% failed. Version 1 oversold 4 at this load. The waiting times are as bad as in
version 1, because the 5 workers are still the limit.

**About the speed:** the first version 2 runs, without the shortcut, did 324–351 requests per second, which looked
7–13% slower than version 1. My guess was the extra transaction for every sold-out visitor, so I added the shortcut.
After that, two runs of exactly the same test gave 375 and 307. That's a difference of 20% with nothing changed, so
the 7–13% is inside the noise and I can't say version 2 is slower or faster. Likely causes: the laptop heating up and
slowing itself down after many runs in a row, Windows and WSL2 doing things in the background, and other containers
running. To measure small differences I'll need more runs, breaks between them, and preferably the PC from version 1.

### Declined payments: checkout.js with FAIL_RATE=0.2 (3 runs)

| Run | Paid | Declined | Pending | Stock left | Oversold | Pairs add up |
|-----|------|----------|---------|------------|----------|--------------|
| 1   | 100  | 19       | 0       | 0          | **0**    | yes          |
| 2   | 100  | 27       | 0       | 0          | **0**    | yes          |
| 3   | 100  | 23       | 0       | 0          | **0**    | yes          |

Every declined payment gave its pair back, and someone else bought it. In the end exactly 100 pairs were sold.

### Payment without an answer: 5 buyers, 3 pairs, payments take 12 seconds

The app gives up on a payment after 10 seconds. I set the fake payment to 12 seconds and sent 5 orders at once.

| Buyers | Answer                                        | Time  |
|--------|-----------------------------------------------|-------|
| 2      | 409 "Sold out"                                | 0.5s  |
| 3      | 504 "We could not confirm your payment yet. Your order is pending." | 10s |

After: stock 0, 3 pending, 0 paid. The 3 pairs stay reserved, because the provider may have charged (and the fake one
did, 2 seconds later). In version 1 the same test ends in a crash (500): no order saved, stock untouched, but the
provider charged, so 3 buyers paid without an order (problem 6). Giving the pair back on a timeout would be just as
bad: then it could be sold to someone else while the first buyer already paid for it.

## Which problems are solved

| Problem (RESULTS.md)                       | Status in version 2                                                    |
|--------------------------------------------|------------------------------------------------------------------------|
| 1. The shop sells more than it has         | **Solved.** 0 oversold in every test                                   |
| 2. Only 5 visitors at the same time        | Not yet (version 3)                                                    |
| 3. A worker waits for the payment          | Not yet (version 4)                                                    |
| 4. A slow payment slows the whole shop     | Not yet (version 4)                                                    |
| 5. Every visit goes to the database        | Not yet (version 3)                                                    |
| 6. Someone can pay and get no order        | **Partly.** Every payment now has an order. A timed-out payment stays "pending", but nothing checks it with the provider yet |
| 7. Someone can pay twice                   | Not solved. The buyer still sees an error after a timeout and can click again |

## What's left

- **Pending orders that never finish.** A timeout leaves the order pending forever, with its pair. A cleanup job
  should ask the provider what happened: charged → paid, not charged → failed and pair back. With real Stripe the
  webhook does this.
- **Paying twice (problem 7).** Needs the unique key from the page (`Idempotency-Key`), so a second click returns the
  existing order. Left out on purpose to keep this version about the stock.
- **Speed.** Unchanged, as expected: still 5 workers. That's version 3.

## How to run the new tests

```bash
# Declined payments
FAIL_RATE=0.2 docker compose up -d payment
docker compose run --rm --name webshop-k6 k6
docker compose up -d payment

# Payment without an answer
DELAY_MS=12000 docker compose up -d payment
curl -k -X POST https://shop.anass.test/api/reset -H 'Content-Type: application/json' -d '{"stock":3}'
for i in 1 2 3 4 5; do curl -k -X POST https://shop.anass.test/api/order -H 'Accept: application/json' & done; wait
curl -k https://shop.anass.test/api/product
docker compose up -d payment
```
