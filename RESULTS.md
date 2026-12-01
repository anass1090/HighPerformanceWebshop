# Results — version 1

How to run the tests is in [README.md](README.md).

**Setup:** my PC (32 threads, 32 GB memory). k6 runs on the same PC and goes through my proxy
(`https://shop.anass.test`), just like a real visitor. PHP-FPM has the default workers (5) and a payment takes
300ms.

## In short

- The shop sells more than it has in almost every test.
- It can handle about 380 requests per second, no more. Above that, visitors wait in line.
- From about 1,000 visitors at the same time it gets even slower, barely usable.
- A slow payment makes the whole shop slow, even for people who only look.

**How I fix it:**

- Keep the stock in Redis, so two buyers can never get the same last pair.
- Save the order before the payment, so nobody pays without getting an order.
- Keep database connections open, so the shop handles 3.6 times more visitors (already tested).
- More workers or Octane(laravel php package), so more visitors can be helped at the same time.
- Let the buyer pay on Stripe's page (or fake it) and handle the confirmation in a queue, so no worker waits for a payment.

## Test results

### checkout.js: 50 buyers, 200 attempts for 100 pairs (ran 5 times)

| Run | Orders | Oversold | Median | p99   | Requests/s |
|-----|--------|----------|--------|-------|------------|
| 1   | 104    | 4        | 1.83s  | 3.50s | 28         |
| 2   | 102    | 2        | 1.66s  | 3.48s | 29         |
| 3   | 101    | 1        | 1.90s  | 3.80s | 28         |
| 4   | 103    | 3        | 1.93s  | 3.52s | 28         |
| 5   | 100    | 0        | 1.64s  | 3.46s | 29         |

Oversold 0–4 pairs. About 100 orders in about 7 seconds, so around 15 orders per second.

### browse.js: visitors look, 5% buy (30 seconds)

| Visitors at once | Looking: median | Looking: p99 | Buying: median | Buying: p99 | Requests/s | Failed |
|------------------|-----------------|--------------|----------------|-------------|------------|--------|
| 200              | 9ms             | 398ms        | 315ms          | 322ms       | 65         | 0%     |
| 1,000            | 161ms           | 1.84s        | 389ms          | 731ms       | 291        | 0%     |
| 5,000            | 7.98s           | 14.36s       | 9.21s          | 15.37s      | 366        | 0%     |

At 200 visitors everything is fine. At 5,000, just looking at the page takes 8 seconds.

### spike.js: 0 to 500–10,000 visitors in 10 seconds, all trying to buy (100 pairs)

| Visitors at peak | Oversold | Median | p95    | p99    | Max   | Requests/s | Failed | Cut off at the end |
|------------------|----------|--------|--------|--------|-------|------------|--------|--------------------|
| 500              | 4        | 522ms  | 1.01s  | 3.07s  | 4.39s | 357        | 0%     | 0                  |
| 1,000            | 3        | 1.49s  | 1.92s  | 4.32s  | 4.70s | 387        | 0%     | 0                  |
| 2,500            | 3        | 4.81s  | 5.76s  | 6.17s  | 6.33s | 382        | 0%     | 0                  |
| 5,000            | 4        | 8.93s  | 17.72s | 23.87s | 56s   | 287        | 0.06%  | 523                |
| 10,000           | 3        | 9.71s  | 56.94s | 59.99s | 60s   | 286        | 1.83%  | 5,969              |

"Cut off at the end" means visitors who were still waiting when the test ended. They never got an answer, but k6
doesn't count them as failed.

What the 10,000 test got back (from the proxy's log):

| Answer | Count  | Meaning                                       |
|--------|--------|-----------------------------------------------|
| 200    | 11,919 | Looked at the product                         |
| 409    | 9,588  | Sold out                                      |
| 201    | 103    | Ordered                                       |
| 504    | 113    | Nginx waited 60 seconds for PHP and gave up   |
| 502    | 8      | Nginx couldn't reach PHP                      |
| 499    | 6,006  | k6 hung up before the answer came             |

The 1.83% failed are the 113 timeouts, the 8 that couldn't reach PHP, and about 280 where k6 itself gave up after
60 seconds.

### slow-payment.js: 10 buyers and 20 lookers, payments take 2 seconds

|         | Median | p99   |
|---------|--------|-------|
| Buying  | 4.07s  | 4.74s |
| Looking | 3.08s  | 3.51s |

79 orders in 30 seconds, so 2.6 orders per second.

## CPU and memory

I ran 3 tests again and recorded every second how much CPU and memory each container used. 100% CPU means 1 full
CPU thread; my PC has 32.

| Test                 | Requests/s | Shop app (PHP) | Database | k6     | Proxy | Payment | Whole PC busy |
|----------------------|------------|----------------|----------|--------|-------|---------|---------------|
| spike.js at 2,500    | 400        | 368%           | 195%     | 11%    | 8%    | 0%      | 20%           |
| browse.js at 5,000   | 333        | 177% (max 488%) | 67% (max 179%) | 7% | 4% | 2%   | 10% (max 68%) |
| spike.js at 10,000   | 277        | 339%           | 164%     | 10%    | 8%    | 0%      | 20%           |

These are the middle values while the test was busy. Memory stayed small: the shop app under 100 MB, the database
under 45 MB. Only k6 used a lot (up to 2.2 GB at 10,000 visitors).

**What this shows:**

- **The 5 workers are the limit.** The shop app uses about 3.7 CPU threads, close to the 5 it can use at most with
  5 workers. Meanwhile 80% of my PC does nothing. So the PC isn't too slow, the shop just can't use it.
- **The database is a bigger part than I thought:** about 2 CPU threads. My guess was that PHP opens a new database
  connection for every request, which is expensive for Postgres. The next test proves it.
- **k6 and the proxy are not the problem.** k6 used about 10% of one thread, so running it on the same PC didn't
  hold the shop back.

## Database connections test

The CPU test made me think the database connections were a big cost, so I tested it. Normally PHP opens a new
connection to the database for every request and closes it at the end. With "persistent connections" every worker
keeps its connection open and reuses it. I ran spike.js at 2,500 visitors twice each way.

|                            | Normal (new connection each time) | Persistent connections |
|----------------------------|-----------------------------------|------------------------|
| Connections opened         | 17,193 for 17,192 requests        | 3–6 in total           |
| Requests per second        | 374–393                           | **1,396–1,408**        |
| Median wait                | 4.53–4.94s                        | **0.83–0.85s**         |
| p99                        | 6.39–6.78s                        | 3.76–4.73s             |
| Database CPU               | about 190%                        | **about 26%**          |
| Shop app CPU               | about 370%                        | about 480%             |
| Oversold                   | 3–4                               | 3–4                    |

**What this shows:**

- **Opening connections was most of the work.** One setting made the shop handle 3.6 times more requests. Per
  request a worker now needs about 3.6ms instead of 13ms, so about 9ms of every request was only opening a
  database connection.
- **The workers were waiting after all.** Before, they used about 3.7 of their 5 threads, because part of the time
  they waited for the database to set up a connection. Now they use all 5 (480%), so the 5 workers are the limit
  again, but a much higher one.
- **The overselling stays the same.** Still 5 workers reading the stock at once, so still 3–4 extra. Faster doesn't
  fix it.

The setting is off in the baseline, so all other results stay comparable. To switch it on:
`DB_PERSISTENT=true docker compose up -d app`.

## Problems

Problems 3, 4, 6 and 7 partly come from my fake payment: my shop charges the payment itself, inside the order
request. A real shop with Stripe lets the buyer pay on Stripe's page and gets a confirmation back later (see
"How real Stripe works"). That already solves a big part of those problems, so each of them says what's left with
real Stripe.

**1. The shop sells more than it has.**
Two buyers can read the stock at the same moment. With 1 pair left they both see "1", both pay and both get an order.
*In the results:* oversold 0–4 pairs in checkout.js and 3–4 in every spike.js run. It's never more than 4, because
only 5 workers run at once.

**2. Only 5 visitors can be helped at the same time.**
PHP-FPM has 5 workers and every request needs one. Visitor number 6 waits until a worker is free, even if they only
want to look. That gives the shop a hard limit.
*In the results:* every big test stops at about 380 requests per second (browse.js 366, spike.js 382–387). Above that
the waiting just grows: 8 seconds to look at 5,000 visitors, and at 10,000 almost 6,000 visitors never got an answer.

**3. A worker does nothing while it waits for the payment.**
PHP does one request per worker, from start to end. When it calls the payment provider it just waits, and the worker
can't help anyone else. With 5 workers and 300ms per payment, the shop can do about 16 orders per second at most
(5 ÷ 0.3s).
*In the results:* checkout.js did about 15 orders per second. With 2-second payments it did 2.6 per second, where
the limit is 5 ÷ 2 = 2.5.
*With real Stripe:* much smaller. The worker only waits for the quick "start a payment" call; the paying itself happens
on Stripe's page.

**4. A slow payment provider makes the whole shop slow.**
If payments are slow, the buyers keep all 5 workers busy, and people who only look have to wait for them.
*In the results:* with 2-second payments, looking took 3 seconds instead of 9ms (slow-payment.js vs browse.js at 200).
*With real Stripe:* smaller, but not gone. If Stripe itself is slow to start payments, workers still wait for that.

**5. Every visit goes to the database.**
Looking at the product runs 2 database queries every time, with no cache, even though the answer is almost always
the same.
On top of that, PHP opens a brand new connection to the database for every request, and that's the expensive part.
*In the results:* 17,193 connections for 17,192 requests. Keeping them open made the shop handle 3.6 times more
requests (see "Database connections test").

**6. Someone can pay and get no order.**
The shop charges first and saves the order after. If the payment takes longer than 10 seconds, the shop gives up and
calls it "failed", but the provider usually still charges. The same happens if the app crashes, or if the database
goes down, right after the payment. The buyer paid, the shop has no order, and the app has no record of the payment
at all.
*In the results:* didn't happen, because payments never took longer than 10 seconds and nothing crashed. It follows
from the code.
*With real Stripe:* mostly solved. Stripe keeps sending the confirmation until my app has saved it, for up to 3 days.
What's left is saving a "pending" order before the buyer pays, so the confirmation has an order to belong to (fix 2).

**7. Someone can order and think it failed, and then pay twice.**
When nginx gives up after 60 seconds, PHP keeps going and still charges and saves the order. The buyer sees an error,
tries again and pays a second time.
*In the results:* didn't happen. In the 10,000 test the stock was gone before the waits got long (103 orders and
exactly 103 "ordered" answers). With much more stock it would.
*With real Stripe:* solved. The buyer sees Stripe's own confirmation, so a slow shop can't make a payment look failed.

## Fixes

I fix correctness first and speed after, because a faster shop oversells more: 50 workers means up to 49 extra pairs.

**Fix 1: reserve the stock in Redis** (version 2). Fixes **problem 1**.
Redis has `DECR`: take one off and get the new number back, in one step. Two buyers can never get the same number, so
never the same last pair. If you get 0 or more you have a pair, below 0 means sold out. If the payment doesn't go
through, `INCR` gives the pair back. No lock is needed, so nobody waits for anyone.

**Fix 2: save a "pending" order before the payment** (version 2). Fixes **problems 6 and 7**.
The order is saved as "pending" first and only becomes "paid" once the payment is confirmed. Then a payment without an
order can't exist anymore. The page also sends a unique key with every purchase. If the same key comes in again, the
shop returns the existing order instead of charging again. With real Stripe the "pending order first" part is still
needed; the unique key Stripe already handles for me.

**Fix 3: less database work** (version 2). Fixes **problem 5**.
- **Keep database connections open** (persistent connections). Already tested: 3.6 times more requests per second,
  from one setting. With Octane (fix 4) this happens by itself. With many workers or servers you'd use a connection
  pooler like PgBouncer, because Postgres can't handle thousands of open connections.
- **Cache the product in Redis,** so looking doesn't need the database at all. Now that connections are cheap, I
  expect this to gain less, but measuring it shows where the rest of the time goes.

**Fix 4: more workers, or Laravel Octane** (version 3). Fixes **problem 2**.
More workers means more visitors at the same time. Octane keeps Laravel in memory instead of starting it for every
request, so each request is quicker. Both should raise the 380 limit, and there's room for it: 80% of my PC did
nothing during the tests. Only safe after fix 1, otherwise it oversells more.

**Fix 5: pay outside the request, like real Stripe, with a queue** (version 4). Fixes **problems 3 and 4**, and
makes **6 and 7** fully safe.
The buyer pays at the payment provider, not through my worker. The provider sends a confirmation back later (a
webhook), which goes into a queue, and a separate worker marks the order paid. No worker waits for a payment anymore,
so slow payments can't hold up the shop.

## How real Stripe works

A real shop doesn't charge the card from its own server like my first version does:

1. The shop asks Stripe to start a payment. Quick, nothing is charged yet.
2. The buyer pays on Stripe's own page, outside my app.
3. Stripe shows the buyer if it worked, and sends my app a confirmation (a webhook).
4. My app marks the order as paid.

Because the buyer sees Stripe's own confirmation, my app can't make a payment look failed. If my app is down, Stripe
keeps sending the webhook for up to 3 days.

**What can still go wrong in my app, and the fix:**

| Problem                                                                 | Fix                                                                 |
|-------------------------------------------------------------------------|---------------------------------------------------------------------|
| The stock is gone by the time the payment is confirmed (paying takes a while) | Reserve the pair before paying (fix 1), for example for 10 minutes |
| Stripe sends the same webhook twice                                      | Look up the payment's ID first and skip it if it's already done     |
| On Black Friday thousands of webhooks come in at once                    | Put them in a queue and handle them one by one (fix 5)              |
| The buyer leaves halfway and the order stays "pending"                   | Clean up old pending orders and give their pairs back               |

## What if Redis or the database is down?

**In the first version:** if the database goes down during the payment, the payment goes through but saving the order
fails. The buyer gets an error, and the only one who knows about the payment is the provider. That's problem 6.

**With real Stripe and the fixes:**

- **Database down when the webhook arrives:** my app can't save the order, so it tells Stripe "error" instead of "OK".
  Stripe tries again later, so once the database is back the order goes through. My app only says "OK" after it
  really saved the order.
- **Redis down before paying:** the shop can't reserve a pair, so it shows an error before anyone pays. Annoying, but
  nobody loses money.
- **Redis restarts and loses everything:** the stock counter is gone, so it could oversell again. Redis is only a fast
  copy: it saves its data to disk, or I rebuild the counter from the database (starting stock minus paid and pending
  orders).
- **Down for a long time:** the reservation runs out and the pair goes to someone else. When the confirmation finally
  gets through there's no pair left, so the shop refunds the buyer.

**The rule:** Stripe knows the truth about the money, the database knows the truth about the orders, and Redis is only
a fast copy. Saving "this was paid" must be something I can retry safely: doing it twice changes nothing.

## What I learned

- **One limit decides everything.** Every big test stopped at about 380 requests per second. That's 5 workers at
  about 13ms per request, while 80% of my PC did nothing.
- **Most of those 13ms was opening database connections.** Keeping them open took it down to about 3.6ms, and the
  shop went from about 385 to about 1,400 requests per second. Without measuring I would have guessed wrong: I
  thought it was mostly Laravel starting up.
- **Above the limit you can predict the wait.** The line moves at 380 per second, so more visitors means a longer
  line. With 2,500 visitors that predicts about 6 seconds per request, and I measured 4.8–6.2. This is called
  Little's law.
- **The shop doesn't crash, it gets too slow to use.** Only 1.83% of requests failed at 10,000 visitors, but almost
  6,000 never got an answer. So I look at the waiting time (p95, p99), not at the errors.
- **Past the limit it gets a bit worse:** about 280 requests per second instead of 400. It isn't k6 (it used almost no
  CPU). My best guess: when nginx gives up on a request after 60 seconds, PHP still does the work, so workers spend
  time on answers nobody receives. Not proven.
- **Below the limit the shop is fine.** 9ms to look and 315ms to buy at 200 visitors. The problems only show under
  load.

## Limits of these tests

- k6 runs on the same PC as the shop. It used very little CPU, so that didn't matter here.
- Most tests ran once. Only checkout.js ran 5 times.
- The fake payment provider is simpler than real Stripe. It's there to show "a slow outside call", not the full
  payment flow.

## How to read the numbers

`http_req_duration` is how long each request took. Put all requests in order from fast to slow:

- **avg**: the average. Hides slow requests, so don't trust it alone.
- **med**: the middle one. Half were faster.
- **p(90)**, **p(95)**: 90% or 95% were faster.
- **p(99)**: 99% were faster, only the slowest 1% took longer. This is what the unluckiest visitors get, so it's the
  number to improve.
- **max**: the slowest one.

Why not the average? If 99 requests take 10ms and 1 takes 10 seconds, the average is 110ms and looks fine, but 1 in
100 people waited 10 seconds.

`http_req_failed` only counts real errors (a crash or a timeout). "Sold out" (409) is a normal answer, so the tests
tell k6 not to count it with `http.expectedStatuses(200, 201, 409)`.

The overselling changes every run, because it's chance: it depends on how many workers happen to read the stock at
the same moment. That's why I ran checkout.js 5 times and wrote down the range.
