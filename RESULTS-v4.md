# Results — version 4

**Setup:** my laptop (Windows with WSL2, 18 threads). Octane with 5 web workers, Horizon with 1 to 20 queue workers.
Compared with v3 on 5 workers.

## In short

- **Slow payments don't slow down the shop anymore.** With 2-second payments, looking takes 5ms instead of 3 seconds.
- **Buying answers in about 13ms** instead of waiting for the payment. The payment happens in the queue.
- **Horizon adds queue workers when it's busy** (1 → 20) and removes them when it's quiet.
- **Still no overselling.**

## What changed

The order request only reserves the pair, puts the payment in a queue and answers right away (202). The page asks
`GET /api/orders/{id}` until the order is paid or failed. The payment runs as a chain of jobs:

| Step | Where                    | What                                  | Undo if it fails                    |
|------|--------------------------|---------------------------------------|-------------------------------------|
| 1    | Order request            | Reserve a pair, save a pending order  | –                                   |
| 2    | Queue: `ChargePayment`   | Charge the payment                    | Declined → `ReleaseOrder`: failed, pair back |
| 3    | Queue: `ConfirmOrder`    | Mark the order paid                   | –                                   |

- A timed-out payment is tried again. The fake payment remembers an `Idempotency-Key` per order, like Stripe, so it
  never charges twice.
- New containers: `webshop-redis` (the queue) and `webshop-horizon` (the queue workers).
- Dashboard: https://shop.anass.test/horizon.

## Test results

### slow-payment.js: payments take 2 seconds, 10 buyers and 20 lookers

|                                | v3 (Octane, 5) | v4      |
|--------------------------------|----------------|---------|
| Looking: median                | 3.03s          | **5ms** |
| Looking: p99                   | 3.37s          | **18ms** |
| Buying: answer                 | 4.03s          | **13ms** |
| Buying: until paid (median)    | 4.03s          | **2.07s** |
| Orders in 30 seconds           | 80             | **130** |

In v3 all 5 web workers sat waiting for payments, so lookers waited too. In v4 they never wait for a payment.

### checkout.js: 50 buyers, 200 attempts for 100 pairs

| Version                                   | Answer (median) | Until paid (median) | Oversold |
|-------------------------------------------|-----------------|---------------------|----------|
| v3 (Octane, 5)                            | 1.56s           | 1.56s               | 0        |
| v4, Horizon 1–20 workers                  | **8ms**         | 1.88s               | 0        |
| v4, Horizon always 20 workers             | **5ms**         | **0.84s**           | 0        |

50 buyers click at the same moment. Horizon starts with 1 worker and adds 5 at a time:

```
time (s):  0   0.5  1   1.5  2   2.5  3   3.5  4   4.5  5   5.5  6   6.5  7   7.5  8
workers:   1   1    6   6    11  11   16  20   20  20   20  15   15  10   5   5    1
```

While it's adding workers, the first orders wait. With 20 workers always on, orders are paid twice as fast as in v3.
Scaling saves resources when it's quiet, but costs time when a burst comes in.

### spike.js: 0 to many visitors in 10 seconds, all trying to buy

| Visitors | Version        | Median | p99   | Requests/s | Oversold |
|----------|----------------|--------|-------|------------|----------|
| 500      | v3 (Octane, 5) | 3ms    | 1.43s | 692        | 0        |
| 500      | v4             | 3ms    | 9ms   | 745        | 0        |
| 2,500    | v3 (Octane, 5) | 509ms  | 2.73s | 1,876      | 0        |
| 2,500    | v4             | 571ms  | 1.02s | 1,910      | 0        |
| 5,000    | v3 (Octane, 5) | 1.48s  | 4.88s | 1,948      | 0        |
| 5,000    | v4             | 1.85s  | 4.64s | 1,697      | 0        |

The pairs sell out in the first seconds, so after that it's the same work as v3. p99 is lower because buyers no
longer hold a web worker for 300ms.

### 20% of payments declined (checkout.js, FAIL_RATE=0.2)

| Run | Paid | Declined | Stock left | Oversold |
|-----|------|----------|------------|----------|
| 1   | 100  | 40       | 0          | **0**    |
| 2   | 100  | 23       | 0          | **0**    |
| 3   | 99   | 23       | 1          | **0**    |

Every declined pair went back in stock. In run 3 the last one came back after all buyers had finished.

## Something I ran into

At first orders took 2 seconds to get paid, even with 20 workers: an idle queue worker sleeps 3 seconds before looking
again. `block_for` in `config/queue.php` makes it wait on Redis instead and pick up a job right away.

## Problems solved

| Problem                          | Version 4                                                       |
|----------------------------------|-----------------------------------------------------------------|
| 3. Workers wait for the payment  | **Solved:** web workers never wait, queue workers do            |
| 4. A slow payment slows everyone | **Solved:** looking stays at 5ms with 2-second payments         |
| 6. Paying without an order       | **Better:** timeouts are retried safely with an idempotency key |

## How to run

```bash
docker compose up -d                                        # app, Horizon, Redis, database, payment
HORIZON_MIN_WORKERS=20 docker compose up -d horizon         # always 20 queue workers
HORIZON_MAX_WORKERS=50 docker compose up -d horizon         # scale up to 50
```

## Extra runs (14-12-2026)

For the quality model ([QUALITY.md](QUALITY.md)): p99 with 18 web workers, failed requests at 5,000 visitors, and
CPU per container. Same laptop, same code (ff13d56), same spike.js. The project18 containers were running but idle
(under 2% CPU each).

### spike.js: 0 to many visitors in 10 seconds, all trying to buy

| Visitors | Web workers | Run | Median | p99   | Requests/s | Failed               | Oversold |
|----------|-------------|-----|--------|-------|------------|----------------------|----------|
| 2,500    | 18          | 1   | 191ms  | 516ms | 2,727      | 0%                   | 0        |
| 2,500    | 18          | 2   | 234ms  | 398ms | 2,681      | 0%                   | 0        |
| 2,500    | 5           | 1   | 669ms  | 940ms | 1,817      | 0%                   | 0        |
| 5,000    | 5           | 1   | 1.58s  | 1.79s | 2,144      | 0%                   | 0        |
| 5,000    | 5           | 2   | 1.84s  | 2.47s | 1,876      | 0.003% (2 of 76,840) | 0        |

Every visitor got an answer in every run, all 100 pairs were paid, and the queue was empty right after the test.

With 18 web workers p99 stays under 1 second (516ms and 398ms), like v3 on 18 workers (494ms). With 5 workers it's
right at the edge: 1.02s in the first v4 run above, 940ms now.

The 2 failed requests were both `GET /api/product` with "connection refused", in the same second, 3 seconds into
the spike while visitors were still arriving. They never reached the proxy (nothing in its logs). k6 reaches
shop.anass.test through Docker Desktop's host gateway (192.168.65.254), and that refused 2 new connections while
thousands opened at once. So it's the test setup, not the shop.

### CPU per container: spike.js at 2,500, 5 web workers

`docker stats` about every 2 seconds during the run. 100% = 1 thread, the laptop has 18 (1,800%).

| Container        | Average | Max  |
|------------------|---------|------|
| webshop-app      | 373%    | 470% |
| webshop-postgres | 66%     | 89%  |
| webshop-k6       | 70%     | 85%  |
| omnifexit-proxy  | 52%     | 88%  |
| webshop-horizon  | 8%      | 76%  |
| webshop-redis    | 1%      | 6%   |
| webshop-payment  | 0%      | 3%   |

Everything together: about 650–740% during the peak, roughly 40% of the laptop.

- **The 5 web workers are still the limit.** The app uses up to 470% (almost 5 full threads) while about 60% of the
  laptop is idle. That's why 18 workers give about 50% more requests per second.
- **The database is no longer a bottleneck:** 66% on average, against 195% in v1. v1 ran on my PC, so only the
  direction counts, not the exact number.
- v3 wasn't measured: that would mean switching the code back to v3.
