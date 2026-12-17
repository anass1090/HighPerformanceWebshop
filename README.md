# HighPerformanceWebshop

A web shop with one product (a sneaker, 100 pairs) and a buy button, built to be load tested.

- [RESULTS.md](RESULTS.md): version 1
- [RESULTS-v2.md](RESULTS-v2.md): version 2
- [RESULTS-v3.md](RESULTS-v3.md): version 3
- [RESULTS-v4.md](RESULTS-v4.md): version 4
- [PLAN.md](PLAN.md): feedback and next versions

## How an order works

1. `POST /api/order` reserves a pair and saves a "pending" order. Reserving is one statement, so two buyers can't get
   the same last pair: `UPDATE products SET stock = stock - 1 WHERE id = ? AND stock > 0`. No row changed? "Sold out".
   Otherwise it answers 202 right away.
2. A queue job (`ChargePayment`) charges the fake payment provider (`fake-payment/server.js`, 300ms per charge).
3. Paid → `ConfirmOrder` marks the order "paid". Declined → "failed", pair back in stock.
4. The page asks `GET /api/orders/{id}` until the order is paid or failed.

## Stack

| Container          | What it does                            |
|--------------------|-----------------------------------------|
| `webshop-app`      | Laravel on Octane (RoadRunner)          |
| `webshop-horizon`  | Queue workers for the payments          |
| `webshop-redis`    | The queue                               |
| `webshop-postgres` | Database                                |
| `webshop-payment`  | Fake payment provider                   |
| `k6`               | Load tests, only runs when you ask      |

OmniInfra's proxy (`omnifexit-proxy`) serves https://shop.anass.test and sends requests to `webshop-app`. Start
OmniInfra first. The queue dashboard is at https://shop.anass.test/horizon.

## Start

```bash
docker compose build
docker compose run --rm --no-deps app composer install   # app and Horizon need vendor/ before they start
docker compose up -d
docker compose exec app php artisan migrate --seed
```

## Load tests

```bash
docker compose run --rm --name webshop-k6 k6                          # checkout.js
docker compose run --rm --name webshop-k6 k6 run /scripts/spike.js    # any other test
```

| File              | What it does                                              |
|-------------------|-----------------------------------------------------------|
| `checkout.js`     | 50 buyers, 200 attempts for 100 pairs                     |
| `browse.js`       | 200 visitors look around, 5% buy                          |
| `spike.js`        | 0 to 500 visitors in 10 seconds, all trying to buy        |
| `slow-payment.js` | Buyers and lookers while payments are slow                |

Options:

```bash
docker compose run --rm --name webshop-k6 k6 run -e VISITORS=5000 /scripts/browse.js
docker compose run --rm --name webshop-k6 k6 run -e PEAK_VISITORS=5000 /scripts/spike.js
DELAY_MS=2000 docker compose up -d payment         # slow payments (for slow-payment.js)
FAIL_RATE=0.2 docker compose up -d payment         # 20% of payments declined
docker compose up -d payment                       # payments back to normal
WORKERS=18 docker compose up -d app                # more Octane workers (default 5)
SERVER=fpm docker compose up -d app                # PHP-FPM instead of Octane
DB_PERSISTENT=true docker compose up -d app        # PHP-FPM: keep database connections open
HORIZON_MIN_WORKERS=20 docker compose up -d horizon  # queue workers when quiet (default 1)
HORIZON_MAX_WORKERS=50 docker compose up -d horizon  # queue workers when busy (default 20)
```

Live graphs during a test: https://shop-k6.anass.test (keep `--name webshop-k6`). After the test they're saved to
`reports/report.html`, which the next run overwrites.
