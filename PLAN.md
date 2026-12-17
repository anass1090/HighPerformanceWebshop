# Plan

## Feedback from Frank

I showed Frank the load tests: the shop oversells when several workers handle orders at once, and it gets very slow
with many visitors. Ideas we talked about:

- **Scaling:** more workers, or tools like KEDA that add and remove workers based on load.
- **Queues:** orders go into a queue first and a separate worker handles them.
- **Event-driven order steps:** split an order into steps, with an undo for each step if a later one fails. Either event-driven (each step
  triggers the next) or with an orchestrator that runs all steps, like Temporal.
- **Transactions:** only work inside my own database, not across the payment provider. That's why an order is split into steps, each with its own undo.
- **Distributed:** with more containers, jobs can run twice and containers can disappear mid-order.

## Versions

| Version | Change                                          | Goal                                       |
|---------|-------------------------------------------------|--------------------------------------------|
| v2 ✓    | Atomic stock update + pending order             | No overselling                             |
| v3 ✓    | Laravel Octane                                  | More requests per second                   |
| v4 ✓    | Payment in a queue, run by Laravel Horizon      | Buyers don't hold up the shop              |
| v5      | Temporal for the order steps                    | No broken orders when a worker crashes     |
| v6      | Kubernetes + KEDA                               | Scale up for a spike and back down after   |

One change per version, same k6 tests every time, and oversold has to stay 0.

**Why Temporal:** Laravel has job chains (no memory of which step it was at) and the community package Laravel
Workflow (inspired by Temporal, no extra server). Temporal is the industry standard, Frank suggested it, its web UI
shows every step of every order, and its PHP SDK runs on RoadRunner, which v3 already uses.

## Order steps

| Step                    | Undo if a later step fails |
|-------------------------|----------------------------|
| 1. Reserve a pair       | Give the pair back         |
| 2. Save a pending order | Mark it failed             |
| 3. Charge the payment   | Refund                     |
| 4. Mark the order paid  | –                          |

## What to measure

- **v3:** requests per second and p99, compared with v2.
- **v4:** the quick answer, and the time until the order is paid.
- **v5:** kill a worker during orders and count broken orders, compared with v4.
- **v6:** how fast it scales up during spike.js, and that it scales down after.
