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
  2 seconds, buying up to 4 seconds. At 5,000 visitors it takes 10–25 seconds. At 10,000, about 6,000 visitors were
  still waiting in line when the test ended.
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

| Visitors at peak | Oversold | Median | p95    | p99    | Max   | Requests/s | Failed | Cut off at the end |
|------------------|----------|--------|--------|--------|-------|------------|--------|--------------------|
| 500              | 4        | 522ms  | 1.01s  | 3.07s  | 4.39s | 357        | 0%     | 0                  |
| 1,000            | 3        | 1.49s  | 1.92s  | 4.32s  | 4.70s | 387        | 0%     | 0                  |
| 2,500            | 3        | 4.81s  | 5.76s  | 6.17s  | 6.33s | 382        | 0%     | 0                  |
| 5,000            | 4        | 8.93s  | 17.72s | 23.87s | 56s   | 287        | 0.06%  | 523                |
| 10,000           | 3        | 9.71s  | 56.94s | 59.99s | 60s   | 286        | 1.83%  | 5,969              |

"Cut off at the end" are visitors still waiting for an answer when the test ended. k6 stops them, and doesn't count
their requests as failed.

What the 10,000 test got back, counted from the proxy's log:

| Answer | Count  | Meaning                                                    |
|--------|--------|------------------------------------------------------------|
| 200    | 11,919 | Looked at the product                                      |
| 409    | 9,588  | Sold out                                                   |
| 201    | 103    | Ordered                                                    |
| 504    | 113    | Nginx waited 60 seconds for PHP and gave up                |
| 502    | 8      | Nginx couldn't get through to PHP                          |
| 499    | 6,006  | k6 hung up before the answer came                          |

The 1.83% failed (403 requests) is the 113 timeouts, the 8 that couldn't get through, and about 280 where k6's own
60-second limit ran out before nginx's did. The 499s are mostly the visitors cut off at the end.

### slow-payment.js — 10 buyers and 20 lookers, payments take 2 seconds

|         | Median | p99   |
|---------|--------|-------|
| Buying  | 4.07s  | 4.74s |
| Looking | 3.08s  | 3.51s |

Looking normally takes 9ms (see browse.js at 200 visitors). Here it takes 3 seconds, because the 10 buyers hold all
5 workers while waiting for the payment. 79 orders in 30 seconds is 2.6 per second, close to the limit of
5 workers ÷ 2 seconds = 2.5.

## Findings

What the numbers above mean, and what to take from them.

**1. The shop has one fixed limit: about 380 requests per second.** Every test that went past 1,000 visitors stopped
at roughly the same number (browse.js 366, spike.js 382–387), whatever the mix of looking and buying. A fixed ceiling
like that means one thing is the bottleneck. The most likely one is the 5 PHP workers: 5 workers ÷ 380 requests per
second means each request keeps a worker busy for about 13ms, also requests that don't touch the payment. Those 13ms
are probably Laravel starting up for every request plus the database queries. *Not proven yet:* CPU and memory per
container weren't measured, so the database or the CPU could also play a part.

**2. Above the limit, the waiting time can be predicted.** Once the shop is full, every extra visitor joins the line,
and the line moves at 380 requests per second. In spike.js each visitor makes 2 requests and then waits 1 second, so
with 2,500 visitors each request should wait about (2,500 ÷ 190 visits per second − 1s) ÷ 2 ≈ 6 seconds. The test
measured 4.8–6.2 seconds. With 5,000 it predicts about 12.5 seconds and measured 9–24. The numbers are a bit lower
because the test also has a ramp up and down with fewer visitors. This is Little's law from queueing theory: the
slowness isn't random, it follows from the limit in finding 1.

**3. The shop doesn't crash, it gets too slow to use.** Even at 10,000 visitors only 1.83% of requests counted as
failed, but that's misleading. k6 waits up to 60 seconds for an answer, and a real visitor leaves after a few. At
10,000, about 6,000 visitors were still waiting when the test ended and never got an answer. So for this shop the
error rate is the wrong thing to watch; waiting time (p95, p99) shows the problem. That's also why the "stop above
5% errors" rule in the tests never kicked in.

**4. Past the limit, it even gets a little worse.** At 5,000 and 10,000 visitors the shop handled about 287 requests
per second instead of 380. *Not explained yet:* it could be the shop struggling with the long line, or k6 using CPU
on the same PC. Measuring CPU per container would tell.

**5. Faster could mean more overselling.** The overselling stayed at 0–4 pairs only because 5 workers run at the same
time, so at most 5 buyers can read the stock together. Giving the shop 50 workers to make it faster lets up to 49
extra pairs be sold. Speed and correctness are linked: the overselling has to be fixed before, or together with,
adding workers.

**6. One slow outside service slows down the whole shop.** With 2-second payments, looking at the page went from 9ms
to 3 seconds, although looking doesn't use the payment at all. The buyers held all 5 workers while waiting. The real
flaw is that the payment happens while the buyer waits, inside the request.

**7. Below the limit, the shop is fine.** At 200 visitors looking took 9ms (median) and buying took as long as the
payment, 315ms. The problems only appear under load, which is why load testing matters.

### What this means for the next version

The two worst problems aren't about speed: selling more than there is (problem 1) and money going wrong around the
payment (problem 6). Both get worse under load, and making the shop faster first would make the overselling worse
(finding 5). So the order is: first make it correct, then make it fast.

**Before starting:** measure CPU and memory per container during a test (`docker stats`). That shows whether the
limit really is the workers (finding 1), so later versions can be compared properly.

**Version 2: Redis, correct first.**
- **Reserve the stock in Redis with `DECR`.** Taking one off and reading the result is a single step, so two buyers
  can never get the last pair. The pair is reserved before the payment, and given back with `INCR` if the payment
  doesn't go through. This fixes the overselling without a lock, so nobody waits for each other.
- **A pending order first.** Save the order as "pending" before paying, and only mark it "paid" once the payment is
  confirmed. Then there's never a payment without an order.
- **Cache the product in Redis, and measure what it gains.** Probably less than you'd hope: a cached answer is fast,
  but the request still waits for one of the 5 workers first. That's still a useful finding, because it shows where
  the time really goes.

**Version 3: more workers or Laravel Octane** (the high-concurrency experiment). Attacks the 380 limit (finding 1)
directly. Octane keeps Laravel in memory instead of starting it for every request. Safe to do now, because the
overselling is fixed.

**Version 4: payments outside the request, like real Stripe** (the Kafka/queue experiment). The buyer pays at the
provider, and the confirmation comes back later, like a Stripe webhook. A queue takes in those confirmations and a
worker marks the orders paid. Fixes findings 3 and 6: no worker waits for a payment anymore, so a slow payment
provider no longer holds up the shop. See "With real Stripe" under problem 6.

## Why this wouldn't work as a real shop with lots of visitors

**1. It sells more than it has.** Two buyers can read the same stock at the same moment and both get the last pair.
Under load this happens in almost every run (checkout.js: 0–4 extra, spike.js: 3–4 extra).

**2. Only 5 people can be served at the same time.** PHP-FPM runs 5 workers, and each request takes one. A 6th
visitor waits in line until a worker is free, also someone who only wants to see the page. This is most likely why the
shop stops at about 380 requests per second (see finding 1).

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

**6. Money can go wrong around the payment.** The shop charges the payment provider itself, inside the order
request, and only saves the order after that. Two things can go wrong:

- **Paid, but no order.** If the payment takes longer than 10 seconds, the shop gives up (`Http::timeout(10)`) and
  treats it as failed. But "no answer" doesn't mean "not paid": a real provider usually finishes the charge anyway.
  The same happens if the app crashes or restarts between the payment and saving the order. The buyer has paid and
  the shop has no order. In effect, the shop takes the money and gives nothing.
- **Ordered, but the buyer thinks it failed.** When nginx gives up after 60 seconds (504), PHP keeps running, still
  charges and saves the order. The buyer sees an error, and if they try again they pay twice.

Neither happened in these tests: payments never took longer than 10 seconds, and in the 10,000 test the stock was
gone before the waits got long (103 orders and exactly 103 "ordered" answers). With slower payments or much more
stock, they would. They come from how the baseline does payments, so they're explained here instead of tested.

### With real Stripe

A real shop doesn't charge the card from its own server inside the order request, like the baseline does. With
Stripe it works like this:

1. The shop asks Stripe to start a payment (a "PaymentIntent" or "Checkout Session"). That's quick, nothing is
   charged yet.
2. The buyer pays on Stripe's own page or form, outside the shop.
3. Stripe shows the buyer whether it worked, and separately sends the shop a confirmation (a "webhook").
4. Only then does the shop mark the order as paid.

That takes care of most of the above. The buyer sees Stripe's own confirmation, so a slow shop can't make a payment
look failed. If the shop is down or overloaded, Stripe keeps sending the webhook for up to 3 days, so the
confirmation isn't lost. And no worker waits for the payment.

**What can still go wrong inside the app:**

- **The stock is gone by the time the payment is confirmed.** Paying takes the buyer a minute or more, and in that
  time others can buy the last pairs. Then the shop has to refund. That's why real shops reserve a pair before the
  payment (for example for 10 minutes) and release it if no payment comes in. This is the overselling problem again,
  now with money attached.
- **The same webhook arrives twice.** Stripe can send a webhook more than once. The shop has to recognise it (by the
  payment's ID) and not count the order twice.
- **The webhooks pile up.** On Black Friday thousands of confirmations come in at once. If handling them is slow,
  orders stay "pending" for a long time. That's where the queue in version 4 comes in.
- **A pending order is never confirmed.** The buyer closes the page halfway through. The shop has to clean up old
  pending orders and give their reserved pairs back.

The fake payment provider in this project is a stand-in for "a slow outside call during the request". It shows the
performance problem well (problems 3 and 4), but it's simpler than how Stripe really works.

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
