# Results — version 1

**Setup:** my PC (i9-13900K, 32 threads, 32 GB, Linux). k6 runs on the same PC and goes through the proxy like a real
visitor. 5 PHP-FPM workers, payments take 300ms.

## In short

- The shop sells more than it has in almost every test.
- It handles about 380 requests per second, no more.
- From about 1,000 visitors at once it gets very slow.
- A slow payment makes the whole shop slow, also for people who only look.

## Test results

### checkout.js: 50 buyers, 200 attempts for 100 pairs

| Run | Orders | Oversold | Median | p99   | Requests/s |
|-----|--------|----------|--------|-------|------------|
| 1   | 104    | 4        | 1.83s  | 3.50s | 28         |
| 2   | 102    | 2        | 1.66s  | 3.48s | 29         |
| 3   | 101    | 1        | 1.90s  | 3.80s | 28         |
| 4   | 103    | 3        | 1.93s  | 3.52s | 28         |
| 5   | 100    | 0        | 1.64s  | 3.46s | 29         |

### browse.js: visitors look, 5% buy

| Visitors | Looking: median | Looking: p99 | Buying: median | Buying: p99 | Requests/s |
|----------|-----------------|--------------|----------------|-------------|------------|
| 200      | 9ms             | 398ms        | 315ms          | 322ms       | 65         |
| 1,000    | 161ms           | 1.84s        | 389ms          | 731ms       | 291        |
| 5,000    | 7.98s           | 14.36s       | 9.21s          | 15.37s      | 366        |

### spike.js: 0 to many visitors in 10 seconds, all trying to buy

| Visitors | Oversold | Median | p99    | Requests/s | Failed | Never got an answer |
|----------|----------|--------|--------|------------|--------|---------------------|
| 500      | 4        | 522ms  | 3.07s  | 357        | 0%     | 0                   |
| 1,000    | 3        | 1.49s  | 4.32s  | 387        | 0%     | 0                   |
| 2,500    | 3        | 4.81s  | 6.17s  | 382        | 0%     | 0                   |
| 5,000    | 4        | 8.93s  | 23.87s | 287        | 0.06%  | 523                 |
| 10,000   | 3        | 9.71s  | 59.99s | 286        | 1.83%  | 5,969               |

### slow-payment.js: payments take 2 seconds

Buying: median 4.07s. Looking: median 3.08s (instead of 9ms). 2.6 orders per second.

### CPU

| Test               | Requests/s | PHP  | Database | k6  | Whole PC busy |
|--------------------|------------|------|----------|-----|---------------|
| spike.js at 2,500  | 400        | 368% | 195%     | 11% | 20%           |
| spike.js at 10,000 | 277        | 339% | 164%     | 10% | 20%           |

100% = 1 thread. PHP uses about 4 of its 5 workers, while 80% of the PC does nothing. Memory stayed small.

### Keeping database connections open

PHP normally opens a new database connection for every request. With persistent connections each worker keeps one
open. spike.js at 2,500:

|                     | New connection each time | Persistent |
|---------------------|--------------------------|------------|
| Connections opened  | 17,193                   | 3–6        |
| Requests per second | 374–393                  | **1,396–1,408** |
| Median              | 4.53–4.94s               | **0.83–0.85s**  |
| Database CPU        | 190%                     | **26%**    |
| Oversold            | 3–4                      | 3–4        |

One setting, 3.6 times more requests. Opening connections was most of the work.

## Problems

1. **The shop oversells.** It reads the stock, charges, and only then takes one off. Two buyers can both see the last
   pair. Never more than 4 extra, because only 5 workers run at once.
2. **Only 5 visitors at the same time.** Every request needs one of the 5 workers. That's the 380 requests/s limit.
3. **Workers wait for the payment.** 5 workers ÷ 0.3s = at most about 16 orders per second.
4. **A slow payment slows everyone.** Buyers keep all workers busy, so lookers wait too.
5. **Every visit goes to the database,** and opens a new connection each time.
6. **Someone can pay and get no order.** If the app crashes or times out after the payment, the order is never saved.
7. **Someone can pay twice.** After a timeout the buyer sees an error and tries again.

With real Stripe (the buyer pays on Stripe's page and Stripe sends a webhook) problems 3, 4, 6 and 7 get a lot smaller.

## Fixes

| Fix | What                                                    | Problems |
|-----|---------------------------------------------------------|----------|
| 1   | Take the stock in one atomic step                       | 1        |
| 2   | Save a "pending" order before paying, plus a unique key | 6, 7     |
| 3   | Keep database connections open, cache the product      | 5        |
| 4   | More workers or Laravel Octane                          | 2        |
| 5   | Payment outside the request, with a queue               | 3, 4     |

Correctness first: a faster shop oversells more.

## What I learned

- **One limit decides everything:** 5 workers at about 13ms per request = about 380 requests/s.
- **Most of those 13ms was opening database connections.** I thought it was Laravel starting up. Measuring showed
  otherwise.
- **Above the limit the shop doesn't crash, it gets too slow.** At 10,000 visitors only 1.83% failed, but almost 6,000
  never got an answer. So look at p95/p99, not only at errors.

## How to read the numbers

- **Median:** half the requests were faster.
- **p99:** 99% were faster. What the unluckiest visitors get, so the number to improve.
- **Failed:** real errors only. "Sold out" (409) is a normal answer.
