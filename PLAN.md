# Plan — after version 1

What version 1 found is in [RESULTS.md](RESULTS.md). This file is about what comes next: the feedback I got and the
versions I'll build and test.

## Feedback from Frank

I showed Frank the load tests and the two main problems: the shop oversells when several workers handle orders at the
same time, and it gets very slow with many visitors. We talked about different ways to solve it. These are ideas to
look into, not a fixed plan.

| Topic                    | What it means                                                                 | Where it fits      |
|--------------------------|-------------------------------------------------------------------------------|--------------------|
| Scaling, more workers    | Run more copies of the app at the same time                                   | v3, v6             |
| Parallel                 | Many workers at once is also what causes the overselling                     | v2 first           |
| Transaction              | A database transaction keeps steps together, but only inside my own database  | v2, and why sagas exist |
| Queue                    | Orders go into a queue first, a separate worker handles them                  | v4                 |
| Saga                     | Split an order into steps, with a way to undo each step if a later one fails  | v4, v5             |
| Loose or conductor       | A saga can be event-driven (loose) or run by an orchestrator (conductor)      | v4 loose, v5 conductor |
| Temporal                 | An orchestrator for sagas                                                     | v5                 |
| Distributed              | Several containers or machines working together                               | v4 to v6           |
| KEDA                     | Adds or removes containers automatically based on load (one option of many)   | v6                 |

### Parallel and transactions

Workers running in parallel are what makes the shop fast, and also what makes it oversell: v1 checks the stock and
takes one off in two separate steps, with the payment in between. That's a race condition ("check-then-act").

A database transaction makes steps all-or-nothing, but only for things inside Postgres. The payment provider (or
Stripe) is outside my database, so there's no transaction that covers "take a pair + charge the card + save the order".
Holding a transaction open during the 300ms payment would also make every buyer wait behind every payment. That's why
I need a saga for the whole order, and only a short, single statement for the stock:

```sql
UPDATE products SET stock = stock - 1 WHERE id = ? AND stock > 0;
```

If 0 rows changed, it's sold out. Postgres makes buyers take turns on that one row for well under a millisecond, so
two buyers can never get the last pair. A `CHECK (stock >= 0)` on the column is a safety net.

### Saga: loose or with a conductor

An order has steps, and each step that can fail later needs an undo:

| Step                    | Undo if a later step fails             |
|-------------------------|----------------------------------------|
| 1. Reserve a pair       | Give the pair back                     |
| 2. Save a pending order | Mark it cancelled                      |
| 3. Charge the payment   | Refund                                 |
| 4. Mark the order paid  | (last step, nothing after it)          |

RESULTS.md already has these undo steps (give back with `INCR`, clean up old pending orders, refund when the stock is
gone). A saga is the name for doing this on purpose. Two ways to run it:

- **Loose (event-driven, choreography):** every step finishes and fires an event, and the next step listens for it.
  No central place knows the whole order. Light and fits Laravel queues, but the flow is spread over many jobs and
  harder to follow and debug.
- **Conductor (orchestration):** one workflow says "do step 1, then 2, then 3, and if 3 fails, undo 2 and 1". The
  whole order is in one place.

A saga is about orders that fail halfway (problems 6 and 7 in RESULTS.md). It does not stop overselling by itself;
that's the atomic UPDATE.

### Temporal

Temporal is an orchestrator. I write the order as normal code (reserve, pay, confirm) and Temporal saves the result of
every step. If a worker crashes halfway, another worker continues where it stopped instead of starting over or losing
the order. Retries and timeouts are settings instead of code I write myself.

The cost: it needs its own server and database, and the PHP SDK runs on RoadRunner. Every step also goes through the
Temporal server, so each order will take a bit longer. It's worth it if it makes orders more reliable, not faster, so
that's what I test it on.

### Distributed

As soon as there's more than one container (queue workers, several app copies), new things can go wrong:

- A job can run twice (most queues deliver "at least once"), so every step must be safe to repeat.
- Nothing can be kept in a worker's memory, it has to be in Postgres or Redis.
- More copies means more database connections, so I'll need PgBouncer.
- A container can disappear in the middle of an order.

## Versions

One change per version, so I know what made the difference. Every version runs the same k6 tests as v1.

| Version | Change                                            | Problems (RESULTS.md) | Expected result                                       |
|---------|---------------------------------------------------|-----------------------|-------------------------------------------------------|
| v2      | Atomic stock UPDATE + pending order + unique key  | 1, 6, 7               | Oversold 0, about the same speed                      |
| v3      | Persistent connections + Laravel Octane           | 2, 5                  | Well above 380 requests/s, looking much faster        |
| v4      | Payment in a queue, run by Horizon (loose saga)   | 3, 4                  | Buying answers fast, slow payments don't slow lookers |
| v5      | Temporal for the order (saga with a conductor)    | 6, 7 under failures   | Fewer stuck or broken orders when workers crash       |
| v6      | Kubernetes + KEDA                                 | 2 under spikes        | Scales up for a spike and back down after             |

v2 comes first: a faster shop oversells more, so every later version also has to show oversold 0.

### What I measure per version

- **v2:** oversold (must be 0 in every run), orders per second, p99. Run checkout.js 5 times again.
- **v3:** requests per second and p99 in browse.js and spike.js, CPU per container. Octane keeps Laravel in memory, so
  watch for data leaking from one request to the next.
- **v4:** HTTP time stays fast, so also measure the time from "order received" to "paid", and how long the queue gets
  during spike.js. Horizon can add queue workers itself (`balance => auto`).
- **v5:** a crash test: kill a worker in the middle of orders and count orders that end up stuck, paid without a pair,
  or with a pair but not paid. Compare v4 and v5. Also the extra time per order.
- **v6:** on one PC Kubernetes uses the same 32 threads, so the top speed won't be higher than v3/v4. What it can show:
  how fast it scales up when spike.js starts, p99 during those first seconds, and that it scales down afterwards.
  KEDA scaling queue workers on queue length vs Horizon doing it.

v5 and v6 don't depend on each other; the order can change.
