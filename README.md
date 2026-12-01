# HighPerformanceWebshop

A web shop with one product (a sneaker, 100 pairs) and a buy button. It's built to be load tested, so later versions
can be measured against it.

## How an order works

`POST /api/order` in `src/app/Http/Controllers/ShopController.php`:

1. Read the stock. If it's 0, answer "Sold out".
2. Charge the payment provider. That's `fake-payment/server.js`, which takes 300ms per charge, like a real one.
3. Take one off the stock and save the order.

Nothing stops two buyers from reading the stock at the same moment. With 1 pair left, both see "1", both pay and both
get an order, so the shop sells more than it has and the stock goes below zero. The load test shows this.

## Stack

| Container          | What it does                                  |
|--------------------|-----------------------------------------------|
| `webshop-app`      | Laravel on PHP-FPM                            |
| `webshop-postgres` | The shop's own database                       |
| `webshop-payment`  | Fake payment provider, 300ms per charge       |
| `k6`               | Load test, only runs when you ask for it      |

There is no Nginx in this project. OmniInfra's `omnifexit-proxy` serves `https://shop.anass.test` and talks to
`webshop-app` directly (block 15 in `OmniInfra/docker/nginx/default.conf`).

## Start

```bash
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan migrate --seed
```

Open https://shop.anass.test.

## Load test

```bash
docker compose run --rm --name webshop-k6 k6
```

It sets the stock to 100, sends 50 buyers who each try to order 4 times (200 attempts) and prints the result.

### Graphs

While the test runs, https://shop-k6.anass.test shows live graphs. OmniInfra's proxy sends that address to the
container named `webshop-k6`, so keep `--name webshop-k6`. When the test ends the page goes away (502).

When the test is done, k6 saves the same graphs to `reports/report.html`, which you can open in any browser. Each
test run overwrites it, so rename the file to keep it (for example `reports/baseline.html`) before the next run.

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

### Failed requests

`http_req_failed` counts real errors only, like a crash (500) or a timeout. k6 normally counts every answer outside
200–399 as failed, so "Sold out" (409) would count too, and half the test would look broken. The
`http.expectedStatuses(200, 201, 409)` line in `k6/checkout.js` tells k6 those answers are normal.

### Overselling changes every run

One run might oversell 1 pair, the next 3. That's chance: it depends on how many PHP workers happen to read the stock
while the last pairs are being paid for. PHP-FPM runs 5 workers, so it can oversell at most 4.

So one run doesn't prove much. Run the test a few times and write down the range, for example "oversold 1–3 pairs in
5 runs".
