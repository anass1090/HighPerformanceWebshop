# Results — baseline (version 1)

Measured on 1 December 2026. How to run the tests is in [README.md](README.md).

**Setup:** PC with 32 CPU cores and 30 GB memory. k6 runs on the same PC as the shop and goes through OmniInfra's
proxy (`https://shop.anass.test`), like a real visitor would. PHP-FPM has 5 workers (the default), payments take
300ms.

## Summary

- **It oversells in almost every run:** 0–4 extra pairs with 5 workers.
- **The shop handles at most about 380 requests per second.** Above that, visitors wait in line, and the wait grows
  with every extra visitor.
- **From about 1,000 visitors at the same time it's too slow for a real shop:** looking at the page takes up to
  2 seconds, buying up to 4 seconds. At 5,000 visitors it takes 10–25 seconds, and at 10,000 the slowest requests
  hit the 60-second limit.
- **A slow payment provider slows down everyone,** also people who only look at the page.

## The tests

### checkout.js — 50 buyers, 200 attempts for 100 pairs (5 runs)

| Run | Orders | Oversold | Median | p99   | Requests/s |
|-----|--------|----------|--------|-------|------------|
| 1   | 104    | 4        | 1.83s  | 3.50s | 28         |
| 2   | 102    | 2        | 1.66s  | 3.48s | 29         |
| 3   | 101    | 1        | 1.90s  | 3.80s | 28         |
| 4   | 103    | 3        | 1.93s  | 3.52s | 28         |
| 5   | 100    | 0        | 1.64s  | 3.46s | 29         |

Oversold 0–4 pairs in 5 runs. No failed requests. About 100 orders went through in about 7 seconds, around
15 orders per second, close to the limit of 16 explained under problem 3.

### browse.js — visitors look, 5% buy (30 seconds)

| Visitors at once | Looking: median | Looking: p99 | Buying: median | Buying: p99 | Requests/s | Failed |
|------------------|-----------------|--------------|----------------|-------------|------------|--------|
| 200              | 9ms             | 398ms        | 315ms          | 322ms       | 65         | 0%     |
| 1,000            | 161ms           | 1.84s        | 389ms          | 731ms       | 291        | 0%     |
| 5,000            | 7.98s           | 14.36s       | 9.21s          | 15.37s      | 366        | 0%     |

At 200 visitors the shop is fine: buying takes as long as the payment (300ms). At 5,000 the shop is at its limit
(about 370 requests/s), and someone who only wants to see the page waits 8 seconds.

### spike.js — 0 to many visitors in 10 seconds, all trying to buy (100 pairs)

| Visitors at peak | Oversold | Median | p95    | p99    | Max   | Requests/s | Failed |
|------------------|----------|--------|--------|--------|-------|------------|--------|
| 500              | 4        | 522ms  | 1.01s  | 3.07s  | 4.39s | 357        | 0%     |
| 1,000            | 3        | 1.49s  | 1.92s  | 4.32s  | 4.70s | 387        | 0%     |
| 2,500            | 3        | 4.81s  | 5.76s  | 6.17s  | 6.33s | 382        | 0%     |
| 5,000            | 4        | 8.93s  | 17.72s | 23.87s | 56s   | 287        | 0.06%  |
| 10,000           | 3        | 9.71s  | 56.94s | 59.99s | 60s   | 286        | 1.83%  |

Requests per second stop rising at about 380. After that, more visitors only mean a longer line. Few requests
"fail" because k6 waits up to 60 seconds; a real visitor would have left long before that. So for this shop,
**waiting time is the thing that breaks, not errors.**

At 10,000 visitors part of the errors come from the proxy, not the shop: `omnifexit-proxy` ran out of connections
("worker_connections are not enough", 1,184 times) and gave up on 113 requests after 60 seconds. Because the proxy is
shared, your other OmniInfra sites were also affected during that test.

### slow-payment.js — 10 buyers and 20 lookers, payments take 2 seconds

|         | Median | p99   |
|---------|--------|-------|
| Buying  | 4.07s  | 4.74s |
| Looking | 3.08s  | 3.51s |

Looking normally takes 9ms (see browse.js at 200 visitors). Here it takes 3 seconds, because the 10 buyers hold all
5 workers while waiting for the payment. 79 orders in 30 seconds is 2.6 per second, close to the limit of
5 workers ÷ 2 seconds = 2.5.

## Why this wouldn't work as a real shop with lots of visitors

**1. It sells more than it has.** Two buyers can read the same stock at the same moment and both get the last pair.
Under load this happens in almost every run (checkout.js: 0–4 extra, spike.js: 3–4 extra).

**2. Only 5 people can be served at the same time.** PHP-FPM runs 5 workers, and each request takes one. A 6th
visitor waits in line until a worker is free, also someone who only wants to see the page. This is why the shop stops
at about 380 requests per second.

**3. Every order keeps a worker busy for the whole payment.** PHP handles one request per worker from start to
finish. When it calls the payment provider it stops and waits for the answer, and the worker can't do anything else
meanwhile. With 5 workers and 300ms per payment that's at most about 16 orders per second (5 ÷ 0.3s), however fast
the server is.

**4. A slow payment provider makes the whole shop slow.** With 2-second payments, people who only look at the page
waited 3 seconds instead of 9ms (slow-payment.js). The payment call gives up after 10 seconds, so a provider that
doesn't answer at all would make it worse.

**5. Every visitor hits the database.** `GET /api/product` runs 2 database queries each time (the product, and
counting its orders), with no cache. Every visitor who opens the page goes through PHP and the database, even though
the answer is almost always the same.

**6. A buyer can be charged without getting an order.** The payment happens first, then the stock and the order are
saved. If the app crashes in between, the money is taken but there's no order. The button is disabled while ordering,
so double-clicking can't order twice, but ordering from two tabs, or again after the page timed out while the payment
did go through, charges twice. This isn't measured by the tests. It's left in the baseline on purpose, to fix
together with the queue version (save a pending order, let a worker handle the payment).

## Limits of these measurements

- **k6 runs on the same PC as the shop,** so at high numbers they compete for CPU and memory. Running k6 from another
  machine would be more accurate for the 5,000 and 10,000 tests.
- **Each test ran once,** except checkout.js. The times move a bit from run to run; the overselling moves a lot.
- **Only 5 PHP workers.** More workers would raise the 380 requests/s limit, and probably the overselling too.

## Reading the results

The most important line is `http_req_duration`, how long each request took:

```
http_req_duration: avg=1.68s med=1.66s p(90)=3.17s p(95)=3.19s p(99)=3.48s max=3.48s
```

Put all requests in order from fastest to slowest:

- **avg**: the average. It hides slow requests, so don't rely on it alone.
- **med**: the one in the middle. Half the requests were faster than this.
- **p(90)**: 90% of requests were faster than this.
- **p(95)**: 95% of requests were faster than this.
- **p(99)**: 99% of requests were faster than this, only the slowest 1% took longer. This shows what the unluckiest
  users go through, which is why it's the number to improve.
- **max**: the slowest request.

Why not just the average? If 99 requests take 10ms and 1 takes 10 seconds, the average is about 110ms and looks fine,
but 1 in every 100 users waited 10 seconds.

`browse.js` and `slow-payment.js` show looking and buying on separate lines. If k6 says a threshold was crossed, that
kind of request took over 1 second for the slowest 1%. That's a result, not a broken test.

### Failed requests

`http_req_failed` counts real errors only, like a crash (500) or a timeout. k6 normally counts every answer outside
200–399 as failed, so "Sold out" (409) would count too, and half the test would look broken. The
`http.expectedStatuses(200, 201, 409)` line in each test tells k6 those answers are normal.

### Overselling changes every run

One run might oversell 1 pair, the next 3. That's chance: it depends on how many PHP workers happen to read the stock
while the last pairs are being paid for. PHP-FPM runs 5 workers, so it can oversell at most 4.

So one run doesn't prove much. Run the test a few times and write down the range, like the 5 checkout.js runs above.
