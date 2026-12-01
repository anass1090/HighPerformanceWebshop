# HighPerformanceWebshop

A web shop with one product (a sneaker, 100 pairs) and a buy button. It's built to be load tested, so later versions
can be measured against it. What the tests found, and how to read them, is in [RESULTS.md](RESULTS.md).

## How an order works

`POST /api/order` in `src/app/Http/Controllers/ShopController.php`:

1. Read the stock. If it's 0, answer "Sold out".
2. Charge the payment provider. That's `fake-payment/server.js`, which takes 300ms per charge, like a real one.
3. Take one off the stock and save the order.

Nothing stops two buyers from reading the stock at the same moment. With 1 pair left, both see "1", both pay and both
get an order, so the shop sells more than it has.

## Stack

| Container          | What it does                                  |
|--------------------|-----------------------------------------------|
| `webshop-app`      | Laravel on PHP-FPM                            |
| `webshop-postgres` | The shop's own database                       |
| `webshop-payment`  | Fake payment provider, 300ms per charge       |
| `k6`               | Load test, only runs when you ask for it      |

There is no Nginx in this project. OmniInfra's `omnifexit-proxy` serves `https://shop.anass.test` and talks to
`webshop-app` directly (block 17 in `OmniInfra/docker/nginx/default.conf`).

## Start

```bash
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan migrate --seed
```

Open https://shop.anass.test.

## Load tests

```bash
docker compose run --rm --name webshop-k6 k6                            # checkout.js
docker compose run --rm --name webshop-k6 k6 run /scripts/browse.js     # any other test
```

| File              | What it does                                                             |
|-------------------|--------------------------------------------------------------------------|
| `checkout.js`     | 50 buyers, 200 attempts for 100 pairs                                    |
| `browse.js`       | Visitors open the page, read for 3–8 seconds, 5% buy, then a new one comes (200 at a time) |
| `spike.js`        | 0 to many visitors in 10 seconds, all trying to buy (500 visitors)       |
| `slow-payment.js` | Buyers and lookers at the same time while payments are slow              |

For more visitors in `browse.js` or `spike.js`, add `-e`:

```bash
docker compose run --rm --name webshop-k6 k6 run -e VISITORS=5000 /scripts/browse.js
docker compose run --rm --name webshop-k6 k6 run -e PEAK_VISITORS=5000 /scripts/spike.js
```

Both stop by themselves once more than 5% of requests fail.

`slow-payment.js` needs a slow payment provider. Start it with a longer delay first and set it back afterwards:

```bash
DELAY_MS=2000 docker compose up -d payment
docker compose run --rm --name webshop-k6 k6 run /scripts/slow-payment.js
docker compose up -d payment
```

To test with database connections kept open (off in the baseline, see RESULTS.md):

```bash
DB_PERSISTENT=true docker compose up -d app   # on
docker compose up -d app                      # back to normal
```

### Graphs

While a test runs, https://shop-k6.anass.test shows live graphs. OmniInfra's proxy sends that address to the
container named `webshop-k6`, so keep `--name webshop-k6`. When the test ends the page goes away (502).

When the test is done, k6 saves the same graphs to `reports/report.html`. Each test run overwrites it, so rename the
file to keep it (for example `reports/baseline.html`) before the next run.
