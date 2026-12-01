# DropScale V1 — High-Performance Engineering Baseline

Minimal **V1 Baseline** web shop (1 product, Guest Checkout, no Redis/Kafka/Octane yet) built to measure and prove real-world bottlenecks under flash-sale load before adding caching, concurrency upgrades, or event streaming.

## Stack (V1 Only)
- **Nginx** (`sneaker-drop-nginx`, port `8080`, attached to external `omnifexit-network`)
- **Laravel (PHP 8.4-FPM)** (`sneaker-drop-app`)
- **PostgreSQL 16** (`sneaker-drop-postgres`)
- **MockStripe** (`sneaker-drop-mock-stripe`, simulates `300ms` latency, `100 req/s` rate limit, `5%` card decline)
- **k6** (load-testing profile)

## Quick Start
```bash
docker compose up -d --build
docker compose exec app php artisan migrate --seed
```
Open: `http://localhost:8080` (or route your `omniinfra` Nginx to `http://sneaker-drop-nginx:80` on `omnifexit-network`).

## Run V1 Baseline Experiments

### Experiment 1A: Naive Checkout (Race Condition & Overselling)
```bash
docker compose --profile loadtest run --rm -e MODE=naive k6 run /scripts/v1-baseline.js
```
*Expected:* Multiple concurrent requests pass `stock <= 0` while waiting on MockStripe's 300ms delay $\rightarrow$ **stock goes negative (overselling)** and MockStripe throws `429 Too Many Requests`.

### Experiment 1B: Pessimistic SQL Lock (`SELECT ... FOR UPDATE`)
```bash
docker compose --profile loadtest run --rm -e MODE=locked k6 run /scripts/v1-baseline.js
```
*Expected:* **0 overselling**, but holding a row lock across a 300ms external HTTP call serializes checkouts to **~3 RPS** and causes massive tail latency / timeouts.
