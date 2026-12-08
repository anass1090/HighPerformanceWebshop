import http from 'k6/http';
import { check } from 'k6';
import { waitForOrder, waitForQueue, report } from './lib.js';

const BASE_URL = __ENV.BASE_URL || 'https://shop.anass.test';

const SET_STOCK = 100;
const BUYERS = 50;
const TRIES_PER_BUYER = 4;

export const options = {
  insecureSkipTLSVerify: true,
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  scenarios: {
    checkout: { executor: 'per-vu-iterations', vus: BUYERS, iterations: TRIES_PER_BUYER, maxDuration: '2m' },
  },
  // Only here to list these numbers separately in the results.
  thresholds: {
    'http_req_duration{name:order}': ['p(99)<60000'],
    order_done: ['p(99)<60000'],
  },
};

http.setResponseCallback(http.expectedStatuses(200, 201, 202, 402, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  const startedAt = Date.now();
  const res = http.post(`${BASE_URL}/api/order`, null, {
    headers: { Accept: 'application/json' },
    timeout: '60s',
    tags: { name: 'order' },
  });

  check(res, {
    'ordered, declined or sold out': (r) => [201, 202, 402, 409].includes(r.status),
  });

  // Version 4: wait like the page does, until the queue has paid or failed the order.
  if (res.status === 202) {
    waitForOrder(BASE_URL, res.json('order_id'), startedAt);
  }
}

export function teardown() {
  const { product, seconds } = waitForQueue(BASE_URL);
  report(product, SET_STOCK, seconds);
}
