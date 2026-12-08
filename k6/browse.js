import http from 'k6/http';
import { check, sleep } from 'k6';

// Most visitors only look. Each visitor opens the page (which asks for the stock once), reads for a few seconds,
// buys 5% of the time and leaves, then a new visitor comes. Shows how many lookers the shop can handle and whether
// they get stuck behind the buyers.
// Run it with: docker compose run --rm --name webshop-k6 k6 run /scripts/browse.js
// More visitors: ... k6 run -e VISITORS=5000 /scripts/browse.js

const BASE_URL = __ENV.BASE_URL || 'https://shop.anass.test';

const SET_STOCK = 10000;    // plenty, so buyers don't run into "Sold out"
const VISITORS = Number(__ENV.VISITORS || 200); // how many visitors are on the site at the same time
const DURATION = '30s';
const BUY_CHANCE = 0.05;    // 5% of visitors buy

export const options = {
  insecureSkipTLSVerify: true,
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  scenarios: {
    browse: { executor: 'constant-vus', vus: VISITORS, duration: DURATION },
  },
  // These show the times of looking and buying separately in the results. The limits are only there to make k6
  // list them; a ✗ means that kind of request took longer than 1 second for the slowest 1%.
  thresholds: {
    'http_req_duration{type:look}': ['p(99)<1000'],
    'http_req_duration{type:buy}': ['p(99)<1000'],
    // Stop the test once more than 5% of requests fail: from there the shop is broken, more load shows nothing new.
    http_req_failed: [{ threshold: 'rate<0.05', abortOnFail: true, delayAbortEval: '5s' }],
  },
};

http.setResponseCallback(http.expectedStatuses(200, 201, 202, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  // Opening the page: the HTML, then the page asks for the stock.
  const page = http.get(`${BASE_URL}/`, { tags: { type: 'look' }, timeout: '60s' });
  const product = http.get(`${BASE_URL}/api/product`, { tags: { type: 'look' }, timeout: '60s' });
  check(page, { 'page loaded': (r) => r.status === 200 });
  check(product, { 'stock loaded': (r) => r.status === 200 });

  sleep(3 + Math.random() * 5); // reads for 3 to 8 seconds

  if (Math.random() < BUY_CHANCE) {
    const order = http.post(`${BASE_URL}/api/order`, null, {
      headers: { Accept: 'application/json' },
      tags: { type: 'buy' },
      timeout: '60s',
    });
    check(order, { 'ordered': (r) => r.status === 201 || r.status === 202 });
  }
}

export function teardown() {
  const product = http.get(`${BASE_URL}/api/product`).json();
  console.log(`Orders: ${product.orders}, stock left: ${product.stock}`);
}
