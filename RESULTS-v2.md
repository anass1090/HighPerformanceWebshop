# Results — version 2

**Setup:** my laptop (Windows with WSL2, 18 threads), not the PC from version 1. Everything else is the same. The "v1"
numbers below are version 1 run again on the laptop.

## In short

- **No more overselling.** 0 in every test. Version 1 oversold 2–4 every time.
- **Declined payments give the pair back.**
- **A payment without an answer keeps its pair,** so it can't be sold twice.
- **Speed is the same as version 1.** Still 5 workers.

## What changed

Version 1 checked the stock and took one off in two separate steps, with the 300ms payment in between. Other buyers
could slip into that gap. Version 2 does it in one step:

```sql
UPDATE products SET stock = stock - 1 WHERE id = 1 AND stock > 0;
```

No row changed? "Sold out", and nobody is charged.

The order flow is now:

1. Reserve a pair and save a **pending** order.
2. Charge the payment.
3. Paid → **paid**. Declined → **failed**, pair back. No answer → stays **pending**.

Also new: the stock can't go below 0 (`CHECK (stock >= 0)` in the database), and the fake payment can decline
payments (`FAIL_RATE`).

## Test results

### checkout.js: 50 buyers, 200 attempts for 100 pairs

| Run | v1 oversold | v2 oversold | v2 median | v2 p99 |
|-----|-------------|-------------|-----------|--------|
| 1   | 3           | **0**       | 1.72s     | 3.65s  |
| 2   | 3           | **0**       | 1.60s     | 3.25s  |
| 3   | 2           | **0**       | 1.60s     | 3.21s  |
| 4   | 4           | **0**       | 1.57s     | 3.22s  |
| 5   | 4           | **0**       | 1.59s     | 3.24s  |

### spike.js: 0 to many visitors in 10 seconds, all trying to buy

| Visitors | Version | Oversold | Median | p99    | Requests/s |
|----------|---------|----------|--------|--------|------------|
| 500      | v1      | 3        | 499ms  | 3.09s  | 376        |
| 500      | v2      | **0**    | 517ms  | 2.92s  | 375        |
| 2,500    | v1      | 3        | 5.18s  | 6.24s  | 373        |
| 2,500    | v2      | **0**    | 5.47s  | 6.32s  | 342        |
| 5,000    | v2      | **0**    | 10.64s | 31.15s | 254        |

### 20% of payments declined (checkout.js, FAIL_RATE=0.2)

| Run | Paid | Declined | Oversold |
|-----|------|----------|----------|
| 1   | 100  | 19       | **0**    |
| 2   | 100  | 27       | **0**    |
| 3   | 100  | 23       | **0**    |

Every declined pair went back in stock and was bought by someone else.

### Payment without an answer: 5 buyers, 3 pairs, payments take 12 seconds

The app gives up on a payment after 10 seconds.

- 2 buyers: "Sold out" right away.
- 3 buyers: "Your order is pending" after 10 seconds.
- After: stock 0, 3 pending orders.

In version 1 this ends in a crash: the buyers paid but no order was saved.

## Problems solved

| Problem                          | Version 2                                            |
|----------------------------------|------------------------------------------------------|
| 1. Overselling                   | **Solved**                                           |
| 6. Paying without an order       | **Partly:** every payment has an order now           |
| 7. Paying twice                  | Not yet: needs a unique key from the page           |
| 2–5. Speed                       | Not yet: version 3 and 4                             |

## Still to do

- Pending orders stay pending forever. A cleanup job should check them with the payment provider.
- A unique key per purchase, against paying twice.
