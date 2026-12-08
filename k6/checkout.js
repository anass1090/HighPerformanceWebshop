import http from 'k6/http';
import { check } from 'k6';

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
};

http.setResponseCallback(http.expectedStatuses(200, 201, 402, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  const res = http.post(`${BASE_URL}/api/order`, null, {
    headers: { Accept: 'application/json' },
    timeout: '60s',
  });

  check(res, {
    'ordered, declined or sold out': (r) => [201, 402, 409].includes(r.status),
  });
}

export function teardown() {
  const product = http.get(`${BASE_URL}/api/product`).json();
  // Paid and pending orders both hold a pair. Every pair is either still in stock or in one of those orders.
  const taken = product.orders + (product.pending || 0);
  console.log(`Paid: ${product.orders}, pending: ${product.pending || 0}, failed: ${product.failed || 0} for ${SET_STOCK} pairs, stock left: ${product.stock}, oversold: ${Math.max(0, taken - SET_STOCK)}, pairs add up: ${product.stock + taken === SET_STOCK}`);
}
