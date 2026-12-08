import http from 'k6/http';
import { check, sleep } from 'k6';

// A product launch: from 0 to PEAK_VISITORS (500 unless you set it) in 10 seconds, all trying to buy, then everyone leaves again. Shows where
// the shop starts giving errors or timing out.
// Run it with: docker compose run --rm --name webshop-k6 k6 run /scripts/spike.js
// More visitors: ... k6 run -e PEAK_VISITORS=5000 /scripts/spike.js

const BASE_URL = __ENV.BASE_URL || 'https://shop.anass.test';

const SET_STOCK = 100;
const PEAK_VISITORS = Number(__ENV.PEAK_VISITORS || 500);

export const options = {
  insecureSkipTLSVerify: true,
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  scenarios: {
    spike: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '10s', target: PEAK_VISITORS }, // everyone arrives
        { duration: '20s', target: PEAK_VISITORS }, // stays
        { duration: '10s', target: 0 },             // leaves
      ],
    },
  },
  // Stop the test once more than 5% of requests fail: from there the shop is broken, more load shows nothing new.
  thresholds: {
    http_req_failed: [{ threshold: 'rate<0.05', abortOnFail: true, delayAbortEval: '5s' }],
  },
};

http.setResponseCallback(http.expectedStatuses(200, 201, 402, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  const look = http.get(`${BASE_URL}/api/product`, { timeout: '60s' });
  check(look, { 'looked': (r) => r.status === 200 });

  const order = http.post(`${BASE_URL}/api/order`, null, {
    headers: { Accept: 'application/json' },
    timeout: '60s',
  });
  check(order, { 'ordered, declined or sold out': (r) => [201, 402, 409].includes(r.status) });

  sleep(1);
}

export function teardown() {
  const product = http.get(`${BASE_URL}/api/product`).json();
  // Paid and pending orders both hold a pair. Every pair is either still in stock or in one of those orders.
  const taken = product.orders + (product.pending || 0);
  console.log(`Paid: ${product.orders}, pending: ${product.pending || 0}, failed: ${product.failed || 0} for ${SET_STOCK} pairs, stock left: ${product.stock}, oversold: ${Math.max(0, taken - SET_STOCK)}, pairs add up: ${product.stock + taken === SET_STOCK}`);
}
