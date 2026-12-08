import http from 'k6/http';
import { check, sleep } from 'k6';
import { waitForOrder } from './lib.js';

// What happens to people who only look at the page while the payment provider is slow. Buyers and lookers run at
// the same time; if the lookers' times go up with the payment delay, the buyers are blocking the whole shop.
// Run it with a slow payment provider, and set it back afterwards:
//   DELAY_MS=2000 docker compose up -d payment
//   docker compose run --rm --name webshop-k6 k6 run /scripts/slow-payment.js
//   docker compose up -d payment

const BASE_URL = __ENV.BASE_URL || 'https://shop.anass.test';

const SET_STOCK = 10000; // plenty, so buyers keep paying the whole test
const BUYERS = 10;
const LOOKERS = 20;
const DURATION = '30s';

export const options = {
  insecureSkipTLSVerify: true,
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  scenarios: {
    buyers: { executor: 'constant-vus', vus: BUYERS, duration: DURATION, exec: 'buy' },
    lookers: { executor: 'constant-vus', vus: LOOKERS, duration: DURATION, exec: 'look' },
  },
  // These show the times of looking and buying separately in the results. The limits are only there to make k6
  // list them; a ✗ means that kind of request took longer than 1 second for the slowest 1%.
  thresholds: {
    'http_req_duration{scenario:lookers}': ['p(99)<1000'],
    'http_req_duration{scenario:buyers}': ['p(99)<1000'],
    'http_req_duration{name:order}': ['p(99)<1000'],
    order_done: ['p(99)<1000'],
  },
};

http.setResponseCallback(http.expectedStatuses(200, 201, 202, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export function buy() {
  const startedAt = Date.now();
  const res = http.post(`${BASE_URL}/api/order`, null, {
    headers: { Accept: 'application/json' },
    timeout: '60s',
    tags: { name: 'order' },
  });
  check(res, { 'ordered': (r) => r.status === 201 || r.status === 202 });

  // Version 4: the buyer waits on the page until the queue has paid the order.
  if (res.status === 202) {
    waitForOrder(BASE_URL, res.json('order_id'), startedAt);
  }
}

export function look() {
  const res = http.get(`${BASE_URL}/api/product`, { timeout: '60s' });
  check(res, { 'looked': (r) => r.status === 200 });
  sleep(1);
}

export function teardown() {
  const product = http.get(`${BASE_URL}/api/product`).json();
  console.log(`Orders: ${product.orders}`);
}
